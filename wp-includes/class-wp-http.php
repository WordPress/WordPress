<?php
/**
 * HTTP API: WP_Http class
 *
 * @package WordPress
 * @subpackage HTTP
 * @since 2.7.0
 */

// Don't load directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WpOrg\Requests\Autoload' ) ) {
	require ABSPATH . WPINC . '/Requests/src/Autoload.php';

	WpOrg\Requests\Autoload::register();
	WpOrg\Requests\Requests::set_certificate_path( ABSPATH . WPINC . '/certificates/ca-bundle.crt' );
}

/**
 * Core class used for managing HTTP transports and making HTTP requests.
 *
 * This class is used to consistently make outgoing HTTP requests easy for developers
 * while still being compatible with the many PHP configurations under which
 * WordPress runs.
 *
 * Debugging includes several actions, which pass different variables for debugging the HTTP API.
 *
 * @since 2.7.0
 *
 * @phpstan-type HTTP_Response array{
 *     headers: \WpOrg\Requests\Utility\CaseInsensitiveDictionary|array<string, string>,
 *     body: string,
 *     response: array{code: int|false, message: string|false},
 *     cookies: WP_Http_Cookie[],
 *     filename?: string|null,
 *     http_response?: WP_HTTP_Requests_Response|null,
 * }
 * @phpstan-type HTTP_Request_Args array{
 *     method?: string,
 *     timeout?: float|int,
 *     redirection?: int,
 *     httpversion?: string,
 *     'user-agent'?: string,
 *     reject_unsafe_urls?: bool,
 *     blocking?: bool,
 *     headers?: string|mixed[]|null,
 *     cookies?: mixed[],
 *     body?: string|mixed[]|null,
 *     compress?: bool,
 *     decompress?: bool,
 *     sslverify?: bool,
 *     sslcertificates?: string,
 *     stream?: bool,
 *     filename?: string|null,
 *     limit_response_size?: int|null,
 *     ...
 * }
 * @phpstan-type Parsed_HTTP_Request_Args array{
 *     method: string,
 *     timeout: float|int,
 *     redirection: int,
 *     httpversion: string,
 *     'user-agent': string,
 *     reject_unsafe_urls: bool,
 *     blocking: bool,
 *     headers: string|mixed[]|null,
 *     cookies: mixed[],
 *     body: string|mixed[]|null,
 *     compress: bool,
 *     decompress: bool,
 *     sslverify: bool,
 *     sslcertificates: string,
 *     stream: bool,
 *     filename: string|null,
 *     limit_response_size: int|null,
 *     _redirection: int,
 *     ...
 * }
 * @phpstan-type Prepared_Request array{
 *     url: string,
 *     headers: mixed[],
 *     data: mixed,
 *     type: mixed,
 *     options: array<string, mixed>,
 *     args: Parsed_HTTP_Request_Args,
 * }
 */
#[AllowDynamicProperties]
class WP_Http {

	// Aliases for HTTP response codes.
	const HTTP_CONTINUE       = 100;
	const SWITCHING_PROTOCOLS = 101;
	const PROCESSING          = 102;
	const EARLY_HINTS         = 103;

	const OK                            = 200;
	const CREATED                       = 201;
	const ACCEPTED                      = 202;
	const NON_AUTHORITATIVE_INFORMATION = 203;
	const NO_CONTENT                    = 204;
	const RESET_CONTENT                 = 205;
	const PARTIAL_CONTENT               = 206;
	const MULTI_STATUS                  = 207;
	const IM_USED                       = 226;

	const MULTIPLE_CHOICES   = 300;
	const MOVED_PERMANENTLY  = 301;
	const FOUND              = 302;
	const SEE_OTHER          = 303;
	const NOT_MODIFIED       = 304;
	const USE_PROXY          = 305;
	const RESERVED           = 306;
	const TEMPORARY_REDIRECT = 307;
	const PERMANENT_REDIRECT = 308;

	const BAD_REQUEST                     = 400;
	const UNAUTHORIZED                    = 401;
	const PAYMENT_REQUIRED                = 402;
	const FORBIDDEN                       = 403;
	const NOT_FOUND                       = 404;
	const METHOD_NOT_ALLOWED              = 405;
	const NOT_ACCEPTABLE                  = 406;
	const PROXY_AUTHENTICATION_REQUIRED   = 407;
	const REQUEST_TIMEOUT                 = 408;
	const CONFLICT                        = 409;
	const GONE                            = 410;
	const LENGTH_REQUIRED                 = 411;
	const PRECONDITION_FAILED             = 412;
	const REQUEST_ENTITY_TOO_LARGE        = 413;
	const REQUEST_URI_TOO_LONG            = 414;
	const UNSUPPORTED_MEDIA_TYPE          = 415;
	const REQUESTED_RANGE_NOT_SATISFIABLE = 416;
	const EXPECTATION_FAILED              = 417;
	const IM_A_TEAPOT                     = 418;
	const MISDIRECTED_REQUEST             = 421;
	const UNPROCESSABLE_ENTITY            = 422;
	const LOCKED                          = 423;
	const FAILED_DEPENDENCY               = 424;
	const TOO_EARLY                       = 425;
	const UPGRADE_REQUIRED                = 426;
	const PRECONDITION_REQUIRED           = 428;
	const TOO_MANY_REQUESTS               = 429;
	const REQUEST_HEADER_FIELDS_TOO_LARGE = 431;
	const UNAVAILABLE_FOR_LEGAL_REASONS   = 451;

	const INTERNAL_SERVER_ERROR           = 500;
	const NOT_IMPLEMENTED                 = 501;
	const BAD_GATEWAY                     = 502;
	const SERVICE_UNAVAILABLE             = 503;
	const GATEWAY_TIMEOUT                 = 504;
	const HTTP_VERSION_NOT_SUPPORTED      = 505;
	const VARIANT_ALSO_NEGOTIATES         = 506;
	const INSUFFICIENT_STORAGE            = 507;
	const NOT_EXTENDED                    = 510;
	const NETWORK_AUTHENTICATION_REQUIRED = 511;

	/**
	 * Send an HTTP request to a URI.
	 *
	 * Please note: The only URI that are supported in the HTTP Transport implementation
	 * are the HTTP and HTTPS protocols.
	 *
	 * @since 2.7.0
	 *
	 * @param string       $url  The request URL.
	 * @param string|array $args {
	 *     Optional. Array or string of HTTP request arguments.
	 *
	 *     @type string       $method              Request method. Accepts 'GET', 'POST', 'HEAD', 'PUT', 'DELETE',
	 *                                             'TRACE', 'OPTIONS', or 'PATCH'.
	 *                                             Some transports technically allow others, but should not be
	 *                                             assumed. Default 'GET'.
	 *     @type float        $timeout             How long the connection should stay open in seconds. Default 5.
	 *     @type int          $redirection         Number of allowed redirects. Not supported by all transports.
	 *                                             Default 5.
	 *     @type string       $httpversion         Version of the HTTP protocol to use. Accepts '1.0' and '1.1'.
	 *                                             Default '1.0'.
	 *     @type string       $user-agent          User-agent value sent.
	 *                                             Default 'WordPress/' . get_bloginfo( 'version' ) . '; ' . get_bloginfo( 'url' ).
	 *     @type bool         $reject_unsafe_urls  Whether to pass URLs through wp_http_validate_url().
	 *                                             Default false.
	 *     @type bool         $blocking            Whether the calling code requires the result of the request.
	 *                                             If set to false, the request will be sent to the remote server,
	 *                                             and processing returned to the calling code immediately, the caller
	 *                                             will know if the request succeeded or failed, but will not receive
	 *                                             any response from the remote server. Default true.
	 *     @type string|array $headers             Array or string of headers to send with the request.
	 *                                             Default empty array.
	 *     @type array        $cookies             List of cookies to send with the request. Default empty array.
	 *     @type string|array $body                Body to send with the request. Default null.
	 *     @type bool         $compress            Whether to compress the $body when sending the request.
	 *                                             Default false.
	 *     @type bool         $decompress          Whether to decompress a compressed response. If set to false and
	 *                                             compressed content is returned in the response anyway, it will
	 *                                             need to be separately decompressed. Default true.
	 *     @type bool         $sslverify           Whether to verify SSL for the request. Default true.
	 *     @type string       $sslcertificates     Absolute path to an SSL certificate .crt file.
	 *                                             Default ABSPATH . WPINC . '/certificates/ca-bundle.crt'.
	 *     @type bool         $stream              Whether to stream to a file. If set to true and no filename was
	 *                                             given, it will be dropped it in the WP temp dir and its name will
	 *                                             be set using the basename of the URL. Default false.
	 *     @type string       $filename            Filename of the file to write to when streaming. $stream must be
	 *                                             set to true. Default null.
	 *     @type int          $limit_response_size Size in bytes to limit the response to. Default null.
	 *
	 * }
	 * @return array|WP_Error {
	 *     Array of response data, or a WP_Error instance upon error.
	 *
	 *     @type \WpOrg\Requests\Utility\CaseInsensitiveDictionary|array $headers       Response headers keyed by name.
	 *                                                                                  An empty array for a non-blocking request.
	 *     @type string                                                 $body          Response body.
	 *     @type array                                                  $response      {
	 *         Array of HTTP response data.
	 *
	 *         @type int|false    $code    HTTP response status code.
	 *         @type string|false $message HTTP response message.
	 *     }
	 *     @type WP_Http_Cookie[]                                       $cookies       Array of cookies set by the server.
	 *     @type string|null                                            $filename      Optional. Filename of the response.
	 *     @type WP_HTTP_Requests_Response|null                         $http_response Response object.
	 * }
	 *
	 * @phpstan-param string|HTTP_Request_Args $args
	 * @phpstan-return HTTP_Response|WP_Error
	 */
	public function request( $url, $args = array() ) {
		if ( ! is_array( $args ) ) {
			$args = wp_parse_args( $args );
		}

		$prepared = $this->prepare_request( $url, $args );

		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		// The request was short-circuited by the 'pre_http_request' filter.
		if ( array_key_exists( 'response', $prepared ) ) {
			return $prepared['response'];
		}

		// Avoid issues where mbstring.func_overload is enabled.
		mbstring_binary_safe_encoding();

		try {
			$response = WpOrg\Requests\Requests::request(
				$prepared['url'],
				$prepared['headers'],
				$prepared['data'],
				$prepared['type'],
				$prepared['options']
			);
		} catch ( WpOrg\Requests\Exception $e ) {
			$response = new WP_Error( 'http_request_failed', $e->getMessage() );
		} finally {
			reset_mbstring_encoding();
		}

		return $this->finalize_response( $response, $prepared['args'], $prepared['url'] );
	}

	/**
	 * Sends multiple HTTP requests concurrently and returns their responses.
	 *
	 * Every request is prepared, and its response processed, like a request sent through
	 * WP_Http::request(): the 'http_request_args', 'pre_http_request' and 'http_response'
	 * filters and the 'http_api_debug' action apply to each request individually, and a
	 * request that fails does not affect the others.
	 *
	 * The requests that were not short-circuited are then sent in groups of at most
	 * $concurrency requests. The requests of a group are sent side by side with the cURL
	 * transport, and the next group is sent once all requests of the group have finished.
	 * Without cURL, the requests are sent one after the other.
	 *
	 * Non-blocking requests are not supported: every request is performed in full.
	 *
	 * @since 7.3.0
	 *
	 * @see WP_Http::request() For the accepted request arguments and the response format.
	 *
	 * @param array $requests Requests to send, keyed by an identifier of the caller's choosing.
	 *                        Each request is either a URL string, for a GET request with the
	 *                        default arguments, or an array with the request URL under 'url'
	 *                        and, optionally, the request arguments under 'args'.
	 *                        See {@see WP_Http::request()} for the accepted request arguments.
	 * @param array $options {
	 *     Optional. Options that apply to the batch of requests.
	 *
	 *     @type int $concurrency Maximum number of requests to send at once. Default 6. Minimum 1.
	 * }
	 * @return array Responses keyed like $requests. Each is a response array, or a WP_Error
	 *               on failure. See {@see WP_Http::request()} for the response format.
	 *               A value returned by the {@see 'pre_http_request'} filter to short-circuit
	 *               a request is passed through unchanged.
	 * @phpstan-param array<string|array{ url?: string, args?: string|HTTP_Request_Args }> $requests
	 * @phpstan-return array<HTTP_Response|WP_Error>
	 */
	public function request_multiple( array $requests, array $options = array() ): array {
		$responses = array();
		$pending   = array();

		foreach ( $requests as $id => $request ) {
			if ( ! is_array( $request ) ) {
				$request = array( 'url' => $request );
			}

			$url  = $request['url'] ?? '';
			$args = $request['args'] ?? array();

			if ( ! is_array( $args ) ) {
				$args = wp_parse_args( $args );
			}

			// Batches cannot send non-blocking requests, each request is performed in full.
			$args['blocking'] = true;

			$prepared = $this->prepare_request( $url, $args, true );

			if ( is_wp_error( $prepared ) ) {
				$responses[ $id ] = $prepared;
			} elseif ( array_key_exists( 'response', $prepared ) ) {
				// The request was short-circuited by the 'pre_http_request' filter.
				$responses[ $id ] = $prepared['response'];
			} else {
				$pending[ $id ] = $prepared;
			}
		}

		if ( ! empty( $pending ) ) {
			$concurrency = max( 1, (int) ( $options['concurrency'] ?? 6 ) );

			/**
			 * Filters the maximum number of HTTP requests that WP_Http::request_multiple() sends at once.
			 *
			 * @since 7.3.0
			 *
			 * @param int   $concurrency Maximum number of requests to send at once. Default 6. Minimum 1.
			 * @param array $requests    The requests to send. See WP_Http::request_multiple().
			 * @phpstan-param positive-int $concurrency
			 * @phpstan-param array<string|array{ url?: string, args?: string|HTTP_Request_Args }> $requests
			 */
			$concurrency = (int) apply_filters( 'http_request_multiple_concurrency', $concurrency, $requests );
			$concurrency = max( 1, $concurrency );

			foreach ( array_chunk( $pending, $concurrency, true ) as $batch ) {
				$results        = array();
				$batch_requests = array();

				// Avoid issues where mbstring.func_overload is enabled.
				mbstring_binary_safe_encoding();

				try {
					$stream_files = array();

					foreach ( $batch as $id => $prepared ) {
						try {
							$batch_request = $this->prepare_batch_request( $prepared, $stream_files );
						} catch ( WpOrg\Requests\Exception $e ) {
							// Fail this request only, as Requests::request() would.
							$results[ $id ] = $e;
							continue;
						}

						$batch_requests[ $id ] = $batch_request;
					}

					if ( ! empty( $batch_requests ) ) {
						/** @var array<\WpOrg\Requests\Response|\WpOrg\Requests\Exception> $batch_results */
						$batch_results = WpOrg\Requests\Requests::request_multiple( $batch_requests );
						$results       = $batch_results + $results;

						foreach ( $batch_results as $id => $result ) {
							if ( self::should_retry_batch_request( $result ) ) {
								$results[ $id ] = self::retry_batch_request( $batch_requests[ $id ] );
							}
						}
					}
				} catch ( WpOrg\Requests\Exception $e ) {
					/*
					 * The batch failed as a whole. Its requests may already have been sent,
					 * so do not send them again: report the error for each of them instead.
					 */
					foreach ( $batch as $id => $prepared ) {
						if ( ! isset( $results[ $id ] ) ) {
							$results[ $id ] = $e;
						}
					}
				} finally {
					reset_mbstring_encoding();

					/*
					 * The cURL handles of a batch and the objects of the Requests library that
					 * own them reference each other, so they, and the files that failed requests
					 * were streaming to, are only released by the cycle collector.
					 */
					gc_collect_cycles();
				}

				foreach ( $batch as $id => $prepared ) {
					if ( isset( $results[ $id ] ) ) {
						$result = $results[ $id ];
					} else {
						$result = new WP_Error( 'http_request_failed', __( 'No response was received.' ) );
					}

					$responses[ $id ] = $this->finalize_response( $result, $prepared['args'], $prepared['url'] );
				}
			}
		}

		// Return the responses in the order the requests were given.
		$ordered = array();

		foreach ( $requests as $id => $request ) {
			$ordered[ $id ] = $responses[ $id ];
		}

		return $ordered;
	}

	/**
	 * Prepares a request of a batch for Requests::request_multiple().
	 *
	 * Requests::request() normalizes a single request, lets its cookie jar add the Cookie
	 * header and fires the 'requests.before_request' hook before sending it, but
	 * Requests::request_multiple() only normalizes the requests of a batch, all at once,
	 * and fails the whole batch if one of them cannot be. Do the same as Requests::request()
	 * here, for each request on its own, so that the requests of a batch are sent like
	 * requests sent on their own, and that a request that cannot be sent fails on its own.
	 *
	 * @since 7.3.0
	 *
	 * @param array    $prepared     The prepared request, see {@see WP_Http::prepare_request()}.
	 * @param string[] $stream_files Identifiers of the files that other requests of the batch stream to.
	 *                               The identifiers of the file of this request are added to it.
	 * @return array {
	 *     The request, for Requests::request_multiple().
	 *
	 *     @type string $url     The request URL.
	 *     @type array  $headers Request headers.
	 *     @type mixed  $data    Request body.
	 *     @type string $type    Request method.
	 *     @type array  $options Options for the Requests library.
	 * }
	 * @phpstan-param Prepared_Request $prepared
	 * @phpstan-return array{ url: string, headers: mixed[], data: mixed, type: string, options: array<string, mixed> }
	 *
	 * @throws WpOrg\Requests\Exception When the request cannot be sent.
	 */
	private function prepare_batch_request( array $prepared, array &$stream_files ): array {
		$url     = $prepared['url'];
		$headers = $prepared['headers'];
		$data    = $prepared['data'];
		$type    = (string) $prepared['type'];
		$options = $prepared['options'];

		// Mirror WpOrg\Requests\Requests::request() and Requests::set_defaults().
		if ( empty( $options['type'] ) ) {
			$options['type'] = $type;
		}

		$options = array_merge( WpOrg\Requests\Requests::OPTION_DEFAULTS, $options );
		$url     = self::normalize_batch_url( $url, $options );
		$type    = strtoupper( $type );

		if ( ! isset( $options['data_format'] ) ) {
			$options['data_format'] = in_array( $type, array( WpOrg\Requests\Requests::HEAD, WpOrg\Requests\Requests::GET, WpOrg\Requests\Requests::DELETE ), true ) ? 'query' : 'body';
		}

		if ( $options['cookies'] instanceof WpOrg\Requests\Cookie\Jar ) {
			$options['cookies']->before_request( $url, $headers, $data, $type, $options );
		}

		$options['hooks']->dispatch( 'requests.before_request', array( &$url, &$headers, &$data, &$type, &$options ) );

		/*
		 * Requests::request_multiple() normalizes the URL again, and would fail the whole
		 * batch if the hook changed it into one that cannot be normalized.
		 */
		$url = self::normalize_batch_url( $url, $options );

		if ( ! empty( $options['filename'] ) ) {
			$stream_files = array_merge( $stream_files, self::check_batch_stream_file( $options['filename'], $stream_files ) );
		}

		$this->register_batch_hooks( $options );

		return array(
			'url'     => $url,
			'headers' => $headers,
			'data'    => $data,
			'type'    => $type,
			'options' => $options,
		);
	}

	/**
	 * Normalizes the URL of a request of a batch like Requests::set_defaults() does.
	 *
	 * @since 7.3.0
	 *
	 * @param mixed                $url     The request URL.
	 * @param array<string, mixed> $options Options for the Requests library.
	 * @return string The normalized URL.
	 *
	 * @throws WpOrg\Requests\Exception When the URL is not an HTTP(S) URL, or its host cannot be encoded.
	 */
	private static function normalize_batch_url( $url, array $options ): string {
		if ( WpOrg\Requests\Utility\InputValidator::is_stringable_object( $url ) ) {
			$url = (string) $url;
		}

		if ( ! is_string( $url ) || ! preg_match( '/^http(s)?:\/\//i', $url ) ) {
			throw new WpOrg\Requests\Exception( 'Only HTTP(S) requests are handled.', 'nonhttp', $url );
		}

		if ( false !== $options['idn'] ) {
			$iri       = new WpOrg\Requests\Iri( $url );
			$iri->host = WpOrg\Requests\IdnaEncoder::encode( $iri->ihost );
			$url       = (string) $iri->uri;
		}

		return $url;
	}

	/**
	 * Checks that a request of a batch can stream its response to a file.
	 *
	 * The Requests library does not check whether it could open the file for the requests of
	 * a batch, and would report success without writing the file. Check it here instead, with
	 * the same error that Requests::request() would throw. Requests of the same batch that
	 * stream to the same file would also corrupt it, as they are written at the same time.
	 *
	 * @since 7.3.0
	 *
	 * @param string   $filename     The file to stream the response to.
	 * @param string[] $stream_files Identifiers of the files that other requests of the batch stream to.
	 * @return string[] Identifiers of the file: its resolved path and, for an existing file,
	 *                  its device and inode numbers, which also identify it through hard links.
	 *
	 * @throws WpOrg\Requests\Exception When the file cannot be used.
	 */
	private static function check_batch_stream_file( string $filename, array $stream_files ): array {
		// Resolve symbolic links to an existing file, or the directory of a file that does not exist yet.
		$path = realpath( $filename );

		if ( false === $path ) {
			$directory = realpath( dirname( $filename ) );
			$path      = ( false === $directory ) ? $filename : $directory . DIRECTORY_SEPARATOR . basename( $filename );
		}

		/*
		 * Create the file only if it does not exist, so that only a file created here is deleted
		 * below, and not one that another process creates in the meantime. Otherwise, open the
		 * existing file without truncating it, as the request may still fail before it is sent.
		 */
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failing is expected if the file exists.
		$handle  = @fopen( $filename, 'xb' );
		$created = ( false !== $handle );

		if ( ! $created ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The error is thrown instead.
			$handle = @fopen( $filename, 'ab' );
		}

		if ( false === $handle ) {
			$error = error_get_last();

			throw new WpOrg\Requests\Exception( $error['message'] ?? sprintf( 'Could not open %s for writing.', $filename ), 'fopen' );
		}

		$stat = fstat( $handle );

		fclose( $handle );

		if ( $created ) {
			unlink( $filename );
		}

		$identifiers = array( $path );

		// The inode of a file created and deleted here may be reused, so only use it for existing files.
		if ( ! $created && false !== $stat && ! empty( $stat['ino'] ) ) {
			$identifiers[] = sprintf( 'inode:%d:%d', $stat['dev'], $stat['ino'] );
		}

		if ( array_intersect( $identifiers, $stream_files ) ) {
			throw new WpOrg\Requests\Exception(
				sprintf( 'Another request of the batch streams to the same file: %s', $filename ),
				'fopen'
			);
		}

		return $identifiers;
	}

	/**
	 * Registers the hooks that make up for the differences between sending a request
	 * on its own and as part of a batch.
	 *
	 * For a single request, the cURL transport of the Requests library fires the
	 * 'curl.before_send' hook, through which the proxy settings are applied and the
	 * {@see 'http_api_curl'} action fires, applies the SSL verification settings, and
	 * fires the 'curl.after_send' hook. Requests::request() then fires the
	 * 'requests.before_parse' hook. For the requests of a batch, none of that happens.
	 *
	 * @since 7.3.0
	 *
	 * @param array<string, mixed> $options Options for the Requests library, see {@see WP_Http::prepare_request()}.
	 */
	private function register_batch_hooks( array $options ): void {
		$hooks = $options['hooks'];

		if ( ! $hooks instanceof WpOrg\Requests\HookManager ) {
			return;
		}

		/*
		 * A later version of the Requests library may fire 'curl.before_send' for the requests
		 * of a batch, before 'curl.before_multi_add'. Only fire it here if it has not fired yet.
		 */
		$before_send_fired = false;
		$sent_with_curl    = false;

		$hooks->register(
			'curl.before_send',
			static function () use ( &$before_send_fired ) {
				$before_send_fired = true;
			}
		);

		$hooks->register(
			'curl.before_multi_add',
			static function ( &$handle ) use ( &$before_send_fired, &$sent_with_curl, $hooks, $options ) {
				$sent_with_curl = true;

				if ( ! $before_send_fired ) {
					$hooks->dispatch( 'curl.before_send', array( &$handle ) );
				}

				// Mirror WpOrg\Requests\Transport\Curl::request().
				if ( isset( $options['verify'] ) ) {
					if ( false === $options['verify'] ) {
						curl_setopt( $handle, CURLOPT_SSL_VERIFYHOST, 0 );
						curl_setopt( $handle, CURLOPT_SSL_VERIFYPEER, false );
					} elseif ( is_string( $options['verify'] ) ) {
						curl_setopt( $handle, CURLOPT_CAINFO, $options['verify'] );
					}
				}

				if ( isset( $options['verifyname'] ) && false === $options['verifyname'] ) {
					curl_setopt( $handle, CURLOPT_SSL_VERIFYHOST, 0 );
				}
			}
		);

		// The cURL transport fires 'curl.after_send' for a single request whether or not the transfer failed.
		$hooks->register(
			'transport.internal.parse_error',
			static function () use ( &$sent_with_curl, $hooks ) {
				if ( $sent_with_curl ) {
					$hooks->dispatch( 'curl.after_send', array() );
				}
			}
		);

		/*
		 * Requests::request_multiple() parses the response in this hook. Registered before it,
		 * at the same priority, this callback runs first, with the raw response.
		 */
		$hooks->register(
			'transport.internal.parse_response',
			static function ( &$response, $request ) use ( &$sent_with_curl, $hooks ) {
				if ( $sent_with_curl ) {
					$hooks->dispatch( 'curl.after_send', array() );
				}

				$hooks->dispatch(
					'requests.before_parse',
					array( &$response, $request['url'], $request['headers'], $request['data'], $request['type'], $request['options'] )
				);
			}
		);
	}

	/**
	 * Determines whether a request of a batch should be sent again.
	 *
	 * For a single request, the cURL transport of the Requests library sends the request
	 * again without compression when the response cannot be decompressed or written, but
	 * not for the requests of a batch. Those are sent again on their own, without compression.
	 *
	 * @since 7.3.0
	 *
	 * @param mixed $result The result of the request.
	 * @return bool Whether to send the request again.
	 */
	private static function should_retry_batch_request( $result ): bool {
		return $result instanceof WpOrg\Requests\Exception\Transport\Curl
			&& WpOrg\Requests\Exception\Transport\Curl::EASY === $result->getType()
			&& in_array( $result->getCode(), array( CURLE_WRITE_ERROR, CURLE_BAD_CONTENT_ENCODING ), true );
	}

	/**
	 * Sends a request of a batch again, on its own.
	 *
	 * @since 7.3.0
	 *
	 * @param array $request The request, as sent to Requests::request_multiple().
	 * @return WpOrg\Requests\Response|WpOrg\Requests\Exception The response, or the error the request failed with.
	 * @phpstan-param array{ url: string, headers: mixed[], data: mixed, type: string, options: array<string, mixed> } $request
	 */
	private static function retry_batch_request( array $request ) {
		$hooks = $request['options']['hooks'];

		if ( $hooks instanceof WpOrg\Requests\HookManager ) {
			/*
			 * The request was already sent with compression, so start without it,
			 * as the cURL transport does when it sends a single request again.
			 */
			$hooks->register(
				'curl.before_send',
				static function ( &$handle ) {
					curl_setopt( $handle, CURLOPT_ENCODING, 'none' );
				}
			);
		}

		try {
			return WpOrg\Requests\Requests::request(
				$request['url'],
				$request['headers'],
				$request['data'],
				$request['type'],
				$request['options']
			);
		} catch ( WpOrg\Requests\Exception $e ) {
			return $e;
		}
	}

	/**
	 * Prepares a request for the Requests library.
	 *
	 * Parses and filters the request arguments, lets the 'pre_http_request' filter
	 * short-circuit the request, validates the URL, checks whether the request is
	 * blocked, and translates the arguments into options for the Requests library.
	 *
	 * @since 7.3.0
	 *
	 * @param string               $url  The request URL.
	 * @param array<string, mixed> $args           Optional. Request arguments. See {@see WP_Http::request()}.
	 * @param bool                 $force_blocking Optional. Whether to make the request blocking even if
	 *                                             the {@see 'http_request_args'} filter turned it off.
	 *                                             Default false.
	 * @return array|WP_Error {
	 *     The prepared request, or a WP_Error if the request cannot be sent. If the request was
	 *     short-circuited by the 'pre_http_request' filter, only the 'response' key is present.
	 *
	 *     @type string         $url      The validated request URL.
	 *     @type array          $headers  Request headers.
	 *     @type mixed          $data     Request body.
	 *     @type string         $type     Request method.
	 *     @type array          $options  Options for the Requests library.
	 *     @type array          $args     The parsed request arguments, after the 'http_request_args' filter.
	 *     @type array|WP_Error $response Optional. The response returned by the 'pre_http_request' filter.
	 * }
	 * @phpstan-param HTTP_Request_Args $args
	 * @phpstan-return Prepared_Request|array{ response: HTTP_Response|WP_Error }|WP_Error
	 */
	private function prepare_request( $url, array $args = array(), bool $force_blocking = false ) {
		$defaults = array(
			'method'              => 'GET',
			/**
			 * Filters the timeout value for an HTTP request.
			 *
			 * @since 2.7.0
			 * @since 5.1.0 The `$url` parameter was added.
			 *
			 * @param float  $timeout_value Time in seconds until a request times out. Default 5.
			 * @param string $url           The request URL.
			 */
			'timeout'             => apply_filters( 'http_request_timeout', 5, $url ),
			/**
			 * Filters the number of redirects allowed during an HTTP request.
			 *
			 * @since 2.7.0
			 * @since 5.1.0 The `$url` parameter was added.
			 *
			 * @param int    $redirect_count Number of redirects allowed. Default 5.
			 * @param string $url            The request URL.
			 */
			'redirection'         => apply_filters( 'http_request_redirection_count', 5, $url ),
			/**
			 * Filters the version of the HTTP protocol used in a request.
			 *
			 * @since 2.7.0
			 * @since 5.1.0 The `$url` parameter was added.
			 *
			 * @param string $version Version of HTTP used. Accepts '1.0' and '1.1'. Default '1.0'.
			 * @param string $url     The request URL.
			 */
			'httpversion'         => apply_filters( 'http_request_version', '1.0', $url ),
			/**
			 * Filters the user agent value sent with an HTTP request.
			 *
			 * @since 2.7.0
			 * @since 5.1.0 The `$url` parameter was added.
			 *
			 * @param string $user_agent WordPress user agent string.
			 * @param string $url        The request URL.
			 */
			'user-agent'          => apply_filters( 'http_headers_useragent', 'WordPress/' . get_bloginfo( 'version' ) . '; ' . get_bloginfo( 'url' ), $url ),
			/**
			 * Filters whether to pass URLs through wp_http_validate_url() in an HTTP request.
			 *
			 * @since 3.6.0
			 * @since 5.1.0 The `$url` parameter was added.
			 *
			 * @param bool   $pass_url Whether to pass URLs through wp_http_validate_url(). Default false.
			 * @param string $url      The request URL.
			 */
			'reject_unsafe_urls'  => apply_filters( 'http_request_reject_unsafe_urls', false, $url ),
			'blocking'            => true,
			'headers'             => array(),
			'cookies'             => array(),
			'body'                => null,
			'compress'            => false,
			'decompress'          => true,
			'sslverify'           => true,
			'sslcertificates'     => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
			'stream'              => false,
			'filename'            => null,
			'limit_response_size' => null,
		);

		// By default, HEAD requests do not cause redirections.
		if ( isset( $args['method'] ) && 'HEAD' === $args['method'] ) {
			$defaults['redirection'] = 0;
		}

		$parsed_args = wp_parse_args( $args, $defaults );
		/**
		 * Filters the arguments used in an HTTP request.
		 *
		 * @since 2.7.0
		 *
		 * @param array  $parsed_args An array of HTTP request arguments.
		 * @param string $url         The request URL.
		 */
		$parsed_args = apply_filters( 'http_request_args', $parsed_args, $url );

		if ( $force_blocking ) {
			$parsed_args['blocking'] = true;
		}

		// The transports decrement this, store a copy of the original value for loop purposes.
		if ( ! isset( $parsed_args['_redirection'] ) ) {
			$parsed_args['_redirection'] = $parsed_args['redirection'];
		}

		/**
		 * Filters the preemptive return value of an HTTP request.
		 *
		 * Returning a non-false value from the filter will short-circuit the HTTP request and return
		 * early with that value. A filter should return one of:
		 *
		 *  - An array containing 'headers', 'body', 'response', 'cookies', and 'filename' elements
		 *  - A WP_Error instance
		 *  - Boolean false to avoid short-circuiting the response
		 *
		 * Returning any other value may result in unexpected behavior.
		 *
		 * @since 2.9.0
		 *
		 * @param false|array|WP_Error $response    A preemptive return value of an HTTP request. Default false.
		 * @param array                $parsed_args HTTP request arguments.
		 * @param string               $url         The request URL.
		 * @phpstan-param false|HTTP_Response|WP_Error $response
		 */
		$pre = apply_filters( 'pre_http_request', false, $parsed_args, $url );

		if ( false !== $pre ) {
			return array(
				'response' => $pre,
			);
		}

		if ( function_exists( 'wp_kses_bad_protocol' ) ) {
			if ( $parsed_args['reject_unsafe_urls'] ) {
				$url = wp_http_validate_url( $url );
			}
			if ( $url ) {
				$url = wp_kses_bad_protocol( $url, array( 'http', 'https', 'ssl' ) );
			}
		}

		$parsed_url = parse_url( $url );

		if ( empty( $url ) || empty( $parsed_url['scheme'] ) ) {
			$response = new WP_Error( 'http_request_failed', __( 'A valid URL was not provided.' ) );
			/** This action is documented in wp-includes/class-wp-http.php */
			do_action( 'http_api_debug', $response, 'response', 'WpOrg\Requests\Requests', $parsed_args, $url );
			return $response;
		}

		if ( $this->block_request( $url ) ) {
			/* translators: %s: URL to which the HTTP request was blocked. */
			$response = new WP_Error( 'http_request_not_executed', sprintf( __( 'User has blocked requests through HTTP to the URL: %s.' ), $url ) );
			/** This action is documented in wp-includes/class-wp-http.php */
			do_action( 'http_api_debug', $response, 'response', 'WpOrg\Requests\Requests', $parsed_args, $url );
			return $response;
		}

		// If we are streaming to a file but no filename was given drop it in the WP temp dir
		// and pick its name using the basename of the $url.
		if ( $parsed_args['stream'] ) {
			if ( empty( $parsed_args['filename'] ) ) {
				$parsed_args['filename'] = get_temp_dir() . basename( $url );
			}

			// Force some settings if we are streaming to a file and check for existence
			// and perms of destination directory.
			$parsed_args['blocking'] = true;
			if ( ! wp_is_writable( dirname( $parsed_args['filename'] ) ) ) {
				$response = new WP_Error( 'http_request_failed', __( 'Destination directory for file streaming does not exist or is not writable.' ) );
				/** This action is documented in wp-includes/class-wp-http.php */
				do_action( 'http_api_debug', $response, 'response', 'WpOrg\Requests\Requests', $parsed_args, $url );
				return $response;
			}
		}

		if ( is_null( $parsed_args['headers'] ) ) {
			$parsed_args['headers'] = array();
		}

		// WP allows passing in headers as a string, weirdly.
		if ( ! is_array( $parsed_args['headers'] ) ) {
			$processed_headers      = self::processHeaders( $parsed_args['headers'] );
			$parsed_args['headers'] = $processed_headers['headers'];
		}

		// Setup arguments.
		$headers = $parsed_args['headers'];
		$data    = $parsed_args['body'];
		$type    = $parsed_args['method'];
		$options = array(
			'timeout'   => $parsed_args['timeout'],
			'useragent' => $parsed_args['user-agent'],
			'blocking'  => $parsed_args['blocking'],
			'hooks'     => new WP_HTTP_Requests_Hooks( $url, $parsed_args ),
		);

		// Ensure redirects follow browser behavior.
		$options['hooks']->register( 'requests.before_redirect', array( static::class, 'browser_redirect_compatibility' ) );

		// Validate redirected URLs.
		if ( function_exists( 'wp_kses_bad_protocol' ) && $parsed_args['reject_unsafe_urls'] ) {
			$options['hooks']->register( 'requests.before_redirect', array( static::class, 'validate_redirects' ) );
		}

		if ( $parsed_args['stream'] ) {
			$options['filename'] = $parsed_args['filename'];
		}
		if ( empty( $parsed_args['redirection'] ) ) {
			$options['follow_redirects'] = false;
		} else {
			$options['redirects'] = $parsed_args['redirection'];
		}

		// Use byte limit, if we can.
		if ( isset( $parsed_args['limit_response_size'] ) ) {
			$options['max_bytes'] = $parsed_args['limit_response_size'];
		}

		// If we've got cookies, use and convert them to WpOrg\Requests\Cookie.
		if ( ! empty( $parsed_args['cookies'] ) ) {
			$options['cookies'] = self::normalize_cookies( $parsed_args['cookies'] );
		}

		// SSL certificate handling.
		if ( ! $parsed_args['sslverify'] ) {
			$options['verify']     = false;
			$options['verifyname'] = false;
		} else {
			$options['verify'] = $parsed_args['sslcertificates'];
		}

		// All non-GET/HEAD requests should put the arguments in the form body.
		if ( 'HEAD' !== $type && 'GET' !== $type ) {
			$options['data_format'] = 'body';
		}

		/**
		 * Filters whether SSL should be verified for non-local requests.
		 *
		 * @since 2.8.0
		 * @since 5.1.0 The `$url` parameter was added.
		 *
		 * @param bool|string $ssl_verify Boolean to control whether to verify the SSL connection
		 *                                or path to an SSL certificate.
		 * @param string      $url        The request URL.
		 */
		$options['verify'] = apply_filters( 'https_ssl_verify', $options['verify'], $url );

		// Check for proxies.
		$proxy = new WP_HTTP_Proxy();
		if ( $proxy->is_enabled() && $proxy->send_through_proxy( $url ) ) {
			$options['proxy'] = new WpOrg\Requests\Proxy\Http( $proxy->host() . ':' . $proxy->port() );

			if ( $proxy->use_authentication() ) {
				$options['proxy']->use_authentication = true;
				$options['proxy']->user               = $proxy->username();
				$options['proxy']->pass               = $proxy->password();
			}
		}

		return array(
			'url'     => $url,
			'headers' => $headers,
			'data'    => $data,
			'type'    => $type,
			'options' => $options,
			'args'    => $parsed_args,
		);
	}

	/**
	 * Turns the result of a request into a WP_Http response array.
	 *
	 * Fires the 'http_api_debug' action and applies the 'http_response' filter.
	 *
	 * @since 7.3.0
	 *
	 * @param \WpOrg\Requests\Response|\WpOrg\Requests\Exception|WP_Error $response    The response, or the error the
	 *                                                                                 request failed with.
	 * @param mixed[]                                                     $parsed_args The parsed request arguments, as
	 *                                                                                 returned by {@see WP_Http::prepare_request()}.
	 * @param string                                                      $url         The request URL.
	 * @return array|WP_Error The response array, or a WP_Error on failure. See {@see WP_Http::request()}.
	 * @phpstan-param Parsed_HTTP_Request_Args $parsed_args
	 * @phpstan-return HTTP_Response|WP_Error
	 */
	private function finalize_response( $response, array $parsed_args, string $url ) {
		if ( $response instanceof WpOrg\Requests\Exception\Transport\Curl && WpOrg\Requests\Exception\Transport\Curl::EASY === $response->getType() ) {
			/*
			 * The cURL transport reports the errors of the requests of a batch as
			 * "28 Operation timed out", but those of a single request as
			 * "cURL error 28: Operation timed out". Use the latter for both.
			 */
			$response = new WP_Error(
				'http_request_failed',
				sprintf( 'cURL error %d: %s', $response->getCode(), $response->getReason() )
			);
		} elseif ( $response instanceof WpOrg\Requests\Exception ) {
			$response = new WP_Error( 'http_request_failed', $response->getMessage() );
		}

		if ( ! is_wp_error( $response ) ) {
			// Convert the response into an array.
			$http_response = new WP_HTTP_Requests_Response( $response, $parsed_args['filename'] );
			$response      = $http_response->to_array();

			// Add the original object to the array.
			$response['http_response'] = $http_response;
		}

		/**
		 * Fires after an HTTP API response is received and before the response is returned.
		 *
		 * @since 2.8.0
		 *
		 * @param array|WP_Error $response    HTTP response or WP_Error object.
		 * @param string         $context     Context under which the hook is fired.
		 * @param string         $class       HTTP transport used.
		 * @param array          $parsed_args HTTP request arguments.
		 * @param string         $url         The request URL.
		 */
		do_action( 'http_api_debug', $response, 'response', 'WpOrg\Requests\Requests', $parsed_args, $url );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( ! $parsed_args['blocking'] ) {
			return array(
				'headers'       => array(),
				'body'          => '',
				'response'      => array(
					'code'    => false,
					'message' => false,
				),
				'cookies'       => array(),
				'http_response' => null,
			);
		}

		/**
		 * Filters a successful HTTP API response immediately before the response is returned.
		 *
		 * @since 2.9.0
		 *
		 * @param array  $response    HTTP response.
		 * @param array  $parsed_args HTTP request arguments.
		 * @param string $url         The request URL.
		 */
		return apply_filters( 'http_response', $response, $parsed_args, $url );
	}

	/**
	 * Normalizes cookies for using in Requests.
	 *
	 * @since 4.6.0
	 *
	 * @param array<int|string, WP_Http_Cookie|scalar> $cookies Array of cookies to send with the request,
	 *                                                          as WP_Http_Cookie objects or name/value pairs.
	 *                                                          Cookies without a scalar value are ignored.
	 * @return WpOrg\Requests\Cookie\Jar Cookie holder object.
	 */
	public static function normalize_cookies( $cookies ) {
		$cookie_jar = new WpOrg\Requests\Cookie\Jar();

		foreach ( $cookies as $name => $value ) {
			if ( $value instanceof WP_Http_Cookie ) {
				$cookie_name  = (string) $value->name;
				$cookie_value = $value->value;
				$attributes   = array_filter(
					$value->get_attributes(),
					static function ( $attr ) {
						return null !== $attr;
					}
				);
				$flags        = array( 'host-only' => $value->host_only );
			} else {
				$cookie_name  = (string) $name;
				$cookie_value = $value;
				$attributes   = array();
				$flags        = array();
			}

			// A cookie without a value is not sent by WP_Http_Cookie::getHeaderValue() either, and a non-scalar value cannot be represented.
			if ( ! is_scalar( $cookie_value ) ) {
				continue;
			}

			$cookie_jar[ $cookie_name ] = new WpOrg\Requests\Cookie( $cookie_name, (string) $cookie_value, $attributes, $flags );
		}

		return $cookie_jar;
	}

	/**
	 * Match redirect behavior to browser handling.
	 *
	 * Changes 302 redirects from POST to GET to match browser handling. Per
	 * RFC 7231, user agents can deviate from the strict reading of the
	 * specification for compatibility purposes.
	 *
	 * @since 4.6.0
	 *
	 * @param string                  $location URL to redirect to.
	 * @param array                   $headers  Headers for the redirect.
	 * @param string|array            $data     Body to send with the request.
	 * @param array                   $options  Redirect request options.
	 * @param WpOrg\Requests\Response $original Response object.
	 */
	public static function browser_redirect_compatibility( $location, $headers, $data, &$options, $original ) {
		// Browser compatibility.
		if ( 302 === $original->status_code ) {
			$options['type'] = WpOrg\Requests\Requests::GET;
		}
	}

	/**
	 * Validate redirected URLs.
	 *
	 * @since 4.7.5
	 *
	 * @throws WpOrg\Requests\Exception On unsuccessful URL validation.
	 * @param string $location URL to redirect to.
	 */
	public static function validate_redirects( $location ) {
		if ( ! wp_http_validate_url( $location ) ) {
			throw new WpOrg\Requests\Exception( __( 'A valid URL was not provided.' ), 'wp_http.redirect_failed_validation' );
		}
	}

	/**
	 * Tests which transports are capable of supporting the request.
	 *
	 * @since 3.2.0
	 * @deprecated 6.4.0 Use WpOrg\Requests\Requests::get_transport_class()
	 * @see WpOrg\Requests\Requests::get_transport_class()
	 *
	 * @param array  $args Request arguments.
	 * @param string $url  URL to request.
	 * @return string|false Class name for the first transport that claims to support the request.
	 *                      False if no transport claims to support the request.
	 */
	public function _get_first_available_transport( $args, $url = null ) {
		$transports = array( 'curl', 'streams' );

		/**
		 * Filters which HTTP transports are available and in what order.
		 *
		 * @since 3.7.0
		 * @deprecated 6.4.0 Use WpOrg\Requests\Requests::get_transport_class()
		 *
		 * @param string[] $transports Array of HTTP transports to check. Default array contains
		 *                             'curl' and 'streams', in that order.
		 * @param array    $args       HTTP request arguments.
		 * @param string   $url        The URL to request.
		 */
		$request_order = apply_filters_deprecated( 'http_api_transports', array( $transports, $args, $url ), '6.4.0' );

		// Loop over each transport on each HTTP request looking for one which will serve this request's needs.
		foreach ( $request_order as $transport ) {
			if ( in_array( $transport, $transports, true ) ) {
				$transport = ucfirst( $transport );
			}
			$class = 'WP_Http_' . $transport;

			// Check to see if this transport is a possibility, calls the transport statically.
			if ( ! call_user_func( array( $class, 'test' ), $args, $url ) ) {
				continue;
			}

			return $class;
		}

		return false;
	}

	/**
	 * Dispatches a HTTP request to a supporting transport.
	 *
	 * Tests each transport in order to find a transport which matches the request arguments.
	 * Also caches the transport instance to be used later.
	 *
	 * The order for requests is cURL, and then PHP Streams.
	 *
	 * @since 3.2.0
	 * @deprecated 5.1.0 Use WP_Http::request()
	 * @see WP_Http::request()
	 *
	 * @param string $url  URL to request.
	 * @param array  $args Request arguments.
	 * @return array|WP_Error Array containing 'headers', 'body', 'response', 'cookies', 'filename'.
	 *                        A WP_Error instance upon error.
	 *
	 * @phpstan-ignore method.unused (Deprecated in 5.1.0. Core does not remove deprecated methods.)
	 */
	private function _dispatch_request( $url, $args ) {
		static $transports = array();

		$class = $this->_get_first_available_transport( $args, $url );
		if ( ! $class ) {
			return new WP_Error( 'http_failure', __( 'There are no HTTP transports available which can complete the requested request.' ) );
		}

		// Transport claims to support request, instantiate it and give it a whirl.
		if ( empty( $transports[ $class ] ) ) {
			$transports[ $class ] = new $class();
		}

		$response = $transports[ $class ]->request( $url, $args );

		/** This action is documented in wp-includes/class-wp-http.php */
		do_action( 'http_api_debug', $response, 'response', $class, $args, $url );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		/** This filter is documented in wp-includes/class-wp-http.php */
		return apply_filters( 'http_response', $response, $args, $url );
	}

	/**
	 * Uses the POST HTTP method.
	 *
	 * Used for sending data that is expected to be in the body.
	 *
	 * @since 2.7.0
	 *
	 * @param string       $url  The request URL.
	 * @param string|array $args Optional. Override the defaults.
	 * @return array|WP_Error Array containing 'headers', 'body', 'response', 'cookies', 'filename'.
	 *                        A WP_Error instance upon error. See WP_Http::response() for details.
	 *
	 * @phpstan-return HTTP_Response|WP_Error
	 */
	public function post( $url, $args = array() ) {
		$defaults    = array( 'method' => 'POST' );
		$parsed_args = wp_parse_args( $args, $defaults );
		return $this->request( $url, $parsed_args );
	}

	/**
	 * Uses the GET HTTP method.
	 *
	 * Used for sending data that is expected to be in the body.
	 *
	 * @since 2.7.0
	 *
	 * @param string       $url  The request URL.
	 * @param string|array $args Optional. Override the defaults.
	 * @return array|WP_Error Array containing 'headers', 'body', 'response', 'cookies', 'filename'.
	 *                        A WP_Error instance upon error. See WP_Http::response() for details.
	 *
	 * @phpstan-return HTTP_Response|WP_Error
	 */
	public function get( $url, $args = array() ) {
		$defaults    = array( 'method' => 'GET' );
		$parsed_args = wp_parse_args( $args, $defaults );
		return $this->request( $url, $parsed_args );
	}

	/**
	 * Uses the HEAD HTTP method.
	 *
	 * Used for sending data that is expected to be in the body.
	 *
	 * @since 2.7.0
	 *
	 * @param string       $url  The request URL.
	 * @param string|array $args Optional. Override the defaults.
	 * @return array|WP_Error Array containing 'headers', 'body', 'response', 'cookies', 'filename'.
	 *                        A WP_Error instance upon error. See WP_Http::response() for details.
	 *
	 * @phpstan-return HTTP_Response|WP_Error
	 */
	public function head( $url, $args = array() ) {
		$defaults    = array( 'method' => 'HEAD' );
		$parsed_args = wp_parse_args( $args, $defaults );
		return $this->request( $url, $parsed_args );
	}

	/**
	 * Parses the responses and splits the parts into headers and body.
	 *
	 * @since 2.7.0
	 *
	 * @param string $response The full response string.
	 * @return array {
	 *     Array with response headers and body.
	 *
	 *     @type string $headers HTTP response headers.
	 *     @type string $body    HTTP response body.
	 * }
	 */
	public static function processResponse( $response ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		$response = explode( "\r\n\r\n", $response, 2 );

		return array(
			'headers' => $response[0],
			'body'    => $response[1] ?? '',
		);
	}

	/**
	 * Transforms header string into an array.
	 *
	 * @since 2.7.0
	 *
	 * @param string|array $headers The original headers. If a string is passed, it will be converted
	 *                              to an array. If an array is passed, then it is assumed to be
	 *                              raw header data with numeric keys with the headers as the values.
	 *                              No headers must be passed that were already processed.
	 * @param string       $url     Optional. The URL that was requested. Default empty.
	 * @return array {
	 *     Processed string headers. If duplicate headers are encountered,
	 *     then a numbered array is returned as the value of that header-key.
	 *
	 *     @type array                         $response {
	 *         @type int    $code    The response status code. Default 0.
	 *         @type string $message The response message. Default empty.
	 *     }
	 *     @type array<string, string|string[]> $headers  The processed header data, keyed by lowercased header name.
	 *     @type WP_Http_Cookie[]               $cookies  If the original headers contain the 'Set-Cookie' key,
	 *                                                    an array containing `WP_Http_Cookie` objects is returned.
	 * }
	 */
	public static function processHeaders( $headers, $url = '' ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		// Split headers, one per array element.
		if ( is_string( $headers ) ) {
			// Tolerate line terminator: CRLF = LF (RFC 2616 19.3).
			$headers = str_replace( "\r\n", "\n", $headers );
			/*
			 * Unfold folded header fields. LWS = [CRLF] 1*( SP | HT ) <US-ASCII SP, space (32)>,
			 * <US-ASCII HT, horizontal-tab (9)> (RFC 2616 2.2).
			 */
			$headers = preg_replace( '/\n[ \t]/', ' ', $headers );
			// Create the headers array.
			$headers = explode( "\n", $headers );
		}

		$response = array(
			'code'    => 0,
			'message' => '',
		);

		/*
		 * If a redirection has taken place, The headers for each page request may have been passed.
		 * In this case, determine the final HTTP header and parse from there.
		 */
		for ( $i = count( $headers ) - 1; $i >= 0; $i-- ) {
			if ( ! empty( $headers[ $i ] ) && ! str_contains( $headers[ $i ], ':' ) ) {
				$headers = array_splice( $headers, $i );
				break;
			}
		}

		$cookies    = array();
		$newheaders = array();
		foreach ( (array) $headers as $tempheader ) {
			if ( empty( $tempheader ) ) {
				continue;
			}

			if ( ! str_contains( $tempheader, ':' ) ) {
				$stack   = explode( ' ', $tempheader, 3 );
				$stack[] = '';
				list( , $response['code'], $response['message']) = $stack;
				continue;
			}

			list($key, $value) = explode( ':', $tempheader, 2 );

			$key   = strtolower( $key );
			$value = trim( $value );

			if ( isset( $newheaders[ $key ] ) ) {
				if ( ! is_array( $newheaders[ $key ] ) ) {
					$newheaders[ $key ] = array( $newheaders[ $key ] );
				}
				$newheaders[ $key ][] = $value;
			} else {
				$newheaders[ $key ] = $value;
			}
			if ( 'set-cookie' === $key ) {
				$cookies[] = new WP_Http_Cookie( $value, $url );
			}
		}

		// Cast the Response Code to an int.
		$response['code'] = (int) $response['code'];

		return array(
			'response' => $response,
			'headers'  => $newheaders,
			'cookies'  => $cookies,
		);
	}

	/**
	 * Takes the arguments for a ::request() and checks for the cookie array.
	 *
	 * If it's found, then it upgrades any basic name => value pairs to WP_Http_Cookie instances,
	 * which are each parsed into strings and added to the Cookie: header (within the arguments array).
	 * Edits the array by reference.
	 *
	 * @since 2.8.0
	 *
	 * @param array $r Full array of args passed into ::request()
	 */
	public static function buildCookieHeader( &$r ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		if ( ! empty( $r['cookies'] ) ) {
			// Upgrade any name => value cookie pairs to WP_Http_Cookie instances.
			foreach ( $r['cookies'] as $name => $value ) {
				if ( ! is_object( $value ) ) {
					$r['cookies'][ $name ] = new WP_Http_Cookie(
						array(
							'name'  => $name,
							'value' => $value,
						)
					);
				}
			}

			$cookies_header = '';
			foreach ( (array) $r['cookies'] as $cookie ) {
				$cookies_header .= $cookie->getHeaderValue() . '; ';
			}

			$cookies_header         = substr( $cookies_header, 0, -2 );
			$r['headers']['cookie'] = $cookies_header;
		}
	}

	/**
	 * Decodes chunk transfer-encoding, based off the HTTP 1.1 specification.
	 *
	 * Based off the HTTP http_encoding_dechunk function.
	 *
	 * @link https://tools.ietf.org/html/rfc2616#section-19.4.6 Process for chunked decoding.
	 *
	 * @since 2.7.0
	 *
	 * @param string $body Body content.
	 * @return string Chunked decoded body on success or raw body on failure.
	 */
	public static function chunkTransferDecode( $body ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		// The body is not chunked encoded or is malformed.
		if ( ! preg_match( '/^([0-9a-f]+)[^\r\n]*\r\n/i', trim( $body ) ) ) {
			return $body;
		}

		$parsed_body = '';

		// We'll be altering $body, so need a backup in case of error.
		$body_original = $body;

		while ( true ) {
			$has_chunk = (bool) preg_match( '/^([0-9a-f]+)[^\r\n]*\r\n/i', $body, $match );
			if ( ! $has_chunk || empty( $match[1] ) ) {
				return $body_original;
			}

			$length       = hexdec( $match[1] );
			$chunk_length = strlen( $match[0] );

			// Parse out the chunk of data.
			$parsed_body .= substr( $body, $chunk_length, $length );

			// Remove the chunk from the raw data.
			$body = substr( $body, $length + $chunk_length );

			// End of the document.
			if ( '0' === trim( $body ) ) {
				return $parsed_body;
			}
		}
	}

	/**
	 * Determines whether an HTTP API request to the given URL should be blocked.
	 *
	 * Those who are behind a proxy and want to prevent access to certain hosts may do so. This will
	 * prevent plugins from working and core functionality, if you don't include `api.wordpress.org`.
	 *
	 * You block external URL requests by defining `WP_HTTP_BLOCK_EXTERNAL` as true in your `wp-config.php`
	 * file and this will only allow localhost and your site to make requests. The constant
	 * `WP_ACCESSIBLE_HOSTS` will allow additional hosts to go through for requests. The format of the
	 * `WP_ACCESSIBLE_HOSTS` constant is a comma separated list of hostnames to allow, wildcard domains
	 * are supported, eg `*.wordpress.org` will allow for all subdomains of `wordpress.org` to be contacted.
	 *
	 * @since 2.8.0
	 *
	 * @link https://core.trac.wordpress.org/ticket/8927 Allow preventing external requests.
	 * @link https://core.trac.wordpress.org/ticket/14636 Allow wildcard domains in WP_ACCESSIBLE_HOSTS
	 *
	 * @param string $uri URI of url.
	 * @return bool True to block, false to allow.
	 */
	public function block_request( $uri ) {
		// We don't need to block requests, because nothing is blocked.
		if ( ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL ) {
			return false;
		}

		$check = parse_url( $uri );
		if ( ! $check ) {
			return true;
		}

		$home = parse_url( get_option( 'siteurl' ) );

		// Don't block requests back to ourselves by default.
		if ( 'localhost' === $check['host'] || ( isset( $home['host'] ) && $home['host'] === $check['host'] ) ) {
			/**
			 * Filters whether to block local HTTP API requests.
			 *
			 * A local request is one to `localhost` or to the same host as the site itself.
			 *
			 * @since 2.8.0
			 *
			 * @param bool $block Whether to block local requests. Default false.
			 */
			return apply_filters( 'block_local_requests', false );
		}

		if ( ! defined( 'WP_ACCESSIBLE_HOSTS' ) ) {
			return true;
		}

		static $accessible_hosts = null;
		static $wildcard_regex   = array();
		if ( null === $accessible_hosts ) {
			$accessible_hosts = preg_split( '|,\s*|', WP_ACCESSIBLE_HOSTS );

			if ( str_contains( WP_ACCESSIBLE_HOSTS, '*' ) ) {
				$wildcard_regex = array();
				foreach ( $accessible_hosts as $host ) {
					$wildcard_regex[] = str_replace( '\*', '.+', preg_quote( $host, '/' ) );
				}
				$wildcard_regex = '/^(' . implode( '|', $wildcard_regex ) . ')$/i';
			}
		}

		if ( ! empty( $wildcard_regex ) ) {
			return ! preg_match( $wildcard_regex, $check['host'] );
		} else {
			return ! in_array( $check['host'], $accessible_hosts, true ); // Inverse logic, if it's in the array, then don't block it.
		}
	}

	/**
	 * Used as a wrapper for PHP's parse_url() function that handles edgecases in < PHP 5.4.7.
	 *
	 * @deprecated 4.4.0 Use wp_parse_url()
	 * @see wp_parse_url()
	 *
	 * @param string $url The URL to parse.
	 * @return bool|array False on failure; Array of URL components on success;
	 *                    See parse_url()'s return values.
	 */
	protected static function parse_url( $url ) {
		_deprecated_function( __METHOD__, '4.4.0', 'wp_parse_url()' );
		return wp_parse_url( $url );
	}

	/**
	 * Converts a relative URL to an absolute URL relative to a given URL.
	 *
	 * If an Absolute URL is provided, no processing of that URL is done.
	 *
	 * @since 3.4.0
	 *
	 * @param string $maybe_relative_path The URL which might be relative.
	 * @param string $url                 The URL which $maybe_relative_path is relative to.
	 * @return string An Absolute URL, in a failure condition where the URL cannot be parsed, the relative URL will be returned.
	 */
	public static function make_absolute_url( $maybe_relative_path, $url ) {
		if ( empty( $url ) ) {
			return $maybe_relative_path;
		}

		$url_parts = wp_parse_url( $url );
		if ( ! $url_parts ) {
			return $maybe_relative_path;
		}

		$relative_url_parts = wp_parse_url( $maybe_relative_path );
		if ( ! $relative_url_parts ) {
			return $maybe_relative_path;
		}

		// Check for a scheme on the 'relative' URL.
		if ( ! empty( $relative_url_parts['scheme'] ) ) {
			return $maybe_relative_path;
		}

		$absolute_path = $url_parts['scheme'] . '://';

		// Schemeless URLs will make it this far, so we check for a host in the relative URL
		// and convert it to a protocol-URL.
		if ( isset( $relative_url_parts['host'] ) ) {
			$absolute_path .= $relative_url_parts['host'];
			if ( isset( $relative_url_parts['port'] ) ) {
				$absolute_path .= ':' . $relative_url_parts['port'];
			}
		} else {
			$absolute_path .= $url_parts['host'];
			if ( isset( $url_parts['port'] ) ) {
				$absolute_path .= ':' . $url_parts['port'];
			}
		}

		// Start off with the absolute URL path.
		$path = ! empty( $url_parts['path'] ) ? $url_parts['path'] : '/';

		// If it's a root-relative path, then great.
		if ( ! empty( $relative_url_parts['path'] ) && '/' === $relative_url_parts['path'][0] ) {
			$path = $relative_url_parts['path'];

			// Else it's a relative path.
		} elseif ( ! empty( $relative_url_parts['path'] ) ) {
			// Strip off any file components from the absolute path.
			$path = substr( $path, 0, strrpos( $path, '/' ) + 1 );

			// Build the new path.
			$path .= $relative_url_parts['path'];

			// Strip all /path/../ out of the path.
			while ( strpos( $path, '../' ) > 1 ) {
				$path = preg_replace( '![^/]+/\.\./!', '', $path, -1, $segment_replacement_count );
				if ( 0 === $segment_replacement_count ) {
					break;
				}
			}

			// Strip any final leading ../ from the path.
			$path = preg_replace( '!^/(\.\./)+!', '', $path );
		}

		// Add the query string.
		if ( ! empty( $relative_url_parts['query'] ) ) {
			$path .= '?' . $relative_url_parts['query'];
		}

		// Add the fragment.
		if ( ! empty( $relative_url_parts['fragment'] ) ) {
			$path .= '#' . $relative_url_parts['fragment'];
		}

		return $absolute_path . '/' . ltrim( $path, '/' );
	}

	/**
	 * Handles an HTTP redirect and follows it if appropriate.
	 *
	 * @since 3.7.0
	 *
	 * @param string $url      The URL which was requested.
	 * @param array  $args     The arguments which were used to make the request.
	 * @param array  $response The response of the HTTP request.
	 * @return array|false|WP_Error An HTTP API response array if the redirect is successfully followed,
	 *                              false if no redirect is present, or a WP_Error object if there's an error.
	 */
	public static function handle_redirects( $url, $args, $response ) {
		// If no redirects are present, or, redirects were not requested, perform no action.
		if ( ! isset( $response['headers']['location'] ) || 0 === $args['_redirection'] ) {
			return false;
		}

		// Only perform redirections on redirection http codes.
		if ( $response['response']['code'] > 399 || $response['response']['code'] < 300 ) {
			return false;
		}

		// Don't redirect if we've run out of redirects.
		if ( $args['redirection']-- <= 0 ) {
			return new WP_Error( 'http_request_failed', __( 'Too many redirects.' ) );
		}

		$redirect_location = $response['headers']['location'];

		// If there were multiple Location headers, use the last header specified.
		if ( is_array( $redirect_location ) ) {
			$redirect_location = array_pop( $redirect_location );
		}

		$redirect_location = self::make_absolute_url( $redirect_location, $url );

		// POST requests should not POST to a redirected location.
		if ( 'POST' === $args['method'] ) {
			if ( in_array( $response['response']['code'], array( 302, 303 ), true ) ) {
				$args['method'] = 'GET';
			}
		}

		// Include valid cookies in the redirect process.
		if ( ! empty( $response['cookies'] ) ) {
			foreach ( $response['cookies'] as $cookie ) {
				if ( $cookie->test( $redirect_location ) ) {
					$args['cookies'][] = $cookie;
				}
			}
		}

		return wp_remote_request( $redirect_location, $args );
	}

	/**
	 * Determines if a specified string represents an IP address or not.
	 *
	 * This function also detects the type of the IP address, returning either
	 * '4' or '6' to represent an IPv4 and IPv6 address respectively.
	 * This does not verify if the IP is a valid IP, only that it appears to be
	 * an IP address.
	 *
	 * @link http://home.deds.nl/~aeron/regex/ for IPv6 regex.
	 *
	 * @since 3.7.0
	 *
	 * @param string $maybe_ip A suspected IP address.
	 * @return int|false Upon success, '4' or '6' to represent an IPv4 or IPv6 address, false upon failure.
	 */
	public static function is_ip_address( $maybe_ip ) {
		if ( preg_match( '/^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $maybe_ip ) ) {
			return 4;
		}

		if ( str_contains( $maybe_ip, ':' ) && preg_match( '/^(((?=.*(::))(?!.*\3.+\3))\3?|([\dA-F]{1,4}(\3|:\b|$)|\2))(?4){5}((?4){2}|(((2[0-4]|1\d|[1-9])?\d|25[0-5])\.?\b){4})$/i', trim( $maybe_ip, ' []' ) ) ) {
			return 6;
		}

		return false;
	}
}
