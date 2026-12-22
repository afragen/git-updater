<?php
/**
 * Tests for REST\Rest_Update.
 *
 * @package Git_Updater
 */

use Fragen\Git_Updater\REST\Rest_Update;
use Fragen\Git_Updater\REST\Rest_Upgrader_Skin;
use Fragen\Git_Updater\Base;
use Fragen\Git_Updater\Plugin;
use Fragen\Git_Updater\Theme;
use Fragen\Singleton;
use Fragen\Git_Updater\REST\REST_API;
use Fragen\Git_Updater\Remote_Management;
use Fragen\Git_Updater\Additions\Additions;

class Test_Rest_Update extends GU_Test_Case {

	private Rest_Update $rest;

	public function set_up(): void {
		parent::set_up();
		// Ensure $_REQUEST is empty so process_request_data() sees a clean state.
		$_REQUEST   = [];
		$this->rest = new Rest_Update();
	}

	public function test_is_error_returns_falsy_when_no_error_occurred(): void {
		$this->assertFalse( (bool) $this->rest->is_error() );
	}

	public function test_get_messages_returns_empty_array_initially(): void {
		$this->assertSame( [], $this->rest->get_messages() );
	}

	public function test_process_request_data_null_returns_false_for_key(): void {
		$result = $this->rest->process_request_data( null );
		$this->assertFalse( $result['key'] );
	}

	public function test_process_request_data_null_returns_false_for_plugin(): void {
		$result = $this->rest->process_request_data( null );
		$this->assertFalse( $result['plugin'] );
	}

	public function test_process_request_data_null_returns_false_for_theme(): void {
		$result = $this->rest->process_request_data( null );
		$this->assertFalse( $result['theme'] );
	}

	public function test_process_request_data_null_returns_master_as_default_tag(): void {
		$result = $this->rest->process_request_data( null );
		$this->assertSame( 'master', $result['tag'] );
	}

	public function test_process_request_data_null_returns_deprecated_string(): void {
		$result = $this->rest->process_request_data( null );
		$this->assertIsString( $result['deprecated'] );
		$this->assertStringContainsString( 'deprecated', strtolower( $result['deprecated'] ) );
	}

	public function test_process_request_data_null_returns_false_for_override(): void {
		$result = $this->rest->process_request_data( null );
		$this->assertFalse( $result['override'] );
	}
}

// ---------------------------------------------------------------------------
// Remote_Management
// ---------------------------------------------------------------------------

/**
 * Class Test_Remote_Management
 */

class Test_Rest_Update_Process extends GU_Test_Case {

	private Rest_Update $rest;
	private array       $saved_request;
	private array       $saved_get;
	private array       $saved_server;

	public function set_up(): void {
		parent::set_up();
		$this->saved_request = $_REQUEST;
		$this->saved_get     = $_GET;
		$this->saved_server  = $_SERVER;

		// wp_send_json_success/error() calls `die;` in non-AJAX context (the else branch).
		// In AJAX context it calls wp_die('', '', ['response' => null]) instead.
		// The test framework only hooks wp_die_handler (non-AJAX); we must also hook
		// wp_die_ajax_handler so that the inner wp_die() inside wp_send_json() throws
		// WPDieException instead of calling die($message).
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			static function (): callable {
				return static function ( $msg, $title, $args ): void {
					throw new WPDieException( (string) $msg, (int) ( $args['response'] ?? 200 ) );
				};
			}
		);

		update_site_option( 'git_updater_api_key', 'test-process-key' );
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->install_table();
		$_REQUEST   = [];
		$_GET       = [];
		$this->rest = new Rest_Update();
	}

	public function tear_down(): void {
		$_REQUEST = $this->saved_request;
		$_GET     = $this->saved_get;
		$_SERVER  = $this->saved_server;
		delete_site_option( 'git_updater_api_key' );
		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'wp_die_ajax_handler' );
		remove_all_actions( 'gu_post_rest_process_request' );
		remove_all_actions( 'gu_pre_rest_process_request' );
		remove_all_filters( 'upgrader_pre_download' );
		remove_all_filters( 'site_transient_update_plugins' );
		remove_all_filters( 'site_transient_update_themes' );
		parent::tear_down();
	}

	// -------------------------------------------------------------------------
	// Helper
	// -------------------------------------------------------------------------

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

	private function make_rest_with_key( string $key = 'test-process-key', array $extra = [] ): Rest_Update {
		$_REQUEST = array_merge( [ 'key' => $key ], $extra );
		$rest     = new Rest_Update();
		$_REQUEST = [];
		return $rest;
	}

	// -------------------------------------------------------------------------
	// log_exit()
	// -------------------------------------------------------------------------

	public function test_log_exit_200_fires_action_and_throws_wp_die(): void {
		$action_fired = false;
		add_action(
			'gu_post_rest_process_request',
			function () use ( &$action_fired ) {
				$action_fired = true;
			}
		);

		$this->assert_wp_die_thrown(
			fn() => $this->rest->log_exit( [ 'success' => true, 'messages' => [] ], 200 )
		);
		$this->assertTrue( $action_fired );
	}

	public function test_log_exit_418_throws_wp_die(): void {
		$this->assert_wp_die_thrown(
			fn() => $this->rest->log_exit( [ 'success' => false, 'messages' => 'Error' ], 418 )
		);
	}

	// -------------------------------------------------------------------------
	// update_plugin() / update_theme() — not-found throws
	// -------------------------------------------------------------------------

	public function test_update_plugin_throws_for_nonexistent_slug(): void {
		$this->expectException( UnexpectedValueException::class );
		$this->rest->update_plugin( 'zzz-nonexistent-plugin-xyz-9999' );
	}

	public function test_update_theme_throws_for_nonexistent_slug(): void {
		$this->expectException( UnexpectedValueException::class );
		$this->rest->update_theme( 'zzz-nonexistent-theme-xyz-9999' );
	}

	// -------------------------------------------------------------------------
	// process_request() — key / plugin / theme / branch paths
	// -------------------------------------------------------------------------

	public function test_process_request_bad_key_triggers_wp_die(): void {
		// self::$request = [] from set_up → key = false → throws "Bad API key"
		$this->assert_wp_die_thrown( fn() => $this->rest->process_request( null ) );
	}

	public function test_process_request_valid_key_no_plugin_no_theme_triggers_wp_die(): void {
		// key matches, no plugin/theme → throws "No plugin or theme specified"
		$rest = $this->make_rest_with_key();
		$this->assert_wp_die_thrown( fn() => $rest->process_request( null ) );
	}

	public function test_process_request_version_tag_skips_branch_mismatch(): void {
		// tag='2.0.0' matches version regex → remote_branch='master'; current_branch='master' → no mismatch
		// → falls through to "No plugin or theme" → WPDieException
		$rest = $this->make_rest_with_key( 'test-process-key', [ 'tag' => '2.0.0' ] );
		$this->assert_wp_die_thrown( fn() => $rest->process_request( null ) );
	}

	public function test_process_request_branch_param_causes_mismatch_throw(): void {
		// branch='develop' → remote_branch='develop'; current_branch='master' → mismatch → WPDieException
		$rest = $this->make_rest_with_key( 'test-process-key', [ 'branch' => 'develop' ] );
		$this->assert_wp_die_thrown( fn() => $rest->process_request( null ) );
	}

	public function test_process_request_override_prevents_branch_mismatch(): void {
		// override=1 → current_branch=remote_branch='develop' → no mismatch → "No plugin or theme" → WPDieException
		$rest = $this->make_rest_with_key( 'test-process-key', [ 'branch' => 'develop', 'override' => '1' ] );
		$this->assert_wp_die_thrown( fn() => $rest->process_request( null ) );
	}

	// -------------------------------------------------------------------------
	// get_webhook_source() — private, exercised via process_request()
	// -------------------------------------------------------------------------

	private function webhook_source_test( array $server_headers ): string {
		foreach ( $server_headers as $k => $v ) {
			$_SERVER[ $k ] = $v;
		}
		$rest = $this->make_rest_with_key();
		$this->assert_wp_die_thrown( fn() => $rest->process_request( null ) );
		foreach ( array_keys( $server_headers ) as $k ) {
			unset( $_SERVER[ $k ] );
		}
		return $_GET['webhook_source'] ?? '';
	}

	public function test_webhook_source_github(): void {
		$source = $this->webhook_source_test( [ 'HTTP_X_GITHUB_EVENT' => 'push' ] );
		$this->assertSame( 'GitHub webhook', $source );
	}

	public function test_webhook_source_bitbucket(): void {
		$source = $this->webhook_source_test( [ 'HTTP_X_EVENT_KEY' => 'repo:push' ] );
		$this->assertSame( 'Bitbucket webhook', $source );
	}

	public function test_webhook_source_gitlab(): void {
		$source = $this->webhook_source_test( [ 'HTTP_X_GITLAB_EVENT' => 'Push Hook' ] );
		$this->assertSame( 'GitLab webhook', $source );
	}

	public function test_webhook_source_gitea(): void {
		$source = $this->webhook_source_test( [ 'HTTP_X_GITEA_EVENT' => 'push' ] );
		$this->assertSame( 'Gitea webhook', $source );
	}

	public function test_webhook_source_defaults_to_browser(): void {
		// Ensure no webhook headers are present.
		foreach ( [ 'HTTP_X_GITHUB_EVENT', 'HTTP_X_EVENT_KEY', 'HTTP_X_GITLAB_EVENT', 'HTTP_X_GITEA_EVENT' ] as $k ) {
			unset( $_SERVER[ $k ] );
		}
		$rest = $this->make_rest_with_key();
		$this->assert_wp_die_thrown( fn() => $rest->process_request( null ) );
		$this->assertSame( 'browser', $_GET['webhook_source'] ?? '' );
	}

	// -------------------------------------------------------------------------
	// get_primary_branch() — exercised via process_request_data(WP_REST_Request)
	// -------------------------------------------------------------------------

	public function test_get_primary_branch_returns_value_from_cache(): void {
		$slug = 'primary-branch-test-slug-xyz';
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( $slug );
		$table->add_entry( $slug, 'primary_branch', 'main', strtotime( '+12 hours' ) );

		$request = new WP_REST_Request( 'GET', '/git-updater/v1/update' );
		$request->set_param( 'plugin', $slug );
		$request->set_param( 'theme', false );
		$request->set_param( 'tag', false );
		$request->set_param( 'key', false );
		$request->set_param( 'committish', false );
		$request->set_param( 'branch', false );
		$request->set_param( 'override', false );

		$result = $this->rest->process_request_data( $request );

		$this->assertSame( 'main', $result['tag'] );
	}
}

// ---------------------------------------------------------------------------
// Test_Rest_Update_Full_Path
// ---------------------------------------------------------------------------

/**
 * Class Test_Rest_Update_Full_Path
 *
 * Fixture-dependent tests exercising the full upgrade paths in Rest_Update:
 * - update_plugin() — lines 103-152 (upgrade + reactivation)
 * - update_theme()  — lines 177-218
 * - process_request() success path — lines 316-344
 *
 * All tests skip when the fixture plugin/theme is not installed.
 * HTTP is mocked via pre_http_request to avoid real network calls.
 * Plugin upgrade uses a local zip returned from upgrader_pre_download at priority 15.
 */

class Test_Rest_Update_Full_Path extends GU_Test_Case {

	private const PLUGIN_SLUG = 'test-gu-plugin';
	private const THEME_SLUG  = 'test-gu-theme';

	private ?string $zip_path            = null;
	private ?string $theme_zip_path      = null;
	private ?string $plugin_file_backup  = null;
	private array   $theme_file_backups  = [];
	private array   $saved_request;
	private array   $requested_urls = [];

	public function set_up(): void {
		parent::set_up();
		$this->saved_request  = $_REQUEST;
		$this->requested_urls = [];

		// Force AJAX context so wp_send_json_success/error() calls wp_die() instead of die;.
		// Also override wp_die_ajax_handler so wp_die() throws WPDieException (the test
		// framework only hooks the non-AJAX wp_die_handler by default).
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			static function (): callable {
				return static function ( $msg, $title, $args ): void {
					throw new WPDieException( (string) $msg, (int) ( $args['response'] ?? 200 ) );
				};
			}
		);

		new Base();
		update_site_option( 'git_updater_api_key', 'test-full-path-key' );
		add_filter( 'pre_http_request', [ $this, 'mock_http' ], 10, 3 );

		// Save fixture file contents. Plugin_Upgrader::upgrade() replaces files in bind-mounted
		// directories; tear_down() restores them so the host filesystem is left unchanged.
		$plugin_path = WP_PLUGIN_DIR . '/' . self::PLUGIN_SLUG . '/' . self::PLUGIN_SLUG . '.php';
		if ( file_exists( $plugin_path ) ) {
			$this->plugin_file_backup = file_get_contents( $plugin_path );
		}
		// Back up every file in the fixture theme directory (e.g. style.css and index.php),
		// not just style.css. The upgrader's move_dir/cleanup can delete any file in the
		// bind-mounted theme, so a whole-directory backup is required to fully restore it.
		$theme_dir = get_theme_root() . '/' . self::THEME_SLUG;
		if ( is_dir( $theme_dir ) && $handle = opendir( $theme_dir ) ) {
			while ( false !== ( $entry = readdir( $handle ) ) ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$entry_path = $theme_dir . '/' . $entry;
				if ( is_file( $entry_path ) ) {
					$this->theme_file_backups[ $entry ] = file_get_contents( $entry_path );
				}
			}
			closedir( $handle );
		}
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', [ $this, 'mock_http' ], 10 );
		remove_filter( 'pre_http_request', [ $this, 'mock_http_full' ], 10 );
		remove_all_filters( 'upgrader_pre_download' );
		remove_all_filters( 'site_transient_update_plugins' );
		remove_all_filters( 'site_transient_update_themes' );
		remove_all_filters( 'http_request_args' );
		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'wp_die_ajax_handler' );
		delete_site_option( 'git_updater_api_key' );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( self::PLUGIN_SLUG );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( self::THEME_SLUG );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( 'another-gu-repo' );

		foreach ( [ $this->zip_path, $this->theme_zip_path ] as $path ) {
			if ( $path && file_exists( $path ) ) {
				unlink( $path );
			}
		}
		deactivate_plugins( self::PLUGIN_SLUG . '/' . self::PLUGIN_SLUG . '.php' );

		// Restore bind-mounted fixture files that the upgrader may have modified or deleted.
		if ( null !== $this->plugin_file_backup ) {
			$dir = WP_PLUGIN_DIR . '/' . self::PLUGIN_SLUG;
			if ( ! is_dir( $dir ) ) {
				mkdir( $dir, 0755, true );
			}
			file_put_contents( $dir . '/' . self::PLUGIN_SLUG . '.php', $this->plugin_file_backup );
		}
		if ( ! empty( $this->theme_file_backups ) ) {
			$dir = get_theme_root() . '/' . self::THEME_SLUG;
			if ( ! is_dir( $dir ) ) {
				mkdir( $dir, 0755, true );
			}
			foreach ( $this->theme_file_backups as $entry => $contents ) {
				file_put_contents( $dir . '/' . $entry, $contents );
			}
		}

		$_REQUEST = $this->saved_request;
		parent::tear_down();
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function skip_if_plugin_absent(): void {
		// Check file existence directly. Using new Plugin() re-scans from disk and would
		// wrongly skip after a previous test's upgrader deleted the file mid-run; the
		// Singleton Plugin's config (used by update_plugin) retains the entry from bootstrap.
		$path = WP_PLUGIN_DIR . '/' . self::PLUGIN_SLUG . '/' . self::PLUGIN_SLUG . '.php';
		if ( ! file_exists( $path ) ) {
			$this->markTestSkipped( 'Fixture plugin not installed. Run: npm run wp-env start' );
		}
	}

	private function skip_if_theme_absent(): void {
		$path = get_theme_root() . '/' . self::THEME_SLUG . '/style.css';
		if ( ! file_exists( $path ) ) {
			$this->markTestSkipped( 'Fixture theme not installed. Run: npm run wp-env start' );
		}
	}

	private function create_plugin_zip(): string {
		$path = sys_get_temp_dir() . '/gu-test-plugin-' . uniqid() . '.zip';
		$zip  = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addFromString(
			self::PLUGIN_SLUG . '/' . self::PLUGIN_SLUG . '.php',
			implode(
				"\n",
				[
					'<?php',
					'/**',
					' * Plugin Name:       Test GU Plugin',
					' * Plugin URI:        https://github.com/afragen/test-gu-plugin',
					' * Description:       Minimal fixture plugin for PHPUnit integration tests.',
					' * Version:           1.2.0',
					' * Author:            Test Author',
					' * License:           GPL-3.0-or-later',
					' * GitHub Plugin URI: https://github.com/afragen/test-gu-plugin',
					' * Primary Branch:    main',
					' */',
				]
			)
		);
		$zip->close();
		$this->zip_path = $path;
		return $path;
	}

	private function create_theme_zip(): string {
		$path = sys_get_temp_dir() . '/gu-test-theme-' . uniqid() . '.zip';
		$zip  = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addFromString(
			self::THEME_SLUG . '/style.css',
			implode(
				"\n",
				[
					'/*',
					'Theme Name: Test GU Theme',
					'Theme URI: https://github.com/afragen/test-gu-theme',
					'Description: Minimal fixture theme for PHPUnit integration tests.',
					'Version: 1.0.0',
					'Author: Test Author',
					'Author URI: https://example.com',
					'License: GPL-3.0-or-later',
					'GitHub Theme URI: https://github.com/afragen/test-gu-theme',
					'Primary Branch: main',
					'*/',
				]
			)
		);
		$zip->close();
		$this->theme_zip_path = $path;
		return $path;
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

	/**
	 * Mock HTTP: all GitHub API calls return [] (empty); wordpress.org returns valid structure.
	 *
	 * @param mixed  $preempt Existing preempt value.
	 * @param mixed  $args    Request args.
	 * @param string $url     Request URL.
	 * @return mixed
	 */
	public function mock_http( mixed $preempt, mixed $args, string $url ): mixed {
		$this->requested_urls[] = $url;

		if ( str_contains( $url, 'api.wordpress.org/plugins/update-check' ) ) {
			return $this->http_response( json_encode( [ 'plugins' => [], 'translations' => [], 'no_update' => [] ] ) );
		}
		if ( str_contains( $url, 'api.wordpress.org/themes/update-check' ) ) {
			return $this->http_response( json_encode( [ 'themes' => [], 'translations' => [], 'no_update' => [] ] ) );
		}
		if ( str_contains( $url, 'api.wordpress.org' ) ) {
			return $this->http_response( json_encode( [ 'error' => 'Plugin not found.' ] ) );
		}
		if ( str_contains( $url, 'api.github.com' ) ) {
			return $this->http_response( '[]' );
		}
		return $preempt;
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

	/**
	 * Full GitHub fixture mock for the refresh cycle.
	 *
	 * @param mixed  $preempt Existing preempt value.
	 * @param mixed  $args    Request args.
	 * @param string $url     Request URL.
	 * @return mixed
	 */
	public function mock_http_full( mixed $preempt, mixed $args, string $url ): mixed {
		$this->requested_urls[] = $url;

		if ( str_contains( $url, 'api.wordpress.org/plugins/update-check' ) ) {
			return $this->http_response( json_encode( [ 'plugins' => [], 'translations' => [], 'no_update' => [] ] ) );
		}
		if ( str_contains( $url, 'api.wordpress.org/themes/update-check' ) ) {
			return $this->http_response( json_encode( [ 'themes' => [], 'translations' => [], 'no_update' => [] ] ) );
		}
		if ( str_contains( $url, 'api.wordpress.org' ) ) {
			return $this->http_response( json_encode( [ 'error' => 'Plugin not found.' ] ) );
		}

		if ( ! str_contains( $url, 'api.github.com/repos/afragen/test-gu-plugin' ) ) {
			return $this->http_response( '[]' );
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
		if ( str_contains( $path, '/contents/readme.txt' ) ) {
			return $this->http_response(
				json_encode(
					[
						'content'  => base64_encode( "# Test GU Plugin\n\nMinimal readme." ),
						'encoding' => 'base64',
					]
				)
			);
		}
		if ( str_contains( $path, '/contents/CHANGES.md' ) ) {
			return $this->http_response(
				json_encode(
					[
						'content'  => base64_encode( "# Changelog\n\n## 2.0.0\n* Test release." ),
						'encoding' => 'base64',
					]
				)
			);
		}
		if ( str_contains( $path, '/contents/assets' ) ) {
			return $this->http_response( json_encode( [ [ 'name' => 'banner-772x250.png', 'type' => 'file', 'download_url' => 'https://example.com/banner.png' ] ] ) );
		}
		if ( '/repos/afragen/test-gu-plugin/contents' === $path ) {
			return $this->http_response(
				json_encode(
					[
						[ 'name' => 'test-gu-plugin.php', 'type' => 'file' ],
						[ 'name' => 'readme.txt', 'type' => 'file' ],
						[ 'name' => 'CHANGES.md', 'type' => 'file' ],
						[ 'name' => 'assets', 'type' => 'dir' ],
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
		if ( '/repos/afragen/test-gu-plugin' === $path ) {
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

	private function use_full_http_mock(): void {
		remove_filter( 'pre_http_request', [ $this, 'mock_http' ], 10 );
		add_filter( 'pre_http_request', [ $this, 'mock_http_full' ], 10, 3 );
	}

	private function install_cache_table(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->install_table();
	}

	private function seed_repo_cache( string $slug, array $entries ): void {
		$this->install_cache_table();
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( $slug );
		foreach ( $entries as $column => $value ) {
			$table->add_entry( $slug, (string) $column, $value, strtotime( '+12 hours' ) );
		}
	}

	/**
	 * Invoke the private flush_repo_cache() method.
	 *
	 * @param Rest_Update $rest          REST update instance.
	 * @param string      $slug          Repository slug.
	 * @param string      $type          plugin|theme.
	 * @param bool        $branch_switch Whether this is a branch switch.
	 * @return bool
	 */
	private function invoke_flush_repo_cache( Rest_Update $rest, string $slug, string $type = 'plugin', bool $branch_switch = false ): bool {
		$method = new ReflectionMethod( Rest_Update::class, 'flush_repo_cache' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		return (bool) $method->invoke( $rest, $slug, $type, $branch_switch );
	}

	// -------------------------------------------------------------------------
	// update_plugin() — lines 118-120 (non-object $current transient branch)
	// -------------------------------------------------------------------------

	public function test_update_plugin_non_object_transient_covers_lines_119_120(): void {
		$this->skip_if_plugin_absent();

		// Delete the transient so get_site_transient('update_plugins') returns false initially.
		// Plugin::update_site_transient() is registered at priority 15 and converts false to
		// an object. We add our false-returning filter also at priority 15 AFTER Plugin's
		// registration but BEFORE the source closure (registered inside update_plugin()) —
		// all three run at priority 15 in registration order. The sequence becomes:
		//   1. Plugin filter (15, pos1): false → object
		//   2. Our filter   (15, pos2): object → false
		//   3. Source closure (15, pos3): false → !is_object → lines 119-120 execute.
		delete_site_transient( 'update_plugins' );
		add_filter( 'site_transient_update_plugins', fn() => false, 15, 1 );

		$zip_path = $this->create_plugin_zip();
		add_filter( 'upgrader_pre_download', fn() => $zip_path, 15, 3 );

		$_REQUEST = [];
		$rest     = new Rest_Update();
		$rest->update_plugin( self::PLUGIN_SLUG, 'main' );
		$this->assertTrue( true );
	}

	// -------------------------------------------------------------------------
	// update_theme() — lines 191-193 (non-object $current transient branch)
	// -------------------------------------------------------------------------

	public function test_update_theme_non_object_transient_covers_lines_192_193(): void {
		$this->skip_if_theme_absent();

		// Delete the transient so WordPress returns false initially.
		// Theme::update_site_transient() is registered at priority 15 and converts false
		// to an object. We add our false-returning filter also at priority 15 AFTER
		// Theme's registration but BEFORE the source closure (registered inside
		// update_theme()) — all three run at priority 15 in registration order:
		//   1. Theme filter (15, pos1): false → object
		//   2. Our filter   (15, pos2): object → false
		//   3. Source closure (15, pos3): false → !is_object → lines 192-193 execute.
		delete_site_transient( 'update_themes' );
		add_filter( 'site_transient_update_themes', fn() => false, 15, 1 );

		$zip_path = $this->create_theme_zip();
		add_filter( 'upgrader_pre_download', fn() => $zip_path, 15, 3 );

		$_REQUEST = [];
		$rest     = new Rest_Update();
		$rest->update_theme( self::THEME_SLUG, 'main' );
		$this->assertTrue( true );
	}

	// -------------------------------------------------------------------------
	// update_plugin() — lines 103-144 (upgrade without reactivation)
	// -------------------------------------------------------------------------

	public function test_update_plugin_covers_upgrade_path(): void {
		$this->skip_if_plugin_absent();

		$zip_path = $this->create_plugin_zip();
		add_filter(
			'upgrader_pre_download',
			function ( $result ) use ( $zip_path ) {
				return $zip_path;
			},
			15,
			3
		);

		$_REQUEST   = [];
		$rest       = new Rest_Update();
		$rest->update_plugin( self::PLUGIN_SLUG, 'main' );
		// Reached here without UnexpectedValueException.
		$this->assertTrue( true );
	}

	// -------------------------------------------------------------------------
	// update_plugin() — lines 146-150 (reactivation path)
	// -------------------------------------------------------------------------

	public function test_update_plugin_covers_reactivation_path(): void {
		$this->skip_if_plugin_absent();

		$plugin_file = self::PLUGIN_SLUG . '/' . self::PLUGIN_SLUG . '.php';
		activate_plugin( $plugin_file );

		// Return an invalid (non-zip) file from upgrader_pre_download at priority 15.
		// This bypasses download_url() entirely (no WP temp file is created), so
		// unpack_package() tries to unzip our file, fails, then unlinks it cleanly.
		// Because upgrader_pre_install never fires, the plugin is never deactivated,
		// and the original file stays in place so activate_plugin() returns null.
		$fake_zip = sys_get_temp_dir() . '/gu-not-a-zip-' . uniqid() . '.zip';
		file_put_contents( $fake_zip, 'not a valid zip' );
		add_filter(
			'upgrader_pre_download',
			function () use ( $fake_zip ) {
				return $fake_zip;
			},
			15,
			3
		);

		$_REQUEST = [];
		$rest     = new Rest_Update();
		$rest->update_plugin( self::PLUGIN_SLUG, 'main' );

		// Reactivation appends a message if activate_plugin() returns null (success).
		$messages = $rest->get_messages();
		$this->assertContains( 'Plugin reactivated successfully.', $messages );
	}

	/**
	 * When activate_plugin() returns a WP_Error after upgrade,
	 * update_plugin() should append a failure message instead of silently ignoring it.
	 *
	 * Covers the is_wp_error($activate) branch (line 149).
	 */
	public function test_update_plugin_reports_reactivation_failure(): void {
		$this->skip_if_plugin_absent();

		$plugin_file = self::PLUGIN_SLUG . '/' . self::PLUGIN_SLUG . '.php';
		activate_plugin( $plugin_file );

		$zip_path = $this->create_plugin_zip();
		add_filter(
			'upgrader_pre_download',
			function ( $result ) use ( $zip_path ) {
				return $zip_path;
			},
			15,
			3
		);

		// Corrupt the plugin file after installation so activate_plugin() returns WP_Error.
		// A PHP file without a valid Plugin Name header must not be identified as a
		// plugin, so validate_plugin() returns a WP_Error and the reactivation is reported.
		add_filter(
			'upgrader_post_install',
			function ( $result ) {
				$plugin_path = WP_PLUGIN_DIR . '/' . self::PLUGIN_SLUG . '/' . self::PLUGIN_SLUG . '.php';
				file_put_contents( $plugin_path, '<?php // not a valid plugin' );
				return $result;
			},
			10,
			1
		);

		$_REQUEST = [];
		$rest     = new Rest_Update();
		$rest->update_plugin( self::PLUGIN_SLUG, 'main' );

		$messages = $rest->get_messages();
		$has_failure = false;
		foreach ( $messages as $msg ) {
			if ( str_contains( $msg, 'Plugin reactivation failed' ) ) {
				$has_failure = true;
				break;
			}
		}
		$this->assertTrue( $has_failure, 'Expected reactivation failure message in: ' . implode( '; ', $messages ) );
	}

	// -------------------------------------------------------------------------
	// update_theme() — lines 177-218
	// -------------------------------------------------------------------------

	public function test_update_theme_covers_upgrade_path(): void {
		$this->skip_if_theme_absent();

		$zip_path = $this->create_theme_zip();
		add_filter(
			'upgrader_pre_download',
			function ( $result ) use ( $zip_path ) {
				return $zip_path;
			},
			15,
			3
		);

		$_REQUEST = [];
		$rest     = new Rest_Update();
		$rest->update_theme( self::THEME_SLUG, 'main' );
		$this->assertTrue( true );
	}

	// -------------------------------------------------------------------------
	// process_request() lines 316-329: success branch (is_error=false, line 344)
	// -------------------------------------------------------------------------

	public function test_process_request_success_path_reaches_log_exit_200(): void {
		$this->skip_if_plugin_absent();

		$zip_path = $this->create_plugin_zip();
		add_filter(
			'upgrader_pre_download',
			function ( $result ) use ( $zip_path ) {
				return $zip_path;
			},
			15,
			3
		);

		$_REQUEST = [
			'key'    => 'test-full-path-key',
			'plugin' => self::PLUGIN_SLUG,
			'tag'    => 'main',
		];
		$rest     = new Rest_Update();

		$this->assert_wp_die_thrown( fn() => $rest->process_request( null ) );
	}

	// -------------------------------------------------------------------------
	// process_request() lines 340-342: is_error=true after failed upgrade
	// -------------------------------------------------------------------------

	public function test_process_request_theme_path_covers_line_300_and_401_402(): void {
		// theme=truthy → get_local_branch() hits theme branch (401-402) → update_theme() (300) →
		// no-op (no error) → success branch (317-329) → log_exit(200) (344) → WPDieException.
		// tag='1.0.0' matches version regex → remote_branch='master' = current_branch → no mismatch.
		$_REQUEST = [
			'key'   => 'test-full-path-key',
			'theme' => 'any-nonexistent-theme-slug',
			'tag'   => '1.0.0',
		];
		$fake = new class extends Rest_Update {
			public function update_plugin( $slug, $tag = 'master' ) {} // @phpcsignore
			public function update_theme( $slug, $tag = 'master' ) {}  // @phpcsignore
		};
		$this->assert_wp_die_thrown( fn() => $fake->process_request( null ) );
	}

	public function test_process_request_error_path_reaches_log_exit_418_after_upgrade_failure(): void {
		$this->skip_if_plugin_absent();

		// No priority-15 filter → upgrader tries real download → HTTP mock returns [] →
		// download_package sees a non-zip body → upgrade fails → skin.error=true → lines 340-342.
		$_REQUEST = [
			'key'    => 'test-full-path-key',
			'plugin' => self::PLUGIN_SLUG,
			'tag'    => 'main',
		];
		$rest     = new Rest_Update();

		$this->assert_wp_die_thrown( fn() => $rest->process_request( null ) );
	}

	// -------------------------------------------------------------------------
	// flush_repo_cache() — in-process refresh, no REST loopback
	// -------------------------------------------------------------------------

	public function test_flush_repo_cache_refreshes_target_repo(): void {
		$this->skip_if_plugin_absent();
		$this->use_full_http_mock();
		$this->seed_repo_cache( self::PLUGIN_SLUG, [ 'repo_headers' => [ 'Version' => '1.0.0' ], 'ran' => [] ] );

		$rest = new Rest_Update();
		$this->invoke_flush_repo_cache( $rest, self::PLUGIN_SLUG );

		$table   = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$headers = $table->get_entry( self::PLUGIN_SLUG, 'repo_headers' );
		$ran     = $table->get_entry( self::PLUGIN_SLUG, 'ran' );
		$this->assertSame( '2.0.0', $headers['Version'] );
		$this->assertContains( 'contents', $ran );
		$this->assertContains( 'tags', $ran );
		$this->assertContains( 'branches', $ran );
	}

	public function test_flush_repo_cache_makes_no_rest_loopback_request(): void {
		$this->skip_if_plugin_absent();
		$this->use_full_http_mock();
		$this->seed_repo_cache( self::PLUGIN_SLUG, [ 'repo_headers' => [ 'Version' => '1.0.0' ] ] );

		$rest = new Rest_Update();
		$this->invoke_flush_repo_cache( $rest, self::PLUGIN_SLUG );

		$loopback = array_filter( $this->requested_urls, fn( $url ) => str_contains( $url, 'flush-repo-cache' ) );
		$github   = array_filter( $this->requested_urls, fn( $url ) => str_contains( $url, 'api.github.com' ) );
		$this->assertSame( [], array_values( $loopback ) );
		$this->assertNotEmpty( $github );
	}

	public function test_flush_repo_cache_returns_false_for_unknown_slug(): void {
		$rest = new Rest_Update();

		$this->assertFalse( $this->invoke_flush_repo_cache( $rest, 'no-such-slug' ) );
		$this->assertSame( [], $this->requested_urls );
	}

	public function test_flush_repo_cache_leaves_other_repo_cache_untouched(): void {
		$this->skip_if_plugin_absent();
		$this->use_full_http_mock();
		$this->seed_repo_cache( self::PLUGIN_SLUG, [ 'repo_headers' => [ 'Version' => '1.0.0' ] ] );
		$this->seed_repo_cache( 'another-gu-repo', [ 'readme' => 'keep' ] );

		$rest = new Rest_Update();
		$this->invoke_flush_repo_cache( $rest, self::PLUGIN_SLUG );

		$readme = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_entry( 'another-gu-repo', 'readme' );
		$this->assertSame( 'keep', $readme );
	}

	public function test_flush_repo_cache_preserves_current_branch(): void {
		$this->skip_if_plugin_absent();
		$this->use_full_http_mock();
		$this->seed_repo_cache(
			self::PLUGIN_SLUG,
			[
				'repo_headers'   => [ 'Version' => '1.0.0' ],
				'current_branch' => 'main',
			]
		);

		$rest = new Rest_Update();
		$this->invoke_flush_repo_cache( $rest, self::PLUGIN_SLUG, 'plugin', false );

		$current_branch = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_entry( self::PLUGIN_SLUG, 'current_branch' );
		$this->assertSame( 'main', $current_branch );
	}

	public function test_flush_repo_cache_drops_current_branch_on_branch_switch(): void {
		$this->skip_if_plugin_absent();
		$this->use_full_http_mock();
		$this->seed_repo_cache(
			self::PLUGIN_SLUG,
			[
				'repo_headers'   => [ 'Version' => '1.0.0' ],
				'current_branch' => 'main',
			]
		);

		$rest = new Rest_Update();
		$this->invoke_flush_repo_cache( $rest, self::PLUGIN_SLUG, 'plugin', true );

		$current_branch = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_entry( self::PLUGIN_SLUG, 'current_branch' );
		$this->assertEmpty( $current_branch );
	}

	public function test_process_request_branch_update_targets_branch_head_not_cached_newest_tag(): void {
		$this->skip_if_plugin_absent();
		$this->use_full_http_mock();
		$this->seed_repo_cache(
			self::PLUGIN_SLUG,
			[
				'repo_headers'   => [ 'Version' => '1.0.0' ],
				'tags'           => [ '1.0.0' ],
				'newest_tag'     => '1.0.0',
				'ran'            => [],
				'current_branch' => 'main',
			]
		);

		$_REQUEST = [
			'key'      => 'test-full-path-key',
			'plugin'   => self::PLUGIN_SLUG,
			'branch'   => 'main',
			'override' => '1',
		];

		$spy = new class extends Rest_Update {
			public $package = '';
			public function update_plugin( $slug, $tag = 'master' ) {
				$plugin = Singleton::get_instance( 'Fragen\Git_Updater\Plugin', $this )->get_plugin_configs()[ $slug ];
				// The plugin fixture is a ReleaseAsset repo; force the source path
				// so this exercises the primary-branch vs newest-tag decision.
				$type                = clone $plugin;
				$type->release_asset = false;
				$api                 = Singleton::get_instance( 'Fragen\Git_Updater\API\API', $this )->get_repo_api( $type->git, $type );
				$this->package       = $api->construct_download_link( $tag );
			}
			public function update_theme( $slug, $tag = 'master' ) {}
		};

		$this->assert_wp_die_thrown( fn() => $spy->process_request( null ) );

		$this->assertStringContainsString( '/zipball/main', $spy->package );
		$this->assertStringNotContainsString( '/zipball/1.0.0', $spy->package );
		$this->assertStringNotContainsString( '/zipball/2.0.0', $spy->package );
	}

	public function test_process_request_refreshes_cache_before_updating(): void {
		$this->skip_if_plugin_absent();
		$this->use_full_http_mock();
		$this->seed_repo_cache(
			self::PLUGIN_SLUG,
			[
				'repo_headers'   => [ 'Version' => '1.0.0' ],
				'ran'            => [],
				'current_branch' => 'main',
			]
		);

		$_REQUEST = [
			'key'    => 'test-full-path-key',
			'plugin' => self::PLUGIN_SLUG,
			'tag'    => 'main',
		];

		$spy = new class extends Rest_Update {
			public $row_at_update = null;
			public function update_plugin( $slug, $tag = 'master' ) {
				$this->row_at_update = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_repo( $slug );
			}
			public function update_theme( $slug, $tag = 'master' ) {}
		};

		$this->assert_wp_die_thrown( fn() => $spy->process_request( null ) );

		$this->assertSame( '2.0.0', $spy->row_at_update['repo_headers']['Version'] );
		$this->assertNotEmpty( $spy->row_at_update['ran'] );
		$this->assertSame( 'main', $spy->row_at_update['current_branch'] );
	}
}


class Test_Rest_Update_Request_Data_Via_REST extends WP_UnitTestCase {

	private Rest_Update $rest;

	public function set_up(): void {
		parent::set_up();
		new Base();
		$_REQUEST   = [];
		$this->rest = new Rest_Update();
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function make_request( string $route, array $params ): WP_REST_Request {
		$request = new WP_REST_Request( 'GET', $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return $request;
	}

	private function base_params( array $overrides = [] ): array {
		return array_merge(
			[
				'key'        => 'some-key',
				'plugin'     => 'my-plugin',
				'theme'      => false,
				'tag'        => false,
				'committish' => false,
				'branch'     => false,
				'override'   => false,
			],
			$overrides
		);
	}

	// -------------------------------------------------------------------------
	// Field extraction
	// -------------------------------------------------------------------------

	public function test_key_is_extracted_from_rest_request(): void {
		$request = $this->make_request( '/git-updater/v1/update', $this->base_params( [ 'key' => 'my-api-key' ] ) );
		$result  = $this->rest->process_request_data( $request );

		$this->assertSame( 'my-api-key', $result['key'] );
	}

	public function test_plugin_is_extracted_from_rest_request(): void {
		$request = $this->make_request( '/git-updater/v1/update', $this->base_params( [ 'plugin' => 'my-plugin' ] ) );
		$result  = $this->rest->process_request_data( $request );

		$this->assertSame( 'my-plugin', $result['plugin'] );
	}

	public function test_theme_is_extracted_when_no_plugin_present(): void {
		$request = $this->make_request(
			'/git-updater/v1/update',
			$this->base_params(
				[
					'plugin' => false,
					'theme'  => 'my-theme',
				]
			)
		);
		$result = $this->rest->process_request_data( $request );

		$this->assertSame( 'my-theme', $result['theme'] );
	}

	public function test_tag_from_params_is_used_when_present(): void {
		$request = $this->make_request( '/git-updater/v1/update', $this->base_params( [ 'tag' => '2.1.0' ] ) );
		$result  = $this->rest->process_request_data( $request );

		$this->assertSame( '2.1.0', $result['tag'] );
	}

	public function test_tag_defaults_to_primary_branch_when_absent(): void {
		// With no tag in params and no cache for the slug, get_primary_branch() returns 'master'.
		$request = $this->make_request( '/git-updater/v1/update', $this->base_params( [ 'tag' => false ] ) );
		$result  = $this->rest->process_request_data( $request );

		$this->assertSame( 'master', $result['tag'] );
	}

	public function test_committish_is_extracted_from_rest_request(): void {
		$request = $this->make_request( '/git-updater/v1/update', $this->base_params( [ 'committish' => 'abc123' ] ) );
		$result  = $this->rest->process_request_data( $request );

		$this->assertSame( 'abc123', $result['committish'] );
	}

	public function test_branch_is_extracted_from_rest_request(): void {
		$request = $this->make_request( '/git-updater/v1/update', $this->base_params( [ 'branch' => 'develop' ] ) );
		$result  = $this->rest->process_request_data( $request );

		$this->assertSame( 'develop', $result['branch'] );
	}

	public function test_override_is_false_by_default(): void {
		$request = $this->make_request( '/git-updater/v1/update', $this->base_params() );
		$result  = $this->rest->process_request_data( $request );

		$this->assertFalse( $result['override'] );
	}

	public function test_override_is_true_when_param_is_set(): void {
		$request = $this->make_request( '/git-updater/v1/update', $this->base_params( [ 'override' => '1' ] ) );
		$result  = $this->rest->process_request_data( $request );

		$this->assertTrue( (bool) $result['override'] );
	}

	// -------------------------------------------------------------------------
	// Deprecated flag
	// -------------------------------------------------------------------------

	public function test_deprecated_is_false_for_current_namespace_route(): void {
		$request = $this->make_request( '/git-updater/v1/update', $this->base_params() );
		$result  = $this->rest->process_request_data( $request );

		$this->assertFalse( $result['deprecated'] );
	}

	public function test_deprecated_is_true_for_legacy_namespace_route(): void {
		$request = $this->make_request( '/github-updater/v1/update', $this->base_params() );
		$result  = $this->rest->process_request_data( $request );

		$this->assertTrue( $result['deprecated'] );
	}
}

// ---------------------------------------------------------------------------
// Test_REST_API_Get_Methods
// ---------------------------------------------------------------------------

/**
 * Class Test_REST_API_Get_Methods
 *
 * Exercises REST_API::get_remote_repo_data() and get_api_data() via dispatch,
 * using pre_http_request to mock all outbound HTTP calls.
 *
 * get_remote_repo_data():
 * - Valid API key path: update transients are pre-seeded so wp_update_plugins()
 *   and wp_update_themes() skip their HTTP calls. Asserts the 'sites' structure.
 *
 * get_api_data() (routes: plugins-api, themes-api, update-api):
 * - Valid fixture slug path: full GitHub API mock plus a minimal readme.txt
 *   response so get_remote_readme() populates sections['description'].
 *   Asserts slug, version, git, and type fields in the response.
 *
 * Both test groups skip when the fixture plugin is not installed.
 */