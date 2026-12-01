<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "To approve": every open suggestion of the site on one screen, one card at a time (0.21.0).
 *
 * The screen only reads and orders what the site already has. Every action goes through code
 * that exists: "Add link" and "Undo" (SibLinks_Apply), "Not relevant" and "Choose other words"
 * (SibLinks_Admin). Nothing is sent to the SibLinks service and no check is used.
 *
 * The order is worked out here from the site's own data (a preferred page, a page no page links
 * to, a page to strengthen by Search Console, a main page, then the strength of the match), and
 * the browser gets words only: no score ever leaves the server.
 */
class SibLinks_Queue {

	const PAGE = 'siblinks-queue';
	const MAX  = 2000; // suggestions ranked for one screen (the newest, on a site with more)
	const PER  = 20;  // cards sent to the browser at a time

	const FILTERS  = array( 'all', 'strong', 'orphan', 'growth' );
	const STATUSES = "'publish','draft','pending','future','private'"; // pages that can still get a link

	public static function init() {
		add_action( 'wp_ajax_siblinks_queue_list', array( __CLASS__, 'ajax_list' ) );
	}

	public static function url() {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	/** Authors see the suggestions of their own pages; editors and admins see all of them. */
	private static function author() {
		return current_user_can( 'edit_others_posts' ) ? 0 : get_current_user_id();
	}

	/**
	 * FROM … WHERE of the open suggestions this user may handle, and its arguments. The number on
	 * the menu and the screen both read through it, so they agree.
	 */
	private static function scope( array &$args ) {
		global $wpdb;
		$types = array_values( array_filter( array_map( 'strval', (array) SibLinks_Settings::get( 'post_types' ) ) ) );
		if ( ! $types ) {
			$types = array( 'post' );
		}
		$in   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$args = array_merge( array( SibLinks_DB::suggestions_table(), $wpdb->posts, $wpdb->posts ), $types, $types );
		$sql  = 'FROM %i s INNER JOIN %i p ON p.ID = s.post_id INNER JOIN %i t ON t.ID = s.target_id'
			. " WHERE s.status = 'new' AND s.post_id <> s.target_id AND t.post_status = 'publish'"
			. " AND p.post_type IN ($in) AND t.post_type IN ($in)";
		// Pages that can still get a link. A user who may not edit published pages (a contributor)
		// handles drafts only.
		$sql .= current_user_can( 'edit_published_posts' ) ? ' AND p.post_status IN (' . self::STATUSES . ')' : " AND p.post_status IN ('draft','pending')";
		if ( ! SibLinks_Settings::get( 'include_private' ) ) {
			$sql .= " AND t.post_password = ''";
		}
		// Pages the site owner took out of the suggestions are never a target.
		$excluded = array_filter( array_map( 'intval', SibLinks_Settings::id_list( 'excluded_ids' ) ) );
		if ( $excluded ) {
			$sql .= ' AND s.target_id NOT IN (' . implode( ',', $excluded ) . ')';
		}
		if ( self::author() ) {
			$sql   .= ' AND p.post_author = %d';
			$args[] = self::author();
		}
		return $sql;
	}

	/** How many suggestions wait for this user (the number on the menu). */
	public static function count() {
		global $wpdb;
		static $memo = null;
		if ( null === $memo ) {
			$args  = array();
			$scope = self::scope( $args );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $scope holds placeholders, integers and fixed text only. The plugin's own table; the rows change with every click, so they are not cached.
			$memo = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$scope}", $args ) );
		}
		return $memo;
	}

	/**
	 * The open suggestions, most worth handling first.
	 *
	 * @return array<int,array{row:array,why:string[]}>
	 */
	private static function ranked() {
		global $wpdb;
		$args   = array();
		$scope  = self::scope( $args );
		$args[] = self::MAX;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $scope holds placeholders, integers and fixed text only. The plugin's own table; the rows change with every click, so they are not cached.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT s.id, s.post_id, s.target_id, s.strength, s.score {$scope} ORDER BY s.id DESC LIMIT %d", $args ), ARRAY_A );
		if ( ! $rows ) {
			return array();
		}
		$ids = array();
		foreach ( $rows as $row ) {
			$ids[ (int) $row['post_id'] ]   = true;
			$ids[ (int) $row['target_id'] ] = true;
		}
		_prime_post_caches( array_keys( $ids ), false, true );

		$targets  = array_values( array_unique( array_map( fn( $r ) => (int) $r['target_id'], $rows ) ) );
		$counts   = SibLinks_Graph::counts( $targets );
		$priority = array_flip( SibLinks_Settings::id_list( 'priority_ids' ) );
		$main     = array_flip( SibLinks_Graph::cornerstone_ids( 200 ) );
		$growth   = array();
		if ( SibLinks_GSC::can_view() ) { // Search Console data is shown to editors and admins only
			foreach ( SibLinks_GSC::growth() as $g ) {
				$growth[ (int) $g['id'] ] = true;
			}
		}
		$indexed = ! empty( SibLinks_Site::index_progress()['done'] ); // "no page links to it" is known only after the first scan
		$level   = array(
			'high' => 3,
			'mid'  => 2,
			'low'  => 1,
		);
		$out     = array();
		foreach ( $rows as $row ) {
			$post_id = (int) $row['post_id'];
			$target  = (int) $row['target_id'];
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				continue;
			}
			$why = array();
			if ( isset( $priority[ $target ] ) ) {
				$why[] = 'priority';
			}
			if ( $indexed && isset( $counts[ $target ] ) && 0 === (int) $counts[ $target ]['in'] ) {
				$why[] = 'orphan';
			}
			if ( isset( $growth[ $target ] ) ) {
				$why[] = 'growth';
			}
			if ( isset( $main[ $target ] ) ) {
				$why[] = 'main';
			}
			$out[] = array(
				'row'  => $row,
				'why'  => $why,
				'rank' => array(
					(int) in_array( 'priority', $why, true ),
					(int) in_array( 'orphan', $why, true ),
					(int) in_array( 'growth', $why, true ),
					(int) in_array( 'main', $why, true ),
					$level[ $row['strength'] ?? 'mid' ] ?? 2,
					(float) $row['score'],
					(int) $row['id'],
				),
			);
		}
		usort( $out, fn( $a, $b ) => $b['rank'] <=> $a['rank'] );
		return $out;
	}

	private static function in_filter( array $entry, $filter ) {
		switch ( $filter ) {
			case 'strong':
				return 'high' === ( $entry['row']['strength'] ?? '' );
			case 'orphan':
				return in_array( 'orphan', $entry['why'], true );
			case 'growth':
				return in_array( 'growth', $entry['why'], true );
			default:
				return true;
		}
	}

	private static function why_labels() {
		return array(
			'priority' => __( 'A preferred page', 'siblinks' ),
			'orphan'   => __( 'No page links to it', 'siblinks' ),
			'growth'   => __( 'Google already shows it, in positions 4 to 20', 'siblinks' ),
			'main'     => __( 'A main page of the site', 'siblinks' ),
		);
	}

	/** What the browser gets for one suggestion: words and addresses only. */
	private static function item( array $entry ) {
		$row = SibLinks_Jobs::suggestion( (int) $entry['row']['id'] ); // the whole row, only for the cards that are sent
		if ( ! $row || 'new' !== $row['status'] ) {
			return null;
		}
		$post_id                     = (int) $row['post_id'];
		$target                      = (int) $row['target_id'];
		$url                         = (string) get_permalink( $target );
		$labels                      = self::why_labels();
		$code                        = SibLinks_Apply::can_apply( $row );
		$context                     = SibLinks_Apply::context( $row );
		$profile                     = SibLinks_Profile::get( $target );
		list( $level, $level_label ) = SibLinks_Admin::strength( $row['strength'] ?? 'mid' );
		$plain                       = fn( $text ) => html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		return array(
			'id'          => (int) $row['id'],
			'postId'      => $post_id,
			'postTitle'   => $plain( SibLinks_Admin::title( $post_id ) ),
			'postUrl'     => SibLinks_Admin::page_url( $post_id ),
			'viewUrl'     => (string) get_permalink( $post_id ),
			'editUrl'     => (string) SibLinks_Content::edit_url( $post_id ),
			'sentence'    => (string) $row['sentence'],
			'hint'        => (string) $row['anchor_hint'],
			'before'      => $context['before'],
			'after'       => $context['after'],
			'targetTitle' => $plain( SibLinks_Admin::title( $target ) ),
			'targetUrl'   => $url,
			'targetPath'  => rawurldecode( wp_make_link_relative( $url ) ),
			'targetLead'  => SibLinks_Profile::first_sentences( $profile['lead'] ?? '', 160 ),
			'level'       => $level,
			'levelLabel'  => $level_label,
			'reason'      => (string) ( $row['reason'] ?? '' ),
			'why'         => array_values( array_map( fn( $w ) => $labels[ $w ], $entry['why'] ) ),
			'filters'     => array_values( array_filter( self::FILTERS, fn( $f ) => self::in_filter( $entry, $f ) ) ),
			'revisions'   => wp_revisions_enabled( get_post( $post_id ) ),
			'canApply'    => '' === $code,
			'noApply'     => '' === $code ? '' : SibLinks_Apply::message( $code ),
		);
	}

	public static function ajax_list() {
		if ( ! check_ajax_referer( 'siblinks_admin', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'This page has been open too long. Save your changes, reload the page and try again.', 'siblinks' ) ), 403 );
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to see this screen.', 'siblinks' ) ), 403 );
		}
		$filter = sanitize_key( wp_unslash( $_POST['filter'] ?? 'all' ) );
		$filter = in_array( $filter, self::FILTERS, true ) ? $filter : 'all';
		// Suggestions the browser already holds or skipped: ids only.
		$skip = isset( $_POST['skip'] ) && is_string( $_POST['skip'] ) ? array_slice( wp_parse_id_list( wp_unslash( $_POST['skip'] ) ), 0, 2 * self::MAX ) : array();
		$skip = array_flip( $skip );
		$only = isset( $_POST['only'] ) && is_scalar( $_POST['only'] ) ? absint( wp_unslash( $_POST['only'] ) ) : 0;

		$all    = self::ranked();
		$counts = array_fill_keys( self::FILTERS, 0 );
		$items  = array();
		$left   = 0;
		foreach ( $all as $entry ) {
			foreach ( self::FILTERS as $f ) {
				if ( self::in_filter( $entry, $f ) ) {
					++$counts[ $f ];
				}
			}
			$id = (int) $entry['row']['id'];
			if ( $only ) {
				if ( $id === $only ) {
					$items[] = self::item( $entry );
				}
				continue;
			}
			if ( ! self::in_filter( $entry, $filter ) ) {
				continue;
			}
			++$left;
			if ( ! isset( $skip[ $id ] ) && count( $items ) < self::PER ) {
				$items[] = self::item( $entry );
			}
		}
		wp_send_json_success(
			array(
				'items'  => array_values( array_filter( $items ) ),
				'left'   => $left,
				'counts' => $counts,
			)
		);
	}

	// ------------------------------------------------------------- the screen

	/** Texts and addresses for assets/queue.js. */
	public static function script_data() {
		return array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'siblinks_admin' ),
			'dashUrl' => add_query_arg( 'tab', 'unchecked', SibLinks_Admin::page_url() ),
			'i18n'    => array(
				'loading'     => __( 'Loading…', 'siblinks' ),
				'onPage'      => __( 'On the page:', 'siblinks' ),
				'leadsTo'     => __( 'The link will lead to', 'siblinks' ),
				'add'         => __( 'Add link', 'siblinks' ),
				'adding'      => __( 'Adding the link…', 'siblinks' ),
				'removing'    => __( 'Removing the link…', 'siblinks' ),
				'skip'        => __( 'Skip', 'siblinks' ),
				'words'       => __( 'Choose other words', 'siblinks' ),
				'editor'      => __( 'Open in the editor', 'siblinks' ),
				'copy'        => __( 'Copy link', 'siblinks' ),
				'copied'      => __( 'Copied', 'siblinks' ),
				'copyFailed'  => __( 'Copying failed. The link:', 'siblinks' ),
				'dismiss'     => __( 'Not relevant', 'siblinks' ),
				'dismissed'   => __( 'Marked as not relevant.', 'siblinks' ),
				'undo'        => __( 'Undo', 'siblinks' ),
				'view'        => __( 'View the page', 'siblinks' ),
				'newTab'      => __( '(opens in a new tab)', 'siblinks' ),
				'safe'        => __( 'Before the change the current version of the page is saved, and you can undo.', 'siblinks' ),
				'safeNoRev'   => __( 'You can undo right after the change. Revisions are turned off on this site, so no earlier version of the page is kept.', 'siblinks' ),
				/* translators: %d: number of suggestions that still wait. */
				'left'        => __( 'Waiting: %d', 'siblinks' ),
				'noNext'      => __( 'This is the last one.', 'siblinks' ),
				'to'          => __( 'To:', 'siblinks' ),
				'empty'       => __( 'No suggestions are waiting.', 'siblinks' ),
				'allSeen'     => __( 'You went through all the suggestions.', 'siblinks' ),
				'emptyFilter' => __( 'No suggestions of this kind are waiting.', 'siblinks' ),
				/* translators: %d: number of links added on this screen. */
				'addedNow'    => __( 'Links added now: %d.', 'siblinks' ),
				/* translators: %d: number of suggestions the user skipped. */
				'skipped'     => __( 'Suggestions you skipped: %d.', 'siblinks' ),
				'showSkipped' => __( 'Show the skipped suggestions', 'siblinks' ),
				'showAll'     => __( 'Show all the suggestions', 'siblinks' ),
				'more'        => __( 'Check more pages', 'siblinks' ),
				'failed'      => __( 'The action failed. Try again.', 'siblinks' ),
				'expired'     => __( 'This page has been open too long. Save your changes, reload the page and try again.', 'siblinks' ),
				'badResponse' => __( 'Unexpected answer from the site. Reload the page and try again.', 'siblinks' ),
				'netError'    => __( 'No connection to the site. Check your internet connection and try again.', 'siblinks' ),
				'retry'       => __( 'Try again', 'siblinks' ),
				'pickHelp'    => __( 'Click the first word and the last word of the link text.', 'siblinks' ),
				'pickLast'    => __( 'Now click the last word.', 'siblinks' ),
				'anchorIs'    => __( 'Link text:', 'siblinks' ),
				'save'        => __( 'Save', 'siblinks' ),
				'cancel'      => __( 'Cancel', 'siblinks' ),
			),
		);
	}

	public static function render() {
		echo '<div class="wrap siblinks-wrap siblinks-queue">';
		if ( ! current_user_can( 'edit_posts' ) ) {
			echo '<h1>' . esc_html__( 'To approve', 'siblinks' ) . '</h1><p>' . esc_html__( 'You are not allowed to see this screen.', 'siblinks' ) . '</p></div>';
			return;
		}
		$filters = array(
			'all'    => __( 'All', 'siblinks' ),
			'strong' => __( 'Strong matches', 'siblinks' ),
			'orphan' => __( 'To pages with no links', 'siblinks' ),
			'growth' => __( 'To pages to strengthen by Google', 'siblinks' ),
		);
		if ( ! ( SibLinks_GSC::can_view() && SibLinks_GSC::data() ) ) {
			unset( $filters['growth'] ); // no Search Console data on this site, or not for this user
		}
		?>
		<div class="siblinks-q-head">
			<div>
				<h1 class="siblinks-q-title"><?php esc_html_e( 'To approve', 'siblinks' ); ?></h1>
				<p class="siblinks-q-sub"><?php esc_html_e( 'The open suggestions of the whole site, the most useful first. Every link is added only after you approve it.', 'siblinks' ); ?></p>
			</div>
			<?php if ( SibLinks_Admin::credits_text() ) : ?>
				<span class="siblinks-credits<?php echo SibLinks_Admin::credits_low() ? ' is-low' : ''; ?>" id="siblinks-q-credits"><?php echo esc_html( SibLinks_Admin::credits_text() ); ?></span>
			<?php endif; ?>
		</div>

		<noscript><div class="notice notice-warning inline"><p><?php esc_html_e( 'This screen needs JavaScript. You can handle the suggestions from the links dashboard.', 'siblinks' ); ?> <a href="<?php echo esc_url( SibLinks_Admin::page_url() ); ?>"><?php esc_html_e( 'Links dashboard', 'siblinks' ); ?></a></p></div></noscript>

		<div class="siblinks-q-bar">
			<div class="siblinks-q-filters" role="group" aria-label="<?php esc_attr_e( 'Which suggestions to show', 'siblinks' ); ?>">
				<?php foreach ( $filters as $key => $label ) : ?>
					<button type="button" class="siblinks-q-filter<?php echo 'all' === $key ? ' is-on' : ''; ?>" data-filter="<?php echo esc_attr( $key ); ?>" aria-pressed="<?php echo 'all' === $key ? 'true' : 'false'; ?>"><?php echo esc_html( $label ); ?> <span class="siblinks-q-n" data-count="<?php echo esc_attr( $key ); ?>"></span></button>
				<?php endforeach; ?>
			</div>
			<span class="siblinks-q-left" id="siblinks-q-left"></span>
		</div>
		<div class="siblinks-q-progress" aria-hidden="true"><span id="siblinks-q-progress"></span></div>

		<div class="siblinks-q-toast" id="siblinks-q-toast" role="status" aria-live="polite" hidden></div>

		<div class="siblinks-q-cols">
			<section class="siblinks-q-card" id="siblinks-q-card" tabindex="0" aria-label="<?php esc_attr_e( 'The suggestion to approve', 'siblinks' ); ?>">
				<p class="siblinks-q-loading"><?php esc_html_e( 'Loading…', 'siblinks' ); ?></p>
			</section>
			<aside class="siblinks-q-side">
				<section class="siblinks-q-box" id="siblinks-q-next-box" hidden>
					<h2><?php esc_html_e( 'Next in line', 'siblinks' ); ?></h2>
					<ol class="siblinks-q-next" id="siblinks-q-next"></ol>
				</section>
				<section class="siblinks-q-box siblinks-q-keys">
					<h2><?php esc_html_e( 'Keyboard shortcuts', 'siblinks' ); ?></h2>
					<p class="siblinks-q-keys-note"><?php esc_html_e( 'They work while the suggestion is selected.', 'siblinks' ); ?></p>
					<dl>
						<dt><kbd><?php echo esc_html_x( 'Enter', 'the Enter key', 'siblinks' ); ?></kbd></dt><dd><?php esc_html_e( 'Add link', 'siblinks' ); ?></dd>
						<dt><kbd><?php echo esc_html_x( 'Space', 'the space key', 'siblinks' ); ?></kbd></dt><dd><?php esc_html_e( 'Skip', 'siblinks' ); ?></dd>
						<dt><kbd><?php echo esc_html_x( 'Delete', 'the Delete key', 'siblinks' ); ?></kbd></dt><dd><?php esc_html_e( 'Not relevant', 'siblinks' ); ?></dd>
						<dt><kbd><?php echo esc_html_x( 'Ctrl+Z', 'keyboard shortcut', 'siblinks' ); ?></kbd></dt><dd><?php esc_html_e( 'Undo the last action', 'siblinks' ); ?></dd>
					</dl>
				</section>
			</aside>
		</div>
		</div>
		<?php
	}
}
