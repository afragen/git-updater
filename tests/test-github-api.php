<?php
/**
 * Tests for GitHub_API parse methods, link construction, and endpoint building.
 *
 * Covers:
 * - parse_tag_response()           — extract tag names from API response array
 * - parse_meta_response()          — map API response fields to meta array
 * - parse_changelog_response()     — extract changelog content
 * - parse_branch_response()        — build branch-keyed download + commit data
 * - parse_release_asset_response() — cache the release asset URL
 * - parse_tags()                   — filter prerelease tags, sort descending
 * - parse_contents_response()      — separate files from dirs
 * - parse_asset_dir_response()     — extract download URLs from asset directory
 * - construct_download_link()      — URL assembly for branches, tags, branch-switch
 * - add_endpoints()                — query-arg addition and enterprise prefix
 * - remote_install()               — download link for github.com and enterprise
 *
 * @package Git_Updater
 */

use Fragen\Git_Updater\API\API;
use Fragen\Git_Updater\API\GitHub_API;
use Fragen\Git_Updater\Base;

function github_api_make_type(): stdClass {
	$type                 = new stdClass();
	$type->slug           = 'test-plugin';
	$type->git            = 'github';
	$type->type           = 'plugin';
	$type->owner          = 'test-owner';
	$type->branch         = 'master';
	$type->primary_branch = 'master';
	$type->enterprise     = false;
	$type->enterprise_api = null;
	$type->gist_id        = null;
	return $type;
}

/**
 * Class Test_GitHub_API_Parse
 *
 * Pure parse / response-transformation methods.
 */
class Test_GitHub_API_Parse extends WP_UnitTestCase {

	/**
	 * @var GitHub_API
	 */
	private GitHub_API $api;

	/**
	 * @var stdClass
	 */
	private stdClass $type;

	public function set_up(): void {
		parent::set_up();
		new Base();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$this->type = $this->make_type();
		$this->api  = new GitHub_API( $this->type );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->install_table();
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		delete_site_option( $this->api->get_cache_key( 'test-plugin' ) );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( 'test-plugin' );
		parent::tear_down();
	}

	private function make_type(): stdClass {
		$type                 = new stdClass();
		$type->slug           = 'test-plugin';
		$type->git            = 'github';
		$type->type           = 'plugin';
		$type->owner          = 'test-owner';
		$type->branch         = 'master';
		$type->primary_branch = 'master';
		$type->enterprise     = false;
		$type->enterprise_api = null;
		$type->gist_id        = null;
		$type->release_asset  = false;
		$type->tags           = [];
		$type->newest_tag     = '';
		return $type;
	}

	/**
	 * Invoke a protected or private method via reflection.
	 *
	 * @param string $method Method name.
	 * @param mixed  ...$args Arguments to pass.
	 * @return mixed
	 */
	private function call_protected( string $method, ...$args ) {
		$rm = new ReflectionMethod( $this->api, $method );
		PHP_VERSION_ID < 80100 && $rm->setAccessible( true );
		return $rm->invoke( $this->api, ...$args );
	}

	// -------------------------------------------------------------------------
	// parse_tag_response()
	// -------------------------------------------------------------------------

	public function test_parse_tag_response_returns_array_of_tag_names(): void {
		$response = [
			(object) [ 'name' => '1.0.0', 'commit' => (object) [ 'sha' => 'abc' ] ],
			(object) [ 'name' => '2.0.0', 'commit' => (object) [ 'sha' => 'def' ] ],
		];
		$result = $this->api->parse_tag_response( $response );
		$this->assertSame( [ '1.0.0', '2.0.0' ], $result );
	}

	public function test_parse_tag_response_with_invalid_response_returns_response_unchanged(): void {
		$response = (object) [ 'message' => 'Not Found' ];
		$result   = $this->api->parse_tag_response( $response );
		$this->assertSame( $response, $result );
	}

	public function test_parse_tag_response_with_empty_array_returns_empty_array(): void {
		$result = $this->api->parse_tag_response( [] );
		$this->assertSame( [], $result );
	}

	// -------------------------------------------------------------------------
	// parse_meta_response()
	// -------------------------------------------------------------------------

	public function test_parse_meta_response_extracts_all_fields(): void {
		$response              = new stdClass();
		$response->private     = true;
		$response->pushed_at   = '2024-01-15T10:00:00Z';
		$response->created_at  = '2023-06-01T00:00:00Z';
		$response->watchers    = 42;
		$response->forks       = 7;
		$response->open_issues = 3;

		$result = $this->api->parse_meta_response( $response );

		$this->assertTrue( $result['private'] );
		$this->assertSame( '2024-01-15T10:00:00Z', $result['last_updated'] );
		$this->assertSame( '2023-06-01T00:00:00Z', $result['added'] );
		$this->assertSame( 42, $result['watchers'] );
		$this->assertSame( 7, $result['forks'] );
		$this->assertSame( 3, $result['open_issues'] );
	}

	public function test_parse_meta_response_uses_defaults_for_missing_fields(): void {
		$response = new stdClass();
		$result   = $this->api->parse_meta_response( $response );
		$this->assertNull( $result['private'] );
		$this->assertSame( '', $result['last_updated'] );
		$this->assertSame( '', $result['added'] );
		$this->assertSame( 0, $result['watchers'] );
		$this->assertSame( 0, $result['forks'] );
		$this->assertSame( 0, $result['open_issues'] );
	}

	public function test_parse_meta_response_with_invalid_response_returns_response_unchanged(): void {
		$response = (object) [ 'message' => 'Not Found' ];
		$result   = $this->api->parse_meta_response( $response );
		$this->assertSame( $response, $result );
	}

	// -------------------------------------------------------------------------
	// parse_changelog_response()
	// -------------------------------------------------------------------------

	public function test_parse_changelog_response_extracts_content(): void {
		$response          = new stdClass();
		$response->content = base64_encode( "# Changelog\n## 1.0.0\n- Initial release" );

		$result = $this->api->parse_changelog_response( $response );

		$this->assertArrayHasKey( 'changes', $result );
		$this->assertSame( $response->content, $result['changes'] );
	}

	public function test_parse_changelog_response_with_invalid_response_returns_response_unchanged(): void {
		$response = (object) [ 'message' => 'Not Found' ];
		$result   = $this->api->parse_changelog_response( $response );
		$this->assertSame( $response, $result );
	}

	// -------------------------------------------------------------------------
	// parse_branch_response()
	// -------------------------------------------------------------------------

	public function test_parse_branch_response_returns_array_keyed_by_branch_name(): void {
		$branch         = new stdClass();
		$branch->name   = 'develop';
		$branch->commit = (object) [
			'sha' => 'abc123',
			'url' => 'https://api.github.com/repos/test-owner/test-plugin/commits/abc123',
		];

		$result = $this->api->parse_branch_response( [ $branch ] );

		$this->assertArrayHasKey( 'develop', $result );
		$this->assertSame( 'abc123', $result['develop']['commit_hash'] );
		$this->assertStringContainsString( 'develop', $result['develop']['download'] );
	}

	public function test_parse_branch_response_download_contains_owner_and_slug(): void {
		$branch         = new stdClass();
		$branch->name   = 'main';
		$branch->commit = (object) [ 'sha' => 'def456', 'url' => '' ];

		$result = $this->api->parse_branch_response( [ $branch ] );

		$this->assertStringContainsString( 'test-owner', $result['main']['download'] );
		$this->assertStringContainsString( 'test-plugin', $result['main']['download'] );
	}

	public function test_parse_branch_response_with_invalid_response_returns_empty_array(): void {
		$response = (object) [ 'message' => 'Not Found' ];
		$result   = $this->api->parse_branch_response( $response );
		$this->assertSame( [], $result );
	}

	public function test_parse_branch_response_includes_commit_api_url(): void {
		$api_url        = 'https://api.github.com/repos/test-owner/test-plugin/commits/abc123';
		$branch         = new stdClass();
		$branch->name   = 'main';
		$branch->commit = (object) [ 'sha' => 'abc123', 'url' => $api_url ];

		$result = $this->api->parse_branch_response( [ $branch ] );

		$this->assertSame( $api_url, $result['main']['commit_api'] );
	}

	/**
	 * parse_branch_response() seeds type->branches before resolving per-branch
	 * download links, so construct_download_link() classifies branch targets as
	 * branches (not tags) during the loop. Without the seeding every branch is
	 * treated as a tag and a release-asset repo re-fetches /releases for each
	 * branch; the cached release assets are served even with an expired timeout,
	 * so no API call is expected here.
	 */
	public function test_parse_branch_response_seeds_branches_and_only_primary_uses_release_asset(): void {
		$asset_url                 = 'https://github.com/test-owner/test-plugin/releases/download/v1.0.0/plugin.zip';
		$this->type->release_asset = true;
		$this->type->newest_tag    = '1.0.0';
		$this->type->tags          = [ '1.0.0' => 'https://github.com/test-owner/test-plugin/zipball/1.0.0' ];

		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( 'test-plugin' );
		$table->add_entry( 'test-plugin', 'repo_headers', '', strtotime( '-1 hour' ) );
		$table->add_entry(
			'test-plugin',
			'release_assets',
			[
				'assets'     => [ '1.0.0' => $asset_url ],
				'dev_assets' => [],
			]
		);

		$call = 0;
		add_filter(
			'pre_http_request',
			function () use ( &$call ) {
				$call++;
				return [
					'response' => [ 'code' => 200, 'message' => 'OK' ],
					'body'     => '[]',
					'headers'  => [],
					'cookies'  => [],
				];
			},
			10,
			3
		);

		$branch = static fn( string $name, string $sha ) => (object) [
			'name'   => $name,
			'commit' => (object) [ 'sha' => $sha, 'url' => "https://api.github.com/repos/test-owner/test-plugin/commits/{$sha}" ],
		];

		$result = $this->api->parse_branch_response( [ $branch( 'master', 'aaa' ), $branch( 'develop', 'bbb' ) ] );

		// type->branches seeded so is_tag_target()/use_release_asset() work during the loop.
		$this->assertArrayHasKey( 'master', $this->type->branches );
		$this->assertArrayHasKey( 'develop', $this->type->branches );

		// Primary branch resolves via release asset; non-primary falls through to zipball.
		$this->assertSame( $asset_url, $result['master']['download'] );
		$this->assertStringContainsString( '/zipball/develop', $result['develop']['download'] );

		// Cached release assets are served without TTL gating: no API call needed.
		$this->assertSame( 0, $call );
	}

	// -------------------------------------------------------------------------
	// parse_release_asset_response()
	// -------------------------------------------------------------------------

	public function test_parse_release_asset_response_caches_url(): void {
		$response      = new stdClass();
		$response->url = 'https://github.com/owner/repo/releases/download/v1.0.0/plugin.zip';

		$this->api->parse_release_asset_response( $response );

		$cache = $this->api->get_repo_cache();
		$this->assertSame( $response->url, $cache['release_asset_download'] );
	}

	public function test_parse_release_asset_response_with_invalid_response_sets_no_cache(): void {
		$response = (object) [ 'message' => 'Not Found' ];
		$this->api->parse_release_asset_response( $response );
		$cache = $this->api->get_repo_cache();
		$this->assertFalse( $cache );
	}

	public function test_parse_release_asset_response_without_url_property_sets_no_cache(): void {
		$response       = new stdClass();
		$response->name = 'plugin.zip';

		$this->api->parse_release_asset_response( $response );

		$cache = $this->api->get_repo_cache();
		$this->assertFalse( $cache );
	}

	// -------------------------------------------------------------------------
	// parse_tags() — protected
	// -------------------------------------------------------------------------

	public function test_parse_tags_excludes_prerelease_tags(): void {
		$repo_type = $this->call_protected( 'return_repo_type' );
		$tags      = [ '1.0.0', '2.0.0-beta', '2.0.0-rc1', '3.0.0-alpha' ];

		$result = $this->call_protected( 'parse_tags', $tags, $repo_type );

		$this->assertArrayHasKey( '1.0.0', $result );
		$this->assertArrayNotHasKey( '2.0.0-beta', $result );
		$this->assertArrayNotHasKey( '2.0.0-rc1', $result );
		$this->assertArrayNotHasKey( '3.0.0-alpha', $result );
	}

	public function test_parse_tags_sorts_descending_by_version(): void {
		$repo_type = $this->call_protected( 'return_repo_type' );
		$tags      = [ '1.0.0', '3.0.0', '2.0.0' ];

		$result = $this->call_protected( 'parse_tags', $tags, $repo_type );
		$keys   = array_keys( $result );

		$this->assertSame( '3.0.0', $keys[0] );
		$this->assertSame( '2.0.0', $keys[1] );
		$this->assertSame( '1.0.0', $keys[2] );
	}

	public function test_parse_tags_download_urls_contain_tag_name(): void {
		$repo_type = $this->call_protected( 'return_repo_type' );
		$result    = $this->call_protected( 'parse_tags', [ '1.2.3' ], $repo_type );

		$this->assertStringContainsString( '1.2.3', $result['1.2.3'] );
	}

	public function test_parse_tags_download_urls_contain_owner_and_slug(): void {
		$repo_type = $this->call_protected( 'return_repo_type' );
		$result    = $this->call_protected( 'parse_tags', [ '1.0.0' ], $repo_type );

		$this->assertStringContainsString( 'test-owner', $result['1.0.0'] );
		$this->assertStringContainsString( 'test-plugin', $result['1.0.0'] );
	}

	// -------------------------------------------------------------------------
	// parse_contents_response() — protected
	// -------------------------------------------------------------------------

	public function test_parse_contents_response_separates_files_and_dirs(): void {
		$response = [
			[ 'name' => 'plugin.php', 'type' => 'file' ],
			[ 'name' => 'assets',     'type' => 'dir'  ],
			[ 'name' => 'readme.txt', 'type' => 'file' ],
			[ 'name' => 'src',        'type' => 'dir'  ],
		];

		$result = $this->call_protected( 'parse_contents_response', $response );

		$this->assertSame( [ 'plugin.php', 'readme.txt' ], $result['files'] );
		$this->assertSame( [ 'assets', 'src' ], $result['dirs'] );
	}

	public function test_parse_contents_response_empty_input_returns_empty_arrays(): void {
		$result = $this->call_protected( 'parse_contents_response', [] );
		$this->assertSame( [ 'files' => [], 'dirs' => [] ], $result );
	}

	public function test_parse_contents_response_files_only(): void {
		$response = [
			[ 'name' => 'plugin.php', 'type' => 'file' ],
		];
		$result = $this->call_protected( 'parse_contents_response', $response );
		$this->assertSame( [ 'plugin.php' ], $result['files'] );
		$this->assertSame( [], $result['dirs'] );
	}

	// -------------------------------------------------------------------------
	// parse_asset_dir_response() — protected
	// -------------------------------------------------------------------------

	public function test_parse_asset_dir_response_returns_file_download_urls(): void {
		$asset               = new stdClass();
		$asset->type         = 'file';
		$asset->name         = 'plugin.zip';
		$asset->download_url = 'https://raw.githubusercontent.com/owner/repo/main/assets/plugin.zip';

		$result = $this->call_protected( 'parse_asset_dir_response', [ $asset ] );

		$this->assertIsArray( $result );
		$this->assertSame( $asset->download_url, $result['plugin.zip'] );
	}

	public function test_parse_asset_dir_response_returns_wp_error_unchanged(): void {
		$error  = new WP_Error( 'not_found', 'Not found' );
		$result = $this->call_protected( 'parse_asset_dir_response', $error );
		$this->assertInstanceOf( WP_Error::class, $result );
	}

	public function test_parse_asset_dir_response_with_message_property_returns_response_unchanged(): void {
		$response          = new stdClass();
		$response->message = 'Not Found';
		$result            = $this->call_protected( 'parse_asset_dir_response', $response );
		$this->assertSame( $response, $result );
	}

	public function test_parse_asset_dir_response_with_no_files_returns_object_with_message(): void {
		$dir       = new stdClass();
		$dir->type = 'dir';
		$dir->name = 'subdirectory';

		$result = $this->call_protected( 'parse_asset_dir_response', [ $dir ] );

		$this->assertIsObject( $result );
		$this->assertSame( 'No assets found', $result->message );
	}

	public function test_parse_asset_dir_response_skips_dirs_includes_only_files(): void {
		$file               = new stdClass();
		$file->type         = 'file';
		$file->name         = 'asset.zip';
		$file->download_url = 'https://example.com/asset.zip';

		$dir       = new stdClass();
		$dir->type = 'dir';
		$dir->name = 'subdir';

		$result = $this->call_protected( 'parse_asset_dir_response', [ $file, $dir ] );

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'asset.zip', $result );
		$this->assertArrayNotHasKey( 'subdir', $result );
	}
}

/**
 * Class Test_GitHub_API_Links
 *
 * Download link construction, endpoint building, rate-limit, and remote install.
 */
class Test_GitHub_API_Links extends WP_UnitTestCase {

	/**
	 * @var GitHub_API
	 */
	private GitHub_API $api;

	/**
	 * @var stdClass
	 */
	private stdClass $type;

	public function set_up(): void {
		parent::set_up();
		new Base();
		$this->type = $this->make_type();
		$this->api  = new GitHub_API( $this->type );
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'gu_post_construct_download_link' );
		delete_site_option( $this->api->get_cache_key( 'test-plugin' ) );
		parent::tear_down();
	}

	private function make_type(): stdClass {
		$type                 = new stdClass();
		$type->slug           = 'test-plugin';
		$type->git            = 'github';
		$type->type           = 'plugin';
		$type->owner          = 'test-owner';
		$type->branch         = 'master';
		$type->primary_branch = 'master';
		$type->enterprise     = false;
		$type->enterprise_api = null;
		$type->gist_id        = null;
		$type->release_asset  = false;
		$type->tags           = [];
		$type->newest_tag     = '';
		return $type;
	}

	/**
	 * Set the protected static $method property via reflection.
	 */
	private function set_static_method( string $value ): void {
		$rp = new ReflectionProperty( GitHub_API::class, 'method' );
		PHP_VERSION_ID < 80100 && $rp->setAccessible( true );
		$rp->setValue( null, $value );
	}

	// -------------------------------------------------------------------------
	// construct_download_link()
	// -------------------------------------------------------------------------

	public function test_construct_download_link_uses_branch_when_not_on_primary(): void {
		$this->type->branch         = 'develop';
		$this->type->primary_branch = 'master';

		$link = $this->api->construct_download_link();

		$this->assertStringContainsString( '/zipball/develop', $link );
	}

	public function test_construct_download_link_uses_newest_tag_on_primary_branch_with_tags(): void {
		$this->type->branch         = 'master';
		$this->type->primary_branch = 'master';
		$this->type->tags           = [ '2.0.0' => 'https://example.com/zipball/2.0.0' ];
		$this->type->newest_tag     = '2.0.0';

		$link = $this->api->construct_download_link();

		$this->assertStringContainsString( '/zipball/2.0.0', $link );
	}

	public function test_construct_download_link_uses_branch_on_primary_when_no_tags(): void {
		$this->type->branch         = 'master';
		$this->type->primary_branch = 'master';
		$this->type->tags           = [];

		$link = $this->api->construct_download_link();

		$this->assertStringContainsString( '/zipball/master', $link );
	}

	public function test_construct_download_link_uses_branch_switch_argument(): void {
		$link = $this->api->construct_download_link( 'feature-branch' );
		$this->assertStringContainsString( 'feature-branch', $link );
	}

	public function test_construct_download_link_uses_explicit_primary_branch_over_newest_tag(): void {
		$this->type->branch         = 'main';
		$this->type->primary_branch = 'main';
		$this->type->branches       = [ 'main' => [] ];
		$this->type->tags           = [ '1.0.0' => 'https://example.com/zipball/1.0.0' ];
		$this->type->newest_tag     = '1.0.0';

		$link = $this->api->construct_download_link( 'main' );

		$this->assertStringContainsString( '/zipball/main', $link );
		$this->assertStringNotContainsString( '/zipball/1.0.0', $link );
	}

	public function test_construct_download_link_contains_owner_and_slug(): void {
		$link = $this->api->construct_download_link();
		$this->assertStringContainsString( 'test-owner', $link );
		$this->assertStringContainsString( 'test-plugin', $link );
	}

	public function test_construct_download_link_is_filterable(): void {
		add_filter(
			'gu_post_construct_download_link',
			fn( $link ) => 'https://custom.example.com/download.zip',
			10,
			1
		);

		$link = $this->api->construct_download_link();

		$this->assertSame( 'https://custom.example.com/download.zip', $link );
	}

	// -------------------------------------------------------------------------
	// add_endpoints()
	// -------------------------------------------------------------------------

	public function test_add_endpoints_file_method_adds_ref_query_arg(): void {
		$this->set_static_method( 'file' );
		$result = $this->api->add_endpoints( $this->api, '/repos/owner/repo/contents/plugin.php' );
		$this->assertStringContainsString( 'ref=master', $result );
	}

	public function test_add_endpoints_readme_method_adds_ref_query_arg(): void {
		$this->set_static_method( 'readme' );
		$result = $this->api->add_endpoints( $this->api, '/repos/owner/repo/contents/readme.txt' );
		$this->assertStringContainsString( 'ref=master', $result );
	}

	public function test_add_endpoints_meta_method_returns_endpoint_unchanged(): void {
		$this->set_static_method( 'meta' );
		$endpoint = '/repos/owner/repo';
		$result   = $this->api->add_endpoints( $this->api, $endpoint );
		$this->assertSame( $endpoint, $result );
	}

	public function test_add_endpoints_tags_method_returns_endpoint_unchanged(): void {
		$this->set_static_method( 'tags' );
		$endpoint = '/repos/owner/repo/tags';
		$result   = $this->api->add_endpoints( $this->api, $endpoint );
		$this->assertSame( $endpoint, $result );
	}

	public function test_add_endpoints_branches_method_adds_per_page(): void {
		$this->set_static_method( 'branches' );
		$result = $this->api->add_endpoints( $this->api, '/repos/owner/repo/branches' );
		$this->assertStringContainsString( 'per_page=100', $result );
	}

	public function test_add_endpoints_with_enterprise_api_prepends_enterprise_base(): void {
		$this->set_static_method( 'meta' );
		$this->type->enterprise_api = 'https://github.example.com/api/v3';

		$result = $this->api->add_endpoints( $this->api, '/repos/owner/repo' );

		$this->assertStringStartsWith( 'https://github.example.com/api/v3', $result );
	}

	public function test_add_endpoints_assets_method_adds_ref_query_arg(): void {
		$this->set_static_method( 'assets' );
		$result = $this->api->add_endpoints( $this->api, '/repos/owner/repo/contents/assets' );
		$this->assertStringContainsString( 'ref=master', $result );
	}

	public function test_add_endpoints_changes_method_adds_ref_query_arg(): void {
		$this->set_static_method( 'changes' );
		$result = $this->api->add_endpoints( $this->api, '/repos/owner/repo/contents/CHANGES.md' );
		$this->assertStringContainsString( 'ref=master', $result );
	}

	public function test_add_endpoints_release_asset_method_returns_endpoint_unchanged(): void {
		$this->set_static_method( 'release_asset' );
		$endpoint = '/repos/owner/repo/releases/latest';
		$result   = $this->api->add_endpoints( $this->api, $endpoint );
		$this->assertSame( $endpoint, $result );
	}

	public function test_add_endpoints_translation_method_returns_endpoint_unchanged(): void {
		$this->set_static_method( 'translation' );
		$endpoint = '/repos/owner/repo/releases';
		$result   = $this->api->add_endpoints( $this->api, $endpoint );
		$this->assertSame( $endpoint, $result );
	}

	public function test_add_endpoints_download_link_method_returns_endpoint_unchanged(): void {
		$this->set_static_method( 'download_link' );
		$endpoint = '/repos/owner/repo/zipball/master';
		$result   = $this->api->add_endpoints( $this->api, $endpoint );
		$this->assertSame( $endpoint, $result );
	}

	public function test_add_endpoints_default_method_returns_endpoint_unchanged(): void {
		$this->set_static_method( 'unknown_method_xyz' );
		$endpoint = '/repos/owner/repo';
		$result   = $this->api->add_endpoints( $this->api, $endpoint );
		$this->assertSame( $endpoint, $result );
	}

	// -------------------------------------------------------------------------
	// remote_install()
	// -------------------------------------------------------------------------

	public function test_remote_install_constructs_github_com_api_download_link(): void {
		$headers = [
			'host'     => 'github.com',
			'uri'      => 'https://github.com/owner/repo',
			'base_uri' => '',
		];
		$install = [
			'git_updater_repo'   => 'owner/repo',
			'git_updater_branch' => 'main',
		];

		$result = $this->api->remote_install( $headers, $install );

		$this->assertStringContainsString( 'api.github.com', $result['download_link'] );
		$this->assertStringContainsString( 'owner/repo/zipball/main', $result['download_link'] );
	}

	public function test_remote_install_with_empty_host_uses_github_com(): void {
		$headers = [
			'host'     => '',
			'uri'      => 'https://github.com/owner/repo',
			'base_uri' => '',
		];
		$install = [
			'git_updater_repo'   => 'owner/repo',
			'git_updater_branch' => 'main',
		];

		$result = $this->api->remote_install( $headers, $install );

		$this->assertStringContainsString( 'api.github.com', $result['download_link'] );
	}

	public function test_remote_install_constructs_enterprise_download_link(): void {
		$headers = [
			'host'     => 'github.example.com',
			'uri'      => 'https://github.example.com/owner/repo',
			'base_uri' => 'https://github.example.com',
		];
		$install = [
			'git_updater_repo'   => 'owner/repo',
			'git_updater_branch' => 'main',
		];

		$result = $this->api->remote_install( $headers, $install );

		$this->assertStringContainsString( 'github.example.com/api/v3', $result['download_link'] );
		$this->assertStringContainsString( 'owner/repo/zipball/main', $result['download_link'] );
	}

	public function test_remote_install_uses_release_asset_uri_directly(): void {
		$release_url = 'https://github.com/owner/repo/releases/download/v1.0.0/plugin.zip';
		$headers     = [
			'host'     => 'github.com',
			'uri'      => $release_url,
			'base_uri' => '',
		];
		$install     = [
			'git_updater_repo'   => 'owner/repo',
			'git_updater_branch' => 'main',
		];

		$result = $this->api->remote_install( $headers, $install );

		$this->assertSame( $release_url, $result['download_link'] );
	}

	/**
	 * A releases/download override on a host that is not authorized for GitHub
	 * credentials is rejected with a WP_Error instead of being used as-is.
	 */
	public function test_remote_install_rejects_release_asset_uri_on_untrusted_host(): void {
		$headers = [
			'host'     => 'github.com',
			'uri'      => 'https://attacker.example.net/releases/download/v1.0.0/plugin.zip',
			'base_uri' => '',
		];
		$install = [
			'git_updater_repo'   => 'owner/repo',
			'git_updater_branch' => 'main',
		];

		$result = $this->api->remote_install( $headers, $install );

		$this->assertInstanceOf( WP_Error::class, $result['error'] );
		$this->assertSame( 'gu_install_host_not_allowed', $result['error']->get_error_code() );
	}

	public function test_remote_install_saves_access_token_when_provided(): void {
		$headers = [
			'host'     => 'github.com',
			'uri'      => 'https://github.com/owner/repo',
			'base_uri' => '',
		];
		$install = [
			'git_updater_repo'        => 'owner/repo',
			'git_updater_branch'      => 'main',
			'github_access_token'     => 'ghp_test_token',
			'repo'                    => 'owner/repo',
			'options'                 => [],
		];

		$result = $this->api->remote_install( $headers, $install );

		$this->assertSame( 'ghp_test_token', $result['options']['owner/repo'] );
	}
}

/**
 * Class Test_GitHub_API_DownloadLink_ReleaseAsset
 *
 * Release asset paths in construct_download_link().
 */
class Test_GitHub_API_DownloadLink_ReleaseAsset extends WP_UnitTestCase {

	/**
	 * @var GitHub_API
	 */
	private GitHub_API $api;

	/**
	 * @var stdClass
	 */
	private stdClass $type;

	public function set_up(): void {
		parent::set_up();
		new Base();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$this->type = $this->make_type();
		$this->api  = new GitHub_API( $this->type );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->install_table();
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'gu_post_construct_download_link' );
		remove_all_filters( 'gu_dev_release_asset' );
		add_filter( 'gu_always_fetch_update', '__return_false' );
		remove_all_filters( 'gu_always_fetch_update' );
		delete_site_option( $this->api->get_cache_key( 'test-plugin' ) );
		parent::tear_down();
	}

	private function make_type(): stdClass {
		$type                 = new stdClass();
		$type->slug           = 'test-plugin';
		$type->git            = 'github';
		$type->type           = 'plugin';
		$type->owner          = 'test-owner';
		$type->branch         = 'master';
		$type->primary_branch = 'master';
		$type->enterprise     = false;
		$type->enterprise_api = null;
		$type->gist_id        = null;
		$type->release_asset  = true;
		$type->newest_tag     = '1.0.0';
		$type->tags           = [ '1.0.0' => 'https://github.com/test-owner/test-plugin/zipball/1.0.0' ];
		$type->branches       = (object) [ 'master' => [] ];
		return $type;
	}

	private function seed_cache( array $data ): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( 'test-plugin' );
		$table->add_entry( 'test-plugin', 'repo_headers', '', strtotime( '+12 hours' ) );
		foreach ( $data as $column => $value ) {
			if ( 'timeout' === $column ) {
				continue;
			}
			$table->add_entry( 'test-plugin', $column, $value );
		}
	}

	// -------------------------------------------------------------------------
	// construct_download_link() — release asset paths
	// -------------------------------------------------------------------------

	/**
	 * A ReleaseAsset header implies a build step: when get_release_assets()
	 * returns false (no-update gate fires), construct_download_link() on the
	 * primary branch returns an empty string so the update fails rather than
	 * falling back to unbuilt source.
	 */
	public function test_construct_download_link_returns_empty_when_release_assets_unavailable(): void {
		// Seed release_assets with a message object so validate_response returns true → get_api_release_assets returns false.
		$no_assets          = new stdClass();
		$no_assets->message = 'No release assets found';
		$this->seed_cache( [ 'release_assets' => $no_assets ] );

		$result = $this->api->construct_download_link();

		// Update fails with an empty download link.
		$this->assertSame( '', $result );
	}

	/**
	 * When release_assets has a single asset entry,
	 * construct_download_link() returns its URL.
	 */
	public function test_construct_download_link_returns_release_asset_url(): void {
		$cached_url = 'https://github.com/test-owner/test-plugin/releases/download/v1.0.0/plugin.zip';
		$this->seed_cache(
			[
				'release_assets' => [
					'assets'     => [ '1.0.0' => $cached_url ],
					'dev_assets' => [],
				],
			]
		);

		$result = $this->api->construct_download_link();

		$this->assertSame( $cached_url, $result );
	}

	/**
	 * When release_assets is in cache but release_asset_download is not,
	 * construct_download_link() returns an empty string so the primary-branch
	 * update fails instead of falling through to the zipball.
	 */
	public function test_construct_download_link_calls_redirect_when_no_cached_download(): void {
		$this->seed_cache(
			[
				'release_assets' => [
					'assets'     => [],
					'dev_assets' => [],
				],
			]
		);

		$result = $this->api->construct_download_link();

		// Update fails with an empty download link.
		$this->assertSame( '', $result );
	}

	/**
	 * When release_assets resolves to an empty assets array, a previously cached
	 * release_asset_download must not be overwritten with a falsy value, and the
	 * primary-branch update fails with an empty download link rather than falling
	 * through to the zipball.
	 */
	public function test_construct_download_link_does_not_clobber_cached_release_asset_download(): void {
		$cached_url = 'https://github.com/test-owner/test-plugin/releases/download/v1.0.0/plugin.zip';
		$this->seed_cache(
			[
				'release_asset_download' => $cached_url,
				'release_assets'         => [
					'assets'     => [],
					'dev_assets' => [],
				],
			]
		);

		$result = $this->api->construct_download_link();

		// Update fails with an empty download link.
		$this->assertSame( '', $result );

		$cache = $this->api->get_repo_cache( 'test-plugin' );
		$this->assertSame( $cached_url, $cache['release_asset_download'] );
	}

	/**
	 * When gu_dev_release_asset filter returns true and the dev asset version is
	 * newer than the stable asset version, the dev asset URL is selected (lines 171-174).
	 * The call ultimately returns false because construct_download_link exits
	 * via exit_no_update (no gu_always_fetch_update filter set).
	 */
	public function test_construct_download_link_uses_dev_asset_when_dev_release_asset_filter_true(): void {
		$stable_url = 'https://github.com/test-owner/test-plugin/releases/download/v1.0.0/plugin.zip';
		$dev_url    = 'https://github.com/test-owner/test-plugin/releases/download/v2.0.0-beta1/plugin-beta.zip';

		$this->seed_cache(
			[
				'release_assets' => [
					'assets'     => [ '1.0.0' => $stable_url ],
					'dev_assets' => [ '2.0.0-beta1' => $dev_url ],
				],
			]
		);

		add_filter( 'gu_dev_release_asset', '__return_true' );

		$result = $this->api->construct_download_link();

		$this->assertSame(
			'https://github.com/test-owner/test-plugin/releases/download/v2.0.0-beta1/plugin-beta.zip',
			$result
		);
	}

	/**
	 * The gu_dev_release_asset filter means "use the dev release asset only when
	 * its version is greater than the stable release asset version." When the dev
	 * version is NOT greater (e.g. a pre-release of the same base version), the
	 * stable release asset must be selected.
	 */
	public function test_construct_download_link_uses_stable_asset_when_dev_not_newer(): void {
		$stable_url = 'https://github.com/test-owner/test-plugin/releases/download/v2.0.0/plugin.zip';
		$dev_url    = 'https://github.com/test-owner/test-plugin/releases/download/v2.0.0-beta1/plugin-beta.zip';

		$this->seed_cache(
			[
				'release_assets' => [
					'assets'     => [ '2.0.0' => $stable_url ],
					'dev_assets' => [ '2.0.0-beta1' => $dev_url ],
				],
			]
		);

		add_filter( 'gu_dev_release_asset', '__return_true' );

		$result = $this->api->construct_download_link();

		// version_compare('2.0.0', '2.0.0-beta1', '<') is false — a final release
		// outranks a pre-release of the same version, so the stable asset wins.
		$this->assertSame( $stable_url, $result );
	}

	/**
	 * A release-asset repo on the primary branch with the dev filter active must
	 * resolve to the dev release asset, not the primary-branch zipball.
	 */
	public function test_construct_download_link_primary_branch_dev_filter_returns_dev_asset(): void {
		$stable_url = 'https://github.com/test-owner/test-plugin/releases/download/v1.0.0/plugin.zip';
		$dev_url    = 'https://github.com/test-owner/test-plugin/releases/download/v2.0.0-beta1/plugin-beta.zip';

		$this->seed_cache(
			[
				'release_assets' => [
					'assets'     => [ '1.0.0' => $stable_url ],
					'dev_assets' => [ '2.0.0-beta1' => $dev_url ],
				],
			]
		);

		// Repo is on the primary branch, as in the reported consumer scenario.
		$this->type->branch         = 'master';
		$this->type->primary_branch = 'master';
		$this->type->branches       = (object) [ 'master' => [], 'develop' => [] ];

		add_filter( 'gu_dev_release_asset', '__return_true' );

		$result = $this->api->construct_download_link();

		$this->assertSame( $dev_url, $result );
	}

	/**
	 * A release-asset repo on the primary branch WITHOUT the dev filter must
	 * resolve to the stable release asset, not the primary-branch zipball.
	 */
	public function test_construct_download_link_primary_branch_returns_stable_asset(): void {
		$stable_url = 'https://github.com/test-owner/test-plugin/releases/download/v1.0.0/plugin.zip';
		$dev_url    = 'https://github.com/test-owner/test-plugin/releases/download/v2.0.0-beta1/plugin-beta.zip';

		$this->seed_cache(
			[
				'release_assets' => [
					'assets'     => [ '1.0.0' => $stable_url ],
					'dev_assets' => [ '2.0.0-beta1' => $dev_url ],
				],
			]
		);

		$this->type->branch         = 'master';
		$this->type->primary_branch = 'master';
		$this->type->branches       = (object) [ 'master' => [], 'develop' => [] ];

		$result = $this->api->construct_download_link();

		$this->assertSame( $stable_url, $result );
	}

	/**
	 * When the target is a specific tag that matches the newest release asset version,
	 * construct_download_link() returns the release asset URL from cache.
	 */
	public function test_construct_download_link_returns_tag_specific_release_asset_url(): void {
		$tag_url = 'https://github.com/test-owner/test-plugin/releases/download/v1.2.3/plugin.zip';

		// Seed cache with release assets where 1.2.3 is the newest.
		$this->seed_cache(
			[
				'release_assets' => [
					'assets'     => [ '1.2.3' => $tag_url, '1.0.0' => 'https://example.com/1.0.0.zip' ],
					'dev_assets' => [],
				],
			]
		);

		// Update type to have 1.2.3 as newest tag.
		$this->type->newest_tag = '1.2.3';

		$result = $this->api->construct_download_link( '1.2.3' );

		// Tag matches newest release asset version, so it gets the release asset URL.
		$this->assertSame( $tag_url, $result );
	}

	/**
	 * When the target is a specific tag that does NOT match the newest release asset version,
	 * construct_download_link() falls through to zipball URL.
	 */
	public function test_construct_download_link_returns_zipball_for_non_matching_tag(): void {
		$tag_url = 'https://github.com/test-owner/test-plugin/releases/download/v1.2.3/plugin.zip';

		// Seed cache with release assets where 1.2.3 is the newest.
		$this->seed_cache(
			[
				'release_assets' => [
					'assets'     => [ '1.2.3' => $tag_url, '1.0.0' => 'https://example.com/1.0.0.zip' ],
					'dev_assets' => [],
				],
			]
		);

		// Update type to have 1.2.3 as newest tag.
		$this->type->newest_tag = '1.2.3';

		// Request tag 1.0.0 which does NOT match the newest release asset version (1.2.3).
		$result = $this->api->construct_download_link( '1.0.0' );

		// Tag doesn't match newest release asset version, so it gets zipball URL.
		$this->assertSame( 'https://api.github.com/repos/test-owner/test-plugin/zipball/1.0.0', $result );
	}

	/**
	 * A tag-specific release asset must not overwrite the primary
	 * release_asset_download cache, which is reserved for the latest release.
	 */
	public function test_construct_download_link_does_not_cache_tag_specific_asset_as_latest(): void {
		$tag_url = 'https://github.com/test-owner/test-plugin/releases/download/v1.2.3/plugin.zip';

		// Seed cache with release assets where 1.2.3 is the newest.
		$this->seed_cache(
			[
				'release_assets' => [
					'assets'     => [ '1.2.3' => $tag_url ],
					'dev_assets' => [],
				],
			]
		);

		// Update type to have 1.2.3 as newest tag.
		$this->type->newest_tag = '1.2.3';

		$this->api->construct_download_link( '1.2.3' );

		$cache = $this->api->get_repo_cache( 'test-plugin' );
		if ( is_array( $cache ) ) {
			// Tag-specific assets should not be cached as release_asset_download.
			$this->assertEmpty( $cache['release_asset_download'] ?? null );
		} else {
			$this->assertTrue( true ); // No cache row means nothing was cached.
		}
	}

	/**
	 * A tag equal to the newest release asset version resolves to that asset
	 * URL via the cached data (no HTTP round-trip).
	 * Covers GitHub_API.php:237-240.
	 */
	public function test_resolve_release_asset_returns_asset_url_for_newest_tag(): void {
		$type         = $this->make_type();
		$type->branch = '1.0.0';

		// Seed release_assets so get_newest_release_asset_version() returns
		// '1.0.0' and get_release_asset_url_for_version() finds the URL.
		$download_url = 'https://example.com/stable-1.0.0.zip';
		$this->seed_cache(
			[
				'release_assets' => [
					'assets'     => [ '1.0.0' => $download_url ],
					'dev_assets' => [],
				],
			]
		);

		$rm = new ReflectionMethod( $this->api, 'resolve_release_asset' );
		PHP_VERSION_ID < 80100 && $rm->setAccessible( true );

		// '1.0.0' is not a branch (branches only holds 'master') → is_tag_target()
		// is true; it equals the newest release asset version → returns the cached URL.
		$this->assertSame( $download_url, $rm->invoke( $this->api, '1.0.0' ) );
	}
}

/**
 * Class Test_GitHub_API_DownloadLink_CacheTags
 *
 * construct_download_link() reading tags/newest_tag from the repo cache
 * for non-fetch callers with a stale (unhydrated) repo object.
 */
class Test_GitHub_API_DownloadLink_CacheTags extends WP_UnitTestCase {

	/**
	 * @var GitHub_API
	 */
	private GitHub_API $api;

	/**
	 * @var stdClass
	 */
	private stdClass $type;

	public function set_up(): void {
		parent::set_up();
		new Base();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->install_table();
		$this->type = $this->make_stale_type();
		$this->api  = new GitHub_API( $this->type );
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'gu_dev_release_asset' );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( 'test-plugin' );
		parent::tear_down();
	}

	/**
	 * Unhydrated repo object as constructed by non-fetch callers:
	 * no tags, sentinel newest_tag.
	 */
	private function make_stale_type(): stdClass {
		$type                 = new stdClass();
		$type->slug           = 'test-plugin';
		$type->git            = 'github';
		$type->type           = 'plugin';
		$type->owner          = 'test-owner';
		$type->branch         = 'master';
		$type->primary_branch = 'master';
		$type->enterprise     = false;
		$type->enterprise_api = null;
		$type->gist_id        = null;
		$type->release_asset  = false;
		$type->newest_tag     = '0.0.0';
		$type->tags           = [];
		$type->branches       = (object) [ 'master' => [] ];
		return $type;
	}

	private function seed_cache( array $data ): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( 'test-plugin' );
		$table->add_entry( 'test-plugin', 'repo_headers', '', strtotime( '+12 hours' ) );
		foreach ( $data as $column => $value ) {
			$table->add_entry( 'test-plugin', $column, $value );
		}
	}

	/**
	 * Stale type + cached tags/newest_tag → default call resolves the cached
	 * newest tag, not the branch name.
	 */
	public function test_cached_tags_and_newest_tag_used_when_type_stale(): void {
		$this->seed_cache(
			[
				'tags'       => [ '1.0.0', '1.2.0' ],
				'newest_tag' => '1.2.0',
			]
		);

		$result = $this->api->construct_download_link();

		$this->assertSame( 'https://api.github.com/repos/test-owner/test-plugin/zipball/1.2.0', $result );
	}

	/**
	 * Stale type + release_asset config + cached release assets → the release
	 * asset URL is returned, proving hydration fixes the use_release_asset() gate.
	 */
	public function test_release_asset_resolved_for_stale_type_via_cache(): void {
		$this->type->release_asset = true;
		$cached_url                = 'https://github.com/test-owner/test-plugin/releases/download/v1.2.0/plugin.zip';
		$this->seed_cache(
			[
				'tags'           => [ '1.0.0', '1.2.0' ],
				'newest_tag'     => '1.2.0',
				'release_assets' => [
					'assets'     => [ '1.2.0' => $cached_url ],
					'dev_assets' => [],
				],
			]
		);

		$result = $this->api->construct_download_link();

		$this->assertSame( $cached_url, $result );
	}

	/**
	 * Cache has tags but no newest_tag entry → newest derived from the tag
	 * list via version_compare.
	 */
	public function test_newest_derived_from_cached_tags_when_newest_tag_missing(): void {
		$this->seed_cache(
			[
				'tags' => [ '1.0.0', '2.5.0', '1.9.0' ],
			]
		);

		$result = $this->api->construct_download_link();

		$this->assertSame( 'https://api.github.com/repos/test-owner/test-plugin/zipball/2.5.0', $result );
	}

	/**
	 * Cache tags holding the 'No tags found' error message are treated as
	 * no tags → endpoint falls back to the target branch.
	 */
	public function test_no_tags_found_message_treated_as_no_tags(): void {
		$no_tags          = new stdClass();
		$no_tags->message = 'No tags found';
		$this->seed_cache(
			[
				'tags'       => $no_tags,
				'newest_tag' => '1.2.0',
			]
		);

		$result = $this->api->construct_download_link();

		$this->assertSame( 'https://api.github.com/repos/test-owner/test-plugin/zipball/master', $result );
	}

	/**
	 * No cache row → falls back to the $this->type values (regression guard).
	 */
	public function test_no_cache_row_falls_back_to_type_values(): void {
		$this->type->newest_tag = '1.0.0';
		$this->type->tags       = [ '1.0.0' => 'https://github.com/test-owner/test-plugin/zipball/1.0.0' ];

		$result = $this->api->construct_download_link();

		$this->assertSame( 'https://api.github.com/repos/test-owner/test-plugin/zipball/1.0.0', $result );
	}

	/**
	 * Tag rollback with release assets: a tag matching the newest release
	 * asset version gets the asset URL; other tags get their zipball URL.
	 */
	public function test_tag_rollback_with_cached_release_assets(): void {
		$this->type->release_asset = true;
		$asset_url                 = 'https://github.com/test-owner/test-plugin/releases/download/v1.2.0/plugin.zip';
		$this->seed_cache(
			[
				'tags'           => [ '1.0.0', '1.2.0' ],
				'newest_tag'     => '1.2.0',
				'release_assets' => [
					'assets'     => [ '1.2.0' => $asset_url ],
					'dev_assets' => [],
				],
			]
		);

		$this->assertSame( $asset_url, $this->api->construct_download_link( '1.2.0' ) );
		$this->assertSame(
			'https://api.github.com/repos/test-owner/test-plugin/zipball/1.0.0',
			$this->api->construct_download_link( '1.0.0' )
		);
	}

	/**
	 * Hydration guard: a repo object already holding a real newest_tag
	 * (fetch context) is not overwritten by the cached value, even though
	 * the cached value drives the endpoint.
	 */
	public function test_hydration_does_not_overwrite_fresh_newest_tag(): void {
		$this->type->newest_tag = '2.0.0';
		$this->type->tags       = [ '2.0.0' => 'https://github.com/test-owner/test-plugin/zipball/2.0.0' ];
		$this->seed_cache(
			[
				'tags'       => [ '1.0.0', '1.2.0' ],
				'newest_tag' => '1.2.0',
			]
		);

		$result = $this->api->construct_download_link();

		$this->assertSame( '2.0.0', $this->type->newest_tag );
		$this->assertSame( 'https://api.github.com/repos/test-owner/test-plugin/zipball/1.2.0', $result );
	}

	/**
	 * Cache reads ignore expiration: an expired cache row still supplies
	 * tag data to construct_download_link().
	 */
	public function test_expired_cache_still_supplies_tag_data(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( 'test-plugin' );
		$table->add_entry( 'test-plugin', 'repo_headers', '', strtotime( '-1 hour' ) );
		$table->add_entry( 'test-plugin', 'tags', [ '1.0.0', '1.2.0' ] );
		$table->add_entry( 'test-plugin', 'newest_tag', '1.2.0' );

		$result = $this->api->construct_download_link();

		$this->assertSame( 'https://api.github.com/repos/test-owner/test-plugin/zipball/1.2.0', $result );
	}
}

/**
 * Class Test_GitHub_API_Settings
 *
 * Covers all settings output and registration methods in GitHub_API.
 */
class Test_GitHub_API_Settings extends WP_UnitTestCase {

	private GitHub_API $api;
	private stdClass $type;

	public function set_up(): void {
		parent::set_up();
		Base::$options = [];
		delete_site_option( 'git_updater' );
		new Base();
		$this->type = github_api_make_type();
		$this->api  = new GitHub_API( $this->type );
	}

	public function tear_down(): void {
		remove_all_filters( 'gu_add_settings_subtabs' );
		remove_all_filters( 'gu_add_repo_setting_field' );
		remove_all_actions( 'gu_add_settings' );
		remove_all_actions( 'gu_add_install_settings_fields' );
		Base::$options = [];
		delete_site_option( 'git_updater' );
		parent::tear_down();
	}

	public function test_add_settings_subtab_adds_github_to_subtabs_filter(): void {
		$subtabs = apply_filters( 'gu_add_settings_subtabs', [] );
		$this->assertArrayHasKey( 'github', $subtabs );
	}

	public function test_add_settings_registers_access_token_section(): void {
		global $wp_settings_sections;

		$this->api->add_settings( [ 'github_private' => false, 'github_enterprise' => false ] );

		$this->assertArrayHasKey( 'github_access_token', $wp_settings_sections['git_updater_github_install_settings'] ?? [] );
	}

	public function test_add_settings_registers_private_section_when_auth_required(): void {
		global $wp_settings_sections;

		$this->api->add_settings( [ 'github_private' => true, 'github_enterprise' => false ] );

		$this->assertArrayHasKey( 'github_id', $wp_settings_sections['git_updater_github_install_settings'] ?? [] );
	}

	public function test_add_settings_does_not_register_private_section_when_not_required(): void {
		global $wp_settings_sections;

		if ( isset( $wp_settings_sections['git_updater_github_install_settings']['github_id'] ) ) {
			unset( $wp_settings_sections['git_updater_github_install_settings']['github_id'] );
		}

		$this->api->add_settings( [ 'github_private' => false, 'github_enterprise' => false ] );

		$this->assertArrayNotHasKey( 'github_id', $wp_settings_sections['git_updater_github_install_settings'] ?? [] );
	}

	public function test_github_oauth_connect_field_visible_when_no_access_token(): void {
		global $wp_settings_fields;

		delete_site_option( 'git_updater' );
		Base::$options = [];
		API::$options  = [];

		$this->api->add_settings( [ 'github_private' => false, 'github_enterprise' => false ] );

		$field = $wp_settings_fields['git_updater_github_install_settings']['github_access_token']['github_oauth_connect'] ?? null;
		$this->assertNotNull( $field );
		$class = $field['args']['class'] ?? '';
		$this->assertStringNotContainsString( 'hidden', $class );
	}

	public function test_github_oauth_connect_field_hidden_when_pat_only(): void {
		global $wp_settings_fields;

		$options = [ 'github_access_token' => 'manual_pat' ];
		update_site_option( 'git_updater', $options );
		Base::$options = $options;
		API::$options  = $options;

		$this->api->add_settings( [ 'github_private' => false, 'github_enterprise' => false ] );

		$field = $wp_settings_fields['git_updater_github_install_settings']['github_access_token']['github_oauth_connect'] ?? null;
		$this->assertNotNull( $field );
		$this->assertArrayHasKey( 'class', $field['args'] );
		$this->assertStringContainsString( 'hidden', $field['args']['class'] );
	}

	public function test_github_oauth_connect_field_visible_when_oauth_token_set(): void {
		global $wp_settings_fields;

		$options = [ 'github_access_token' => 'oauth_tok', 'github_is_oauth_token' => 'oauth' ];
		update_site_option( 'git_updater', $options );
		Base::$options = $options;
		API::$options  = $options;

		$this->api->add_settings( [ 'github_private' => false, 'github_enterprise' => false ] );

		$field = $wp_settings_fields['git_updater_github_install_settings']['github_access_token']['github_oauth_connect'] ?? null;
		$this->assertNotNull( $field );
		$class = $field['args']['class'] ?? '';
		$this->assertStringNotContainsString( 'hidden', $class );

		delete_site_option( 'git_updater' );
		Base::$options = [];
		API::$options  = [];
	}

	public function test_github_access_token_field_hidden_when_oauth_token_set(): void {
		global $wp_settings_fields;

		$options = [ 'github_access_token' => 'oauth_tok', 'github_is_oauth_token' => 'oauth' ];
		update_site_option( 'git_updater', $options );
		Base::$options = $options;
		API::$options  = $options;

		$this->api->add_settings( [ 'github_private' => false, 'github_enterprise' => false ] );

		$field = $wp_settings_fields['git_updater_github_install_settings']['github_access_token']['github_access_token'] ?? null;
		$this->assertNotNull( $field );
		$this->assertArrayHasKey( 'class', $field['args'] );
		$this->assertStringContainsString( 'hidden', $field['args']['class'] );

		delete_site_option( 'git_updater' );
		Base::$options = [];
		API::$options  = [];
	}

	public function test_github_access_token_field_visible_when_no_oauth_token(): void {
		global $wp_settings_fields;

		delete_site_option( 'git_updater' );
		Base::$options = [];
		API::$options  = [];

		$this->api->add_settings( [ 'github_private' => false, 'github_enterprise' => false ] );

		$field = $wp_settings_fields['git_updater_github_install_settings']['github_access_token']['github_access_token'] ?? null;
		$this->assertNotNull( $field );
		$class = $field['args']['class'] ?? '';
		$this->assertStringNotContainsString( 'hidden', $class );
	}

	public function test_add_repo_setting_field_returns_correct_page(): void {
		$result = $this->api->add_repo_setting_field();
		$this->assertSame( 'git_updater_github_install_settings', $result['page'] );
	}

	public function test_add_repo_setting_field_returns_correct_section(): void {
		$result = $this->api->add_repo_setting_field();
		$this->assertSame( 'github_id', $result['section'] );
	}

	public function test_add_repo_setting_field_returns_callable_callback(): void {
		$result = $this->api->add_repo_setting_field();
		$this->assertIsCallable( $result['callback_method'] );
	}

	public function test_print_section_github_info_outputs_help_text(): void {
		ob_start();
		$this->api->print_section_github_info();
		$output = ob_get_clean();
		$this->assertStringContainsString( 'GitHub Access Token', $output );
	}

	public function test_print_section_github_access_token_outputs_text_and_icon(): void {
		ob_start();
		$this->api->print_section_github_access_token();
		$output = ob_get_clean();
		$this->assertStringContainsString( 'Access Token', $output );
		$this->assertStringContainsString( 'github-logo.svg', $output );
	}

	public function test_add_install_settings_fields_registers_github_access_token_field(): void {
		global $wp_settings_fields;

		$this->api->add_install_settings_fields( 'plugin' );

		$this->assertArrayHasKey( 'github_access_token', $wp_settings_fields['git_updater_install_plugin']['plugin'] ?? [] );
	}

	public function test_github_access_token_outputs_password_input(): void {
		ob_start();
		$this->api->github_access_token();
		$output = ob_get_clean();
		$this->assertStringContainsString( 'github_access_token', $output );
		$this->assertStringContainsString( 'type="password"', $output );
	}

	public function test_github_remove_token_field_hidden_when_no_token(): void {
		global $wp_settings_fields;

		delete_site_option( 'git_updater' );
		Base::$options = [];
		API::$options  = [];

		$this->api->add_settings( [ 'github_private' => false, 'github_enterprise' => false ] );

		$field = $wp_settings_fields['git_updater_github_install_settings']['github_access_token']['github_remove_token'] ?? null;
		$this->assertNotNull( $field );
		$this->assertStringContainsString( 'hidden', $field['args']['class'] );
	}

	public function test_github_remove_token_field_hidden_when_oauth_token(): void {
		global $wp_settings_fields;

		$options = [ 'github_access_token' => 'oauth_tok', 'github_is_oauth_token' => 'oauth' ];
		update_site_option( 'git_updater', $options );
		Base::$options = $options;
		API::$options  = $options;

		$this->api->add_settings( [ 'github_private' => false, 'github_enterprise' => false ] );

		$field = $wp_settings_fields['git_updater_github_install_settings']['github_access_token']['github_remove_token'] ?? null;
		$this->assertNotNull( $field );
		$this->assertStringContainsString( 'hidden', $field['args']['class'] );

		delete_site_option( 'git_updater' );
		Base::$options = [];
		API::$options  = [];
	}

	public function test_github_remove_token_field_visible_when_pat_only(): void {
		global $wp_settings_fields;

		$options = [ 'github_access_token' => 'manual_pat' ];
		update_site_option( 'git_updater', $options );
		Base::$options = $options;
		API::$options  = $options;

		$this->api->add_settings( [ 'github_private' => false, 'github_enterprise' => false ] );

		$field = $wp_settings_fields['git_updater_github_install_settings']['github_access_token']['github_remove_token'] ?? null;
		$this->assertNotNull( $field );
		$this->assertStringNotContainsString( 'hidden', $field['args']['class'] );

		delete_site_option( 'git_updater' );
		Base::$options = [];
		API::$options  = [];
	}

	// -------------------------------------------------------------------------
	// resolve_release_asset() — branch target never uses a release asset
	// -------------------------------------------------------------------------

	/**
	 * A non-primary, non-tag branch target must never resolve to a release asset.
	 * Covers GitHub_API.php:245-246 — the early `return ''` before any API call.
	 */
	public function test_resolve_release_asset_returns_empty_for_branch_target(): void {
		$type                 = new stdClass();
		$type->slug           = 'test-plugin';
		$type->git            = 'github';
		$type->type           = 'plugin';
		$type->owner          = 'test-owner';
		$type->branch         = 'feature';
		$type->primary_branch = 'master';
		$type->enterprise     = false;
		$type->enterprise_api = null;
		$type->gist_id        = null;
		$type->branches       = [ 'master' => 'x', 'feature' => 'y' ];

		$api = new GitHub_API( $type );
		$rm  = new ReflectionMethod( $api, 'resolve_release_asset' );
		PHP_VERSION_ID < 80100 && $rm->setAccessible( true );

		// 'feature' is a branch (present in $type->branches), so is_tag_target() is
		// false and the function returns '' without any HTTP/release-asset lookup.
		$this->assertSame( '', $rm->invoke( $api, 'feature' ) );
	}

	/**
	 * A tag that isn't the newest release asset falls through to the zipball
	 * branch (returns ''). Covers GitHub_API.php:241-242.
	 */
	public function test_resolve_release_asset_returns_empty_for_non_newest_tag(): void {
		$type                 = new stdClass();
		$type->slug           = 'test-plugin';
		$type->git            = 'github';
		$type->type           = 'plugin';
		$type->owner          = 'test-owner';
		$type->branch         = '1.0.0';
		$type->primary_branch = 'master';
		$type->enterprise     = false;
		$type->enterprise_api = null;
		$type->gist_id        = null;
		$type->branches       = [ 'master' => 'x' ];

		// Force get_release_assets() to return an empty array so
		// get_newest_release_asset_version() returns '' and the tag never matches.
		add_filter( 'pre_http_request', static function () {
			return [
				'response' => [ 'code' => 200 ],
				'body'     => wp_json_encode( [] ),
				'headers'  => [],
			];
		}, 10, 3 );

		$api = new GitHub_API( $type );
		$rm  = new ReflectionMethod( $api, 'resolve_release_asset' );
		PHP_VERSION_ID < 80100 && $rm->setAccessible( true );

		// '1.0.0' is not a branch → is_tag_target() is true, but it doesn't match
		// the (empty) newest release asset version, so it returns '' (zipball).
		$this->assertSame( '', $rm->invoke( $api, '1.0.0' ) );
	}
}
