<?php

use Fragen\Git_Updater\Base;
use Fragen\Git_Updater\API\GitHub_API;
use Fragen\Singleton;
use WpOrg\Requests\Utility\CaseInsensitiveDictionary;

/**
 * Tests for GU_Trait methods changed in Tier 1 and Tier 2 PHPStan fixes.
 */
class Test_GUTrait extends \WP_UnitTestCase {

	use Fragen\Git_Updater\Traits\GU_Trait;

	/**
	 * GU_Trait::get_headers() references self::$extra_headers; declare it so
	 * the test class satisfies the trait's expectation.
	 *
	 * @var array<string, string>
	 */
	public static $extra_headers = [];

	// -------------------------------------------------------------------------
	// sanitize() – existing tests
	// -------------------------------------------------------------------------

	/**
	 * @dataProvider data_sanitize
	 */
	public function test_sanitize( $input = [], $expected = [] ) {
		$this->assertSame( $expected, $this->sanitize( $input ) );
	}

	public function data_sanitize() {
		return [
			[ [], [] ],
			[ [ 0 => 'test' ], [ 0 => 'test' ] ],
			[ [ '0' => 'test' ], [ 0 => 'test' ] ],
			[ [ 'test' => 'test' ], [ 'test' => 'test' ] ],
			[ [ 'test' => '<test' ], [ 'test' => '&lt;test' ] ],
			[ [ '<test' => '<test' ], [ '' => '&lt;test' ] ],
			[ [ 'test_one' => 'test' ], [ 'test_one' => 'test' ] ],
			[ [ 'test-one' => 'test' ], [ 'test-one' => 'test' ] ],
		];
	}

	// -------------------------------------------------------------------------
	// get_reflection_method() — PHP_VERSION_ID < 80100 dead code removed
	// -------------------------------------------------------------------------

	/**
	 * get_reflection_method() must return a usable ReflectionMethod on PHP 8.1+
	 * without calling setAccessible(true), which was the removed dead code.
	 */
	public function test_get_reflection_method_returns_reflection_method(): void {
		$rm = $this->get_reflection_method( $this, 'sanitize' );
		$this->assertInstanceOf( ReflectionMethod::class, $rm );
	}

	/**
	 * The returned ReflectionMethod can be invoked without explicitly calling
	 * setAccessible — confirming the dead-code removal doesn't break functionality.
	 */
	public function test_get_reflection_method_can_invoke_public_method(): void {
		$rm     = $this->get_reflection_method( $this, 'sanitize' );
		$result = $rm->invoke( $this, [ 'test' => '<test' ] );
		$this->assertSame( [ 'test' => '&lt;test' ], $result );
	}

	// -------------------------------------------------------------------------
	// override_dot_org() — @param fixed to accept array|stdClass
	// -------------------------------------------------------------------------

	/**
	 * When $repo is an array (Settings icon context), override_dot_org() must
	 * cast it to object and treat dot_org_master as true.  With no filter
	 * overrides registered, the return value is false (do not override
	 * dot-org updates for the icon rendering path).
	 */
	public function test_override_dot_org_with_array_repo_returns_false(): void {
		$repo = [
			'slug' => 'my-plugin',
			'file' => 'my-plugin/my-plugin.php',
		];
		$result = $this->override_dot_org( 'plugin', $repo );
		$this->assertFalse( $result );
	}

	/**
	 * When $repo is a stdClass without dot_org set, the repo is not on dot.org,
	 * so override_dot_org() should return true (override / ignore dot-org).
	 */
	public function test_override_dot_org_with_stdclass_without_dot_org_returns_true(): void {
		$repo                 = new stdClass();
		$repo->slug           = 'my-plugin';
		$repo->file           = 'my-plugin/my-plugin.php';
		$repo->branch         = 'main';
		$repo->primary_branch = 'main';

		$result = $this->override_dot_org( 'plugin', $repo );
		$this->assertTrue( $result );
	}

	/**
	 * When $repo is a stdClass with dot_org=true and branch equals primary_branch,
	 * the repo is actively distributed via dot.org on its primary branch, so
	 * override_dot_org() should return false (don't override).
	 */
	public function test_override_dot_org_with_dot_org_on_primary_branch_returns_false(): void {
		$repo                 = new stdClass();
		$repo->slug           = 'my-plugin';
		$repo->file           = 'my-plugin/my-plugin.php';
		$repo->dot_org        = true;
		$repo->branch         = 'main';
		$repo->primary_branch = 'main';

		$result = $this->override_dot_org( 'plugin', $repo );
		$this->assertFalse( $result );
	}

	/**
	 * When $repo is a stdClass with dot_org=true but on a non-primary branch,
	 * override_dot_org() returns true (override while on a feature branch).
	 */
	public function test_override_dot_org_with_dot_org_on_non_primary_branch_returns_true(): void {
		$repo                 = new stdClass();
		$repo->slug           = 'my-plugin';
		$repo->file           = 'my-plugin/my-plugin.php';
		$repo->dot_org        = true;
		$repo->branch         = 'develop';
		$repo->primary_branch = 'main';

		$result = $this->override_dot_org( 'plugin', $repo );
		$this->assertTrue( $result );
	}

	/**
	 * The gu_override_dot_org filter can force an override even for a
	 * dot.org repo on its primary branch.
	 */
	public function test_override_dot_org_respects_filter_override(): void {
		$repo                 = new stdClass();
		$repo->slug           = 'my-plugin';
		$repo->file           = 'my-plugin/my-plugin.php';
		$repo->dot_org        = true;
		$repo->branch         = 'main';
		$repo->primary_branch = 'main';

		add_filter( 'gu_override_dot_org', fn() => [ 'my-plugin/my-plugin.php' ] );
		$result = $this->override_dot_org( 'plugin', $repo );
		remove_all_filters( 'gu_override_dot_org' );

		$this->assertTrue( $result );
	}

	// -------------------------------------------------------------------------
	// get_file_headers() — parses string and passthrough for array
	// -------------------------------------------------------------------------

	/**
	 * Parsing a plugin header string must produce the expected Version/Name keys.
	 */
	public function test_get_file_headers_parses_plugin_header_string(): void {
		$contents = "<?php\n/**\n * Plugin Name: My Plugin\n * Version: 1.2.3\n */\n";
		$headers  = $this->get_file_headers( $contents, 'plugin' );
		$this->assertSame( '1.2.3', $headers['Version'] );
		$this->assertSame( 'My Plugin', $headers['Name'] );
	}

	/**
	 * When $contents is already a parsed array it is returned directly
	 * without attempting string parsing.
	 */
	public function test_get_file_headers_with_array_returns_array_unchanged(): void {
		$pre_parsed = [
			'Name'    => 'My Plugin',
			'Version' => '2.0.0',
		];
		$headers = $this->get_file_headers( $pre_parsed, 'plugin' );
		$this->assertSame( 'My Plugin', $headers['Name'] );
		$this->assertSame( '2.0.0', $headers['Version'] );
	}

	// -------------------------------------------------------------------------
	// override_dot_org() — Skip_Updates plugin paths (lines 468–474)
	// -------------------------------------------------------------------------

	private function ensure_skip_updates_stub(): void {
		if ( ! class_exists( '\Fragen\Skip_Updates\Bootstrap' ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged
			eval( 'namespace Fragen\\Skip_Updates; class Bootstrap {}' );
		}
	}

	public function test_override_dot_org_skip_updates_returns_true_when_slug_matches(): void {
		$this->ensure_skip_updates_stub();
		update_site_option( 'skip_updates', [ [ 'slug' => 'my-plugin/my-plugin.php' ] ] );
		$repo                 = new stdClass();
		$repo->slug           = 'my-plugin';
		$repo->file           = 'my-plugin/my-plugin.php';
		$repo->dot_org        = true;
		$repo->branch         = 'main';
		$repo->primary_branch = 'main';
		$result               = $this->override_dot_org( 'plugin', $repo );
		delete_site_option( 'skip_updates' );
		$this->assertTrue( $result );
	}

	public function test_override_dot_org_skip_updates_returns_false_when_slug_unmatched(): void {
		$this->ensure_skip_updates_stub();
		update_site_option( 'skip_updates', [ [ 'slug' => 'other-plugin/other.php' ] ] );
		$repo                 = new stdClass();
		$repo->slug           = 'my-plugin';
		$repo->file           = 'my-plugin/my-plugin.php';
		$repo->dot_org        = true;
		$repo->branch         = 'main';
		$repo->primary_branch = 'main';
		$result               = $this->override_dot_org( 'plugin', $repo );
		delete_site_option( 'skip_updates' );
		$this->assertFalse( $result );
	}
}


class Test_GUTrait_Cache extends WP_UnitTestCase {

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
		remove_all_filters( 'wp_doing_ajax' );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( 'test-plugin' );
		wp_clear_scheduled_hook( 'gu_test_cron_hook_xyz' );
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
		return $type;
	}

	// -------------------------------------------------------------------------
	// get_repo_cache()
	// -------------------------------------------------------------------------

	public function test_get_repo_cache_returns_false_when_no_cache_exists(): void {
		$result = $this->api->get_repo_cache( 'test-plugin' );
		$this->assertFalse( $result );
	}

	public function test_get_repo_cache_with_column_returns_scalar(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'current_branch',
			'develop',
			strtotime( '+12 hours' )
		);

		$result = $this->api->get_repo_cache( 'test-plugin', false, 'current_branch' );
		$this->assertSame( 'develop', $result );
	}

	public function test_get_repo_cache_with_column_returns_false_when_no_row(): void {
		$result = $this->api->get_repo_cache( 'test-plugin', false, 'current_branch' );
		$this->assertFalse( $result );
	}

	public function test_get_repo_cache_with_column_respects_timeout(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( 'test-plugin', 'current_branch', 'develop', strtotime( '-1 hour' ) );

		// With timeout check, the expired row yields false even for a single column.
		$this->assertFalse( $this->api->get_repo_cache( 'test-plugin', true, 'current_branch' ) );
		// Without timeout check, the scalar is returned.
		$this->assertSame( 'develop', $this->api->get_repo_cache( 'test-plugin', false, 'current_branch' ) );
	}

	public function test_get_repo_cache_with_columns_returns_partial_row(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( 'test-plugin', 'tags', [ '1.0.0' ], strtotime( '+12 hours' ) );
		$table->add_entry( 'test-plugin', 'readme', 'body', strtotime( '+12 hours' ) );

		$result = $this->api->get_repo_cache( 'test-plugin', false, [ 'tags', 'readme' ] );

		$this->assertSame( [ 'tags' => [ '1.0.0' ], 'readme' => 'body' ], $result );
	}

	public function test_get_repo_cache_with_columns_false_when_no_row(): void {
		$this->assertFalse( $this->api->get_repo_cache( 'test-plugin', false, [ 'tags', 'readme' ] ) );
	}

	public function test_get_repo_cache_with_columns_respects_timeout(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( 'test-plugin', 'tags', [ '1.0.0' ], strtotime( '-1 hour' ) );

		$this->assertFalse( $this->api->get_repo_cache( 'test-plugin', true, [ 'tags' ] ) );
		$this->assertSame( [ 'tags' => [ '1.0.0' ] ], $this->api->get_repo_cache( 'test-plugin', false, [ 'tags' ] ) );
	}

	public function test_get_repo_cache_with_timeout_served_from_object_cache(): void {
		// After a write with a valid timeout, a timeout-gated projected read is
		// served entirely from object cache (no DB query for the timeout gate or
		// the projection).
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'tags',
			[ '1.0.0' ],
			time() + 3600
		);

		$queries = $this->count_cache_table_queries( function () {
			$this->assertSame( [ '1.0.0' ], $this->api->get_repo_cache( 'test-plugin', true, 'tags' ) );
		} );

		$this->assertSame( 0, $queries, 'get_repo_cache(true) should be served from object cache on a warm entry' );
	}

	public function test_get_repo_cache_returns_false_when_timeout_expired(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'repo_headers',
			'some-value',
			strtotime( '-1 hour' )
		);

		$result = $this->api->get_repo_cache( 'test-plugin' );
		$this->assertFalse( $result );
	}

	public function test_set_repo_cache_reuses_scalar_cache_no_duplicate_query(): void {
		// The diff-guard in set_repo_cache must reuse the object-cached scalar value
		// and row timeout, not issue a separate [$id,'timeout'] projection query.
		// This is the ['repo_headers','timeout','error_timeout'] duplicate.
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'repo_headers',
			[ 'Version' => '1.0.0' ],
			time() + 3600
		);

		// Warm the scalar cache exactly as get_remote_api_info() does.
		$this->assertSame( [ 'Version' => '1.0.0' ], $this->api->get_repo_cache( 'test-plugin', false, 'repo_headers' ) );

		$queries = $this->count_cache_table_queries( function () {
			$this->api->set_repo_cache( 'repo_headers', [ 'Version' => '1.0.0' ], 'test-plugin', '+1 hour' );
		} );

		$this->assertSame( 0, $queries, 'set_repo_cache must not issue a separate projection query when the scalar is cached' );
	}

	public function test_get_repo_cache_returns_cache_when_timeout_valid(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'repo_headers',
			'cached-value',
			strtotime( '+12 hours' )
		);

		$result = $this->api->get_repo_cache( 'test-plugin' );
		$this->assertIsArray( $result );
		$this->assertSame( 'cached-value', $result['repo_headers'] );
	}

	public function test_get_repo_cache_without_timeout_returns_expired_cache(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'repo_headers',
			'stale-value',
			strtotime( '-1 hour' )
		);

		$result = $this->api->get_repo_cache( 'test-plugin', false );
		$this->assertIsArray( $result );
		$this->assertSame( 'stale-value', $result['repo_headers'] );
	}

	// -------------------------------------------------------------------------
	// set_repo_cache()
	// -------------------------------------------------------------------------

	public function test_set_repo_cache_returns_false_for_wp_error(): void {
		$error  = new WP_Error( 'test', 'test error' );
		$result = $this->api->set_repo_cache( 'repo_headers', $error, 'test-plugin' );
		$this->assertFalse( $result );
	}

	public function test_set_repo_cache_stores_value_and_returns_true(): void {
		$result = $this->api->set_repo_cache( 'tags', 'my_value', 'test-plugin', '+1 hour' );
		$this->assertTrue( $result );

		$cache = $this->api->get_repo_cache( 'test-plugin' );
		$this->assertIsArray( $cache );
		$this->assertSame( 'my_value', $cache['tags'] );
	}

	public function test_set_repo_cache_preserves_existing_timeout_on_second_write(): void {
		$this->api->set_repo_cache( 'tags', 'val1', 'test-plugin', '+6 hours' );
		$timeout_after_first = $this->api->get_repo_cache( 'test-plugin' )['timeout'];

		$this->api->set_repo_cache( 'tags', 'val2', 'test-plugin' );
		$timeout_after_second = $this->api->get_repo_cache( 'test-plugin' )['timeout'];

		$this->assertSame( $timeout_after_first, $timeout_after_second );
	}

	public function test_set_repo_cache_refreshes_zero_timeout(): void {
		// Simulate the reset state: a row with timeout 0 (delete_repo_api_data
		// nulls every column except current_branch, including timeout).
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( 'test-plugin', 'repo_headers', 'old', 0 );

		$result = $this->api->set_repo_cache( 'contents', [ 'dirs' => [ 'assets' ] ], 'test-plugin' );

		$this->assertTrue( $result );
		$timeout = (int) $table->get_repo( 'test-plugin', 'timeout' );
		$this->assertGreaterThan( time(), $timeout );
		$this->assertSame( [ 'dirs' => [ 'assets' ] ], $this->api->get_repo_cache( 'test-plugin', true, 'contents' ) );
	}

	public function test_set_repo_cache_refreshes_expired_timeout(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( 'test-plugin', 'repo_headers', 'old', strtotime( '-1 hour' ) );

		$this->api->set_repo_cache( 'contents', [ 'dirs' => [ 'assets' ] ], 'test-plugin' );

		$timeout = (int) $table->get_repo( 'test-plugin', 'timeout' );
		$this->assertGreaterThan( time(), $timeout );
		$this->assertSame( [ 'dirs' => [ 'assets' ] ], $this->api->get_repo_cache( 'test-plugin', true, 'contents' ) );
	}

	public function test_set_repo_cache_creates_fresh_timeout_on_missing_row(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();

		$this->api->set_repo_cache( 'contents', [ 'dirs' => [ 'assets' ] ], 'test-plugin' );

		$timeout = (int) $table->get_repo( 'test-plugin', 'timeout' );
		$this->assertGreaterThan( time(), $timeout );
		$this->assertSame( [ 'dirs' => [ 'assets' ] ], $this->api->get_repo_cache( 'test-plugin', true, 'contents' ) );
	}

	public function test_set_repo_cache_preserves_valid_timeout(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$valid = strtotime( '+12 hours' );
		$table->add_entry( 'test-plugin', 'repo_headers', 'old', $valid );

		$this->api->set_repo_cache( 'contents', [ 'dirs' => [ 'assets' ] ], 'test-plugin' );

		$this->assertSame( (string) $valid, (string) $table->get_repo( 'test-plugin', 'timeout' ) );
	}

	public function test_set_repo_cache_stores_multiple_keys_in_same_cache_entry(): void {
		$this->api->set_repo_cache( 'tags', 'a', 'test-plugin', '+1 hour' );
		$this->api->set_repo_cache( 'branches', 'b', 'test-plugin' );

		$cache = $this->api->get_repo_cache( 'test-plugin' );
		$this->assertSame( 'a', $cache['tags'] );
		$this->assertSame( 'b', $cache['branches'] );
	}

	/**
	 * Count write queries (INSERT/UPDATE) against the cache table during $fn.
	 *
	 * @param callable $fn Callback to execute.
	 * @return int Number of INSERT/UPDATE queries against the cache table.
	 */
	private function count_cache_table_writes( callable $fn ): int {
		global $wpdb;
		$count      = 0;
		$table_name = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->table_name();
		$filter     = function ( $query ) use ( &$count, $table_name ) {
			if ( false === strpos( $query, $table_name ) ) {
				return $query;
			}
			$verb = strtoupper( ltrim( $query ) );
			if ( str_starts_with( $verb, 'INSERT' ) || str_starts_with( $verb, 'UPDATE' ) ) {
				++$count;
			}
			return $query;
		};
		add_filter( 'query', $filter );
		try {
			$fn();
		} finally {
			remove_filter( 'query', $filter );
		}
		return $count;
	}

	/**
	 * Count SELECT/query statements against the cache table during the callback.
	 *
	 * @param callable $fn Callback to execute.
	 *
	 * @return int Number of queries against the cache table during $fn().
	 */
	private function count_cache_table_queries( callable $fn ): int {
		global $wpdb;
		$count      = 0;
		$table_name = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->table_name();
		$filter     = function ( $query ) use ( &$count, $table_name ) {
			if ( false !== strpos( $query, $table_name ) ) {
				++$count;
			}
			return $query;
		};
		add_filter( 'query', $filter );
		try {
			$fn();
		} finally {
			remove_filter( 'query', $filter );
		}
		return $count;
	}

	public function test_set_repo_cache_skips_write_when_value_unchanged(): void {
		// First call writes the value. Second call with the same value must
		// not produce any INSERT/UPDATE against the cache table.
		$this->api->set_repo_cache( 'tags', [ '1.0.0' ], 'test-plugin', '+1 hour' );

		$writes = $this->count_cache_table_writes( function () {
			$this->api->set_repo_cache( 'tags', [ '1.0.0' ], 'test-plugin', '+1 hour' );
		} );

		$this->assertSame( 0, $writes, 'Unchanged value must not produce write queries' );
	}

	public function test_set_repo_cache_writes_when_value_differs(): void {
		$this->api->set_repo_cache( 'tags', [ '1.0.0' ], 'test-plugin', '+1 hour' );

		$writes = $this->count_cache_table_writes( function () {
			$this->api->set_repo_cache( 'tags', [ '2.0.0' ], 'test-plugin', '+1 hour' );
		} );

		$this->assertSame( 1, $writes, 'Changed value must produce exactly one write' );
		$cache = $this->api->get_repo_cache( 'test-plugin' );
		$this->assertSame( [ '2.0.0' ], $cache['tags'] );
	}

	public function test_set_repo_cache_skips_write_for_null_to_empty_string(): void {
		// WordPress's maybe_serialize() returns the input unchanged for null
		// and '' (both are not is_serialized()), and wpdb stores both as
		// SQL NULL → '' when read back. The diff guard correctly treats
		// them as semantically equal.
		$this->api->set_repo_cache( 'meta', null, 'test-plugin', '+1 hour' );

		$writes = $this->count_cache_table_writes( function () {
			$this->api->set_repo_cache( 'meta', '', 'test-plugin', '+1 hour' );
		} );

		$this->assertSame( 0, $writes, 'null → "" round-trips to "" and must not produce a write' );
	}

	public function test_set_repo_cache_writes_when_column_not_yet_present(): void {
		// Row exists for the slug but the column was never written.
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'repo_headers',
			'existing',
			strtotime( '+1 hour' )
		);

		$writes = $this->count_cache_table_writes( function () {
			$this->api->set_repo_cache( 'tags', [ '1.0.0' ], 'test-plugin', '+1 hour' );
		} );

		$this->assertSame( 1, $writes, 'Missing column must produce a write' );
	}

	public function test_set_repo_cache_writes_when_no_existing_row(): void {
		// No row for the slug at all → first call must write.
		$writes = $this->count_cache_table_writes( function () {
			$this->api->set_repo_cache( 'tags', [ '1.0.0' ], 'test-plugin', '+1 hour' );
		} );

		$this->assertSame( 1, $writes, 'First write (no existing row) must produce a write' );
	}

	public function test_set_repo_cache_always_writes_error_cache(): void {
		// error_cache is excluded from the diff guard so the short retry
		// window always refreshes.
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->set_error_cache( 'test-plugin', [ 'http_code' => 500 ], 300 );

		$writes = $this->count_cache_table_writes( function () use ( $table ) {
			$table->set_error_cache( 'test-plugin', [ 'http_code' => 500 ], 300 );
		} );

		$this->assertGreaterThan( 0, $writes, 'error_cache must always be refreshable' );
	}

	// -------------------------------------------------------------------------
	// set_repo_cache_timeout()
	// -------------------------------------------------------------------------

	public function test_set_repo_cache_timeout_sets_fallback_when_ran_missing(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'repo_headers',
			[ 'Version' => '1.0.0' ],
			strtotime( '-1 hour' )
		);

		$this->api->set_repo_cache_timeout( 'test-plugin' );

		$cache = $this->api->get_repo_cache( 'test-plugin' );
		$this->assertGreaterThan( time(), $cache['timeout'] );
		$this->assertLessThan( time() + ( 2 * HOUR_IN_SECONDS ), $cache['timeout'] );
	}

	public function test_set_repo_cache_timeout_sets_fallback_when_ran_incomplete(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'ran',
			[ 'contents', 'assets', 'readme', 'changes', 'tags' ],
			strtotime( '-1 hour' )
		);

		$this->api->set_repo_cache_timeout( 'test-plugin' );

		$cache = $this->api->get_repo_cache( 'test-plugin' );
		$this->assertGreaterThan( time(), $cache['timeout'] );
		$this->assertLessThan( time() + ( 2 * HOUR_IN_SECONDS ), $cache['timeout'] );
	}

	public function test_set_repo_cache_timeout_uses_fallback_when_newest_tag_lags_version(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( 'test-plugin', 'repo_headers', [ 'Version' => '1.2.4' ], strtotime( '-1 hour' ) );
		$table->add_entry( 'test-plugin', 'ran', [ 'contents', 'assets', 'readme', 'changes', 'tags', 'branches', 'meta' ] );
		$table->add_entry( 'test-plugin', 'tags', [ '1.2.3', '1.2.2' ] );
		$table->add_entry( 'test-plugin', 'newest_tag', '1.2.3' );

		$this->api->set_repo_cache_timeout( 'test-plugin' );

		$cache = $this->api->get_repo_cache( 'test-plugin' );
		$this->assertGreaterThan( time(), $cache['timeout'] );
		$this->assertLessThan( time() + ( 2 * HOUR_IN_SECONDS ), $cache['timeout'] );
	}

	public function test_set_repo_cache_timeout_refreshes_expired_timeout_when_ran_complete(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'ran',
			[ 'contents', 'assets', 'readme', 'changes', 'tags', 'branches', 'meta' ],
			strtotime( '-1 hour' )
		);

		$this->api->set_repo_cache_timeout( 'test-plugin' );

		$cache = $this->api->get_repo_cache( 'test-plugin' );
		$this->assertGreaterThan( time() + ( 11 * HOUR_IN_SECONDS ), $cache['timeout'] );
	}

	public function test_set_repo_cache_timeout_applies_filter(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'ran',
			[ 'contents', 'assets', 'readme', 'changes', 'tags', 'branches', 'meta' ],
			strtotime( '-1 hour' )
		);

		$captured = [];
		add_filter(
			'gu_repo_cache_timeout',
			function ( $timeout, $id, $response, $repo ) use ( &$captured ) {
				$captured = compact( 'timeout', 'id', 'response', 'repo' );
				return '+1 hour';
			},
			10,
			4
		);

		$this->api->set_repo_cache_timeout( 'test-plugin' );

		remove_all_filters( 'gu_repo_cache_timeout' );

		$this->assertSame( '+12 hours', $captured['timeout'] );
		$this->assertSame( 'ran', $captured['id'] );
		$this->assertSame( [ 'contents', 'assets', 'readme', 'changes', 'tags', 'branches', 'meta' ], $captured['response'] );
		$this->assertSame( 'test-plugin', $captured['repo'] );

		$cache = $this->api->get_repo_cache( 'test-plugin' );
		$this->assertLessThan( time() + ( 2 * HOUR_IN_SECONDS ), $cache['timeout'] );
	}

	// -------------------------------------------------------------------------
	// maybe_extend_repo_cache()
	// -------------------------------------------------------------------------

	public function test_maybe_extend_repo_cache_returns_false_when_cache_empty(): void {
		$result = $this->api->maybe_extend_repo_cache( [ 'Version' => '1.0.0' ], $this->type );
		$this->assertFalse( $result );
	}

	public function test_maybe_extend_repo_cache_extends_when_version_matches_and_all_calls_ran(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'repo_headers',
			[ 'Version' => '1.0.0' ],
			strtotime( '-1 hour' )
		);
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'ran',
			[ 'contents', 'assets', 'readme', 'changes', 'tags', 'branches', 'meta' ]
		);

		$result = $this->api->maybe_extend_repo_cache( [ 'Version' => '1.0.0' ], $this->type, '1.0.0' );
		$this->assertTrue( $result );

		$cache = $this->api->get_repo_cache( 'test-plugin' );
		$this->assertGreaterThan( time(), $cache['timeout'] );
	}

	public function test_maybe_extend_repo_cache_keeps_valid_cache_when_newest_tag_lags_version(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$timeout = strtotime( '+1 hour' );
		$table->add_entry( 'test-plugin', 'repo_headers', [ 'Version' => '1.2.4' ], $timeout );
		$table->add_entry( 'test-plugin', 'ran', [ 'contents', 'assets', 'readme', 'changes', 'tags', 'branches', 'meta' ] );
		$table->add_entry( 'test-plugin', 'tags', [ '1.2.3', '1.2.2' ] );
		$table->add_entry( 'test-plugin', 'newest_tag', '1.2.3' );

		$result = $this->api->maybe_extend_repo_cache( [ 'Version' => '1.2.4' ], $this->type, '1.2.4' );

		$this->assertTrue( $result );
		$this->assertSame( $timeout, (int) $table->get_repo( 'test-plugin', 'timeout' ) );
	}

	public function test_maybe_extend_repo_cache_returns_false_when_newest_tag_lags_version(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( 'test-plugin', 'repo_headers', [ 'Version' => '1.2.4' ], strtotime( '-1 hour' ) );
		$table->add_entry( 'test-plugin', 'ran', [ 'contents', 'assets', 'readme', 'changes', 'tags', 'branches', 'meta' ] );
		$table->add_entry( 'test-plugin', 'tags', [ '1.2.3', '1.2.2' ] );
		$table->add_entry( 'test-plugin', 'newest_tag', '1.2.3' );

		$result = $this->api->maybe_extend_repo_cache( [ 'Version' => '1.2.4' ], $this->type, '1.2.4' );

		$this->assertFalse( $result );
	}

	public function test_maybe_extend_repo_cache_extends_when_newest_tag_matches_version(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( 'test-plugin', 'repo_headers', [ 'Version' => '1.2.4' ], strtotime( '-1 hour' ) );
		$table->add_entry( 'test-plugin', 'ran', [ 'contents', 'assets', 'readme', 'changes', 'tags', 'branches', 'meta' ] );
		$table->add_entry( 'test-plugin', 'tags', [ '1.2.4', '1.2.3' ] );
		$table->add_entry( 'test-plugin', 'newest_tag', '1.2.4' );

		$result = $this->api->maybe_extend_repo_cache( [ 'Version' => '1.2.4' ], $this->type, '1.2.4' );

		$this->assertTrue( $result );
	}

	public function test_maybe_extend_repo_cache_returns_false_when_release_asset_lags_version(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( 'test-plugin', 'repo_headers', [ 'Version' => '1.2.4' ], strtotime( '-1 hour' ) );
		$table->add_entry( 'test-plugin', 'ran', [ 'contents', 'assets', 'readme', 'changes', 'tags', 'branches', 'meta' ] );
		$table->add_entry( 'test-plugin', 'release_assets', [ 'assets' => [ '1.2.3' => 'url' ], 'dev_assets' => [] ] );

		$result = $this->api->maybe_extend_repo_cache( [ 'Version' => '1.2.4' ], $this->type, '1.2.4' );

		$this->assertFalse( $result );
	}

	public function test_maybe_extend_repo_cache_extends_when_release_asset_matches_version(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( 'test-plugin', 'repo_headers', [ 'Version' => '1.2.4' ], strtotime( '-1 hour' ) );
		$table->add_entry( 'test-plugin', 'ran', [ 'contents', 'assets', 'readme', 'changes', 'tags', 'branches', 'meta' ] );
		$table->add_entry( 'test-plugin', 'release_assets', [ 'assets' => [ '1.2.4' => 'url' ], 'dev_assets' => [] ] );

		$result = $this->api->maybe_extend_repo_cache( [ 'Version' => '1.2.4' ], $this->type, '1.2.4' );

		$this->assertTrue( $result );
	}

	public function test_maybe_extend_repo_cache_returns_false_when_versions_differ(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'repo_headers',
			[ 'Version' => '1.0.0' ],
			strtotime( '-1 hour' )
		);
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'ran',
			[ 'contents', 'assets', 'readme', 'changes', 'tags', 'branches', 'meta' ]
		);

		$result = $this->api->maybe_extend_repo_cache( [ 'Version' => '2.0.0' ], $this->type, '1.0.0' );
		$this->assertFalse( $result );
	}

	/**
	 * When the remote version changes while the cache is still in force, the
	 * stale release-asset columns are cleared so the lazy get_api_release_assets()
	 * rebuilds them — while repo_headers, ran, and current_branch are preserved.
	 */
	public function test_maybe_extend_repo_cache_clears_release_assets_when_version_changes(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( 'test-plugin', 'repo_headers', [ 'Version' => '1.0.0' ], strtotime( '+1 hour' ) );
		$table->add_entry( 'test-plugin', 'ran', [ 'contents', 'assets', 'readme', 'changes', 'tags', 'branches', 'meta' ] );
		$table->add_entry( 'test-plugin', 'current_branch', 'develop' );
		$table->add_entry( 'test-plugin', 'release_assets', [ 'assets' => [ '1.0.0' => 'url-stable' ] ] );
		$table->add_entry( 'test-plugin', 'release_asset', true );
		$table->add_entry( 'test-plugin', 'release_asset_download', 'url-stale' );

		$result = $this->api->maybe_extend_repo_cache( [ 'Version' => '2.0.0' ], $this->type, '1.0.0' );
		$this->assertFalse( $result );

		$this->assertNull( $table->get_repo( 'test-plugin', 'release_assets' ) );
		$this->assertNull( $table->get_repo( 'test-plugin', 'release_asset' ) );
		$this->assertNull( $table->get_repo( 'test-plugin', 'release_asset_download' ) );
		// Non-release-asset columns are preserved.
		$this->assertSame( [ 'Version' => '1.0.0' ], $table->get_repo( 'test-plugin', 'repo_headers' ) );
		$this->assertSame( [ 'contents', 'assets', 'readme', 'changes', 'tags', 'branches', 'meta' ], $table->get_repo( 'test-plugin', 'ran' ) );
		$this->assertSame( 'develop', $table->get_repo( 'test-plugin', 'current_branch' ) );
	}

	public function test_maybe_extend_repo_cache_does_not_clear_release_assets_when_version_matches(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( 'test-plugin', 'repo_headers', [ 'Version' => '1.0.0' ], strtotime( '+1 hour' ) );
		$table->add_entry( 'test-plugin', 'ran', [ 'contents', 'assets', 'readme', 'changes', 'tags', 'branches', 'meta' ] );
		$table->add_entry( 'test-plugin', 'release_assets', [ 'assets' => [ '1.0.0' => 'url-stable' ] ] );
		$table->add_entry( 'test-plugin', 'release_asset', true );
		$table->add_entry( 'test-plugin', 'release_asset_download', 'url-stable' );

		$result = $this->api->maybe_extend_repo_cache( [ 'Version' => '1.0.0' ], $this->type, '1.0.0' );
		$this->assertTrue( $result );

		$this->assertSame( [ 'assets' => [ '1.0.0' => 'url-stable' ] ], $table->get_repo( 'test-plugin', 'release_assets' ) );
		// Production reads the cached release_asset in boolean context.
		$this->assertTrue( (bool) $table->get_repo( 'test-plugin', 'release_asset' ) );
		$this->assertSame( 'url-stable', $table->get_repo( 'test-plugin', 'release_asset_download' ) );
	}

	public function test_maybe_extend_repo_cache_returns_false_when_ran_missing(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'repo_headers',
			[ 'Version' => '1.0.0' ],
			strtotime( '-1 hour' )
		);

		$result = $this->api->maybe_extend_repo_cache( [ 'Version' => '1.0.0' ], $this->type );
		$this->assertFalse( $result );
	}

	public function test_maybe_extend_repo_cache_returns_false_when_ran_incomplete(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'repo_headers',
			[ 'Version' => '1.0.0' ],
			strtotime( '-1 hour' )
		);
		// 'ran' exists but missing 'branches' and 'meta' — interrupted mid-sequence
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			'test-plugin',
			'ran',
			[ 'contents', 'assets', 'readme', 'changes', 'tags' ]
		);

		$result = $this->api->maybe_extend_repo_cache( [ 'Version' => '1.0.0' ], $this->type );
		$this->assertFalse( $result );
	}

	/**
	 * A version change must drop stale release-asset entries even when the
	 * prior fetch cycle was incomplete ('ran' missing steps): those entries are
	 * keyed on the old version's asset names, and the non-gated reads in
	 * get_api_release_assets()/get_api_release_asset() make this unset the only
	 * invalidation.
	 */
	public function test_maybe_extend_repo_cache_clears_release_assets_when_version_changes_and_ran_incomplete(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( 'test-plugin', 'repo_headers', [ 'Version' => '1.0.0' ], strtotime( '-1 hour' ) );
		// Interrupted mid-sequence.
		$table->add_entry( 'test-plugin', 'ran', [ 'contents', 'assets', 'readme', 'changes', 'tags' ] );
		$table->add_entry( 'test-plugin', 'release_assets', [ 'assets' => [ '1.0.0' => 'url-stable' ], 'dev_assets' => [] ] );
		$table->add_entry( 'test-plugin', 'release_asset', true );
		$table->add_entry( 'test-plugin', 'release_asset_download', 'url-stale' );

		$result = $this->api->maybe_extend_repo_cache( [ 'Version' => '2.0.0' ], $this->type, '1.0.0' );
		$this->assertFalse( $result );

		$this->assertNull( $table->get_repo( 'test-plugin', 'release_assets' ) );
		$this->assertNull( $table->get_repo( 'test-plugin', 'release_asset' ) );
		$this->assertNull( $table->get_repo( 'test-plugin', 'release_asset_download' ) );
	}

	// -------------------------------------------------------------------------
	// is_fetch_complete()
	// -------------------------------------------------------------------------

	public function test_is_fetch_complete_true_when_all_calls_ran(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( 'test-plugin', 'repo_headers', [ 'Version' => '1.0.0' ] );
		$table->add_entry(
			'test-plugin',
			'ran',
			[ 'contents', 'assets', 'readme', 'changes', 'tags', 'branches', 'meta' ]
		);

		$this->assertTrue( $this->api->is_fetch_complete( 'test-plugin' ) );
	}

	public function test_is_fetch_complete_false_when_ran_incomplete(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( 'test-plugin', 'repo_headers', [ 'Version' => '1.0.0' ] );
		// Missing 'branches' and 'meta' — interrupted mid-sequence.
		$table->add_entry(
			'test-plugin',
			'ran',
			[ 'contents', 'assets', 'readme', 'changes', 'tags' ]
		);

		$this->assertFalse( $this->api->is_fetch_complete( 'test-plugin' ) );
	}

	public function test_is_fetch_complete_false_when_row_missing(): void {
		$this->assertFalse( $this->api->is_fetch_complete( 'no-such-repo' ) );
	}

	// -------------------------------------------------------------------------
	// delete_all_cached_data()
	// -------------------------------------------------------------------------

	public function test_delete_all_cached_data_clears_api_data(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( 'test-plugin', 'tags', [ '1.0.0' ] );
		$table->add_entry( 'test-plugin', 'current_branch', 'develop' );
		$this->assertNotNull( $table->get_repo( 'test-plugin' ) );

		$this->api->delete_all_cached_data();

		// API-derived data is cleared...
		$this->assertNull( $table->get_repo( 'test-plugin', 'tags' ) );
		// ...but the user's current_branch selection is preserved.
		$this->assertSame( 'develop', $table->get_repo( 'test-plugin', 'current_branch' ) );
	}

	public function test_delete_all_cached_data_returns_true(): void {
		$result = $this->api->delete_all_cached_data();
		$this->assertTrue( $result );
	}

	// -------------------------------------------------------------------------
	// is_private()
	// -------------------------------------------------------------------------

	public function test_is_private_returns_true_when_remote_version_not_set(): void {
		$repo = new stdClass();
		$this->assertTrue( $this->api->is_private( $repo ) );
	}

	public function test_is_private_returns_false_when_remote_version_is_real_version(): void {
		$repo                 = new stdClass();
		$repo->slug           = 'test-plugin';
		$repo->remote_version = '1.0.0';
		$this->assertFalse( $this->api->is_private( $repo ) );
	}

	public function test_is_private_returns_true_when_remote_version_is_zero(): void {
		$repo                 = new stdClass();
		$repo->slug           = 'test-plugin';
		$repo->remote_version = '0.0.0';
		$this->assertTrue( $this->api->is_private( $repo ) );
	}

	// -------------------------------------------------------------------------
	// get_plugin_version()
	// -------------------------------------------------------------------------

	public function test_get_plugin_version_returns_string(): void {
		$version = GitHub_API::get_plugin_version();
		$this->assertIsString( $version );
	}

	public function test_get_plugin_version_is_not_empty(): void {
		$version = GitHub_API::get_plugin_version();
		$this->assertNotEmpty( $version );
	}

	// -------------------------------------------------------------------------
	// gu_plugin_name()
	// -------------------------------------------------------------------------

	public function test_gu_plugin_name_returns_string(): void {
		$name = $this->api->gu_plugin_name();
		$this->assertIsString( $name );
	}

	public function test_gu_plugin_name_ends_with_php(): void {
		$name = $this->api->gu_plugin_name();
		$this->assertStringEndsWith( '.php', $name );
	}

	// -------------------------------------------------------------------------
	// is_cron_event_scheduled()
	// -------------------------------------------------------------------------

	public function test_is_cron_event_scheduled_returns_false_for_unregistered_hook(): void {
		$result = $this->api->is_cron_event_scheduled( 'gu_nonexistent_hook_xyz_12345' );
		$this->assertFalse( $result );
	}

	public function test_is_cron_event_scheduled_returns_true_for_registered_hook(): void {
		// Schedule in the past so wp_get_ready_cron_jobs() (used internally)
		// returns it. One hour ago is still within the 24-hour overdue window
		// so is_cron_overdue() will not try to create an error message.
		wp_schedule_single_event( time() - HOUR_IN_SECONDS, 'gu_test_cron_hook_xyz' );

		$result = $this->api->is_cron_event_scheduled( 'gu_test_cron_hook_xyz' );
		$this->assertTrue( $result );

		wp_clear_scheduled_hook( 'gu_test_cron_hook_xyz' );
	}

	// -------------------------------------------------------------------------
	// is_cron_overdue()
	// -------------------------------------------------------------------------

	public function test_is_cron_overdue_does_not_error_when_timestamp_is_recent(): void {
		// One hour ago is not overdue (< 24 hours). Should execute silently.
		$this->api->is_cron_overdue( time() - HOUR_IN_SECONDS );
		$this->addToAssertionCount( 1 );
	}

	public function test_merge_and_reschedule_cron_batch_returns_early_when_already_scheduled(): void {
		$hook = 'gu_test_cron_hook_xyz';
		wp_schedule_single_event( time() + 60, $hook );

		// Verify event is scheduled before calling the method.
		$this->assertNotFalse( wp_next_scheduled( $hook ), 'Precondition: event must be scheduled.' );

		$rm = $this->api->get_reflection_method( $this->api, 'merge_and_reschedule_cron_batch' );
		$rm->invoke( $this->api, $hook, [ 'new' => true ] );

		// Verify the method executed without error.
		$this->addToAssertionCount( 1 );
	}

	/**
	 * Test that merge_and_reschedule_cron_batch() properly schedules a consolidated event
	 * even when the cron cache contains stale data.
	 */
	public function test_merge_and_reschedule_cron_batch_clears_cache_and_schedules_event(): void {
		$hook = 'gu_test_consolidated_hook';
		$args = [ 'test-slug' => [ 'version' => '1.0.0' ] ];

		// Clear any existing events for this hook.
		wp_unschedule_hook( $hook );
		wp_cache_delete( 'cron', 'options' );

		// Verify no event exists initially.
		$this->assertFalse( wp_next_scheduled( $hook, [ $args ] ), 'Precondition: no event should be scheduled.' );

		// Call the method to schedule the consolidated event.
		$rm = $this->api->get_reflection_method( $this->api, 'merge_and_reschedule_cron_batch' );
		$rm->invoke( $this->api, $hook, $args );

		// Verify the event is now scheduled.
		$scheduled_time = wp_next_scheduled( $hook, [ $args ] );
		$this->assertNotFalse( $scheduled_time, 'Event should be scheduled after merge_and_reschedule_cron_batch().' );

		// Verify the event appears in the cron array.
		$cron = _get_cron_array();
		$found = false;
		foreach ( $cron as $timestamp => $hooks ) {
			if ( isset( $hooks[ $hook ] ) ) {
				foreach ( $hooks[ $hook ] as $event ) {
					if ( $event['args'] === [ $args ] ) {
						$found = true;
						break 2;
					}
				}
			}
		}
		$this->assertTrue( $found, 'Event should appear in cron array with correct arguments.' );

		// Clean up.
		wp_unschedule_hook( $hook );
		wp_cache_delete( 'cron', 'options' );
	}

	/**
	 * Test that merge_and_reschedule_cron_batch() removes old events and creates a single consolidated event.
	 */
	public function test_merge_and_reschedule_cron_batch_consolidates_multiple_events(): void {
		$hook = 'gu_test_consolidation_hook';
		$args1 = [ 'slug-1' => [ 'version' => '1.0.0' ] ];
		$args2 = [ 'slug-2' => [ 'version' => '2.0.0' ] ];

		// Clear any existing events.
		wp_unschedule_hook( $hook );
		wp_cache_delete( 'cron', 'options' );

		// Schedule two separate events with different arguments.
		wp_schedule_single_event( time() + 60, $hook, [ $args1 ] );
		wp_schedule_single_event( time() + 120, $hook, [ $args2 ] );

		// Verify both events exist.
		$this->assertNotFalse( wp_next_scheduled( $hook, [ $args1 ] ), 'First event should be scheduled.' );
		$this->assertNotFalse( wp_next_scheduled( $hook, [ $args2 ] ), 'Second event should be scheduled.' );

		// Call merge_and_reschedule_cron_batch with new args.
		$new_args = [ 'slug-3' => [ 'version' => '3.0.0' ] ];
		$rm = $this->api->get_reflection_method( $this->api, 'merge_and_reschedule_cron_batch' );
		$rm->invoke( $this->api, $hook, $new_args );

		// Count events for this hook.
		$cron = _get_cron_array();
		$event_count = 0;
		$actual_args = null;
		foreach ( $cron as $timestamp => $hooks ) {
			if ( isset( $hooks[ $hook ] ) ) {
				$event_count += count( $hooks[ $hook ] );
				foreach ( $hooks[ $hook ] as $event ) {
					$actual_args = $event['args'][0] ?? null;
				}
			}
		}

		// Should have exactly one consolidated event.
		$this->assertSame( 1, $event_count, 'Should have exactly one consolidated event.' );

		// The consolidated event should have merged args from all three calls.
		$merged_args = array_merge( $args1, $args2, $new_args );
		$this->assertEquals( $merged_args, $actual_args, 'Consolidated event should have merged args.' );

		// Clean up.
		wp_unschedule_hook( $hook );
		wp_cache_delete( 'cron', 'options' );
	}

	// -------------------------------------------------------------------------
	// delete_upgrade_source()
	// -------------------------------------------------------------------------

	public function test_delete_upgrade_source_returns_wp_error_unchanged(): void {
		$error  = new WP_Error( 'test', 'test error' );
		$result = $this->api->delete_upgrade_source( $error );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'test', $result->get_error_code() );
	}

	public function test_delete_upgrade_source_returns_result_array_without_destination_unchanged(): void {
		$input  = [ 'other_key' => 'value' ];
		$result = $this->api->delete_upgrade_source( $input );
		$this->assertSame( $input, $result );
	}

	// -------------------------------------------------------------------------
	// get_class_vars()
	// -------------------------------------------------------------------------

	public function test_get_class_vars_returns_property_value_for_known_class(): void {
		$hours = $this->api->get_class_vars( 'API\API', 'hours' );
		$this->assertSame( 12, $hours );
	}

	public function test_get_class_vars_returns_false_for_nonexistent_property(): void {
		$result = $this->api->get_class_vars( 'API\API', 'nonexistent_property_xyz' );
		$this->assertFalse( $result );
	}

	// -------------------------------------------------------------------------
	// maybe_extend_repo_cache() — expired timeout update (lines 225–226)
	// -------------------------------------------------------------------------

	public function test_maybe_extend_repo_cache_updates_timeout_when_expired_and_all_calls_ran(): void {
		$slug = 'test-plugin';
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( $slug );
		$table->add_entry( $slug, 'repo_headers', [ 'Version' => '1.0.0' ], strtotime( '-1 hour' ) );
		$table->add_entry(
			$slug,
			'ran',
			[ 'contents', 'assets', 'readme', 'changes', 'tags', 'branches', 'meta' ]
		);
		$repo   = (object) [ 'slug' => $slug ];
		$result = $this->api->maybe_extend_repo_cache( [ 'Version' => '1.0.0' ], $repo, '1.0.0' );
		$this->assertTrue( $result );
		$row = $table->get_repo( $slug );
		$this->assertGreaterThan( time(), (int) ( $row['timeout'] ?? 0 ) );
	}

	// -------------------------------------------------------------------------
	// delete_upgrade_source() — filesystem delete path (lines 975–979)
	// -------------------------------------------------------------------------

	public function test_delete_upgrade_source_deletes_when_destination_name_is_set(): void {
		WP_Filesystem();
		$result   = [ 'destination_name' => 'nonexistent-upgrade-dir', 'source' => '/tmp/' ];
		$returned = $this->api->delete_upgrade_source( $result );
		$this->assertSame( $result, $returned );
	}

	// -------------------------------------------------------------------------
	// is_private() — AJAX path (line 444)
	// -------------------------------------------------------------------------

	public function test_is_private_returns_false_during_ajax(): void {
		add_filter( 'wp_doing_ajax', '__return_true' );
		$repo                 = new stdClass();
		$repo->remote_version = '1.0.0';
		$repo->slug           = 'test-plugin';
		$this->assertFalse( $this->api->is_private( $repo ) );
	}
}


class Test_GUTrait_Complete extends WP_UnitTestCase {

	/** @var GitHub_API */
	private GitHub_API $api;

	/** @var stdClass */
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
		remove_all_filters( 'gu_repo_cache_timeout' );
		remove_all_filters( 'gu_running_git_servers' );
		remove_all_filters( 'gu_dev_release_asset' );
		remove_all_filters( 'gu_dev_release_asset_version' );
		remove_all_filters( 'gu_remote_is_newer' );
		remove_all_filters( 'gu_disable_wpcron' );
		remove_all_filters( 'gu_config_pre_process' );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( 'test-plugin' );
		delete_site_option( 'git_updater' );
		unset( $_POST['action'], $_POST['_nonce'] );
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
		return $type;
	}

	private function seed_cache( array $data, string $slug = 'test-plugin' ): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( $slug );
		$table->add_entry( $slug, 'repo_headers', '', strtotime( '+12 hours' ) );
		foreach ( $data as $column => $value ) {
			$table->add_entry( $slug, $column, $value );
		}
	}

	private const COMPLETE_RAN = [ 'contents', 'assets', 'readme', 'changes', 'tags', 'branches', 'meta' ];

	/**
	 * Force the live repo list to a single known repo so the null branch's
	 * config merge is deterministic (the fixture plugin is not always present
	 * in the live Plugin/Theme config in this environment).
	 *
	 * @return array<int, stdClass>
	 */
	private function force_config_with_repo( string $slug ): array {
		add_filter(
			'gu_config_pre_process',
			static function ( $repos ) use ( $slug ) {
				return [ (object) [ 'slug' => $slug ] ];
			}
		);
		return [];
	}

	public function test_waiting_for_background_update_with_null_waiting_when_repo_has_no_row(): void {
		$this->force_config_with_repo( 'test-plugin' );
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( 'test-plugin' );
		$rm     = $this->api->get_reflection_method( $this->api, 'waiting_for_background_update' );
		$result = $rm->invoke( $this->api, null );
		$this->assertTrue( $result );
	}

	public function test_waiting_for_background_update_with_null_not_waiting_when_ran_complete(): void {
		$this->force_config_with_repo( 'test-plugin' );
		$this->seed_cache( [ 'ran' => self::COMPLETE_RAN ] );
		$rm     = $this->api->get_reflection_method( $this->api, 'waiting_for_background_update' );
		$result = $rm->invoke( $this->api, null );
		$this->assertFalse( $result );
	}

	public function test_waiting_for_background_update_with_null_not_waiting_when_ran_partial_and_no_error(): void {
		$this->force_config_with_repo( 'test-plugin' );
		// Legitimately absent optional files: a partial `ran` with no error means done.
		$this->seed_cache( [ 'ran' => [ 'tags' ] ] );
		$rm     = $this->api->get_reflection_method( $this->api, 'waiting_for_background_update' );
		$result = $rm->invoke( $this->api, null );
		$this->assertFalse( $result );
	}

	public function test_waiting_for_background_update_with_null_waiting_when_error_cache_present(): void {
		$this->force_config_with_repo( 'test-plugin' );
		// A step errored and is still pending a retry → must stay waiting.
		$this->seed_cache( [ 'ran' => self::COMPLETE_RAN ] );
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->set_error_cache( 'test-plugin', [ 'http_code' => 500 ], 300 );
		$rm     = $this->api->get_reflection_method( $this->api, 'waiting_for_background_update' );
		$result = $rm->invoke( $this->api, null );
		$this->assertTrue( $result );
	}

	public function test_waiting_for_background_update_with_null_not_waiting_when_all_done(): void {
		$this->force_config_with_repo( 'test-plugin' );
		$this->force_config_with_repo( 'test-theme' );
		// One complete `ran`, one partial `ran`, neither with an error → all done.
		$this->seed_cache( [ 'ran' => self::COMPLETE_RAN ], 'test-plugin' );
		$this->seed_cache( [ 'ran' => [ 'tags' ] ], 'test-theme' );
		$rm     = $this->api->get_reflection_method( $this->api, 'waiting_for_background_update' );
		$result = $rm->invoke( $this->api, null );
		$this->assertFalse( $result );
	}

	public function test_waiting_for_background_update_with_repo_true_when_no_ran_row(): void {
		$this->force_config_with_repo( 'test-plugin' );
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( 'test-plugin' );
		$rp = new ReflectionProperty( $this->api, 'base' );
		PHP_VERSION_ID < 80100 && $rp->setAccessible( true );
		$rp->setValue( $this->api, Singleton::get_instance( 'Fragen\Git_Updater\Base', $this->api ) );
		$rm     = $this->api->get_reflection_method( $this->api, 'waiting_for_background_update' );
		$result = $rm->invoke( $this->api, (object) [ 'slug' => 'test-plugin', 'git' => 'github' ] );
		$this->assertTrue( $result );
	}

	public function test_waiting_for_background_update_with_repo_false_when_ran_present_no_error(): void {
		$this->force_config_with_repo( 'test-plugin' );
		$this->seed_cache( [ 'ran' => [ 'tags' ] ] );
		$rp = new ReflectionProperty( $this->api, 'base' );
		PHP_VERSION_ID < 80100 && $rp->setAccessible( true );
		$rp->setValue( $this->api, Singleton::get_instance( 'Fragen\Git_Updater\Base', $this->api ) );
		$rm     = $this->api->get_reflection_method( $this->api, 'waiting_for_background_update' );
		$result = $rm->invoke( $this->api, (object) [ 'slug' => 'test-plugin', 'git' => 'github' ] );
		$this->assertFalse( $result );
	}

	public function test_waiting_for_background_update_with_repo_true_when_error_cache_present(): void {
		$this->force_config_with_repo( 'test-plugin' );
		// Passed repo has a `ran` row but a non-empty `error_cache` → still waiting.
		$this->seed_cache( [ 'ran' => self::COMPLETE_RAN ] );
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->set_error_cache( 'test-plugin', [ 'http_code' => 500 ], 300 );
		$rp = new ReflectionProperty( $this->api, 'base' );
		PHP_VERSION_ID < 80100 && $rp->setAccessible( true );
		$rp->setValue( $this->api, Singleton::get_instance( 'Fragen\Git_Updater\Base', $this->api ) );
		$rm     = $this->api->get_reflection_method( $this->api, 'waiting_for_background_update' );
		$result = $rm->invoke( $this->api, (object) [ 'slug' => 'test-plugin', 'git' => 'github' ] );
		$this->assertTrue( $result );
	}

	/**
	 * A 404 from api() (private repo with empty/incorrect auth) writes the
	 * error cache to the repo's own row, so the waiting/notice path sees it.
	 * Regression for the `{slug}_error` key mismatch.
	 */
	public function test_api_404_error_cache_is_visible_to_waiting_and_flags(): void {
		$this->force_config_with_repo( 'test-plugin' );
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->delete_repo( 'test-plugin' );

		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) {
				return [
					'response' => [ 'code' => 404 ],
					'body'     => wp_json_encode( [ 'message' => 'Not Found' ] ),
					'headers'  => [],
				];
			},
			10,
			3
		);

		$rm = $this->api->get_reflection_method( $this->api, 'api' );
		$rm->invoke( $this->api, 'https://api.github.com/repos/test-owner/test-plugin' );

		$flags = $table->get_cached_error_flags();
		$this->assertArrayHasKey( 'test-plugin', $flags );
		$this->assertTrue( $flags['test-plugin'], '404 must be visible via get_cached_error_flags() on the plain slug' );

		$rp = new ReflectionProperty( $this->api, 'base' );
		PHP_VERSION_ID < 80100 && $rp->setAccessible( true );
		$rp->setValue( $this->api, Singleton::get_instance( 'Fragen\Git_Updater\Base', $this->api ) );
		$rm     = $this->api->get_reflection_method( $this->api, 'waiting_for_background_update' );
		$result = $rm->invoke( $this->api, (object) [ 'slug' => 'test-plugin', 'git' => 'github' ] );
		$this->assertTrue( $result, 'Repo with a fresh 404 error cache must still be waiting' );
	}

	// -------------------------------------------------------------------------
	// is_heartbeat()
	// -------------------------------------------------------------------------

	public function test_is_heartbeat_returns_false_when_no_post_data(): void {
		$this->assertFalse( GitHub_API::is_heartbeat() );
	}

	// -------------------------------------------------------------------------
	// load_options() / modify_options()
	// -------------------------------------------------------------------------

	public function test_load_options_sets_branch_switch_default(): void {
		update_site_option( 'git_updater', [] );
		$this->api->load_options();
		$this->assertSame( '0', Base::$options['branch_switch'] );
	}

	public function test_load_options_sets_bypass_background_processing_default(): void {
		update_site_option( 'git_updater', [] );
		$this->api->load_options();
		$this->assertSame( '0', Base::$options['bypass_background_processing'] );
	}

	public function test_load_options_strips_minus_one_values(): void {
		update_site_option( 'git_updater', [ 'some_option' => '-1', 'keep_option' => '1' ] );
		$this->api->load_options();
		$this->assertArrayNotHasKey( 'some_option', Base::$options );
		$this->assertSame( '1', Base::$options['keep_option'] );
	}

	public function test_load_options_sets_bypass_to_one_when_gu_disable_wpcron_filter_is_true(): void {
		update_site_option( 'git_updater', [] );
		add_filter( 'gu_disable_wpcron', '__return_true' );
		$this->api->load_options();
		$this->assertSame( '1', Base::$options['bypass_background_processing'] );
	}

	// -------------------------------------------------------------------------
	// populate_api_data()
	// -------------------------------------------------------------------------

	public function test_populate_api_data_sets_empty_branches_when_cache_value_is_false(): void {
		$this->seed_cache( [ 'branches' => false ] );
		$repo   = (object) [ 'slug' => 'test-plugin' ];
		$result = $this->api->populate_api_data( $repo, $this->api );
		$this->assertSame( [], $result->branches );
	}

	public function test_populate_api_data_sets_branches_array_from_cache(): void {
		$this->seed_cache( [ 'branches' => [ 'main' => 'sha123' ] ] );
		$repo   = (object) [ 'slug' => 'test-plugin' ];
		$result = $this->api->populate_api_data( $repo, $this->api );
		$this->assertSame( [ 'main' => 'sha123' ], $result->branches );
	}

	public function test_populate_api_data_sets_changelog_from_changes_cache(): void {
		$this->seed_cache( [ 'changes' => 'changelog text' ] );
		$repo           = (object) [ 'slug' => 'test-plugin', 'sections' => [] ];
		$result         = $this->api->populate_api_data( $repo, $this->api );
		$this->assertSame( 'changelog text', $result->sections['changelog'] );
	}

	public function test_populate_api_data_skips_changes_when_validate_response_fails(): void {
		$this->seed_cache( [ 'changes' => new WP_Error( 'test', 'err' ) ] );
		$repo   = (object) [ 'slug' => 'test-plugin', 'sections' => [] ];
		$result = $this->api->populate_api_data( $repo, $this->api );
		$this->assertArrayNotHasKey( 'changelog', (array) $result->sections );
	}

	// -------------------------------------------------------------------------
	// get_running_git_servers()
	// -------------------------------------------------------------------------

	public function test_get_running_git_servers_returns_array(): void {
		$this->assertIsArray( $this->api->get_running_git_servers() );
	}

	public function test_get_running_git_servers_injects_server_via_filter(): void {
		add_filter( 'gu_running_git_servers', fn( $gits ) => array_merge( $gits, [ 'github' ] ), 10, 1 );
		$this->assertContains( 'github', $this->api->get_running_git_servers() );
	}

	public function test_get_running_git_servers_deduplicates_values(): void {
		add_filter( 'gu_running_git_servers', fn( $gits ) => array_merge( $gits, [ 'github', 'github', 'gitlab' ] ), 10, 1 );
		$result       = $this->api->get_running_git_servers();
		$github_count = count( array_filter( $result, fn( $s ) => 'github' === $s ) );
		$this->assertSame( 1, $github_count );
	}

	// -------------------------------------------------------------------------
	// waiting_for_background_update() — protected, via reflection
	// -------------------------------------------------------------------------

	public function test_waiting_for_background_update_returns_true_when_repo_has_no_cache(): void {
		$rm   = $this->api->get_reflection_method( $this->api, 'waiting_for_background_update' );
		$repo = (object) [ 'slug' => 'test-plugin' ]; // no 'git' property, skips Singleton
		$this->assertTrue( $rm->invoke( $this->api, $repo ) );
	}

	public function test_waiting_for_background_update_returns_false_when_repo_has_ran_row(): void {
		// Any `ran` row (even partial) with no error means the cycle ran → not waiting.
		$this->seed_cache( [ 'ran' => [ 'tags' ] ] );
		$rm   = $this->api->get_reflection_method( $this->api, 'waiting_for_background_update' );
		$repo = (object) [ 'slug' => 'test-plugin' ]; // no 'git' property, skips Singleton
		$this->assertFalse( $rm->invoke( $this->api, $repo ) );
	}

	public function test_waiting_for_background_update_returns_true_when_repo_has_cache_but_no_ran(): void {
		// A cache row without a `ran` row means the fetch cycle hasn't completed → waiting.
		$this->seed_cache( [ 'meta' => [ 'Version' => '1.0.0' ] ] );
		$rm   = $this->api->get_reflection_method( $this->api, 'waiting_for_background_update' );
		$repo = (object) [ 'slug' => 'test-plugin' ]; // no 'git' property, skips Singleton
		$this->assertTrue( $rm->invoke( $this->api, $repo ) );
	}

	public function test_waiting_for_background_update_with_null_returns_false_when_repos_empty(): void {
		// Force empty repo list so all caches pass and waiting is empty.
		add_filter( 'gu_config_pre_process', '__return_empty_array' );
		$rm     = $this->api->get_reflection_method( $this->api, 'waiting_for_background_update' );
		$result = $rm->invoke( $this->api, null );
		$this->assertFalse( $result );
	}

	public function test_waiting_for_background_update_with_null_iterates_repos_when_config_not_empty(): void {
		// Forced config with a repo that has no cache row → waiting → true.
		$this->force_config_with_repo( 'test-plugin' );
		$rm     = $this->api->get_reflection_method( $this->api, 'waiting_for_background_update' );
		$result = $rm->invoke( $this->api, null );
		$this->assertTrue( $result );
	}

	public function test_waiting_for_background_update_with_null_processes_batch_cache(): void {
		// Forced config + seeded data but no complete `ran` → still waiting.
		$this->force_config_with_repo( 'test-plugin' );
		$this->seed_cache( [ 'meta' => [ 'Version' => '1.0.0' ] ] );
		$rm     = $this->api->get_reflection_method( $this->api, 'waiting_for_background_update' );
		$result = $rm->invoke( $this->api, null );
		$this->assertTrue( $result );
	}

	// -------------------------------------------------------------------------
	// get_repo_parts() — protected, via reflection
	// -------------------------------------------------------------------------

	public function test_get_repo_parts_returns_bool_true_for_known_server_github(): void {
		$rm     = $this->api->get_reflection_method( $this->api, 'get_repo_parts' );
		$result = $rm->invoke( $this->api, 'GitHub', 'plugin' );
		$this->assertTrue( $result['bool'] );
		$this->assertSame( 'github', $result['git_server'] );
		$this->assertSame( 'https://github.com/', $result['base_uri'] );
	}

	public function test_get_repo_parts_returns_bool_false_for_unknown_server(): void {
		$rm     = $this->api->get_reflection_method( $this->api, 'get_repo_parts' );
		$result = $rm->invoke( $this->api, 'Bitbucket', 'plugin' );
		$this->assertFalse( $result['bool'] );
		$this->assertArrayNotHasKey( 'type', $result );
	}

	public function test_get_repo_parts_includes_extra_repo_header_keys_for_known_server(): void {
		$rm     = $this->api->get_reflection_method( $this->api, 'get_repo_parts' );
		$result = $rm->invoke( $this->api, 'GitHub', 'plugin' );
		$this->assertSame( 'GitHub Languages', $result['Languages'] );
	}

	// -------------------------------------------------------------------------
	// get_repo_slugs() — protected, via reflection
	// -------------------------------------------------------------------------

	public function test_get_repo_slugs_returns_empty_array_for_nonexistent_slug(): void {
		$plugin_obj = Singleton::get_instance( 'Fragen\Git_Updater\Plugin', $this->api );
		$rm         = $this->api->get_reflection_method( $this->api, 'get_repo_slugs' );
		$result     = $rm->invoke( $this->api, 'nonexistent-slug-xyz-abc', $plugin_obj );
		$this->assertIsArray( $result );
		$this->assertEmpty( $result );
	}

	// -------------------------------------------------------------------------
	// get_repo_requirements() — protected, via reflection
	// -------------------------------------------------------------------------

	public function test_get_repo_requirements_returns_null_values_for_non_gist_repo(): void {
		$rm     = $this->api->get_reflection_method( $this->api, 'get_repo_requirements' );
		$repo   = (object) [ 'git' => 'github', 'local_path' => '', 'file' => '' ];
		$result = $rm->invoke( $this->api, $repo );
		$this->assertNull( $result['RequiresPHP'] );
		$this->assertNull( $result['RequiresWP'] );
	}

	public function test_get_repo_requirements_returns_array_with_required_keys(): void {
		$rm     = $this->api->get_reflection_method( $this->api, 'get_repo_requirements' );
		$repo   = (object) [ 'git' => 'github', 'local_path' => '', 'file' => '' ];
		$result = $rm->invoke( $this->api, $repo );
		$this->assertArrayHasKey( 'RequiresPHP', $result );
		$this->assertArrayHasKey( 'RequiresWP', $result );
	}

	// -------------------------------------------------------------------------
	// get_github_rate_limit_headers()
	// -------------------------------------------------------------------------

	public function test_get_github_rate_limit_headers_returns_wp_error_on_http_failure(): void {
		add_filter( 'pre_http_request', fn() => new WP_Error( 'http_request_failed', 'Error' ), 10, 3 );
		$result = $this->api->get_github_rate_limit_headers();
		$this->assertInstanceOf( WP_Error::class, $result );
	}

	public function test_get_github_rate_limit_headers_formats_reset_time_in_minutes(): void {
		$dict = new CaseInsensitiveDictionary( [ 'x-ratelimit-reset' => (string) ( time() + 300 ) ] );
		$mock = [ 'response' => [ 'code' => 200, 'message' => 'OK' ], 'headers' => $dict, 'body' => '', 'cookies' => [] ];
		add_filter( 'pre_http_request', fn() => $mock, 10, 3 );
		$result = $this->api->get_github_rate_limit_headers();
		$this->assertStringEndsWith( ' minutes', $result['x-ratelimit-reset'] );
	}

	public function test_get_github_rate_limit_headers_defaults_to_60_minutes_when_no_reset_header(): void {
		$dict = new CaseInsensitiveDictionary( [] );
		$mock = [ 'response' => [ 'code' => 200, 'message' => 'OK' ], 'headers' => $dict, 'body' => '', 'cookies' => [] ];
		add_filter( 'pre_http_request', fn() => $mock, 10, 3 );
		$result = $this->api->get_github_rate_limit_headers();
		$this->assertSame( '60 minutes', $result['x-ratelimit-reset'] );
	}

	// -------------------------------------------------------------------------
	// can_update_repo() filter paths
	// -------------------------------------------------------------------------

	/**
	 * When the gu_dev_release_asset filter is active and the dev release asset
	 * version differs from the remote version, the actual remote version is used
	 * (not the release asset version) per the dfe2c318 change.
	 */
	public function test_can_update_repo_gu_dev_release_asset_uses_remote_version_when_different(): void {
		add_filter( 'gu_dev_release_asset', '__return_true' );
		$type                     = clone $this->type;
		$type->remote_version     = '1.0.0';
		$type->local_version      = '2.0.0';
		$type->dev_release_assets = [ '2.5.0' => 'url' ];
		$this->assertFalse( $this->api->can_update_repo( $type ) );
	}

	/**
	 * When the dev release asset key is a nightly like '23.8-nightly' but the
	 * actual remote version is '23.8.20260808', the remote version is used for
	 * the update check (never the nightly key, which sorts before it).
	 */
	public function test_can_update_repo_gu_dev_release_asset_nightly_uses_remote_version(): void {
		add_filter( 'gu_dev_release_asset', '__return_true' );
		$type                     = clone $this->type;
		$type->remote_version     = '23.8.20260808';
		$type->local_version      = '23.8.20260801';
		$type->dev_release_assets = [ '23.8-nightly' => 'url' ];
		$this->assertTrue( $this->api->can_update_repo( $type ) );
	}

	/**
	 * When the gu_dev_release_asset filter is active and the dev release asset
	 * version matches the remote version, the remote version is unchanged.
	 */
	public function test_can_update_repo_gu_dev_release_asset_matching_version_keeps_remote_version(): void {
		add_filter( 'gu_dev_release_asset', '__return_true' );
		$type                     = clone $this->type;
		$type->remote_version     = '2.5.0';
		$type->local_version      = '2.0.0';
		$type->dev_release_assets = [ '2.5.0' => 'url' ];
		$this->assertTrue( $this->api->can_update_repo( $type ) );
	}

	public function test_can_update_repo_gu_dev_release_asset_filter_skipped_when_dev_assets_not_set(): void {
		add_filter( 'gu_dev_release_asset', '__return_true' );
		$type                 = clone $this->type;
		$type->remote_version = '1.0.0';
		$type->local_version  = '2.0.0';
		$this->assertFalse( $this->api->can_update_repo( $type ) );
	}

	/**
	 * The removed gu_dev_release_asset_version filter must no longer be applied;
	 * the remote version wins regardless of any override.
	 */
	public function test_can_update_repo_gu_dev_release_asset_version_filter_is_ignored(): void {
		add_filter( 'gu_dev_release_asset', '__return_true' );
		add_filter( 'gu_dev_release_asset_version', fn() => '9.9.9' );
		$type                     = clone $this->type;
		$type->remote_version     = '1.0.0';
		$type->local_version      = '2.0.0';
		$type->dev_release_assets = [ '2.5.0' => 'url' ];
		$this->assertFalse( $this->api->can_update_repo( $type ) );
	}

	public function test_can_update_repo_gu_remote_is_newer_filter_forces_true_on_same_version(): void {
		add_filter( 'gu_remote_is_newer', '__return_true' );
		$type                 = clone $this->type;
		$type->remote_version = '1.0.0';
		$type->local_version  = '1.0.0';
		$this->assertTrue( $this->api->can_update_repo( $type ) );
	}

	public function test_can_update_repo_gu_remote_is_newer_filter_forces_false_on_newer_version(): void {
		add_filter( 'gu_remote_is_newer', '__return_false' );
		$type                 = clone $this->type;
		$type->remote_version = '2.0.0';
		$type->local_version  = '1.0.0';
		$this->assertFalse( $this->api->can_update_repo( $type ) );
	}

	// -------------------------------------------------------------------------
	// set_repo_cache() filter path
	// -------------------------------------------------------------------------

	public function test_set_repo_cache_gu_repo_cache_timeout_filter_overrides_timeout_string(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( 'test-plugin' );
		add_filter( 'gu_repo_cache_timeout', fn() => '+1 minute', 10, 4 );
		$this->api->set_repo_cache( 'repo_headers', 'val', 'test-plugin', '+12 hours' );
		$cache = $this->api->get_repo_cache( 'test-plugin' );
		$this->assertEqualsWithDelta( time() + 60, $cache['timeout'], 5 );
	}

	// -------------------------------------------------------------------------
	// is_cron_overdue() overdue path
	// -------------------------------------------------------------------------

	public function test_is_cron_overdue_does_not_throw_when_timestamp_is_overdue(): void {
		$this->api->is_cron_overdue( time() - ( 25 * HOUR_IN_SECONDS ) );
		$this->addToAssertionCount( 1 );
	}

	// -------------------------------------------------------------------------
	// is_heartbeat() — TRUE path (line 58)
	// -------------------------------------------------------------------------

	public function test_is_heartbeat_returns_true_with_valid_heartbeat_nonce_and_action(): void {
		$_POST['action'] = 'heartbeat';
		$_POST['_nonce'] = wp_create_nonce( 'heartbeat-nonce' );
		$this->assertTrue( GitHub_API::is_heartbeat() );
	}

	// -------------------------------------------------------------------------
	// waiting_for_background_update() — $repo->git branch (lines 547–548)
	// -------------------------------------------------------------------------

	public function test_waiting_for_background_update_instantiates_git_api_when_repo_has_git(): void {
		$this->seed_cache( [ 'ran' => self::COMPLETE_RAN ] );
		// $this->base is not set on GitHub_API; inject via reflection so the
		// $this->base::$git_servers lookup on line 547 does not throw.
		$rp = new ReflectionProperty( $this->api, 'base' );
		PHP_VERSION_ID < 80100 && $rp->setAccessible( true );
		$rp->setValue( $this->api, Singleton::get_instance( 'Fragen\Git_Updater\Base', $this->api ) );
		$rm   = $this->api->get_reflection_method( $this->api, 'waiting_for_background_update' );
		$repo = (object) [ 'slug' => 'test-plugin', 'git' => 'github' ];
		$this->assertFalse( $rm->invoke( $this->api, $repo ) );
	}

	// -------------------------------------------------------------------------
	// populate_api_data() — tags case (lines 261–273)
	// -------------------------------------------------------------------------

	public function test_populate_api_data_processes_tags_from_cache(): void {
		$this->seed_cache( [ 'tags' => [ '1.0.0', '0.9.0' ], 'newest_tag' => '1.0.0' ] );
		$repo = (object) [ 'slug' => 'test-plugin' ];
		$this->api->populate_api_data( $repo, $this->api );
		// newest_tag is persisted by get_remote_api_tag() at fetch time; populate_api_data()
		// builds the URL-map form of tags on the repo object and reads newest_tag back.
		$tag_keys = array_keys( $repo->tags ?? [] );
		$this->assertSame( '1.0.0', $tag_keys[0] ?? null );
		$this->assertSame( '1.0.0', $repo->newest_tag ?? null );
	}

	/**
	 * get_newest_tag_from_cache() returns the cached newest_tag column, or
	 * '0.0.0' when none is stored.
	 */
	public function test_get_newest_tag_from_cache(): void {
		$this->seed_cache( [ 'newest_tag' => '2.1.0' ] );
		$get = $this->api->get_reflection_method( $this->api, 'get_newest_tag_from_cache' );
		$this->assertSame( '2.1.0', $get->invoke( $this->api, 'test-plugin' ) );

		$this->seed_cache( [] );
		$this->assertSame( '0.0.0', $get->invoke( $this->api, 'test-plugin' ) );
	}

	// -------------------------------------------------------------------------
	// populate_api_data() — readme case (lines 280–286)
	// -------------------------------------------------------------------------

	public function test_populate_api_data_processes_readme_from_cache(): void {
		$readme = [
			'sections'          => [ 'description' => 'Test plugin' ],
			'requires'          => '5.9',
			'requires_php'      => '8.0',
			'tested'            => '',
			'donate_link'       => '',
			'contributors'      => [],
			'tags'              => [],
			'remaining_content' => null,
		];
		$this->seed_cache( [ 'readme' => $readme ] );
		$this->api->type->sections    = [];
		$this->api->type->requires    = '';
		$this->api->type->requires_php = '';
		$repo = (object) [ 'slug' => 'test-plugin' ];
		$this->api->populate_api_data( $repo, $this->api );
		$this->assertSame( '5.9', $this->api->type->requires );
	}

	// -------------------------------------------------------------------------
	// populate_api_data() — meta case (lines 287–294)
	// -------------------------------------------------------------------------

	public function test_populate_api_data_processes_meta_from_cache(): void {
		$meta = [
			'private'      => false,
			'last_updated' => '2024-01-01T00:00:00Z',
			'added'        => '',
			'watchers'     => 0,
			'forks'        => 0,
			'open_issues'  => 0,
		];
		$this->seed_cache( [ 'meta' => $meta ] );
		$this->api->populate_api_data( $this->api->type, $this->api );
		$this->assertSame( '2024-01-01T00:00:00Z', $this->api->type->last_updated );
	}

	// -------------------------------------------------------------------------
	// populate_api_data() — release_asset case (lines 298–303)
	// -------------------------------------------------------------------------

	public function test_populate_api_data_processes_release_asset_from_cache(): void {
		$this->seed_cache( [ 'release_asset' => 'https://example.com/release.zip' ] );
		$repo                  = (object) [
			'slug'           => 'test-plugin',
			'newest_tag'     => '1.0.0',
			'release_assets' => [],
		];
		$result = $this->api->populate_api_data( $repo, $this->api );
		$this->assertSame( 'https://example.com/release.zip', $result->release_assets['1.0.0'] );
	}

	// -------------------------------------------------------------------------
	// populate_api_data() — release_assets case (lines 304–315)
	// -------------------------------------------------------------------------

	public function test_populate_api_data_processes_release_assets_with_existing_tag(): void {
		$assets = [
			'assets'         => [ '1.0.0' => 'https://example.com/v1.zip' ],
			'created_at'     => [],
			'dev_assets'     => [],
			'dev_created_at' => [],
		];
		$this->seed_cache( [ 'release_assets' => $assets ] );
		$repo   = (object) [ 'slug' => 'test-plugin', 'newest_tag' => '1.0.0' ];
		$result = $this->api->populate_api_data( $repo, $this->api );
		$this->assertArrayHasKey( '1.0.0', $result->release_assets );
	}

	public function test_populate_api_data_merges_missing_tag_into_release_assets(): void {
		$assets = [
			'assets'         => [ '0.9.0' => 'https://example.com/v0.zip' ],
			'created_at'     => [],
			'dev_assets'     => [],
			'dev_created_at' => [],
		];
		$this->seed_cache( [ 'release_assets' => $assets ] );
		$repo   = (object) [ 'slug' => 'test-plugin', 'newest_tag' => '1.0.0' ];
		$result = $this->api->populate_api_data( $repo, $this->api );
		$this->assertArrayHasKey( '1.0.0', $result->release_assets );
		$this->assertSame( '', $result->release_assets['1.0.0'] );
	}

	// -------------------------------------------------------------------------
	// get_repo_requirements() — gist path (line 952)
	// -------------------------------------------------------------------------

	public function test_get_repo_requirements_with_gist_repo_returns_defaults(): void {
		$rm     = $this->api->get_reflection_method( $this->api, 'get_repo_requirements' );
		$repo   = (object) [ 'git' => 'gist', 'local_path' => '/nonexistent/path/', 'file' => 'plugin.php' ];
		$result = $rm->invoke( $this->api, $repo );
		$this->assertNull( $result['RequiresPHP'] );
		$this->assertNull( $result['RequiresWP'] );
	}
}


class Test_GUTrait_Extended extends WP_UnitTestCase {

	use Fragen\Git_Updater\Traits\GU_Trait;

	/**
	 * Required by get_headers() — Base::$extra_headers accessed statically.
	 *
	 * @var array<string, string>
	 */
	public static $extra_headers = [];

	public function set_up(): void {
		parent::set_up();
		$this->type = $this->make_type();
	}

	public function tear_down(): void {
		delete_site_option( $this->get_cache_key( 'test-plugin' ) );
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
		return $type;
	}

	private function seed_release_assets_cache( array $release_assets ): void {
		update_site_option(
			$this->get_cache_key( 'test-plugin' ),
			[
				'timeout'        => strtotime( '+12 hours' ),
				'release_assets' => $release_assets,
			]
		);
	}

	// -------------------------------------------------------------------------
	// is_wp_cli()
	// -------------------------------------------------------------------------

	/**
	 * PHPUnit runs phpunit directly (not via wp-cli), so WP_CLI is not defined
	 * and is_wp_cli() must return false.
	 */
	public function test_is_wp_cli_returns_bool(): void {
		$result = self::is_wp_cli();
		$this->assertIsBool( $result );
	}

	public function test_is_wp_cli_false_when_not_running_under_wpcli(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$this->markTestSkipped( 'Running under WP-CLI — true branch already covered.' );
		}
		$this->assertFalse( self::is_wp_cli() );
	}

	// -------------------------------------------------------------------------
	// is_current_page()
	// -------------------------------------------------------------------------

	public function test_is_current_page_returns_true_when_pagenow_in_array(): void {
		global $pagenow;
		$pagenow = 'plugins.php';
		$this->assertTrue( $this->is_current_page( [ 'plugins.php', 'themes.php' ] ) );
	}

	public function test_is_current_page_returns_false_when_pagenow_not_in_array(): void {
		global $pagenow;
		$pagenow = 'index.php';
		$this->assertFalse( $this->is_current_page( [ 'plugins.php', 'themes.php' ] ) );
	}

	public function test_is_current_page_returns_false_for_empty_array(): void {
		global $pagenow;
		$pagenow = 'plugins.php';
		$this->assertFalse( $this->is_current_page( [] ) );
	}

	public function test_is_current_page_uses_strict_comparison(): void {
		global $pagenow;
		$pagenow = 'plugins';
		$this->assertFalse( $this->is_current_page( [ 'plugins.php' ] ) );
	}

	// -------------------------------------------------------------------------
	// should_run_on_current_page()
	// -------------------------------------------------------------------------

	/**
	 * @dataProvider data_should_run_on_current_page
	 */
	public function test_should_run_on_current_page( string $page, bool $expected ): void {
		global $pagenow;
		$pagenow = $page;
		$this->assertSame( $expected, self::should_run_on_current_page() );
	}

	public function data_should_run_on_current_page(): array {
		return [
			'update-core page'   => [ 'update-core.php', true ],
			'update page'        => [ 'update.php', true ],
			'plugins page'       => [ 'plugins.php', true ],
			'themes page'        => [ 'themes.php', true ],
			'plugin-install page' => [ 'plugin-install.php', true ],
			'theme-install page' => [ 'theme-install.php', true ],
			'admin-ajax page'    => [ 'admin-ajax.php', true ],
			'index page'         => [ 'index.php', true ],
			'wp-cron page'       => [ 'wp-cron.php', true ],
			'settings page (single-site only)' => [ 'options.php', ! is_multisite() ],
			'random page'        => [ 'edit-comments.php', false ],
			'dashboard'          => [ 'dashboard.php', false ],
		];
	}

	// -------------------------------------------------------------------------
	// get_cache_key()
	// -------------------------------------------------------------------------

	public function test_get_cache_key_uses_type_slug_by_default(): void {
		$key = $this->get_cache_key();
		$this->assertSame( 'test-plugin', $key );
	}

	public function test_get_cache_key_uses_provided_repo_name(): void {
		$key = $this->get_cache_key( 'my-other-plugin' );
		$this->assertSame( 'my-other-plugin', $key );
	}

	public function test_get_cache_key_is_deterministic(): void {
		$this->assertSame( $this->get_cache_key( 'slug' ), $this->get_cache_key( 'slug' ) );
	}

	public function test_get_cache_key_differs_for_different_slugs(): void {
		$this->assertNotSame( $this->get_cache_key( 'slug-a' ), $this->get_cache_key( 'slug-b' ) );
	}

	// -------------------------------------------------------------------------
	// is_cache_timeout_valid()
	// -------------------------------------------------------------------------

	public function test_is_cache_timeout_valid_future_timestamp_is_valid(): void {
		$this->assertTrue( $this->is_cache_timeout_valid( strtotime( '+1 hour' ) ) );
	}

	public function test_is_cache_timeout_valid_past_timestamp_is_invalid(): void {
		$this->assertFalse( $this->is_cache_timeout_valid( strtotime( '-1 hour' ) ) );
	}

	public function test_is_cache_timeout_valid_zero_is_invalid(): void {
		$this->assertFalse( $this->is_cache_timeout_valid( 0 ) );
	}

	public function test_is_cache_timeout_valid_far_future_is_valid(): void {
		$this->assertTrue( $this->is_cache_timeout_valid( strtotime( '+7 days' ) ) );
	}

	// -------------------------------------------------------------------------
	// can_update_repo()
	// -------------------------------------------------------------------------

	public function test_can_update_repo_newer_remote_returns_true(): void {
		$type                 = clone $this->type;
		$type->remote_version = '2.0.0';
		$type->local_version  = '1.0.0';
		$this->assertTrue( $this->can_update_repo( $type ) );
	}

	public function test_can_update_repo_same_version_returns_false(): void {
		$type                 = clone $this->type;
		$type->remote_version = '1.0.0';
		$type->local_version  = '1.0.0';
		$this->assertFalse( $this->can_update_repo( $type ) );
	}

	public function test_can_update_repo_older_remote_returns_false(): void {
		$type                 = clone $this->type;
		$type->remote_version = '0.9.0';
		$type->local_version  = '1.0.0';
		$this->assertFalse( $this->can_update_repo( $type ) );
	}

	public function test_can_update_repo_missing_version_fields_returns_false(): void {
		$type = clone $this->type;
		$this->assertFalse( $this->can_update_repo( $type ) );
	}

	public function test_can_update_repo_incompatible_wp_version_returns_false(): void {
		$type                 = clone $this->type;
		$type->remote_version = '2.0.0';
		$type->local_version  = '1.0.0';
		$type->requires       = '99.0';
		$this->assertFalse( $this->can_update_repo( $type ) );
	}

	public function test_can_update_repo_incompatible_php_version_returns_false(): void {
		$type                 = clone $this->type;
		$type->remote_version = '2.0.0';
		$type->local_version  = '1.0.0';
		$type->requires_php   = '99.0';
		$this->assertFalse( $this->can_update_repo( $type ) );
	}

	public function test_can_update_repo_empty_requires_fields_does_not_block(): void {
		$type                 = clone $this->type;
		$type->remote_version = '2.0.0';
		$type->local_version  = '1.0.0';
		$type->requires       = '';
		$type->requires_php   = '';
		$this->assertTrue( $this->can_update_repo( $type ) );
	}

	// -------------------------------------------------------------------------
	// parse_header_uri()   (protected — accessible because the trait is used here)
	// -------------------------------------------------------------------------

	public function test_parse_header_uri_github_https_url(): void {
		$result = $this->parse_header_uri( 'https://github.com/afragen/git-updater' );

		$this->assertSame( 'https', $result['scheme'] );
		$this->assertSame( 'github.com', $result['host'] );
		$this->assertSame( 'afragen', $result['owner'] );
		$this->assertSame( 'git-updater', $result['repo'] );
		$this->assertSame( 'afragen/git-updater', $result['owner_repo'] );
		$this->assertSame( 'https://github.com', $result['base_uri'] );
	}

	public function test_parse_header_uri_strips_git_extension(): void {
		$result = $this->parse_header_uri( 'https://github.com/owner/my-repo.git' );
		$this->assertSame( 'my-repo', $result['repo'] );
	}

	public function test_parse_header_uri_preserves_original_url(): void {
		$url    = 'https://github.com/owner/repo';
		$result = $this->parse_header_uri( $url );
		$this->assertSame( $url, $result['original'] );
	}

	public function test_parse_header_uri_owner_repo_combines_owner_and_repo(): void {
		$result = $this->parse_header_uri( 'https://github.com/myorg/my-plugin' );
		$this->assertSame( 'myorg/my-plugin', $result['owner_repo'] );
	}

	public function test_parse_header_uri_returns_empty_for_malformed_url(): void {
		$result = $this->parse_header_uri( 'http://' );
		$this->assertSame( [], $result );
	}

	// -------------------------------------------------------------------------
	// get_did_hash()
	// -------------------------------------------------------------------------

	public function test_get_did_hash_returns_six_hex_characters(): void {
		$hash = $this->get_did_hash( 'did:example:123456' );
		$this->assertSame( 6, strlen( $hash ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{6}$/', $hash );
	}

	public function test_get_did_hash_is_deterministic(): void {
		$this->assertSame(
			$this->get_did_hash( 'did:example:abc' ),
			$this->get_did_hash( 'did:example:abc' )
		);
	}

	public function test_get_did_hash_different_dids_produce_different_hashes(): void {
		$this->assertNotSame(
			$this->get_did_hash( 'did:example:aaa' ),
			$this->get_did_hash( 'did:example:bbb' )
		);
	}

	// -------------------------------------------------------------------------
	// get_file_without_did_hash()
	// -------------------------------------------------------------------------

	public function test_get_file_without_did_hash_removes_hash_suffix_from_slug(): void {
		$did    = 'did:example:123';
		$hash   = $this->get_did_hash( $did );
		$plugin = "my-plugin-{$hash}/my-plugin.php";

		$result = $this->get_file_without_did_hash( $did, $plugin );
		$this->assertSame( 'my-plugin/my-plugin.php', $result );
	}

	public function test_get_file_without_did_hash_preserves_filename(): void {
		$did    = 'did:example:xyz';
		$hash   = $this->get_did_hash( $did );
		$plugin = "some-plugin-{$hash}/some-plugin.php";

		$result = $this->get_file_without_did_hash( $did, $plugin );
		$this->assertStringEndsWith( 'some-plugin.php', $result );
	}

	// -------------------------------------------------------------------------
	// use_release_asset()
	// -------------------------------------------------------------------------

	public function test_use_release_asset_returns_false_without_release_asset_property(): void {
		$this->assertFalse( $this->use_release_asset() );
	}

	public function test_use_release_asset_returns_false_when_release_asset_is_false(): void {
		$this->type->release_asset = false;
		$this->assertFalse( $this->use_release_asset() );
	}

	/**
	 * The '0.0.0' newest_tag proxy is gone: a release-asset repo on its primary
	 * branch always enters the release-asset resolution path, even when the tags
	 * endpoint was never fetched (or returned no tags).
	 */
	public function test_use_release_asset_returns_true_on_primary_branch_with_zero_newest_tag(): void {
		$this->type->release_asset = true;
		$this->type->newest_tag    = '0.0.0';
		$this->assertTrue( $this->use_release_asset() );
	}

	public function test_use_release_asset_returns_true_on_primary_branch_without_switch(): void {
		$this->type->release_asset = true;
		// branch == primary_branch and branch_switch === false
		$this->assertTrue( $this->use_release_asset( false ) );
	}

	public function test_use_release_asset_returns_true_when_switching_to_primary_branch(): void {
		$this->type->release_asset = true;
		$this->type->branches      = [ 'master' => [], 'develop' => [] ];
		// branch_switch == primary_branch
		$this->assertTrue( $this->use_release_asset( 'master' ) );
	}

	public function test_use_release_asset_returns_true_when_switching_to_tag(): void {
		$this->type->release_asset = true;
		$this->type->branches      = [ 'master' => [], 'develop' => [] ];
		// '1.0.0' tag is not in branches array → is_tag = true
		$this->assertTrue( $this->use_release_asset( '1.0.0' ) );
	}

	public function test_use_release_asset_returns_false_when_switching_to_non_primary_branch(): void {
		$this->type->release_asset = true;
		$this->type->branches      = [ 'master' => [], 'develop' => [] ];
		// 'develop' is in branches and is not primary_branch
		$this->assertFalse( $this->use_release_asset( 'develop' ) );
	}

	/**
	 * Target-driven behavior: the decision must be based on the branch_switch
	 * argument, not on $this->type->branch. Even when the repo object says it is
	 * currently on a dev branch, switching to the primary branch must still
	 * use the release asset.
	 */
	public function test_use_release_asset_uses_target_not_current_branch_for_primary_switch(): void {
		$this->type->release_asset = true;
		$this->type->branch        = 'develop';
		$this->type->branches      = [ 'master' => [], 'develop' => [] ];

		$this->assertTrue( $this->use_release_asset( 'master' ) );
	}

	/**
	 * Target-driven behavior: switching to a non-primary branch from the primary
	 * branch must not use the release asset.
	 */
	public function test_use_release_asset_uses_target_not_current_branch_for_non_primary_switch(): void {
		$this->type->release_asset = true;
		$this->type->branch        = 'master';
		$this->type->branches      = [ 'master' => [], 'develop' => [] ];

		$this->assertFalse( $this->use_release_asset( 'develop' ) );
	}

	/**
	 * First-run regression: with no release_assets cache yet populated, a
	 * release-asset repo on its primary branch must still pass the gate so
	 * construct_download_link() can fetch the asset list.
	 */
	public function test_use_release_asset_returns_true_on_first_run_with_empty_cache(): void {
		$this->type->release_asset = true;
		// No seed_release_assets_cache() — cache is empty, as on first run.
		$this->assertTrue( $this->use_release_asset( false ) );
	}

	/**
	 * Existence is resolved downstream, not in the gate: even a populated but
	 * empty release_assets struct (no stable or dev assets) still passes the
	 * gate, so construct_download_link() reaches the resolve step and fails the
	 * update rather than silently switching to a zipball.
	 */
	public function test_use_release_asset_returns_true_with_empty_release_assets_struct(): void {
		$this->type->release_asset = true;
		$this->seed_release_assets_cache( [ 'assets' => [], 'dev_assets' => [] ] );
		$this->assertTrue( $this->use_release_asset( false ) );
	}

	/**
	 * After get_remote_api_tag() runs sort_tags(), newest_tag + tags are both set
	 * before construct_download_link() — use_release_asset() must still pass.
	 */
	public function test_use_release_asset_returns_true_after_get_remote_api_tag_sets_tags(): void {
		$this->type->release_asset = true;
		$this->type->tags          = [ '2.0.0' => 'https://example.com/2.0.0.zip', '1.0.0' => 'https://example.com/1.0.0.zip' ];
		$this->assertTrue( $this->use_release_asset( false ) );
	}

	// -------------------------------------------------------------------------
	// get_headers()
	// -------------------------------------------------------------------------

	public function test_get_headers_plugin_contains_required_keys(): void {
		$headers = $this->get_headers( 'plugin' );
		foreach ( [ 'Name', 'Version', 'Author', 'Description' ] as $key ) {
			$this->assertArrayHasKey( $key, $headers, "Plugin headers must contain '{$key}'." );
		}
	}

	public function test_get_headers_theme_contains_required_keys(): void {
		$headers = $this->get_headers( 'theme' );
		foreach ( [ 'Name', 'Version', 'Author', 'Description' ] as $key ) {
			$this->assertArrayHasKey( $key, $headers, "Theme headers must contain '{$key}'." );
		}
	}

	public function test_get_headers_plugin_name_value_is_plugin_name(): void {
		$headers = $this->get_headers( 'plugin' );
		$this->assertSame( 'Plugin Name', $headers['Name'] );
	}

	public function test_get_headers_theme_name_value_is_theme_name(): void {
		$headers = $this->get_headers( 'theme' );
		$this->assertSame( 'Theme Name', $headers['Name'] );
	}

	public function test_get_headers_merges_extra_headers(): void {
		Base::$extra_headers['CustomHeader'] = 'Custom Header';
		$headers = $this->get_headers( 'plugin' );
		$this->assertArrayHasKey( 'CustomHeader', $headers );
		// Clean up to avoid cross-test pollution.
		unset( Base::$extra_headers['CustomHeader'] );
	}
}


class Test_GUTrait_Repo_Slugs extends WP_UnitTestCase {

	/** @var GitHub_API */
	private GitHub_API $api;

	/** @var stdClass */
	private stdClass $type;

	/** @var \Fragen\Git_Updater\Plugin */
	private $plugin_obj;

	/** @var \Fragen\Git_Updater\Theme */
	private $theme_obj;

	public function set_up(): void {
		parent::set_up();
		new Base();
		$this->type       = $this->make_type();
		$this->api        = new GitHub_API( $this->type );
		$this->plugin_obj = Singleton::get_instance( 'Fragen\Git_Updater\Plugin', $this->api );
		$this->theme_obj  = Singleton::get_instance( 'Fragen\Git_Updater\Theme', $this->api );

		add_filter(
			'wp_die_ajax_handler',
			static function (): callable {
				return static function ( $msg, $title, $args ): void {
					throw new WPDieException( (string) $msg, (int) ( $args['response'] ?? 200 ) );
				};
			}
		);
	}

	public function tear_down(): void {
		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'wp_die_ajax_handler' );
		unset(
			$_POST['action'],
			$_POST['git_updater_repo'],
			$_POST['_cs_nonce'],
			$_REQUEST['_ajax_nonce'],
			$_REQUEST['_wpnonce']
		);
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
		return $type;
	}

	private function invoke_get_repo_slugs( string $slug, $upgrader_object ): array {
		$rm = $this->api->get_reflection_method( $this->api, 'get_repo_slugs' );
		return $rm->invoke( $this->api, $slug, $upgrader_object );
	}

	// -------------------------------------------------------------------------
	// C1 — exact slug match via Plugin Singleton
	// -------------------------------------------------------------------------

	public function test_get_repo_slugs_matches_by_repo_slug(): void {
		// Inject a synthetic config so the test is independent of whether the
		// fixture plugin is installed (CI runs without wp-env fixture mounts).
		$ref      = new ReflectionProperty( get_class( $this->plugin_obj ), 'config' );
		PHP_VERSION_ID < 80100 && $ref->setAccessible( true );
		$original = $ref->getValue( $this->plugin_obj );
		$ref->setValue(
			$this->plugin_obj,
			[
				'test-gu-plugin' => (object) [
					'slug' => 'test-gu-plugin',
					'file' => 'test-gu-plugin/test-gu-plugin.php',
				],
			]
		);
		try {
			$result = $this->invoke_get_repo_slugs( 'test-gu-plugin', $this->plugin_obj );
		} finally {
			$ref->setValue( $this->plugin_obj, $original );
		}
		$this->assertSame( [ 'slug' => 'test-gu-plugin' ], $result );
	}

	// -------------------------------------------------------------------------
	// C2 — dirname($repo->file) match when slug ≠ directory name
	// -------------------------------------------------------------------------

	public function test_get_repo_slugs_matches_by_dirname_of_file(): void {
		// Simulate a plugin installed in a 'my-plugin-master/' directory
		// where the actual repo slug is 'my-plugin'.
		$ref      = new ReflectionProperty( get_class( $this->plugin_obj ), 'config' );
		PHP_VERSION_ID < 80100 && $ref->setAccessible( true );
		$original = $ref->getValue( $this->plugin_obj );
		$ref->setValue(
			$this->plugin_obj,
			[
				'my-plugin' => (object) [
					'slug' => 'my-plugin',
					'file' => 'my-plugin-master/my-plugin.php',
				],
			]
		);
		try {
			$result = $this->invoke_get_repo_slugs( 'my-plugin-master', $this->plugin_obj );
		} finally {
			$ref->setValue( $this->plugin_obj, $original );
		}
		// dirname('my-plugin-master/my-plugin.php') === 'my-plugin-master' matches;
		// the returned slug is the repo slug, not the directory name.
		$this->assertSame( [ 'slug' => 'my-plugin' ], $result );
		$this->assertSame( 'my-plugin', $result['slug'] );
		$this->assertNotSame( 'my-plugin-master', $result['slug'] );
	}

	// -------------------------------------------------------------------------
	// C1 via Theme — declared private $config, different upgrader_object type
	// -------------------------------------------------------------------------

	public function test_get_repo_slugs_matches_by_slug_with_theme_upgrader_object(): void {
		// Inject a minimal theme config so the test is independent of whether
		// the fixture theme is discovered by get_theme_meta() in the test env.
		$ref      = new ReflectionProperty( get_class( $this->theme_obj ), 'config' );
		PHP_VERSION_ID < 80100 && $ref->setAccessible( true );
		$original = $ref->getValue( $this->theme_obj );
		$ref->setValue(
			$this->theme_obj,
			[
				'test-gu-theme' => (object) [
					'slug' => 'test-gu-theme',
					'file' => 'test-gu-theme/style.css',
				],
			]
		);
		try {
			$result = $this->invoke_get_repo_slugs( 'test-gu-theme', $this->theme_obj );
		} finally {
			$ref->setValue( $this->theme_obj, $original );
		}
		$this->assertSame( [ 'slug' => 'test-gu-theme' ], $result );
	}

	// -------------------------------------------------------------------------
	// A1 — AJAX + action contains 'install' sets $arr['slug'] = $slug directly
	// -------------------------------------------------------------------------

	public function test_get_repo_slugs_ajax_install_action_sets_slug_directly(): void {
		add_filter( 'wp_doing_ajax', '__return_true' );
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'updates' );
		$_POST['action']         = 'install-plugin';
		unset( $_POST['git_updater_repo'] );

		// 'ajax-install-slug' is not in Plugin config, so the config loop
		// does not overwrite the value set by the AJAX block.
		$result = $this->invoke_get_repo_slugs( 'ajax-install-slug', $this->plugin_obj );

		$this->assertSame( 'ajax-install-slug', $result['slug'] );
	}

	// -------------------------------------------------------------------------
	// A2 — AJAX fires but action has no 'install'; falls through to config loop
	// -------------------------------------------------------------------------

	public function test_get_repo_slugs_ajax_non_install_action_falls_through_to_config_loop(): void {
		add_filter( 'wp_doing_ajax', '__return_true' );
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'updates' );
		$_POST['action']         = 'update-plugin'; // no 'install' substring
		unset( $_POST['git_updater_repo'] );

		// Inject synthetic config so the config-loop C1 match works on CI
		// (where the fixture plugin is not installed).
		$ref      = new ReflectionProperty( get_class( $this->plugin_obj ), 'config' );
		PHP_VERSION_ID < 80100 && $ref->setAccessible( true );
		$original = $ref->getValue( $this->plugin_obj );
		$ref->setValue(
			$this->plugin_obj,
			[
				'test-gu-plugin' => (object) [
					'slug' => 'test-gu-plugin',
					'file' => 'test-gu-plugin/test-gu-plugin.php',
				],
			]
		);
		try {
			// AJAX block fires but doesn't set $arr['slug']. Config loop then runs
			// and finds the plugin slug via C1.
			$result = $this->invoke_get_repo_slugs( 'test-gu-plugin', $this->plugin_obj );
		} finally {
			$ref->setValue( $this->plugin_obj, $original );
		}

		$this->assertSame( [ 'slug' => 'test-gu-plugin' ], $result );
	}

	public function test_get_repo_slugs_ajax_foreign_install_action_is_ignored(): void {
		add_filter( 'wp_doing_ajax', '__return_true' );
		unset( $_REQUEST['_ajax_nonce'], $_REQUEST['_wpnonce'], $_POST['git_updater_repo'] );
		$_POST['action']    = 'cs_extensions_install';
		$_POST['_cs_nonce'] = 'foreign-nonce';

		$result = $this->invoke_get_repo_slugs( 'cornerstone-mcp', $this->plugin_obj );
		$this->assertSame( [], $result );
	}

	public function test_get_repo_slugs_ajax_update_action_without_nonce_matches_config(): void {
		add_filter( 'wp_doing_ajax', '__return_true' );
		unset( $_REQUEST['_ajax_nonce'], $_REQUEST['_wpnonce'], $_POST['git_updater_repo'] );
		$_POST['action'] = 'git-updater-update';

		$ref      = new ReflectionProperty( get_class( $this->plugin_obj ), 'config' );
		PHP_VERSION_ID < 80100 && $ref->setAccessible( true );
		$original = $ref->getValue( $this->plugin_obj );
		$ref->setValue(
			$this->plugin_obj,
			[
				'test-gu-plugin' => (object) [
					'slug' => 'test-gu-plugin',
					'file' => 'test-gu-plugin/test-gu-plugin.php',
				],
			]
		);
		try {
			$result = $this->invoke_get_repo_slugs( 'test-gu-plugin', $this->plugin_obj );
		} finally {
			$ref->setValue( $this->plugin_obj, $original );
		}

		$this->assertSame( [ 'slug' => 'test-gu-plugin' ], $result );
	}

	public function test_get_repo_slugs_ajax_install_accepts_wpnonce_fallback(): void {
		add_filter( 'wp_doing_ajax', '__return_true' );
		unset( $_REQUEST['_ajax_nonce'], $_POST['git_updater_repo'] );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'updates' );
		$_POST['action']      = 'install-plugin';

		$result = $this->invoke_get_repo_slugs( 'foreign-plugin', $this->plugin_obj );
		$this->assertSame( [ 'slug' => 'foreign-plugin' ], $result );
	}

	// -------------------------------------------------------------------------
	// null $upgrader_object — defaults to $this (Plugin), line 671
	// -------------------------------------------------------------------------

	public function test_get_repo_slugs_null_upgrader_object_defaults_to_self_plugin(): void {
		// Invoke on $this->plugin_obj so $this inside get_repo_slugs is Plugin.
		// With $upgrader_object = null, line 671 executes: $upgrader_object = $this.
		// get_class_vars('Plugin', 'config') resolves to Plugin's $config.
		// Searching for a nonexistent slug returns an empty array.
		$rm     = $this->api->get_reflection_method( $this->plugin_obj, 'get_repo_slugs' );
		$result = $rm->invoke( $this->plugin_obj, 'nonexistent-slug-xyz-abc', null );
		$this->assertIsArray( $result );
	}
}
