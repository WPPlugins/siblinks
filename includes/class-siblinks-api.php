<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Signed HTTP client for the SibLinks server.
 *
 * Request:  X-Signature = HMAC-SHA256(secret, timestamp \n METHOD \n path \n sha256(raw_body) \n nonce)
 *           (path is the API path, e.g. /v1/jobs; raw_body is exactly what is sent; the nonce
 *           makes every request unique so the server can reject replays)
 *           With a server from 0.11.0 the site's domain is added: "\n host:" + domain, also sent
 *           as X-Site-Host. The server ties the Site ID to the first domain it sees.
 * Response: X-SibLinks-Signature = HMAC-SHA256(secret, "response" \n request_signature \n status \n sha256(body))
 *           A successful response without a valid signature is rejected.
 */
class SibLinks_Api {

	/** Option with the server version last seen (kept, unlike the cached plan). */
	const SERVER_VERSION_OPTION = 'siblinks_server_version';

	/** The first server version that ties a site to its domain. */
	const HOST_SINCE = '0.11.0';

	/**
	 * @param string     $method  HTTP method.
	 * @param string     $path    API path, e.g. /v1/jobs.
	 * @param array|null $body    JSON body.
	 * @param int        $timeout Seconds.
	 * @param array|null $cfg     Optional api_base/site_id/secret overriding the saved settings.
	 * @return array|WP_Error Decoded JSON body.
	 */
	public static function request( $method, $path, $body = null, $timeout = 60, $cfg = null ) {
		$s = $cfg ? wp_parse_args( $cfg, SibLinks_Settings::all() ) : SibLinks_Settings::all();
		if ( '' === $s['api_base'] || '' === $s['site_id'] || '' === $s['secret'] ) {
			return new WP_Error( 'not_configured', self::error_message( 'not_configured' ) );
		}
		$method  = strtoupper( $method );
		$raw     = '';
		$headers = array(
			'Accept'    => 'application/json',
			'X-Site-Id' => $s['site_id'],
		);

		if ( null !== $body ) {
			$raw = wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
			if ( false === $raw ) {
				return new WP_Error( 'encode_failed', self::error_message( 'encode_failed' ) );
			}
			$headers['Content-Type'] = 'application/json';
			if ( strlen( $raw ) > 2048 && function_exists( 'gzencode' ) ) {
				$raw                         = gzencode( $raw, 6 );
				$headers['Content-Encoding'] = 'gzip';
			}
		}

		if ( ! SibLinks_Settings::base_allowed( $s['api_base'] ) ) {
			return new WP_Error( 'insecure_base', self::error_message( 'insecure_base' ) );
		}

		// The site's domain goes with every request to a server that ties a site to its domain
		// (server 0.11.0), so a copy of the site with the same Site ID cannot use its checks.
		$host = self::site_host();
		$tied = '' !== $host && self::server_ties_host();
		$res  = self::send( $method, $path, $raw, $headers, $timeout, $s, $tied ? $host : '' );
		if ( '' !== $host && is_wp_error( $res ) ) {
			if ( $tied && 'invalid_signature' === $res->get_error_code() ) {
				// An older server does not sign the domain: forget its version and try once without it.
				delete_option( self::SERVER_VERSION_OPTION );
				$res = self::send( $method, $path, $raw, $headers, $timeout, $s, '' );
			} elseif ( ! $tied && 'site_host_required' === $res->get_error_code() ) {
				// The server ties this site to its domain, and this install did not know that yet.
				update_option( self::SERVER_VERSION_OPTION, self::HOST_SINCE, false );
				$res = self::send( $method, $path, $raw, $headers, $timeout, $s, $host );
			}
		}
		return $res;
	}

	/**
	 * Sign and send one request. Every call has its own timestamp and nonce, so a retry is a new request.
	 *
	 * @param string $method  HTTP method.
	 * @param string $path    API path.
	 * @param string $raw     Body exactly as sent ('' for none).
	 * @param array  $headers Headers so far.
	 * @param int    $timeout Seconds.
	 * @param array  $s       api_base, site_id and secret.
	 * @param string $host    The site's domain, signed and sent as X-Site-Host, or '' for none.
	 * @return array|WP_Error Decoded JSON body.
	 */
	private static function send( $method, $path, $raw, $headers, $timeout, $s, $host ) {
		$ts      = (string) time();
		$nonce   = bin2hex( random_bytes( 16 ) );
		$message = $ts . "\n" . $method . "\n" . $path . "\n" . hash( 'sha256', $raw ) . "\n" . $nonce;
		if ( '' !== $host ) {
			$message               .= "\nhost:" . $host;
			$headers['X-Site-Host'] = $host;
		}
		$req_sig                = hash_hmac( 'sha256', $message, $s['secret'] );
		$headers['X-Timestamp'] = $ts;
		$headers['X-Nonce']     = $nonce;
		$headers['X-Signature'] = $req_sig;

		$args = array(
			'method'      => $method,
			'headers'     => $headers,
			'timeout'     => $timeout,
			'redirection' => 0, // page content is never re-sent to another address
		);
		if ( 'GET' !== $method ) {
			$args['body'] = $raw;
		}

		$res = self::safe_call( $s['api_base'], fn() => wp_safe_remote_request( $s['api_base'] . $path, $args ) );
		return self::parse( $res, $req_sig, $s['secret'] );
	}

	/** True when the server is known to tie a site to its domain (never calls the server). */
	private static function server_ties_host() {
		$ver = (string) get_option( self::SERVER_VERSION_OPTION, '' );
		return '' !== $ver && version_compare( $ver, self::HOST_SINCE, '>=' );
	}

	/**
	 * This site's domain as the server keeps it: lowercase, without "www.", a port or a path, and an
	 * international domain in its xn-- form. '' when it cannot be told (then no domain is sent).
	 */
	public static function site_host() {
		$host = strtolower( rtrim( (string) wp_parse_url( home_url(), PHP_URL_HOST ), '.' ) );
		if ( '' !== $host && ! preg_match( '/^[a-z0-9.-]+$/', $host ) && function_exists( 'idn_to_ascii' ) ) {
			$ascii = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
			$host  = is_string( $ascii ) ? strtolower( $ascii ) : '';
		}
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		$valid = strlen( $host ) <= 253 && preg_match( '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $host );
		return $valid ? $host : '';
	}

	/**
	 * Run a wp_safe_remote_* call. These refuse private/loopback addresses and unusual ports
	 * (SSRF protection). A local development server is let through only for that one host, and only
	 * on a local/development install or when SIBLINKS_ALLOW_PRIVATE_HOST is defined.
	 */
	private static function safe_call( $base, $fn ) {
		$host     = strtolower( trim( (string) wp_parse_url( $base, PHP_URL_HOST ), '[]' ) );
		$port     = (int) wp_parse_url( $base, PHP_URL_PORT );
		$is_local = ( defined( 'SIBLINKS_ALLOW_PRIVATE_HOST' ) && SIBLINKS_ALLOW_PRIVATE_HOST )
			|| ( SibLinks_Settings::is_dev_env() && SibLinks_Settings::is_local_host( $host ) );
		if ( ! $is_local || '' === $host ) {
			return $fn();
		}
		$host_cb = function ( $external, $h ) use ( $host ) {
			return strtolower( trim( (string) $h, '[]' ) ) === $host ? true : $external;
		};
		$port_cb = function ( $ports ) use ( $port ) {
			if ( $port ) {
				$ports[] = $port;
			}
			return $ports;
		};
		add_filter( 'http_request_host_is_external', $host_cb, 10, 2 );
		add_filter( 'http_allowed_safe_ports', $port_cb );
		try {
			return $fn();
		} finally {
			remove_filter( 'http_request_host_is_external', $host_cb, 10 );
			remove_filter( 'http_allowed_safe_ports', $port_cb );
		}
	}

	/** Technical details go to the PHP error log (only with WP_DEBUG), never to the screen. */
	private static function log( $what ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'SibLinks: ' . $what ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- only with WP_DEBUG, never shown on screen.
		}
	}

	/** Unsigned health check, to tell a wrong address apart from wrong credentials. */
	public static function health( $api_base ) {
		if ( '' === (string) $api_base ) {
			return new WP_Error( 'not_configured', self::error_message( 'not_configured' ) );
		}
		if ( ! SibLinks_Settings::base_allowed( $api_base ) ) {
			return new WP_Error( 'insecure_base', self::error_message( 'insecure_base' ) );
		}
		$res = self::parse( self::safe_call( $api_base, fn() => wp_safe_remote_get( $api_base . '/v1/health', array( 'timeout' => 15 ) ) ), null, null, true );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( empty( $res['ok'] ) ) {
			return new WP_Error( 'bad_response', self::error_message( 'bad_response' ) );
		}
		return $res;
	}

	/**
	 * @param array|WP_Error $res      HTTP response.
	 * @param string|null    $req_sig  Signature of the request (signed calls only).
	 * @param string|null    $secret   Secret (signed calls only).
	 * @param bool           $probe    Connection test: a reply that is not ours means a wrong address.
	 */
	private static function parse( $res, $req_sig = null, $secret = null, $probe = false ) {
		if ( is_wp_error( $res ) ) {
			self::log( 'request failed: ' . $res->get_error_message() );
			return new WP_Error( 'connection_failed', self::error_message( 'connection_failed' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = (string) wp_remote_retrieve_body( $res );
		$data = json_decode( $body, true );

		// Signed requests: a successful answer must carry a valid signature bound to this request.
		// (An unsigned error answer can only make the request fail, so it is still reported.)
		if ( null !== $req_sig && $code >= 200 && $code < 400 ) {
			$got    = (string) wp_remote_retrieve_header( $res, 'x-siblinks-signature' );
			$expect = hash_hmac( 'sha256', "response\n" . $req_sig . "\n" . $code . "\n" . hash( 'sha256', $body ), $secret );
			if ( '' === $got || ! hash_equals( $expect, strtolower( $got ) ) ) {
				return new WP_Error( 'unsigned_response', self::error_message( 'unsigned_response' ), array( 'status' => $code ) );
			}
		}

		// A job that failed is a normal answer (200 with "status": "failed" and its error): the caller reads it.
		$job_answer = is_array( $data ) && $code >= 200 && $code < 300 && isset( $data['status'] ) && is_string( $data['status'] );
		if ( ! $job_answer && is_array( $data ) && isset( $data['error']['code'] ) && is_string( $data['error']['code'] ) ) {
			$err = sanitize_key( $data['error']['code'] );
			return new WP_Error( $err, self::error_message( $err ), array( 'status' => $code ) );
		}
		if ( 413 === $code ) {
			return new WP_Error( 'payload_too_large', self::error_message( 'payload_too_large' ), array( 'status' => $code ) );
		}
		if ( $code >= 500 ) {
			return new WP_Error( 'server_down', self::error_message( 'server_down' ), array( 'status' => $code ) );
		}
		if ( ! is_array( $data ) || $code < 200 || $code >= 400 ) {
			// A reply that is not ours. On the connection test (or a 404 / plain 2xx page) the address is wrong;
			// otherwise it is most likely a proxy or firewall in between.
			self::log( 'unexpected reply, HTTP ' . $code );
			$wrong = $probe || 404 === $code || ( $code >= 200 && $code < 300 );
			$err   = $wrong ? 'bad_response' : 'connection_failed';
			return new WP_Error( $err, self::error_message( $err ), array( 'status' => $code ) );
		}
		return $data;
	}

	/** Customer-facing text for an error code. Unknown codes are never shown. */
	public static function error_message( $code ) {
		$map = array(
			'not_configured'       => __( 'The plugin is not connected to the server yet. Fill in the server address, the Site ID and the Secret in the settings.', 'siblinks' ),
			'connection_failed'    => __( 'No connection to the server. Try again in a few minutes.', 'siblinks' ),
			'insecure_base'        => __( 'The server address must start with https://.', 'siblinks' ),
			'unsigned_response'    => __( 'The connection to the server could not be verified. Try again. If it happens again, contact the service provider.', 'siblinks' ),
			'replayed_request'     => __( 'The request was not accepted. Try again.', 'siblinks' ),
			'server_down'          => __( 'The server is not available right now. Try again in a few minutes.', 'siblinks' ),
			'bad_response'         => __( 'There is no links server at this address. Check the server address (without /v1 at the end).', 'siblinks' ),
			'encode_failed'        => __( 'The page content could not be read. Try again, and if it happens again contact the service provider.', 'siblinks' ),
			'invalid_signature'    => __( 'The server refused the access details. Check the Site ID and the Secret, and that the clock on the site\'s server is set correctly.', 'siblinks' ),
			'license_inactive'     => __( 'This Site ID does not exist or is not active. Check it in the settings, or contact the service provider.', 'siblinks' ),
			'site_domain_mismatch' => __( 'These connection details belong to another site. If you moved the site to a new address, or this is a copy for testing, contact the service provider to update the connection.', 'siblinks' ),
			'site_host_required'   => __( 'These connection details belong to another site. If you moved the site to a new address, or this is a copy for testing, contact the service provider to update the connection.', 'siblinks' ),
			'insufficient_credits' => self::out_of_checks_text(),
			'site_inactive'        => __( 'This site is not active in the account right now, so the check was not completed. It was not counted.', 'siblinks' ),
			'targets_exceed_plan'  => __( 'More target pages than your plan allows. Lower "Maximum target pages" in the settings.', 'siblinks' ),
			'payload_too_large'    => __( 'The request is too large. Lower "Maximum target pages" in the settings.', 'siblinks' ),
			'rate_limited'         => __( 'Too many checks are open right now. Try again in a few seconds.', 'siblinks' ),
			'job_not_found'        => __( 'The check no longer exists on the server. Run a new check.', 'siblinks' ),
			'no_content'           => __( 'No text to check was found on the page. If the page is built with a page builder, try "Load the published page" in the settings.', 'siblinks' ),
			'upstream_unavailable' => __( 'The service is not available right now. Try again in a few minutes.', 'siblinks' ),
			'server_restarted'     => __( 'The server restarted during the check. Run a new check.', 'siblinks' ),
			'timeout'              => __( 'The check did not finish in time. Run a new check.', 'siblinks' ),
			'invalid_payload'      => __( 'To continue, update the plugin to the latest version and try again.', 'siblinks' ),
			'no_candidates'        => __( 'No pages on the site are close enough to the topic of this page. When related pages are published, search again. The check was not counted.', 'siblinks' ),
			'expired'              => __( 'The search did not finish in time and was not counted. You can search again.', 'siblinks' ),
			'job_not_awaiting'     => __( 'This search has already ended. You can search again.', 'siblinks' ),
			'server_too_old'       => __( 'This search is not available on the links server yet. Contact the service provider.', 'siblinks' ),
			'all_linked'           => __( 'All the related pages already link here, or already have a suggestion to link here. The search was not counted.', 'siblinks' ),
			'no_source_content'    => __( 'The chosen pages could not be read. The search was not counted. Try again. If it happens again, the site admin can choose "Load the published page" in the settings.', 'siblinks' ),
			'not_published'        => __( 'You can only search for links to a published page.', 'siblinks' ),
			'in_no_content'        => __( 'There is not enough text to find sentences that fit a link to here. The search was not counted. When related content is published, search again.', 'siblinks' ),
			'excluded'             => __( 'This page is marked in the settings as a page that links are not suggested to.', 'siblinks' ),
			'internal_error'       => __( 'Something went wrong on the server. Try again in a few minutes. If it happens again, contact the service provider.', 'siblinks' ),
		);
		if ( isset( $map[ $code ] ) ) {
			return $map[ $code ];
		}
		self::log( 'unknown error code: ' . sanitize_key( (string) $code ) );
		return __( 'Something went wrong with the connection to the server. Try again in a few minutes.', 'siblinks' );
	}

	/** Keep the cached plan in step after a check was created (the server returns the new balance). */
	public static function remember_credits( $remaining ) {
		$plan = get_transient( 'siblinks_plan' );
		if ( is_array( $plan ) ) {
			$plan['credits_remaining'] = null === $remaining ? null : (int) $remaining;
			$plan['_at']               = time();
			set_transient( 'siblinks_plan', $plan, HOUR_IN_SECONDS );
		}
	}

	/**
	 * True when the site uses the account's checks (bought in packs) and not a monthly quota.
	 * Servers from 0.8.1 say so in plan.billing; older ones: no monthly quota but a balance.
	 *
	 * @param array|null $plan Defaults to the cached plan (never calls the server).
	 */
	public static function uses_credits( $plan = null ) {
		if ( null === $plan ) {
			$plan = get_transient( 'siblinks_plan' );
		}
		if ( ! is_array( $plan ) ) {
			return false;
		}
		if ( isset( $plan['billing'] ) ) {
			return 'credits' === $plan['billing'];
		}
		return empty( $plan['monthly_checks'] ) && isset( $plan['credits_remaining'] ) && null !== $plan['credits_remaining'];
	}

	/** "Out of checks" with the right wording: monthly quota, or account checks (with or without a customer area). */
	public static function out_of_checks_text() {
		if ( ! self::uses_credits() ) {
			return __( 'No checks left this month. For more checks, contact the service provider.', 'siblinks' );
		}
		return '' !== self::buy_url()
			? __( 'You are out of checks. For more checks, go to the customer area.', 'siblinks' )
			: __( 'You are out of checks. For more checks, contact the service provider.', 'siblinks' );
	}

	/** Where the customer gets more checks (https only), or ''. From the cached plan. */
	public static function buy_url() {
		$plan = get_transient( 'siblinks_plan' );
		$url  = is_array( $plan ) && isset( $plan['portal_url'] ) && is_string( $plan['portal_url'] ) ? $plan['portal_url'] : '';
		return 0 === strpos( $url, 'https://' ) ? $url : '';
	}

	/**
	 * The message of the last "this site may not use the server" answer, while it is remembered
	 * (a minute), or ''. From the cache only: never calls the server.
	 */
	public static function access_problem() {
		$failed = get_transient( 'siblinks_plan_error' );
		return ( is_string( $failed ) && self::is_access_error( $failed ) ) ? self::error_message( $failed ) : '';
	}

	/**
	 * Cache the plan from a /v1/account answer.
	 *
	 * @param array $res The signed answer.
	 * @return array The plan as cached.
	 */
	public static function remember_plan( $res ) {
		delete_transient( 'siblinks_plan_error' );
		$plan         = is_array( $res['plan'] ?? null ) ? $res['plan'] : array();
		$plan['_at']  = time();
		$plan['_ver'] = is_string( $res['version'] ?? null ) ? sanitize_text_field( $res['version'] ) : '';
		if ( '' !== $plan['_ver'] ) {
			update_option( self::SERVER_VERSION_OPTION, $plan['_ver'], false );
		}
		set_transient( 'siblinks_plan', $plan, HOUR_IN_SECONDS );
		return $plan;
	}

	/** Errors that mean "this site may not use the server" (not a passing outage). */
	private static function is_access_error( $code ) {
		return in_array( $code, array( 'license_inactive', 'invalid_signature', 'not_configured', 'insecure_base', 'site_domain_mismatch', 'site_host_required' ), true );
	}

	/**
	 * True unless the server is known (from the cached plan) to be older than $version.
	 * Never calls the server.
	 */
	public static function server_at_least( $version ) {
		$plan = get_transient( 'siblinks_plan' );
		$ver  = is_array( $plan ) ? (string) ( $plan['_ver'] ?? '' ) : '';
		return '' === $ver || version_compare( $ver, $version, '>=' );
	}

	/** Plan limits from the server, cached for an hour (5 minutes for account checks). */
	public static function plan() {
		$plan = get_transient( 'siblinks_plan' );
		// With no checks left, ask again after 5 minutes: the quota may have been raised meanwhile.
		// Account checks are shared by all the account's sites and bought in the portal, so they
		// are always refreshed after 5 minutes.
		$stale = is_array( $plan ) && isset( $plan['credits_remaining'] )
			&& ( 0 === $plan['credits_remaining'] || self::uses_credits( $plan ) )
			&& (int) ( $plan['_at'] ?? 0 ) < time() - 5 * MINUTE_IN_SECONDS;
		if ( is_array( $plan ) && ! $stale ) {
			return $plan;
		}
		// A failed lookup is remembered for a minute, so a server outage does not slow every screen.
		// While the server is briefly unreachable, a plan we already have is still used: only
		// an answer that says the site is not allowed replaces it with the error.
		$failed = get_transient( 'siblinks_plan_error' );
		if ( is_string( $failed ) && '' !== $failed ) {
			return ( is_array( $plan ) && ! self::is_access_error( $failed ) ) ? $plan : new WP_Error( $failed, self::error_message( $failed ) );
		}
		$res = self::request( 'GET', '/v1/account', null, 20 );
		if ( is_wp_error( $res ) ) {
			set_transient( 'siblinks_plan_error', $res->get_error_code(), MINUTE_IN_SECONDS );
			if ( is_array( $plan ) && ! self::is_access_error( $res->get_error_code() ) ) {
				return $plan;
			}
			return $res;
		}
		return self::remember_plan( $res );
	}
}
