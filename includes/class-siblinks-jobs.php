<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Job lifecycle: start (POST /v1/jobs), poll (GET /v1/jobs/{id}), save, ack.
 *
 * The admin page polls while it is open. If the user leaves, a WP-Cron event
 * finishes open jobs in the background.
 */
class SibLinks_Jobs {

	const CRON_HOOK  = 'siblinks_cron_poll';
	const CLEAN_HOOK = 'siblinks_daily_cleanup';
	const MAX_ITEMS  = 50;   // most suggestions stored from one check
	const KEEP_DAYS  = 90;   // old checks kept for history
	// awaiting / sending: a "links to this page" search between its two steps (see SibLinks_Inbound).
	const OPEN        = array( 'queued', 'processing', 'awaiting', 'sending' );
	const MAX_AGE_MIN = 30;

	/** Message of the last transient poll error (connection problems are retried, not fatal). */
	public static $last_error = '';

	/**
	 * The latest check of a page: 'out' (links from this page, the regular check) or 'in' (pages that
	 * could link to this page, 0.12.0).
	 */
	public static function latest_job( $post_id, $kind = 'out' ) {
		global $wpdb;
		$t = SibLinks_DB::jobs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE post_id = %d AND kind = %s ORDER BY id DESC LIMIT 1', $t, $post_id, $kind ), ARRAY_A );
	}

	private static function now() {
		return current_time( 'mysql', true );
	}

	/**
	 * @return array|WP_Error The local job row.
	 */
	public static function start( $post_id ) {
		global $wpdb;
		$post_id = (int) $post_id;
		if ( ! SibLinks_Admin::supported( get_post( $post_id ) ) ) {
			return new WP_Error( 'not_supported', __( 'This content type cannot be checked. The site admin can choose content types in the plugin settings.', 'siblinks' ) );
		}
		if ( ! self::user_can_run( $post_id ) ) {
			return new WP_Error( 'forbidden', __( 'You are not allowed to run a check. The site admin can change this in the plugin settings.', 'siblinks' ) );
		}
		if ( ! self::checkable_status( $post_id ) ) {
			return new WP_Error(
				'not_checkable',
				SibLinks_Settings::get( 'include_private' )
				? __( 'Only published pages, drafts, scheduled pages and private pages can be checked.', 'siblinks' )
				: __( 'Only published pages, drafts and scheduled pages can be checked. Checking private or password-protected pages is turned off in the settings.', 'siblinks' )
			);
		}

		$latest = self::latest_job( $post_id );
		if ( $latest && in_array( $latest['status'], self::OPEN, true )
			&& strtotime( $latest['created_at'] . ' UTC' ) > time() - self::MAX_AGE_MIN * MINUTE_IN_SECONDS ) {
			return $latest; // already running
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- set_time_limit() is disabled on some hosts; failing is fine.
		}

		$limit = (int) SibLinks_Settings::get( 'max_targets' );
		$plan  = SibLinks_Api::plan();
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( ! empty( $plan['max_targets'] ) ) {
			$limit = min( $limit, (int) $plan['max_targets'] );
		}

		$html = SibLinks_Content::visitor_html( $post_id );
		if ( '' === trim( wp_strip_all_tags( $html ) ) ) {
			return new WP_Error( 'no_content', SibLinks_Api::error_message( 'no_content' ) );
		}

		// Only the page limit is ours to choose; all tuning is done on the server.
		$options = array( 'max_links' => (int) SibLinks_Settings::get( 'max_links' ) );

		// The page's own language on a multilingual site, else the site's.
		$lang    = SibLinks_Content::language_code( $post_id );
		$payload = array(
			'lang'    => '' !== $lang ? $lang : strtolower( substr( get_locale(), 0, 2 ) ),
			'source'  => array(
				'id'                => $post_id,
				'title'             => wp_strip_all_tags( get_the_title( $post_id ) ),
				'content_html'      => $html,
				'content_hash'      => 'sha256:' . hash( 'sha256', $html ),
				'existing_link_ids' => SibLinks_Content::existing_link_ids( $html ),
			),
			'targets' => SibLinks_Content::targets( $post_id, $limit ),
			'options' => $options,
		);

		$res = SibLinks_Api::request( 'POST', '/v1/jobs', $payload, 90 );
		if ( is_wp_error( $res ) ) {
			if ( 'insufficient_credits' === $res->get_error_code() ) {
				SibLinks_Api::remember_credits( 0 );
			}
			return $res;
		}
		if ( array_key_exists( 'credits_remaining', $res ) ) {
			SibLinks_Api::remember_credits( $res['credits_remaining'] );
		}

		$job_id = sanitize_text_field( (string) ( $res['job_id'] ?? '' ) );
		$status = sanitize_key( (string) ( $res['status'] ?? 'queued' ) );
		if ( '' === $job_id || ! in_array( $status, array( 'queued', 'processing' ), true ) ) {
			return new WP_Error( 'bad_response', SibLinks_Api::error_message( 'internal_error' ) );
		}
		// Two starts at once (double click, two tabs) get the same job from the server: one row only.
		$t = SibLinks_DB::jobs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$row = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE job_id = %s AND kind = 'out' AND status IN ('queued','processing') LIMIT 1", $t, $job_id ) );
		if ( ! $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
			$wpdb->insert(
				$t,
				array(
					'post_id'    => $post_id,
					'kind'       => 'out',
					'job_id'     => $job_id,
					'status'     => $status,
					'created_at' => self::now(),
					'updated_at' => self::now(),
				)
			);
		}
		self::schedule();
		return self::latest_job( $post_id );
	}

	/** One local job row by its row id. */
	public static function job( $id ) {
		global $wpdb;
		$t = SibLinks_DB::jobs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $t, $id ), ARRAY_A );
	}

	/**
	 * Change a job row only while it is still open. Several pollers (the open screen, the editor
	 * panels, WP-Cron, the dashboard) may handle the same job at once: only the first one wins.
	 *
	 * @param int   $id     Local row id.
	 * @param array $fields Column => value (strings, or null).
	 * @return bool True when this call changed the row.
	 */
	public static function transition( $id, array $fields ) {
		global $wpdb;
		$t                    = SibLinks_DB::jobs_table();
		$fields['updated_at'] = self::now();
		$set                  = array();
		$vals                 = array( $t );
		foreach ( $fields as $col => $val ) {
			$vals[] = preg_replace( '/[^a-z_]/', '', $col ); // internal column names only, passed as %i
			if ( null === $val ) {
				$set[] = '%i = NULL';
			} else {
				$set[]  = '%i = %s';
				$vals[] = (string) $val;
			}
		}
		$vals[] = (int) $id;
		// The SET list holds only placeholders (%i column, %s value); every value goes through prepare().
		$sql = 'UPDATE %i SET ' . implode( ', ', $set ) . " WHERE id = %d AND status IN ('queued','processing','awaiting','sending')";
		$n   = $wpdb->query( $wpdb->prepare( $sql, $vals ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery -- the SET list holds placeholders only (see above). the SQL fragment holds only placeholders and integers; every value goes through prepare(). the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		return 1 === (int) $n;
	}

	/**
	 * Ask the server about one job and store the outcome.
	 *
	 * @return array The updated local job row.
	 */
	public static function poll( array $job ) {
		if ( ! in_array( $job['status'], self::OPEN, true ) ) {
			return $job;
		}
		$kind = 'in' === ( $job['kind'] ?? 'out' ) ? 'in' : 'out';

		$age = time() - strtotime( $job['created_at'] . ' UTC' );
		// A check still running on the server after MAX_AGE_MIN keeps being asked (it may finish and
		// be charged: then its results are saved). Given up only when the server says it failed or
		// does not know it, or after a grace period with no usable answer.
		$too_old = $age > self::MAX_AGE_MIN * MINUTE_IN_SECONDS;
		$give_up = $age > ( self::MAX_AGE_MIN + 15 ) * MINUTE_IN_SECONDS;
		if ( $too_old && in_array( $job['status'], array( 'awaiting', 'sending' ), true ) ) {
			// The server stops waiting for the pages long before this (not charged).
			self::transition(
				$job['id'],
				array(
					'status' => 'failed',
					'error'  => 'expired',
				)
			);
			return self::latest_job( $job['post_id'], $kind );
		}
		if ( 'awaiting' === $job['status'] ) {
			// A "links to this page" search whose pages were not sent yet: send them (one request at a time).
			SibLinks_Inbound::send_sources( $job );
			return self::latest_job( $job['post_id'], $kind );
		}
		if ( 'sending' === $job['status'] ) {
			SibLinks_Inbound::release_stale( $job ); // another request is sending; free a claim left by one that died
			return self::latest_job( $job['post_id'], $kind );
		}

		self::$last_error = '';
		$res              = SibLinks_Api::request( 'GET', '/v1/jobs/' . rawurlencode( $job['job_id'] ), null, 30 );
		if ( is_wp_error( $res ) ) {
			self::$last_error = $res->get_error_message();
			if ( 'job_not_found' === $res->get_error_code() ) {
				// Another poller may have finished and acknowledged it a moment ago: then this changes nothing.
				self::transition(
					$job['id'],
					array(
						'status' => 'failed',
						'error'  => 'job_not_found',
					)
				);
			} elseif ( 'license_inactive' === $res->get_error_code() ) {
				// The site was paused (or its account disabled) after the check was sent: it will
				// not finish, and the server does not count it.
				self::transition(
					$job['id'],
					array(
						'status' => 'failed',
						'error'  => 'site_inactive',
					)
				);
			} elseif ( $give_up ) {
				self::transition(
					$job['id'],
					array(
						'status' => 'failed',
						'error'  => 'timeout',
					)
				);
			}
			return self::latest_job( $job['post_id'], $kind ); // transient errors: try again later
		}

		$status = sanitize_key( $res['status'] ?? '' );
		if ( 'done' === $status ) {
			$stats = wp_json_encode(
				array_filter(
					array(
						'quality_checked' => ! empty( $res['summary']['quality_checked'] ),
						// Tuning data arrives only if the service operator enabled it for this site.
						'debug'           => $res['debug'] ?? null,
					),
					fn( $v ) => null !== $v
				)
			);
			// Claim the job first; only the poller that claimed it saves and acknowledges.
			if ( self::transition(
				$job['id'],
				array(
					'status' => 'done',
					'stats'  => $stats,
				)
			) ) {
				if ( 'in' === $kind ) {
					SibLinks_Inbound::save( $job, (array) ( $res['suggestions'] ?? array() ) );
				} else {
					self::save_suggestions( (int) $job['post_id'], $job['job_id'], (array) ( $res['suggestions'] ?? array() ) );
					// Other screens report "processing" until this is set (see public_status()).
					global $wpdb;
					$done          = (array) json_decode( (string) $stats, true );
					$done['saved'] = 1;
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
					$wpdb->update( SibLinks_DB::jobs_table(), array( 'stats' => wp_json_encode( $done ) ), array( 'id' => (int) $job['id'] ) );
				}
				SibLinks_Api::request( 'POST', '/v1/jobs/' . rawurlencode( $job['job_id'] ) . '/ack', array(), 20 );
			}
		} elseif ( 'failed' === $status ) {
			$code = is_string( $res['error']['code'] ?? null ) ? sanitize_key( $res['error']['code'] ) : 'internal_error';
			self::transition(
				$job['id'],
				array(
					'status' => 'failed',
					'error'  => substr( $code, 0, 64 ),
				)
			);
		} elseif ( in_array( $status, array( 'queued', 'processing' ), true ) ) {
			if ( $status !== $job['status'] ) {
				self::transition( $job['id'], array( 'status' => $status ) );
			}
			// Still running on the server: keep asking (the server always ends a check itself).
		} elseif ( $give_up ) {
			self::transition(
				$job['id'],
				array(
					'status' => 'failed',
					'error'  => 'timeout',
				)
			);
		}
		return self::latest_job( $job['post_id'], $kind );
	}

	/**
	 * The status to show. A poller that lost the race to finish a check sees "done" while the
	 * winner is still saving the suggestions: it is reported as "processing" for up to a minute.
	 */
	public static function public_status( $job ) {
		$status = $job['status'] ?? 'none';
		if ( 'done' === $status && 'in' !== ( $job['kind'] ?? 'out' ) ) {
			$stats = json_decode( (string) ( $job['stats'] ?? '' ), true );
			if ( is_array( $stats ) && ! isset( $stats['saved'] ) && strtotime( $job['updated_at'] . ' UTC' ) > time() - 60 ) {
				return 'processing';
			}
		}
		return $status;
	}

	/**
	 * Replace the open suggestions of a post that came from the same kind of check. Suggestions the
	 * user already marked as done or not relevant are not offered again.
	 *
	 * @param string $kind   'out' (the page's own check) or 'in' (a "links to this page" check of $target).
	 * @param int    $target For 'in': only that target's open suggestions are replaced.
	 * @return int Suggestions saved.
	 */
	public static function save_suggestions( $post_id, $job_id, array $items, $kind = 'out', $target = 0 ) {
		global $wpdb;
		$t = SibLinks_DB::suggestions_table();

		$where = array(
			'post_id' => $post_id,
			'status'  => 'new',
			'kind'    => $kind,
		);
		if ( $target ) {
			$where['target_id'] = (int) $target;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$wpdb->delete( $t, $where );
		$saved = 0;

		$handled = array();
		$busy    = array(); // sentences that already wait with an open suggestion (from the other kind of check)
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT target_id, sentence_hash, status FROM %i WHERE post_id = %d', $t, $post_id ), ARRAY_A );
		foreach ( $rows as $r ) {
			$handled[ $r['target_id'] . '|' . $r['sentence_hash'] ] = true;
			if ( 'new' === $r['status'] ) {
				$busy[ $r['sentence_hash'] ] = true;
			}
		}

		$excluded = array_flip( SibLinks_Settings::id_list( 'excluded_ids' ) );
		$rank     = array(
			'high' => 3,
			'mid'  => 2,
			'low'  => 1,
		); // stored in "score" for ordering
		$items    = array_slice( $items, 0, self::MAX_ITEMS ); // never trust the server's list size
		foreach ( $items as $it ) {
			if ( ! is_array( $it ) ) {
				continue;
			}
			$tid      = (int) ( $it['target_id'] ?? 0 );
			$sentence = is_string( $it['sentence'] ?? null ) ? trim( $it['sentence'] ) : '';
			if ( ! $tid || $tid === (int) $post_id || '' === $sentence || ! self::valid_target( $tid, $excluded ) ) {
				continue;
			}
			$hash = sha1( $sentence );
			if ( isset( $handled[ $tid . '|' . $hash ] ) || isset( $busy[ $hash ] ) ) {
				continue; // one open suggestion per sentence: two links in one sentence would collide
			}
			$strength = in_array( $it['strength'] ?? '', array( 'high', 'mid', 'low' ), true ) ? $it['strength'] : 'mid';
			$reason   = isset( $it['reason'] ) && is_string( $it['reason'] ) ? mb_substr( sanitize_text_field( $it['reason'] ), 0, 120 ) : null;
			$hint     = isset( $it['anchor_hint'] ) && is_string( $it['anchor_hint'] ) ? $it['anchor_hint'] : null;
			if ( null !== $hint && ( '' === $hint || false === strpos( $sentence, $hint ) ) ) {
				$hint = null; // only keep hints that really appear in the sentence
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
			$wpdb->insert(
				$t,
				array(
					'post_id'         => $post_id,
					'job_id'          => $job_id,
					'target_id'       => $tid,
					'sentence'        => mb_substr( $sentence, 0, 1000 ),
					'sentence_hash'   => $hash,
					'paragraph_index' => (int) ( $it['paragraph_index'] ?? 0 ),
					'anchor_hint'     => $hint ? mb_substr( $hint, 0, 255 ) : null,
					'score'           => $rank[ $strength ],
					'strength'        => $strength,
					'reason'          => $reason,
					'status'          => 'new',
					'kind'            => 'in' === $kind ? 'in' : 'out',
					'created_at'      => self::now(),
				)
			);
			$handled[ $tid . '|' . $hash ] = true;
			$busy[ $hash ]                 = true;
			++$saved;
		}
		return $saved;
	}

	/**
	 * A suggested target must still be a page we would send as a target: published, of a chosen
	 * content type, not excluded, and without a password (unless private content is allowed).
	 *
	 * @param int   $target   Post ID.
	 * @param array $excluded Excluded IDs as keys.
	 */
	public static function valid_target( $target, array $excluded = array() ) {
		$post = get_post( $target );
		if ( ! $post || 'publish' !== $post->post_status || isset( $excluded[ (int) $target ] ) || ! SibLinks_Admin::supported( $post ) ) {
			return false;
		}
		return '' === (string) $post->post_password || (bool) SibLinks_Settings::get( 'include_private' );
	}

	/**
	 * Statuses a page can be checked in. Drafts are included (the best time to add links);
	 * private and password-protected pages only when the site owner allows it.
	 */
	public static function checkable_status( $post_id ) {
		$statuses = array( 'publish', 'draft', 'pending', 'future' );
		$private  = (bool) SibLinks_Settings::get( 'include_private' );
		if ( $private ) {
			$statuses[] = 'private';
		}
		if ( ! in_array( get_post_status( $post_id ), $statuses, true ) ) {
			return false;
		}
		return $private || ( ! post_password_required( $post_id ) && '' === (string) get_post_field( 'post_password', $post_id ) );
	}

	/** Starting a check sends content out and uses a credit: allowed roles are set by the admin. */
	public static function user_can_run( $post_id ) {
		$cap     = (string) SibLinks_Settings::get( 'run_cap' );
		$allowed = current_user_can( $cap ? $cap : 'publish_posts' ) && current_user_can( 'edit_post', $post_id );
		return (bool) apply_filters( 'siblinks_user_can_run_check', $allowed, (int) $post_id, get_current_user_id() );
	}

	// ------------------------------------------------------------- housekeeping

	public static function on_deleted_post( $post_id ) {
		global $wpdb;
		$post_id = (int) $post_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$wpdb->delete( SibLinks_DB::jobs_table(), array( 'post_id' => $post_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$wpdb->delete( SibLinks_DB::suggestions_table(), array( 'post_id' => $post_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$wpdb->delete( SibLinks_DB::suggestions_table(), array( 'target_id' => $post_id ) );
	}

	public static function schedule_cleanup() {
		if ( ! wp_next_scheduled( self::CLEAN_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEAN_HOOK );
		}
	}

	/** Keep the latest check of every page; drop older checks after KEEP_DAYS, and rows of deleted posts. */
	public static function cleanup() {
		global $wpdb;
		$jt     = SibLinks_DB::jobs_table();
		$st     = SibLinks_DB::suggestions_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS );
		$lt     = SibLinks_DB::links_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s AND id NOT IN (SELECT id FROM (SELECT MAX(id) AS id FROM %i GROUP BY post_id, kind) keep)', $jt, $cutoff, $jt ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE post_id NOT IN (SELECT ID FROM %i)', $jt, $wpdb->posts ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE post_id NOT IN (SELECT ID FROM %i) OR target_id NOT IN (SELECT ID FROM %i)', $st, $wpdb->posts, $wpdb->posts ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source_id NOT IN (SELECT ID FROM %i) OR target_id NOT IN (SELECT ID FROM %i)', $lt, $wpdb->posts, $wpdb->posts ) );
	}

	private static function squash( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		return preg_replace( '/\s+/u', '', $text );
	}

	/**
	 * Compare open suggestions with the page as it is now.
	 * A suggestion whose target is now linked from the page is marked done automatically.
	 *
	 * @return array{auto_done:int, stale:array<int,bool>}
	 */
	public static function reconcile( $post_id ) {
		$open = self::suggestions( $post_id, 'new' );
		$out  = array(
			'auto_done' => 0,
			'stale'     => array(),
		);
		if ( ! $open ) {
			return $out;
		}
		$html = SibLinks_Content::visitor_html( $post_id ); // the sentences came from the visitor's view
		if ( '' === trim( wp_strip_all_tags( $html ) ) ) {
			return $out; // cannot tell; leave everything as is
		}
		$linked = array_flip( SibLinks_Content::existing_link_ids( $html ) );
		$text   = self::squash( $html );
		foreach ( $open as $row ) {
			if ( isset( $linked[ (int) $row['target_id'] ] ) ) {
				self::set_suggestion_status( (int) $row['id'], 'done' );
				++$out['auto_done'];
			} elseif ( false === strpos( $text, self::squash( $row['sentence'] ) ) ) {
				$out['stale'][ (int) $row['id'] ] = true;
			}
		}
		return $out;
	}

	public static function suggestions( $post_id, $status = null ) {
		global $wpdb;
		$t = SibLinks_DB::suggestions_table();
		if ( $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE post_id = %d AND status = %s ORDER BY paragraph_index ASC, score DESC', $t, $post_id, $status ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE post_id = %d ORDER BY FIELD(status, 'new', 'done', 'dismissed'), paragraph_index ASC", $t, $post_id ), ARRAY_A );
		}
		// An open suggestion whose target is no longer a page we would link to (unpublished,
		// excluded, protected) is not shown: its title or address must not reach other users.
		$excluded = array_flip( SibLinks_Settings::id_list( 'excluded_ids' ) );
		return array_values( array_filter( (array) $rows, fn( $r ) => 'new' !== $r['status'] || self::valid_target( (int) $r['target_id'], $excluded ) ) );
	}

	/**
	 * Open suggestions of many posts in one query.
	 *
	 * @param int[] $post_ids Post IDs.
	 * @return array<int,int> post ID => count (posts without open suggestions are left out).
	 */
	public static function count_new_many( array $post_ids ) {
		global $wpdb;
		$post_ids = array_values( array_filter( array_map( 'intval', $post_ids ) ) );
		if ( ! $post_ids ) {
			return array();
		}
		$t  = SibLinks_DB::suggestions_table();
		$in = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		// Only suggestions to published pages (the lists also hide excluded and protected targets).
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT s.post_id, COUNT(*) AS n FROM %i s INNER JOIN %i p ON p.ID = s.target_id AND p.post_status = 'publish' WHERE s.status = 'new' AND s.post_id IN ($in) GROUP BY s.post_id", array_merge( array( $t, $wpdb->posts ), $post_ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- $in is a list of %d placeholders the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r['post_id'] ] = (int) $r['n'];
		}
		return $out;
	}

	public static function count_new( $post_id ) {
		return count( self::suggestions( $post_id, 'new' ) ); // the same rows the lists show
	}

	public static function set_suggestion_status( $id, $status ) {
		global $wpdb;
		if ( ! in_array( $status, array( 'new', 'done', 'dismissed' ), true ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		return false !== $wpdb->update(
			SibLinks_DB::suggestions_table(),
			array(
				'status'  => $status,
				'done_at' => 'done' === $status ? self::now() : null,
			),
			array( 'id' => (int) $id )
		);
	}

	public static function suggestion( $id ) {
		global $wpdb;
		$t = SibLinks_DB::suggestions_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $t, $id ), ARRAY_A );
	}

	// ------------------------------------------------------------- cron fallback

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::CLEAN_HOOK );
	}

	public static function cron_poll() {
		global $wpdb;
		$t = SibLinks_DB::jobs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status IN ('queued','processing','awaiting','sending') ORDER BY id ASC LIMIT 20", $t ) );
		$open = 0;
		foreach ( $ids as $id ) {
			// Read the row again right before polling: another request may have finished it meanwhile.
			$job = self::job( (int) $id );
			if ( ! $job || ! in_array( $job['status'], self::OPEN, true ) ) {
				continue;
			}
			$row = self::poll( $job );
			if ( $row && in_array( $row['status'], self::OPEN, true ) ) {
				++$open;
			}
		}
		if ( $open > 0 ) {
			self::schedule();
		}
	}
}
