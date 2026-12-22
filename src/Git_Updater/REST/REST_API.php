<?php
/**
 * Git Updater
 *
 * @author   Andy Fragen
 * @license  GPL-3.0-or-later
 * @link     https://github.com/afragen/git-updater
 * @package  git-updater
 */

namespace Fragen\Git_Updater\REST;

use Exception;
use Fragen\Git_Updater\Traits\GU_Trait;
use Fragen\Git_Updater\Additions\Additions;
use Fragen\Singleton;
use stdClass;
use UnexpectedValueException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

/**
 * Exit if called directly.
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class REST_API
 */
class REST_API {
	use GU_Trait;

	/**
	 * Holds REST namespace.
	 *
	 * @var string
	 */
	public static $namespace = 'git-updater/v1';

	/**
	 * Load hooks.
	 *
	 * @return void
	 */
	public function load_hooks() {
		add_action( 'rest_api_init', [ $this, 'register_endpoints' ] );
		add_filter( 'rest_post_dispatch', [ $this, 'add_nocache_headers' ], 10, 3 );

		/*
		 * Deprecated AJAX request. The `nopriv` variant is intentional — external CI / webhook
		 * callers POST here without a logged-in session. Authentication is the shared API key,
		 * validated inside Rest_Update::process_request() with hash_equals(). The response must
		 * not echo the inbound query string back to the caller (see the `webhook` field, which
		 * is built from a curated allow-list, never $_GET). Do not weaken this without
		 * revisiting the threat model.
		 */
		add_action( 'wp_ajax_git-updater-update', [ Singleton::get_instance( 'REST\Rest_Update', $this ), 'process_request' ] );
		add_action( 'wp_ajax_nopriv_git-updater-update', [ Singleton::get_instance( 'REST\Rest_Update', $this ), 'process_request' ] );
	}

	/**
	 * Mark client-facing update responses as uncacheable.
	 *
	 * Core only sends nocache headers to authenticated requests
	 * (rest_send_nocache_headers defaults to is_user_logged_in()), so an
	 * anonymous Lite client's response — including a 60-second signed download
	 * token — is cacheable by any page cache in front of the site. A cached
	 * token outlives its signature and every download then fails with
	 * `403 gu_invalid_signature` until the entry expires.
	 *
	 * @param mixed            $response Response to send.
	 * @param \WP_REST_Server  $server   Server instance.
	 * @param \WP_REST_Request $request  Request used to generate the response.
	 *
	 * @return mixed
	 */
	public function add_nocache_headers( $response, $server, $request ) {
		if ( ! $response instanceof \WP_HTTP_Response ) {
			return $response;
		}

		if ( ! $this->is_uncacheable_route( (string) $request->get_route() ) ) {
			return $response;
		}

		foreach ( wp_get_nocache_headers() as $name => $value ) {
			if ( ! empty( $value ) ) {
				$response->header( $name, $value );
			}
		}

		return $response;
	}

	/**
	 * Whether a REST route must never be cached by a page cache.
	 *
	 * The `download` route is deliberately absent: its `expires` and `signature`
	 * are query arguments, so the cache key already differs per signature and a
	 * cache hit can only replay the identical URL.
	 *
	 * @param string $route The route being served.
	 *
	 * @return bool
	 */
	private function is_uncacheable_route( string $route ): bool {
		return (bool) preg_match(
			'#^/(?:git-updater|github-updater)/v1/(?:update(?:/|$)|update-api|plugins-api|themes-api|download-token/|repos(?:/|$)|flush-repo-cache(?:/|$)|reset-branch(?:/|$)|update-api-additions(?:/|$))#',
			$route
		);
	}

	/**
	 * Register REST API endpoints.
	 *
	 * @return void
	 */
	public function register_endpoints() {
		register_rest_route(
			self::$namespace,
			'test',
			[
				'show_in_index'       => true,
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'test' ],
				'permission_callback' => '__return_true',
			]
		);

		register_rest_route(
			'git-updater',
			'namespace',
			[
				'show_in_index'       => true,
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_namespace' ],
				'permission_callback' => '__return_true',
			]
		);

		register_rest_route(
			self::$namespace,
			'repos',
			[
				'show_in_index'       => false,
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_remote_repo_data' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'key' => [
						'default'           => null,
						'required'          => true,
						'validate_callback' => 'sanitize_text_field',
					],
				],
			]
		);

		foreach ( [ 'plugins-api', 'themes-api', 'update-api' ] as $route ) {
			register_rest_route(
				self::$namespace,
				$route,
				[
					[
						'show_in_index'       => true,
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => [ $this, 'get_api_data' ],
						'permission_callback' => '__return_true',
						'args'                => [
							'slug' => [
								'default'           => false,
								'required'          => true,
								'validate_callback' => 'sanitize_title_with_dashes',
							],
							'key'  => [
								'default'           => null,
								'validate_callback' => 'sanitize_text_field',
							],
						],
					],
					[
						'show_in_index'       => false,
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => [ $this, 'get_api_data' ],
						'permission_callback' => '__return_true',
						'args'                => [
							'slug' => [
								'default'           => false,
								'required'          => true,
								'validate_callback' => 'sanitize_title_with_dashes',
							],
							'key'  => [
								'default'           => null,
								'validate_callback' => 'sanitize_text_field',
							],
						],
					],
				]
			);
		}

		$download_args = [
			'slug'      => [
				'required'          => true,
				'validate_callback' => 'sanitize_title_with_dashes',
			],
			'expires'   => [
				'required'          => true,
				'validate_callback' => function ( $value ) {
					return is_numeric( $value );
				},
			],
			'signature' => [
				'required'          => true,
				'validate_callback' => function ( $value ) {
					return is_string( $value ) && (bool) preg_match( '/^[a-f0-9]{64}$/', $value );
				},
			],
			'ctx'       => [
				'default'           => '',
				'validate_callback' => function ( $value ) {
					return is_string( $value ) && strlen( $value ) <= 256;
				},
			],
		];

		register_rest_route(
			self::$namespace,
			'/download/(?P<slug>[a-z0-9-]+)',
			[
				[
					'show_in_index'       => false,
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'proxy_download' ],
					'permission_callback' => '__return_true',
					'args'                => $download_args,
				],
				[
					'show_in_index'       => false,
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'proxy_download' ],
					'permission_callback' => '__return_true',
					'args'                => $download_args,
				],
			]
		);

		register_rest_route(
			self::$namespace,
			'/download-token/(?P<slug>[a-z0-9-]+)',
			[
				[
					'show_in_index'       => false,
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_download_token' ],
					'permission_callback' => '__return_true',
					'args'                => [
						'slug' => [
							'required'          => true,
							'sanitize_callback' => 'sanitize_title_with_dashes',
						],
						'key'  => [
							'default'           => null,
							'validate_callback' => 'sanitize_text_field',
						],
					],
				],
			]
		);

		register_rest_route(
			self::$namespace,
			'update-api-additions',
			[
				[
					'show_in_index'       => false,
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_additions_api_data' ],
					'permission_callback' => '__return_true',
					'args'                => [],
				],
				[
					'show_in_index'       => false,
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'get_additions_api_data' ],
					'permission_callback' => '__return_true',
					'args'                => [],
				],
			]
		);

		register_rest_route(
			self::$namespace,
			'get-additions-data',
			[
				[
					'show_in_index'       => false,
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_additions_data' ],
					'permission_callback' => '__return_true',
					'args'                => [],
				],
				[
					'show_in_index'       => false,
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'get_additions_data' ],
					'permission_callback' => '__return_true',
					'args'                => [],
				],
			]
		);

		$update_args = [
			'key'        => [
				'default'           => false,
				'required'          => true,
				'validate_callback' => 'sanitize_text_field',
			],
			'plugin'     => [
				'default'           => false,
				'validate_callback' => 'sanitize_title_with_dashes',
			],
			'theme'      => [
				'default'           => false,
				'validate_callback' => 'sanitize_title_with_dashes',
			],
			'tag'        => [
				'default'           => false,
				'validate_callback' => 'sanitize_text_field',
			],
			'branch'     => [
				'default'           => false,
				'validate_callback' => 'sanitize_text_field',
			],
			'committish' => [
				'default'           => false,
				'validate_callback' => 'sanitize_text_field',
			],
			'override'   => [
				'default' => false,
			],
		];

		register_rest_route(
			self::$namespace,
			'flush-repo-cache',
			[
				[
					'show_in_index'       => true,
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'flush_repo_cache' ],
					'permission_callback' => '__return_true',
					'args'                => [
						'key'  => [
							'default'           => null,
							'required'          => true,
							'validate_callback' => 'sanitize_text_field',
						],
						'slug' => [
							'default'           => false,
							'required'          => true,
							'validate_callback' => 'sanitize_title_with_dashes',
						],

					],
				],
				[
					'show_in_index'       => false,
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'flush_repo_cache' ],
					'permission_callback' => '__return_true',
					'args'                => [
						'slug' => [
							'default'           => false,
							'required'          => true,
							'validate_callback' => 'sanitize_title_with_dashes',
						],
					],
				],
			]
		);

		register_rest_route(
			self::$namespace,
			'update',
			[
				[
					'show_in_index'       => true,
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ new Rest_Update(), 'process_request' ],
					'permission_callback' => '__return_true',
					'args'                => $update_args,
				],
				[
					'show_in_index'       => false,
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ new Rest_Update(), 'process_request' ],
					'permission_callback' => '__return_true',
					'args'                => $update_args,
				],
			]
		);

		register_rest_route(
			self::$namespace,
			'reset-branch',
			[
				'show_in_index'       => true,
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'reset_branch' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'key'    => [
						'default'           => null,
						'required'          => true,
						'validate_callback' => 'sanitize_text_field',
					],
					'plugin' => [
						'default'           => false,
						'validate_callback' => 'sanitize_title_with_dashes',
					],
					'theme'  => [
						'default'           => false,
						'validate_callback' => 'sanitize_title_with_dashes',
					],
				],
			]
		);

		register_rest_route(
			'github-updater/v1',
			'test',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'deprecated' ],
				'permission_callback' => '__return_true',
			]
		);

		register_rest_route(
			'github-updater/v1',
			'repos',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'deprecated' ],
				'permission_callback' => '__return_true',
			]
		);
		register_rest_route(
			'github-updater/v1',
			'update',
			[
				[
					'show_in_index'       => false,
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ new Rest_Update(), 'process_request' ],
					'permission_callback' => '__return_true',
					'args'                => $update_args,
				],
				[
					'show_in_index'       => false,
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ new Rest_Update(), 'process_request' ],
					'permission_callback' => '__return_true',
					'args'                => $update_args,
				],
			]
		);
	}

	/**
	 * Return deprecation notice.
	 *
	 * @return array<string, mixed>
	 */
	public function deprecated() {
		$namespace = self::$namespace;
		return [
			'success' => false,
			'error'   => "The 'github-updater/v1' REST route namespace has been deprecated. Please use '{$namespace}'",
		];
	}

	/**
	 * Simple REST endpoint return.
	 *
	 * @return string
	 */
	public function test() {
		return 'Connected to Git Updater!';
	}

	/**
	 * Return current REST namespace.
	 *
	 * @return array<string, string>
	 */
	public function get_namespace() {
		return [ 'namespace' => self::$namespace ];
	}

	/**
	 * Get repo data for Git Remote Updater.
	 *
	 * @param WP_REST_Request $request REST API response.
	 *
	 * @return array<string, mixed>
	 */
	public function get_remote_repo_data( WP_REST_Request $request ) {
		// Test for API key and exit if incorrect.
		$key = (string) $request->get_param( 'key' );
		if ( ! $key || ! hash_equals( (string) get_site_option( 'git_updater_api_key' ), $key ) ) {
			return [ 'error' => 'Bad API key. No repo data for you.' ];
		}
		$slugs      = [];
		$gu_plugins = Singleton::get_instance( 'Fragen\Git_Updater\Plugin', $this )->get_plugin_configs();
		$gu_themes  = Singleton::get_instance( 'Fragen\Git_Updater\Theme', $this )->get_theme_configs();
		$gu_tokens  = array_merge( $gu_plugins, $gu_themes );

		$current        = get_site_transient( 'update_plugins' );
		$plugin_updates = $current->response ?? [];

		$current       = get_site_transient( 'update_themes' );
		$theme_updates = $current->response ?? [];

		$site    = $request->get_header( 'host' );
		$api_url = add_query_arg(
			[
				'key' => $request->get_param( 'key' ),
			],
			home_url( 'wp-json/' . self::$namespace . '/update/' )
		);
		foreach ( $gu_tokens as $token ) {
			$update_package = false;
			if ( 'plugin' === $token->type && array_key_exists( $token->file, (array) $plugin_updates ) ) {
				$update_package = $plugin_updates[ $token->file ];
			}
			if ( 'theme' === $token->type && array_key_exists( $token->slug, (array) $theme_updates ) ) {
				$update_package = $theme_updates[ $token->slug ];
			}
			$slugs[] = [
				'slug'           => $token->slug,
				'type'           => $token->type,
				'primary_branch' => $token->primary_branch,
				'branch'         => $token->branch,
				'version'        => $token->local_version,
				'update_package' => $update_package,
			];
		}
		$json = [
			'sites' => [
				'site'          => $site,
				'restful_start' => $api_url,
				'slugs'         => $slugs,
			],
		];

		return $json;
	}

	/**
	 * Get specific repo plugin|theme API data.
	 *
	 * Returns data consistent with `plugins_api()` or `themes_api()` request.
	 *
	 * @param WP_REST_Request                       $request REST API response.
	 * @param array<int, array<string, mixed>>|null $additions Pre-read Additions option; null reads the option.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_api_data( WP_REST_Request $request, ?array $additions = null ) {
		$slug = $request->get_param( 'slug' );
		if ( ! $slug ) {
			return [ 'error' => 'The REST request likely has an invalid query argument. It requires a `slug`.' ];
		}

		$gu_plugins = Singleton::get_instance( 'Fragen\Git_Updater\Plugin', $this )->get_plugin_configs();
		$gu_themes  = Singleton::get_instance( 'Fragen\Git_Updater\Theme', $this )->get_theme_configs();
		$gu_repos   = array_merge( $gu_plugins, $gu_themes );

		// Don't allow non-shared repos via this API. Set via Additions tab.
		$additions ??= Additions::get_saved_additions();
		if ( $this->is_hard_blocked( $slug, $additions ) ) {
			return [ 'error' => 'Specified repo is not shared.' ];
		}

		if ( ! array_key_exists( $slug, $gu_repos ) ) {
			return [ 'error' => 'Specified repo does not exist.' ];
		}

		add_filter( 'gu_disable_wpcron', '__return_false' );
		$repo_data = Singleton::get_instance( 'Fragen\Git_Updater\Base', $this )->get_remote_repo_meta( $gu_repos[ $slug ] );

		$channel = null !== $request->get_param( 'channel' );
		$channel = apply_filters( 'gu_dev_release_asset', false, $repo_data ) ?: $channel;

		if ( ! is_object( $repo_data ) || '0.0.0' === $repo_data->remote_version ) {
			$rate_limit = 'github' === $repo_data->git ? $this->get_github_rate_limit_headers() : [];
			return [
				'error'      => 'API data response is incorrect.',
				'rate_limit' => $rate_limit,
			];
		}

		// Get release assets and dev release assets.
		$release_assets     = $repo_data->release_assets ?? [];
		$dev_release_assets = $repo_data->dev_release_assets ?? [];

		// Is dev channel more current than stable?
		$current_asset_version     = array_key_first( $release_assets ) ?? '';
		$current_dev_asset_version = array_key_first( $dev_release_assets ) ?? '';
		$use_channel               = version_compare( $current_asset_version, $current_dev_asset_version, '<' );

		// Set remote version based on channel selection.
		$remote_version = $repo_data->remote_version;
		if ( $repo_data->release_asset && $channel && $use_channel ) {
			$remote_version = $remote_version === $current_dev_asset_version ? $current_dev_asset_version : $remote_version;
			$remote_version = ltrim( $remote_version, 'v' );
		}

		$last_updated = ! empty( $repo_data->created_at ) ? reset( $repo_data->created_at ) : $repo_data->last_updated;

		$last_updated = $channel && $use_channel && ! empty( $repo_data->dev_created_at ) ? reset( $repo_data->dev_created_at ) : $last_updated;

		// Get versions from release assets or tags. Limit to 20.
		if ( $repo_data->release_asset ) {
			$versions = $channel && $use_channel ? $dev_release_assets : $release_assets;
		} else {
			$versions = $repo_data->tags ?? [];
		}
		$versions = array_slice( (array) $versions, 0, 20, true );

		$repo_api_data = [
			'did'               => $repo_data->did,
			'name'              => $repo_data->name,
			'slug'              => $repo_data->slug,
			'slug_did'          => $repo_data->slug_did,
			'git'               => $repo_data->git,
			'type'              => $repo_data->type,
			'url'               => $repo_data->uri,
			'update_uri'        => $repo_data->update_uri ?? '',
			'is_private'        => $repo_data->is_private ?? null,
			'dot_org'           => $repo_data->dot_org,
			'dev_channel'       => $channel,
			'use_dev_channel'   => $channel && $use_channel,
			'release_asset'     => $repo_data->release_asset,
			'version'           => $remote_version,
			'author'            => $repo_data->author,
			'author_uri'        => $repo_data->author_uri ?? '',
			'security'          => $repo_data->security ?? '',
			'license'           => $repo_data->license ?? '',
			'contributors'      => $repo_data->contributors,
			'requires'          => $repo_data->requires,
			'tested'            => $repo_data->tested,
			'requires_php'      => $repo_data->requires_php,
			'requires_plugins'  => $repo_data->requires_plugins,
			'sections'          => $repo_data->sections,
			// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
			'short_description' => substr( strip_tags( trim( $repo_data->sections['description'] ) ), 0, 147 ) . '...',
			'primary_branch'    => $repo_data->primary_branch,
			'branch'            => $repo_data->branch,
			'download_link'     => $repo_data->download_link ?? '',
			'tags'              => $repo_data->readme_tags ?? [],
			'versions'          => $versions,
			'created_at'        => $channel && $use_channel ? $repo_data->dev_created_at : $repo_data->created_at,
			'donate_link'       => $repo_data->donate_link,
			'banners'           => $repo_data->banners,
			'icons'             => $repo_data->icons,
			'last_updated'      => gmdate( 'Y-m-d h:ia T', strtotime( $last_updated ) ),
			'added'             => gmdate( 'Y-m-d', strtotime( $repo_data->added ) ),
			'num_ratings'       => $repo_data->num_ratings,
			'rating'            => $repo_data->rating,
			'active_installs'   => $repo_data->downloaded,
			'homepage'          => $repo_data->homepage,
			'external'          => 'xxx',
		];
		uksort( $repo_api_data['versions'], fn ( $a, $b ) => version_compare( $b, $a ) );

		$is_private = $repo_api_data['is_private'];

		// A slug needs the signed proxy when it is private, has a per-slug token,
		// is on a host that always requires auth, or is distributed via Lite.
		$needs_proxy = $this->needs_proxy( $slug, $is_private, (string) $repo_api_data['git'], $additions );

		/*
		 * Private repos are withheld from unauthenticated callers on every route,
		 * including `update-api`. Privacy is fail-closed: when the cached meta
		 * does not positively report the repo as public, a slug that would use
		 * the signed proxy is treated as private. A presented X-GU-Lite-Key is
		 * recorded as pending before the gate so a shimmed legacy client or a
		 * proactive Lite client can be approved even though its first request is
		 * denied. The `private_package` hard block above still applies to every
		 * caller and is not filterable.
		 */
		$gate_required = $this->requires_auth( $is_private, $needs_proxy );

		if ( $gate_required ) {
			$this->maybe_record_pending_client( $request, $slug );
		}

		if ( $gate_required && ! $this->request_is_authorized( $request, $slug ) ) {
			return new WP_Error(
				'gu_private_package',
				'Specified repo is not shared.',
				[ 'status' => 403 ]
			);
		}

		// Report the tri-state to clients: `is_private` is the gate result,
		// while `privacy_unknown` says the host meta did not provide a flag.
		$repo_api_data['privacy_unknown'] = null === $is_private;
		if ( null === $is_private && $needs_proxy ) {
			$repo_api_data['is_private'] = true;
		}

		$repo_cache = $this->get_repo_cache( $slug, false, [ 'release_asset_download', 'release_asset' ] );
		$api        = Singleton::get_instance( 'Fragen\Git_Updater\API\API', $this );

		// Update release asset download link.
		if ( $repo_data->release_asset ) {
			if ( ! empty( $repo_cache['release_asset_download'] )
				&& 'bitbucket' !== $repo_api_data['git']
			) {
				$repo_api_data['download_link'] = $channel && $use_channel && ! empty( $versions )
					? reset( $versions )
					: $repo_cache['release_asset_download'];
			} elseif ( isset( $repo_cache['release_asset'] ) && $repo_cache['release_asset'] && null !== $is_private ) {
				// A pre-signed redirect is a bearer URL; never hand one out while
				// the repo's privacy is unknown.
				$_REQUEST['override']           = true;
				$repo_api_data['download_link'] = $api->get_release_asset_redirect( $repo_cache['release_asset'], true, false, $slug );
			}
		}

		// All endpoints: use signed proxy URL for repos that need auth, and never
		// expose auth tokens to clients. Never mint a signed URL while privacy is
		// unknown: proxy_download() must not have to trust the HMAC alone.
		if ( $needs_proxy && null !== $is_private && ! empty( $repo_api_data['download_link'] ) ) {
			// Strictly isolate the token URL to the git-updater-lite update-api route.
			if ( str_contains( $request->get_route(), 'update-api' ) ) {
				$repo_api_data['download_link'] = rest_url( self::$namespace . '/download-token/' . rawurlencode( $slug ) );
			} else {
				$auth_context = $this->get_request_auth_context( $request, $slug );
				$auth_type    = false === $is_private ? 'public' : $auth_context['type'];
				$auth_hash    = 'public' === $auth_type ? '' : $auth_context['hash'];

				// Main plugin continues to get the direct signed URL (12-hour default).
				$repo_api_data['download_link'] = $this->sign_download_url(
					$slug,
					43200,
					(string) $repo_api_data['type'],
					$auth_type,
					$auth_hash
				);
			}
		}

		return $repo_api_data;
	}

	/**
	 * Get Additions plugin|theme API data.
	 *
	 * @param WP_REST_Request $request REST API response.
	 *
	 * @return array<string, mixed>
	 */
	public function get_additions_api_data( WP_REST_Request $request ) {
		$api_data   = [];
		$gu_plugins = Singleton::get_instance( 'Fragen\Git_Updater\Plugin', $this )->get_plugin_configs();
		$gu_themes  = Singleton::get_instance( 'Fragen\Git_Updater\Theme', $this )->get_theme_configs();
		$gu_tokens  = array_merge( $gu_plugins, $gu_themes );
		$additions  = Additions::get_saved_additions();

		foreach ( $additions as $addition ) {
			$slug = $this->get_addition_slug( (array) $addition );

			if ( ! empty( $addition['private_package'] ) ) {
				continue;
			}

			if ( array_key_exists( $slug, $gu_tokens ) ) {
				$file = $gu_tokens[ $slug ]->file;
				$request->set_param( 'slug', $slug );
				$api_data[ $slug ] = $this->get_api_data( $request, $additions );
			}
		}

		return $api_data;
	}

	/**
	 * Get Additions data.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_additions_data() {
		$additions = Additions::get_saved_additions();
		$additions = array_filter(
			$additions,
			function ( $addition ) {
				return ! (bool) $addition['private_package'];
			}
		);

		return $additions;
	}

	/**
	 * Flush individual repository cache.
	 *
	 * @param WP_REST_Request $request REST API response.
	 *
	 * @return stdClass
	 */
	public function flush_repo_cache( $request ) {
		// Test for API key and exit if incorrect.
		$key = (string) $request->get_param( 'key' );
		if ( ! $key || ! hash_equals( (string) get_site_option( 'git_updater_api_key' ), $key ) ) {
			return (object) [ 'error' => 'Bad API key. No flush for you.' ];
		}

		$slug = $request->get_param( 'slug' );
		if ( ! $slug ) {
			return (object) [ 'error' => 'The REST request likely has an invalid query argument. It requires a `slug`.' ];
		}
		\Fragen\Git_Updater\DB\Repo_Cache_Table::instance()->delete_repo_api_data( $slug );

		return (object) [
			'success' => true,
			$slug     => "Repository cache for $slug has been flushed.",
		];
	}

	/**
	 * Check if a slug is flagged as using git-updater-lite in Additions.
	 *
	 * @param string                                $slug The package slug (folder name for plugins, theme slug for themes).
	 * @param array<int, array<string, mixed>>|null $additions Pre-read Additions option; null reads the option.
	 *
	 * @return bool
	 */
	private function has_uses_lite( string $slug, ?array $additions = null ): bool {
		$additions ??= Additions::get_saved_additions();
		foreach ( $additions as $addition ) {
			if ( $this->get_addition_slug( (array) $addition ) === $slug && ! empty( $addition['uses_lite'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Derive an Additions entry's package slug.
	 *
	 * @param array<string, mixed> $addition An entry from `git_updater_additions`.
	 *
	 * @return string
	 */
	private function get_addition_slug( array $addition ): string {
		$type = $addition['type'] ?? '';
		$slug = $addition['slug'] ?? '';

		return str_contains( $type, 'plugin' ) ? dirname( $slug ) : $slug;
	}

	/**
	 * Check if a slug is hard-blocked from the public API.
	 *
	 * The `private_package` flag on the Additions tab means "do not share": the
	 * repo is never served, to anyone, regardless of API key or lite domain.
	 *
	 * @param string                                $slug      The package slug.
	 * @param array<int, array<string, mixed>>|null $additions Pre-read Additions option; null reads the option.
	 *
	 * @return bool
	 */
	private function is_hard_blocked( string $slug, ?array $additions = null ): bool {
		$additions ??= Additions::get_saved_additions();
		foreach ( $additions as $addition ) {
			if ( $this->get_addition_slug( (array) $addition ) === $slug ) {
				return ! empty( $addition['private_package'] );
			}
		}

		return false;
	}

	/**
	 * Whether a repo requires an authorized caller to be served.
	 *
	 * Known-private repos always require auth. Unknown privacy (meta missing or
	 * the host parser omitted the flag) fails closed only where the signed proxy
	 * would be used; a known-public repo stays open.
	 *
	 * @param bool|null $is_private  Whether the remote repo is non-public; null if unknown.
	 * @param bool      $needs_proxy Whether the response would use the signed proxy.
	 *
	 * @return bool
	 */
	private function requires_auth( ?bool $is_private, bool $needs_proxy = false ): bool {
		return null === $is_private ? $needs_proxy : $is_private;
	}

	/**
	 * Whether a slug needs the signed download proxy.
	 *
	 * @param string                                $slug      Package slug.
	 * @param bool|null                             $is_private Privacy state, or null when unknown.
	 * @param string                                $git       Git host.
	 * @param array<int, array<string, mixed>>|null $additions Pre-read Additions option.
	 *
	 * @return bool
	 */
	private function needs_proxy( string $slug, ?bool $is_private, string $git, ?array $additions = null ): bool {
		$options = $this->get_class_vars( 'API\API', 'options' );

		return true === $is_private
			|| ! empty( $options[ $slug ] )
			|| in_array( $git, [ 'gitlab', 'gitea' ], true )
			|| $this->has_uses_lite( $slug, $additions );
	}

	/**
	 * Whether the request presents a valid credential for the slug.
	 *
	 * Two independent credentials are accepted: the shared REST API key, or an
	 * approved git-updater-lite client key for that slug.
	 *
	 * @param WP_REST_Request $request REST API response.
	 * @param string          $slug    The package slug.
	 *
	 * @return bool
	 */
	private function request_is_authorized( WP_REST_Request $request, string $slug ): bool {
		$context = $this->get_request_auth_context( $request, $slug );

		return 'public' !== $context['type'];
	}

	/**
	 * Resolve the credential context for a request.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @param string          $slug    Package slug.
	 *
	 * @return array{type: string, hash: string} Credential type and hash.
	 */
	private function get_request_auth_context( WP_REST_Request $request, string $slug ): array {
		$key = $request->get_param( 'key' );
		if ( ! empty( $key ) && hash_equals( (string) get_site_option( 'git_updater_api_key' ), (string) $key ) ) {
			return [
				'type' => 'api',
				'hash' => hash( 'sha256', (string) $key ),
			];
		}

		$provided = sanitize_text_field( $request->get_header( 'X-GU-Lite-Key' ) );
		if ( '' !== $provided ) {
			$hash = hash( 'sha256', $provided );
			if ( \Fragen\Git_Updater\Lite_Clients::is_approved_client_key( $slug, $hash ) ) {
				return [
					'type' => 'lite',
					'hash' => $hash,
				];
			}
		}

		return [
			'type' => 'public',
			'hash' => '',
		];
	}

	/**
	 * Validate a signed URL's repo type and credential context.
	 *
	 * Legacy URLs without a context are accepted for backward compatibility.
	 *
	 * @param string              $slug         Package slug.
	 * @param string              $context      Signed context, or '' for legacy.
	 * @param array<string,mixed> $repo_api_data Resolved repo metadata.
	 *
	 * @return bool
	 */
	private function validate_download_context( string $slug, string $context, array $repo_api_data ): bool {
		if ( '' === $context ) {
			return true;
		}

		$parts = explode( ':', $context, 3 );
		if ( 3 !== count( $parts ) ) {
			return false;
		}

		[ $repo_type, $auth_type, $auth_hash ] = $parts;
		if ( (string) ( $repo_api_data['type'] ?? '' ) !== $repo_type ) {
			return false;
		}

		if ( 'public' === $auth_type ) {
			return '' === $auth_hash;
		}

		if ( 'api' === $auth_type ) {
			$current_key = (string) get_site_option( 'git_updater_api_key' );
			if ( '' === $current_key || ! preg_match( '/^[a-f0-9]{64}$/', $auth_hash ) ) {
				return false;
			}

			return hash_equals( hash( 'sha256', $current_key ), $auth_hash );
		}

		if ( 'lite' === $auth_type ) {
			return (bool) preg_match( '/^[a-f0-9]{64}$/', $auth_hash )
				&& \Fragen\Git_Updater\Lite_Clients::is_approved_client_key( $slug, $auth_hash );
		}

		return false;
	}

	/**
	 * Record an unapproved lite client key as pending for a slug.
	 *
	 * Runs before the enforcement gate so shimmed legacy clients and proactive
	 * Lite clients can be approved even though their first request is denied.
	 * Only called for private packages.
	 *
	 * @param WP_REST_Request $request REST API response.
	 * @param string          $slug    The package slug.
	 *
	 * @return void
	 */
	private function maybe_record_pending_client( WP_REST_Request $request, string $slug ): void {
		$provided = sanitize_text_field( $request->get_header( 'X-GU-Lite-Key' ) );
		if ( '' === $provided ) {
			return;
		}

		$hash = hash( 'sha256', $provided );
		if ( \Fragen\Git_Updater\Lite_Clients::is_approved_client_key( $slug, $hash ) ) {
			return;
		}

		$label = sanitize_text_field( $request->get_header( 'X-GU-Client-Label' ) );
		\Fragen\Git_Updater\Lite_Clients::record_pending_client( $slug, $hash, $label );
	}

	/**
	 * Generate a signed download URL for the proxy endpoint.
	 *
	 * @param string $slug        The package slug.
	 * @param int    $ttl_seconds Time-to-live in seconds. Default 43200 (12 hours).
	 * @param string $repo_type   Package type: plugin or theme.
	 * @param string $auth_type   Credential type: public, api, or lite.
	 * @param string $auth_hash   Credential hash; empty for public.
	 *
	 * @return string
	 */
	private function sign_download_url( string $slug, int $ttl_seconds = 43200, string $repo_type = 'plugin', string $auth_type = 'public', string $auth_hash = '' ): string {
		$expires   = time() + $ttl_seconds;
		$context   = $repo_type . ':' . $auth_type . ':' . $auth_hash;
		$payload   = (string) wp_json_encode(
			[
				'v'       => 2,
				'slug'    => $slug,
				'expires' => $expires,
				'context' => $context,
			]
		);
		$secret    = wp_salt( 'auth' );
		$signature = hash_hmac( 'sha256', $payload, $secret );

		return add_query_arg(
			[
				'expires'   => $expires,
				'signature' => $signature,
				'ctx'       => $context,
			],
			rest_url( self::$namespace . '/download/' . rawurlencode( $slug ) )
		);
	}

	/**
	 * Verify a signed download request.
	 *
	 * @param string $slug      The package slug.
	 * @param int    $expires   Unix timestamp when the signature expires.
	 * @param string $signature The HMAC-SHA256 signature to verify.
	 * @param string $context   Signed context, or '' for a legacy URL.
	 *
	 * @return bool
	 */
	private function verify_download_signature( string $slug, int $expires, string $signature, string $context = '' ): bool {
		if ( $expires < time() ) {
			return false;
		}
		$payload = (string) wp_json_encode(
			[
				'v'       => 2,
				'slug'    => $slug,
				'expires' => $expires,
				'context' => $context,
			]
		);
		if ( '' === $context ) {
			$payload = $slug . '|' . $expires;
		}
		$secret   = wp_salt( 'auth' );
		$expected = hash_hmac( 'sha256', $payload, $secret );

		$valid = hash_equals( $expected, $signature );

		if ( ! $valid ) {
			/*
			 * Log the slug and expiry only. The expected signature and the secret
			 * length are a working credential for this payload, so never write
			 * them to the log unless explicitly debugging.
			 */
			$detail = apply_filters( 'gu_debug_download_signature', false )
				? sprintf( ', sig=%s, expected=%s, secret_len=%d', $signature, $expected, strlen( $secret ) )
				: '';
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log(
				sprintf(
					'git-updater verify_signature: slug=%s, expires=%d%s',
					$slug,
					$expires,
					$detail
				)
			);
		}

		return $valid;
	}

	/**
	 * Redact query strings from a URL before logging it.
	 *
	 * Pre-signed release-asset URLs carry their credential in the query string.
	 *
	 * @param string $url URL to redact.
	 *
	 * @return string
	 */
	private function redact_url_for_log( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '[redacted-url]';
		}

		$redacted = ( $parts['scheme'] ?? 'https' ) . '://' . $parts['host'] . ( $parts['path'] ?? '' );
		if ( isset( $parts['query'] ) ) {
			$redacted .= '?[redacted]';
		}

		return $redacted;
	}

	/**
	 * Generate a short-lived download token for git-updater-lite.
	 *
	 * @param WP_REST_Request $request REST API request with slug.
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public function get_download_token( WP_REST_Request $request ) {
		$slug = $request->get_param( 'slug' );

		// Standard repo validation (hard block, repo existence, upstream resolution).
		// Runs first because the privacy decision below needs `is_private`.
		$repo_api_data = $this->build_download_metadata( $slug );
		if ( is_wp_error( $repo_api_data ) ) {
			return $repo_api_data;
		}

		if ( empty( $repo_api_data['needs_proxy'] ) ) {
			return new WP_Error(
				'gu_no_proxy',
				'Specified repo does not use the download proxy.',
				[ 'status' => 403 ]
			);
		}

		$is_private = $repo_api_data['is_private'] ?? null;

		/*
		 * Never mint a signed proxy URL while the repo's privacy is unknown:
		 * proxy_download() would have to trust the HMAC alone. Record a presented
		 * key first so a legitimate Lite client can still be approved.
		 */
		if ( null === $is_private ) {
			$this->maybe_record_pending_client( $request, $slug );

			return new WP_Error(
				'gu_unauthorized_domain',
				'Package privacy is unknown. Please try again later.',
				[ 'status' => 403 ]
			);
		}

		// Private repos are withheld unless the caller presents the REST API key
		// or an approved lite client key for this slug. Record a presented key
		// before the gate so it can be approved after the denial.
		if ( $is_private ) {
			$this->maybe_record_pending_client( $request, $slug );
		}

		if ( $this->requires_auth( $is_private )
			&& ! $this->request_is_authorized( $request, $slug ) ) {
			return new WP_Error(
				'gu_unauthorized_domain',
				'Domain not authorized for this package. Please contact the plugin developer.',
				[ 'status' => 403 ]
			);
		}

		// Generate and return short-lived signed URL (60 seconds for lite).
		$auth_context = $this->get_request_auth_context( $request, $slug );
		$auth_type    = $is_private ? $auth_context['type'] : 'public';
		$auth_hash    = 'public' === $auth_type ? '' : $auth_context['hash'];
		$signed_url   = $this->sign_download_url(
			$slug,
			60,
			(string) $repo_api_data['type'],
			$auth_type,
			$auth_hash
		);

		return rest_ensure_response( [ 'download_link' => $signed_url ] );
	}

	/**
	 * Proxy download endpoint: fetches the package from the upstream
	 * provider using stored auth tokens and streams it to the client.
	 *
	 * @param WP_REST_Request $request REST API request with slug, expires, signature.
	 *
	 * @return WP_Error|void
	 *
	 * @phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_error_log
	 * @phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	 * @phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fread
	 * @phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	 * @phpcs:disable WordPress.PHP.YodaConditions.NotYoda
	 */
	public function proxy_download( WP_REST_Request $request ) {
		$slug      = $request->get_param( 'slug' );
		$expires   = (int) $request->get_param( 'expires' );
		$signature = $request->get_param( 'signature' );
		$ctx       = $request->get_param( 'ctx' );

		// A direct call (unit test or internal caller) has no route default.
		// Treat it as the default public context; the signature still has to
		// match, so a private API/Lite context cannot be replayed this way.
		if ( null === $ctx ) {
			$ctx = 'plugin:public:';
		}

		if ( ! is_string( $ctx ) || strlen( $ctx ) > 256 ) {
			return new WP_Error(
				'gu_invalid_signature',
				'Download link has expired or is invalid.',
				[ 'status' => 403 ]
			);
		}

		if ( ! $this->verify_download_signature( $slug, $expires, $signature, $ctx ) ) {
			return new WP_Error(
				'gu_invalid_signature',
				'Download link has expired or is invalid.',
				[ 'status' => 403 ]
			);
		}

		try {
			// Resolve upstream URL + auth headers server-side.
			$repo_api_data = $this->build_download_metadata( $slug );
			if ( is_wp_error( $repo_api_data ) ) {
				error_log(
					sprintf(
						'git-updater proxy_download: build_download_metadata failed for slug=%s, code=%s, message=%s',
						$slug,
						$repo_api_data->get_error_code(),
						$repo_api_data->get_error_message()
					)
				);
				return $repo_api_data;
			}

			// Fail closed: a signed URL is not enough when the repo's privacy is
			// unknown. Such URLs are no longer minted; this rejects stale links.
			if ( ! isset( $repo_api_data['is_private'] ) ) {
				return new WP_Error(
					'gu_private_package',
					'Specified repo is not shared.',
					[ 'status' => 403 ]
				);
			}

			if ( ! $this->validate_download_context( $slug, $ctx, $repo_api_data ) ) {
				return new WP_Error(
					'gu_invalid_signature',
					'Download link has expired or is invalid.',
					[ 'status' => 403 ]
				);
			}

			$download_url = $repo_api_data['download_link'] ?? '';
			$auth_args    = $repo_api_data['auth_header'] ?? [];

			if ( empty( $download_url ) ) {
				return new WP_Error(
					'gu_no_download_link',
					'No download link available for this package.',
					[ 'status' => 404 ]
				);
			}

			// Create temp file and register cleanup in case of fatal error or disconnect.
			$temp_file = wp_tempnam( "gu_download_{$slug}" );
			$this->register_temp_file_cleanup( $temp_file );

			// Fetch upstream with auth headers (Authorization + Accept + identification).
			$upstream_args = array_merge(
				$auth_args,
				[
					'stream'   => true,
					'filename' => $temp_file,
				]
			);
			$upstream      = wp_remote_get( $download_url, $upstream_args );

			if ( is_wp_error( $upstream ) ) {
				error_log(
					sprintf(
						'git-updater proxy_download: upstream fetch failed for slug=%s, url=%s, error=%s',
						$slug,
						$this->redact_url_for_log( $download_url ),
						$upstream->get_error_message()
					)
				);
				return new WP_Error(
					'gu_upstream_error',
					'Failed to download package from upstream: ' . $upstream->get_error_message(),
					[ 'status' => 502 ]
				);
			}

			$status_code = wp_remote_retrieve_response_code( $upstream );
			if ( 200 !== $status_code ) {
				error_log(
					sprintf(
						'git-updater proxy_download: upstream returned HTTP %d for slug=%s, url=%s',
						$status_code,
						$slug,
						$this->redact_url_for_log( $download_url )
					)
				);
				return new WP_Error(
					'gu_upstream_http_error',
					"Upstream returned HTTP {$status_code}.",
					[ 'status' => 502 ]
				);
			}

			// Validate that upstream returned a zip file, not an HTML error page.
			$fp   = fopen( $temp_file, 'rb' );
			$head = fread( $fp, 4 );
			fclose( $fp );

			if ( $head !== "PK\x03\x04" ) {
				wp_delete_file( $temp_file );
				return new WP_Error(
					'gu_not_a_zip',
					'Upstream did not return a valid zip file.',
					[ 'status' => 502 ]
				);
			}

			// Stream binary zip directly — WP_REST_Response JSON-encodes the body.
			$this->send_file( $temp_file, sanitize_file_name( $slug . '.zip' ) );
		} catch ( \Throwable $e ) {
			error_log(
				sprintf(
					'git-updater proxy_download: exception for slug=%s: %s in %s:%d',
					$slug,
					$e->getMessage(),
					$e->getFile(),
					$e->getLine()
				)
			);
			return new WP_Error(
				'gu_proxy_exception',
				'Proxy download failed: ' . $e->getMessage(),
				[ 'status' => 502 ]
			);
		}
	}

	/**
	 * Send a file as a binary download response and terminate.
	 *
	 * Protected so tests can override to capture content without calling exit.
	 *
	 * @param string $file     Absolute path to the file.
	 * @param string $filename Download filename for Content-Disposition.
	 *
	 * @return void
	 *
	 * @codeCoverageIgnore — overridden in tests; production calls exit.
	 */
	protected function send_file( string $file, string $filename ): void {
		if ( ob_get_level() ) {
			ob_end_clean();
		}

		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . filesize( $file ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Transfer-Encoding: binary' );

		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		wp_delete_file( $file );
		exit;
	}

	/**
	 * Register a shutdown function to clean up a temp file.
	 *
	 * @codeCoverageIgnore — shutdown callbacks cannot be tested without terminating PHP.
	 *
	 * @param string $temp_file Absolute path to the temp file.
	 *
	 * @return void
	 */
	private function register_temp_file_cleanup( string $temp_file ): void {
		register_shutdown_function(
			function () use ( $temp_file ) {
				if ( file_exists( $temp_file ) ) {
					wp_delete_file( $temp_file );
				}
			}
		);
	}

	/**
	 * Resolve the upstream download URL and auth headers for a slug.
	 * Used internally by the download proxy — never exposed to clients.
	 *
	 * @param string $slug The package slug.
	 *
	 * @return array<string, mixed>|WP_Error { download_link, auth_header } or error.
	 */
	protected function build_download_metadata( string $slug ): array|WP_Error {
		$gu_plugins = Singleton::get_instance( 'Fragen\Git_Updater\Plugin', $this )->get_plugin_configs();
		$gu_themes  = Singleton::get_instance( 'Fragen\Git_Updater\Theme', $this )->get_theme_configs();
		$gu_repos   = array_merge( $gu_plugins, $gu_themes );

		// Don't allow non-shared repos via this API. Set via Additions tab.
		$additions = Additions::get_saved_additions();
		if ( $this->is_hard_blocked( $slug, $additions ) ) {
			return new WP_Error(
				'gu_private_package',
				'Specified repo is not shared.',
				[ 'status' => 403 ]
			);
		}

		if ( ! array_key_exists( $slug, $gu_repos ) ) {
			return new WP_Error(
				'gu_repo_not_found',
				'Specified repo does not exist.',
				[ 'status' => 404 ]
			);
		}

		add_filter( 'gu_disable_wpcron', '__return_false' );
		$repo_data = Singleton::get_instance( 'Fragen\Git_Updater\Base', $this )->get_remote_repo_meta( $gu_repos[ $slug ] );

		if ( ! is_object( $repo_data ) || '0.0.0' === $repo_data->remote_version ) {
			return new WP_Error(
				'gu_api_error',
				'API data response is incorrect.',
				[ 'status' => 502 ]
			);
		}

		$download_link = $repo_data->download_link ?? '';
		$is_private    = $repo_data->is_private ?? null;
		$needs_proxy   = $this->needs_proxy( $slug, $is_private, (string) $repo_data->git, $additions );
		$api           = Singleton::get_instance( 'Fragen\Git_Updater\API\API', $this );

		// Override download_link for release assets.
		//
		// Precedence for determining "is a release asset?":
		// 1. Cached release_asset_download or release_asset entry — present
		// whenever the repo was previously resolved as a release asset.
		// 2. The boolean $repo_data->release_asset property from the Plugin
		// class header scan (may be absent in test isolation).
		//
		// This makes build_download_metadata() resilient to the Plugin
		// singleton being reset between tests while still respecting the
		// redirect-following branch used when an AWS S3 redirect URL has
		// expired in cache.
		$repo_cache = $this->get_repo_cache( $slug, false, [ 'release_asset_download', 'release_asset_redirect', 'release_asset' ] );

		$build_auth = true;

		// If the cached release_asset_download is available, prefer it.
		// This works even when the Plugin singleton has been reset (e.g. test
		// isolation) and regardless of the $repo_data->release_asset header.
		if ( ! empty( $repo_cache['release_asset_download'] )
			&& empty( $repo_cache['release_asset_redirect'] )
		) {
			$download_link = $repo_cache['release_asset_download'];
		} elseif (
			( ! empty( $repo_data->release_asset ) || ! empty( $repo_cache['release_asset'] ) )
			&& ! empty( $repo_cache['release_asset'] )
			&& 'bitbucket' !== $repo_data->git
		) {
			$download_link = $api->get_release_asset_redirect( $repo_cache['release_asset'], true, true, $slug );
			$build_auth    = false; // Pre-signed redirect URL — no auth headers.
		}

		// Build auth headers server-side (Authorization + Accept + identification),
		// after the final download_link has been resolved.
		$auth_header = [];
		if ( $build_auth && $download_link ) {
			$auth_header = $api->add_auth_header( [], $download_link );
			$auth_header = $api->unset_release_asset_auth( $auth_header, $download_link );
			$auth_header = $api->add_accept_header( $auth_header, $download_link );
		}

		$result = [
			'download_link' => $download_link,
			'type'          => $repo_data->type,
			'needs_proxy'   => $needs_proxy,
			// Surface privacy so callers with request context can gate on it
			// without a second remote fetch. Null means the host meta did not
			// report a privacy flag.
			'is_private'    => $is_private,
		];

		if ( ! empty( $auth_header['headers'] ) ) {
			$result['auth_header'] = $auth_header;
		}

		return $result;
	}

	/**
	 * Reset branch of plugin/theme by removing from saved options.
	 *
	 * @param WP_REST_Request $request REST API response.
	 *
	 * @throws UnexpectedValueException Under multiple bad or missing params.
	 * @return void
	 */
	public function reset_branch( WP_REST_Request $request ) {
		$rest_update = new Rest_Update();
		$start       = microtime( true );
		$echo_args   = [
			'plugin' => $request->get_param( 'plugin' ),
			'theme'  => $request->get_param( 'theme' ),
		];

		try {
			// Test for API key and exit if incorrect.
			$key = (string) $request->get_param( 'key' );
			if ( ! $key || ! hash_equals( (string) get_site_option( 'git_updater_api_key' ), $key ) ) {
				throw new UnexpectedValueException( 'Bad API key. No branch reset for you.' );
			}

			$plugin_slug = $request->get_param( 'plugin' );
			$theme_slug  = $request->get_param( 'theme' );
			$options     = $this->get_class_vars( 'Base', 'options' );
			$slug        = ! empty( $plugin_slug ) ? $plugin_slug : $theme_slug;

			if ( ( empty( $plugin_slug ) && empty( $theme_slug ) ) || ! isset( $options[ $slug ] ) ) {
				throw new UnexpectedValueException( 'No plugin or theme specified for branch reset.' );
			}

			$this->set_repo_cache( 'current_branch', '', $slug );

			$response = [
				'success'      => true,
				'messages'     => 'Reset to primary branch complete.',
				'webhook'      => $echo_args,
				'elapsed_time' => round( ( microtime( true ) - $start ) * 1000, 2 ) . ' ms',
			];
			$rest_update->log_exit( $response, 200 );

		} catch ( Exception $e ) {
			$response = [
				'success'      => false,
				'messages'     => $e->getMessage(),
				'webhook'      => $echo_args,
				'elapsed_time' => round( ( microtime( true ) - $start ) * 1000, 2 ) . ' ms',
			];
			$rest_update->log_exit( $response, 418 );
		}
	}
}
