<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Download" (0.19.0): every list of the links dashboard and of Link health as a CSV file, with
 * all its rows and the current search. Built on the site, never sent anywhere.
 */
class SibLinks_Export {

	const ACTION = 'siblinks_export';
	const MAX    = 20000; // rows per file

	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'download' ) );
	}

	/** The lists that can be downloaded, with who may download them. */
	private static function lists() {
		return array(
			'open'               => 'edit_posts',
			'orphans'            => 'edit_posts',
			'unchecked'          => 'edit_posts',
			'checked'            => 'edit_posts',
			'links'              => 'edit_posts',
			'growth'             => 'edit_others_posts', // as SibLinks_GSC::can_view()
			'health-broken'      => SibLinks_Health::CAP,
			'health-redirect'    => SibLinks_Health::CAP,
			'health-unpublished' => SibLinks_Health::CAP,
			'health-dead'        => SibLinks_Health::CAP,
		);
	}

	/** Address of the file for a list (with a security token). */
	public static function url( $what, $search = '' ) {
		$args = array(
			'action' => self::ACTION,
			'what'   => $what,
		);
		if ( '' !== (string) $search ) {
			$args['s'] = rawurlencode( (string) $search );
		}
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), self::ACTION . '_' . $what );
	}

	/** The "Download" link next to a list's search box. */
	public static function button( $what, $search = '' ) {
		$lists = self::lists();
		if ( ! isset( $lists[ $what ] ) || ! current_user_can( $lists[ $what ] ) ) {
			return;
		}
		printf(
			'<a class="button siblinks-download" href="%1$s">%2$s<span class="screen-reader-text"> %3$s</span></a>',
			esc_url( self::url( $what, $search ) ),
			esc_html__( 'Download', 'siblinks' ),
			esc_html__( '(CSV file, opens in Excel)', 'siblinks' )
		);
	}

	public static function download() {
		$what  = sanitize_key( wp_unslash( $_GET['what'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is checked on the next lines, for this list.
		$lists = self::lists();
		if ( ! isset( $lists[ $what ] ) ) {
			wp_die( esc_html__( 'This list was not found.', 'siblinks' ), 404 );
		}
		check_admin_referer( self::ACTION . '_' . $what );
		if ( ! current_user_can( $lists[ $what ] ) ) {
			wp_die( esc_html__( 'You are not allowed to download this list.', 'siblinks' ), 403 );
		}
		$search = trim( sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ) );
		$rows   = self::rows( $what, $search );
		$name   = 'siblinks-' . $what . '-' . gmdate( 'Y-m-d' ) . '.csv';
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo self::csv( $rows ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a CSV file, not HTML: every cell is quoted and guarded in csv().
		exit;
	}

	/**
	 * A UTF-8 CSV with a BOM (so Excel reads Hebrew), every cell quoted. A text cell that a
	 * spreadsheet would run as a formula (=, +, -, @, tab, CR) starts with an apostrophe.
	 *
	 * @param array $rows First row: the headings.
	 */
	public static function csv( array $rows ) {
		$out = "\xEF\xBB\xBF";
		foreach ( $rows as $row ) {
			$cells = array();
			foreach ( $row as $cell ) {
				if ( is_int( $cell ) || is_float( $cell ) ) {
					$cells[] = (string) $cell;
					continue;
				}
				$cell = (string) $cell;
				if ( '' !== $cell && false !== strpos( "=+-@\t\r\n", $cell[0] ) ) {
					$cell = "'" . $cell;
				}
				$cells[] = '"' . str_replace( '"', '""', $cell ) . '"';
			}
			$out .= implode( ',', $cells ) . "\r\n";
		}
		return $out;
	}

	/** Load the posts of a list in chunks (titles, addresses and dates without a query per row). */
	private static function prime( array $ids ) {
		foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $ids ) ) ), 500 ) as $chunk ) {
			_prime_post_caches( $chunk, false, false );
		}
	}

	/** Title of a page as plain text. */
	private static function title( $id ) {
		return html_entity_decode( wp_strip_all_tags( SibLinks_Admin::title( $id ) ), ENT_QUOTES, 'UTF-8' );
	}

	/** An address as people read it (Hebrew letters instead of %d7%90...). */
	private static function addr( $url ) {
		$d = rawurldecode( (string) $url );
		return function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $d, 'UTF-8' ) ? (string) $url : $d;
	}

	private static function link( $id ) {
		return self::addr( (string) get_permalink( $id ) );
	}

	private static function date( $id ) {
		return (string) get_the_date( 'Y-m-d', $id );
	}

	/** Only the user's own pages for those who may not edit other people's. */
	private static function author() {
		return current_user_can( 'edit_others_posts' ) ? 0 : get_current_user_id();
	}

	private static function mine( $id ) {
		return current_user_can( 'edit_post', (int) $id );
	}

	/** Rows of a list: the headings first. */
	private static function rows( $what, $search ) {
		$page   = __( 'Page', 'siblinks' );
		$addr   = __( 'Address', 'siblinks' );
		$counts = function ( array $ids ) {
			return SibLinks_Graph::counts( $ids );
		};
		switch ( $what ) {
			case 'open':
				$rows = array( array( $page, $addr, __( 'Open suggestions', 'siblinks' ) ) );
				$list = SibLinks_Dashboard::open_rows( $search, self::MAX );
				self::prime( wp_list_pluck( $list, 'post_id' ) );
				foreach ( $list as $r ) {
					if ( self::mine( $r['post_id'] ) ) {
						$rows[] = array( self::title( $r['post_id'] ), self::link( $r['post_id'] ), (int) $r['n'] );
					}
				}
				return $rows;
			case 'orphans':
			case 'unchecked':
				$list = 'orphans' === $what ? SibLinks_Site::orphans( self::MAX, 0, $search ) : SibLinks_Site::unchecked( self::MAX, 0, $search, self::author() );
				$c    = $counts( $list['ids'] );
				self::prime( $list['ids'] );
				$rows = array( array( $page, $addr, __( 'Published', 'siblinks' ), __( 'Links from it', 'siblinks' ) ) );
				foreach ( $list['ids'] as $id ) {
					$rows[] = array( self::title( $id ), self::link( $id ), self::date( $id ), $c[ $id ]['out'] ?? 0 );
				}
				return $rows;
			case 'checked':
				$rows = array( array( $page, $addr, __( 'Last check', 'siblinks' ), __( 'Open suggestions', 'siblinks' ) ) );
				$jobs = SibLinks_Dashboard::checked_rows( $search, self::MAX );
				self::prime( wp_list_pluck( $jobs, 'post_id' ) );
				$open = SibLinks_Jobs::count_new_many( wp_list_pluck( $jobs, 'post_id' ) );
				foreach ( $jobs as $j ) {
					$id = (int) $j['post_id'];
					if ( self::mine( $id ) ) {
						$rows[] = array( self::title( $id ), self::link( $id ), get_date_from_gmt( (string) $j['updated_at'], 'Y-m-d H:i' ), (int) ( $open[ $id ] ?? 0 ) );
					}
				}
				return $rows;
			case 'links':
				$rows = array( array( $page, $addr, __( 'Pages linking to it', 'siblinks' ), __( 'Links from it', 'siblinks' ), __( 'Strength', 'siblinks' ), __( 'Cornerstone page', 'siblinks' ) ) );
				$list = SibLinks_Graph::pages( $search, self::author(), SibLinks_Graph::too_large() ? 'in' : 'strength', 'desc', 0 );
				self::prime( wp_list_pluck( $list['rows'], 'id' ) );
				foreach ( $list['rows'] as $r ) {
					$rows[] = array( self::title( $r['id'] ), self::link( $r['id'] ), $r['in'], $r['out'], SibLinks_Graph::level_label( SibLinks_Graph::level( $r['id'] ) ), SibLinks_Graph::is_cornerstone( $r['id'] ) ? __( 'Yes', 'siblinks' ) : '' );
				}
				return $rows;
			case 'growth':
				$rows = array( array( $page, $addr, __( 'Impressions', 'siblinks' ), __( 'Clicks', 'siblinks' ), __( 'Average position', 'siblinks' ), __( 'Pages linking to it', 'siblinks' ) ) );
				$list = SibLinks_GSC::growth();
				if ( '' !== $search ) {
					$list = array_filter( $list, fn( $g ) => SibLinks_Dashboard::title_has( $g['id'], $search ) );
				}
				$c = $counts( wp_list_pluck( $list, 'id' ) );
				self::prime( wp_list_pluck( $list, 'id' ) );
				foreach ( $list as $g ) {
					$rows[] = array( self::title( $g['id'] ), self::link( $g['id'] ), (int) $g['i'], (int) $g['c'], round( (float) $g['pos'], 1 ), $c[ $g['id'] ]['in'] ?? 0 );
				}
				return $rows;
			case 'health-dead':
				$rows = array( array( $page, $addr, __( 'Published', 'siblinks' ) ) );
				$dead = SibLinks_Site::dead_ends( self::MAX )['ids'];
				self::prime( $dead );
				foreach ( $dead as $id ) {
					if ( '' === $search || SibLinks_Dashboard::title_has( $id, $search ) ) {
						$rows[] = array( self::title( $id ), self::link( $id ), self::date( $id ) );
					}
				}
				return $rows;
		}
		// health-broken, health-redirect, health-unpublished: one row per link.
		$type   = substr( $what, 7 );
		$report = SibLinks_Health::report( true, self::MAX );
		$third  = array(
			'broken'      => __( 'Problem', 'siblinks' ),
			'redirect'    => __( 'The right address', 'siblinks' ),
			'unpublished' => __( 'Status of the linked page', 'siblinks' ),
		);
		$rows   = array( array( $page, $addr, __( 'Link text', 'siblinks' ), __( 'Link address', 'siblinks' ), $third[ $type ] ) );
		self::prime( wp_list_pluck( $report[ $type ], 'post' ) );
		foreach ( $report[ $type ] as $item ) {
			$id = (int) $item['post'];
			if ( '' !== $search && ! SibLinks_Dashboard::title_has( $id, $search ) ) {
				continue;
			}
			if ( 'broken' === $type ) {
				$last = 410 === (int) $item['code'] ? __( 'The address was removed', 'siblinks' ) : __( 'The address does not exist', 'siblinks' );
			} elseif ( 'redirect' === $type ) {
				$last = (string) $item['fix'];
			} else {
				$last = SibLinks_Health::status_label( (string) $item['status'] );
			}
			$rows[] = array( self::title( $id ), self::link( $id ), (string) $item['text'], self::addr( $item['url'] ), 'redirect' === $type ? self::addr( $last ) : $last );
		}
		return $rows;
	}
}
