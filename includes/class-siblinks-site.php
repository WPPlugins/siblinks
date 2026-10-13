<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site-wide data for the dashboard:
 * - a link index (which page links to which, from page content; menus and footers are not content),
 *   built in small batches in the background and kept current when pages are saved;
 * - a queue for checking many pages at once.
 */
class SibLinks_Site {

	const TICK_HOOK = 'siblinks_site_tick';
	const SOON_HOOK = 'siblinks_site_soon';     // one-off tick while there is background work
	const LOCK      = 'siblinks_queue_lock';    // option row used as a mutex for the bulk queue
	const LOCK_TTL  = 300;                 // seconds before a lock left by a dead request is taken over
	const MAX_RETRY = 20;                  // ticks in a row with a temporary error before a bulk run stops

	/** @var string Token of the queue lock this request holds ('' = none). */
	private static $lock_token = '';
	const STATE                = 'siblinks_index_state';   // array( last_id, done )
	const DIRTY                = 'siblinks_index_dirty';   // post IDs to re-index
	const QUEUE                = 'siblinks_bulk_queue';    // array( ids, user, total, started, error )
	const PROFILE_STATE        = 'siblinks_profile_state'; // array( key, last_id, done ): one-off pass for page profiles
	const PARALLEL             = 2;                   // checks running at once during a bulk run
	const BATCH                = 15;                  // pages indexed per tick

	public static function init() {
		add_action( self::TICK_HOOK, array( __CLASS__, 'tick' ) );
		add_action( self::SOON_HOOK, array( __CLASS__, 'tick' ) );
		add_action( 'save_post', array( __CLASS__, 'on_save' ), 20, 2 );
		add_action( 'post_updated', array( __CLASS__, 'on_target_change' ), 20, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_target_delete' ) );
		add_action( 'permalink_structure_changed', array( __CLASS__, 'on_permalinks' ) );
		add_action( 'deleted_post', array( __CLASS__, 'on_delete' ) );
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
		add_action( 'update_option_' . SibLinks_Settings::OPTION, array( __CLASS__, 'on_settings' ), 10, 2 );
	}

	/** Content types changed: the link index has to be built again. */
	public static function on_settings( $old, $new ) {
		if ( ( $old['post_types'] ?? null ) !== ( $new['post_types'] ?? null ) ) {
			self::reindex();
		}
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::TICK_HOOK ) ) {
			wp_schedule_event( time() + 60, 'hourly', self::TICK_HOOK );
		}
	}

	/** While pages wait in the bulk queue or the link index is incomplete, run again in about 90 seconds. */
	public static function schedule_soon() {
		if ( wp_next_scheduled( self::SOON_HOOK ) ) {
			return;
		}
		$state = (array) get_option( self::STATE, array() );
		$work  = (bool) self::queue()['ids'] || empty( $state['done'] ) || (bool) get_option( self::DIRTY, array() )		|| self::profiles_pending() || SibLinks_Health::has_pending() || SibLinks_Graph::pending();
		if ( $work ) {
			wp_schedule_single_event( time() + 90, self::SOON_HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::TICK_HOOK );
		wp_clear_scheduled_hook( self::SOON_HOOK );
	}

	public static function types() {
		return (array) SibLinks_Settings::get( 'post_types' );
	}

	// ------------------------------------------------------------- link index

	public static function on_save( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! in_array( $post->post_type, self::types(), true ) ) {
			return;
		}
		$dirty   = (array) get_option( self::DIRTY, array() );
		$dirty[] = (int) $post_id;
		update_option( self::DIRTY, array_values( array_unique( array_slice( $dirty, -500 ) ) ), false );
		self::schedule_soon();
	}

	/**
	 * A page was published, unpublished or got a new address: the pages that link to it are
	 * checked again (their link health depends on it).
	 */
	public static function on_target_change( $post_id, $after, $before ) {
		if ( ! $after || ! $before || ( $after->post_status === $before->post_status && $after->post_name === $before->post_name ) ) {
			return;
		}
		self::recheck_sources( (int) $post_id );
	}

	/** Put the pages that link to $post_id on the list to index again. */
	private static function recheck_sources( $post_id ) {
		global $wpdb;
		$t = SibLinks_DB::links_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$sources = $wpdb->get_col( $wpdb->prepare( 'SELECT source_id FROM %i WHERE target_id = %d AND source_id <> %d LIMIT 200', $t, $post_id, $post_id ) );
		if ( ! $sources ) {
			return;
		}
		$dirty = array_merge( (array) get_option( self::DIRTY, array() ), array_map( 'intval', $sources ) );
		update_option( self::DIRTY, array_values( array_unique( array_slice( $dirty, -500 ) ) ), false );
		self::schedule_soon();
	}

	/** A page is deleted for good: the pages that link to it are read again (now a broken link). */
	public static function on_target_delete( $post_id ) {
		self::recheck_sources( (int) $post_id );
	}

	/** New address structure: every link may now go through a redirect. Scan again. */
	public static function on_permalinks() {
		SibLinks_Health::clear_cache();
		self::reindex();
	}

	public static function on_delete( $post_id ) {
		global $wpdb;
		$t = SibLinks_DB::links_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source_id = %d OR target_id = %d', $t, $post_id, $post_id ) );
		SibLinks_Graph::changed();
	}

	/** Re-read one page and store the internal links it contains. */
	public static function index_post( $post_id ) {
		global $wpdb;
		$t = SibLinks_DB::links_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$wpdb->delete( $t, array( 'source_id' => (int) $post_id ) );
		SibLinks_Graph::changed();
		if ( 'publish' !== get_post_status( $post_id ) ) {
			SibLinks_Profile::forget( $post_id );
			SibLinks_Health::forget( $post_id );
			return;
		}
		// Rendered locally (never over HTTP, so indexing stays fast), plus the raw content as a fallback.
		// Rendered as a visitor: this also runs when an admin opens the dashboard, and text that only
		// logged-in users or members see must not reach the profile (it is sent with every check).
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		try {
			$rendered = SibLinks_Content::local_html( $post_id );
			// The links in it that need fixing, judged as a visitor too (a draft is a dead link for them).
			try {
				if ( '' !== trim( wp_strip_all_tags( $rendered ) ) ) {
					SibLinks_Health::scan( $post_id, $rendered );
				} else {
					SibLinks_Health::forget( $post_id ); // nothing rendered here: cannot tell
				}
			} catch ( \Throwable $e ) {
				SibLinks_Health::forget( $post_id ); // a link check problem must never stop the link index
			}
		} finally {
			wp_set_current_user( $user );
		}
		SibLinks_Profile::save( $post_id, $rendered ); // same render: what the page is about, for target summaries
		$html = $rendered . "\n" . (string) get_post_field( 'post_content', $post_id );
		foreach ( array_unique( SibLinks_Content::existing_link_ids( $html ) ) as $target ) {
			if ( (int) $target !== (int) $post_id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
				$wpdb->replace(
					$t,
					array(
						'source_id' => (int) $post_id,
						'target_id' => (int) $target,
					)
				);
			}
		}
	}

	public static function total_pages() {
		$n = 0;
		foreach ( self::types() as $type ) {
			$n += (int) ( wp_count_posts( $type )->publish ?? 0 );
		}
		return $n;
	}

	/** @return array{done:bool, indexed:int, total:int} */
	public static function index_progress() {
		$state = (array) get_option( self::STATE, array() );
		$total = self::total_pages();
		if ( ! empty( $state['done'] ) ) {
			return array(
				'done'    => true,
				'indexed' => $total,
				'total'   => $total,
			);
		}
		$last = (int) ( $state['last_id'] ?? 0 );
		global $wpdb;
		$types   = self::types();
		$in      = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$indexed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in) AND ID <= %d", array_merge( $types, array( $last ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- $in, $where, $not and $like hold placeholders or integers only. the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		return array(
			'done'    => false,
			'indexed' => min( $indexed, $total ),
			'total'   => $total,
		);
	}

	/** Index the next few pages (first the ones that changed). */
	/**
	 * @param int  $limit    Pages to render at most.
	 * @param bool $profiles Also run the one-off profile pass (cron only: not on every dashboard poll).
	 */
	public static function index_batch( $limit = self::BATCH, $profiles = true ) {
		$dirty = (array) get_option( self::DIRTY, array() );
		if ( $dirty ) {
			$now = array_splice( $dirty, 0, $limit );
			update_option( self::DIRTY, $dirty, false );
			foreach ( $now as $id ) {
				self::index_post( (int) $id );
			}
			$limit -= count( $now );
		}
		$state = (array) get_option( self::STATE, array() );
		if ( $limit <= 0 ) {
			return;
		}
		global $wpdb;
		$types = self::types();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		if ( ! $state ) {
			self::pass_not_needed(); // first index on this site: it renders every page
		}
		if ( empty( $state['done'] ) ) {
			$last = (int) ( $state['last_id'] ?? 0 );
			$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in) AND ID > %d ORDER BY ID ASC LIMIT %d", array_merge( $types, array( $last, $limit ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- $in, $where, $not and $like hold placeholders or integers only. the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
			foreach ( $ids as $id ) {
				self::index_post( (int) $id );
				$last = (int) $id;
			}
			update_option(
				self::STATE,
				array(
					'last_id' => $last,
					'done'    => count( $ids ) < $limit,
				),
				false
			);
			$limit -= count( $ids );
			if ( $limit <= 0 ) {
				return;
			}
		}
		if ( $profiles ) {
			self::profile_batch( $limit );
		}
	}

	/**
	 * Everything a page render stores besides links: its profile (0.10.0) and its link check (0.11.0).
	 * When this changes, every page is rendered once more by the pass below.
	 */
	const PASS_KEY = SibLinks_Profile::META . '+' . SibLinks_Health::META;

	/**
	 * One render of every published page, for sites indexed by an older version (their link index
	 * is complete, so nothing else would render the pages again). Separate from the link index
	 * state, so the dashboard keeps showing its lists meanwhile.
	 */
	private static function profile_batch( $limit ) {
		$state = (array) get_option( self::PROFILE_STATE, array() );
		if ( ( $state['key'] ?? '' ) !== self::PASS_KEY ) {
			$state = array(
				'key'     => self::PASS_KEY,
				'last_id' => 0,
				'done'    => false,
			);
		}
		if ( ! empty( $state['done'] ) ) {
			return;
		}
		global $wpdb;
		$types = self::types();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$last  = (int) $state['last_id'];
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in) AND ID > %d ORDER BY ID ASC LIMIT %d", array_merge( $types, array( $last, $limit ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- $in, $where, $not and $like hold placeholders or integers only. the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		foreach ( $ids as $id ) {
			self::index_post( (int) $id );
			$last = (int) $id;
		}
		update_option(
			self::PROFILE_STATE,
			array(
				'key'     => self::PASS_KEY,
				'last_id' => $last,
				'done'    => count( $ids ) < $limit,
			),
			false
		);
	}

	/** A full link index renders every page anyway: the pass is not needed then. */
	private static function pass_not_needed() {
		update_option(
			self::PROFILE_STATE,
			array(
				'key'     => self::PASS_KEY,
				'last_id' => 0,
				'done'    => true,
			),
			false
		);
	}

	private static function profiles_pending() {
		$state = (array) get_option( self::PROFILE_STATE, array() );
		return ( $state['key'] ?? '' ) !== self::PASS_KEY || empty( $state['done'] );
	}

	/** Start the index over (e.g. after the content types changed). */
	public static function reindex() {
		update_option(
			self::STATE,
			array(
				'last_id' => 0,
				'done'    => false,
			),
			false
		);
		self::pass_not_needed();
		self::schedule_soon();
	}

	/**
	 * Published pages that no other page links to from its content.
	 * The front page and excluded pages are left out.
	 */
	public static function orphans( $limit = 100, $offset = 0, $search = '' ) {
		global $wpdb;
		$types   = self::types();
		$in      = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$exclude = array_filter( array_merge( SibLinks_Settings::id_list( 'excluded_ids' ), array( (int) get_option( 'page_on_front' ) ) ) );
		$not     = $exclude ? ' AND p.ID NOT IN (' . implode( ',', array_map( 'intval', $exclude ) ) . ')' : '';
		$l       = SibLinks_DB::links_table();
		$args    = $types;
		$like    = '';
		if ( '' !== $search ) {
			$like   = ' AND p.post_title LIKE %s';
			$args[] = '%' . $wpdb->esc_like( $search ) . '%';
		}
		$args[] = $l;
		// $in: %s placeholders; $not: integers only; $like: a placeholder.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery -- $in, $where, $not and $like hold placeholders or integers only. the SQL fragment holds only placeholders and integers; every value goes through prepare(). the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$where = "FROM {$wpdb->posts} p
			WHERE p.post_status = 'publish' AND p.post_type IN ($in) {$not}{$like}
			AND NOT EXISTS (SELECT 1 FROM %i l WHERE l.target_id = p.ID AND l.source_id <> p.ID)";
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$where}", $args ) );
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID {$where} ORDER BY p.post_date DESC LIMIT %d OFFSET %d", array_merge( $args, array( (int) $limit, (int) $offset ) ) ) );
		// phpcs:enable
		return array(
			'count' => $count,
			'ids'   => array_map( 'intval', $ids ),
		);
	}

	/** Published pages whose content links to no other page or post of the site (from the link index). */
	public static function dead_ends( $limit = 50 ) {
		global $wpdb;
		$types = self::types();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$l     = SibLinks_DB::links_table();
		$args  = array_merge( $types, array( $l ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery -- $in, $where, $not and $like hold placeholders or integers only. the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$where = "FROM {$wpdb->posts} p WHERE p.post_status = 'publish' AND p.post_type IN ($in)
				AND NOT EXISTS (SELECT 1 FROM %i l WHERE l.source_id = p.ID AND l.target_id <> p.ID)";
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$where}", $args ) );
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID {$where} ORDER BY p.post_date DESC LIMIT %d", array_merge( $args, array( (int) $limit ) ) ) );
		// phpcs:enable
		return array(
			'count' => $count,
			'ids'   => array_map( 'intval', $ids ),
		);
	}

	/** Published pages that were never checked. */
	public static function unchecked( $limit = 100, $offset = 0, $search = '', $author = 0 ) {
		global $wpdb;
		$types = self::types();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$j     = SibLinks_DB::jobs_table();
		$args  = $types;
		$like  = '';
		if ( '' !== $search ) {
			$like   = ' AND p.post_title LIKE %s';
			$args[] = '%' . $wpdb->esc_like( $search ) . '%';
		}
		if ( $author ) {
			$like  .= ' AND p.post_author = %d';
			$args[] = (int) $author;
		}
		$args[] = $j;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery -- $in, $where, $not and $like hold placeholders or integers only. the SQL fragment holds only placeholders and integers; every value goes through prepare(). the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$where = "FROM {$wpdb->posts} p WHERE p.post_status = 'publish' AND p.post_type IN ($in){$like}
				AND NOT EXISTS (SELECT 1 FROM %i j WHERE j.post_id = p.ID AND j.kind = 'out')";
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$where}", $args ) );
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID {$where} ORDER BY p.post_date DESC LIMIT %d OFFSET %d", array_merge( $args, array( (int) $limit, (int) $offset ) ) ) );
		// phpcs:enable
		return array(
			'count' => $count,
			'ids'   => array_map( 'intval', $ids ),
		);
	}

	public static function links_added( $days = 30 ) {
		global $wpdb;
		$t = SibLinks_DB::suggestions_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'done' AND done_at >= %s", $t, gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
	}

	public static function open_suggestions() {
		global $wpdb;
		$t = SibLinks_DB::suggestions_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i s INNER JOIN %i p ON p.ID = s.target_id AND p.post_status = 'publish' WHERE s.status = 'new'", $t, $wpdb->posts ) );
	}

	// ------------------------------------------------------------- bulk checks

	private static function empty_queue() {
		return array(
			'ids'     => array(),
			'user'    => 0,
			'total'   => 0,
			'started' => 0,
			'error'   => '',
			'skipped' => 0,  // pages that could not be checked (recorded, not silent)
			'waiting' => 0,  // ticks in a row that hit a temporary server problem
			'run'     => '', // id of the current run, so a stopped run is not refilled
		);
	}

	/** The bulk queue, read fresh from the database (another request may have changed it). */
	public static function queue() {
		wp_cache_delete( self::QUEUE, 'options' );
		$q = get_option( self::QUEUE, array() );
		return wp_parse_args( is_array( $q ) ? $q : array(), self::empty_queue() );
	}

	private static function save_queue( array $q ) {
		update_option( self::QUEUE, $q, false );
	}

	/**
	 * Atomic lock: INSERT IGNORE on the options table succeeds for one request only.
	 * (add_option() is not atomic: it checks, then inserts with ON DUPLICATE KEY UPDATE.)
	 * A lock older than LOCK_TTL, left by a request that died, is taken over.
	 */
	private static function lock() {
		global $wpdb;
		$now   = time();
		$token = $now . '|' . wp_generate_password( 12, false );
		$got   = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK, $token ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- an atomic lock row needs a single query; no WordPress API does this.
		if ( 1 !== (int) $got ) {
			$got = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, '|', 1) AS UNSIGNED) < %d", $token, self::LOCK, $now - self::LOCK_TTL ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- an atomic lock row needs a single query; no WordPress API does this.
		}
		if ( 1 !== (int) $got ) {
			return false;
		}
		self::$lock_token = $token;
		return true;
	}

	/** Release the lock only if it is still ours (after a takeover it belongs to another request). */
	private static function unlock() {
		global $wpdb;
		if ( '' === self::$lock_token ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK, self::$lock_token ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- an atomic lock row needs a single query; no WordPress API does this.
		self::$lock_token = '';
	}

	/**
	 * Queue pages the current user may check.
	 *
	 * @return int|WP_Error How many were queued, or why nothing was.
	 */
	public static function enqueue( array $ids ) {
		$q = self::queue();
		if ( $q['ids'] && (int) $q['user'] !== get_current_user_id() ) {
			return new WP_Error( 'queue_busy', __( 'Another user is checking several pages right now. You can add pages after their checks finish.', 'siblinks' ) );
		}
		$ok = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id && SibLinks_Admin::supported( get_post( $id ) ) && SibLinks_Jobs::user_can_run( $id ) && SibLinks_Jobs::checkable_status( $id ) ) {
				$ok[] = $id;
			}
		}
		if ( ! $ok ) {
			return 0;
		}
		$q = self::queue(); // fresh copy right before writing
		if ( ! $q['ids'] ) { // nothing was waiting: a new run
			$q        = self::empty_queue();
			$q['run'] = wp_generate_password( 12, false );
		}
		$before       = count( $q['ids'] );
		$q['ids']     = array_values( array_unique( array_merge( $q['ids'], $ok ) ) );
		$q['user']    = get_current_user_id();
		$q['total']   = (int) $q['total'] + count( $q['ids'] ) - $before;
		$q['error']   = '';
		$q['waiting'] = 0;
		self::save_queue( $q );
		self::schedule_soon();
		return count( $q['ids'] ) - $before;
	}

	public static function cancel() {
		$q        = self::queue();
		$q['ids'] = array();
		$q['run'] = '';
		self::save_queue( $q );
	}

	private static function open_jobs() {
		global $wpdb;
		$t = SibLinks_DB::jobs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status IN ('queued','processing','awaiting','sending')", $t ) );
	}

	/** Errors that stop the whole run: the same would happen for every page. */
	const FATAL = array( 'insufficient_credits', 'not_configured', 'invalid_signature', 'license_inactive', 'insecure_base', 'site_inactive' );

	/** Errors about one page only: the page is skipped and counted. */
	const PAGE_ERRORS = array( 'forbidden', 'not_checkable', 'not_supported', 'no_content', 'encode_failed', 'targets_exceed_plan', 'payload_too_large', 'invalid_payload' );

	/** Stop a run with a message, keeping the counters. */
	/**
	 * Stop the run. The reason is kept as a code and put in words when it is shown, in the
	 * language of whoever looks (the run itself may stop in a cron request).
	 *
	 * @param string $code user_gone, user_not_allowed, server_gone, or an error code of the service.
	 */
	private static function stop_run( $code ) {
		$q          = self::queue();
		$q['ids']   = array();
		$q['run']   = '';
		$q['error'] = (string) $code;
		self::save_queue( $q );
	}

	/** Why a run stopped, in words (a queue saved by 0.16 may still hold a sentence: shown as is). */
	private static function stop_text( $code ) {
		$own = array(
			'user_gone'        => __( 'The user who started them no longer exists on the site. You can start them again.', 'siblinks' ),
			'user_not_allowed' => __( 'The user who started them is no longer allowed to run checks. You can start them again.', 'siblinks' ),
			'server_gone'      => __( 'The server has not been available for a long time. You can start the checks again later.', 'siblinks' ),
		);
		if ( isset( $own[ $code ] ) ) {
			return $own[ $code ];
		}
		return preg_match( '/^[a-z0-9_]+$/', $code ) ? SibLinks_Api::error_message( $code ) : $code;
	}

	/**
	 * Start queued checks as the user who queued them: at most PARALLEL new ones per call, and never
	 * more than PARALLEL open at once. Temporary server problems leave the page in the queue for the
	 * next tick. Only one request works on the queue at a time.
	 */
	public static function run_queue() {
		if ( ! self::queue()['ids'] || ! self::lock() ) {
			return;
		}
		$prev = get_current_user_id();
		try {
			$q = self::queue();
			if ( $q['ids'] && '' === $q['run'] ) { // a queue saved by plugin 0.7.0 has no run id yet
				$q['run'] = wp_generate_password( 12, false );
				self::save_queue( $q );
			}
			$owner = get_userdata( (int) $q['user'] );
			if ( ! $owner ) {
				self::stop_run( 'user_gone' );
				return;
			}
			wp_set_current_user( $owner->ID );
			if ( ! self::can_bulk() ) {
				self::stop_run( 'user_not_allowed' );
				return;
			}

			$started = 0;
			while ( $started < self::PARALLEL && self::open_jobs() < self::PARALLEL ) {
				$q = self::queue();
				if ( ! $q['ids'] ) {
					break;
				}
				$run = $q['run'];
				$id  = (int) array_shift( $q['ids'] );
				self::save_queue( $q ); // taken off the queue before the slow call

				$res  = SibLinks_Jobs::start( $id );
				$q    = self::queue();
				$code = is_wp_error( $res ) ? $res->get_error_code() : '';

				if ( '' === $code ) {
					$q['started'] = (int) $q['started'] + 1;
					$q['waiting'] = 0;
					++$started;
					self::save_queue( $q );
				} elseif ( in_array( $code, self::FATAL, true ) ) {
					self::stop_run( (string) $res->get_error_code() );
					break;
				} elseif ( in_array( $code, self::PAGE_ERRORS, true ) ) {
					$q['skipped'] = (int) $q['skipped'] + 1;
					self::save_queue( $q );
				} else {
					// Temporary (no connection, server busy or down...): back to the front, try on a later tick.
					if ( $run === $q['run'] && '' !== $run ) {
						array_unshift( $q['ids'], $id );
						$q['ids']     = array_values( array_unique( $q['ids'] ) );
						$q['waiting'] = (int) $q['waiting'] + 1;
						self::save_queue( $q );
						if ( $q['waiting'] >= self::MAX_RETRY ) {
							self::stop_run( 'server_gone' );
						}
					}
					break;
				}
			}
		} finally {
			wp_set_current_user( $prev );
			self::unlock();
		}
	}

	/** Same rule as the dashboard: the allowed role, and at least authors (contributors never run bulk checks). */
	public static function can_bulk() {
		$cap = (string) SibLinks_Settings::get( 'run_cap' );
		return current_user_can( $cap ? $cap : 'publish_posts' ) && current_user_can( 'publish_posts' );
	}

	/** @return array{active:bool, done:int, total:int, error:string, skipped:int, waiting:bool} */
	public static function bulk_progress() {
		$q      = self::queue();
		$open   = self::open_jobs();
		$active = (bool) $q['ids'] || ( $q['total'] && $open > 0 );
		return array(
			'active'  => $active,
			'done'    => max( 0, (int) $q['started'] - $open ),
			'total'   => (int) $q['total'],
			'error'   => '' !== (string) $q['error'] ? self::stop_text( (string) $q['error'] ) : '',
			'skipped' => (int) $q['skipped'],
			'waiting' => (bool) $q['ids'] && (int) $q['waiting'] > 0,
		);
	}

	/** One unit of background work: poll running checks, start queued ones, index some pages. */
	/** @param bool $profiles false from the dashboard (see index_batch()). Cron passes no arguments. */
	public static function tick( $profiles = true ) {
		SibLinks_Jobs::cron_poll();
		self::run_queue();
		self::index_batch( self::BATCH, (bool) $profiles );
		if ( $profiles ) {
			SibLinks_Health::verify_batch(); // requests to this site: from cron, not on every dashboard poll
			SibLinks_Graph::maybe_compute(); // strength of the pages (0.19.0): from cron too, and last
		}
		self::schedule_soon();
	}
}
