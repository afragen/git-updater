<?php
/**
 * Git Updater
 *
 * @author   Andy Fragen
 * @license  GPL-3.0-or-later
 * @link     https://github.com/afragen/git-updater
 * @package  git-updater
 */

namespace Fragen\Git_Updater\API;

use Fragen\Singleton;
use Fragen\Git_Updater\OAuth\OAuth_Connect;
use Fragen\Git_Updater\Traits\API_Common;
use Fragen\Git_Updater\Traits\GU_Trait;
use Fragen\Git_Updater\Traits\Basic_Auth_Loader;
use stdClass;
use WP_Error;

/*
 * Exit if called directly.
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class API
 *
 * @method mixed                                       parse_tag_response( mixed $response )
 * @method array<string, mixed>                        parse_meta_response( mixed $response )
 * @method array<string, array<string, string>>        parse_branch_response( mixed $response )
 * @method array{files: list<string>, dirs: list<string>} parse_contents_response( mixed $response )
 * @method stdClass|array<string, string>              parse_asset_dir_response( mixed $response )
 */
class API {
	use API_Common;
	use GU_Trait;
	use Basic_Auth_Loader;

	/**
	 * Holds site options.
	 *
	 * @var array<string, mixed>
	 */
	public static $options;

	/**
	 * Holds extra headers.
	 *
	 * @var array<string, string>
	 */
	protected static $extra_headers;

	/**
	 * Variable for setting update transient hours.
	 *
	 * @var integer
	 */
	protected $hours = 12;

	/**
	 * Holds 'plugin'|'theme' or plugin|theme object information for API classes.
	 *
	 * @var stdClass
	 */
	public $type;

	/**
	 * Variable to hold AWS redirect URL.
	 *
	 * @var string|WP_Error|null $redirect
	 */
	protected $redirect;

	/**
	 * Default args to pass to wp_remote_get().
	 *
	 * @var array<string, mixed>
	 */
	protected $default_http_get_args = [
		'sslverify'     => true,
		'user-agent'    => 'WordPress; Git Updater - https://github.com/afragen/git-updater',
		'wp-rest-cache' => [ 'tag' => 'git-updater' ],
	];

	/**
	 * API constructor.
	 */
	public function __construct() {
		static::$options       = $this->get_class_vars( 'Base', 'options' );
		static::$extra_headers = $this->get_class_vars( 'Base', 'extra_headers' );
	}

	/**
	 * Add data in Settings page.
	 *
	 * @param object $git Git API object.
	 * @return void
	 */
	public function settings_hook( $git ) {
		add_action(
			'gu_add_settings',
			function ( $auth_required ) use ( $git ) {
				$git->add_settings( $auth_required );
			}
		);
		add_filter( 'gu_add_repo_setting_field', [ $this, 'add_setting_field' ], 10, 2 );
	}

	/**
	 * Add data to the setting_field in Settings.
	 *
	 * @param array<string, mixed> $fields Array of settings fields.
	 * @param stdClass             $repo   Object of repo data.
	 *
	 * @return array<string, mixed>
	 */
	public function add_setting_field( $fields, $repo ) {
		if ( ! empty( $fields ) ) {
			return $fields;
		}

		return $this->get_repo_api( $repo->git, $repo )->add_repo_setting_field();
	}

	/**
	 * Get repo's API.
	 *
	 * @param string        $git  'github'.
	 * @param bool|stdClass $repo Repository object.
	 *
	 * @return GitHub_API|null
	 */
	public function get_repo_api( $git, $repo = false ) {
		$repo_api = null;
		$repo     = $repo ?: new stdClass();

		if ( 'github' === $git ) {
			$repo_api = new GitHub_API( $repo );
		}

		/**
		 * Filter git host API object.
		 *
		 * @since 10.0.0
		 * @param GitHub_API|null $repo_api Git API object.
		 * @param string          $git      Name of git host.
		 * @param stdClass        $repo     Repository object.
		 *
		 * @return stdClass
		 */
		$repo_api = apply_filters( 'gu_get_repo_api', $repo_api, $git, $repo );

		return $repo_api;
	}

	/**
	 * Add Install settings fields.
	 *
	 * @param object $git Git API from caller.
	 * @return void
	 */
	public function add_install_fields( $git ) {
		add_action(
			'gu_add_install_settings_fields',
			function ( $type ) use ( $git ) {
				$git->add_install_settings_fields( $type );
			}
		);
	}

	/**
	 * Call the API and return a json decoded body.
	 * Create error messages.
	 *
	 * @link http://developer.github.com/v3/
	 *
	 * @param string $url The URL to send the request to.
	 *
	 * @return bool|array<mixed>|stdClass|\WP_Error
	 */
	public function api( $url ) {
		$url         = $this->get_api_url( $url );
		$auth_header = $this->add_auth_header( [], $url );

		// Use cached API failure data to avoid hammering the API.
		// The error cache has its own expiry in the `error_timeout` column.
		$error_cache = $this->get_repo_cache( $this->type->slug, false, [ 'error_cache', 'error_timeout' ] );
		$cached      = isset( $error_cache['error_cache'] )
			&& ! empty( $error_cache['error_timeout'] )
			&& time() < (int) $error_cache['error_timeout'];
		$response    = false;
		$code        = 0;
		if ( ! $cached ) {
			if ( apply_filters( 'gu_debug_api_requests', false ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'Git Updater: API request to ' . $url ); // @codeCoverageIgnore
			}
			$response = wp_remote_get( $url, array_merge( $this->default_http_get_args, $auth_header ) );

			if ( is_wp_error( $response ) ) {
				Singleton::get_instance( 'Messages', $this )->create_error_message( $response );

				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );

			// Determine if we should attempt token refresh.
			if ( $this->should_attempt_token_refresh( $code, $response ) ) {
				[ $response, $code ] = $this->maybe_refresh_token_and_retry( $url, $response, $code );
				if ( is_wp_error( $response ) ) {
					Singleton::get_instance( 'Messages', $this )->create_error_message( $response );

					return $response;
				}
			}

			// Cache HTTP API error code. Transient errors get shorter timeout.
			if ( ! in_array( $code, [ 200 ], true ) ) {
				$timeout = in_array( $code, [ 404, 410 ], true ) ? 60 : 5;
				$this->set_repo_cache(
					'error_cache',
					[
						'timeout'   => $timeout,
						'http_code' => $code,
						'url'       => $url,
					],
					$this->type->slug,
					"+{$timeout} minutes"
				);
			} else {
				// Clear stale error cache on success so the repo is no longer
				// flagged as "waiting" by get_cached_error_flags().
				$table = \Fragen\Git_Updater\DB\Repo_Cache_Table::instance();
				$table->delete_entry( $this->type->slug, 'error_cache' );
				$table->delete_entry( $this->type->slug, 'error_timeout' );
			}

			$response = [
				'url'  => $url,
				'body' => wp_remote_retrieve_body( $response ),
			];
		}

		if ( $cached ) {
			return false;
		}

		// @codeCoverageIgnoreStart
		if ( 'file' === self::$method ) {
			$response_body = json_decode( wp_remote_retrieve_body( $response ) );
			if ( null !== $response_body && is_object( $response_body ) && property_exists( $response_body, 'message' ) ) {
				$name        = $this->type->name ?? '';
				$log_message = "Git Updater Error: {$name} ({$this->type->slug}:{$this->type->branch}) - {$response_body->message}";
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( $log_message );
			}
		}
		// @codeCoverageIgnoreEnd

		/**
		 * Filter HTTP GET remote response body.
		 *
		 * @since 10.0.0
		 * @param array<string, mixed> $response HTTP remote response array.
		 * @param static               $instance Current API object.
		 */
		$response = apply_filters( 'gu_post_api_response_body', $response, $this );

		if ( ! empty( $response[ md5( $url ) ] ) && is_array( $response[ md5( $url ) ] ) ) {
			$response = $response[ md5( $url ) ]; // @codeCoverageIgnore
		}
		$body = wp_remote_retrieve_body( $response );

		return is_null( json_decode( $body ) ) ? $body : json_decode( $body );
	}

	/**
	 * Determine if a token refresh should be attempted based on HTTP status and response body.
	 *
	 * @param int   $code     HTTP response code.
	 * @param mixed $response The raw WP_HTTP response or array.
	 * @return bool True if refresh should be attempted.
	 */
	protected function should_attempt_token_refresh( int $code, $response ): bool {
		// Always attempt refresh on 401/403.
		if ( in_array( $code, [ 401, 403 ], true ) ) {
			return true;
		}

		// For success (200) or other 4xx client errors, check body for 'Bad Credentials'.
		if ( $code >= 200 && $code < 500 ) {
			return $this->has_bad_credentials_message( $response );
		}

		return false;
	}

	/**
	 * Check if the response body contains a 'Bad Credentials' message.
	 *
	 * @param mixed $response The raw WP_HTTP response array.
	 * @return bool True if body message contains 'Bad Credentials' (case-insensitive).
	 */
	protected function has_bad_credentials_message( $response ): bool {
		// Use WordPress function to safely extract body.
		$body = wp_remote_retrieve_body( $response );
		if ( empty( $body ) ) {
			return false;
		}

		$decoded = json_decode( $body );
		if ( null === $decoded || ! is_object( $decoded ) || ! property_exists( $decoded, 'message' ) ) {
			return false;
		}

		return false !== stripos( $decoded->message, 'Bad Credentials' );
	}

	/**
	 * Attempt a token refresh and retry the original request once.
	 *
	 * @param string $url    The original request URL.
	 * @param mixed  $response The original response.
	 * @param int    $code    The original HTTP status code.
	 * @return array{0: mixed, 1: int} Array containing [ new_response, new_code ].
	 */
	protected function maybe_refresh_token_and_retry( string $url, $response, int $code ): array {
		$provider = $this->detect_provider_from_url( $url );
		if ( ! $provider ) {
			return [ $response, $code ];
		}

		$new_token = Singleton::get_instance( OAuth_Connect::class, $this )->refresh_token( $provider );
		if ( ! $new_token ) {
			return [ $response, $code ];
		}

		$auth_header  = $this->add_auth_header( [], $url );
		$new_response = wp_remote_get( $url, array_merge( $this->default_http_get_args, $auth_header ) );
		$new_code     = (int) wp_remote_retrieve_response_code( $new_response );

		return [ $new_response, $new_code ];
	}

	/**
	 * Return repo data for API calls.
	 *
	 * @access protected
	 *
	 * @return array<string, mixed>
	 */
	protected function return_repo_type() {
		$arr         = [];
		$arr['type'] = $this->type->type;

		if ( 'github' === $this->type->git ) {
			$arr['git']           = 'github';
			$arr['base_uri']      = 'https://api.github.com';
			$arr['base_download'] = 'https://github.com';
		}

		/**
		 * Filter to add git hosts API data.
		 *
		 * @since 10.0.0
		 * @param array    $arr  Array of base git host data.
		 * @param stdClass $type Repo type object.
		 */
		$arr = apply_filters( 'gu_api_repo_type_data', $arr, $this->type );

		return $arr;
	}

	/**
	 * Return API url.
	 *
	 * @param string      $endpoint      The endpoint to access.
	 * @param bool|string $download_link The plugin or theme download link. Defaults to false.
	 *
	 * @return string $endpoint
	 */
	public function get_api_url( $endpoint, $download_link = false ) {
		$type     = $this->return_repo_type();
		$segments = [
			'owner'   => $this->type->owner,
			'repo'    => $this->type->slug,
			'branch'  => empty( $this->type->branch ) ? $this->type->primary_branch : $this->type->branch,
			'gist_id' => $this->type->gist_id ?? null,
		];

		foreach ( $segments as $segment => $value ) {
			$endpoint = str_replace( ':' . $segment, sanitize_text_field( $value ), $endpoint );
		}

		$repo_api = $this->get_repo_api( $type['git'], $this->type );

		if ( 'github' === $type['git'] ) {
			if ( ! $this->type->enterprise && $download_link ) {
				$type['base_download'] = $type['base_uri'];
			}
			if ( $this->type->enterprise_api ) {
				$type['base_download'] = $this->type->enterprise_api;
				$type['base_uri']      = null;
			}
		}

		/**
		 * Filter API URL type for git host.
		 *
		 * @since 10.0.0
		 * @param array    $type          Array or git host data.
		 * @param stdClass $repo          Repo object.
		 * @param bool     $download_link Boolean is this a download link.
		 * @param string   $endpoint      Endpoint to URL.
		 */
		$type = apply_filters( 'gu_api_url_type', $type, $this->type, $download_link, $endpoint );

		$base = $download_link ? $type['base_download'] : $type['base_uri'];
		if ( is_string( $base ) && str_starts_with( $endpoint, $base ) ) {
			return $endpoint;
		}
		$endpoint = $repo_api->add_endpoints( $this, $endpoint );

		return $base . $endpoint;
	}

	/**
	 * Query wp.org for plugin/theme information.
	 *
	 * @access protected
	 *
	 * @return bool|int|mixed|string|WP_Error
	 */
	protected function get_dot_org_data() {
		$cache    = $this->get_repo_cache( $this->type->slug, false, 'dot_org' );
		$response = $cache ?? false;

		/**
		 * Filter hook to set an API domain for updating.
		 *
		 * @since 12.6.0
		 * @param string $api_domain Default is 'api.wordpress.org'.
		 */
		$api_domain = apply_filters( 'gu_api_domain', 'api.wordpress.org' );

		if ( ! $response ) {
			$url      = "https://{$api_domain}/{$this->type->type}s/info/1.2/";
			$url      = add_query_arg(
				[
					'action'                        => "{$this->type->type}_information",
					rawurlencode( 'request[slug]' ) => $this->type->slug,
				],
				$url
			);
			$response = wp_remote_get( $url );

			if ( is_wp_error( $response ) ) {
				Singleton::get_instance( 'Messages', $this )->create_error_message( $response );

				return false;
			}

			$body             = json_decode( wp_remote_retrieve_body( $response ) );
			$invalid_response = ! $body || ! property_exists( $body, 'name' ) || property_exists( $body, 'error' );
			// ac_origin is a mirror-side origin marker only; the public
			// api.wordpress.org JSON never sets it, so its absence must NOT
			// disqualify a valid plugin/theme response.
			$is_dot_org = ! isset( $body->ac_origin ) || 'wp_org' === $body->ac_origin;
			$response   = $invalid_response || ! $is_dot_org ? 'not in dot org' : 'in dot org';

			$this->set_repo_cache( 'dot_org', $response );
		}

		return 'in dot org' === $response;
	}

	/**
	 * Test to exit early if no update available, saves API calls.
	 *
	 * @param array<string, mixed>|bool $response API response.
	 * @param bool                      $branch   Branch name.
	 *
	 * @return bool
	 */
	protected function exit_no_update( $response, $branch = false ) {
		/**
		 * Filters the return value of exit_no_update.
		 *
		 * @since 10.0.0
		 * @param bool $always_fetch True will exit this function early, false (default) will not.
		 */
		$always_fetch = (bool) apply_filters( 'gu_always_fetch_update', false );

		if ( $always_fetch ) {
			return false;
		}

		if ( $branch ) {
			return empty( static::$options['branch_switch'] );
		}

		return ! $response && ! $this->can_update_repo( $this->type );
	}

	/**
	 * Validate wp_remote_get response.
	 *
	 * @access protected
	 *
	 * @param mixed $response The response.
	 *
	 * @return bool true if invalid
	 */
	protected function validate_response( $response ) {
		return empty( $response ) || isset( $response->message ) || isset( $response->error ) || is_wp_error( $response );
	}

	/**
	 * Check if a local file for the repository exists.
	 * Only checks the root directory of the repository.
	 *
	 * @access protected
	 *
	 * @param string $filename The filename to check for.
	 *
	 * @return bool
	 */
	protected function local_file_exists( $filename ) {
		return file_exists( $this->type->local_path . $filename );
	}

	/**
	 * Sort tags and set object data.
	 *
	 * @param array<string, mixed> $tags Associative array of tags[ tag ].
	 *
	 * @return bool
	 */
	protected function sort_tags( $tags ) {
		if ( empty( $tags ) ) {
			return false;
		}

		uksort( $tags, fn ( $a, $b ) => version_compare( trim( $b, 'v' ), trim( $a, 'v' ) ) );

		$tag_keys               = array_keys( $tags );
		$this->type->newest_tag = reset( $tag_keys );
		$this->type->tags       = $tags;

		return true;
	}

	/**
	 * Get local file info if no update available. Save API calls.
	 *
	 * @param stdClass $repo Repo data.
	 * @param string   $file Filename.
	 *
	 * @return null|string
	 */
	public function get_local_info( $repo, $file ) {
		$response = null;

		if ( is_dir( $repo->local_path )
			&& file_exists( $repo->local_path . $file )
		) {
			$contents = file_get_contents( $repo->local_path . $file );
			$response = false !== $contents ? $contents : null;
		}

		return $response;
	}

	/**
	 * Set repo object file info.
	 *
	 * @param array<string, mixed> $response Repo data.
	 * @return void
	 */
	protected function set_file_info( $response ): void {
		$this->type->transient        = $response;
		$this->type->remote_version   = ! empty( $response['Version'] ) ? strtolower( $response['Version'] ) : $this->type->remote_version;
		$this->type->requires_php     = ! empty( $response['RequiresPHP'] ) ? $response['RequiresPHP'] : false;
		$this->type->requires         = ! empty( $response['RequiresWP'] ) ? $response['RequiresWP'] : false;
		$this->type->requires         = ! empty( $response['Requires'] ) ? $response['Requires'] : $this->type->requires;
		$this->type->dot_org          = $response['dot_org'];
		$this->type->primary_branch   = ! empty( $response['PrimaryBranch'] ) ? $response['PrimaryBranch'] : $this->type->primary_branch;
		$this->type->update_uri       = ! empty( $response['UpdateURI'] ) ? $response['UpdateURI'] : '';
		$this->type->requires_plugins = ! empty( $response['RequiresPlugins'] ) ? explode( ',', $response['RequiresPlugins'] ) : [];
		if ( ! isset( $this->type->name ) ) {
			$this->type->name                    = $response['Name'];
			$this->type->local_version           = strtolower( $response['Version'] );
			$this->type->author                  = $response['Author'];
			$this->type->author_uri              = $response['AuthorURI'] ?? '';
			$this->type->homepage                = $response['PluginURI'] ?? '';
			$this->type->homepage                = $response['ThemeURI'] ?? $this->type->homepage;
			$this->type->sections['description'] = $response['Description'];
			$this->type->did                     = empty( $this->type->did ) ? $response['PluginID'] ?? ( $response['ThemeID'] ?? '' ) : '';
			$this->type->slug_did                = ! empty( $this->type->did ) ? $this->type->slug . '-' . $this->get_did_hash( $this->type->did ) : null;
			$this->type->security                = $response['Security'] ?? '';
			$this->type->license                 = $response['License'] ?? '';
		}
	}

	/**
	 * Add remote data to type object.
	 *
	 * @access protected
	 * @return void
	 */
	protected function add_meta_repo_object() {
		$repo_meta                = (array) $this->type->repo_meta;
		$this->type->last_updated = $repo_meta['last_updated'];
		$this->type->added        = $repo_meta['added'] ?? '';
		// Preserve "unknown" when the host parser omits the private flag; the
		// REST gate fails closed on null rather than treating it as public.
		$this->type->is_private = isset( $repo_meta['private'] ) ? (bool) $repo_meta['private'] : null;
	}

	/**
	 * Set data from readme.txt.
	 * Prefer changelog from CHANGES.md.
	 *
	 * @param array<string, mixed> $readme Array of parsed readme.txt data.
	 *
	 * @return bool
	 */
	public function set_readme_info( $readme ) {
		foreach ( (array) $this->type->sections as $section => $value ) {
			if ( 'description' === $section ) {
				continue;
			}
			$readme['sections'][ $section ] = $value;
		}

		$readme['remaining_content'] = ! empty( $readme['remaining_content'] ) ? $readme['remaining_content'] : null;
		if ( empty( $readme['sections']['other_notes'] ) ) {
			unset( $readme['sections']['other_notes'] );
		} else {
			$readme['sections']['other_notes'] .= $readme['remaining_content'];
		}
		$readme['sections']   = ! empty( $readme['sections'] ) ? $readme['sections'] : [];
		$this->type->sections = array_merge( (array) $this->type->sections, (array) $readme['sections'] );

		// Normalize 'tested' version.
		if ( ! empty( $readme['tested'] ) ) {
			[ $version ] = explode( '-', get_bloginfo( 'version' ) );
			$version_arr = explode( '.', $version );
			$tested_arr  = explode( '.', $readme['tested'] );
			if ( isset( $version_arr[2] ) ) {
				$tested_arr[2] = $version_arr[2];
			}
			$readme['tested'] = implode( '.', $tested_arr );
		}

		$this->type->requires     = empty( $this->type->requires ) ? $readme['requires'] : $this->type->requires;
		$this->type->requires_php = empty( $this->type->requires_php ) ? $readme['requires_php'] : $this->type->requires_php;
		$this->type->tested       = $readme['tested'] ?? '';
		$this->type->donate_link  = $readme['donate_link'] ?? '';
		$this->type->contributors = $readme['contributors'] ?? [];
		if ( empty( $readme['upgrade_notice'] ) ) {
			unset( $readme['upgrade_notice'] );
		} else {
			$this->type->upgrade_notice = $readme['upgrade_notice'];
		}

		// Properly format tags.
		if ( ! empty( $readme['tags'] ) ) {
			foreach ( $readme['tags'] as $key => $tag ) {
				unset( $readme['tags'][ $key ] );
				$key                    = strtolower( str_replace( ' ', '-', $tag ) );
				$readme['tags'][ $key ] = $tag;
			}
		}
		$this->type->readme_tags = $readme['tags'];

		return true;
	}

	/**
	 * Get release asset redirect URL.
	 *
	 * @param string      $asset    Release asset URL.
	 * @param bool        $aws      Whether to check for AWS expiration.
	 * @param bool        $override Whether to override the cache.
	 * @param string|null $slug     Target repo slug when called on a shared API object.
	 *
	 * @return false|string
	 */
	public function get_release_asset_redirect( $asset, $aws = false, $override = false, ?string $slug = null ) {
		$rest           = false;
		$this->redirect = null;
		if ( ! $asset ) {
			return false;
		}
		$cache_slug = $slug ?? $this->type->slug ?? false;
		$cache      = $this->get_repo_cache( $cache_slug, false, [ 'timeout', 'release_asset', 'release_asset_redirect' ] ) ?: [];

		// Unset release asset url if older than 5 min to account for AWS expiration.
		if ( $aws && ( time() - strtotime( "-{$this->hours} hours", $cache['timeout'] ) ) >= 300 ) {
			unset( $cache['release_asset'] );
			unset( $cache['release_asset_redirect'] );
		}

		$response = $cache['release_asset_redirect'] ?? false;

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_REQUEST['key'] ) ) {
			$slug = isset( $_REQUEST['plugin'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['plugin'] ) ) : false;
			$slug = ! $slug && isset( $_REQUEST['theme'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['theme'] ) ) : $slug;
			$rest = $slug === $this->type->slug;
		}
		$override = $override || isset( $_REQUEST['override'] );
		// phpcs:enable

		if ( ! $response && $this->exit_no_update( $response )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			&& ! $override && ! isset( $_REQUEST['rollback'] )
			&& ! $rest
		) {
			return false;
		}

		if ( ! $response || $override ) {
			$args = $this->add_auth_header( [], $asset );
			if ( empty( $args ) ) { // @codeCoverageIgnore
				return false; // @codeCoverageIgnore
			}
			$octet_stream = [ 'accept' => 'application/octet-stream' ];
			add_action( 'requests-requests.before_redirect', [ $this, 'set_redirect' ], 10, 1 );
			$args['headers'] = array_merge( $args['headers'], $octet_stream );
			wp_remote_get( $asset, $args );
		}

		if ( ! empty( $this->redirect ) ) {
			$this->set_repo_cache( 'release_asset_redirect', $this->redirect, $cache_slug );

			return $this->redirect;
		}

		return $response;
	}

	/**
	 * Set AWS redirect URL from action hook.
	 *
	 * @uses `requests-requests.before_redirect` Action hook.
	 *
	 * @param  string $location URL.
	 * @return void
	 */
	public function set_redirect( $location ) {
		$this->redirect = $location;
	}

	/**
	 * Detect the git provider from a URL.
	 *
	 * @param string $url API URL to inspect.
	 * @return string|null Provider slug or null if not detected.
	 */
	private function detect_provider_from_url( string $url ): ?string {
		if ( str_contains( $url, 'api.github.com' ) || str_contains( $url, 'github.com/api' ) ) {
			return 'github';
		}
		if ( str_contains( $url, 'api.bitbucket.org' ) || str_contains( $url, 'bitbucket.org' ) ) {
			return 'bitbucket';
		}
		// Check Gitea before GitLab since Gitea URLs may also contain /api/v.
		$options = get_site_option( 'git_updater', [] );
		if ( ! empty( $options['gitea_server'] ) && str_contains( $url, $options['gitea_server'] ) ) {
			return 'gitea';
		}
		if ( str_contains( $url, 'gitlab.com/api' ) || str_contains( $url, '/api/v' ) ) {
			return 'gitlab';
		}
		return null;
	}
}
