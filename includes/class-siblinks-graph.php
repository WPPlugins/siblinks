<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What the link index says about each page (0.19.0), all computed on this site:
 * - how many pages link to it, and to how many pages it links (content links only);
 * - how strong it is in the site's own link graph (an internal PageRank), shown in words only;
 * - the cornerstone pages marked in Yoast SEO or Rank Math, preferred as targets.
 * Plus the "Internal links" column in the lists of pages and posts.
 */
class SibLinks_Graph {

	const STRENGTH   = 'siblinks_strength';       // option: array( at, n, k, ids, ranks ) or array( at, n, big )
	const DIRTY      = 'siblinks_strength_dirty'; // option: '1' after the link index changed
	const TRYING     = 'siblinks_strength_try';   // option: time a computation started (cleared when it ends)
	const MIN_AGE    = 300;                       // seconds between two computations
	const CRASH_WAIT = 6 * HOUR_IN_SECONDS;       // a computation that never ended is not tried again before this
	const MAX_NODES  = 50000;                     // larger sites get no strength (memory and time)
	const MAX_EDGES  = 400000;
	const CHUNK      = 20000;                     // links read per query
	const DAMPING    = 0.85;
	const ROUNDS     = 40;
	const HIGH       = 0.2;                       // rank among all the pages: the first fifth is strong
	const MID        = 0.6;                       // up to here: medium; the rest, and pages nobody links to: weak

	/** Yoast SEO marks a cornerstone page with '1' ('true' in old versions); Rank Math a pillar page with 'on'. */
	const YOAST_KEY = '_yoast_wpseo_is_cornerstone';
	const RANK_KEY  = 'rank_math_pillar_content';

	public static function init() {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'current_screen', array( __CLASS__, 'list_columns' ) );
	}

	// ------------------------------------------------------------- counts

	/**
	 * How many published pages link to each page, and to how many published pages each one links.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int, array{in:int, out:int}>
	 */
	public static function counts( array $ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$out = array();
		foreach ( $ids as $id ) {
			$out[ $id ] = array(
				'in'  => 0,
				'out' => 0,
			);
		}
		if ( ! $ids ) {
			return $out;
		}
		$l  = SibLinks_DB::links_table();
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in is a list of %d placeholders; the plugin's own table, read fresh (it changes with every save).
		$to   = $wpdb->get_results( $wpdb->prepare( "SELECT l.target_id AS id, COUNT(*) AS n FROM %i l INNER JOIN %i s ON s.ID = l.source_id AND s.post_status = 'publish' WHERE l.source_id <> l.target_id AND l.target_id IN ($in) GROUP BY l.target_id", array_merge( array( $l, $wpdb->posts ), $ids ) ), ARRAY_A );
		$from = $wpdb->get_results( $wpdb->prepare( "SELECT l.source_id AS id, COUNT(*) AS n FROM %i l INNER JOIN %i t ON t.ID = l.target_id AND t.post_status = 'publish' WHERE l.source_id <> l.target_id AND l.source_id IN ($in) GROUP BY l.source_id", array_merge( array( $l, $wpdb->posts ), $ids ) ), ARRAY_A );
		// phpcs:enable
		foreach ( (array) $to as $r ) {
			$out[ (int) $r['id'] ]['in'] = (int) $r['n'];
		}
		foreach ( (array) $from as $r ) {
			$out[ (int) $r['id'] ]['out'] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * Published pages of the chosen types with their counts, for the "All pages" list and its file.
	 *
	 * @param string $search  Part of the title ('' = all).
	 * @param int    $author  Only this author's pages (0 = everyone's).
	 * @param string $orderby in, out, strength or title.
	 * @param string $order   asc or desc.
	 * @param int    $limit   Rows (0 = all, up to 20000).
	 * @param int    $offset  Rows to skip.
	 * @return array{count:int, rows:array<int, array{id:int, in:int, out:int}>}
	 */
	public static function pages( $search = '', $author = 0, $orderby = 'strength', $order = 'desc', $limit = 20, $offset = 0 ) {
		global $wpdb;
		$types = SibLinks_Site::types();
		if ( ! $types ) {
			return array(
				'count' => 0,
				'rows'  => array(),
			);
		}
		$l    = SibLinks_DB::links_table();
		$in   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$args = array_merge( array( $wpdb->posts, $l, $wpdb->posts, $l, $wpdb->posts ), $types ); // in the order of the placeholders below
		$more = '';
		if ( '' !== $search ) {
			$more  .= ' AND p.post_title LIKE %s';
			$args[] = '%' . $wpdb->esc_like( $search ) . '%';
		}
		if ( $author ) {
			$more  .= ' AND p.post_author = %d';
			$args[] = (int) $author;
		}
		$dir  = 'asc' === $order ? 'ASC' : 'DESC';
		$sort = array(
			'in'    => "n_in {$dir}, p.post_date DESC",
			'out'   => "n_out {$dir}, p.post_date DESC",
			'title' => "p.post_title {$dir}",
		);
		$by   = $sort[ $orderby ] ?? 'p.post_date DESC';
		$from = "FROM %i p
			LEFT JOIN (SELECT l.target_id AS id, COUNT(*) AS n FROM %i l INNER JOIN %i s ON s.ID = l.source_id AND s.post_status = 'publish' WHERE l.source_id <> l.target_id GROUP BY l.target_id) i ON i.id = p.ID
			LEFT JOIN (SELECT l.source_id AS id, COUNT(*) AS n FROM %i l INNER JOIN %i t ON t.ID = l.target_id AND t.post_status = 'publish' WHERE l.source_id <> l.target_id GROUP BY l.source_id) o ON o.id = p.ID
			WHERE p.post_status = 'publish' AND p.post_type IN ($in){$more}";
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $in and $more hold placeholders only, $by is one of a fixed list; every value goes through prepare(). The plugin's own table, read fresh.
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i p WHERE p.post_status = 'publish' AND p.post_type IN ($in){$more}", array_merge( array( $wpdb->posts ), array_slice( $args, 5 ) ) ) );
		if ( 'strength' === $orderby ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID AS id, COALESCE(i.n, 0) AS n_in, COALESCE(o.n, 0) AS n_out {$from} ORDER BY p.post_date DESC LIMIT %d", array_merge( $args, array( self::MAX_NODES ) ) ), ARRAY_A );
		} elseif ( $limit > 0 ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID AS id, COALESCE(i.n, 0) AS n_in, COALESCE(o.n, 0) AS n_out {$from} ORDER BY {$by} LIMIT %d OFFSET %d", array_merge( $args, array( (int) $limit, (int) $offset ) ) ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID AS id, COALESCE(i.n, 0) AS n_in, COALESCE(o.n, 0) AS n_out {$from} ORDER BY {$by} LIMIT 20000", $args ), ARRAY_A );
		}
		// phpcs:enable
		$rows = array_map(
			fn( $r ) => array(
				'id'  => (int) $r['id'],
				'in'  => (int) $r['n_in'],
				'out' => (int) $r['n_out'],
			),
			(array) $rows
		);
		if ( 'strength' === $orderby ) {
			$ranks = self::ranks();
			$none  = PHP_INT_MAX; // not computed (a new page): after the others
			usort(
				$rows,
				function ( $a, $b ) use ( $ranks, $dir, $none ) {
					$x = $ranks[ $a['id'] ] ?? $none;
					$y = $ranks[ $b['id'] ] ?? $none;
					if ( $x === $y ) {
						return $b['in'] <=> $a['in'];
					}
					return 'DESC' === $dir ? $x <=> $y : $y <=> $x; // strongest first = the lowest rank first
				}
			);
			if ( $limit > 0 ) {
				$rows = array_slice( $rows, (int) $offset, (int) $limit );
			}
		}
		return array(
			'count' => $count,
			'rows'  => $rows,
		);
	}

	// ------------------------------------------------------------- strength

	/** The link index changed: compute the strength again (in the background, not more than every few minutes). */
	public static function changed() {
		wp_cache_delete( self::DIRTY, 'options' ); // another request may have just cleared it
		if ( '1' !== get_option( self::DIRTY ) ) {
			update_option( self::DIRTY, '1', false );
		}
	}

	/** Is there a computation to do (for the background schedule)? */
	public static function pending() {
		if ( self::crashed() ) {
			return false;
		}
		return ! self::data() || '1' === get_option( self::DIRTY );
	}

	/** A computation started less than CRASH_WAIT ago and never finished (out of memory or time). */
	private static function crashed() {
		$t = (int) get_option( self::TRYING, 0 );
		return $t && time() - $t < self::CRASH_WAIT;
	}

	/** Called from the background tick (cron): compute when the index is complete and something changed. */
	public static function maybe_compute() {
		if ( ! self::pending() ) {
			return;
		}
		$data = self::data();
		if ( $data && time() - (int) $data['at'] < self::MIN_AGE ) {
			return;
		}
		if ( ! SibLinks_Site::index_progress()['done'] ) {
			return;
		}
		self::compute();
	}

	/** @return array|null The stored result, or null before the first computation. */
	public static function data() {
		$d = get_option( self::STRENGTH );
		return is_array( $d ) && isset( $d['at'], $d['n'] ) ? $d : null;
	}

	/** The site is too large for the computation (it is not done there). */
	public static function too_large() {
		$d = self::data();
		return $d && ! empty( $d['big'] );
	}

	/** @var array<int, int>|null Rank of each page (0 = strongest), unpacked once per request. */
	private static $ranks = null;

	/** Rank of each page in the stored result (never shown; for the level and for sorting). */
	private static function ranks() {
		if ( null === self::$ranks ) {
			self::$ranks = array();
			$d           = self::data();
			if ( $d && empty( $d['big'] ) && ! empty( $d['ids'] ) ) {
				$ids  = unpack( 'N*', (string) base64_decode( (string) $d['ids'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- numbers packed by compute() to keep the option small.
				$rank = unpack( 'N*', (string) base64_decode( (string) $d['ranks'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- numbers packed by compute() to keep the option small.
				if ( is_array( $ids ) && is_array( $rank ) && count( $ids ) === count( $rank ) ) {
					self::$ranks = array_combine( array_values( $ids ), array_values( $rank ) );
				}
			}
		}
		return self::$ranks;
	}

	/** high, mid, low, or '' when not known (not computed yet, a new page, or a very large site). */
	public static function level( $id ) {
		$ranks = self::ranks();
		if ( ! isset( $ranks[ (int) $id ] ) ) {
			return '';
		}
		$d = self::data();
		$r = $ranks[ (int) $id ];
		if ( $r >= (int) $d['k'] ) {
			return 'low'; // no page links to it
		}
		if ( $r < (int) ceil( self::HIGH * (int) $d['n'] ) ) {
			return 'high';
		}
		return $r < (int) ceil( self::MID * (int) $d['n'] ) ? 'mid' : 'low';
	}

	/** The level in words. */
	public static function level_label( $level ) {
		$labels = array(
			'high' => __( 'Strong', 'siblinks' ),
			'mid'  => __( 'Medium', 'siblinks' ),
			'low'  => __( 'Weak', 'siblinks' ),
		);
		return $labels[ $level ] ?? '';
	}

	/**
	 * PageRank over the content links between published pages of the chosen types. A page that no
	 * page links to is always weak. Only the order of the pages is kept (packed, to keep the option
	 * small), and only the level is ever shown. Links are read in chunks; a site with more than
	 * MAX_NODES pages or MAX_EDGES links is marked as too large and not computed.
	 */
	public static function compute() {
		global $wpdb;
		update_option( self::DIRTY, '', false ); // set before reading: a change meanwhile marks it again
		update_option( self::TRYING, time(), false ); // cleared at the end: a crash is not retried at once
		self::$ranks = null;
		$types       = SibLinks_Site::types();
		$nodes       = array();
		if ( $types ) {
			$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in is a list of %s placeholders; one read of all published IDs, no WordPress API returns them without loading the posts.
			$nodes = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_status = 'publish' AND post_type IN ($in) ORDER BY ID LIMIT %d", array_merge( array( $wpdb->posts ), $types, array( self::MAX_NODES + 1 ) ) ) ) );
		}
		$n     = count( $nodes );
		$l     = SibLinks_DB::links_table();
		$edges = $n ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE source_id <> target_id', $l ) ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table, read once for the computation.
		if ( ! $n || $n > self::MAX_NODES || $edges > self::MAX_EDGES ) {
			update_option(
				self::STRENGTH,
				array(
					'at'  => time(),
					'n'   => $n,
					'big' => $n > 0,
				),
				false
			);
			delete_option( self::TRYING );
			return;
		}
		$index = array_flip( $nodes );
		$outs  = array_fill( 0, $n, 0 );
		$ins   = array_fill( 0, $n, array() ); // target position => source positions
		$last  = array( 0, 0 );
		do {
			// Keyset pages over the primary key (source_id, target_id): each chunk is small.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table, read in chunks for the computation.
			$chunk = $wpdb->get_results( $wpdb->prepare( 'SELECT source_id, target_id FROM %i WHERE source_id > %d OR ( source_id = %d AND target_id > %d ) ORDER BY source_id, target_id LIMIT %d', $l, $last[0], $last[0], $last[1], self::CHUNK ), ARRAY_N );
			foreach ( (array) $chunk as $e ) {
				$last = array( (int) $e[0], (int) $e[1] );
				$s    = $index[ $last[0] ] ?? null;
				$t    = $index[ $last[1] ] ?? null;
				if ( null === $s || null === $t || $s === $t ) {
					continue; // a page that is not published, or of a type that is not chosen
				}
				++$outs[ $s ];
				$ins[ $t ][] = $s;
			}
			$more = is_array( $chunk ) && count( $chunk ) === self::CHUNK;
			unset( $chunk );
			$wpdb->flush();
		} while ( $more );
		$pr   = array_fill( 0, $n, 1.0 / $n );
		$base = ( 1.0 - self::DAMPING ) / $n;
		for ( $round = 0; $round < self::ROUNDS; $round++ ) {
			$dangling = 0.0;
			for ( $i = 0; $i < $n; $i++ ) {
				if ( 0 === $outs[ $i ] ) {
					$dangling += $pr[ $i ];
				}
			}
			$spread = $base + self::DAMPING * $dangling / $n;
			$next   = array_fill( 0, $n, $spread );
			$delta  = 0.0;
			for ( $t = 0; $t < $n; $t++ ) {
				$sum = 0.0;
				foreach ( $ins[ $t ] as $s ) {
					$sum += $pr[ $s ] / $outs[ $s ];
				}
				$next[ $t ] += self::DAMPING * $sum;
				$delta      += abs( $next[ $t ] - $pr[ $t ] );
			}
			$pr = $next;
			if ( $delta < 1e-7 ) {
				break;
			}
		}
		// Order: pages that some page links to first (strongest first), then the others.
		$order = range( 0, $n - 1 );
		usort(
			$order,
			function ( $a, $b ) use ( $pr, $ins ) {
				$la = $ins[ $a ] ? 1 : 0;
				$lb = $ins[ $b ] ? 1 : 0;
				return $la !== $lb ? $lb <=> $la : $pr[ $b ] <=> $pr[ $a ];
			}
		);
		$linked = 0;
		$ids    = array();
		$ranks  = array();
		foreach ( $order as $rank => $i ) {
			$ids[]   = $nodes[ $i ];
			$ranks[] = $rank;
			if ( $ins[ $i ] ) {
				++$linked;
			}
		}
		update_option(
			self::STRENGTH,
			array(
				'at'    => time(),
				'n'     => $n,
				'k'     => $linked,
				'ids'   => base64_encode( pack( 'N*', ...$ids ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- packed numbers keep the option small (about 8 bytes a page).
				'ranks' => base64_encode( pack( 'N*', ...$ranks ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- packed numbers keep the option small (about 8 bytes a page).
			),
			false
		);
		delete_option( self::TRYING );
		self::$ranks = null;
	}

	// ------------------------------------------------------------- cornerstone pages

	/** Which SEO plugins with cornerstone marks are active: array( 'yoast' => bool, 'rankmath' => bool ). */
	private static function sources() {
		return array(
			'yoast'    => defined( 'WPSEO_VERSION' ),
			'rankmath' => defined( 'RANK_MATH_VERSION' ),
		);
	}

	/** Description under the setting. */
	public static function cornerstone_note() {
		$src = self::sources();
		if ( ! $src['yoast'] && ! $src['rankmath'] ) {
			return __( 'Neither Yoast SEO nor Rank Math is active on this site, so there are no marks to use. When one of them is active, the pages marked there are suggested as targets before other pages.', 'siblinks' );
		}
		return __( 'Pages marked as cornerstone (Yoast SEO) or pillar content (Rank Math) are suggested as targets before other pages, after the preferred pages above. Together with the pages from Search Console, they are at most a fifth of the target pages.', 'siblinks' );
	}

	/**
	 * Published cornerstone pages of the chosen types, the ones with the fewest links to them first.
	 * Only marks of an active SEO plugin count (a mark left by a removed plugin is not current).
	 *
	 * @param int $limit At most this many.
	 * @return int[]
	 */
	public static function cornerstone_ids( $limit = 30 ) {
		if ( ! SibLinks_Settings::get( 'use_cornerstone' ) ) {
			return array();
		}
		$src  = self::sources();
		$meta = array( 'relation' => 'OR' );
		if ( $src['yoast'] ) {
			$meta[] = array(
				'key'     => self::YOAST_KEY,
				'value'   => array( '1', 'true' ),
				'compare' => 'IN',
			);
		}
		if ( $src['rankmath'] ) {
			$meta[] = array(
				'key'   => self::RANK_KEY,
				'value' => 'on',
			);
		}
		if ( count( $meta ) < 2 ) {
			return array();
		}
		$ids = get_posts(
			array(
				'post_type'      => SibLinks_Site::types(),
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => 200,
				'no_found_rows'  => true,
				'has_password'   => false,
				'meta_query'     => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- a few cornerstone pages, read once per check.
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
		$ids = array_values( array_diff( array_map( 'intval', $ids ), SibLinks_Settings::id_list( 'excluded_ids' ) ) );
		if ( ! $ids ) {
			return array();
		}
		$counts = self::counts( $ids );
		usort( $ids, fn( $a, $b ) => $counts[ $a ]['in'] <=> $counts[ $b ]['in'] );
		return array_slice( $ids, 0, max( 0, (int) $limit ) );
	}

	/** True when an active SEO plugin marks the page as cornerstone (and the setting is on). */
	public static function is_cornerstone( $id ) {
		if ( ! SibLinks_Settings::get( 'use_cornerstone' ) ) {
			return false;
		}
		$src = self::sources();
		if ( $src['yoast'] && in_array( (string) get_post_meta( $id, self::YOAST_KEY, true ), array( '1', 'true' ), true ) ) {
			return true;
		}
		return $src['rankmath'] && 'on' === (string) get_post_meta( $id, self::RANK_KEY, true );
	}

	// ------------------------------------------------------------- column in the lists of posts and pages

	/** @var array<int, array{in:int, out:int}>|null Counts of the posts on the screen. */
	private static $screen_counts = null;

	/** Add the column on the list screen of every content type SibLinks works with. */
	public static function list_columns( $screen ) {
		if ( ! $screen || 'edit' !== $screen->base || ! in_array( $screen->post_type, SibLinks_Site::types(), true ) ) {
			return;
		}
		add_filter( "manage_{$screen->post_type}_posts_columns", array( __CLASS__, 'add_column' ) );
		add_action( "manage_{$screen->post_type}_posts_custom_column", array( __CLASS__, 'render_column' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'column_style' ) );
	}

	public static function add_column( $columns ) {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'title' === $key ) {
				$out['siblinks_links'] = __( 'Internal links', 'siblinks' );
			}
		}
		if ( ! isset( $out['siblinks_links'] ) ) {
			$out['siblinks_links'] = __( 'Internal links', 'siblinks' );
		}
		return $out;
	}

	public static function column_style() {
		wp_add_inline_style( 'wp-admin', '.fixed .column-siblinks_links{width:9em}.column-siblinks_links .siblinks-col-line{display:block;white-space:nowrap}.column-siblinks_links .siblinks-col-muted{color:#646970}' );
	}

	public static function render_column( $column, $post_id ) {
		if ( 'siblinks_links' !== $column ) {
			return;
		}
		if ( 'publish' !== get_post_status( $post_id ) ) {
			echo '<span class="siblinks-col-muted" aria-hidden="true">&#8211;</span><span class="screen-reader-text">' . esc_html__( 'Not published', 'siblinks' ) . '</span>';
			return;
		}
		if ( ! SibLinks_Site::index_progress()['done'] ) {
			echo '<span class="siblinks-col-muted">' . esc_html__( 'Being scanned', 'siblinks' ) . '</span>';
			return;
		}
		if ( null === self::$screen_counts ) {
			global $wp_query;
			self::$screen_counts = self::counts( wp_list_pluck( (array) ( $wp_query->posts ?? array() ), 'ID' ) );
		}
		$c = self::$screen_counts[ (int) $post_id ] ?? self::counts( array( $post_id ) )[ (int) $post_id ];
		/* translators: %s: number of pages that link to this page. */
		echo '<span class="siblinks-col-line">' . esc_html( sprintf( __( 'To it: %s', 'siblinks' ), number_format_i18n( $c['in'] ) ) ) . '</span>';
		/* translators: %s: number of pages this page links to. */
		echo '<span class="siblinks-col-line">' . esc_html( sprintf( __( 'From it: %s', 'siblinks' ), number_format_i18n( $c['out'] ) ) ) . '</span>';
		$level = self::level( $post_id );
		if ( '' !== $level ) {
			/* translators: %s: strength of the page in the site's links, e.g. "Strong". */
			echo '<span class="siblinks-col-line siblinks-col-muted">' . esc_html( sprintf( __( 'Strength: %s', 'siblinks' ), self::level_label( $level ) ) ) . '</span>';
		}
	}
}
