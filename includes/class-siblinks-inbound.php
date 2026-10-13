<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Links to this page" (0.12.0): which existing pages of the site should link to one page.
 *
 * One check, two steps (server 0.9.0, mode "inbound"):
 * 1. The summary of the page and summaries of the other pages go to the server, which picks the
 *    closest ones (up to 20). Pages that already link to it, or already have (or dismissed) a
 *    suggestion to it, are not sent.
 * 2. Those pages are rendered here as a visitor and their content is sent (by the first poll, not
 *    by the request that started the search). The check runs and is charged once, when it finishes.
 *
 * Each result is saved as a regular suggestion of the page that should link (kind 'in'), so it
 * waits in that page's own panel (block editor, classic, Elementor) with "add link" and the rest.
 *
 * Local states of a search: awaiting (step 2 not sent yet) -> sending (one request is sending it;
 * a claim, so two pollers never send twice) -> queued/processing -> done or failed.
 */
class SibLinks_Inbound {

	const MAX_SOURCES    = 20;
	const RESEND_SECONDS = 45;   // a failed step 2 is tried again at most this often
	const SENDING_STALE  = 180;  // a "sending" claim not refreshed for this long was left by a request that died

	/** Answers about step 2 that will not change by trying again. */
	const FINAL_ERRORS = array( 'invalid_payload', 'payload_too_large', 'invalid_signature', 'unsigned_response', 'license_inactive', 'job_not_found', 'insecure_base', 'not_configured' );

	public static function init() {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'wp_ajax_siblinks_inbound_start', array( __CLASS__, 'ajax_start' ) );
		add_action( 'wp_ajax_siblinks_inbound_poll', array( __CLASS__, 'ajax_poll' ) );
	}

	/** Address of the section on the page's suggestions screen ('' when the page cannot be linked to). */
	public static function url( $post_id ) {
		return self::linkable( $post_id ) && self::server_ready() ? SibLinks_Admin::page_url( $post_id ) . '#siblinks-inbound' : '';
	}

	/** False when the server is known to be older than 0.9.0 (no such search there). */
	public static function server_ready() {
		return SibLinks_Api::server_at_least( '0.9.0' );
	}

	/**
	 * Who may search: editors and admins (a search adds suggestions to other people's pages, and
	 * uses a check), within the roles allowed to run checks, and able to edit the page itself.
	 */
	public static function can_run( $post_id ) {
		return current_user_can( 'edit_others_posts' ) && SibLinks_Site::can_bulk() && SibLinks_Jobs::user_can_run( $post_id );
	}

	/** A page we would suggest as a target: published, chosen type, not excluded, no password (unless allowed). */
	public static function linkable( $post_id ) {
		return SibLinks_Jobs::valid_target( (int) $post_id, array_flip( SibLinks_Settings::id_list( 'excluded_ids' ) ) );
	}

	/** Published, but marked in the settings as a page not to suggest links to. */
	public static function is_excluded( $post_id ) {
		return 'publish' === get_post_status( $post_id ) && in_array( (int) $post_id, array_map( 'intval', SibLinks_Settings::id_list( 'excluded_ids' ) ), true );
	}

	/** The text for a failed search (the server's "no content" means something else here). */
	public static function error_text( $code ) {
		$own = array(
			'no_content'       => SibLinks_Api::error_message( 'in_no_content' ),
			'timeout'          => __( 'The search did not finish in time and was not counted. You can search again.', 'siblinks' ),
			'server_restarted' => __( 'The search stopped halfway and was not counted. You can search again.', 'siblinks' ),
			'job_not_found'    => __( 'The search no longer exists. You can search again.', 'siblinks' ),
			'cancelled'        => __( 'The search was cancelled and was not counted. You can search again.', 'siblinks' ),
			'site_inactive'    => __( 'This site is not active in the account right now, so the search was not completed and was not counted. For details, contact the service provider.', 'siblinks' ),
			'rate_limited'     => __( 'Too many checks and searches are open right now. Try again in a minute.', 'siblinks' ),
			'no_candidates'    => __( 'No pages on the site are close enough to the topic of this page. When related pages are published, search again. The search was not counted.', 'siblinks' ),
			'job_not_awaiting' => __( 'This search has already ended. You can search again.', 'siblinks' ),
		);
		return $own[ $code ] ?? SibLinks_Api::error_message( $code );
	}

	/** Pages that already link to $post_id (link index), or already have or dismissed a suggestion to it. */
	private static function settled_sources( $post_id ) {
		global $wpdb;
		$l   = SibLinks_DB::links_table();
		$s   = SibLinks_DB::suggestions_table();
		$ids = array_merge(
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
			(array) $wpdb->get_col( $wpdb->prepare( 'SELECT source_id FROM %i WHERE target_id = %d', $l, $post_id ) ),
			(array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM %i WHERE target_id = %d AND ( status = 'dismissed' OR ( status = 'new' AND kind = 'out' ) )", $s, $post_id ) )
		);
		return array_flip( array_map( 'intval', $ids ) );
	}

	/**
	 * Start a search for pages that could link to $post_id (step 1 only; the first poll sends step 2).
	 *
	 * @return array|WP_Error The local job row.
	 */
	public static function start( $post_id ) {
		global $wpdb;
		$post_id = (int) $post_id;
		if ( ! SibLinks_Admin::supported( get_post( $post_id ) ) ) {
			return new WP_Error( 'not_supported', __( 'This content type cannot be checked. The site admin can choose content types in the plugin settings.', 'siblinks' ) );
		}
		if ( ! self::can_run( $post_id ) ) {
			return new WP_Error( 'forbidden', __( 'You are not allowed to search for pages that could link to this page. The search is open to editors and admins who can run checks. If needed, ask the site admin.', 'siblinks' ) );
		}
		if ( ! self::linkable( $post_id ) ) {
			$code = self::is_excluded( $post_id ) ? 'excluded' : 'not_published';
			return new WP_Error( $code, SibLinks_Api::error_message( $code ) );
		}
		if ( ! self::server_ready() ) {
			return new WP_Error( 'server_too_old', SibLinks_Api::error_message( 'server_too_old' ) );
		}
		$latest = SibLinks_Jobs::latest_job( $post_id, 'in' );
		if ( $latest && in_array( $latest['status'], SibLinks_Jobs::OPEN, true )
			&& strtotime( $latest['created_at'] . ' UTC' ) > time() - SibLinks_Jobs::MAX_AGE_MIN * MINUTE_IN_SECONDS ) {
			return $latest; // already running
		}

		$plan = SibLinks_Api::plan();
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$limit = (int) SibLinks_Settings::get( 'max_targets' );
		if ( ! empty( $plan['max_targets'] ) ) {
			$limit = min( $limit, (int) $plan['max_targets'] );
		}
		$limit = min( $limit, 1000 );

		$settled = self::settled_sources( $post_id );
		$cands   = array();
		$all     = 0;
		foreach ( SibLinks_Content::targets( $post_id, $limit + count( $settled ) ) as $summary ) {
			++$all;
			if ( ! isset( $settled[ (int) $summary['id'] ] ) && count( $cands ) < $limit ) {
				unset( $summary['priority'] );
				$cands[] = $summary;
			}
		}
		if ( ! $cands ) {
			return self::record_failure( $post_id, '', $all ? 'all_linked' : 'no_candidates' );
		}

		$lang = SibLinks_Content::language_code( $post_id );
		$res  = SibLinks_Api::request(
			'POST',
			'/v1/jobs',
			array(
				'mode'       => 'inbound',
				'lang'       => '' !== $lang ? $lang : strtolower( substr( get_locale(), 0, 2 ) ),
				'target'     => SibLinks_Content::summary( $post_id ),
				'candidates' => $cands,
				'options'    => array( 'max_links' => self::MAX_SOURCES ),
			),
			90
		);
		if ( is_wp_error( $res ) ) {
			if ( 'insufficient_credits' === $res->get_error_code() ) {
				SibLinks_Api::remember_credits( 0 );
			}
			if ( 'invalid_payload' === $res->get_error_code() ) {
				// A server before 0.9.0 does not know this kind of check.
				return new WP_Error( 'server_too_old', SibLinks_Api::error_message( 'server_too_old' ) );
			}
			return $res;
		}
		if ( array_key_exists( 'credits_remaining', $res ) ) {
			SibLinks_Api::remember_credits( $res['credits_remaining'] );
		}
		$job_id = sanitize_text_field( (string) ( $res['job_id'] ?? '' ) );
		$status = sanitize_key( (string) ( $res['status'] ?? '' ) );
		if ( 'failed' === $status ) {
			$code = is_string( $res['error']['code'] ?? null ) ? sanitize_key( $res['error']['code'] ) : 'internal_error';
			return self::record_failure( $post_id, $job_id, $code );
		}
		if ( '' === $job_id || ! in_array( $status, array( 'awaiting', 'queued', 'processing' ), true ) ) {
			return new WP_Error( 'bad_response', SibLinks_Api::error_message( 'internal_error' ) );
		}
		$sources = array_values( array_filter( array_map( 'intval', (array) ( $res['sources'] ?? array() ) ) ) );

		// The same search may already have a row (the server answered a repeat with the same job).
		$t = SibLinks_DB::jobs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, status FROM %i WHERE job_id = %s AND kind = 'in' ORDER BY id DESC LIMIT 1", $t, $job_id ), ARRAY_A );
		// A row of this job that is no longer open failed here (e.g. the pages could not be read)
		// while the server still keeps the search: a new row continues it (the newest row is shown).
		if ( ! $row || ! in_array( $row['status'], SibLinks_Jobs::OPEN, true ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
			$wpdb->insert(
				$t,
				array(
					'post_id'    => $post_id,
					'kind'       => 'in',
					'job_id'     => $job_id,
					'status'     => $status,
					'stats'      => wp_json_encode( array( 'sources' => array_slice( $sources, 0, self::MAX_SOURCES ) ) ),
					'created_at' => current_time( 'mysql', true ),
					'updated_at' => current_time( 'mysql', true ),
				)
			);
		}
		SibLinks_Jobs::schedule();
		return SibLinks_Jobs::latest_job( $post_id, 'in' );
	}

	/** A search that ended before it started (nothing to compare): kept so the screen can say so. */
	private static function record_failure( $post_id, $job_id, $code ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$wpdb->insert(
			SibLinks_DB::jobs_table(),
			array(
				'post_id'    => (int) $post_id,
				'kind'       => 'in',
				'job_id'     => '' !== $job_id ? $job_id : 'local',
				'status'     => 'failed',
				'error'      => substr( $code, 0, 64 ),
				'created_at' => current_time( 'mysql', true ),
				'updated_at' => current_time( 'mysql', true ),
			)
		);
		return SibLinks_Jobs::latest_job( $post_id, 'in' );
	}

	private static function stats( array $job ) {
		$s = json_decode( (string) $job['stats'], true );
		return is_array( $s ) ? $s : array();
	}

	private static function set_stats( array $job, array $stats ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$wpdb->update( SibLinks_DB::jobs_table(), array( 'stats' => wp_json_encode( $stats ) ), array( 'id' => (int) $job['id'] ) );
	}

	/** Mark the row as being sent by this request. False when another request is already sending it. */
	private static function claim( array $job ) {
		global $wpdb;
		$t = SibLinks_DB::jobs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'sending', updated_at = %s WHERE id = %d AND status = 'awaiting'", $t, current_time( 'mysql', true ), (int) $job['id'] ) );
	}

	/** Back to "awaiting" after a temporary problem (only from "sending", i.e. our own claim). */
	private static function unclaim( array $job, array $stats ) {
		global $wpdb;
		$t = SibLinks_DB::jobs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'awaiting', stats = %s, updated_at = %s WHERE id = %d AND status = 'sending'", $t, wp_json_encode( $stats ), current_time( 'mysql', true ), (int) $job['id'] ) );
	}

	/**
	 * A search that failed here while the server still waits for its pages: tell the server, so it
	 * does not hold one of the site's open checks until it expires (server 0.9.1+; older ones ignore it).
	 */
	private static function cancel( array $job ) {
		if ( '' !== (string) $job['job_id'] && 'local' !== $job['job_id'] ) {
			SibLinks_Api::request( 'POST', '/v1/jobs/' . rawurlencode( $job['job_id'] ) . '/ack', array(), 10 );
		}
	}

	/** Refresh our own "sending" claim. */
	private static function touch( array $job ) {
		global $wpdb;
		$t = SibLinks_DB::jobs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET updated_at = %s WHERE id = %d AND status = 'sending'", $t, current_time( 'mysql', true ), (int) $job['id'] ) );
	}

	/** A "sending" claim left by a request that died: free it. */
	public static function release_stale( array $job ) {
		if ( 'sending' === $job['status'] && strtotime( $job['updated_at'] . ' UTC' ) < time() - self::SENDING_STALE ) {
			self::unclaim( $job, self::stats( $job ) );
		}
	}

	/**
	 * Step 2: render the picked pages as a visitor and send their content. Only the request that
	 * claims the row sends; on a temporary problem the row goes back to "awaiting" and a later
	 * poll tries again (at most every RESEND_SECONDS; the server keeps the search for 10 minutes).
	 */
	public static function send_sources( array $job ) {
		$stats = self::stats( $job );
		if ( ! empty( $stats['last_send'] ) && time() - (int) $stats['last_send'] < self::RESEND_SECONDS ) {
			return;
		}
		$ids = array_map( 'intval', (array) ( $stats['sources'] ?? array() ) );
		if ( ! $ids ) {
			// The server was still picking the pages when step 1 answered: ask which ones.
			$res = SibLinks_Api::request( 'GET', '/v1/jobs/' . rawurlencode( $job['job_id'] ), null, 30 );
			if ( is_wp_error( $res ) ) {
				return;
			}
			$st = sanitize_key( (string) ( $res['status'] ?? '' ) );
			if ( 'failed' === $st ) {
				$code = is_string( $res['error']['code'] ?? null ) ? sanitize_key( $res['error']['code'] ) : 'internal_error';
				SibLinks_Jobs::transition(
					$job['id'],
					array(
						'status' => 'failed',
						'error'  => $code,
					)
				);
				return;
			}
			if ( in_array( $st, array( 'queued', 'processing', 'done' ), true ) ) {
				SibLinks_Jobs::transition( $job['id'], array( 'status' => 'queued' ) ); // the next poll reads its state
				return;
			}
			$ids = array_slice( array_values( array_filter( array_map( 'intval', (array) ( $res['sources'] ?? array() ) ) ) ), 0, self::MAX_SOURCES );
			if ( ! $ids ) {
				return; // still picking
			}
			$stats['sources'] = $ids;
			self::set_stats( $job, $stats );
		}
		if ( ! self::claim( $job ) ) {
			return; // another request is sending it
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- set_time_limit() is disabled on some hosts; failing is fine.
		}
		$target = (int) $job['post_id'];
		$items  = array();
		$linked = 0;
		$user   = get_current_user_id();
		wp_set_current_user( 0 ); // only what visitors see is sent
		try {
			foreach ( array_slice( $ids, 0, self::MAX_SOURCES ) as $id ) {
				$post = get_post( $id );
				if ( ! $post || 'publish' !== $post->post_status || ! SibLinks_Admin::supported( $post )
					|| ( '' !== (string) $post->post_password && ! SibLinks_Settings::get( 'include_private' ) ) ) {
					continue;
				}
				self::touch( $job ); // still sending: a slow page must not make the claim look abandoned
				if ( function_exists( 'set_time_limit' ) ) {
					@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- set_time_limit() is disabled on some hosts; failing is fine.
				}
				$html = SibLinks_Content::source_html( $id );
				if ( '' === trim( wp_strip_all_tags( $html ) ) ) {
					continue; // nothing to read
				}
				if ( in_array( $target, SibLinks_Content::existing_link_ids( $html ), true ) ) {
					++$linked; // it links here already (the link index may lag behind)
					continue;
				}
				$items[] = array(
					'id'           => $id,
					'title'        => wp_strip_all_tags( get_the_title( $id ) ),
					'content_html' => $html,
				);
			}
		} finally {
			wp_set_current_user( $user );
		}
		if ( ! $items ) {
			SibLinks_Jobs::transition(
				$job['id'],
				array(
					'status' => 'failed',
					'error'  => $linked ? 'all_linked' : 'no_source_content',
				)
			);
			self::cancel( $job );
			return;
		}
		self::touch( $job );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 150 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- set_time_limit() is disabled on some hosts; failing is fine.
		}
		$res = SibLinks_Api::request( 'POST', '/v1/jobs/' . rawurlencode( $job['job_id'] ) . '/sources', array( 'sources' => $items ), 90 );
		if ( ! is_wp_error( $res ) ) {
			SibLinks_Jobs::transition( $job['id'], array( 'status' => 'queued' ) );
			return;
		}
		$code = $res->get_error_code();
		if ( 'job_not_awaiting' === $code ) {
			// Another request may have sent it a moment ago: the server knows.
			$now = SibLinks_Api::request( 'GET', '/v1/jobs/' . rawurlencode( $job['job_id'] ), null, 30 );
			$st  = is_wp_error( $now ) ? '' : sanitize_key( (string) ( $now['status'] ?? '' ) );
			if ( in_array( $st, array( 'queued', 'processing', 'done' ), true ) ) {
				SibLinks_Jobs::transition( $job['id'], array( 'status' => 'queued' ) );
				return;
			}
			if ( 'failed' === $st ) {
				$fail = is_string( $now['error']['code'] ?? null ) ? sanitize_key( $now['error']['code'] ) : 'expired';
				SibLinks_Jobs::transition(
					$job['id'],
					array(
						'status' => 'failed',
						'error'  => $fail,
					)
				);
				return;
			}
		} elseif ( in_array( $code, self::FINAL_ERRORS, true ) ) {
			SibLinks_Jobs::transition(
				$job['id'],
				array(
					'status' => 'failed',
					'error'  => $code,
				)
			);
			self::cancel( $job );
			return;
		}
		// Temporary (no connection, server busy, still picking): try again on a later poll.
		$stats['last_send']  = time();
		$stats['last_error'] = $res->get_error_message();
		self::unclaim( $job, $stats );
	}

	/**
	 * Step 3: the results, saved as suggestions of the pages that should link (kind 'in').
	 * A page that already has (or dismissed) a suggestion to this page is left as it is.
	 */
	public static function save( array $job, array $items ) {
		$target = (int) $job['post_id'];
		$stats  = self::stats( $job );
		unset( $stats['sources'], $stats['last_send'], $stats['last_error'] );
		$found = 0;
		$added = 0; // new suggestions from this search
		if ( self::linkable( $target ) ) {
			$settled   = self::settled_sources( $target );
			$by_source = array();
			foreach ( array_slice( $items, 0, SibLinks_Jobs::MAX_ITEMS ) as $it ) {
				$src = is_array( $it ) ? (int) ( $it['source_id'] ?? 0 ) : 0;
				if ( $src && $src !== $target && (int) ( $it['target_id'] ?? 0 ) === $target ) {
					$by_source[ $src ][] = $it;
				}
			}
			foreach ( $by_source as $src => $list ) {
				$post = get_post( $src );
				if ( ! $post || 'publish' !== $post->post_status || ! SibLinks_Admin::supported( $post ) ) {
					continue;
				}
				if ( isset( $settled[ $src ] ) ) {
					++$found; // already suggested (or dismissed) on that page: shown, not added twice
					continue;
				}
				$n      = SibLinks_Jobs::save_suggestions( $src, $job['job_id'], $list, 'in', $target );
				$found += $n;
				$added += $n;
			}
		}
		$stats['found'] = $found;
		$stats['added'] = $added;
		self::set_stats( SibLinks_Jobs::job( (int) $job['id'] ) ?: $job, $stats );
	}

	/**
	 * Suggestions to link to $post_id from other pages (from searches, and from those pages' own
	 * checks). A suggestion whose page now links here (link index) is marked done.
	 */
	public static function results( $post_id ) {
		global $wpdb;
		$t = SibLinks_DB::suggestions_table();
		$l = SibLinks_DB::links_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT s.*, (SELECT 1 FROM %i k WHERE k.source_id = s.post_id AND k.target_id = s.target_id LIMIT 1) AS linked FROM %i s WHERE s.target_id = %d ORDER BY FIELD(s.status, 'new', 'done', 'dismissed'), s.score DESC, s.id DESC LIMIT 100", $l, $t, $post_id ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $r ) {
			$src = get_post( (int) $r['post_id'] );
			if ( ! $src || 'publish' !== $src->post_status ) {
				continue; // a page that is no longer public: nothing to show or do
			}
			if ( 'new' === $r['status'] && ! empty( $r['linked'] ) ) {
				SibLinks_Jobs::set_suggestion_status( (int) $r['id'], 'done' );
				$r['status'] = 'done';
			}
			$out[] = $r;
		}
		return $out;
	}

	// ------------------------------------------------------------- AJAX

	private static function check_request() {
		if ( ! check_ajax_referer( 'siblinks_admin', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'This page has been open too long. Reload the page and try again.', 'siblinks' ) ), 403 );
		}
		$post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_ajax_referer() just above.
		if ( ! $post_id || ! get_post( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to edit this page.', 'siblinks' ) ), 403 );
		}
		return $post_id;
	}

	private static function job_json( $job ) {
		$stats  = $job ? self::stats( $job ) : array();
		$status = $job['status'] ?? 'none';
		if ( 'done' === $status && ! isset( $stats['found'] ) && strtotime( $job['updated_at'] . ' UTC' ) > time() - 60 ) {
			$status = 'processing'; // another request marked it done and is still saving the results
		}
		return array(
			'status'  => $status,
			'error'   => ! empty( $job['error'] ) ? self::error_text( $job['error'] ) : '',
			'warning' => in_array( $job['status'] ?? '', array( 'awaiting', 'sending' ), true ) ? (string) ( $stats['last_error'] ?? '' ) : '',
			'started' => ! empty( $job['created_at'] ) ? strtotime( $job['created_at'] . ' UTC' ) : 0,
			'credits' => SibLinks_Admin::credits_text(),
			'now'     => time(),
		);
	}

	public static function ajax_start() {
		$post_id = self::check_request();
		$job     = self::start( $post_id );
		if ( is_wp_error( $job ) ) {
			wp_send_json_error( array( 'message' => $job->get_error_message() ) );
		}
		wp_send_json_success( self::job_json( $job ) );
	}

	public static function ajax_poll() {
		$post_id = self::check_request();
		$job     = SibLinks_Jobs::latest_job( $post_id, 'in' );
		if ( ! $job ) {
			wp_send_json_error( array( 'message' => __( 'No search was found for this page.', 'siblinks' ) ) );
		}
		$job = SibLinks_Jobs::poll( $job );
		if ( ! $job ) {
			wp_send_json_error( array( 'message' => __( 'The search no longer exists. You can search again.', 'siblinks' ) ) );
		}
		wp_send_json_success( self::job_json( $job ) );
	}

	// ------------------------------------------------------------- screen section

	public static function render_section( $post_id ) {
		if ( 'publish' !== get_post_status( $post_id ) ) {
			return;
		}
		$heading = '<h2 id="siblinks-inbound" class="siblinks-panel-head" tabindex="-1">' . esc_html__( 'Pages that could link here', 'siblinks' ) . '</h2>';
		if ( ! self::linkable( $post_id ) ) {
			if ( self::is_excluded( $post_id ) ) {
				echo $heading; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				echo '<p class="siblinks-tab-intro">' . esc_html( SibLinks_Api::error_message( 'excluded' ) ) . '</p>';
			}
			return;
		}
		$can   = self::can_run( $post_id );
		$ready = self::server_ready();
		$job   = SibLinks_Jobs::latest_job( $post_id, 'in' );
		$rows  = self::results( $post_id );
		$busy  = $job && in_array( $job['status'], SibLinks_Jobs::OPEN, true );
		$open  = array_filter( $rows, fn( $r ) => 'new' === $r['status'] );
		$rest  = array_filter( $rows, fn( $r ) => 'new' !== $r['status'] );
		echo $heading; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		?>
		<?php if ( ! $ready ) : ?>
			<p class="siblinks-tab-intro"><?php echo esc_html( SibLinks_Api::error_message( 'server_too_old' ) ); ?></p>
		<?php elseif ( $can ) : ?>
			<p class="siblinks-tab-intro"><?php esc_html_e( 'We will look for existing pages on the site that fit a link to this page, and for the right sentence in each. Every search uses one check.', 'siblinks' ); ?></p>
		<?php elseif ( $rows ) : ?>
			<p class="siblinks-tab-intro"><?php esc_html_e( 'Here are pages that could link to this page. Only editors and admins can start a new search.', 'siblinks' ); ?></p>
		<?php else : ?>
			<p class="siblinks-tab-intro"><?php esc_html_e( 'Only editors and admins can search for pages that could link here.', 'siblinks' ); ?></p>
		<?php endif; ?>
		<div class="siblinks-bar">
			<?php if ( $can && $ready ) : ?>
				<button type="button" class="button" id="siblinks-in-run" data-post="<?php echo (int) $post_id; ?>" <?php disabled( $busy ); ?>><?php echo esc_html( $job ? __( 'Search again', 'siblinks' ) : __( 'Find pages that could link here', 'siblinks' ) ); ?></button>
			<?php endif; ?>
			<span id="siblinks-in-progress" class="siblinks-progress" role="status" aria-live="polite">
				<?php
				if ( $busy ) {
					echo esc_html( in_array( $job['status'], array( 'awaiting', 'sending' ), true ) ? __( 'Reading the chosen pages and sending them…', 'siblinks' ) : __( 'Looking for matching sentences…', 'siblinks' ) );
				} elseif ( $job && 'failed' === $job['status'] ) {
					echo '<span class="siblinks-error">' . esc_html( self::error_text( $job['error'] ) ) . '</span>';
				} elseif ( $job && 'done' === $job['status'] ) {
					$st    = self::stats( $job );
					$added = isset( $st['added'] ) ? (int) $st['added'] : null;
					$when  = SibLinks_Admin::ago( $job['updated_at'] );
					if ( 0 === $added ) {
						/* translators: %s: time since the search, e.g. "5 mins ago". */
						echo esc_html( sprintf( __( 'The last search (%s) found no more pages that could link here. It was counted as one check.', 'siblinks' ), $when ) );
					} elseif ( null !== $added ) {
						/* translators: 1: time since the search, e.g. "5 mins ago", 2: number of pages found. */
						echo esc_html( sprintf( _n( 'Last search %1$s: %2$s page was found that could link here.', 'Last search %1$s: %2$s pages were found that could link here.', $added, 'siblinks' ), $when, number_format_i18n( $added ) ) );
					} else {
						/* translators: %s: time since the search, e.g. "5 mins ago". */
						echo esc_html( sprintf( __( 'Last search %s.', 'siblinks' ), $when ) );
					}
				}
				?>
			</span>
		</div>
		<?php if ( $busy ) : ?>
			<span id="siblinks-in-resume" hidden></span>
		<?php endif; ?>

		<?php if ( $open ) : ?>
			<p class="siblinks-foot-note"><?php esc_html_e( 'Open each page on the list and click "Add link" in the links panel of the editor.', 'siblinks' ); ?></p>
			<table class="widefat siblinks-table siblinks-cardlist siblinks-cardlist-in" id="siblinks-in-open" role="list" aria-label="<?php esc_attr_e( 'Pages that could link here', 'siblinks' ); ?>">
				<tbody role="presentation">
				<?php foreach ( $open as $r ) : ?>
					<?php self::render_row( $r ); ?>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php elseif ( $job && 'done' === $job['status'] ) : ?>
			<p class="siblinks-empty-box siblinks-inbound-empty">
				<?php
				if ( $rest ) {
					esc_html_e( 'All the suggestions were handled.', 'siblinks' );
				} else {
					esc_html_e( 'The search is done and found no sentences that really fit a link to here. When related content is published, search again.', 'siblinks' );
				}
				?>
			</p>
		<?php endif; ?>

		<?php if ( $rest ) : ?>
			<details class="siblinks-history">
				<summary>
					<?php
					/* translators: %s: number of handled suggestions. */
					echo esc_html( sprintf( __( 'Handled suggestions (%s)', 'siblinks' ), number_format_i18n( count( $rest ) ) ) );
					?>
				</summary>
				<table class="widefat siblinks-table siblinks-cardlist siblinks-cardlist-in is-muted" role="list" aria-label="<?php esc_attr_e( 'Handled suggestions', 'siblinks' ); ?>"><tbody role="presentation">
				<?php foreach ( $rest as $r ) : ?>
					<?php self::render_row( $r ); ?>
				<?php endforeach; ?>
				</tbody></table>
			</details>
		<?php endif; ?>
		<?php
	}

	private static function render_row( array $r ) {
		$src                   = (int) $r['post_id'];
		$title                 = SibLinks_Admin::title( $src );
		$can                   = current_user_can( 'edit_post', $src );
		$open                  = SibLinks_Admin::uses_classic( $src ) ? SibLinks_Admin::classic_url( $src ) : SibLinks_Content::edit_url( $src );
		list( $level, $label ) = SibLinks_Admin::strength( $r['strength'] ?? 'mid' );
		?>
		<tr role="listitem" class="siblinks-status-<?php echo esc_attr( $r['status'] ); ?>">
			<td role="presentation" class="siblinks-col-target">
				<span class="siblinks-label"><?php esc_html_e( 'On the page', 'siblinks' ); ?></span>
				<a href="<?php echo esc_url( get_permalink( $src ) ); ?>" target="_blank" rel="noopener" dir="auto"><?php echo esc_html( $title ); ?></a>
			</td>
			<td role="presentation" class="siblinks-col-sentence" dir="auto">
				<?php echo SibLinks_Admin::highlight( $r['sentence'], (string) $r['anchor_hint'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in highlight(). ?>
				<?php if ( ! empty( $r['reason'] ) ) : ?>
					<div class="siblinks-reason siblinks-strength-<?php echo esc_attr( $level ); ?>"><?php echo esc_html( $r['reason'] ); ?></div>
				<?php else : ?>
					<div class="siblinks-strength siblinks-strength-<?php echo esc_attr( $level ); ?>"><?php echo esc_html( $label ); ?></div>
				<?php endif; ?>
			</td>
			<td role="presentation" class="siblinks-col-actions">
				<?php if ( 'new' === $r['status'] && $can ) : ?>
					<a class="button button-primary button-small" href="<?php echo esc_url( $open ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open and add', 'siblinks' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'siblinks' ); ?></span></a>
				<?php elseif ( 'new' === $r['status'] ) : ?>
					<span class="siblinks-muted"><?php esc_html_e( 'You are not allowed to edit this page', 'siblinks' ); ?></span>
				<?php elseif ( 'done' === $r['status'] ) : ?>
					<span class="siblinks-ok"><?php esc_html_e( 'The link was added', 'siblinks' ); ?></span>
				<?php elseif ( 'dismissed' === $r['status'] ) : ?>
					<span class="siblinks-muted"><?php esc_html_e( 'Marked as not relevant', 'siblinks' ); ?></span>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}
}
