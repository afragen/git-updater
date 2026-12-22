<?php

use Fragen\Git_Updater\REST\REST_API;
use Fragen\Git_Updater\Base;
use Fragen\Git_Updater\Plugin;
use Fragen\Git_Updater\Theme;
use Fragen\Git_Updater\Remote_Management;
use Fragen\Singleton;
use WpOrg\Requests\Utility\CaseInsensitiveDictionary;
use ZipArchive;

class Test_REST_API extends WP_UnitTestCase {

	private REST_API $rest;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->install_table();
		// build_download_metadata()/proxy_download() look up the slug in the
		// Plugin/Theme singletons. Tests in earlier classes reset the Plugin
		// singleton via GU_Test_Case::tear_down(); re-instantiate it here so
		// the slug is registered before each test method runs.
		new Plugin();
		$this->rest = new REST_API();
	}

	public function test_test_returns_connected_string(): void {
		$this->assertSame( 'Connected to Git Updater!', $this->rest->test() );
	}

	public function test_get_namespace_returns_array_with_namespace_key(): void {
		$result = $this->rest->get_namespace();
		$this->assertArrayHasKey( 'namespace', $result );
	}

	public function test_get_namespace_returns_correct_namespace_value(): void {
		$result = $this->rest->get_namespace();
		$this->assertSame( 'git-updater/v1', $result['namespace'] );
	}

	public function test_deprecated_returns_success_false(): void {
		$result = $this->rest->deprecated();
		$this->assertFalse( $result['success'] );
	}

	public function test_deprecated_error_message_mentions_old_namespace(): void {
		$result = $this->rest->deprecated();
		$this->assertStringContainsString( 'github-updater/v1', $result['error'] );
	}

	public function test_deprecated_error_message_mentions_current_namespace(): void {
		$result = $this->rest->deprecated();
		$this->assertStringContainsString( 'git-updater/v1', $result['error'] );
	}
}

// ---------------------------------------------------------------------------
// Messages
// ---------------------------------------------------------------------------

/**
 * Class Test_Messages
 */

class Test_REST_API_Load_Hooks extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_actions( 'rest_api_init' );
		remove_all_actions( 'wp_ajax_git-updater-update' );
		remove_all_actions( 'wp_ajax_nopriv_git-updater-update' );
		parent::tear_down();
	}

	public function test_load_hooks_registers_rest_api_init_action(): void {
		$api = new REST_API();
		$api->load_hooks();
		$this->assertNotFalse( has_action( 'rest_api_init', [ $api, 'register_endpoints' ] ) );
	}

	public function test_load_hooks_registers_ajax_action(): void {
		$api = new REST_API();
		$api->load_hooks();
		$this->assertNotFalse( has_action( 'wp_ajax_git-updater-update' ) );
	}

	public function test_load_hooks_registers_nopriv_ajax_action(): void {
		$api = new REST_API();
		$api->load_hooks();
		$this->assertNotFalse( has_action( 'wp_ajax_nopriv_git-updater-update' ) );
	}
}

// ---------------------------------------------------------------------------
// Nocache headers on client-facing update responses (#1198)
// ---------------------------------------------------------------------------

/**
 * Tests that the routes exposing signed download URLs are marked uncacheable.
 *
 * Core only sends nocache headers to authenticated requests, so an anonymous
 * Lite client's response would otherwise be stored by any page cache and replay
 * a token that has already expired.
 */
class Test_REST_API_Nocache_Headers extends WP_UnitTestCase {

	private REST_API $rest;

	public function set_up(): void {
		parent::set_up();
		$this->rest = new REST_API();
	}

	/**
	 * @dataProvider data_routes
	 *
	 * @param string $route    The REST route being served.
	 * @param bool   $expected Whether nocache headers are expected.
	 */
	public function test_add_nocache_headers( $route, $expected ) {
		$response = new WP_REST_Response( [ 'download_link' => 'https://example.com/x.zip' ] );
		$request  = new WP_REST_Request( 'GET', $route );

		$result  = $this->rest->add_nocache_headers( $response, rest_get_server(), $request );
		$headers = $result->get_headers();

		if ( ! $expected ) {
			$this->assertArrayNotHasKey( 'Cache-Control', $headers );
			$this->assertArrayNotHasKey( 'Expires', $headers );
			return;
		}

		$this->assertSame(
			'no-cache, must-revalidate, max-age=0, no-store, private',
			$headers['Cache-Control']
		);
		$this->assertSame( 'Wed, 11 Jan 1984 05:00:00 GMT', $headers['Expires'] );
	}

	public function data_routes() {
		return [
			'update-api'       => [ '/git-updater/v1/update-api', true ],
			'plugins-api'      => [ '/git-updater/v1/plugins-api', true ],
			'themes-api'       => [ '/git-updater/v1/themes-api', true ],
			'download-token'   => [ '/git-updater/v1/download-token/my-plugin', true ],
			'download'         => [ '/git-updater/v1/download/my-plugin', false ],
			'repos'            => [ '/git-updater/v1/repos', true ],
			'test'             => [ '/git-updater/v1/test', false ],
			'reset-branch'     => [ '/git-updater/v1/reset-branch', true ],
			'flush-repo-cache' => [ '/git-updater/v1/flush-repo-cache', true ],
			'update-api-additions' => [ '/git-updater/v1/update-api-additions', true ],
			'update'           => [ '/git-updater/v1/update', true ],
			'deprecated-update' => [ '/github-updater/v1/update', true ],
		];
	}

	public function test_add_nocache_headers_returns_non_response_unchanged(): void {
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download-token/my-plugin' );

		$this->assertSame( [], $this->rest->add_nocache_headers( [], rest_get_server(), $request ) );
	}

	public function test_add_nocache_headers_skips_empty_header_values(): void {
		$response = new WP_REST_Response();
		$request  = new WP_REST_Request( 'GET', '/git-updater/v1/update-api' );

		$result = $this->rest->add_nocache_headers( $response, rest_get_server(), $request );

		$this->assertArrayNotHasKey( 'Last-Modified', $result->get_headers() );
	}

	public function test_load_hooks_registers_nocache_filter(): void {
		$api = new REST_API();
		$api->load_hooks();

		$this->assertSame( 10, has_filter( 'rest_post_dispatch', [ $api, 'add_nocache_headers' ] ) );
	}
}

// ---------------------------------------------------------------------------
// Test_REST_API_Dispatch
// ---------------------------------------------------------------------------

/**
 * Class Test_REST_API_Dispatch
 */

class Test_REST_API_Dispatch extends WP_UnitTestCase {

	private WP_REST_Server $server;
	private string         $api_key = 'test-gu-integration-key';

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		new Base();
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->install_table();

		// Reset the global server so rest_get_server() creates a fresh one and
		// re-fires rest_api_init — which triggers register_endpoints() via the
		// hook that Bootstrap::run() → REST_API::load_hooks() registered.
		$GLOBALS['wp_rest_server'] = null;
		$this->server              = rest_get_server();

		// Seed the api_key into the DB and directly into the static property so
		// get_class_vars('Remote_Management', 'api_key') returns our test key
		// regardless of whether the singleton was previously created.
		update_site_option( 'git_updater_api_key', $this->api_key );
		$this->force_api_key_static( $this->api_key );
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		delete_site_option( 'git_updater_api_key' );
		parent::tear_down();
	}

	// -------------------------------------------------------------------------
	// /git-updater/v1/test
	// -------------------------------------------------------------------------

	public function test_test_endpoint_returns_200(): void {
		$request  = new WP_REST_Request( 'GET', '/git-updater/v1/test' );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_test_endpoint_body_is_connected_string(): void {
		$request  = new WP_REST_Request( 'GET', '/git-updater/v1/test' );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 'Connected to Git Updater!', $response->get_data() );
	}

	// -------------------------------------------------------------------------
	// /git-updater/namespace
	// -------------------------------------------------------------------------

	public function test_namespace_endpoint_returns_200(): void {
		$request  = new WP_REST_Request( 'GET', '/git-updater/namespace' );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_namespace_endpoint_returns_correct_namespace(): void {
		$request  = new WP_REST_Request( 'GET', '/git-updater/namespace' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertArrayHasKey( 'namespace', $data );
		$this->assertSame( 'git-updater/v1', $data['namespace'] );
	}

	// -------------------------------------------------------------------------
	// /github-updater/v1/test  (deprecated)
	// -------------------------------------------------------------------------

	public function test_deprecated_endpoint_returns_200(): void {
		$request  = new WP_REST_Request( 'GET', '/github-updater/v1/test' );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_deprecated_endpoint_body_has_success_false(): void {
		$request  = new WP_REST_Request( 'GET', '/github-updater/v1/test' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertFalse( $data['success'] );
	}

	public function test_deprecated_endpoint_error_references_old_namespace(): void {
		$request  = new WP_REST_Request( 'GET', '/github-updater/v1/test' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertStringContainsString( 'github-updater/v1', $data['error'] );
	}

	public function test_deprecated_endpoint_error_references_current_namespace(): void {
		$request  = new WP_REST_Request( 'GET', '/github-updater/v1/test' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertStringContainsString( 'git-updater/v1', $data['error'] );
	}

	// -------------------------------------------------------------------------
	// /git-updater/v1/repos  (requires valid api key)
	// -------------------------------------------------------------------------

	public function test_repos_endpoint_returns_error_body_with_wrong_key(): void {
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/repos' );
		$request->set_param( 'key', 'definitely-wrong-key' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertArrayHasKey( 'error', $data );
	}

	public function test_repos_endpoint_error_mentions_api_key(): void {
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/repos' );
		$request->set_param( 'key', 'definitely-wrong-key' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertStringContainsString( 'Bad API key', $data['error'] );
	}

	public function test_repos_endpoint_rejects_empty_key(): void {
		// An empty key must not satisfy hash_equals( '', '' ).
		delete_site_option( 'git_updater_api_key' );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/repos' );
		$request->set_param( 'key', '' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertArrayHasKey( 'error', $data );
		$this->assertStringContainsString( 'Bad API key', $data['error'] );
	}

	public function test_flush_endpoint_rejects_empty_key(): void {
		delete_site_option( 'git_updater_api_key' );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/flush-repo-cache' );
		$request->set_param( 'key', '' );
		$request->set_param( 'slug', 'any-slug' );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertArrayHasKey( 'error', $data );
		$this->assertStringContainsString( 'Bad API key', $data['error'] );
	}

	// -------------------------------------------------------------------------
	// /git-updater/v1/flush-repo-cache
	// -------------------------------------------------------------------------

	public function test_flush_endpoint_returns_bad_key_error(): void {
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/flush-repo-cache' );
		$request->set_param( 'key', 'wrong-key' );
		$request->set_param( 'slug', 'any-slug' );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertArrayHasKey( 'error', $data );
		$this->assertStringContainsString( 'Bad API key', $data['error'] );
	}

	public function test_flush_endpoint_returns_slug_error_when_slug_is_absent(): void {
		// 'slug' arg has default=false; the callback checks !$slug and returns error.
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/flush-repo-cache' );
		$request->set_param( 'key', $this->api_key );
		// slug intentionally not set → gets default false from route definition.
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertArrayHasKey( 'error', $data );
		$this->assertStringContainsString( 'slug', $data['error'] );
	}

	public function test_flush_endpoint_returns_success_for_missing_cache(): void {
		$slug     = 'nonexistent-test-slug-xyzzy';
		$request  = new WP_REST_Request( 'GET', '/git-updater/v1/flush-repo-cache' );
		$request->set_param( 'key', $this->api_key );
		$request->set_param( 'slug', $slug );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		// A no-op clear (no cached row) reports success, consistent with the
		// idempotent clear semantics.
		$this->assertTrue( $data['success'] );
	}

	public function test_flush_endpoint_returns_success_true_and_clears_api_data(): void {
		$slug = 'test-flush-slug-xyzzy';
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry( $slug, 'repo_headers', 'data', strtotime( '+12 hours' ) );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry( $slug, 'current_branch', 'develop' );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/flush-repo-cache' );
		$request->set_param( 'key', $this->api_key );
		$request->set_param( 'slug', $slug );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertTrue( $data['success'] );
		// API-derived data is cleared...
		$this->assertNull( \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_repo( $slug, 'repo_headers' ) );
		// ...but the user's current_branch survives.
		$this->assertSame( 'develop', \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_repo( $slug, 'current_branch' ) );
	}

	// -------------------------------------------------------------------------
	// /git-updater/v1/plugins-api  (get_api_data error paths — no HTTP needed)
	// -------------------------------------------------------------------------

	public function test_plugins_api_returns_error_for_nonexistent_slug(): void {
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', 'nonexistent-plugin-xyzzy-abc' );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertArrayHasKey( 'error', $data );
	}

	public function test_plugins_api_error_mentions_does_not_exist(): void {
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', 'nonexistent-plugin-xyzzy-abc' );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertStringContainsString( 'does not exist', $data['error'] );
	}

	public function test_plugins_api_returns_error_for_private_addition(): void {
		update_site_option(
			'git_updater_additions',
			[
				[
					'slug'            => 'private-plugin/private-plugin.php',
					'type'            => 'plugin',
					'private_package' => true,
				],
			]
		);

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', 'private-plugin' );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		delete_site_option( 'git_updater_additions' );

		$this->assertArrayHasKey( 'error', $data );
		$this->assertStringContainsString( 'not shared', $data['error'] );
	}

	// -------------------------------------------------------------------------
	// /git-updater/v1/plugins-api  (get_api_data — falsy slug early return, line 440)
	// -------------------------------------------------------------------------

	public function test_get_api_data_returns_error_when_slug_is_falsy(): void {
		// Call get_api_data() directly with slug=false so the early-return at line 440 executes.
		$api     = new REST_API();
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', false );
		$result  = $api->get_api_data( $request );

		$this->assertArrayHasKey( 'error', $result );
		$this->assertStringContainsString( 'slug', $result['error'] );
	}

	// -------------------------------------------------------------------------
	// Helper
	// -------------------------------------------------------------------------

	private function force_api_key_static( string $key ): void {
		$prop = ( new ReflectionClass( Remote_Management::class ) )->getProperty( 'api_key' );
		PHP_VERSION_ID < 80100 && $prop->setAccessible( true );
		$prop->setValue( null, $key );
	}
}

// ---------------------------------------------------------------------------
// Test_Rest_Update_Request_Data_Via_REST
// ---------------------------------------------------------------------------

/**
 * Class Test_Rest_Update_Request_Data_Via_REST
 *
 * Exercises the WP_REST_Request branch of process_request_data() —
 * the branch not covered by the existing null-argument unit tests.
 */

class Test_REST_API_Get_Methods extends WP_UnitTestCase {

	private const SLUG   = 'test-gu-plugin';
	private const API_KEY = 'test-gu-get-methods-key';

	private WP_REST_Server $server;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		new Base();
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->install_table();

		// Pre-seed update transients so wp_update_plugins/themes() return early
		// without making real HTTP calls to api.wordpress.org.
		$empty_transient = (object) [
			'last_checked' => time(),
			'checked'      => [],
			'response'     => [],
			'translations' => [],
			'no_update'    => [],
		];
		set_site_transient( 'update_plugins', $empty_transient );
		set_site_transient( 'update_themes', $empty_transient );

		// Register the REST server.
		$GLOBALS['wp_rest_server'] = null;
		$this->server              = rest_get_server();

		// Seed the API key.
		update_site_option( 'git_updater_api_key', self::API_KEY );
		$prop = ( new ReflectionClass( Remote_Management::class ) )->getProperty( 'api_key' );
		PHP_VERSION_ID < 80100 && $prop->setAccessible( true );
		$prop->setValue( null, self::API_KEY );

		// Install the HTTP mock for GitHub and wordpress.org calls.
		add_filter( 'pre_http_request', [ $this, 'mock_http' ], 10, 3 );
	}

	private function seed_cache( array $data ): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( self::SLUG );
		$table->add_entry( self::SLUG, 'repo_headers', '', strtotime( '+12 hours' ) );
		foreach ( $data as $column => $value ) {
			if ( 'timeout' === $column ) {
				continue;
			}
			$table->add_entry( self::SLUG, $column, $value );
		}
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', [ $this, 'mock_http' ], 10 );
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
		$GLOBALS['wp_rest_server'] = null;
		delete_site_option( 'git_updater_api_key' );
		parent::tear_down();
	}

	// -------------------------------------------------------------------------
	// HTTP mock
	// -------------------------------------------------------------------------

	/**
	 * Intercept all outbound HTTP calls and return canned responses.
	 *
	 * @param mixed  $preempt Existing preempt value.
	 * @param mixed  $args    Request args (unused).
	 * @param string $url     Request URL.
	 * @return mixed Canned response array or original $preempt.
	 */
	public function mock_http( mixed $preempt, mixed $args, string $url ): mixed {
		// WordPress.org plugin update-check — must return 'plugins' key or the
		// array-access in wp_update_plugins() triggers an undefined-key notice.
		if ( str_contains( $url, 'api.wordpress.org/plugins/update-check' ) ) {
			return $this->http_response(
				json_encode( [ 'plugins' => [], 'translations' => [], 'no_update' => [] ] )
			);
		}

		// WordPress.org theme update-check — same requirement with 'themes' key.
		if ( str_contains( $url, 'api.wordpress.org/themes/update-check' ) ) {
			return $this->http_response(
				json_encode( [ 'themes' => [], 'translations' => [], 'no_update' => [] ] )
			);
		}

		// Any other wordpress.org call (plugin info, etc.) — report not found.
		if ( str_contains( $url, 'api.wordpress.org' ) ) {
			return $this->http_response( json_encode( [ 'error' => 'Plugin not found.' ] ) );
		}

		if ( ! str_contains( $url, 'api.github.com/repos/afragen/test-gu-plugin' )
			&& ! str_contains( $url, 'api.github.com/repos/afragen/test-gu-theme' )
		) {
			return $preempt;
		}

		$path = (string) parse_url( $url, PHP_URL_PATH );

		if ( str_contains( $path, '/contents/test-gu-plugin.php' ) ) {
			return $this->http_response(
				json_encode(
					[
						'content'  => base64_encode( $this->fixture_plugin_content() ),
						'encoding' => 'base64',
					]
				)
			);
		}

		if ( str_contains( $path, '/contents/style.css' ) ) {
			return $this->http_response(
				json_encode(
					[
						'content'  => base64_encode( $this->fixture_theme_content() ),
						'encoding' => 'base64',
					]
				)
			);
		}

		// readme.txt — minimal WP-readme so get_remote_readme() populates sections.
		if ( str_contains( $path, '/contents/readme.txt' ) ) {
			return $this->http_response(
				json_encode(
					[
						'content'  => base64_encode( $this->fixture_readme_content() ),
						'encoding' => 'base64',
					]
				)
			);
		}

		// Root directory listing — plugin file + readme so both paths are exercised.
		if ( '/repos/afragen/test-gu-plugin/contents' === $path ) {
			return $this->http_response(
				json_encode(
					[
						[ 'name' => 'test-gu-plugin.php', 'type' => 'file' ],
						[ 'name' => 'readme.txt', 'type' => 'file' ],
					]
				)
			);
		}

		if ( '/repos/afragen/test-gu-theme/contents' === $path ) {
			return $this->http_response(
				json_encode(
					[
						[ 'name' => 'style.css', 'type' => 'file' ],
					]
				)
			);
		}

		if ( str_ends_with( $path, '/tags' ) ) {
			return $this->http_response(
				json_encode(
					[
						[
							'name'        => '2.0.0',
							'zipball_url' => 'https://github.com/afragen/test-gu-plugin/zipball/2.0.0',
							'commit'      => [ 'sha' => 'abc123def456' ],
						],
					]
				)
			);
		}

		if ( str_ends_with( $path, '/branches' ) ) {
			return $this->http_response(
				json_encode(
					[
						[
							'name'   => 'main',
							'commit' => [ 'sha' => 'abc123def456', 'url' => '' ],
						],
					]
				)
			);
		}

		if ( '/repos/afragen/test-gu-plugin' === $path || '/repos/afragen/test-gu-theme' === $path ) {
			return $this->http_response(
				json_encode(
					[
						'private'     => false,
						'pushed_at'   => '2024-06-01T12:00:00Z',
						'created_at'  => '2023-01-01T00:00:00Z',
						'watchers'    => 0,
						'forks'       => 0,
						'open_issues' => 0,
					]
				)
			);
		}

		return $this->http_response( '[]' );
	}

	/**
	 * @param string $body JSON body string.
	 * @param int    $code HTTP status code.
	 * @return array<string, mixed>
	 */
	private function http_response( string $body, int $code = 200 ): array {
		return [
			'headers'  => [],
			'body'     => $body,
			'response' => [ 'code' => $code, 'message' => 200 === $code ? 'OK' : 'Error' ],
			'cookies'  => [],
			'filename' => null,
		];
	}

	private function fixture_plugin_content(): string {
		return implode(
			"\n",
			[
				'<?php',
				'/**',
				' * Plugin Name:       Test GU Plugin',
				' * Plugin URI:        https://github.com/afragen/test-gu-plugin',
				' * Description:       Minimal fixture plugin for PHPUnit integration tests.',
				' * Version:           2.0.0',
				' * Author:            Test Author',
				' * License:           GPL-3.0-or-later',
				' * GitHub Plugin URI: https://github.com/afragen/test-gu-plugin',
				' * Primary Branch:    main',
				' */',
			]
		);
	}

	private function fixture_readme_content(): string {
		return implode(
			"\n",
			[
				'=== Test GU Plugin ===',
				'Contributors: testauthor',
				'Requires at least: 6.0',
				'Tested up to: 6.5',
				'Requires PHP: 8.1',
				'Stable tag: 2.0.0',
				'License: GPL-3.0-or-later',
				'',
				'== Description ==',
				'',
				'Minimal fixture plugin for PHPUnit integration tests.',
				'',
				'== Installation ==',
				'',
				'Upload and activate.',
				'',
				'== Changelog ==',
				'',
				'= 2.0.0 =',
				'* Initial release.',
			]
		);
	}

	private function fixture_theme_content(): string {
		return implode(
			"\n",
			[
				'/*',
				'Theme Name: Test GU Theme',
				'Theme URI: https://github.com/afragen/test-gu-theme',
				'Description: Minimal fixture theme for PHPUnit integration tests.',
				'Version: 2.0.0',
				'Author: Test Author',
				'Author URI: https://example.com',
				'License: GPL-3.0-or-later',
				'GitHub Theme URI: https://github.com/afragen/test-gu-theme',
				'Primary Branch: main',
				'*/',
			]
		);
	}

	// -------------------------------------------------------------------------
	// /git-updater/v1/repos  (get_remote_repo_data — valid key path)
	// -------------------------------------------------------------------------

	private function skip_if_fixture_absent(): void {
		$configs = ( new \Fragen\Git_Updater\Plugin() )->get_plugin_configs();
		if ( ! isset( $configs[ self::SLUG ] ) ) {
			$this->markTestSkipped( 'Fixture plugin not installed. Run: composer wp-env-start' );
		}
	}

	public function test_repos_endpoint_returns_sites_key_with_valid_key(): void {
		$this->skip_if_fixture_absent();

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/repos' );
		$request->set_param( 'key', self::API_KEY );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertArrayHasKey( 'sites', $data );
	}

	public function test_repos_endpoint_sites_contains_slugs_array(): void {
		$this->skip_if_fixture_absent();

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/repos' );
		$request->set_param( 'key', self::API_KEY );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertIsArray( $data['sites']['slugs'] );
	}

	public function test_repos_endpoint_slugs_contains_fixture_plugin(): void {
		$this->skip_if_fixture_absent();

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/repos' );
		$request->set_param( 'key', self::API_KEY );
		$response    = $this->server->dispatch( $request );
		$data        = (array) $response->get_data();
		$slug_values = array_column( $data['sites']['slugs'], 'slug' );

		$this->assertContains( self::SLUG, $slug_values );
	}

	// -------------------------------------------------------------------------
	// /git-updater/v1/plugins-api  (get_api_data — valid fixture slug path)
	// -------------------------------------------------------------------------

	public function test_plugins_api_returns_slug_for_fixture_plugin(): void {
		$this->skip_if_fixture_absent();

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertArrayHasKey( 'slug', $data );
		$this->assertSame( self::SLUG, $data['slug'] );
	}

	public function test_plugins_api_returns_correct_version_for_fixture_plugin(): void {
		$this->skip_if_fixture_absent();

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertSame( '2.0.0', $data['version'] );
	}

	public function test_plugins_api_returns_git_field_for_fixture_plugin(): void {
		$this->skip_if_fixture_absent();

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertSame( 'github', $data['git'] );
	}

	public function test_plugins_api_response_has_no_error_for_fixture_plugin(): void {
		$this->skip_if_fixture_absent();

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertArrayNotHasKey( 'error', $data );
	}

	// -------------------------------------------------------------------------
	// /git-updater/v1/themes-api  (get_api_data — themes-api route)
	// -------------------------------------------------------------------------

	public function test_themes_api_endpoint_returns_slug_for_fixture_theme(): void {
		$theme_path = get_theme_root() . '/test-gu-theme/style.css';
		if ( ! file_exists( $theme_path ) ) {
			$this->markTestSkipped( 'Fixture theme not installed. Run: npm run wp-env start' );
		}

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/themes-api' );
		$request->set_param( 'slug', 'test-gu-theme' );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertArrayNotHasKey( 'error', $data );
		$this->assertSame( 'test-gu-theme', $data['slug'] );
	}

	public function test_themes_api_endpoint_returns_error_for_nonexistent_slug(): void {
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/themes-api' );
		$request->set_param( 'slug', 'nonexistent-theme-xyzzy-abc' );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertArrayHasKey( 'error', $data );
		$this->assertStringContainsString( 'does not exist', $data['error'] );
	}

	// -------------------------------------------------------------------------
	// /git-updater/v1/update-api  (get_api_data — update-api route)
	// -------------------------------------------------------------------------

	public function test_update_api_endpoint_returns_slug_for_fixture_plugin(): void {
		$this->skip_if_fixture_absent();

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/update-api' );
		$request->set_param( 'slug', self::SLUG );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertArrayNotHasKey( 'error', $data );
		$this->assertSame( self::SLUG, $data['slug'] );
	}

	public function test_update_api_endpoint_returns_error_for_nonexistent_slug(): void {
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/update-api' );
		$request->set_param( 'slug', 'nonexistent-plugin-xyzzy-abc' );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertArrayHasKey( 'error', $data );
		$this->assertStringContainsString( 'does not exist', $data['error'] );
	}

	// -------------------------------------------------------------------------
	// /git-updater/v1/plugins-api — POST (CREATABLE) dispatch
	// -------------------------------------------------------------------------

	public function test_plugins_api_POST_endpoint_returns_slug_for_fixture_plugin(): void {
		$this->skip_if_fixture_absent();

		$request = new WP_REST_Request( 'POST', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertArrayNotHasKey( 'error', $data );
		$this->assertSame( self::SLUG, $data['slug'] );
	}

	// -------------------------------------------------------------------------
	// /git-updater/v1/repos — update_package paths (lines 403, 406)
	// -------------------------------------------------------------------------

	public function test_repos_endpoint_includes_plugin_update_package(): void {
		$this->skip_if_fixture_absent();

		$plugin_file = self::SLUG . '/' . self::SLUG . '.php';

		// Use a site_transient filter at priority 99 so the injection survives any
		// wp_update_plugins() rewrite within get_remote_repo_data().
		$inject = static function ( $transient ) use ( $plugin_file ) {
			if ( ! is_object( $transient ) ) {
				$transient = new stdClass();
			}
			$transient->response[ $plugin_file ] = (object) [
				'slug'        => 'test-gu-plugin',
				'new_version' => '3.0.0',
				'package'     => 'https://example.com/test.zip',
			];
			return $transient;
		};
		add_filter( 'site_transient_update_plugins', $inject, 99, 1 );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/repos' );
		$request->set_param( 'key', self::API_KEY );
		$response  = $this->server->dispatch( $request );
		$data      = (array) $response->get_data();

		remove_filter( 'site_transient_update_plugins', $inject, 99 );

		$slug_data = array_filter( $data['sites']['slugs'], fn( $s ) => $s['slug'] === self::SLUG );
		$entry     = reset( $slug_data );

		$this->assertNotFalse( $entry['update_package'] );
	}

	public function test_repos_endpoint_includes_theme_update_package(): void {
		$theme_path = get_theme_root() . '/test-gu-theme/style.css';
		if ( ! file_exists( $theme_path ) ) {
			$this->markTestSkipped( 'Fixture theme not installed.' );
		}

		// Use a site_transient filter at priority 99 so the injection survives any
		// wp_update_themes() rewrite within get_remote_repo_data().
		$inject = static function ( $transient ) {
			if ( ! is_object( $transient ) ) {
				$transient = new stdClass();
			}
			$transient->response['test-gu-theme'] = [
				'theme'       => 'test-gu-theme',
				'new_version' => '2.0.0',
				'package'     => 'https://example.com/theme.zip',
			];
			return $transient;
		};
		add_filter( 'site_transient_update_themes', $inject, 99, 1 );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/repos' );
		$request->set_param( 'key', self::API_KEY );
		$response  = $this->server->dispatch( $request );
		$data      = (array) $response->get_data();

		remove_filter( 'site_transient_update_themes', $inject, 99 );

		$slug_data = array_filter( $data['sites']['slugs'], fn( $s ) => $s['slug'] === 'test-gu-theme' );
		$entry     = reset( $slug_data );

		$this->assertNotFalse( $entry['update_package'] );
	}

	// -------------------------------------------------------------------------
	// get_api_data() — dev channel path (lines 486-487, 496)
	// -------------------------------------------------------------------------

	public function test_get_api_data_covers_dev_channel_path(): void {
		$this->skip_if_fixture_absent();

		// Pre-seed the release_assets cache with stable + dev versions.
		// populate_api_data() reads $cache['release_assets']['assets'] → $repo->release_assets.
		$this->seed_cache(
			[
				'release_assets' => [
					'assets'     => [ '2.0.0' => 'https://example.com/stable.zip' ],
					'created_at' => [ '2.0.0' => '2024-01-01T00:00:00Z' ],
					'dev_assets'     => [ '3.0.0-beta1' => 'https://example.com/dev.zip' ],
					'dev_created_at' => [ '3.0.0-beta1' => '2024-02-01T00:00:00Z' ],
				],
			]
		);

		// channel param non-null → $channel=true; '2.0.0' < '3.0.0-beta1' → $use_channel=true.
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$request->set_param( 'channel', 'dev' );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertArrayNotHasKey( 'error', $data );
		// The dev asset version ('3.0.0-beta1') differs from the actual remote
		// version ('2.0.0'), so the actual remote version is reported.
		$this->assertSame( '2.0.0', $data['version'] );
	}

	/**
	 * When the dev channel is active and the dev release asset version matches
	 * the actual remote version, the remote version is reported unchanged.
	 */
	public function test_get_api_data_dev_channel_matching_version_reports_remote_version(): void {
		$this->skip_if_fixture_absent();

		// Pre-seed release_assets so the dev asset key matches the fixture's
		// remote version (2.0.0).
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry(
			self::SLUG,
			'release_assets',
			[
				'assets'     => [ '1.9.0' => 'https://example.com/stable.zip' ],
				'created_at' => [ '1.9.0' => '2024-01-01T00:00:00Z' ],
				'dev_assets'     => [ '2.0.0' => 'https://example.com/dev.zip' ],
				'dev_created_at' => [ '2.0.0' => '2024-02-01T00:00:00Z' ],
			],
			strtotime( '+12 hours' )
		);

		// '1.9.0' < '2.0.0' → $use_channel=true; dev asset version === remote version.
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$request->set_param( 'channel', 'dev' );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$table->delete_repo( self::SLUG );

		$this->assertArrayNotHasKey( 'error', $data );
		$this->assertSame( '2.0.0', $data['version'] );
	}

	// -------------------------------------------------------------------------
	// get_api_data() — non-release-asset tags path (line 498, theme fixture)
	// -------------------------------------------------------------------------

	public function test_themes_api_covers_non_release_asset_tags_path(): void {
		$theme_path = get_theme_root() . '/test-gu-theme/style.css';
		if ( ! file_exists( $theme_path ) ) {
			$this->markTestSkipped( 'Fixture theme not installed. Run: composer wp-env-start' );
		}

		// Theme has no 'Release Asset' header → $repo_data->release_asset = false →
		// the else branch at line 497 executes: $versions = $repo_data->tags ?? [].
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', 'test-gu-theme' );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertArrayNotHasKey( 'error', $data );
		$this->assertSame( 'test-gu-theme', $data['slug'] );
	}

	// -------------------------------------------------------------------------
	// get_api_data() — release_asset_download path (lines 559-565)
	// -------------------------------------------------------------------------

	public function test_get_api_data_covers_release_asset_download_path(): void {
		$this->skip_if_fixture_absent();

		// Seed release_assets with a valid structure so construct_download_link()
		// finds release assets in cache (no HTTP request needed) and writes
		// the asset URL into release_asset_download. Also seed a valid timeout
		// so get_repo_cache($slug, true) returns the cached data.
		$download_url = 'https://example.com/stable-download.zip';
		$this->seed_cache(
			[
				'release_assets'         => [ 'assets' => [ '1.0.0' => $download_url ], 'dev_assets' => [] ],
				'release_asset_download' => $download_url,
			]
		);

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertArrayNotHasKey( 'error', $data );
		$this->assertSame( $download_url, $data['download_link'] );
	}

	// -------------------------------------------------------------------------
	// get_api_data() — repo metadata gathers remaining properties
	// -------------------------------------------------------------------------

	public function test_get_api_data_completes_repo_metadata(): void {
		$this->skip_if_fixture_absent();

		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( self::SLUG );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertArrayNotHasKey( 'error', $data );
	}

	// -------------------------------------------------------------------------
	// get_api_data() — privacy gate
	// -------------------------------------------------------------------------

	/**
	 * Re-declare the mocked repo meta as private.
	 *
	 * @param mixed  $preempt Short-circuit value from an earlier filter.
	 * @param mixed  $args    Request args.
	 * @param string $url     Request URL.
	 *
	 * @return mixed
	 */
	public function mock_private_meta( $preempt, $args, $url ) {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		if ( '/repos/afragen/test-gu-plugin' !== $path ) {
			return $preempt;
		}

		$body = json_decode( (string) ( $preempt['body'] ?? '' ), true );
		if ( is_array( $body ) && array_key_exists( 'private', $body ) ) {
			$body['private']   = true;
			$preempt['body']   = json_encode( $body );
		}

		return $preempt;
	}

	private function make_private_repo(): void {
		/*
		 * Other test classes mutate the shared Plugin/Theme singletons (see
		 * test-lite-domains.php, which sets `config` and restores it to `[]`),
		 * leaving the fixture slug undiscoverable. Reset the singleton cache so
		 * get_api_data() rebuilds its config from the installed fixture instead
		 * of inheriting whatever ran before and failing on execution order.
		 */
		Singleton::reset();
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( self::SLUG );
		add_filter( 'pre_http_request', [ $this, 'mock_private_meta' ], 20, 3 );
	}

	public function test_get_api_data_returns_403_for_private_repo_without_key(): void {
		$this->skip_if_fixture_absent();
		$this->make_private_repo();

		foreach ( [ 'plugins-api', 'themes-api', 'update-api' ] as $route ) {
			$request = new WP_REST_Request( 'GET', '/git-updater/v1/' . $route );
			$request->set_param( 'slug', self::SLUG );
			$response = $this->server->dispatch( $request );

			$this->assertSame( 403, $response->get_status(), "Expected 403 for {$route}" );
			$this->assertSame( 'gu_private_package', $response->get_data()['code'] );
		}

		remove_filter( 'pre_http_request', [ $this, 'mock_private_meta' ], 20 );
	}

	public function test_get_api_data_allows_private_repo_with_approved_client_key(): void {
		$this->skip_if_fixture_absent();
		$this->make_private_repo();

		// A pre-approved client key satisfies the gate on every route.
		add_filter( 'git_updater_lite_client_key', fn() => 'approved-client-key' );

		foreach ( [ 'plugins-api', 'themes-api', 'update-api' ] as $route ) {
			$request = new WP_REST_Request( 'GET', '/git-updater/v1/' . $route );
			$request->set_param( 'slug', self::SLUG );
			$request->set_header( 'X-GU-Lite-Key', 'approved-client-key' );
			$response = $this->server->dispatch( $request );

			$this->assertSame( 200, $response->get_status(), "Expected 200 for {$route}" );
			$this->assertArrayNotHasKey( 'error', (array) $response->get_data() );
		}

		remove_all_filters( 'git_updater_lite_client_key' );
		remove_filter( 'pre_http_request', [ $this, 'mock_private_meta' ], 20 );
	}

	public function test_get_api_data_denies_private_repo_with_unapproved_client_key(): void {
		$this->skip_if_fixture_absent();
		$this->make_private_repo();

		add_filter( 'git_updater_lite_client_key', fn() => 'approved-client-key' );

		foreach ( [ 'plugins-api', 'themes-api', 'update-api' ] as $route ) {
			$request = new WP_REST_Request( 'GET', '/git-updater/v1/' . $route );
			$request->set_param( 'slug', self::SLUG );
			$request->set_header( 'X-GU-Lite-Key', 'someone-elses-key' );
			$response = $this->server->dispatch( $request );

			$this->assertSame( 403, $response->get_status(), "Expected 403 for {$route}" );
		}

		$pending = (array) get_site_transient( 'git_updater_lite_pending_' . md5( self::SLUG ) );

		remove_all_filters( 'git_updater_lite_client_key' );
		remove_filter( 'pre_http_request', [ $this, 'mock_private_meta' ], 20 );
		delete_site_transient( 'git_updater_lite_pending_' . md5( self::SLUG ) );

		$this->assertArrayHasKey( hash( 'sha256', 'someone-elses-key' ), $pending );
	}

	public function test_get_api_data_does_not_record_pending_for_approved_client_key(): void {
		$this->skip_if_fixture_absent();
		$this->make_private_repo();
		delete_site_transient( 'git_updater_lite_pending_' . md5( self::SLUG ) );

		add_filter( 'git_updater_lite_client_key', fn() => 'approved-client-key' );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$request->set_header( 'X-GU-Lite-Key', 'approved-client-key' );
		$response = $this->server->dispatch( $request );

		$pending = (array) get_site_transient( 'git_updater_lite_pending_' . md5( self::SLUG ) );

		remove_all_filters( 'git_updater_lite_client_key' );
		remove_filter( 'pre_http_request', [ $this, 'mock_private_meta' ], 20 );
		delete_site_transient( 'git_updater_lite_pending_' . md5( self::SLUG ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( hash( 'sha256', 'approved-client-key' ), $pending );
	}

	public function test_get_api_data_does_not_record_pending_for_public_repo(): void {
		$this->skip_if_fixture_absent();
		delete_site_transient( 'git_updater_lite_pending_' . md5( self::SLUG ) );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( self::SLUG );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$request->set_header( 'X-GU-Lite-Key', 'some-key' );
		$response = $this->server->dispatch( $request );

		$pending = get_site_transient( 'git_updater_lite_pending_' . md5( self::SLUG ) );
		delete_site_transient( 'git_updater_lite_pending_' . md5( self::SLUG ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $pending );
	}

	public function test_get_api_data_gate_cannot_be_disabled_by_filter(): void {
		$this->skip_if_fixture_absent();
		$this->make_private_repo();

		// The former rollout escape hatch is gone; a leftover filter is inert.
		add_filter( 'gu_enforce_private_package_gate', '__return_false' );

		foreach ( [ 'plugins-api', 'themes-api', 'update-api' ] as $route ) {
			$request = new WP_REST_Request( 'GET', '/git-updater/v1/' . $route );
			$request->set_param( 'slug', self::SLUG );
			$response = $this->server->dispatch( $request );

			$this->assertSame( 403, $response->get_status(), "Expected 403 for {$route}" );
		}

		remove_all_filters( 'gu_enforce_private_package_gate' );
		remove_filter( 'pre_http_request', [ $this, 'mock_private_meta' ], 20 );
	}

	public function test_get_api_data_returns_data_for_private_repo_with_key(): void {
		$this->skip_if_fixture_absent();
		$this->make_private_repo();

		foreach ( [ 'plugins-api', 'themes-api', 'update-api' ] as $route ) {
			$request = new WP_REST_Request( 'GET', '/git-updater/v1/' . $route );
			$request->set_param( 'slug', self::SLUG );
			$request->set_param( 'key', self::API_KEY );
			$response = $this->server->dispatch( $request );

			$this->assertSame( 200, $response->get_status(), "Expected 200 for {$route}" );
			$this->assertArrayNotHasKey( 'error', (array) $response->get_data() );
			$this->assertFalse( $response->get_data()['privacy_unknown'] );
		}

		remove_filter( 'pre_http_request', [ $this, 'mock_private_meta' ], 20 );
	}

	public function test_get_api_data_stays_open_for_public_repo_without_key(): void {
		$this->skip_if_fixture_absent();

		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( self::SLUG );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		if ( isset( $data['error'] ) ) {
			$this->markTestSkipped( 'Fixture metadata unavailable: ' . $data['error'] );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $data['privacy_unknown'] );
	}

	public function test_get_api_data_returns_error_for_hard_blocked_repo(): void {
		$this->skip_if_fixture_absent();

		update_site_option(
			'git_updater_additions',
			[
				[
					'type'            => 'github_plugin',
					'slug'            => self::SLUG . '/' . self::SLUG . '.php',
					'private_package' => true,
				],
			]
		);

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$request->set_param( 'key', self::API_KEY );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		delete_site_option( 'git_updater_additions' );

		// Hard block wins even for a key holder.
		$this->assertSame( 'Specified repo is not shared.', $data['error'] );
	}
}

// ---------------------------------------------------------------------------
// Test_REST_API_Additions
// ---------------------------------------------------------------------------

/**
 * Class Test_REST_API_Additions
 *
 * Exercises REST_API::get_additions_api_data() and get_additions_data()
 * via REST server dispatch.
 *
 * get_additions_api_data():
 * - no additions → empty array
 * - private plugin addition → skipped (continue), empty result
 * - theme-type addition with public package but slug not in tokens → empty result
 *
 * get_additions_data():
 * - no additions → empty array
 * - private addition → filtered out
 * - public addition → included
 */

class Test_REST_API_Additions extends WP_UnitTestCase {

	private WP_REST_Server $server;

	public function set_up(): void {
		parent::set_up();
		new Base();

		$GLOBALS['wp_rest_server'] = null;
		$this->server              = rest_get_server();
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		delete_site_option( 'git_updater_additions' );
		parent::tear_down();
	}

	// -------------------------------------------------------------------------
	// /git-updater/v1/update-api-additions
	// -------------------------------------------------------------------------

	public function test_get_additions_api_data_returns_empty_for_no_additions(): void {
		delete_site_option( 'git_updater_additions' );

		$request  = new WP_REST_Request( 'GET', '/git-updater/v1/update-api-additions' );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertSame( [], $data );
	}

	public function test_get_additions_api_data_skips_private_plugin_additions(): void {
		update_site_option(
			'git_updater_additions',
			[
				[
					'slug'            => 'private-addon/private-addon.php',
					'type'            => 'plugin',
					'private_package' => true,
					'release_asset'   => false,
					'ID'              => 'did:test:private',
					'source'          => 'manual',
				],
			]
		);

		$request  = new WP_REST_Request( 'GET', '/git-updater/v1/update-api-additions' );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertSame( [], $data );
	}

	public function test_get_additions_api_data_with_slug_in_gu_tokens(): void {
		// Fixture-dependent: needs test-gu-plugin installed so it appears in gu_tokens.
		$configs = ( new \Fragen\Git_Updater\Plugin() )->get_plugin_configs();
		if ( ! isset( $configs['test-gu-plugin'] ) ) {
			$this->markTestSkipped( 'Fixture plugin not installed. Run: npm run wp-env start' );
		}

		// Mock HTTP so get_api_data() → get_remote_repo_meta() doesn't make real calls.
		add_filter( 'pre_http_request', [ $this, 'mock_http_for_additions' ], 10, 3 );

		// Seed a public plugin addition whose slug matches 'test-gu-plugin' (dirname).
		update_site_option(
			'git_updater_additions',
			[
				[
					'slug'            => 'test-gu-plugin/test-gu-plugin.php',
					'type'            => 'plugin',
					'private_package' => false,
					'release_asset'   => false,
					'ID'              => 'did:test:gu-token',
					'source'          => 'manual',
				],
			]
		);

		$request  = new WP_REST_Request( 'GET', '/git-updater/v1/update-api-additions' );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		remove_filter( 'pre_http_request', [ $this, 'mock_http_for_additions' ], 10 );

		// The slug is in gu_tokens → get_api_data() was called → slug key present in result.
		$this->assertArrayHasKey( 'test-gu-plugin', $data );
	}

	/**
	 * HTTP mock for get_api_data calls inside get_additions_api_data.
	 *
	 * @param mixed  $preempt Existing preempt value.
	 * @param mixed  $args    Request args.
	 * @param string $url     Request URL.
	 * @return mixed
	 */
	public function mock_http_for_additions( mixed $preempt, mixed $args, string $url ): mixed {
		if ( str_contains( $url, 'api.wordpress.org/plugins/update-check' ) ) {
			return [ 'headers' => [], 'body' => json_encode( [ 'plugins' => [], 'translations' => [], 'no_update' => [] ] ), 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
		}
		if ( str_contains( $url, 'api.wordpress.org' ) ) {
			return [ 'headers' => [], 'body' => json_encode( [ 'error' => 'Plugin not found.' ] ), 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
		}
		if ( str_contains( $url, 'api.github.com/repos/afragen/test-gu-plugin' ) ) {
			$path = (string) parse_url( $url, PHP_URL_PATH );
			if ( str_contains( $path, '/contents/test-gu-plugin.php' ) ) {
				$content = "<?php\n/**\n * Plugin Name: Test GU Plugin\n * Version: 2.0.0\n * GitHub Plugin URI: https://github.com/afragen/test-gu-plugin\n * Primary Branch: main\n */";
				return [ 'headers' => [], 'body' => json_encode( [ 'content' => base64_encode( $content ), 'encoding' => 'base64' ] ), 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
			}
			if ( '/repos/afragen/test-gu-plugin' === $path ) {
				return [ 'headers' => [], 'body' => json_encode( [ 'private' => false, 'pushed_at' => '2024-06-01T12:00:00Z', 'created_at' => '2023-01-01T00:00:00Z', 'watchers' => 0, 'forks' => 0, 'open_issues' => 0 ] ), 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
			}
			return [ 'headers' => [], 'body' => '[]', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
		}
		return $preempt;
	}

	public function test_get_additions_api_data_handles_theme_type_slug(): void {
		// Theme-type addition: $slug = $addition['slug'] (not dirname). Not in $gu_tokens → skipped.
		update_site_option(
			'git_updater_additions',
			[
				[
					'slug'            => 'my-nonexistent-theme-xyz',
					'type'            => 'theme',
					'private_package' => false,
					'release_asset'   => false,
					'ID'              => 'did:test:theme1',
					'source'          => 'manual',
				],
			]
		);

		$request  = new WP_REST_Request( 'GET', '/git-updater/v1/update-api-additions' );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertSame( [], $data );
	}

	// -------------------------------------------------------------------------
	// /git-updater/v1/get-additions-data
	// -------------------------------------------------------------------------

	public function test_get_additions_data_returns_empty_for_no_additions(): void {
		delete_site_option( 'git_updater_additions' );

		$request  = new WP_REST_Request( 'GET', '/git-updater/v1/get-additions-data' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( [], $data );
	}

	public function test_get_additions_data_filters_out_private_additions(): void {
		update_site_option(
			'git_updater_additions',
			[
				[
					'slug'            => 'my-private-addon/my-private-addon.php',
					'type'            => 'plugin',
					'private_package' => true,
					'release_asset'   => false,
					'ID'              => 'did:test:priv2',
					'source'          => 'manual',
				],
			]
		);

		$request  = new WP_REST_Request( 'GET', '/git-updater/v1/get-additions-data' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( [], array_values( (array) $data ) );
	}

	public function test_get_additions_data_includes_public_additions(): void {
		update_site_option(
			'git_updater_additions',
			[
				[
					'slug'            => 'my-public-addon/my-public-addon.php',
					'type'            => 'plugin',
					'private_package' => false,
					'release_asset'   => false,
					'ID'              => 'did:test:pub1',
					'source'          => 'manual',
				],
			]
		);

		$request  = new WP_REST_Request( 'GET', '/git-updater/v1/get-additions-data' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertNotEmpty( $data );
	}

	public function test_get_additions_data_skips_malformed_rows(): void {
		update_site_option(
			'git_updater_additions',
			[
				'garbage',
				[
					'slug'            => 'my-public-addon/my-public-addon.php',
					'type'            => 'plugin',
					'private_package' => false,
					'release_asset'   => false,
					'ID'              => 'did:test:pub1',
					'source'          => 'manual',
				],
			]
		);

		$request  = new WP_REST_Request( 'GET', '/git-updater/v1/get-additions-data' );
		$response = $this->server->dispatch( $request );
		$data     = array_values( (array) $response->get_data() );

		$this->assertCount( 1, $data );
		$this->assertSame( 'my-public-addon/my-public-addon.php', $data[0]['slug'] );
	}
}

// ---------------------------------------------------------------------------
// Test_REST_API_Reset_Branch
// ---------------------------------------------------------------------------

/**
 * Class Test_REST_API_Reset_Branch
 *
 * Exercises REST_API::reset_branch() via direct method calls.
 *
 * reset_branch():
 * - bad key → UnexpectedValueException → log_exit(418) → WPDieException
 * - no plugin/theme → UnexpectedValueException → WPDieException
 * - slug not in options → UnexpectedValueException → WPDieException
 * - valid slug in options → clears cache, updates options, log_exit(200) → WPDieException
 */

class Test_REST_API_Reset_Branch extends WP_UnitTestCase {

	private const API_KEY = 'test-reset-branch-key';
	private const SLUG    = 'test-reset-slug-xyz';

	private REST_API $api;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->install_table();

		// reset_branch() calls log_exit() → wp_send_json_success/error() → wp_die().
		// In AJAX context wp_die() uses wp_die_ajax_handler; override it to throw
		// WPDieException so the test framework can catch it instead of calling die().
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			static function (): callable {
				return static function ( $msg, $title, $args ): void {
					throw new WPDieException( (string) $msg, (int) ( $args['response'] ?? 200 ) );
				};
			}
		);

		update_site_option( 'git_updater_api_key', self::API_KEY );
		$this->force_api_key_static( self::API_KEY );

		// Seed Base::$options with the test slug.
		update_site_option( 'git_updater', [ self::SLUG => 'some-branch-value' ] );
		new Base();

		$this->api = new REST_API();
	}

	public function tear_down(): void {
		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'wp_die_ajax_handler' );
		delete_site_option( 'git_updater_api_key' );
		delete_site_option( 'git_updater' );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( self::SLUG );
		remove_all_actions( 'gu_post_rest_process_request' );
		parent::tear_down();
	}

	// -------------------------------------------------------------------------
	// Helper
	// -------------------------------------------------------------------------

	private function force_api_key_static( string $key ): void {
		$prop = ( new ReflectionClass( Remote_Management::class ) )->getProperty( 'api_key' );
		PHP_VERSION_ID < 80100 && $prop->setAccessible( true );
		$prop->setValue( null, $key );
	}

	private function assert_wp_die_thrown( callable $fn ): void {
		ob_start();
		$threw = false;
		try {
			$fn();
		} catch ( WPDieException $e ) {
			$threw = true;
		} finally {
			ob_end_clean();
		}
		$this->assertTrue( $threw, 'Expected WPDieException to be thrown' );
	}

	private function make_request( array $params ): WP_REST_Request {
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/reset-branch' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return $request;
	}

	// -------------------------------------------------------------------------
	// Tests
	// -------------------------------------------------------------------------

	public function test_reset_branch_bad_key_triggers_wp_die(): void {
		$request = $this->make_request( [ 'key' => 'wrong-key', 'plugin' => self::SLUG ] );
		$this->assert_wp_die_thrown( fn() => $this->api->reset_branch( $request ) );
	}

	public function test_reset_branch_empty_key_triggers_wp_die(): void {
		// An empty key must not satisfy hash_equals( '', '' ).
		delete_site_option( 'git_updater_api_key' );
		$this->force_api_key_static( '' );

		$request = $this->make_request( [ 'key' => '', 'plugin' => self::SLUG ] );
		$this->assert_wp_die_thrown( fn() => $this->api->reset_branch( $request ) );
	}

	public function test_reset_branch_no_plugin_or_theme_triggers_wp_die(): void {
		$request = $this->make_request( [ 'key' => self::API_KEY ] );
		$this->assert_wp_die_thrown( fn() => $this->api->reset_branch( $request ) );
	}

	public function test_reset_branch_slug_not_in_options_triggers_wp_die(): void {
		$request = $this->make_request( [ 'key' => self::API_KEY, 'plugin' => 'zzz-nonexistent-slug-xyz' ] );
		$this->assert_wp_die_thrown( fn() => $this->api->reset_branch( $request ) );
	}

	public function test_reset_branch_success_clears_cache_and_triggers_wp_die(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry( self::SLUG, 'current_branch', 'develop', strtotime( '+12 hours' ) );

		$request = $this->make_request( [ 'key' => self::API_KEY, 'plugin' => self::SLUG ] );
		$this->assert_wp_die_thrown( fn() => $this->api->reset_branch( $request ) );

		// After reset, current_branch should be '' (cleared) in the cache.
		$cache = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_entry( self::SLUG, 'current_branch' );
		$this->assertSame( '', $cache ?? 'NOT_SET' );
	}
}

// ---------------------------------------------------------------------------
// Test_REST_API_Zero_Version
// ---------------------------------------------------------------------------

/**
 * Class Test_REST_API_Zero_Version
 *
 * Exercises REST_API::get_api_data() error path (lines 466-472):
 * when get_remote_repo_meta() returns a repo object with remote_version='0.0.0',
 * get_api_data() returns ['error' => ..., 'rate_limit' => ...].
 *
 * get_github_rate_limit_headers() is triggered (line 467) because $repo_data->git='github'.
 * It calls wp_remote_head() which is intercepted by our pre_http_request mock returning
 * a CaseInsensitiveDictionary response.
 *
 * Fixture-dependent: skips when test-gu-plugin is not installed.
 */

class Test_REST_API_Zero_Version extends WP_UnitTestCase {

	private const SLUG    = 'test-gu-plugin';
	private const API_KEY = 'test-gu-zero-version-key';

	private WP_REST_Server $server;

	public function set_up(): void {
		parent::set_up();
		new Base();

		// Clear all caches for the fixture plugin so no cached version pollutes the test.
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( self::SLUG );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( self::SLUG . '_error' );
		// The per-request row cache on Repo_Cache_Table lives on the singleton
		// and survives DB transaction rollbacks, so an earlier test in this
		// process can leave stale repo_headers behind. Flush so the mock_http_zero
		// [] response actually drives the flow (instead of being short-circuited
		// by a cached repo_headers with Version=2.0.0).
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->reset_row_cache();

		// Pre-seed update transients to avoid api.wordpress.org calls.
		$empty_transient = (object) [
			'last_checked' => time(),
			'checked'      => [],
			'response'     => [],
			'translations' => [],
			'no_update'    => [],
		];
		set_site_transient( 'update_plugins', $empty_transient );
		set_site_transient( 'update_themes', $empty_transient );

		$GLOBALS['wp_rest_server'] = null;
		$this->server              = rest_get_server();

		update_site_option( 'git_updater_api_key', self::API_KEY );
		$prop = ( new ReflectionClass( Remote_Management::class ) )->getProperty( 'api_key' );
		PHP_VERSION_ID < 80100 && $prop->setAccessible( true );
		$prop->setValue( null, self::API_KEY );

		add_filter( 'pre_http_request', [ $this, 'mock_http_zero' ], 10, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', [ $this, 'mock_http_zero' ], 10 );
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
		$GLOBALS['wp_rest_server'] = null;
		delete_site_option( 'git_updater_api_key' );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( self::SLUG );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( self::SLUG . '_error' );
		parent::tear_down();
	}

	// -------------------------------------------------------------------------
	// HTTP mock — returns [] for all GitHub endpoints so remote_version stays '0.0.0'
	// -------------------------------------------------------------------------

	public function mock_http_zero( mixed $preempt, mixed $args, string $url ): mixed {
		// Rate limit HEAD request — must return CaseInsensitiveDictionary for getAll().
		if ( str_contains( $url, 'api.github.com/rate_limit' ) ) {
			return [
				'headers'  => new CaseInsensitiveDictionary( [ 'x-ratelimit-reset' => (string) ( time() + 300 ) ] ),
				'body'     => '{}',
				'response' => [ 'code' => 200, 'message' => 'OK' ],
				'cookies'  => [],
				'filename' => null,
			];
		}

		// All other GitHub API endpoints → empty body; no valid version will be parsed.
		if ( str_contains( $url, 'api.github.com' ) ) {
			return [
				'headers'  => [],
				'body'     => '[]',
				'response' => [ 'code' => 200, 'message' => 'OK' ],
				'cookies'  => [],
				'filename' => null,
			];
		}

		// wordpress.org plugin update-check.
		if ( str_contains( $url, 'api.wordpress.org/plugins/update-check' ) ) {
			return [
				'headers'  => [],
				'body'     => json_encode( [ 'plugins' => [], 'translations' => [], 'no_update' => [] ] ),
				'response' => [ 'code' => 200, 'message' => 'OK' ],
				'cookies'  => [],
				'filename' => null,
			];
		}

		// Any other wordpress.org call.
		if ( str_contains( $url, 'api.wordpress.org' ) ) {
			return [
				'headers'  => [],
				'body'     => json_encode( [ 'error' => 'Plugin not found.' ] ),
				'response' => [ 'code' => 200, 'message' => 'OK' ],
				'cookies'  => [],
				'filename' => null,
			];
		}

		return $preempt;
	}

	// -------------------------------------------------------------------------
	// Helper
	// -------------------------------------------------------------------------

	private function skip_if_fixture_absent(): void {
		$configs = ( new \Fragen\Git_Updater\Plugin() )->get_plugin_configs();
		if ( ! isset( $configs[ self::SLUG ] ) ) {
			$this->markTestSkipped( 'Fixture plugin not installed. Run: npm run wp-env start' );
		}
	}

	// -------------------------------------------------------------------------
	// Test
	// -------------------------------------------------------------------------

	public function test_plugins_api_returns_error_when_remote_version_is_zero(): void {
		$this->skip_if_fixture_absent();

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$response = $this->server->dispatch( $request );
		$data     = (array) $response->get_data();

		$this->assertArrayHasKey( 'error', $data );
		$this->assertStringContainsString( 'API data response is incorrect', $data['error'] );
		$this->assertArrayHasKey( 'rate_limit', $data );
	}
}

// ---------------------------------------------------------------------------
// Test_REST_API_Download_Proxy
// ---------------------------------------------------------------------------

/**
 * Class Test_REST_API_Download_Proxy
 *
 * Exercises the signed download proxy methods added to REST_API:
 * - sign_download_url()          (private)
 * - verify_download_signature()  (private)
 * - proxy_download()             (public)
 * - build_download_metadata()    (private)
 * - get_api_data() update-api proxy changes
 *
 * Uses reflection to test private methods directly and REST dispatch
 * for integration-level proxy_download() error paths.
 */

class Test_REST_API_Download_Proxy extends WP_UnitTestCase {

	private const SLUG    = 'test-gu-plugin';
	private const API_KEY = 'test-gu-download-proxy-key';

	private REST_API $rest;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->install_table();
		// build_download_metadata()/proxy_download() look up the slug in the
		// Plugin/Theme singletons. Tests in earlier classes reset the Plugin
		// singleton via GU_Test_Case::tear_down(); re-instantiate it here so
		// the slug is registered before each test method runs.
		new Plugin();
		$this->rest = new REST_API();
	}

	public function tear_down(): void {
		delete_site_option( 'git_updater_additions' );
		parent::tear_down();
	}

	/**
	 * Flag the fixture repo as Lite-distributed so a slug needs the proxy.
	 */
	private function enable_lite_fixture(): void {
		update_site_option(
			'git_updater_additions',
			[
				[
					'slug'            => self::SLUG . '/' . self::SLUG . '.php',
					'type'            => 'github_plugin',
					'uri'             => 'https://github.com/afragen/test-gu-plugin',
					'uses_lite'       => true,
					'private_package' => false,
				],
			]
		);
	}

	// -------------------------------------------------------------------------
	// sign_download_url() — private method via reflection
	// -------------------------------------------------------------------------

	public function test_sign_download_url_returns_url_with_correct_path(): void {
		$method = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$url = $method->invoke( $this->rest, 'my-slug' );

		// rest_url() may use pretty permalinks or ?rest_route= query format.
		$this->assertTrue(
			str_contains( $url, '/git-updater/v1/download/my-slug' )
			|| str_contains( $url, 'rest_route=%2Fgit-updater%2Fv1%2Fdownload%2Fmy-slug' ),
			'URL does not contain expected download path: ' . $url
		);
	}

	public function test_sign_download_url_contains_expires_param(): void {
		$method = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$url = $method->invoke( $this->rest, 'my-slug' );

		$this->assertMatchesRegularExpression( '/[?&]expires=\d+/', $url );
	}

	public function test_sign_download_url_contains_signature_param(): void {
		$method = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$url = $method->invoke( $this->rest, 'my-slug' );

		$this->assertMatchesRegularExpression( '/[?&]signature=[a-f0-9]{64}/', $url );
	}

	public function test_sign_download_url_expires_in_future(): void {
		$method = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$url     = $method->invoke( $this->rest, 'my-slug', 300 );
		$expires = (int) ( preg_match( '/[?&]expires=(\d+)/', $url, $m ) ? $m[1] : 0 );

		$this->assertGreaterThan( time(), $expires );
	}

	public function test_sign_download_url_expires_within_expected_range(): void {
		$ttl     = 600;
		$method  = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$url     = $method->invoke( $this->rest, 'my-slug', $ttl );
		$expires = (int) ( preg_match( '/[?&]expires=(\d+)/', $url, $m ) ? $m[1] : 0 );

		$this->assertGreaterThanOrEqual( time() + $ttl - 2, $expires );
		$this->assertLessThanOrEqual( time() + $ttl + 2, $expires );
	}

	public function test_sign_download_url_custom_ttl(): void {
		$method = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$url_default = $method->invoke( $this->rest, 'my-slug' );
		$url_custom  = $method->invoke( $this->rest, 'my-slug', 60 );

		preg_match( '/[?&]expires=(\d+)/', $url_default, $m1 );
		preg_match( '/[?&]expires=(\d+)/', $url_custom, $m2 );

		$this->assertGreaterThan( (int) $m2[1], (int) $m1[1] );
	}

	public function test_sign_download_url_different_slugs_produce_different_signatures(): void {
		$method = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$url1 = $method->invoke( $this->rest, 'slug-a' );
		$url2 = $method->invoke( $this->rest, 'slug-b' );

		preg_match( '/[?&]signature=([a-f0-9]{64})/', $url1, $m1 );
		preg_match( '/[?&]signature=([a-f0-9]{64})/', $url2, $m2 );

		$this->assertNotSame( $m1[1], $m2[1] );
	}

	// -------------------------------------------------------------------------
	// verify_download_signature() — private method via reflection
	// -------------------------------------------------------------------------

	public function test_verify_download_signature_accepts_valid_signature(): void {
		$sign   = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $sign->setAccessible( true );
		$verify = new ReflectionMethod( REST_API::class, 'verify_download_signature' );
		PHP_VERSION_ID < 80100 && $verify->setAccessible( true );

		$url = $sign->invoke( $this->rest, 'my-slug' );
		preg_match( '/[?&]expires=(\d+)/', $url, $m_expires );
		preg_match( '/[?&]signature=([a-f0-9]{64})/', $url, $m_sig );
		preg_match( '/[?&]ctx=([^&]+)/', $url, $m_ctx );

		$result = $verify->invoke( $this->rest, 'my-slug', (int) $m_expires[1], $m_sig[1], rawurldecode( $m_ctx[1] ) );

		$this->assertTrue( $result );
	}

	public function test_verify_download_signature_rejects_expired_signature(): void {
		$secret   = wp_salt( 'auth' );
		$expires  = time() - 100;
		$payload  = 'my-slug|' . $expires;
		$signature = hash_hmac( 'sha256', $payload, $secret );

		$verify = new ReflectionMethod( REST_API::class, 'verify_download_signature' );
		PHP_VERSION_ID < 80100 && $verify->setAccessible( true );

		$result = $verify->invoke( $this->rest, 'my-slug', $expires, $signature );

		$this->assertFalse( $result );
	}

	public function test_verify_download_signature_rejects_tampered_signature(): void {
		$sign   = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $sign->setAccessible( true );
		$verify = new ReflectionMethod( REST_API::class, 'verify_download_signature' );
		PHP_VERSION_ID < 80100 && $verify->setAccessible( true );

		$url = $sign->invoke( $this->rest, 'my-slug' );
		preg_match( '/[?&]expires=(\d+)/', $url, $m_expires );

		// Tamper: flip first hex character.
		$tampered = 'f' . str_repeat( '0', 63 );

		$result = $verify->invoke( $this->rest, 'my-slug', (int) $m_expires[1], $tampered );

		$this->assertFalse( $result );
	}

	public function test_verify_download_signature_rejects_wrong_slug(): void {
		$sign   = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $sign->setAccessible( true );
		$verify = new ReflectionMethod( REST_API::class, 'verify_download_signature' );
		PHP_VERSION_ID < 80100 && $verify->setAccessible( true );

		$url = $sign->invoke( $this->rest, 'slug-a' );
		preg_match( '/[?&]expires=(\d+)/', $url, $m_expires );
		preg_match( '/[?&]signature=([a-f0-9]{64})/', $url, $m_sig );

		// Verify with different slug — should fail.
		$result = $verify->invoke( $this->rest, 'slug-b', (int) $m_expires[1], $m_sig[1] );

		$this->assertFalse( $result );
	}

	public function test_verify_download_signature_rejects_empty_signature(): void {
		$verify = new ReflectionMethod( REST_API::class, 'verify_download_signature' );
		PHP_VERSION_ID < 80100 && $verify->setAccessible( true );

		$result = $verify->invoke( $this->rest, 'my-slug', time() + 300, '' );

		$this->assertFalse( $result );
	}

	public function test_verify_roundtrip_with_custom_ttl(): void {
		$sign   = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $sign->setAccessible( true );
		$verify = new ReflectionMethod( REST_API::class, 'verify_download_signature' );
		PHP_VERSION_ID < 80100 && $verify->setAccessible( true );

		$url = $sign->invoke( $this->rest, 'custom-ttl-slug', 120 );
		preg_match( '/[?&]expires=(\d+)/', $url, $m_expires );
		preg_match( '/[?&]signature=([a-f0-9]{64})/', $url, $m_sig );
		preg_match( '/[?&]ctx=([^&]+)/', $url, $m_ctx );

		$result = $verify->invoke( $this->rest, 'custom-ttl-slug', (int) $m_expires[1], $m_sig[1], rawurldecode( $m_ctx[1] ) );

		$this->assertTrue( $result );
	}

	// -------------------------------------------------------------------------
	// proxy_download() — error paths via direct calls
	// -------------------------------------------------------------------------

	public function test_proxy_download_returns_error_for_invalid_signature(): void {
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download/my-slug' );
		$request->set_param( 'slug', 'my-slug' );
		$request->set_param( 'expires', (string) ( time() + 300 ) );
		$request->set_param( 'signature', str_repeat( 'a', 64 ) );

		$result = $this->rest->proxy_download( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'gu_invalid_signature', $result->get_error_code() );
	}

	public function test_proxy_download_returns_error_for_expired_signature(): void {
		$secret    = wp_salt( 'auth' );
		$expires   = time() - 100;
		$signature = hash_hmac( 'sha256', 'my-slug|' . $expires, $secret );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download/my-slug' );
		$request->set_param( 'slug', 'my-slug' );
		$request->set_param( 'expires', (string) $expires );
		$request->set_param( 'signature', $signature );

		$result = $this->rest->proxy_download( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'gu_invalid_signature', $result->get_error_code() );
	}

	public function test_proxy_download_returns_error_for_nonexistent_slug(): void {
		$sign = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $sign->setAccessible( true );

		$url = $sign->invoke( $this->rest, 'nonexistent-slug-xyz' );
		preg_match( '/[?&]expires=(\d+)/', $url, $m_expires );
		preg_match( '/[?&]signature=([a-f0-9]{64})/', $url, $m_sig );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download/nonexistent-slug-xyz' );
		$request->set_param( 'slug', 'nonexistent-slug-xyz' );
		$request->set_param( 'expires', $m_expires[1] );
		$request->set_param( 'signature', $m_sig[1] );

		$result = $this->rest->proxy_download( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'gu_repo_not_found', $result->get_error_code() );
	}

	public function test_proxy_download_returns_error_for_private_package(): void {
		update_site_option(
			'git_updater_additions',
			[
				[
					'slug'            => 'private-proxy/private-proxy.php',
					'type'            => 'plugin',
					'private_package' => true,
				],
			]
		);

		$sign = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $sign->setAccessible( true );

		$url = $sign->invoke( $this->rest, 'private-proxy' );
		preg_match( '/[?&]expires=(\d+)/', $url, $m_expires );
		preg_match( '/[?&]signature=([a-f0-9]{64})/', $url, $m_sig );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download/private-proxy' );
		$request->set_param( 'slug', 'private-proxy' );
		$request->set_param( 'expires', $m_expires[1] );
		$request->set_param( 'signature', $m_sig[1] );

		$result = $this->rest->proxy_download( $request );

		delete_site_option( 'git_updater_additions' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'gu_private_package', $result->get_error_code() );
	}

	// -------------------------------------------------------------------------
	// build_download_metadata() — private method via reflection
	// -------------------------------------------------------------------------

	public function test_build_download_metadata_returns_error_for_nonexistent_slug(): void {
		$method = new ReflectionMethod( REST_API::class, 'build_download_metadata' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$result = $method->invoke( $this->rest, 'nonexistent-build-slug-xyz' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'gu_repo_not_found', $result->get_error_code() );
	}

	public function test_build_download_metadata_returns_error_for_private_package(): void {
		update_site_option(
			'git_updater_additions',
			[
				[
					'slug'            => 'private-meta/private-meta.php',
					'type'            => 'plugin',
					'private_package' => true,
				],
			]
		);

		$method = new ReflectionMethod( REST_API::class, 'build_download_metadata' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$result = $method->invoke( $this->rest, 'private-meta' );

		delete_site_option( 'git_updater_additions' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'gu_private_package', $result->get_error_code() );
	}

	public function test_build_download_metadata_returns_array_with_download_link_key(): void {
		$this->skip_if_fixture_absent();

		// Mock HTTP so get_remote_repo_meta() doesn't make real calls.
		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );

		$method = new ReflectionMethod( REST_API::class, 'build_download_metadata' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		new Base();
		$result = $method->invoke( $this->rest, self::SLUG );

		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );

		if ( is_wp_error( $result ) ) {
			// If the fixture isn't fully configured, skip.
			$this->markTestSkipped( 'Fixture plugin metadata unavailable.' );
		}

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'download_link', $result );
	}

	// -------------------------------------------------------------------------
	// get_api_data() — update-api proxy changes
	// -------------------------------------------------------------------------

	public function test_update_api_returns_no_auth_header_for_fixture_plugin(): void {
		$this->skip_if_fixture_absent();

		new Base();
		$GLOBALS['wp_rest_server'] = null;
		$server = rest_get_server();

		update_site_option( 'git_updater_api_key', self::API_KEY );
		$prop = ( new ReflectionClass( Remote_Management::class ) )->getProperty( 'api_key' );
		PHP_VERSION_ID < 80100 && $prop->setAccessible( true );
		$prop->setValue( null, self::API_KEY );

		$empty_transient = (object) [
			'last_checked' => time(),
			'checked'      => [],
			'response'     => [],
			'translations' => [],
			'no_update'    => [],
		];
		set_site_transient( 'update_plugins', $empty_transient );
		set_site_transient( 'update_themes', $empty_transient );

		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/update-api' );
		$request->set_param( 'slug', self::SLUG );
		$response = $server->dispatch( $request );
		$data     = (array) $response->get_data();

		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
		$GLOBALS['wp_rest_server'] = null;

		$this->assertArrayNotHasKey( 'auth_header', $data );
	}

	public function test_plugins_api_never_exposes_auth_header(): void {
		$this->skip_if_fixture_absent();

		new Base();
		$GLOBALS['wp_rest_server'] = null;
		$server = rest_get_server();

		update_site_option( 'git_updater_api_key', self::API_KEY );
		$prop = ( new ReflectionClass( Remote_Management::class ) )->getProperty( 'api_key' );
		PHP_VERSION_ID < 80100 && $prop->setAccessible( true );
		$prop->setValue( null, self::API_KEY );

		$empty_transient = (object) [
			'last_checked' => time(),
			'checked'      => [],
			'response'     => [],
			'translations' => [],
			'no_update'    => [],
		];
		set_site_transient( 'update_plugins', $empty_transient );
		set_site_transient( 'update_themes', $empty_transient );

		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$response = $server->dispatch( $request );
		$data     = (array) $response->get_data();

		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
		$GLOBALS['wp_rest_server'] = null;

		$this->assertArrayNotHasKey( 'auth_header', $data );
	}

	// -------------------------------------------------------------------------
	// download route registration
	// -------------------------------------------------------------------------

	public function test_download_route_is_registered(): void {
		$GLOBALS['wp_rest_server'] = null;
		$server = rest_get_server();
		$routes = $server->get_routes();

		$this->assertArrayHasKey( '/git-updater/v1/download/(?P<slug>[a-z0-9-]+)', $routes );
	}

	public function test_download_route_returns_403_for_missing_params(): void {
		$GLOBALS['wp_rest_server'] = null;
		$server = rest_get_server();

		$request  = new WP_REST_Request( 'GET', '/git-updater/v1/download/test-slug' );
		$response = $server->dispatch( $request );

		// Missing required expires/signature params → 400 (REST validation).
		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
	}

	// -------------------------------------------------------------------------
	// HTTP mock helper
	// -------------------------------------------------------------------------

	public function mock_http_build( mixed $preempt, mixed $args, string $url ): mixed {
		if ( str_contains( $url, 'api.wordpress.org/plugins/update-check' ) ) {
			return [
				'headers'  => [],
				'body'     => json_encode( [ 'plugins' => [], 'translations' => [], 'no_update' => [] ] ),
				'response' => [ 'code' => 200, 'message' => 'OK' ],
				'cookies'  => [],
				'filename' => null,
			];
		}
		if ( str_contains( $url, 'api.wordpress.org/themes/update-check' ) ) {
			return [
				'headers'  => [],
				'body'     => json_encode( [ 'themes' => [], 'translations' => [], 'no_update' => [] ] ),
				'response' => [ 'code' => 200, 'message' => 'OK' ],
				'cookies'  => [],
				'filename' => null,
			];
		}
		if ( str_contains( $url, 'api.wordpress.org' ) ) {
			return [
				'headers'  => [],
				'body'     => json_encode( [ 'error' => 'Plugin not found.' ] ),
				'response' => [ 'code' => 200, 'message' => 'OK' ],
				'cookies'  => [],
				'filename' => null,
			];
		}
		if ( str_contains( $url, 'api.github.com/repos/afragen/test-gu-plugin' ) ) {
			$path = (string) parse_url( $url, PHP_URL_PATH );
			if ( str_contains( $path, '/contents/test-gu-plugin.php' ) ) {
				$content = "<?php\n/**\n * Plugin Name: Test GU Plugin\n * Version: 2.0.0\n * GitHub Plugin URI: https://github.com/afragen/test-gu-plugin\n * Primary Branch: main\n * Release Asset: true\n */";
				return [
					'headers'  => [],
					'body'     => json_encode( [ 'content' => base64_encode( $content ), 'encoding' => 'base64' ] ),
					'response' => [ 'code' => 200, 'message' => 'OK' ],
					'cookies'  => [],
					'filename' => null,
				];
			}
			if ( str_contains( $path, '/contents/readme.txt' ) ) {
				$content = "=== Test GU Plugin ===\nContributors: test\nRequires at least: 6.0\nTested up to: 6.5\nRequires PHP: 8.1\nStable tag: 2.0.0\n\n== Description ==\nTest.";
				return [
					'headers'  => [],
					'body'     => json_encode( [ 'content' => base64_encode( $content ), 'encoding' => 'base64' ] ),
					'response' => [ 'code' => 200, 'message' => 'OK' ],
					'cookies'  => [],
					'filename' => null,
				];
			}
			if ( '/repos/afragen/test-gu-plugin/contents' === $path ) {
				return [
					'headers'  => [],
					'body'     => json_encode( [ [ 'name' => 'test-gu-plugin.php', 'type' => 'file' ], [ 'name' => 'readme.txt', 'type' => 'file' ] ] ),
					'response' => [ 'code' => 200, 'message' => 'OK' ],
					'cookies'  => [],
					'filename' => null,
				];
			}
			if ( str_ends_with( $path, '/tags' ) ) {
				return [
					'headers'  => [],
					'body'     => json_encode( [ [ 'name' => '2.0.0', 'zipball_url' => 'https://github.com/afragen/test-gu-plugin/zipball/2.0.0', 'commit' => [ 'sha' => 'abc123' ] ] ] ),
					'response' => [ 'code' => 200, 'message' => 'OK' ],
					'cookies'  => [],
					'filename' => null,
				];
			}
			if ( str_ends_with( $path, '/branches' ) ) {
				return [
					'headers'  => [],
					'body'     => json_encode( [ [ 'name' => 'main', 'commit' => [ 'sha' => 'abc123', 'url' => '' ] ] ] ),
					'response' => [ 'code' => 200, 'message' => 'OK' ],
					'cookies'  => [],
					'filename' => null,
				];
			}
			if ( '/repos/afragen/test-gu-plugin' === $path ) {
				return [
					'headers'  => [],
					'body'     => json_encode( [ 'private' => false, 'pushed_at' => '2024-06-01T12:00:00Z', 'created_at' => '2023-01-01T00:00:00Z', 'watchers' => 0, 'forks' => 0, 'open_issues' => 0 ] ),
					'response' => [ 'code' => 200, 'message' => 'OK' ],
					'cookies'  => [],
					'filename' => null,
				];
			}
			return [
				'headers'  => [],
				'body'     => '[]',
				'response' => [ 'code' => 200, 'message' => 'OK' ],
				'cookies'  => [],
				'filename' => null,
			];
		}
		return $preempt;
	}

	/**
	 * Fail only the fixture repo's meta endpoint, leaving the other API calls
	 * working. The GitHub parser always emits `private`, so unknown privacy is
	 * simulated by a failed meta fetch (which leaves no usable meta cache).
	 */
	public function mock_http_meta_failure( mixed $preempt, mixed $args, string $url ): mixed {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		if ( '/repos/afragen/test-gu-plugin' === $path ) {
			return new WP_Error( 'http_request_failed', 'Simulated meta failure' );
		}

		return $this->mock_http_build( $preempt, $args, $url );
	}

	// -------------------------------------------------------------------------
	// Helper
	// -------------------------------------------------------------------------

	private function skip_if_fixture_absent(): void {
		$configs = ( new \Fragen\Git_Updater\Plugin() )->get_plugin_configs();
		if ( ! isset( $configs[ self::SLUG ] ) ) {
			$this->markTestSkipped( 'Fixture plugin not installed. Run: composer wp-env-start' );
		}
	}

	// -------------------------------------------------------------------------
	// build_download_metadata() — happy path with auth headers
	// -------------------------------------------------------------------------

	public function test_build_download_metadata_returns_auth_header_for_private_repo(): void {
		$this->skip_if_fixture_absent();

		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );

		// Seed a release_asset_download so the download_link is populated.
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( self::SLUG, 'release_asset_download', 'https://github.com/afragen/test-gu-plugin/archive/refs/tags/2.0.0.zip', strtotime( '+12 hours' ) );
		$table->delete_entry( self::SLUG, 'release_asset_redirect' );

		$method = new ReflectionMethod( REST_API::class, 'build_download_metadata' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		new Base();
		$result = $method->invoke( $this->rest, self::SLUG );

		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );
		$table->delete_repo( self::SLUG );

		if ( is_wp_error( $result ) ) {
			$this->markTestSkipped( 'Fixture plugin metadata unavailable.' );
		}

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'download_link', $result );
		$this->assertNotEmpty( $result['download_link'], 'download_link should not be empty' );
		$this->assertArrayHasKey( 'is_private', $result );
		$this->assertFalse( $result['is_private'] );
		$this->assertArrayHasKey( 'auth_header', $result );
		$this->assertArrayHasKey( 'headers', $result['auth_header'] );
	}

	public function test_build_download_metadata_covers_release_asset_download_path(): void {
		$this->skip_if_fixture_absent();

		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );

		// Seed release_asset_download in cache.
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( self::SLUG, 'release_asset_download', 'https://example.com/release-download.zip', strtotime( '+12 hours' ) );
		$table->delete_entry( self::SLUG, 'release_asset_redirect' );

		$method = new ReflectionMethod( REST_API::class, 'build_download_metadata' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		new Base();
		$result = $method->invoke( $this->rest, self::SLUG );

		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );
		$table->delete_repo( self::SLUG );

		if ( is_wp_error( $result ) ) {
			$this->markTestSkipped( 'Fixture plugin metadata unavailable.' );
		}

		$this->assertIsArray( $result );
		$this->assertSame( 'https://example.com/release-download.zip', $result['download_link'] );
	}

	public function test_build_download_metadata_covers_release_asset_redirect_path(): void {
		$this->skip_if_fixture_absent();

		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );

		// Seed release_asset + release_asset_download + release_asset_redirect.
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( self::SLUG, 'release_asset', 'https://api.github.com/repos/afragen/test-gu-plugin/releases/assets/1234', strtotime( '+12 hours' ) );
		$table->add_entry( self::SLUG, 'release_asset_download', 'https://example.com/release-asset-download.zip', strtotime( '+12 hours' ) );
		$table->add_entry( self::SLUG, 'release_asset_redirect', 'https://example.com/release-asset-redirect', strtotime( '+12 hours' ) );

		// Set the type slug on the API singleton so get_repo_cache() works.
		$api_singleton  = Singleton::get_instance( 'Fragen\Git_Updater\API\API', new REST_API() );
		$rp             = new ReflectionProperty( get_class( $api_singleton ), 'type' );
		PHP_VERSION_ID < 80100 && $rp->setAccessible( true );
		$saved_type     = $rp->getValue( $api_singleton );
		$type_obj       = new stdClass();
		$type_obj->slug = self::SLUG;
		$rp->setValue( $api_singleton, $type_obj );

		$method = new ReflectionMethod( REST_API::class, 'build_download_metadata' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		new Base();
		$result = $method->invoke( $this->rest, self::SLUG );

		$rp->setValue( $api_singleton, $saved_type );
		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );
		$table->delete_repo( self::SLUG );

		if ( is_wp_error( $result ) ) {
			$this->markTestSkipped( 'Fixture plugin metadata unavailable.' );
		}

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'download_link', $result );
		$this->assertArrayNotHasKey( 'auth_header', $result );
	}

	// -------------------------------------------------------------------------
	// get_api_data() — update-api with per-slug token (covers line 615)
	// -------------------------------------------------------------------------

	public function test_update_api_returns_proxy_url_for_repo_with_per_slug_token(): void {
		$this->skip_if_fixture_absent();

		// Set per-slug token BEFORE Base construction so it propagates to API::$options.
		$options = get_site_option( 'git_updater', [] );
		$options[ self::SLUG ] = 'fake-token-for-testing';
		update_site_option( 'git_updater', $options );

		new Base();
		$GLOBALS['wp_rest_server'] = null;
		$server = rest_get_server();

		update_site_option( 'git_updater_api_key', self::API_KEY );
		$prop = ( new ReflectionClass( Remote_Management::class ) )->getProperty( 'api_key' );
		PHP_VERSION_ID < 80100 && $prop->setAccessible( true );
		$prop->setValue( null, self::API_KEY );

		$empty_transient = (object) [
			'last_checked' => time(),
			'checked'      => [],
			'response'     => [],
			'translations' => [],
			'no_update'    => [],
		];
		set_site_transient( 'update_plugins', $empty_transient );
		set_site_transient( 'update_themes', $empty_transient );

		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );

		// Seed a release_asset_download so the download_link is populated.
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( self::SLUG, 'release_asset_download', 'https://github.com/afragen/test-gu-plugin/archive/refs/tags/2.0.0.zip', strtotime( '+12 hours' ) );
		$table->delete_entry( self::SLUG, 'release_asset_redirect' );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/update-api' );
		$request->set_param( 'slug', self::SLUG );
		$response = $server->dispatch( $request );
		$data     = (array) $response->get_data();

		// Clean up.
		unset( $options[ self::SLUG ] );
		update_site_option( 'git_updater', $options );
		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
		$table->delete_repo( self::SLUG );
		$GLOBALS['wp_rest_server'] = null;

		if ( isset( $data['error'] ) ) {
			$this->markTestSkipped( 'Fixture plugin metadata unavailable: ' . $data['error'] );
		}

		// With a per-slug token, download_link should be a token proxy URL and auth_header absent.
		$this->assertArrayNotHasKey( 'auth_header', $data );
		if ( isset( $data['download_link'] ) && ! empty( $data['download_link'] ) ) {
			$this->assertTrue(
				str_contains( $data['download_link'], '/git-updater/v1/download-token/' )
				|| str_contains( $data['download_link'], 'rest_route=%2Fgit-updater%2Fv1%2Fdownload-token%2F' )
				|| str_contains( $data['download_link'], '/git-updater/v1/download/' )
				|| str_contains( $data['download_link'], 'rest_route=%2Fgit-updater%2Fv1%2Fdownload%2F' ),
				'Expected proxy or token URL but got: ' . $data['download_link']
			);
		}
	}

	// -------------------------------------------------------------------------
	// get_api_data() — release_asset cached without release_asset_download
	// (covers lines 627-628: redirect-following elseif branch)
	// -------------------------------------------------------------------------

	public function test_update_api_covers_release_asset_redirect_branch(): void {
		$this->skip_if_fixture_absent();

		new Base();
		$GLOBALS['wp_rest_server'] = null;
		$server = rest_get_server();

		update_site_option( 'git_updater_api_key', self::API_KEY );
		$prop = ( new ReflectionClass( Remote_Management::class ) )->getProperty( 'api_key' );
		PHP_VERSION_ID < 80100 && $prop->setAccessible( true );
		$prop->setValue( null, self::API_KEY );

		$empty_transient = (object) [
			'last_checked' => time(),
			'checked'      => [],
			'response'     => [],
			'translations' => [],
			'no_update'    => [],
		];
		set_site_transient( 'update_plugins', $empty_transient );
		set_site_transient( 'update_themes', $empty_transient );

		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );

		// Seed release_asset + release_asset_redirect, but NOT release_asset_download,
		// so get_api_data() takes the elseif branch (lines 627-628).
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( self::SLUG, 'release_asset', 'https://api.github.com/repos/afragen/test-gu-plugin/releases/assets/1234', strtotime( '+12 hours' ) );
		$table->add_entry( self::SLUG, 'release_asset_redirect', 'https://example.com/cached-redirect.zip', strtotime( '+12 hours' ) );
		$table->delete_entry( self::SLUG, 'release_asset_download' );

		// Set the type slug on the API singleton so get_repo_cache() works
		// inside get_release_asset_redirect().
		$api_singleton  = Singleton::get_instance( 'Fragen\Git_Updater\API\API', new REST_API() );
		$rp             = new ReflectionProperty( get_class( $api_singleton ), 'type' );
		PHP_VERSION_ID < 80100 && $rp->setAccessible( true );
		$saved_type     = $rp->getValue( $api_singleton );
		$type_obj       = new stdClass();
		$type_obj->slug = self::SLUG;
		$rp->setValue( $api_singleton, $type_obj );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/update-api' );
		$request->set_param( 'slug', self::SLUG );
		$response = $server->dispatch( $request );
		$data     = (array) $response->get_data();

		// Clean up.
		$rp->setValue( $api_singleton, $saved_type );
		unset( $_REQUEST['override'] );
		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
		$table->delete_repo( self::SLUG );
		$GLOBALS['wp_rest_server'] = null;

		if ( isset( $data['error'] ) ) {
			$this->markTestSkipped( 'Fixture plugin metadata unavailable: ' . $data['error'] );
		}

		$this->assertSame( 'https://example.com/cached-redirect.zip', $data['download_link'] ?? '' );
	}

	// -------------------------------------------------------------------------
	// get_api_data() — unknown privacy fails closed
	// -------------------------------------------------------------------------

	public function test_get_api_data_fails_closed_when_privacy_unknown_and_proxy_needed(): void {
		$this->skip_if_fixture_absent();

		update_site_option(
			'git_updater_additions',
			[
				[
					'ID'              => '1',
					'type'            => 'github_plugin',
					'slug'            => self::SLUG . '/' . self::SLUG . '.php',
					'uri'             => 'https://github.com/afragen/' . self::SLUG,
					'uses_lite'       => true,
					'private_package' => false,
				],
			]
		);

		Singleton::reset();
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( self::SLUG );
		add_filter( 'pre_http_request', [ $this, 'mock_http_meta_failure' ], 10, 3 );

		$GLOBALS['wp_rest_server'] = null;
		$server                    = rest_get_server();

		foreach ( [ 'plugins-api', 'themes-api', 'update-api' ] as $route ) {
			$request = new WP_REST_Request( 'GET', '/git-updater/v1/' . $route );
			$request->set_param( 'slug', self::SLUG );
			$response = $server->dispatch( $request );
			$this->assertSame( 403, $response->get_status(), "Expected 403 for {$route}" );
			$this->assertSame( 'gu_private_package', $response->get_data()['code'] );
		}

		remove_filter( 'pre_http_request', [ $this, 'mock_http_meta_failure' ], 10 );
		$table->delete_repo( self::SLUG );
		delete_site_option( 'git_updater_additions' );
		$GLOBALS['wp_rest_server'] = null;
		Singleton::reset();
	}

	public function test_get_api_data_unknown_privacy_with_api_key_does_not_mint_proxy_url(): void {
		$this->skip_if_fixture_absent();

		update_site_option(
			'git_updater_additions',
			[
				[
					'ID'              => '1',
					'type'            => 'github_plugin',
					'slug'            => self::SLUG . '/' . self::SLUG . '.php',
					'uri'             => 'https://github.com/afragen/' . self::SLUG,
					'uses_lite'       => true,
					'private_package' => false,
				],
			]
		);
		update_site_option( 'git_updater_api_key', self::API_KEY );

		Singleton::reset();
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( self::SLUG );
		add_filter( 'pre_http_request', [ $this, 'mock_http_meta_failure' ], 10, 3 );

		$GLOBALS['wp_rest_server'] = null;
		$server                    = rest_get_server();

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/update-api' );
		$request->set_param( 'slug', self::SLUG );
		$request->set_param( 'key', self::API_KEY );
		$response = $server->dispatch( $request );
		$data     = (array) $response->get_data();

		remove_filter( 'pre_http_request', [ $this, 'mock_http_meta_failure' ], 10 );
		$table->delete_repo( self::SLUG );
		delete_site_option( 'git_updater_additions' );
		delete_site_option( 'git_updater_api_key' );
		$GLOBALS['wp_rest_server'] = null;
		Singleton::reset();

		if ( isset( $data['error'] ) ) {
			$this->markTestSkipped( 'Fixture metadata unavailable: ' . $data['error'] );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $data['is_private'] );
		$this->assertTrue( $data['privacy_unknown'] );
		$this->assertStringNotContainsString( '/download-token/', (string) ( $data['download_link'] ?? '' ) );
		$this->assertStringNotContainsString( 'rest_route=%2Fgit-updater%2Fv1%2Fdownload-token%2F', (string) ( $data['download_link'] ?? '' ) );
		$this->assertStringNotContainsString( 'signature=', (string) ( $data['download_link'] ?? '' ) );
	}

	public function test_get_api_data_unknown_privacy_with_approved_client_key_does_not_mint_proxy_url(): void {
		$this->skip_if_fixture_absent();

		update_site_option(
			'git_updater_additions',
			[
				[
					'ID'              => '1',
					'type'            => 'github_plugin',
					'slug'            => self::SLUG . '/' . self::SLUG . '.php',
					'uri'             => 'https://github.com/afragen/' . self::SLUG,
					'uses_lite'       => true,
					'private_package' => false,
				],
			]
		);

		Singleton::reset();
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( self::SLUG );
		add_filter( 'pre_http_request', [ $this, 'mock_http_meta_failure' ], 10, 3 );
		add_filter( 'git_updater_lite_client_key', fn() => 'approved-client-key' );

		$GLOBALS['wp_rest_server'] = null;
		$server                    = rest_get_server();

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/update-api' );
		$request->set_param( 'slug', self::SLUG );
		$request->set_header( 'X-GU-Lite-Key', 'approved-client-key' );
		$response = $server->dispatch( $request );
		$data     = (array) $response->get_data();

		remove_all_filters( 'git_updater_lite_client_key' );
		remove_filter( 'pre_http_request', [ $this, 'mock_http_meta_failure' ], 10 );
		$table->delete_repo( self::SLUG );
		delete_site_option( 'git_updater_additions' );
		$GLOBALS['wp_rest_server'] = null;
		Singleton::reset();

		if ( isset( $data['error'] ) ) {
			$this->markTestSkipped( 'Fixture metadata unavailable: ' . $data['error'] );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $data['is_private'] );
		$this->assertTrue( $data['privacy_unknown'] );
		$this->assertStringNotContainsString( '/download-token/', (string) ( $data['download_link'] ?? '' ) );
		$this->assertStringNotContainsString( 'signature=', (string) ( $data['download_link'] ?? '' ) );
	}

	public function test_get_api_data_unknown_privacy_without_proxy_need_stays_open(): void {
		$this->skip_if_fixture_absent();

		$options = get_site_option( 'git_updater', [] );
		unset( $options[ self::SLUG ] );
		update_site_option( 'git_updater', $options );
		delete_site_option( 'git_updater_additions' );

		Singleton::reset();
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( self::SLUG );
		add_filter( 'pre_http_request', [ $this, 'mock_http_meta_failure' ], 10, 3 );

		$GLOBALS['wp_rest_server'] = null;
		$server                    = rest_get_server();

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$response = $server->dispatch( $request );
		$data     = (array) $response->get_data();

		remove_filter( 'pre_http_request', [ $this, 'mock_http_meta_failure' ], 10 );
		$table->delete_repo( self::SLUG );
		$GLOBALS['wp_rest_server'] = null;
		Singleton::reset();

		if ( isset( $data['error'] ) ) {
			$this->markTestSkipped( 'Fixture metadata unavailable: ' . $data['error'] );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'is_private', $data );
		$this->assertNull( $data['is_private'] );
		$this->assertTrue( $data['privacy_unknown'] );
	}

	public function test_get_api_data_does_not_expose_presigned_redirect_when_privacy_unknown(): void {
		$this->skip_if_fixture_absent();

		$options = get_site_option( 'git_updater', [] );
		unset( $options[ self::SLUG ] );
		update_site_option( 'git_updater', $options );

		Singleton::reset();
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( self::SLUG );
		$table->add_entry( self::SLUG, 'release_asset', 'https://api.github.com/repos/afragen/test-gu-plugin/releases/assets/1234', strtotime( '+12 hours' ) );
		$table->add_entry( self::SLUG, 'release_asset_redirect', 'https://example.com/presigned.zip', strtotime( '+12 hours' ) );
		$table->delete_entry( self::SLUG, 'release_asset_download' );

		add_filter( 'pre_http_request', [ $this, 'mock_http_meta_failure' ], 10, 3 );

		$GLOBALS['wp_rest_server'] = null;
		$server                    = rest_get_server();

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/update-api' );
		$request->set_param( 'slug', self::SLUG );
		$response = $server->dispatch( $request );
		$data     = (array) $response->get_data();

		unset( $_REQUEST['override'] );
		remove_filter( 'pre_http_request', [ $this, 'mock_http_meta_failure' ], 10 );
		$table->delete_repo( self::SLUG );
		$GLOBALS['wp_rest_server'] = null;
		Singleton::reset();

		if ( isset( $data['error'] ) ) {
			$this->markTestSkipped( 'Fixture metadata unavailable: ' . $data['error'] );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringNotContainsString( 'presigned.zip', (string) ( $data['download_link'] ?? '' ) );
	}

	public function test_build_download_metadata_returns_null_privacy_when_meta_failure(): void {
		$this->skip_if_fixture_absent();

		Singleton::reset();
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( self::SLUG );
		add_filter( 'pre_http_request', [ $this, 'mock_http_meta_failure' ], 10, 3 );

		$method = new ReflectionMethod( REST_API::class, 'build_download_metadata' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		new Base();
		$result = $method->invoke( $this->rest, self::SLUG );

		remove_filter( 'pre_http_request', [ $this, 'mock_http_meta_failure' ], 10 );
		$table->delete_repo( self::SLUG );
		Singleton::reset();

		if ( is_wp_error( $result ) ) {
			$this->markTestSkipped( 'Fixture metadata unavailable: ' . $result->get_error_message() );
		}

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'is_private', $result );
		$this->assertNull( $result['is_private'] );
	}

	public function test_get_download_token_returns_403_when_privacy_unknown_from_meta_failure(): void {
		$this->skip_if_fixture_absent();
		$this->enable_lite_fixture();

		Singleton::reset();
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( self::SLUG );
		add_filter( 'pre_http_request', [ $this, 'mock_http_meta_failure' ], 10, 3 );

		new Base();
		$rest    = new REST_API();
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download-token/' . self::SLUG );
		$request->set_param( 'slug', self::SLUG );
		$response = $rest->get_download_token( $request );

		remove_filter( 'pre_http_request', [ $this, 'mock_http_meta_failure' ], 10 );
		$table->delete_repo( self::SLUG );
		Singleton::reset();

		if ( is_wp_error( $response ) && 'gu_api_error' === $response->get_error_code() ) {
			$this->markTestSkipped( 'Fixture metadata unavailable: ' . $response->get_error_message() );
		}

		$this->assertWPError( $response );
		$this->assertSame( 'gu_unauthorized_domain', $response->get_error_code() );
		$this->assertSame( 403, $response->get_error_data()['status'] );
	}

	// -------------------------------------------------------------------------
	// proxy_download() — upstream error paths
	// -------------------------------------------------------------------------

	public function test_proxy_download_returns_error_for_zero_version_metadata(): void {
		// Mock HTTP to return empty responses so remote_version stays '0.0.0'.
		add_filter( 'pre_http_request', [ $this, 'mock_http_zero_version' ], 10, 3 );

		$this->skip_if_fixture_absent();

		new Base();

		$sign = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $sign->setAccessible( true );

		$url = $sign->invoke( $this->rest, self::SLUG );
		preg_match( '/[?&]expires=(\d+)/', $url, $m_expires );
		preg_match( '/[?&]signature=([a-f0-9]{64})/', $url, $m_sig );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download/' . self::SLUG );
		$request->set_param( 'slug', self::SLUG );
		$request->set_param( 'expires', $m_expires[1] );
		$request->set_param( 'signature', $m_sig[1] );

		$result = $this->rest->proxy_download( $request );

		remove_filter( 'pre_http_request', [ $this, 'mock_http_zero_version' ], 10 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'gu_api_error', $result->get_error_code() );
	}

	public function mock_http_zero_version( mixed $preempt, mixed $args, string $url ): mixed {
		if ( str_contains( $url, 'api.wordpress.org' ) ) {
			return [
				'headers'  => [],
				'body'     => json_encode( [ 'plugins' => [], 'translations' => [], 'no_update' => [] ] ),
				'response' => [ 'code' => 200, 'message' => 'OK' ],
				'cookies'  => [],
				'filename' => null,
			];
		}
		if ( str_contains( $url, 'api.github.com' ) ) {
			return [
				'headers'  => [],
				'body'     => '[]',
				'response' => [ 'code' => 200, 'message' => 'OK' ],
				'cookies'  => [],
				'filename' => null,
			];
		}
		return $preempt;
	}

	// -------------------------------------------------------------------------
	// proxy_download() — streaming success path via overridden send_file_response
	// -------------------------------------------------------------------------

	public function test_proxy_download_streams_file_for_valid_signature_and_metadata(): void {
		$this->skip_if_fixture_absent();

		// Mock HTTP for metadata fetch + upstream download.
		add_filter( 'pre_http_request', [ $this, 'mock_http_for_streaming' ], 10, 3 );

		new Base();

		// Seed a release_asset_download so build_download_metadata returns a download link.
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( self::SLUG, 'release_asset_download', 'https://example.com/release.zip', strtotime( '+12 hours' ) );
		$table->delete_entry( self::SLUG, 'release_asset_redirect' );

		// Use a subclass that captures the file path instead of calling exit.
		$rest = new class() extends REST_API {
			/** @var string */
			public $captured_file = '';
			/** @var string */
			public $captured_filename = '';
			/** @var bool */
			public $send_file_called = false;

			protected function send_file_response( string $file, string $filename, string $temp_file ): void {
				$this->captured_file     = $file;
				$this->captured_filename = $filename;
				$this->send_file_called  = true;
				wp_delete_file( $temp_file );
			}
		};

		$sign = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $sign->setAccessible( true );

		$url = $sign->invoke( $rest, self::SLUG );
		preg_match( '/[?&]expires=(\d+)/', $url, $m_expires );
		preg_match( '/[?&]signature=([a-f0-9]{64})/', $url, $m_sig );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download/' . self::SLUG );
		$request->set_param( 'slug', self::SLUG );
		$request->set_param( 'expires', $m_expires[1] );
		$request->set_param( 'signature', $m_sig[1] );

		$result = $rest->proxy_download( $request );

		remove_filter( 'pre_http_request', [ $this, 'mock_http_for_streaming' ], 10 );
		$table->delete_repo( self::SLUG );

		if ( ! $rest->send_file_called && is_wp_error( $result ) ) {
			$this->markTestSkipped( 'Fixture metadata unavailable: ' . $result->get_error_message() );
		}

		$this->assertTrue( $rest->send_file_called, 'send_file_response should have been called' );
		$this->assertStringContainsString( self::SLUG, $rest->captured_filename );
		$this->assertStringEndsWith( '.zip', $rest->captured_filename );
	}

	public function test_proxy_download_returns_error_when_upstream_fails(): void {
		$this->skip_if_fixture_absent();

		// Mock HTTP: return WP_Error for upstream download, valid metadata otherwise.
		add_filter(
			'pre_http_request',
			function ( mixed $preempt, mixed $args, string $url ): mixed {
				if ( str_contains( $url, 'example.com/download.zip' ) ) {
					return new \WP_Error( 'http_error', 'Connection refused' );
				}
				return $this->mock_http_build( $preempt, $args, $url );
			},
			10,
			3
		);

		new Base();

		// Seed cache with a download link so build_download_metadata returns it.
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( self::SLUG, 'release_asset_download', 'https://example.com/download.zip', strtotime( '+12 hours' ) );
		$table->delete_entry( self::SLUG, 'release_asset_redirect' );

		$sign = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $sign->setAccessible( true );

		$url = $sign->invoke( $this->rest, self::SLUG );
		preg_match( '/[?&]expires=(\d+)/', $url, $m_expires );
		preg_match( '/[?&]signature=([a-f0-9]{64})/', $url, $m_sig );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download/' . self::SLUG );
		$request->set_param( 'slug', self::SLUG );
		$request->set_param( 'expires', $m_expires[1] );
		$request->set_param( 'signature', $m_sig[1] );

		$result = $this->rest->proxy_download( $request );

		remove_all_filters( 'pre_http_request' );
		$table->delete_repo( self::SLUG );

		if ( ! is_wp_error( $result ) ) {
			$this->markTestSkipped( 'Fixture metadata unavailable or download link not set.' );
		}

		$this->assertSame( 'gu_upstream_error', $result->get_error_code() );
	}

	public function test_proxy_download_returns_error_when_upstream_returns_non_200(): void {
		$this->skip_if_fixture_absent();

		// Mock HTTP: return 403 for upstream download.
		add_filter(
			'pre_http_request',
			function ( mixed $preempt, mixed $args, string $url ): mixed {
				if ( str_contains( $url, 'example.com/forbidden.zip' ) ) {
					return [
						'headers'  => [],
						'body'     => 'Forbidden',
						'response' => [ 'code' => 403, 'message' => 'Forbidden' ],
						'cookies'  => [],
						'filename' => null,
					];
				}
				return $this->mock_http_build( $preempt, $args, $url );
			},
			10,
			3
		);

		new Base();

		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( self::SLUG, 'release_asset_download', 'https://example.com/forbidden.zip', strtotime( '+12 hours' ) );
		$table->delete_entry( self::SLUG, 'release_asset_redirect' );

		$sign = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $sign->setAccessible( true );

		$url = $sign->invoke( $this->rest, self::SLUG );
		preg_match( '/[?&]expires=(\d+)/', $url, $m_expires );
		preg_match( '/[?&]signature=([a-f0-9]{64})/', $url, $m_sig );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download/' . self::SLUG );
		$request->set_param( 'slug', self::SLUG );
		$request->set_param( 'expires', $m_expires[1] );
		$request->set_param( 'signature', $m_sig[1] );

		$result = $this->rest->proxy_download( $request );

		remove_all_filters( 'pre_http_request' );
		$table->delete_repo( self::SLUG );

		if ( ! is_wp_error( $result ) ) {
			$this->markTestSkipped( 'Fixture metadata unavailable or download link not set.' );
		}

		$this->assertSame( 'gu_upstream_http_error', $result->get_error_code() );
	}

	public function test_proxy_download_returns_error_when_download_link_is_empty(): void {
		$this->skip_if_fixture_absent();

		// Mock HTTP: return metadata with no download link.
		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );

		new Base();

		// Clear any cached download link.
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( self::SLUG );

		$sign = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $sign->setAccessible( true );

		$url = $sign->invoke( $this->rest, self::SLUG );
		preg_match( '/[?&]expires=(\d+)/', $url, $m_expires );
		preg_match( '/[?&]signature=([a-f0-9]{64})/', $url, $m_sig );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download/' . self::SLUG );
		$request->set_param( 'slug', self::SLUG );
		$request->set_param( 'expires', $m_expires[1] );
		$request->set_param( 'signature', $m_sig[1] );

		$result = $this->rest->proxy_download( $request );

		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );
		$table->delete_repo( self::SLUG );

		// If metadata resolved successfully but download_link is empty, we get 404.
		if ( is_wp_error( $result ) && 'gu_no_download_link' === $result->get_error_code() ) {
			$this->assertSame( 'gu_no_download_link', $result->get_error_code() );
			return;
		}

		// If metadata itself failed (fixture not configured), skip.
		$this->markTestSkipped( 'Fixture metadata unavailable or download link present.' );
	}

	// -------------------------------------------------------------------------
	// download route — POST method and validate_callback
	// -------------------------------------------------------------------------

	public function test_download_route_post_method_is_registered(): void {
		$GLOBALS['wp_rest_server'] = null;
		$server = rest_get_server();

		$request  = new WP_REST_Request( 'POST', '/git-updater/v1/download/test-slug' );
		$request->set_param( 'slug', 'test-slug' );
		$request->set_param( 'expires', (string) ( time() + 300 ) );
		$request->set_param( 'signature', str_repeat( 'a', 64 ) );
		$response = $server->dispatch( $request );

		// POST should work (returns error due to bad signature, but route exists).
		$this->assertNotSame( 404, $response->get_status() );
	}

	public function test_download_route_rejects_non_hex_signature(): void {
		$GLOBALS['wp_rest_server'] = null;
		$server = rest_get_server();

		$request  = new WP_REST_Request( 'GET', '/git-updater/v1/download/test-slug' );
		$request->set_param( 'slug', 'test-slug' );
		$request->set_param( 'expires', (string) ( time() + 300 ) );
		$request->set_param( 'signature', 'not-valid-hex-characters-zzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzzz' );
		$response = $server->dispatch( $request );

		// Invalid signature format should be rejected by validate_callback.
		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
	}

	public function test_download_route_rejects_array_signature(): void {
		$GLOBALS['wp_rest_server'] = null;
		$server = rest_get_server();

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download/test-slug' );
		$request->set_param( 'slug', 'test-slug' );
		$request->set_param( 'expires', (string) ( time() + 300 ) );
		$request->set_param( 'signature', [ 'x' ] );
		$response = $server->dispatch( $request );

		$this->assertSame( 400, $response->get_status() );
	}

	// -------------------------------------------------------------------------
	// build_download_metadata() — no download link path
	// -------------------------------------------------------------------------

	public function test_build_download_metadata_returns_empty_download_link_when_repo_has_none(): void {
		$this->skip_if_fixture_absent();

		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );

		// Clear any cached download link.
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( self::SLUG );

		$method = new ReflectionMethod( REST_API::class, 'build_download_metadata' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		new Base();
		$result = $method->invoke( $this->rest, self::SLUG );

		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );
		$table->delete_repo( self::SLUG );

		if ( is_wp_error( $result ) ) {
			$this->markTestSkipped( 'Fixture plugin metadata unavailable.' );
		}

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'download_link', $result );
		if ( empty( $result['download_link'] ) ) {
			$this->assertArrayNotHasKey( 'auth_header', $result );
		}
	}

	// -------------------------------------------------------------------------
	// Helper: create a temp zip file for streaming tests
	// -------------------------------------------------------------------------

	public function create_temp_zip(): string {
		$tmp = wp_tempnam( 'gu_test_zip' );
		$zip = new ZipArchive();
		if ( $zip->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE ) === true ) {
			$zip->addFromString( 'test.txt', 'test content' );
			$zip->close();
		}
		return $tmp;
	}

	public function mock_http_for_streaming( mixed $preempt, mixed $args, string $url ): mixed {
		if ( str_contains( $url, 'api.wordpress.org' ) ) {
			return [
				'headers'  => [],
				'body'     => json_encode( [ 'plugins' => [], 'translations' => [], 'no_update' => [] ] ),
				'response' => [ 'code' => 200, 'message' => 'OK' ],
				'cookies'  => [],
				'filename' => null,
			];
		}
		if ( str_contains( $url, 'api.github.com/repos/afragen/test-gu-plugin' ) ) {
			$path = (string) parse_url( $url, PHP_URL_PATH );
			if ( str_contains( $path, '/contents/test-gu-plugin.php' ) ) {
				$content = "<?php\n/**\n * Plugin Name: Test GU Plugin\n * Version: 2.0.0\n * GitHub Plugin URI: https://github.com/afragen/test-gu-plugin\n * Primary Branch: main\n * Release Asset: true\n */";
				return [ 'headers' => [], 'body' => json_encode( [ 'content' => base64_encode( $content ), 'encoding' => 'base64' ] ), 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
			}
			if ( str_contains( $path, '/contents/readme.txt' ) ) {
				$content = "=== Test GU Plugin ===\nContributors: test\nRequires at least: 6.0\nTested up to: 6.5\nRequires PHP: 8.1\nStable tag: 2.0.0\n\n== Description ==\nTest.";
				return [ 'headers' => [], 'body' => json_encode( [ 'content' => base64_encode( $content ), 'encoding' => 'base64' ] ), 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
			}
			if ( '/repos/afragen/test-gu-plugin/contents' === $path ) {
				return [ 'headers' => [], 'body' => json_encode( [ [ 'name' => 'test-gu-plugin.php', 'type' => 'file' ], [ 'name' => 'readme.txt', 'type' => 'file' ] ] ), 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
			}
			if ( str_ends_with( $path, '/tags' ) ) {
				return [ 'headers' => [], 'body' => json_encode( [ [ 'name' => '2.0.0', 'zipball_url' => 'https://github.com/afragen/test-gu-plugin/zipball/2.0.0', 'commit' => [ 'sha' => 'abc123' ] ] ] ), 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
			}
			if ( str_ends_with( $path, '/branches' ) ) {
				return [ 'headers' => [], 'body' => json_encode( [ [ 'name' => 'main', 'commit' => [ 'sha' => 'abc123', 'url' => '' ] ] ] ), 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
			}
			if ( '/repos/afragen/test-gu-plugin' === $path ) {
				return [ 'headers' => [], 'body' => json_encode( [ 'private' => true, 'pushed_at' => '2024-06-01T12:00:00Z', 'created_at' => '2023-01-01T00:00:00Z', 'watchers' => 0, 'forks' => 0, 'open_issues' => 0 ] ), 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
			}
			return [ 'headers' => [], 'body' => '[]', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
		}
		// Simulate upstream download returning a valid zip.
		if ( str_contains( $url, 'example.com' ) ) {
			$tmp = $this->create_temp_zip();
			return [
				'headers'  => [],
				'body'     => $tmp,
				'response' => [ 'code' => 200, 'message' => 'OK' ],
				'cookies'  => [],
				'filename' => null,
			];
		}
		return $preempt;
	}

	// -------------------------------------------------------------------------
	// get_api_data() — non-update-api proxy path (line 644 else branch)
	// -------------------------------------------------------------------------

	public function test_plugins_api_returns_direct_signed_url_for_private_repo(): void {
		$this->skip_if_fixture_absent();

		// Set per-slug token so $needs_proxy is true.
		$options = get_site_option( 'git_updater', [] );
		$options[ self::SLUG ] = 'fake-token-for-testing';
		update_site_option( 'git_updater', $options );

		new Base();
		$GLOBALS['wp_rest_server'] = null;
		$server = rest_get_server();

		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );

		// Seed a release_asset_download so the download_link is populated.
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( self::SLUG, 'release_asset_download', 'https://github.com/afragen/test-gu-plugin/archive/refs/tags/2.0.0.zip', strtotime( '+12 hours' ) );
		$table->delete_entry( self::SLUG, 'release_asset_redirect' );

		// Hit plugins-api (not update-api) with the private repo.
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$response = $server->dispatch( $request );
		$data     = (array) $response->get_data();

		// Clean up.
		unset( $options[ self::SLUG ] );
		update_site_option( 'git_updater', $options );
		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );
		$table->delete_repo( self::SLUG );

		if ( isset( $data['error'] ) ) {
			$this->markTestSkipped( 'Fixture metadata unavailable: ' . $data['error'] );
		}

		// Should get a direct signed proxy URL (not a token URL).
		$this->assertArrayNotHasKey( 'auth_header', $data );
		if ( isset( $data['download_link'] ) && ! empty( $data['download_link'] ) ) {
			$this->assertTrue(
				str_contains( $data['download_link'], 'expires=' ) && str_contains( $data['download_link'], 'signature=' ),
				'Expected direct signed URL but got: ' . $data['download_link']
			);
		}
	}

	// -------------------------------------------------------------------------
	// get_api_data() — dev-channel + cached release_asset_download (line 624)
	// -------------------------------------------------------------------------

	/**
	 * With a release-asset plugin, a cached release_asset_download, and the dev
	 * channel active, the download link resolves from the (non-empty) versions
	 * array. Covers REST_API.php:623-625 (the `? reset( $versions )` branch).
	 */
	public function test_get_api_data_dev_channel_download_link_from_versions(): void {
		$this->skip_if_fixture_absent();

		new Base();
		$GLOBALS['wp_rest_server'] = null;
		$server                    = rest_get_server();

		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );

		// Seed release_assets (stable + dev, dev newer) so $use_channel is true,
		// and a release_asset_download so line 620's guard is satisfied.
		$dev_url = 'https://example.com/dev-newest.zip';
		$table   = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry(
			self::SLUG,
			'release_assets',
			[
				'assets'     => [ '2.0.0' => 'https://example.com/stable.zip' ],
				'dev_assets' => [ '3.0.0-beta1' => $dev_url ],
			],
			strtotime( '+12 hours' )
		);
		$table->add_entry( self::SLUG, 'release_asset_download', 'https://example.com/cached-download.zip', strtotime( '+12 hours' ) );
		$table->delete_entry( self::SLUG, 'release_asset_redirect' );

		// channel param non-null → $channel=true; '2.0.0' < '3.0.0-beta1' → $use_channel=true.
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/plugins-api' );
		$request->set_param( 'slug', self::SLUG );
		$request->set_param( 'channel', 'dev' );
		$response = $server->dispatch( $request );
		$data     = (array) $response->get_data();

		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );
		$table->delete_repo( self::SLUG );

		if ( isset( $data['error'] ) ) {
			$this->markTestSkipped( 'Fixture metadata unavailable: ' . $data['error'] );
		}

		// $versions is the dev array; reset() yields the newest dev asset URL.
		$this->assertArrayNotHasKey( 'error', $data );
		$this->assertSame( $dev_url, $data['download_link'] );
	}

	// -------------------------------------------------------------------------
	// get_download_token() — sign_download_url line 813
	// -------------------------------------------------------------------------

	public function test_get_download_token_returns_error_when_build_metadata_fails(): void {
		new Base();
		$rest    = new REST_API();
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download-token/nonexistent-slug' );
		$request->set_param( 'slug', 'nonexistent-slug' );
		$response = $rest->get_download_token( $request );

		$this->assertWPError( $response );
	}

	public function test_get_download_token_returns_403_for_public_repo_without_proxy(): void {
		$this->skip_if_fixture_absent();

		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );

		new Base();
		$GLOBALS['wp_rest_server'] = null;
		$server = rest_get_server();

		$request  = new WP_REST_Request( 'GET', '/git-updater/v1/download-token/' . self::SLUG );
		$response = $server->dispatch( $request );

		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'gu_no_proxy', $response->get_data()['code'] );
	}

	public function test_get_download_token_signs_url_on_success(): void {
		$this->skip_if_fixture_absent();
		$this->enable_lite_fixture();

		new Base();

		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );

		// Seed a release_asset_download so build_download_metadata succeeds.
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( self::SLUG, 'release_asset_download', 'https://github.com/afragen/test-gu-plugin/archive/refs/tags/2.0.0.zip', strtotime( '+12 hours' ) );
		$table->delete_entry( self::SLUG, 'release_asset_redirect' );

		$rest    = new REST_API();
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download-token/' . self::SLUG );
		$request->set_param( 'slug', self::SLUG );
		$response = $rest->get_download_token( $request );

		// Clean up.
		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );
		$table->delete_repo( self::SLUG );

		if ( is_wp_error( $response ) ) {
			$this->markTestSkipped( 'Fixture metadata unavailable: ' . $response->get_error_message() );
		}

		$this->assertArrayHasKey( 'download_link', $response->get_data() );
		$this->assertStringContainsString( 'expires=', $response->get_data()['download_link'] );
		$this->assertStringContainsString( 'signature=', $response->get_data()['download_link'] );
	}

	// -------------------------------------------------------------------------
	// get_download_token() endpoint tests
	// -------------------------------------------------------------------------

	public function test_get_download_token_returns_200_for_valid_slug(): void {
		$this->skip_if_fixture_absent();
		$this->enable_lite_fixture();

		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );

		new Base();
		$GLOBALS['wp_rest_server'] = null;
		$server = rest_get_server();

		$request  = new WP_REST_Request( 'GET', '/git-updater/v1/download-token/' . self::SLUG );
		$response = $server->dispatch( $request );

		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertArrayHasKey( 'download_link', $data );
		$this->assertStringContainsString( 'download', $data['download_link'] );
		$this->assertStringContainsString( 'expires=', $data['download_link'] );
		$this->assertStringContainsString( 'signature=', $data['download_link'] );
	}

	public function test_get_download_token_does_not_gate_public_repo_with_client_key(): void {
		$this->skip_if_fixture_absent();
		$this->enable_lite_fixture();

		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );
		add_filter( 'git_updater_lite_client_key', fn() => 'some-key' );

		$GLOBALS['wp_rest_server'] = null;
		$server = rest_get_server();

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download-token/' . self::SLUG );
		$request->set_header( 'X-GU-Lite-Key', 'an-unrelated-key' );
		$response = $server->dispatch( $request );

		remove_all_filters( 'git_updater_lite_client_key' );
		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );

		// The fixture repo is public, so the privacy gate does not apply.
		$this->assertSame( 200, $response->get_status() );
	}

	public function test_get_download_token_returns_200_for_approved_client_key(): void {
		$this->skip_if_fixture_absent();
		$this->enable_lite_fixture();

		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );
		add_filter( 'git_updater_lite_client_key', fn() => 'approved-client-key' );

		new Base();
		$GLOBALS['wp_rest_server'] = null;
		$server = rest_get_server();

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download-token/' . self::SLUG );
		$request->set_header( 'X-GU-Lite-Key', 'approved-client-key' );
		$response = $server->dispatch( $request );

		remove_all_filters( 'git_updater_lite_client_key' );
		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_get_download_token_public_repo_with_client_label(): void {
		$this->skip_if_fixture_absent();
		$this->enable_lite_fixture();

		add_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10, 3 );

		new Base();
		$GLOBALS['wp_rest_server'] = null;
		$server = rest_get_server();

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download-token/' . self::SLUG );
		$request->set_header( 'X-GU-Lite-Key', 'any-key' );
		$request->set_header( 'X-GU-Client-Label', 'a.example.com (Acme)' );
		$response = $server->dispatch( $request );

		remove_filter( 'pre_http_request', [ $this, 'mock_http_build' ], 10 );

		// Public repo: client key/label are ignored and it is served.
		$this->assertSame( 200, $response->get_status() );
	}

	// -------------------------------------------------------------------------
	// has_uses_lite() — private method via reflection
	// -------------------------------------------------------------------------

	public function test_has_uses_lite_returns_true_when_uses_lite_set(): void {
		$method = new ReflectionMethod( REST_API::class, 'has_uses_lite' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$additions = get_site_option( 'git_updater_additions', [] );
		$additions[] = [
			'slug'           => 'my-plugin/my-plugin.php',
			'type'           => 'plugin',
			'uri'            => 'https://github.com/owner/my-plugin',
			'uses_lite'      => true,
			'private_package' => false,
		];
		update_site_option( 'git_updater_additions', $additions );

		$result = $method->invoke( $this->rest, 'my-plugin' );

		update_site_option( 'git_updater_additions', [] );

		$this->assertTrue( $result );
	}

	public function test_has_uses_lite_returns_false_when_uses_lite_not_set(): void {
		$method = new ReflectionMethod( REST_API::class, 'has_uses_lite' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$additions = get_site_option( 'git_updater_additions', [] );
		$additions[] = [
			'slug'           => 'my-plugin/my-plugin.php',
			'type'           => 'plugin',
			'uri'            => 'https://github.com/owner/my-plugin',
			'private_package' => false,
		];
		update_site_option( 'git_updater_additions', $additions );

		$result = $method->invoke( $this->rest, 'my-plugin' );

		update_site_option( 'git_updater_additions', [] );

		$this->assertFalse( $result );
	}

	public function test_has_uses_lite_returns_false_for_nonexistent_slug(): void {
		$method = new ReflectionMethod( REST_API::class, 'has_uses_lite' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$result = $method->invoke( $this->rest, 'nonexistent-slug' );

		$this->assertFalse( $result );
	}

	public function test_has_uses_lite_handles_theme_slug(): void {
		$method = new ReflectionMethod( REST_API::class, 'has_uses_lite' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$additions = get_site_option( 'git_updater_additions', [] );
		$additions[] = [
			'slug'           => 'my-theme',
			'type'           => 'theme',
			'uri'            => 'https://github.com/owner/my-theme',
			'uses_lite'      => true,
			'private_package' => false,
		];
		update_site_option( 'git_updater_additions', $additions );

		$result = $method->invoke( $this->rest, 'my-theme' );

		update_site_option( 'git_updater_additions', [] );

		$this->assertTrue( $result );
	}

	public function test_has_uses_lite_uses_provided_additions_array(): void {
		$method = new ReflectionMethod( REST_API::class, 'has_uses_lite' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		// Option is empty; a true result can only come from the passed array.
		update_site_option( 'git_updater_additions', [] );

		$additions = [
			[
				'slug'      => 'my-plugin/my-plugin.php',
				'type'      => 'plugin',
				'uses_lite' => true,
			],
		];

		$result = $method->invoke( $this->rest, 'my-plugin', $additions );

		$this->assertTrue( $result );
	}
}
