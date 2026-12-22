<?php
/**
 * Git Updater
 *
 * @author   Andy Fragen
 * @license  GPL-3.0-or-later
 * @link     https://github.com/afragen/git-updater
 * @package  git-updater
 *
 * @phpcs:disable Squiz.Commenting.InlineComment.InvalidEndChar
 */

namespace Fragen\Git_Updater\API;

use Fragen\Singleton;
use WP_Error;
use stdClass;

/*
 * Exit if called directly.
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class GitHub_API
 *
 * Get remote data from a GitHub repo.
 *
 * @author  Andy Fragen
 */
class GitHub_API extends API implements API_Interface {
	/**
	 * Constructor.
	 *
	 * @param stdClass $type plugin|theme.
	 */
	public function __construct( $type = null ) {
		parent::__construct();
		$this->type = $type;
		$this->settings_hook( $this );
		$this->add_settings_subtab();
		$this->add_install_fields( $this );
	}

	/**
	 * Read the remote file and parse headers.
	 *
	 * @param string $file Filename.
	 *
	 * @return bool
	 */
	public function get_remote_info( $file ) {
		return $this->get_remote_api_info( 'github', "/repos/:owner/:repo/contents/{$file}" );
	}

	/**
	 * Get remote info for tags.
	 *
	 * @return bool|null
	 */
	public function get_remote_tag() {
		return $this->get_remote_api_tag( 'github', '/repos/:owner/:repo/tags' );
	}

	/**
	 * Read the remote CHANGES.md file.
	 *
	 * @param string $changes The changelog filename - deprecated.
	 *
	 * @return bool|null
	 */
	public function get_remote_changes( $changes ) {
		return $this->get_remote_api_changes( 'github', $changes, '/repos/:owner/:repo/contents/:changelog' );
	}

	/**
	 * Read and parse remote readme.txt.
	 *
	 * @return bool|null
	 */
	public function get_remote_readme() {
		return $this->get_remote_api_readme( 'github', '/repos/:owner/:repo/contents/:readme' );
	}

	/**
	 * Read the repository meta from API.
	 *
	 * @return bool|null
	 */
	public function get_repo_meta() {
		return $this->get_remote_api_repo_meta( 'github', '/repos/:owner/:repo' );
	}

	/**
	 * Create array of branches and download links as array.
	 *
	 * @return bool|null
	 */
	public function get_remote_branches() {
		return $this->get_remote_api_branches( 'github', '/repos/:owner/:repo/branches' );
	}

	/**
	 * Return the latest GitHub release asset URL.
	 *
	 * @return string|bool|void
	 */
	public function get_release_asset() {
		// return $this->get_api_release_asset( 'github', '/repos/:owner/:repo/releases/latest' );
	} // @codeCoverageIgnore

	/**
	 * Return array of release assets.
	 *
	 * @return array<string, mixed>
	 */
	public function get_release_assets() {
		return $this->get_api_release_assets( 'github', '/repos/:owner/:repo/releases' );
	}

	/**
	 * Return list of repository assets.
	 *
	 * @return bool|null
	 */
	public function get_repo_assets() {
		return $this->get_remote_api_assets( 'github', '/repos/:owner/:repo/contents/:path' );
	}

	/**
	 * Return list of files at repo root.
	 *
	 * @return bool|null
	 */
	public function get_repo_contents() {
		return $this->get_remote_api_contents( 'github', '/repos/:owner/:repo/contents' );
	}

	/**
	 * Construct $this->type->download_link using Repository Contents API.
	 *
	 * @url http://developer.github.com/v3/repos/contents/#get-archive-link
	 *
	 * @param boolean $branch_switch for direct branch changing.
	 *
	 * @return string $endpoint
	 */
	public function construct_download_link( $branch_switch = false ) {
		self::$method       = 'download_link';
		$download_link_base = $this->get_api_url( '/repos/:owner/:repo/zipball/', true );
		$endpoint           = '';

		/*
		 * Read tag data from the repo cache so non-fetch callers (rollback,
		 * branch switch, REST update, branch listings) resolve the correct
		 * endpoint even when $this->type has not been hydrated by a fetch.
		 */
		$cache      = $this->get_repo_cache( $this->type->slug, false, [ 'tags', 'newest_tag' ] ) ?: [];
		$tags       = $this->type->tags ?? [];
		$newest_tag = $this->type->newest_tag ?? '0.0.0';
		if ( is_array( $cache['tags'] ?? null ) && ! empty( $cache['tags'] ) ) {
			$tags = $cache['tags'];
		}
		if ( ! empty( $cache['newest_tag'] ) ) {
			$newest_tag = (string) $cache['newest_tag'];
		} elseif ( is_array( $cache['tags'] ?? null ) && ! empty( $cache['tags'] ) ) {
			// Missing newest_tag entry: derive newest from the cached tag list
			// (a flat list of names; sort_tags() semantics).
			$sorted = $cache['tags'];
			usort( $sorted, fn ( $a, $b ) => version_compare( trim( $b, 'v' ), trim( $a, 'v' ) ) );
			$newest_tag = (string) reset( $sorted );
		}

		$target = false !== $branch_switch ? $branch_switch : $this->type->branch;

		// Release asset.
		if ( $this->use_release_asset( $branch_switch ) ) {
			$release_asset = $this->resolve_release_asset( $branch_switch );
			if ( $release_asset ) {
				// Only cache the primary/latest release asset; tag-specific assets
				// must not pollute the release_asset_download cache.
				if ( ! $this->is_tag_target( (string) $target ) ) {
					$this->set_repo_cache( 'release_asset_download', $release_asset );
				}
				return $release_asset;
			}

			/*
			 * A ReleaseAsset header implies a build step the plain branch/tag
			 * source does not include. If the primary branch has no release asset,
			 * return an empty download link so the update fails rather than
			 * installing unbuilt, incorrect source. Tag targets that don't match
			 * the newest release asset version fall through to their zipball.
			 */
			if ( $this->type->primary_branch === $target ) {
				return '';
			}
		}

		/*
		 * An explicit branch_switch (branch switch, rollback, REST update) always
		 * targets the requested ref so it downloads the branch head/newest code,
		 * even when the ref is the primary branch. Only the default update path
		 * resolves a primary branch to the newest tag.
		 */
		if ( false !== $branch_switch ) {
			$endpoint .= $target;
		} elseif ( $this->type->primary_branch !== $target || empty( $tags ) ) {
			$endpoint .= $target;
		} else {
			$endpoint .= $newest_tag;
		}

		$download_link = $download_link_base . $endpoint;
		$download_link = apply_filters( 'gu_post_construct_download_link', $download_link, $this->type, $branch_switch );

		return $download_link;
	}

	/**
	 * Resolve the release asset URL for a given target.
	 *
	 * @param bool|string $branch_switch Branch or tag to switch to, or false.
	 *
	 * @return string|bool Release asset URL, or false if none.
	 */
	private function resolve_release_asset( $branch_switch = false ) {
		$target = false !== $branch_switch ? $branch_switch : $this->type->branch;

		// Primary branch: use latest release asset.
		if ( $target === $this->type->primary_branch ) {
			return $this->get_latest_release_asset();
		}

		// Tag target: only use release asset if tag matches newest release asset version.
		if ( is_string( $target ) && $this->is_tag_target( $target ) ) {
			$newest_version = $this->get_newest_release_asset_version();
			if ( $target === $newest_version ) {
				// Use cached data, no API call.
				return $this->get_release_asset_url_for_version( $target );
			}
			// Tag doesn't match newest release asset, fall through to zipball.
			return '';
		}

		// Branch target: never use release asset.
		return '';
	}

	/**
	 * Check whether a string target is a tag (not a branch).
	 *
	 * @param string $target Target branch or tag.
	 *
	 * @return bool
	 */
	private function is_tag_target( string $target ): bool {
		return ! array_key_exists( $target, (array) ( $this->type->branches ?? [] ) );
	}

	/**
	 * Fetch the latest release asset URL, applying the dev-release-asset filter.
	 *
	 * @return string|bool Release asset URL, or false if none.
	 */
	private function get_latest_release_asset() {
		$release_assets = $this->get_release_assets();
		if ( ! $release_assets ) {
			return '';
		}
		$release_assets['assets'] = $release_assets['assets'] ?? [];
		$release_asset            = reset( $release_assets['assets'] );

		/*
		 * Check if dev release asset is newer than latest release asset.
		 *
		 * @param bool
		 * @param $this->type Repo type object.
		 */
		if ( apply_filters( 'gu_dev_release_asset', false, $this->type ) ) {
			$current_asset_version     = array_key_first( $release_assets['assets'] ) ?? '';
			$current_dev_asset_version = array_key_first( $release_assets['dev_assets'] ?? [] ) ?? '';
			if ( version_compare( $current_asset_version, $current_dev_asset_version, '<' ) ) {
				$release_asset = reset( $release_assets['dev_assets'] );
			}
		}

		return $release_asset;
	}

	/**
	 * Create GitHub API endpoints.
	 *
	 * @param GitHub_API|API $git Git host specific API object.
	 * @param string         $endpoint Endpoint.
	 *
	 * @return string $endpoint
	 */
	public function add_endpoints( $git, $endpoint ) {
		switch ( $git::$method ) {
			case 'file':
			case 'readme':
			case 'assets':
			case 'changes':
				$endpoint = add_query_arg( 'ref', $git->type->branch, $endpoint );
				break;
			case 'meta':
			case 'tags':
			case 'download_link':
			case 'release_asset':
			case 'translation':
				break;
			case 'branches':
				$endpoint = add_query_arg( 'per_page', '100', $endpoint );
				break;
			default:
				break;
		}

		/*
		 * If GitHub Enterprise return this endpoint.
		 */
		if ( ! empty( $git->type->enterprise_api ) ) {
			return $git->type->enterprise_api . $endpoint;
		}

		return $endpoint;
	}

	/**
	 * Parse API response call and return only array of tag numbers.
	 *
	 * @param stdClass|array<string, mixed> $response Response from API call.
	 *
	 * @return stdClass|list<string>
	 */
	public function parse_tag_response( $response ) {
		if ( $this->validate_response( $response ) ) {
			return $response;
		}

		$arr = [];
		array_map(
			function ( $e ) use ( &$arr ) {
				$arr[] = $e->name;

				return $arr;
			},
			(array) $response
		);

		return $arr;
	}

	/**
	 * Parse API response and return array of meta variables.
	 *
	 * @param stdClass|array<string, mixed> $response Response from API call.
	 *
	 * @return array<string, mixed>
	 */
	public function parse_meta_response( $response ) {
		if ( $this->validate_response( $response ) ) {
			return $response;
		}
		$arr      = [];
		$response = [ $response ];

		array_walk(
			$response,
			function ( $e ) use ( &$arr ) {
				$arr['private']      = property_exists( $e, 'private' ) ? (bool) $e->private : null;
				$arr['last_updated'] = $e->pushed_at ?? '';
				$arr['added']        = $e->created_at ?? '';
				$arr['watchers']     = $e->watchers ?? 0;
				$arr['forks']        = $e->forks ?? 0;
				$arr['open_issues']  = $e->open_issues ?? 0;
			}
		);

		return $arr;
	}

	/**
	 * Parse API response and return array with changelog in base64.
	 *
	 * @param stdClass|array<string, mixed> $response Response from API call.
	 *
	 * @return array<string, string>
	 */
	public function parse_changelog_response( $response ) {
		if ( $this->validate_response( $response ) ) {
			return $response;
		}
		$arr      = [];
		$response = [ $response ];

		array_walk(
			$response,
			function ( $e ) use ( &$arr ) {
				$arr['changes'] = $e->content;
			}
		);

		return $arr;
	}

	/**
	 * Parse API response and return array of branch data.
	 *
	 * @param array<int, stdClass>|stdClass $response API response.
	 *
	 * @return array<string, array<string, string>>
	 */
	public function parse_branch_response( $response ) {
		if ( $this->validate_response( $response ) ) {
			return [];
		}

		/*
		 * Seed type->branches before the loop so construct_download_link()
		 * classifies branches versus tags during the per-branch download link
		 * resolution. populate_api_data() fills the repo object later; without
		 * this, every branch target is treated as a tag and release-asset repos
		 * re-resolve /releases for each branch.
		 */
		$this->type->branches = [];
		foreach ( (array) $response as $branch ) {
			$this->type->branches[ $branch->name ] = [];
		}

		$branches = [];
		foreach ( (array) $response as $branch ) {
			$branches[ $branch->name ]['download']    = $this->construct_download_link( $branch->name );
			$branches[ $branch->name ]['commit_hash'] = $branch->commit->sha;
			$branches[ $branch->name ]['commit_api']  = $branch->commit->url;
		}

		return $branches;
	}

	/**
	 * Parse release asset API response.
	 *
	 * @param stdClass $response API response.
	 *
	 * @return void
	 */
	public function parse_release_asset_response( $response ) {
		if ( $this->validate_response( $response ) ) {
			return;
		}
		if ( property_exists( $response, 'url' ) ) {
			$this->set_repo_cache( 'release_asset_download', $response->url );
		}
	}

	/**
	 * Parse tags and create download links.
	 *
	 * @param stdClass|array<string, mixed> $response  Response from API call.
	 * @param array<string, mixed>          $repo_type Array of repo data.
	 *
	 * @return array<string, string>
	 */
	protected function parse_tags( $response, $repo_type ) {
		$tags          = [];
		$download_base = implode(
			'/',
			[
				$repo_type['base_uri'],
				'repos',
				$this->type->owner,
				$this->type->slug,
				'zipball/',
			]
		);

		foreach ( (array) $response as $tag ) {
			// Ignore leading 'v' and skip anything with dash or words.
			if ( ! preg_match( '/[^v]+[-a-z]+/', $tag ) ) {
				$tags[ $tag ] = $download_base . $tag;
			}
		}
		uksort( $tags, fn ( $a, $b ) => version_compare( ltrim( $b, 'v' ), ltrim( $a, 'v' ) ) );

		return $tags;
	}

	/**
	 * Parse remote root files/dirs.
	 *
	 * @param stdClass|array<string, mixed> $response Response from API call.
	 *
	 * @return array{files: list<string>, dirs: list<string>}
	 */
	protected function parse_contents_response( $response ) {
		$files = [];
		$dirs  = [];

		foreach ( $response as $content ) {
			$content = (object) $content;
			if ( property_exists( $content, 'type' ) && 'file' === $content->type ) {
				$files[] = $content->name;
			}
			if ( property_exists( $content, 'type' ) && 'dir' === $content->type ) {
				$dirs[] = $content->name;
			}
		}

		return [
			'files' => $files,
			'dirs'  => $dirs,
		];
	}

	/**
	 * Parse remote assets directory.
	 *
	 * @param stdClass|array<string, mixed>|\WP_Error $response Response from API call.
	 *
	 * @return stdClass|array<string, string>
	 */
	protected function parse_asset_dir_response( $response ) {
		$assets = [];

		if ( isset( $response->message ) || is_wp_error( $response ) ) {
			return $response;
		}

		foreach ( $response as $asset ) {
			if ( 'file' === $asset->type ) {
				$assets[ $asset->name ] = $asset->download_url;
			}
		}

		if ( empty( $assets ) ) {
			$assets['message'] = 'No assets found';
			$assets            = (object) $assets;
		}

		return $assets;
	}

	/**
	 * Add settings for GitHub Personal Access Token.
	 *
	 * @param array<string, bool> $auth_required Array of authentication data.
	 *
	 * @return void
	 */
	public function add_settings( $auth_required ) {
		add_settings_section(
			'github_access_token',
			esc_html__( 'GitHub Token', 'git-updater' ),
			[ $this, 'print_section_github_access_token' ],
			'git_updater_github_install_settings'
		);

		$token_args  = [
			'id'    => 'github_access_token',
			'token' => true,
			'class' => '',
		];
		$oauth_args  = [
			'provider' => 'github',
			'class'    => '',
		];
		$remove_args = [
			'provider' => 'github',
			'class'    => '',
		];
		$oauth       = Singleton::get_instance( 'OAuth\OAuth_Connect', $this );
		if ( $oauth->is_oauth_token( 'github' ) ) {
			$token_args['class'] = trim( $token_args['class'] . ' hidden' );
		}
		if ( ! empty( static::$options['github_access_token'] ) && ! $oauth->is_oauth_token( 'github' ) ) {
			$oauth_args['class'] = trim( $oauth_args['class'] . ' hidden' );
		}
		if ( empty( static::$options['github_access_token'] ) || $oauth->is_oauth_token( 'github' ) ) {
			$remove_args['class'] = trim( $remove_args['class'] . ' hidden' );
		}

		add_settings_field(
			'github_access_token',
			esc_html__( 'GitHub Access Token', 'git-updater' ),
			[ Singleton::get_instance( 'Settings', $this ), 'token_callback_text' ],
			'git_updater_github_install_settings',
			'github_access_token',
			$token_args
		);

		add_settings_field(
			'github_oauth_connect',
			esc_html__( 'GitHub OAuth', 'git-updater' ),
			[ $oauth, 'render_connect_field' ],
			'git_updater_github_install_settings',
			'github_access_token',
			$oauth_args
		);

		add_settings_field(
			'github_remove_token',
			esc_html__( 'Remove Token', 'git-updater' ),
			[ $oauth, 'render_remove_token_field' ],
			'git_updater_github_install_settings',
			'github_access_token',
			$remove_args
		);

		/*
		 * Show section for private GitHub repositories.
		 */
		if ( $auth_required['github_private'] || $auth_required['github_enterprise'] ) {
			add_settings_section(
				'github_id',
				esc_html__( 'GitHub Private Settings', 'git-updater' ),
				[ $this, 'print_section_github_info' ],
				'git_updater_github_install_settings'
			);
		}
	}

	/**
	 * Add values for individual repo add_setting_field().
	 *
	 * @return array<string, mixed>
	 */
	public function add_repo_setting_field() {
		$setting_field['page']            = 'git_updater_github_install_settings';
		$setting_field['section']         = 'github_id';
		$setting_field['callback_method'] = [
			Singleton::get_instance( 'Settings', $this ),
			'token_callback_text',
		];

		return $setting_field;
	}

	/**
	 * Print the GitHub text.
	 *
	 * @return void
	 */
	public function print_section_github_info() {
		esc_html_e( 'Enter your GitHub Access Token. Leave empty for public repositories.', 'git-updater' );
	}

	/**
	 * Print the GitHub Personal Access Token text.
	 *
	 * @return void
	 */
	public function print_section_github_access_token() {
		esc_html_e( 'Click the "Connect GitHub" button for an OAuth connection or enter your GitHub Access Token to avoid API access limits.', 'git-updater' );
		printf( '<p class="description">%s</p>', esc_html__( 'Access tokens are stored in this site\'s options table. Database backups contain them in cleartext — handle backup files accordingly.', 'git-updater' ) );
		$icon = plugin_dir_url( dirname( __DIR__, 2 ) ) . 'assets/github-logo.svg';
		printf( '<img class="git-oauth-icon" src="%s" alt="GitHub logo" />', esc_attr( $icon ) );
	}

	/**
	 * Add remote install settings fields.
	 *
	 * @param string $type plugin|theme.
	 * @return void
	 */
	public function add_install_settings_fields( $type ) {
		add_settings_field(
			'github_access_token',
			esc_html__( 'GitHub Access Token', 'git-updater' ),
			[ $this, 'github_access_token' ],
			'git_updater_install_' . $type,
			$type
		);
	}

	/**
	 * Add subtab to Settings page.
	 *
	 * @return void
	 */
	private function add_settings_subtab() {
		add_filter(
			'gu_add_settings_subtabs',
			function ( $subtabs ) {
				return array_merge( $subtabs, [ 'github' => esc_html__( 'GitHub', 'git-updater' ) ] );
			}
		);
	}

	/**
	 * GitHub Access Token for remote install.
	 *
	 * @return void
	 */
	public function github_access_token() {
		?>
		<label for="github_access_token">
			<input class="github_setting" type="password" style="width:50%;" id="github_access_token" name="github_access_token" value="" autocomplete="new-password">
			<br>
			<span class="description">
			<?php esc_html_e( 'Enter GitHub Access Token for private GitHub repositories.', 'git-updater' ); ?>
			</span>
		</label>
		<?php
	}

	/**
	 * Add remote install feature, create endpoint.
	 *
	 * @param array<string, string> $headers Array of headers.
	 * @param array<string, mixed>  $install Array of install data.
	 *
	 * @return array<string, mixed>
	 */
	public function remote_install( $headers, $install ) {
		$options['github_access_token'] = static::$options['github_access_token'] ?? null;

		if ( 'github.com' === $headers['host'] || empty( $headers['host'] ) ) {
			$base            = 'https://api.github.com';
			$headers['host'] = 'github.com';
		} else {
			$base = $headers['base_uri'] . '/api/v3';
		}

		$install['download_link'] = "{$base}/repos/{$install['git_updater_repo']}/zipball/{$install['git_updater_branch']}";

		// If asset is entered install it, but only from an authorized host so a
		// posted URI cannot redirect the download to an arbitrary server.
		if ( false !== stripos( $headers['uri'], 'releases/download' ) ) {
			if ( $this->is_allowed_credential_host( (string) $headers['uri'], 'github' ) ) {
				$install['download_link'] = $headers['uri'];
			} else {
				$install['error'] = new WP_Error(
					'gu_install_host_not_allowed',
					sprintf(
						/* translators: %s: hostname of the install source. */
						esc_html__( 'The install source %s is not an allowed host.', 'git-updater' ),
						(string) wp_parse_url( (string) $headers['uri'], PHP_URL_HOST )
					)
				);
			}
		}

		/*
		 * Add/Save access token if present.
		 */
		if ( ! empty( $install['github_access_token'] ) ) {
			$install['options'][ (string) $install['repo'] ] = $install['github_access_token'];
		}

		return $install;
	}
}
