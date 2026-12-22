<?php
/**
 * Tests for Branch class.
 *
 * Covers 100% line coverage of src/Git_Updater/Branch.php:
 * - __construct()
 * - get_current_branch()
 * - set_rollback_transient()
 * - set_branch_on_switch()
 * - set_branch_on_install()
 * - plugin_branch_switcher()
 * - multisite_branch_switcher()
 * - single_install_switcher()
 * - make_branch_switch_row()
 *
 * @package Git_Updater
 */

use Fragen\Git_Updater\Base;
use Fragen\Git_Updater\Branch;

/**
 * Build a minimal repo stdClass for Branch tests.
 *
 * @param array<string, mixed> $overrides
 * @return stdClass
 */
function branch_make_repo_obj( array $overrides = [] ): stdClass {
	return (object) array_merge(
		[
			'slug'           => 'test-repo',
			'file'           => 'test-repo/test-repo.php',
			'git'            => 'github',
			'type'           => 'plugin',
			'branch'         => 'main',
			'primary_branch' => 'main',
			'owner'          => 'test-owner',
			'uri'            => 'https://github.com/test-owner/test-repo',
			'branches'       => [ 'main' => [], 'develop' => [] ],
			'tags'           => [],
			'release_asset'  => false,
			'newest_tag'     => '0.0.0',
			'enterprise'     => null,
			'enterprise_api' => null,
		],
		$overrides
	);
}

// ---------------------------------------------------------------------------
// Test_Branch_Constructor
// ---------------------------------------------------------------------------

class Test_Branch_Constructor extends GU_Test_Case {

	public function set_up(): void {
		parent::set_up();
		delete_site_option( 'git_updater' );
		new Base();
	}

	public function tear_down(): void {
		delete_site_option( 'git_updater' );
		parent::tear_down();
	}

	public function test_constructor_sets_options_array(): void {
		$branch = new Branch();
		$rp     = new ReflectionProperty( Branch::class, 'options' );
		PHP_VERSION_ID < 80100 && $rp->setAccessible( true );
		$this->assertIsArray( $rp->getValue( null ) );
	}

	public function test_constructor_sets_base_instance(): void {
		$branch = new Branch();
		$rp     = new ReflectionProperty( Branch::class, 'base' );
		PHP_VERSION_ID < 80100 && $rp->setAccessible( true );
		$this->assertInstanceOf( Base::class, $rp->getValue( $branch ) );
	}
}

// ---------------------------------------------------------------------------
// Test_Branch_GetCurrentBranch
// ---------------------------------------------------------------------------

class Test_Branch_GetCurrentBranch extends GU_Test_Case {

	private Branch $branch;
	private string $slug      = 'test-gcb-repo';

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		new Base();
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->install_table();
		$this->branch = new Branch();
	}

	public function tear_down(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( $this->slug );
		parent::tear_down();
	}

	public function test_returns_cached_current_branch(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			$this->slug,
			'current_branch',
			'develop',
			strtotime( '+12 hours' )
		);
		$repo = (object) [ 'slug' => $this->slug, 'branch' => 'main' ];

		$this->assertSame( 'develop', $this->branch->get_current_branch( $repo ) );
	}

	public function test_falls_back_to_repo_branch_on_cache_miss(): void {
		$repo = (object) [ 'slug' => $this->slug, 'branch' => 'main' ];

		$this->assertSame( 'main', $this->branch->get_current_branch( $repo ) );
	}
}

// ---------------------------------------------------------------------------
// Test_Branch_SetRollbackTransient
// ---------------------------------------------------------------------------

class Test_Branch_SetRollbackTransient extends GU_Test_Case {

	private Branch  $branch;
	private stdClass $repo;

	public function set_up(): void {
		parent::set_up();
		new Base();
		$this->branch = new Branch();
		$this->repo   = branch_make_repo_obj();

		add_filter(
			'gu_post_construct_download_link',
			function () {
				return 'https://example.com/test.zip';
			}
		);
	}

	public function tear_down(): void {
		unset( $_GET['rollback'] );
		remove_all_filters( 'gu_post_construct_download_link' );
		parent::tear_down();
	}

	public function test_tag_set_from_get_rollback(): void {
		$_GET['rollback'] = '1.2.3';

		$this->branch->set_rollback_transient( 'plugin', $this->repo );

		$rp = new ReflectionProperty( Branch::class, 'tag' );
		PHP_VERSION_ID < 80100 && $rp->setAccessible( true );
		$this->assertSame( '1.2.3', $rp->getValue( $this->branch ) );
	}

	public function test_tag_is_false_when_no_get_rollback(): void {
		unset( $_GET['rollback'] );

		$this->branch->set_rollback_transient( 'plugin', $this->repo );

		$rp = new ReflectionProperty( Branch::class, 'tag' );
		PHP_VERSION_ID < 80100 && $rp->setAccessible( true );
		$this->assertFalse( $rp->getValue( $this->branch ) );
	}

	public function test_returns_stdclass_for_plugin_type(): void {
		$_GET['rollback'] = 'v1.0.0';

		$result = $this->branch->set_rollback_transient( 'plugin', $this->repo );

		$this->assertInstanceOf( stdClass::class, $result );
		$this->assertSame( 'v1.0.0', $result->new_version );
		$this->assertSame( 'test-repo/test-repo.php', $result->plugin );
		$this->assertSame( 'test-repo', $result->slug );
		$this->assertSame( 'https://example.com/test.zip', $result->package );
	}

	public function test_returns_array_for_theme_type(): void {
		$_GET['rollback'] = 'v1.0.0';
		$repo             = branch_make_repo_obj( [ 'type' => 'theme' ] );

		$result = $this->branch->set_rollback_transient( 'theme', $repo );

		$this->assertIsArray( $result );
		$this->assertSame( 'v1.0.0', $result['new_version'] );
		$this->assertSame( 'test-repo', $result['theme'] );
		$this->assertSame( 'https://example.com/test.zip', $result['package'] );
	}
}

// ---------------------------------------------------------------------------
// Test_Branch_SetRollbackTransient_Branch_Refresh
// ---------------------------------------------------------------------------

class Test_Branch_SetRollbackTransient_Branch_Refresh extends GU_Test_Case {

	private Branch $branch;
	private string $slug = 'test-branch-refresh-repo';

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		new Base();
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->install_table();
		Branch::reset_refreshed_branches();
		$this->branch = new Branch();

		add_filter(
			'pre_http_request',
			static fn() => new WP_Error( 'http_request_failed', 'stubbed off' )
		);
		add_filter(
			'gu_post_construct_download_link',
			static fn() => 'https://example.com/test.zip'
		);
	}

	public function tear_down(): void {
		unset( $_GET['rollback'] );
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'gu_post_construct_download_link' );
		remove_all_actions( 'get_remote_repo_meta' );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( $this->slug );
		Branch::reset_refreshed_branches();
		parent::tear_down();
	}

	private function make_repo(): stdClass {
		return branch_make_repo_obj( [ 'slug' => $this->slug ] );
	}

	private function seed_cache(): void {
		$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
		$table->add_entry( $this->slug, 'tags', [ '1.0.0' ], strtotime( '+12 hours' ) );
		$table->add_entry( $this->slug, 'newest_tag', '1.0.0' );
	}

	public function test_branch_rollback_refreshes_repo_cache(): void {
		$this->seed_cache();
		$_GET['rollback'] = 'main';

		$this->branch->set_rollback_transient( 'plugin', $this->make_repo() );

		$this->assertNull(
			\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_repo( $this->slug, 'tags' )
		);
	}

	public function test_tag_rollback_does_not_refresh_repo_cache(): void {
		$this->seed_cache();
		$_GET['rollback'] = '1.0.0';

		$this->branch->set_rollback_transient( 'plugin', $this->make_repo() );

		$this->assertSame(
			[ '1.0.0' ],
			\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_repo( $this->slug, 'tags' )
		);
	}

	public function test_branch_refresh_runs_once_per_request(): void {
		$this->seed_cache();
		$_GET['rollback'] = 'main';
		$count            = 0;
		add_action(
			'get_remote_repo_meta',
			function () use ( &$count ) {
				++$count;
			},
			10,
			2
		);
		$repo = $this->make_repo();

		$this->branch->set_rollback_transient( 'plugin', $repo );
		$this->branch->set_rollback_transient( 'plugin', $repo );

		$this->assertSame( 1, $count );
	}
}

// ---------------------------------------------------------------------------
// Test_Branch_SetBranchOnSwitch
// ---------------------------------------------------------------------------

class Test_Branch_SetBranchOnSwitch extends GU_Test_Case {

	private Branch $branch;
	private string $slug      = 'test-sbos-repo';

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		new Base();
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->install_table();
		$this->branch = new Branch();
		delete_site_option( 'git_updater' );
	}

	public function tear_down(): void {
		unset( $_GET['rollback'], $_GET['action'] );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( $this->slug );
		delete_site_option( 'git_updater' );
		parent::tear_down();
	}

	public function test_exits_early_when_no_rollback_param(): void {
		unset( $_GET['rollback'] );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry( $this->slug, 'branches', [ 'main' => [] ], strtotime( '+12 hours' ) );

		$this->branch->set_branch_on_switch( $this->slug );

		$cache = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_entry( $this->slug, 'current_branch' );
		$this->assertNull( $cache );
	}

	public function test_sets_primary_branch_when_rollback_in_tags(): void {
		$_GET['rollback'] = 'v1.0.0';
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry( $this->slug, 'tags', [ 'v1.0.0', 'v0.9.0' ], strtotime( '+12 hours' ) );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry( $this->slug, 'repo_headers', [ 'PrimaryBranch' => 'main' ] );

		$this->branch->set_branch_on_switch( $this->slug );

		$cache = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_entry( $this->slug, 'current_branch' );
		$this->assertSame( 'main', $cache );
	}

	public function test_falls_back_to_master_when_no_primary_branch_key_in_cache(): void {
		$_GET['rollback'] = 'v1.0.0';
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry( $this->slug, 'tags', [ 'v1.0.0' ], strtotime( '+12 hours' ) );

		$this->branch->set_branch_on_switch( $this->slug );

		$cache = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_entry( $this->slug, 'current_branch' );
		$this->assertSame( 'master', $cache );
	}

	public function test_sets_branch_from_branches_cache(): void {
		$_GET['rollback'] = 'develop';
		$_GET['action']   = 'upgrade-plugin';
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry( $this->slug, 'tags', [ 'v1.0.0' ], strtotime( '+12 hours' ) );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry( $this->slug, 'branches', [ 'develop' => [], 'main' => [] ] );

		$this->branch->set_branch_on_switch( $this->slug );

		$cache = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_entry( $this->slug, 'current_branch' );
		$this->assertSame( 'develop', $cache );
	}

	public function test_defaults_to_master_when_branch_not_in_cache_branches(): void {
		$_GET['rollback'] = 'nonexistent';
		$_GET['action']   = 'upgrade-plugin';
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry( $this->slug, 'tags', [], strtotime( '+12 hours' ) );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry( $this->slug, 'branches', [ 'main' => [] ] );

		$this->branch->set_branch_on_switch( $this->slug );

		$cache = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_entry( $this->slug, 'current_branch' );
		$this->assertSame( 'master', $cache );
	}

	public function test_does_not_update_when_neither_branch_condition_matches(): void {
		$_GET['rollback'] = 'v1.0.0';
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry( $this->slug, 'tags', [ 'other-tag' ], strtotime( '+12 hours' ) );
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry( $this->slug, 'branches', [ 'main' => [] ] );

		$this->branch->set_branch_on_switch( $this->slug );

		$cache = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_entry( $this->slug, 'current_branch' );
		$this->assertNull( $cache );
	}
}

// ---------------------------------------------------------------------------
// Test_Branch_SetBranchOnInstall
// ---------------------------------------------------------------------------

class Test_Branch_SetBranchOnInstall extends GU_Test_Case {

	private Branch $branch;
	private string $slug      = 'test-sboi-repo';

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		new Base();
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->install_table();
		$this->branch = new Branch();
		delete_site_option( 'git_updater' );
		$this->set_branch_options( [] );
	}

	public function tear_down(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( $this->slug );
		delete_site_option( 'git_updater' );
		parent::tear_down();
	}

	public function test_sets_cache_entry(): void {
		$install = [
			'repo'                => $this->slug,
			'git_updater_branch'  => 'develop',
		];

		$this->branch->set_branch_on_install( $install );

		$cache = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_entry( $this->slug, 'current_branch' );
		$this->assertSame( 'develop', $cache );
	}

	public function test_updates_current_branch_option(): void {
		$install = [
			'repo'               => $this->slug,
			'git_updater_branch' => 'develop',
		];

		$this->branch->set_branch_on_install( $install );

		$branch = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_entry( $this->slug, 'current_branch' );
		$this->assertSame( 'develop', $branch );
	}

	public function test_merges_install_options_when_array(): void {
		$install = [
			'repo'               => $this->slug,
			'git_updater_branch' => 'main',
			'options'            => [ 'extra_key' => 'extra_value' ],
		];

		$this->branch->set_branch_on_install( $install );

		$opts = $this->get_branch_options();
		$this->assertSame( 'extra_value', $opts['extra_key'] );
		$this->assertSame( 'main', \Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->get_entry( $this->slug, 'current_branch' ) );
	}
}

// ---------------------------------------------------------------------------
// Test_Branch_PluginBranchSwitcher
// ---------------------------------------------------------------------------

class Test_Branch_PluginBranchSwitcher extends GU_Test_Case {

	private Branch $branch;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WP_List_Table' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		}
		if ( ! class_exists( 'WP_Plugins_List_Table' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-plugins-list-table.php';
		}
		if ( ! function_exists( '_get_list_table' ) ) {
			require_once ABSPATH . 'wp-admin/includes/template.php';
		}
		new Base();
		$this->branch = new Branch();
	}

	public function tear_down(): void {
		remove_all_filters( 'gu_number_rollbacks' );
		remove_all_filters( 'gu_no_release_asset_branches' );
		parent::tear_down();
	}

	public function test_returns_false_when_branch_switch_disabled(): void {
		$this->set_branch_options( [ 'branch_switch' => '' ] );

		$result = $this->branch->plugin_branch_switcher( 'any-plugin/any-plugin.php' );

		$this->assertFalse( $result );
	}

	public function test_outputs_html_and_returns_true(): void {
		if ( ! function_exists( '_get_list_table' ) ) {
			$this->markTestSkipped( '_get_list_table() not available outside admin context.' );
		}

		$this->set_branch_options( [ 'branch_switch' => '1' ] );

		$repo_obj = branch_make_repo_obj(
			[
				'git'            => 'bitbucket',
				'type'           => 'plugin',
				'branches'       => [ 'main' => [] ],
				'release_asset'  => false,
			]
		);

		$this->set_plugin_config( [ 'test-repo' => $repo_obj ] );

		ob_start();
		$result = $this->branch->plugin_branch_switcher( 'test-repo/test-repo.php' );
		$output = ob_get_clean();

		$this->assertTrue( $result );
		$this->assertStringContainsString( 'test-repo-id', $output );
	}
}

// ---------------------------------------------------------------------------
// Test_Branch_MultiSiteBranchSwitcher
// ---------------------------------------------------------------------------

class Test_Branch_MultiSiteBranchSwitcher extends GU_Test_Case {

	private Branch $branch;

	public function set_up(): void {
		parent::set_up();
		if ( ! class_exists( 'WP_List_Table' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		}
		if ( ! class_exists( 'WP_Plugins_List_Table' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-plugins-list-table.php';
		}
		if ( ! function_exists( '_get_list_table' ) ) {
			require_once ABSPATH . 'wp-admin/includes/template.php';
		}
		new Base();
		$this->branch = new Branch();
	}

	public function tear_down(): void {
		remove_all_filters( 'gu_number_rollbacks' );
		remove_all_filters( 'gu_no_release_asset_branches' );
		parent::tear_down();
	}

	public function test_returns_false_when_branch_switch_disabled(): void {
		$this->set_branch_options( [ 'branch_switch' => '' ] );

		$result = $this->branch->multisite_branch_switcher( 'test-theme' );

		$this->assertFalse( $result );
	}

	public function test_outputs_html_and_returns_true(): void {
		if ( ! function_exists( '_get_list_table' ) ) {
			$this->markTestSkipped( '_get_list_table() not available outside admin context.' );
		}

		$this->set_branch_options( [ 'branch_switch' => '1' ] );

		$repo_obj = branch_make_repo_obj(
			[
				'slug'           => 'test-theme',
				'git'            => 'bitbucket',
				'type'           => 'theme',
				'branches'       => [ 'main' => [] ],
				'release_asset'  => false,
			]
		);

		$this->set_theme_config( [ 'test-theme' => $repo_obj ] );

		ob_start();
		$result = $this->branch->multisite_branch_switcher( 'test-theme' );
		$output = ob_get_clean();

		$this->assertTrue( $result );
		$this->assertStringContainsString( 'test-theme-id', $output );
	}
}

// ---------------------------------------------------------------------------
// Test_Branch_SingleInstallSwitcher
// ---------------------------------------------------------------------------

class Test_Branch_SingleInstallSwitcher extends GU_Test_Case {

	private Branch $branch;

	public function set_up(): void {
		parent::set_up();
		new Base();
		$this->branch = new Branch();
	}

	public function tear_down(): void {
		remove_all_filters( 'gu_number_rollbacks' );
		parent::tear_down();
	}

	private function make_theme( array $overrides = [] ): stdClass {
		return (object) array_merge(
			[
				'slug'           => 'test-theme',
				'branch'         => 'main',
				'primary_branch' => 'main',
				'branches'       => [ 'main' => [], 'develop' => [] ],
				'tags'           => [],
				'release_asset'  => false,
			],
			$overrides
		);
	}

	public function test_returns_empty_string_when_branch_switch_not_1(): void {
		$this->set_branch_options( [ 'branch_switch' => '0' ] );

		$result = $this->branch->single_install_switcher( $this->make_theme() );

		$this->assertSame( '', $result );
	}

	public function test_renders_current_branch_info(): void {
		$this->set_branch_options( [ 'branch_switch' => '1' ] );

		$result = $this->branch->single_install_switcher( $this->make_theme( [ 'branch' => 'main', 'tags' => [] ] ) );

		$this->assertStringContainsString( 'main', $result );
		$this->assertStringContainsString( 'Choose a Version', $result );
	}

	public function test_renders_branch_options(): void {
		$this->set_branch_options( [ 'branch_switch' => '1' ] );
		$theme = $this->make_theme(
			[
				'branches'      => [ 'main' => [], 'develop' => [] ],
				'tags'          => [],
				'release_asset' => false,
			]
		);

		$result = $this->branch->single_install_switcher( $theme );

		$this->assertStringContainsString( '<option>develop</option>', $result );
	}

	public function test_rollback_href_encodes_selected_value(): void {
		$this->set_branch_options( [ 'branch_switch' => '1' ] );
		$theme = $this->make_theme(
			[
				'branches' => [ 'main' => [], 'develop' => [] ],
				'tags'     => [],
			]
		);

		$result = $this->branch->single_install_switcher( $theme );

		// The onchange handler must encode the selected branch/tag before
		// appending it to the rollback URL so a crafted remote branch name
		// cannot inject into the href.
		$this->assertStringContainsString( "encodeURIComponent(jQuery(this).val())", $result );
	}

	public function test_unsets_primary_branch_for_release_asset(): void {
		$this->set_branch_options( [ 'branch_switch' => '1' ] );
		$theme = $this->make_theme(
			[
				'release_asset'  => true,
				'primary_branch' => 'main',
				'branches'       => [ 'main' => [], 'develop' => [] ],
				'tags'           => [],
			]
		);

		$result = $this->branch->single_install_switcher( $theme );

		$this->assertStringContainsString( '<option>develop</option>', $result );
		$this->assertStringNotContainsString( '<option>main</option>', $result );
	}

	public function test_shows_one_tag_when_num_rollbacks_zero(): void {
		$this->set_branch_options( [ 'branch_switch' => '1' ] );
		$theme = $this->make_theme(
			[
				'branches' => [],
				'tags'     => [ '2.0.0' => [], '1.0.0' => [] ],
			]
		);

		$result = $this->branch->single_install_switcher( $theme );

		$this->assertStringContainsString( '<option>2.0.0</option>', $result );
		$this->assertStringNotContainsString( '<option>1.0.0</option>', $result );
	}

	public function test_shows_multiple_tags_when_num_rollbacks_filter_set(): void {
		$this->set_branch_options( [ 'branch_switch' => '1' ] );
		add_filter( 'gu_number_rollbacks', fn() => 2 );
		$theme = $this->make_theme(
			[
				'branches' => [],
				'tags'     => [ '3.0.0' => [], '2.0.0' => [], '1.0.0' => [] ],
			]
		);

		$result = $this->branch->single_install_switcher( $theme );

		$this->assertStringContainsString( '<option>3.0.0</option>', $result );
		$this->assertStringContainsString( '<option>2.0.0</option>', $result );
		$this->assertStringNotContainsString( '<option>1.0.0</option>', $result );
	}

	public function test_shows_no_tags_message_when_tags_empty(): void {
		$this->set_branch_options( [ 'branch_switch' => '1' ] );
		$theme = $this->make_theme( [ 'branches' => [ 'main' => [] ], 'tags' => [] ] );

		$result = $this->branch->single_install_switcher( $theme );

		$this->assertStringContainsString( 'No previous tags to rollback to.', $result );
	}
}

// ---------------------------------------------------------------------------
// Test_Branch_MakeBranchSwitchRow
// ---------------------------------------------------------------------------

class Test_Branch_MakeBranchSwitchRow extends GU_Test_Case {

	private Branch $branch;

	public function set_up(): void {
		parent::set_up();
		new Base();
		$this->branch = new Branch();
		$this->set_branch_options( [ 'branch_switch' => '1' ] );
	}

	public function tear_down(): void {
		remove_all_filters( 'gu_number_rollbacks' );
		remove_all_filters( 'gu_no_release_asset_branches' );
		remove_all_filters( 'gu_release_asset_rollback' );
		parent::tear_down();
	}

	private function make_data( array $overrides = [] ): array {
		return array_merge(
			[
				'slug'              => 'test-repo',
				'nonced_update_url' => 'https://example.com/update?nonce=abc',
				'id'                => 'test-repo-id',
				'branch'            => 'main',
				'branches'          => [ 'main' => [], 'develop' => [] ],
				'release_asset'     => false,
				'primary_branch'    => 'main',
			],
			$overrides
		);
	}

	private function make_config( array $obj_overrides = [] ): array {
		return [
			'test-repo' => (object) array_merge(
				[
					'slug' => 'test-repo',
					'file' => 'test-repo/test-repo.php',
					'type' => 'plugin',
					'tags' => [],
				],
				$obj_overrides
			),
		];
	}

	private function get_row_output( array $data, array $config ): string {
		ob_start();
		$this->branch->make_branch_switch_row( $data, $config );
		return ob_get_clean();
	}

	public function test_plugin_type_outputs_data_plugin_attr(): void {
		$output = $this->get_row_output( $this->make_data(), $this->make_config( [ 'type' => 'plugin' ] ) );

		$this->assertStringContainsString( 'data-plugin', $output );
	}

	public function test_theme_type_outputs_data_slug_attr(): void {
		$config = $this->make_config( [ 'type' => 'theme', 'slug' => 'test-repo' ] );
		$output = $this->get_row_output( $this->make_data(), $config );

		$this->assertStringContainsString( 'data-slug', $output );
	}

	public function test_outputs_script_tag_with_jquery(): void {
		$output = $this->get_row_output( $this->make_data(), $this->make_config() );

		$this->assertStringContainsString( '<script>', $output );
		$this->assertStringContainsString( 'jQuery', $output );
	}

	public function test_renders_branch_links_when_branches_not_null(): void {
		$data   = $this->make_data( [ 'branches' => [ 'main' => [], 'develop' => [] ], 'release_asset' => false ] );
		$output = $this->get_row_output( $data, $this->make_config() );

		$this->assertStringContainsString( 'rollback=main', $output );
		$this->assertStringContainsString( 'rollback=develop', $output );
	}

	public function test_null_branches_skips_branch_links(): void {
		$data   = $this->make_data( [ 'branches' => null ] );
		$output = $this->get_row_output( $data, $this->make_config() );

		$this->assertStringNotContainsString( '&rollback=', $output );
	}

	public function test_release_asset_removes_primary_branch_from_list(): void {
		$data = $this->make_data(
			[
				'release_asset'  => true,
				'primary_branch' => 'main',
				'branches'       => [ 'main' => [], 'develop' => [] ],
			]
		);
		$output = $this->get_row_output( $data, $this->make_config() );

		$this->assertStringContainsString( 'rollback=develop', $output );
		$this->assertStringNotContainsString( 'rollback=main', $output );
	}

	public function test_no_release_asset_branches_filter_empties_all_branches(): void {
		add_filter( 'gu_no_release_asset_branches', '__return_true' );
		$data = $this->make_data(
			[
				'release_asset' => true,
				'branches'      => [ 'main' => [], 'develop' => [] ],
			]
		);
		$output = $this->get_row_output( $data, $this->make_config() );

		$this->assertStringNotContainsString( '&rollback=', $output );
	}

	public function test_shows_no_tags_message_when_rollback_empty(): void {
		$data   = $this->make_data( [ 'branches' => null ] );
		$output = $this->get_row_output( $data, $this->make_config( [ 'tags' => [] ] ) );

		$this->assertStringContainsString( 'No previous tags to rollback to.', $output );
	}

	public function test_shows_one_tag_when_num_rollbacks_zero(): void {
		$config = $this->make_config( [ 'tags' => [ '2.0.0' => 'url', '1.0.0' => 'url' ] ] );
		$data   = $this->make_data( [ 'branches' => null ] );
		$output = $this->get_row_output( $data, $config );

		$this->assertStringContainsString( 'rollback=2.0.0', $output );
		$this->assertStringNotContainsString( 'rollback=1.0.0', $output );
	}

	public function test_shows_n_tags_when_num_rollbacks_filter_set(): void {
		add_filter( 'gu_number_rollbacks', fn() => 2 );
		$config = $this->make_config( [ 'tags' => [ '3.0.0' => 'url', '2.0.0' => 'url', '1.0.0' => 'url' ] ] );
		$data   = $this->make_data( [ 'branches' => null ] );
		$output = $this->get_row_output( $data, $config );

		$this->assertStringContainsString( 'rollback=3.0.0', $output );
		$this->assertStringContainsString( 'rollback=2.0.0', $output );
		$this->assertStringNotContainsString( 'rollback=1.0.0', $output );
	}

	public function test_release_asset_rollback_filter_applied(): void {
		add_filter( 'gu_release_asset_rollback', fn( $r, $f ) => [ 'custom-tag' ], 10, 2 );
		$config = $this->make_config( [ 'tags' => [ '2.0.0' => 'url' ] ] );
		$data   = $this->make_data( [ 'release_asset' => true, 'branches' => null ] );
		$output = $this->get_row_output( $data, $config );

		$this->assertStringContainsString( 'rollback=custom-tag', $output );
	}
}

// ---------------------------------------------------------------------------
// Test_Branch (from test-zipfile-branch-additions.php)
// ---------------------------------------------------------------------------

class Test_Branch_Current_Branch extends GU_Test_Case {

	private Branch $branch;
	private string $slug      = 'test-plugin';

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		new Base();
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->install_table();
		$this->branch = new Branch();
	}

	public function tear_down(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo( $this->slug );
		parent::tear_down();
	}

	private function make_repo( string $branch = 'master' ): stdClass {
		$repo         = new stdClass();
		$repo->slug   = $this->slug;
		$repo->branch = $branch;
		return $repo;
	}

	public function test_get_current_branch_returns_repo_branch_when_cache_empty(): void {
		$result = $this->branch->get_current_branch( $this->make_repo( 'master' ) );
		$this->assertSame( 'master', $result );
	}

	public function test_get_current_branch_returns_cached_branch_when_set(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			$this->slug,
			'current_branch',
			'develop',
			strtotime( '+12 hours' )
		);

		$result = $this->branch->get_current_branch( $this->make_repo( 'master' ) );

		$this->assertSame( 'develop', $result );
	}

	public function test_get_current_branch_falls_back_to_repo_branch_when_cache_has_no_current_branch(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			$this->slug,
			'repo_headers',
			'value',
			strtotime( '+12 hours' )
		);

		$result = $this->branch->get_current_branch( $this->make_repo( 'feature' ) );

		$this->assertSame( 'feature', $result );
	}

	public function test_get_current_branch_falls_back_when_cached_current_branch_is_empty_string(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			$this->slug,
			'current_branch',
			'',
			strtotime( '+12 hours' )
		);

		$result = $this->branch->get_current_branch( $this->make_repo( 'main' ) );

		$this->assertSame( 'main', $result );
	}

	public function test_get_current_branch_falls_back_to_cached_primary_branch(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			$this->slug,
			'primary_branch',
			'develop',
			strtotime( '+12 hours' )
		);

		$result = $this->branch->get_current_branch( $this->make_repo( 'master' ) );

		$this->assertSame( 'develop', $result );
	}

	public function test_get_current_branch_prefers_cached_current_branch_over_primary(): void {
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			$this->slug,
			'current_branch',
			'feature-x',
			strtotime( '+12 hours' )
		);
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->add_entry(
			$this->slug,
			'primary_branch',
			'develop',
			strtotime( '+12 hours' )
		);

		$result = $this->branch->get_current_branch( $this->make_repo( 'master' ) );

		$this->assertSame( 'feature-x', $result );
	}
}
