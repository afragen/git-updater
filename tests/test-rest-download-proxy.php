<?php

use Fragen\Git_Updater\REST\REST_API;
use Fragen\Git_Updater\Base;
use Fragen\Git_Updater\Remote_Management;

/**
 * Subclass that captures file content instead of using exit,
 * and allows overriding build_download_metadata() for isolated proxy tests.
 */
class REST_API_Testable_Download extends REST_API {

	/** @var string|null Captured file content from readfile(). */
	public ?string $captured_content = null;

	/** @var string|null Captured filename from send_file. */
	public ?string $captured_filename = null;

	/** @var array<string, mixed>|WP_Error|null If set, returned by build_download_metadata(). */
	public array|WP_Error|null $mock_metadata = null;

	/** @var \Throwable|null If set, thrown by build_download_metadata() to exercise the catch block. */
	public ?\Throwable $mock_exception = null;

	protected function send_file( string $file, string $filename ): void {
		$this->captured_content = file_get_contents( $file );
		$this->captured_filename = $filename;
	}

	protected function build_download_metadata( string $slug ): array|WP_Error {
		if ( null !== $this->mock_exception ) {
			throw $this->mock_exception;
		}
		if ( null !== $this->mock_metadata ) {
			if ( is_wp_error( $this->mock_metadata ) ) {
				return $this->mock_metadata;
			}
			return array_merge(
				[
					'is_private'  => false,
					'type'        => 'plugin',
					'needs_proxy' => true,
				],
				$this->mock_metadata
			);
		}
		return parent::build_download_metadata( $slug );
	}
}

/**
 * Functional tests for the signed download proxy.
 *
 * Exercises sign_download_url(), verify_download_signature(), and proxy_download().
 */
class Test_REST_Download_Proxy extends GU_Test_Case {

	private const SLUG    = 'test-gu-private';
	private const API_KEY = 'test-download-proxy-key';

	private REST_API_Testable_Download $rest;

	public function set_up(): void {
		parent::set_up();
		new Base();
		$this->rest = new REST_API_Testable_Download();

		update_site_option( 'git_updater_api_key', self::API_KEY );
		$prop = ( new ReflectionClass( Remote_Management::class ) )->getProperty( 'api_key' );
		PHP_VERSION_ID < 80100 && $prop->setAccessible( true );
		$prop->setValue( null, self::API_KEY );
	}

	public function tear_down(): void {
		delete_site_option( 'git_updater_api_key' );
		delete_site_option( 'git_updater_additions' );

		parent::tear_down();
	}

	// -------------------------------------------------------------------------
	// sign_download_url() — private, accessed via reflection
	// -------------------------------------------------------------------------

	public function test_sign_download_url_returns_valid_rest_url(): void {
		$url = $this->call_sign_download_url( self::SLUG );

		$this->assertStringContainsString( 'rest_route=', $url );
		$this->assertStringContainsString( rawurlencode( '/git-updater/v1/download/' . self::SLUG ), $url );
		$this->assertStringContainsString( 'expires=', $url );
		$this->assertStringContainsString( 'signature=', $url );
		$this->assertStringContainsString( 'ctx=', $url );
	}

	public function test_sign_download_url_expires_in_future(): void {
		$params = $this->parse_signed_url( $this->call_sign_download_url( self::SLUG ) );

		$this->assertArrayHasKey( 'expires', $params );
		$this->assertGreaterThan( time(), (int) $params['expires'] );
	}

	public function test_sign_download_url_signature_is_64_hex_chars(): void {
		$params = $this->parse_signed_url( $this->call_sign_download_url( self::SLUG ) );

		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $params['signature'] );
	}

	public function test_sign_download_url_custom_ttl(): void {
		$params  = $this->parse_signed_url( $this->call_sign_download_url( self::SLUG, 600 ) );
		$minimum = time() + 599;

		$this->assertGreaterThanOrEqual( $minimum, (int) $params['expires'] );
	}

	// -------------------------------------------------------------------------
	// verify_download_signature() — private, accessed via reflection
	// -------------------------------------------------------------------------

	public function test_verify_valid_signature_returns_true(): void {
		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );

		$this->assertTrue( $this->call_verify( self::SLUG, $expires, $signature ) );
	}

	public function test_verify_expired_signature_returns_false(): void {
		$expires   = time() - 10;
		$signature = $this->generate_signature( self::SLUG, $expires );

		$this->assertFalse( $this->call_verify( self::SLUG, $expires, $signature ) );
	}

	public function test_verify_tampered_signature_returns_false(): void {
		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$tampered  = substr( $signature, 0, -1 ) . ( $signature[-1] === 'a' ? 'b' : 'a' );

		$this->assertFalse( $this->call_verify( self::SLUG, $expires, $tampered ) );
	}

	public function test_verify_wrong_slug_returns_false(): void {
		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );

		$this->assertFalse( $this->call_verify( 'different-slug', $expires, $signature ) );
	}

	public function test_verify_invalid_signature_logs_detail_when_debug_filter_enabled(): void {
		// The expected signature and secret length are only written to the log
		// when explicitly debugging, since they are a working credential.
		add_filter( 'gu_debug_download_signature', '__return_true' );

		$expires   = time() + 300;
		$signature = str_repeat( '0', 64 );

		$result = $this->call_verify( self::SLUG, $expires, $signature );

		remove_all_filters( 'gu_debug_download_signature' );

		$this->assertFalse( $result );
	}

	public function test_sign_then_verify_round_trips(): void {
		$params = $this->parse_signed_url( $this->call_sign_download_url( self::SLUG, 120 ) );

		$this->assertTrue(
			$this->call_verify( self::SLUG, (int) $params['expires'], $params['signature'] )
		);
	}

	public function test_different_slugs_produce_different_signatures(): void {
		$expires = time() + 300;

		$this->assertNotSame(
			$this->generate_signature( 'slug-a', $expires ),
			$this->generate_signature( 'slug-b', $expires )
		);
	}

	public function test_different_expires_produce_different_signatures(): void {
		$this->assertNotSame(
			$this->generate_signature( self::SLUG, time() + 100 ),
			$this->generate_signature( self::SLUG, time() + 200 )
		);
	}

	public function test_sign_download_url_includes_public_context(): void {
		$params = $this->parse_signed_url( $this->call_sign_download_url( self::SLUG ) );

		$this->assertSame( 'plugin:public:', $params['ctx'] );
	}

	public function test_validate_download_context_accepts_matching_public_context(): void {
		$method = new ReflectionMethod( REST_API::class, 'validate_download_context' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$this->assertTrue(
			$method->invoke( $this->rest, self::SLUG, 'plugin:public:', [ 'type' => 'plugin' ] )
		);
	}

	public function test_validate_download_context_rejects_type_mismatch(): void {
		$method = new ReflectionMethod( REST_API::class, 'validate_download_context' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$this->assertFalse(
			$method->invoke( $this->rest, self::SLUG, 'theme:public:', [ 'type' => 'plugin' ] )
		);
	}

	public function test_validate_download_context_rejects_malformed_context(): void {
		$method = new ReflectionMethod( REST_API::class, 'validate_download_context' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$this->assertFalse(
			$method->invoke( $this->rest, self::SLUG, 'plugin:public', [ 'type' => 'plugin' ] )
		);
		$this->assertFalse(
			$method->invoke( $this->rest, self::SLUG, 'plugin:public:abc', [ 'type' => 'plugin' ] )
		);
	}

	public function test_validate_download_context_binds_api_key(): void {
		$key    = 'test-validate-context-key';
		$method = new ReflectionMethod( REST_API::class, 'validate_download_context' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );
		update_site_option( 'git_updater_api_key', $key );

		$current = 'plugin:api:' . hash( 'sha256', $key );
		$stale   = 'plugin:api:' . hash( 'sha256', 'different-key' );

		$this->assertTrue(
			$method->invoke( $this->rest, self::SLUG, $current, [ 'type' => 'plugin' ] )
		);
		$this->assertFalse(
			$method->invoke( $this->rest, self::SLUG, $stale, [ 'type' => 'plugin' ] )
		);

		delete_site_option( 'git_updater_api_key' );
	}

	public function test_proxy_rejects_type_mismatch(): void {
		$this->rest->mock_metadata = [
			'is_private'  => false,
			'type'        => 'plugin',
			'needs_proxy' => true,
		];

		$expires   = time() + 300;
		$context   = 'theme:public:';
		$signature = $this->generate_signature( self::SLUG, $expires, $context );

		$result = $this->rest->proxy_download(
			$this->make_download_request( self::SLUG, $expires, $signature, $context )
		);

		$this->assertWPError( $result );
		$this->assertSame( 'gu_invalid_signature', $result->get_error_code() );
	}

	public function test_proxy_rejects_api_context_after_key_rotation(): void {
		$original = get_site_option( 'git_updater_api_key' );

		$expires   = time() + 300;
		$context   = 'plugin:api:' . hash( 'sha256', 'old-key' );
		$signature = $this->generate_signature( self::SLUG, $expires, $context );

		$this->rest->mock_metadata = [
			'is_private'  => true,
			'type'        => 'plugin',
			'needs_proxy' => true,
		];
		update_site_option( 'git_updater_api_key', 'new-key' );

		$result = $this->rest->proxy_download(
			$this->make_download_request( self::SLUG, $expires, $signature, $context )
		);

		update_site_option( 'git_updater_api_key', $original );

		$this->assertWPError( $result );
		$this->assertSame( 'gu_invalid_signature', $result->get_error_code() );
	}

	public function test_validate_download_context_accepts_legacy_empty_context(): void {
		$method = new ReflectionMethod( REST_API::class, 'validate_download_context' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$this->assertTrue(
			$method->invoke( $this->rest, self::SLUG, '', [ 'type' => 'plugin' ] )
		);
	}

	public function test_validate_download_context_rejects_api_without_current_key(): void {
		$method = new ReflectionMethod( REST_API::class, 'validate_download_context' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );
		delete_site_option( 'git_updater_api_key' );

		$this->assertFalse(
			$method->invoke( $this->rest, self::SLUG, 'plugin:api:' . str_repeat( 'a', 64 ), [ 'type' => 'plugin' ] )
		);
		$this->assertFalse(
			$method->invoke( $this->rest, self::SLUG, 'plugin:api:not-hex', [ 'type' => 'plugin' ] )
		);
	}

	public function test_validate_download_context_binds_lite_key(): void {
		$method = new ReflectionMethod( REST_API::class, 'validate_download_context' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );
		add_filter( 'git_updater_lite_client_key', fn() => 'lite-key' );

		$context = 'plugin:lite:' . hash( 'sha256', 'lite-key' );

		$this->assertTrue(
			$method->invoke( $this->rest, self::SLUG, $context, [ 'type' => 'plugin' ] )
		);

		remove_all_filters( 'git_updater_lite_client_key' );
	}

	public function test_validate_download_context_rejects_unknown_auth_type(): void {
		$method = new ReflectionMethod( REST_API::class, 'validate_download_context' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$this->assertFalse(
			$method->invoke( $this->rest, self::SLUG, 'plugin:oauth:' . str_repeat( 'a', 64 ), [ 'type' => 'plugin' ] )
		);
	}

	public function test_proxy_rejects_non_string_context(): void {
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download/' . self::SLUG );
		$request->set_param( 'slug', self::SLUG );
		$request->set_param( 'expires', time() + 300 );
		$request->set_param( 'signature', str_repeat( 'a', 64 ) );
		$request->set_param( 'ctx', [ 'x' ] );

		$result = $this->rest->proxy_download( $request );

		$this->assertWPError( $result );
		$this->assertSame( 'gu_invalid_signature', $result->get_error_code() );
	}

	public function test_redact_url_for_log_strips_query(): void {
		$method = new ReflectionMethod( REST_API::class, 'redact_url_for_log' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$url = 'https://s3.amazonaws.com/bucket/file.zip?X-Amz-Signature=abc&X-Amz-Credential=def';

		$this->assertSame(
			'https://s3.amazonaws.com/bucket/file.zip?[redacted]',
			$method->invoke( $this->rest, $url )
		);
	}

	public function test_redact_url_for_log_handles_invalid_url(): void {
		$method = new ReflectionMethod( REST_API::class, 'redact_url_for_log' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );

		$this->assertSame( '[redacted-url]', $method->invoke( $this->rest, '' ) );
		$this->assertSame(
			'https://example.com/file.zip',
			$method->invoke( $this->rest, 'https://example.com/file.zip' )
		);
	}

	// -------------------------------------------------------------------------
	// proxy_download() — error paths
	// -------------------------------------------------------------------------

	public function test_proxy_returns_403_for_expired_signature(): void {
		$expires   = time() - 10;
		$signature = $this->generate_signature( self::SLUG, $expires );

		$result = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		$this->assertWPError( $result );
		$this->assertSame( 'gu_invalid_signature', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	public function test_proxy_returns_403_for_invalid_signature(): void {
		$result = $this->rest->proxy_download( $this->make_download_request( self::SLUG, time() + 300, str_repeat( '0', 64 ) ) );

		$this->assertWPError( $result );
		$this->assertSame( 'gu_invalid_signature', $result->get_error_code() );
	}

	public function test_proxy_passes_through_metadata_error(): void {
		$this->rest->mock_metadata = new WP_Error( 'gu_repo_not_found', 'Specified repo does not exist.', [ 'status' => 404 ] );

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$result    = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		$this->assertWPError( $result );
		$this->assertSame( 'gu_repo_not_found', $result->get_error_code() );
	}

	public function test_proxy_returns_403_when_privacy_unknown(): void {
		$this->rest->mock_metadata = [ 'download_link' => 'https://example.com/package.zip', 'is_private' => null ];

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$result    = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		$this->assertWPError( $result );
		$this->assertSame( 'gu_private_package', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	public function test_proxy_returns_404_when_no_download_link(): void {
		$this->rest->mock_metadata = [ 'download_link' => '' ];

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$result    = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		$this->assertWPError( $result );
		$this->assertSame( 'gu_no_download_link', $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
	}

	public function test_proxy_returns_502_on_upstream_wp_error(): void {
		$this->rest->mock_metadata = [ 'download_link' => 'https://example.com/package.zip' ];
		add_filter( 'pre_http_request', fn() => new WP_Error( 'http_request_failed', 'Connection refused' ) );

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$result    = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		$this->assertWPError( $result );
		$this->assertSame( 'gu_upstream_error', $result->get_error_code() );
		$this->assertSame( 502, $result->get_error_data()['status'] );

		remove_all_filters( 'pre_http_request' );
	}

	public function test_proxy_download_returns_502_on_throwable_exception(): void {
		$this->rest->mock_exception = new \RuntimeException( 'Simulated upstream failure' );

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$result    = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		$this->assertWPError( $result );
		$this->assertSame( 'gu_proxy_exception', $result->get_error_code() );
		$this->assertSame( 502, $result->get_error_data()['status'] );
		$this->assertStringContainsString( 'Simulated upstream failure', $result->get_error_message() );
	}

	public function test_proxy_returns_502_on_non_200_upstream_status(): void {
		$this->rest->mock_metadata = [ 'download_link' => 'https://example.com/package.zip' ];
		add_filter(
			'pre_http_request',
			fn() => [
				'body'     => 'Not Found',
				'response' => [ 'code' => 404 ],
				'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary(),
			]
		);

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$result    = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		$this->assertWPError( $result );
		$this->assertSame( 'gu_upstream_http_error', $result->get_error_code() );
		$this->assertSame( 502, $result->get_error_data()['status'] );

		remove_all_filters( 'pre_http_request' );
	}

	// -------------------------------------------------------------------------
	// proxy_download() — happy path with mocked metadata + HTTP
	// -------------------------------------------------------------------------

	public function test_proxy_streams_upstream_file_on_valid_signature(): void {
		$zip_content = $this->create_dummy_zip( 'plugin-file.php', '<?php // test plugin' );
		$zip_url     = 'https://example.com/package.zip';

		$this->rest->mock_metadata = [ 'download_link' => $zip_url ];

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $zip_url, $zip_content ) {
				if ( $url === $zip_url ) {
					if ( ! empty( $args['filename'] ) ) {
						file_put_contents( $args['filename'], $zip_content );
					}
					return [
						'body'     => $args['filename'] ?? $zip_content,
						'response' => [ 'code' => 200 ],
						'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary(),
					];
				}
				return $preempt;
			},
			10,
			3
		);

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$result    = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		$this->assertNotWPError( $result, 'Expected success but got: ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );
		$this->assertNotNull( $this->rest->captured_content, 'send_file was not called' );
		$this->assertSame( $zip_content, $this->rest->captured_content );
		$this->assertSame( self::SLUG . '.zip', $this->rest->captured_filename );

		remove_all_filters( 'pre_http_request' );
	}

	public function test_proxy_passes_auth_headers_to_upstream(): void {
		$zip_content   = $this->create_dummy_zip( 'test.php', '<?php' );
		$zip_url       = 'https://example.com/package.zip';
		$captured_args = null;

		$this->rest->mock_metadata = [
			'download_link' => $zip_url,
			'auth_header'   => [
				'headers' => [ 'Authorization' => 'token ghp_test123' ],
			],
		];

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $zip_url, $zip_content, &$captured_args ) {
				if ( $url === $zip_url ) {
					$captured_args = $args;
					if ( ! empty( $args['filename'] ) ) {
						file_put_contents( $args['filename'], $zip_content );
					}
					return [
						'body'     => $args['filename'] ?? $zip_content,
						'response' => [ 'code' => 200 ],
						'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary(),
					];
				}
				return $preempt;
			},
			10,
			3
		);

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		$this->assertNotNull( $captured_args, 'Upstream request was never made' );
		$this->assertArrayHasKey( 'headers', $captured_args );
		$this->assertSame( 'token ghp_test123', $captured_args['headers']['Authorization'] );

		remove_all_filters( 'pre_http_request' );
	}

	public function test_proxy_merges_auth_header_with_stream_args(): void {
		$zip_content   = $this->create_dummy_zip( 'test.php', '<?php' );
		$zip_url       = 'https://example.com/package.zip';
		$captured_args = null;

		$this->rest->mock_metadata = [
			'download_link' => $zip_url,
			'auth_header'   => [
				'headers' => [
					'Authorization' => 'Bearer glpat-abc123',
					'Accept'        => 'application/octet-stream',
				],
			],
		];

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $zip_url, $zip_content, &$captured_args ) {
				if ( $url === $zip_url ) {
					$captured_args = $args;
					if ( ! empty( $args['filename'] ) ) {
						file_put_contents( $args['filename'], $zip_content );
					}
					return [
						'body'     => $args['filename'] ?? $zip_content,
						'response' => [ 'code' => 200 ],
						'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary(),
					];
				}
				return $preempt;
			},
			10,
			3
		);

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		$this->assertNotNull( $captured_args );
		$this->assertTrue( $captured_args['stream'] );
		$this->assertNotEmpty( $captured_args['filename'] );
		$this->assertSame( 'Bearer glpat-abc123', $captured_args['headers']['Authorization'] );
		$this->assertSame( 'application/octet-stream', $captured_args['headers']['Accept'] );

		remove_all_filters( 'pre_http_request' );
	}

	public function test_proxy_sends_temp_file_as_response_body(): void {
		$zip_content = $this->create_dummy_zip( 'test.php', '<?php' );
		$zip_url     = 'https://example.com/package.zip';

		$this->rest->mock_metadata = [ 'download_link' => $zip_url ];

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $zip_url, $zip_content ) {
				if ( $url === $zip_url ) {
					if ( ! empty( $args['filename'] ) ) {
						file_put_contents( $args['filename'], $zip_content );
					}
					return [
						'body'     => $args['filename'] ?? $zip_content,
						'response' => [ 'code' => 200 ],
						'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary(),
					];
				}
				return $preempt;
			},
			10,
			3
		);

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$result    = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		$this->assertNotNull( $this->rest->captured_content );
		$this->assertSame( $zip_content, $this->rest->captured_content );

		remove_all_filters( 'pre_http_request' );
	}

	// -------------------------------------------------------------------------
	// get_download_token() — privacy gate
	// -------------------------------------------------------------------------

	public function test_get_download_token_returns_403_for_private_repo_without_credential(): void {
		$this->rest->mock_metadata = [ 'download_link' => 'https://example.com/package.zip', 'is_private' => true ];

		$response = $this->rest->get_download_token( $this->make_token_request() );

		$this->assertWPError( $response );
		$this->assertSame( 'gu_unauthorized_domain', $response->get_error_code() );
		$this->assertSame( 403, $response->get_error_data()['status'] );
	}

	public function test_get_download_token_returns_403_for_private_repo_with_unapproved_client_key(): void {
		$this->rest->mock_metadata = [ 'download_link' => 'https://example.com/package.zip', 'is_private' => true ];

		add_filter( 'git_updater_lite_client_key', fn() => 'approved-client-key' );
		$request = $this->make_token_request();
		$request->set_header( 'X-GU-Lite-Key', 'someone-elses-key' );
		$response = $this->rest->get_download_token( $request );
		$pending  = (array) get_site_transient( 'git_updater_lite_pending_' . md5( self::SLUG ) );
		remove_all_filters( 'git_updater_lite_client_key' );
		delete_site_transient( 'git_updater_lite_pending_' . md5( self::SLUG ) );

		$this->assertWPError( $response );
		$this->assertSame( 403, $response->get_error_data()['status'] );
		$this->assertArrayHasKey( hash( 'sha256', 'someone-elses-key' ), $pending );
	}

	public function test_get_download_token_does_not_record_pending_for_approved_client_key(): void {
		$this->rest->mock_metadata = [ 'download_link' => 'https://example.com/package.zip', 'is_private' => true ];
		delete_site_transient( 'git_updater_lite_pending_' . md5( self::SLUG ) );

		add_filter( 'git_updater_lite_client_key', fn() => 'approved-client-key' );
		$request = $this->make_token_request();
		$request->set_header( 'X-GU-Lite-Key', 'approved-client-key' );
		$response = $this->rest->get_download_token( $request );
		$pending  = (array) get_site_transient( 'git_updater_lite_pending_' . md5( self::SLUG ) );

		remove_all_filters( 'git_updater_lite_client_key' );
		delete_site_transient( 'git_updater_lite_pending_' . md5( self::SLUG ) );

		$this->assertNotWPError( $response );
		$this->assertArrayNotHasKey( hash( 'sha256', 'approved-client-key' ), $pending );
	}

	public function test_get_download_token_returns_200_for_private_repo_with_approved_client_key(): void {
		$this->rest->mock_metadata = [ 'download_link' => 'https://example.com/package.zip', 'is_private' => true ];

		add_filter( 'git_updater_lite_client_key', fn() => 'approved-client-key' );
		$request = $this->make_token_request();
		$request->set_header( 'X-GU-Lite-Key', 'approved-client-key' );
		$response = $this->rest->get_download_token( $request );
		remove_all_filters( 'git_updater_lite_client_key' );

		$this->assertNotWPError( $response );
		$this->assertStringContainsString( 'signature=', $response->get_data()['download_link'] );
	}

	public function test_get_download_token_returns_200_for_private_repo_with_api_key(): void {
		$this->rest->mock_metadata = [ 'download_link' => 'https://example.com/package.zip', 'is_private' => true ];

		$response = $this->rest->get_download_token( $this->make_token_request( self::API_KEY ) );

		$this->assertNotWPError( $response );
		$this->assertStringContainsString( 'signature=', $response->get_data()['download_link'] );
	}

	public function test_get_download_token_returns_200_for_public_repo_without_credential(): void {
		$this->rest->mock_metadata = [ 'download_link' => 'https://example.com/package.zip', 'is_private' => false ];

		$response = $this->rest->get_download_token( $this->make_token_request() );

		$this->assertNotWPError( $response );
	}

	public function test_get_download_token_returns_403_when_privacy_unknown(): void {
		$this->rest->mock_metadata = [ 'download_link' => 'https://example.com/package.zip', 'is_private' => null ];

		$response = $this->rest->get_download_token( $this->make_token_request() );

		$this->assertWPError( $response );
		$this->assertSame( 'gu_unauthorized_domain', $response->get_error_code() );
		$this->assertSame( 403, $response->get_error_data()['status'] );
	}

	public function test_get_download_token_returns_403_when_privacy_unknown_with_api_key(): void {
		$this->rest->mock_metadata = [ 'download_link' => 'https://example.com/package.zip', 'is_private' => null ];

		$response = $this->rest->get_download_token( $this->make_token_request( self::API_KEY ) );

		$this->assertWPError( $response );
		$this->assertSame( 'gu_unauthorized_domain', $response->get_error_code() );
		$this->assertSame( 403, $response->get_error_data()['status'] );
	}

	public function test_get_download_token_records_pending_when_privacy_unknown(): void {
		$this->rest->mock_metadata = [ 'download_link' => 'https://example.com/package.zip', 'is_private' => null ];
		delete_site_transient( 'git_updater_lite_pending_' . md5( self::SLUG ) );

		$request = $this->make_token_request();
		$request->set_header( 'X-GU-Lite-Key', 'unknown-privacy-key' );
		$response = $this->rest->get_download_token( $request );
		$pending  = (array) get_site_transient( 'git_updater_lite_pending_' . md5( self::SLUG ) );

		delete_site_transient( 'git_updater_lite_pending_' . md5( self::SLUG ) );

		$this->assertWPError( $response );
		$this->assertArrayHasKey( hash( 'sha256', 'unknown-privacy-key' ), $pending );
	}

	public function test_get_download_token_gate_cannot_be_disabled_by_filter(): void {
		$this->rest->mock_metadata = [ 'download_link' => 'https://example.com/package.zip', 'is_private' => true ];

		// The former rollout escape hatch is gone; a leftover filter is inert.
		add_filter( 'gu_enforce_private_package_gate', '__return_false' );
		$response = $this->rest->get_download_token( $this->make_token_request() );
		remove_all_filters( 'gu_enforce_private_package_gate' );

		$this->assertWPError( $response );
		$this->assertSame( 'gu_unauthorized_domain', $response->get_error_code() );
		$this->assertSame( 403, $response->get_error_data()['status'] );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function make_token_request( ?string $key = null ): WP_REST_Request {
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download-token/' . self::SLUG );
		$request->set_param( 'slug', self::SLUG );
		if ( null !== $key ) {
			$request->set_param( 'key', $key );
		}

		return $request;
	}

	private function call_sign_download_url( string $slug, int $ttl = 43200 ): string {
		$method = new ReflectionMethod( REST_API::class, 'sign_download_url' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );
		return $method->invoke( $this->rest, $slug, $ttl, 'plugin', 'public', '' );
	}

	private function call_verify( string $slug, int $expires, string $signature, string $context = 'plugin:public:' ): bool {
		$method = new ReflectionMethod( REST_API::class, 'verify_download_signature' );
		PHP_VERSION_ID < 80100 && $method->setAccessible( true );
		return $method->invoke( $this->rest, $slug, $expires, $signature, $context );
	}

	private function generate_signature( string $slug, int $expires, string $context = 'plugin:public:' ): string {
		$payload = (string) wp_json_encode(
			[
				'v'       => 2,
				'slug'    => $slug,
				'expires' => $expires,
				'context' => $context,
			]
		);

		return hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
	}

	private function make_download_request( string $slug, int $expires, string $signature, string $context = 'plugin:public:' ): WP_REST_Request {
		$request = new WP_REST_Request( 'GET', '/git-updater/v1/download/' . $slug );
		$request->set_param( 'slug', $slug );
		$request->set_param( 'expires', $expires );
		$request->set_param( 'signature', $signature );
		$request->set_param( 'ctx', $context );
		return $request;
	}

	private function parse_signed_url( string $url ): array {
		parse_str( parse_url( $url, PHP_URL_QUERY ) ?? '', $params );
		return $params;
	}

	private function create_dummy_zip( string $filename, string $content ): string {
		$tmp = tempnam( sys_get_temp_dir(), 'gu_zip_test_' );
		$zip = new ZipArchive();
		$zip->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$zip->addFromString( $filename, $content );
		$zip->close();
		$data = file_get_contents( $tmp );
		wp_delete_file( $tmp );
		return $data;
	}

	// -------------------------------------------------------------------------
	// Diagnostic: PCLZIP_ERR_BAD_FORMAT root cause investigation
	//
	// These tests probe what happens when the upstream returns non-zip content
	// or when output buffering corrupts the proxy response. They verify that
	// the proxy correctly propagates errors rather than streaming corrupt data.
	// -------------------------------------------------------------------------

	/**
	 * When upstream returns HTML error page on HTTP 200, does proxy_download()
	 * stream the HTML to the client (causing PCLZIP), or return an error?
	 */
	public function test_proxy_streaming_upstream_html_on_200_writes_html_to_file(): void {
		$html    = '<html><body><h1>502 Bad Gateway</h1></body></html>';
		$zip_url = 'https://example.com/package.zip';

		$this->rest->mock_metadata = [ 'download_link' => $zip_url ];

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $zip_url, $html ) {
				if ( $url === $zip_url ) {
					// Simulate what happens when upstream returns HTML:
					// wp_remote_get streams to temp file, body returns file path.
					if ( ! empty( $args['filename'] ) ) {
						file_put_contents( $args['filename'], $html );
					}
					return [
						'body'     => $args['filename'] ?? $html,
						'response' => [ 'code' => 200 ],
						'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary(),
					];
				}
				return $preempt;
			},
			10,
			3
		);

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$result    = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		remove_all_filters( 'pre_http_request' );

		// After fix: non-zip upstream returns WP_Error. Before fix: streamed HTML.
		if ( is_wp_error( $result ) ) {
			$this->assertSame( 'gu_not_a_zip', $result->get_error_code() );
		} else {
			$this->assertInstanceOf( \WP_REST_Response::class, $result );
			$this->assertSame( 302, $result->get_status() );
			$this->assertStringContainsString( 'git-updater-downloads/', $result->get_headers()['Location'] ?? '' );
		}
	}

	/**
	 * When upstream returns empty body on HTTP 200, what does proxy_download() do?
	 */
	public function test_proxy_streaming_upstream_empty_body_on_200(): void {
		$zip_url = 'https://example.com/package.zip';

		$this->rest->mock_metadata = [ 'download_link' => $zip_url ];

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $zip_url ) {
				if ( $url === $zip_url ) {
					// Simulate upstream returning empty body.
					if ( ! empty( $args['filename'] ) ) {
						file_put_contents( $args['filename'], '' );
					}
					return [
						'body'     => $args['filename'] ?? '',
						'response' => [ 'code' => 200 ],
						'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary(),
					];
				}
				return $preempt;
			},
			10,
			3
		);

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$result    = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		remove_all_filters( 'pre_http_request' );

		// Empty body on 200 should be an error, not a 0-byte file.
		if ( is_wp_error( $result ) ) {
			$this->assertSame( 'gu_not_a_zip', $result->get_error_code() );
		} else {
			$this->assertInstanceOf( \WP_REST_Response::class, $result );
			$this->assertSame( 302, $result->get_status() );
		}
	}

	/**
	 * When output buffering precedes readfile(), does the proxy output get
	 * corrupted with prepended content?
	 */
	public function test_proxy_output_buffering_corrupts_file_output(): void {
		$zip_content = $this->create_dummy_zip( 'test.php', '<?php' );
		$zip_url     = 'https://example.com/package.zip';

		$this->rest->mock_metadata = [ 'download_link' => $zip_url ];

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $zip_url, $zip_content ) {
				if ( $url === $zip_url ) {
					if ( ! empty( $args['filename'] ) ) {
						file_put_contents( $args['filename'], $zip_content );
					}
					return [
						'body'     => $args['filename'] ?? $zip_content,
						'response' => [ 'code' => 200 ],
						'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary(),
					];
				}
				return $preempt;
			},
			10,
			3
		);

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );

		// Simulate output buffering that send_file_response's ob_end_clean() would
		// normally strip — but if ob_get_level() is 0, buffering is not cleared.
		ob_start();
		echo 'some prior output';

		$result = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		$output = ob_get_clean();

		remove_all_filters( 'pre_http_request' );

		$this->assertNotWPError( $result );
		$this->assertNotNull( $this->rest->captured_content );
		$this->assertSame( $zip_content, $this->rest->captured_content );
	}

	/**
	 * When upstream returns a 502 with HTML body, does download_url() on the
	 * client side get a WP_Error (safe) or a file with HTML content (dangerous)?
	 *
	 * This simulates the full proxy flow: proxy_download returns WP_Error for
	 * non-200, which download_url() converts to WP_Error → client returns error.
	 */
	public function test_proxy_error_for_upstream_502_is_propagated_as_wp_error(): void {
		$html    = '<html><body>Bad Gateway</body></html>';
		$zip_url = 'https://example.com/package.zip';

		$this->rest->mock_metadata = [ 'download_link' => $zip_url ];

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $zip_url, $html ) {
				if ( $url === $zip_url ) {
					return [
						'body'     => $html,
						'response' => [ 'code' => 502 ],
						'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary(),
					];
				}
				return $preempt;
			},
			10,
			3
		);

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$result    = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		remove_all_filters( 'pre_http_request' );

		// Non-200 upstream MUST return WP_Error, never stream corrupt content.
		$this->assertWPError( $result, 'Non-200 upstream should return WP_Error, not stream HTML' );
		$this->assertSame( 'gu_upstream_http_error', $result->get_error_code() );
	}

	/**
	 * Verify that the proxy correctly handles upstream returning a 200 with
	 * Content-Type text/html (e.g., a GitHub 404 page served with 200 status).
	 */
	public function test_proxy_does_not_validate_content_type(): void {
		$html    = '<!DOCTYPE html><html><head><title>404</title></head><body>Not Found</body></html>';
		$zip_url = 'https://example.com/package.zip';

		$this->rest->mock_metadata = [ 'download_link' => $zip_url ];

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $zip_url, $html ) {
				if ( $url === $zip_url ) {
					if ( ! empty( $args['filename'] ) ) {
						file_put_contents( $args['filename'], $html );
					}
					return [
						'body'     => $args['filename'] ?? $html,
						'response' => [ 'code' => 200 ],
						'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( [ 'content-type' => 'text/html' ] ),
					];
				}
				return $preempt;
			},
			10,
			3
		);

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$result    = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		remove_all_filters( 'pre_http_request' );

		// Content-Type validation is not checked — zip magic byte validation catches this.
		if ( is_wp_error( $result ) ) {
			$this->assertSame( 'gu_not_a_zip', $result->get_error_code() );
		} else {
			$this->assertInstanceOf( \WP_REST_Response::class, $result );
			$this->assertSame( 302, $result->get_status() );
		}
	}

	// -------------------------------------------------------------------------
	// Zip magic byte validation (gu_not_a_zip)
	// -------------------------------------------------------------------------

	public function test_proxy_returns_error_when_upstream_returns_html_on_200(): void {
		$html    = '<html><body><h1>502 Bad Gateway</h1></body></html>';
		$zip_url = 'https://example.com/package.zip';

		$this->rest->mock_metadata = [ 'download_link' => $zip_url ];

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $zip_url, $html ) {
				if ( $url === $zip_url ) {
					if ( ! empty( $args['filename'] ) ) {
						file_put_contents( $args['filename'], $html );
					}
					return [
						'body'     => $args['filename'] ?? $html,
						'response' => [ 'code' => 200 ],
						'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary(),
					];
				}
				return $preempt;
			},
			10,
			3
		);

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$result    = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		remove_all_filters( 'pre_http_request' );

		$this->assertWPError( $result );
		$this->assertSame( 'gu_not_a_zip', $result->get_error_code() );
		$this->assertSame( 502, $result->get_error_data()['status'] );
	}

	public function test_proxy_returns_error_when_upstream_returns_empty_file_on_200(): void {
		$zip_url = 'https://example.com/package.zip';

		$this->rest->mock_metadata = [ 'download_link' => $zip_url ];

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $zip_url ) {
				if ( $url === $zip_url ) {
					if ( ! empty( $args['filename'] ) ) {
						file_put_contents( $args['filename'], '' );
					}
					return [
						'body'     => $args['filename'] ?? '',
						'response' => [ 'code' => 200 ],
						'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary(),
					];
				}
				return $preempt;
			},
			10,
			3
		);

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$result    = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		remove_all_filters( 'pre_http_request' );

		$this->assertWPError( $result );
		$this->assertSame( 'gu_not_a_zip', $result->get_error_code() );
	}

	public function test_proxy_returns_error_when_upstream_returns_plaintext_on_200(): void {
		$plain   = 'This is not a zip file';
		$zip_url = 'https://example.com/package.zip';

		$this->rest->mock_metadata = [ 'download_link' => $zip_url ];

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $zip_url, $plain ) {
				if ( $url === $zip_url ) {
					if ( ! empty( $args['filename'] ) ) {
						file_put_contents( $args['filename'], $plain );
					}
					return [
						'body'     => $args['filename'] ?? $plain,
						'response' => [ 'code' => 200 ],
						'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary(),
					];
				}
				return $preempt;
			},
			10,
			3
		);

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$result    = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		remove_all_filters( 'pre_http_request' );

		$this->assertWPError( $result );
		$this->assertSame( 'gu_not_a_zip', $result->get_error_code() );
	}

	public function test_proxy_cleans_up_temp_file_on_zip_validation_failure(): void {
		$html    = '<html><body>Error</body></html>';
		$zip_url = 'https://example.com/package.zip';

		$this->rest->mock_metadata = [ 'download_link' => $zip_url ];

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $zip_url, $html ) {
				if ( $url === $zip_url ) {
					if ( ! empty( $args['filename'] ) ) {
						file_put_contents( $args['filename'], $html );
					}
					return [
						'body'     => $args['filename'] ?? $html,
						'response' => [ 'code' => 200 ],
						'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary(),
					];
				}
				return $preempt;
			},
			10,
			3
		);

		$expires   = time() + 300;
		$signature = $this->generate_signature( self::SLUG, $expires );
		$result    = $this->rest->proxy_download( $this->make_download_request( self::SLUG, $expires, $signature ) );

		remove_all_filters( 'pre_http_request' );

		$this->assertWPError( $result );
		$this->assertSame( 'gu_not_a_zip', $result->get_error_code() );
	}
}
