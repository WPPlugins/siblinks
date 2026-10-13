<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Google Search Console data, imported from a file (0.14.0).
 *
 * The site owner exports the Performance report from Search Console (a zip of CSV files, or just
 * its pages file) and uploads it here. The file is read on this site only and is not kept: what is
 * kept is a small table of pages (clicks, impressions, CTR, average position) in one option. No
 * Google account, key or connection. The numbers are never sent anywhere; the pages chosen from
 * them are sent first as targets in checks (as the pages an admin marks are).
 *
 * Pages that Google already shows a lot, but not at the top (average position 4 to 20), are the
 * best pages to strengthen with internal links. They are listed on the dashboard ("growth" tab,
 * with "find pages that could link here") and sent first as targets in every check.
 */
class SibLinks_GSC {

	const OPTION          = 'siblinks_gsc';
	const MAX_BYTES       = 8388608; // 8 MB upload
	const MAX_ROWS        = 5000;    // pages read from a file
	const MAX_PRIORITY    = 30;      // growth pages sent first as targets
	const POS_MIN         = 3.5;     // average position range worth strengthening
	const POS_MAX         = 20.5;
	const MIN_IMPRESSIONS = 30;

	public static function init() {
		add_action( 'admin_post_siblinks_gsc_import', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_siblinks_gsc_clear', array( __CLASS__, 'handle_clear' ) );
	}

	/** Who may import or delete the data: whoever manages the plugin's settings. */
	public static function can_manage() {
		return current_user_can( 'manage_options' );
	}

	/** Who may see the data (search traffic of the whole site): editors and admins. */
	public static function can_view() {
		return current_user_can( 'edit_others_posts' );
	}

	/** The stored data: at (time), pages [post_id => [c, i, ctr, pos]], unmatched, total. */
	public static function data() {
		$d = get_option( self::OPTION );
		return is_array( $d ) && ! empty( $d['pages'] ) && is_array( $d['pages'] ) ? $d : null;
	}

	/**
	 * Pages worth strengthening, best first: average position 4 to 20 and enough impressions.
	 * The score favors many impressions with few clicks (the most to gain).
	 *
	 * @return array[] Each: id, c, i, ctr, pos, score.
	 */
	public static function growth( $fresh = false ) {
		static $memo = null;
		if ( null !== $memo && ! $fresh ) {
			return $memo;
		}
		$d = self::data();
		if ( ! $d ) {
			return $memo = array();
		}
		$excluded = array_flip( SibLinks_Settings::id_list( 'excluded_ids' ) );
		$out      = array();
		_prime_post_caches( array_map( 'intval', array_keys( $d['pages'] ) ), false, false );
		foreach ( $d['pages'] as $id => $p ) {
			$id = (int) $id;
			if ( $p['pos'] < self::POS_MIN || $p['pos'] > self::POS_MAX || $p['i'] < self::MIN_IMPRESSIONS || isset( $excluded[ $id ] ) ) {
				continue;
			}
			if ( 'publish' !== get_post_status( $id ) ) {
				continue;
			}
			// Many impressions, few clicks; a little more weight to pages close to the first results.
			$score = $p['i'] * ( 1 - min( 1, $p['ctr'] ) ) * ( 1 + ( self::POS_MAX - $p['pos'] ) / 40 );
			$out[] = array_merge(
				$p,
				array(
					'id'    => $id,
					'score' => $score,
				)
			);
		}
		usort( $out, fn( $a, $b ) => $b['score'] <=> $a['score'] );
		return $memo = $out;
	}

	/** Post IDs of the top growth pages, sent first as targets (after the ones the admin marked). */
	public static function priority_ids() {
		return array_slice( array_map( fn( $g ) => (int) $g['id'], self::growth() ), 0, self::MAX_PRIORITY );
	}

	// ------------------------------------------------------------- import

	public static function handle_import() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Only the site admin can import data.', 'siblinks' ), 403 );
		}
		// A file over the server's post limit empties the whole request (and its nonce): say why.
		if ( empty( $_POST ) && empty( $_FILES ) && absint( wp_unslash( $_SERVER['CONTENT_LENGTH'] ?? 0 ) ) > 0 ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is lost with the request body; nothing is processed here
			wp_safe_redirect(
				add_query_arg(
					array(
						'tab' => 'growth',
						'gsc' => 'too_big',
					),
					SibLinks_Admin::page_url()
				)
			);
			exit;
		}
		check_admin_referer( 'siblinks_gsc_import' );
		$file = $_FILES['siblinks_gsc_file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- checked below, read from the temporary path only
		$res  = self::import_upload( is_array( $file ) ? $file : array() );
		$args = is_wp_error( $res )
			? array( 'gsc' => $res->get_error_code() )
			: array(
				'gsc'   => 'ok',
				'gsc_n' => (int) $res['matched'],
				'gsc_g' => (int) $res['growth'],
			);
		wp_safe_redirect( add_query_arg( array_merge( array( 'tab' => 'growth' ), $args ), SibLinks_Admin::page_url() ) );
		exit;
	}

	public static function handle_clear() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Only the site admin can delete the data.', 'siblinks' ), 403 );
		}
		check_admin_referer( 'siblinks_gsc_clear' );
		delete_option( self::OPTION );
		wp_safe_redirect(
			add_query_arg(
				array(
					'tab' => 'growth',
					'gsc' => 'cleared',
				),
				SibLinks_Admin::page_url()
			)
		);
		exit;
	}

	/**
	 * Read an uploaded export (zip or CSV) and store the pages of this site.
	 *
	 * @return array|WP_Error matched, growth, total.
	 */
	public static function import_upload( array $file ) {
		if ( isset( $file['error'] ) && in_array( (int) $file['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
			return new WP_Error( 'too_big', '' );
		}
		if ( empty( $file['tmp_name'] ) || ! empty( $file['error'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'no_file', '' );
		}
		if ( (int) $file['size'] > self::MAX_BYTES ) {
			return new WP_Error( 'too_big', '' );
		}
		$name = strtolower( (string) ( $file['name'] ?? '' ) );
		$ext  = pathinfo( $name, PATHINFO_EXTENSION );
		if ( 'zip' === $ext ) {
			$rows = self::zip_rows( $file['tmp_name'] );
		} elseif ( in_array( $ext, array( 'csv', 'txt' ), true ) ) {
			$rows = self::parse( (string) file_get_contents( $file['tmp_name'], false, null, 0, self::MAX_BYTES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local temporary file
		} else {
			return new WP_Error( 'bad_type', '' );
		}
		return is_wp_error( $rows ) ? $rows : self::import_rows( $rows );
	}

	/**
	 * The pages table inside an export zip: the CSV file with the most rows of this site's addresses.
	 * Files are read one at a time and only the best result is kept, so memory stays at about one
	 * file. Nothing is written to disk.
	 *
	 * @return array|WP_Error Rows (see parse()).
	 */
	private static function zip_rows( $path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'no_zip', '' );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return new WP_Error( 'bad_file', '' );
		}
		$best  = array();
		$total = 0;
		$read  = 0;
		$files = min( 30, (int) $zip->count() );
		for ( $i = 0, $n = 0; $i < $files && $n < 10; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( ! $stat || ! preg_match( '/\.csv$/i', (string) $stat['name'] ) ) {
				continue;
			}
			$total += (int) $stat['size'];
			if ( (int) $stat['size'] > self::MAX_BYTES || $total > 4 * self::MAX_BYTES ) {
				$zip->close();
				return new WP_Error( 'too_big', '' ); // a zip that unpacks to far more than an export
			}
			$csv = $zip->getFromIndex( $i, self::MAX_BYTES ); // never more than that, whatever the zip claims
			if ( ! is_string( $csv ) ) {
				continue;
			}
			++$n;
			$read += strlen( $csv );
			if ( $read > 4 * self::MAX_BYTES ) {
				$zip->close();
				return new WP_Error( 'too_big', '' );
			}
			$rows = self::parse( $csv );
			unset( $csv );
			if ( count( $rows ) > count( $best ) ) {
				$best = $rows;
			}
			unset( $rows );
		}
		$zip->close();
		return $best ? $best : new WP_Error( 'no_pages', '' );
	}

	/**
	 * Find the pages table among CSV files (the one whose first column holds this site's addresses;
	 * its column names depend on the Search Console language) and store it.
	 *
	 * @param string[] $csvs Contents of the CSV files.
	 */
	public static function import_csvs( array $csvs ) {
		$best = array();
		foreach ( $csvs as $csv ) {
			$rows = self::parse( (string) $csv );
			if ( count( $rows ) > count( $best ) ) {
				$best = $rows;
			}
		}
		return self::import_rows( $best );
	}

	/**
	 * Store the rows of the pages table that belong to published pages of this site.
	 *
	 * @param array $best Rows (see parse()).
	 * @return array|WP_Error matched, growth, total.
	 */
	private static function import_rows( array $best ) {
		if ( ! $best ) {
			return new WP_Error( 'no_pages', '' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- set_time_limit() is disabled on some hosts; failing is fine.
		}
		$ids       = self::match_urls( wp_list_pluck( $best, 'url' ) );
		$pages     = array();
		$unmatched = 0;
		foreach ( $best as $r ) {
			$id = $ids[ $r['url'] ] ?? 0;
			if ( ! $id || 'publish' !== get_post_status( $id ) || ! SibLinks_Admin::supported( get_post( $id ) ) ) {
				++$unmatched; // home page, categories, other sites' addresses, removed pages
				continue;
			}
			if ( isset( $pages[ $id ] ) ) {
				// The same page under two addresses (with and without a slash, http and https): add up.
				$p            = $pages[ $id ];
				$i            = $p['i'] + $r['i'];
				$pos          = $i ? ( $p['pos'] * $p['i'] + $r['pos'] * $r['i'] ) / $i : $p['pos'];
				$c            = $p['c'] + $r['c'];
				$pages[ $id ] = array(
					'c'   => $c,
					'i'   => $i,
					'ctr' => $i ? $c / $i : 0,
					'pos' => round( $pos, 1 ),
				);
				continue;
			}
			$pages[ $id ] = array(
				'c'   => $r['c'],
				'i'   => $r['i'],
				'ctr' => $r['i'] ? $r['c'] / $r['i'] : $r['ctr'],
				'pos' => round( $r['pos'], 1 ),
			);
		}
		if ( ! $pages ) {
			return new WP_Error( 'no_match', '' );
		}
		update_option(
			self::OPTION,
			array(
				'at'        => time(),
				'pages'     => $pages,
				'unmatched' => $unmatched,
				'total'     => count( $best ),
			),
			false
		);
		return array(
			'matched' => count( $pages ),
			'growth'  => count( self::growth( true ) ),
			'total'   => count( $best ),
		);
	}

	/**
	 * Post ID of each address (0 when none), without a url_to_postid() call per address: the last
	 * part of each path is looked up by slug in a few queries, and a candidate counts only when its
	 * own permalink has the same path. Addresses not found that way (plain permalinks, the home
	 * page, unusual structures) still go through url_to_postid().
	 *
	 * @param string[] $urls Addresses of this site.
	 * @return array<string, int> Address => post ID.
	 */
	private static function match_urls( array $urls ) {
		global $wpdb;
		$urls  = array_values( array_unique( array_map( 'strval', $urls ) ) );
		$keys  = array();
		$slugs = array();
		foreach ( $urls as $url ) {
			$key = self::path_key( $url );
			if ( '' === $key ) {
				continue;
			}
			$keys[ $url ]                                     = $key;
			$slugs[ substr( strrchr( '/' . $key, '/' ), 1 ) ] = true;
		}
		$by_key = array();
		$types  = (array) SibLinks_Settings::get( 'post_types' );
		if ( $slugs && $types ) {
			$tin = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			foreach ( array_chunk( array_keys( $slugs ), 500 ) as $chunk ) {
				$sin = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $tin and $sin are lists of %s placeholders; one query per 500 slugs instead of one per address.
				$found = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($tin) AND post_name IN ($sin)", array_merge( $types, $chunk ) ) );
				if ( ! $found ) {
					continue;
				}
				$found = array_map( 'intval', $found );
				_prime_post_caches( $found, false, false );
				foreach ( $found as $id ) {
					$k = self::path_key( (string) get_permalink( $id ) );
					if ( '' !== $k && ! isset( $by_key[ $k ] ) ) {
						$by_key[ $k ] = $id;
					}
				}
			}
		}
		$out = array();
		foreach ( $urls as $url ) {
			$id          = isset( $keys[ $url ] ) ? ( $by_key[ $keys[ $url ] ] ?? 0 ) : 0;
			$out[ $url ] = $id ? $id : SibLinks_Content::post_id_for_url( $url );
		}
		return $out;
	}

	/**
	 * The path of an address in one form: no host, scheme, query or slashes at the ends, each part
	 * percent-encoded in lower case (as WordPress stores slugs). '' for the home page and for
	 * addresses with a query (plain permalinks), which are left to url_to_postid().
	 */
	private static function path_key( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || ! empty( $parts['query'] ) ) {
			return '';
		}
		$path = trim( (string) ( $parts['path'] ?? '' ), '/' );
		if ( '' === $path ) {
			return '';
		}
		$segs = array();
		foreach ( explode( '/', $path ) as $seg ) {
			if ( '' !== $seg ) {
				$segs[] = strtolower( rawurlencode( rawurldecode( $seg ) ) );
			}
		}
		return implode( '/', $segs );
	}

	/**
	 * Rows of a pages table: [url, c, i, ctr, pos], or [] when this is not one. Expected columns
	 * (any header language): address, clicks, impressions, CTR, position.
	 */
	public static function parse( $csv ) {
		$csv = (string) $csv;
		// Spreadsheet programs save "Unicode text" as UTF-16 (with or without a byte order mark).
		if ( false !== strpos( substr( $csv, 0, 400 ), "\x00" ) ) {
			if ( ! function_exists( 'mb_convert_encoding' ) ) {
				return array();
			}
			$be  = 0 === strpos( $csv, "\xFE\xFF" ) || ( 0 !== strpos( $csv, "\xFF\xFE" ) && "\x00" === ( $csv[0] ?? '' ) );
			$csv = mb_convert_encoding( preg_replace( '/^(\xFF\xFE|\xFE\xFF)/', '', $csv ), 'UTF-8', $be ? 'UTF-16BE' : 'UTF-16LE' );
		}
		$csv = preg_replace( '/^\xEF\xBB\xBF/', '', $csv ); // byte order mark
		if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $csv, 'UTF-8' ) ) {
			return array();
		}
		$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$home = preg_replace( '/^www\./', '', $home );
		// One line at a time (strtok), so a large file is not copied into an array of lines. Nothing
		// inside the loop may call strtok() (home_url() runs filters, so it is called above).
		$line = strtok( $csv, "\r\n" );
		if ( false === $line ) {
			return array();
		}
		$first = (string) $line;
		$delim = substr_count( $first, "\t" ) > substr_count( $first, ',' ) ? "\t" : ( substr_count( $first, ';' ) > substr_count( $first, ',' ) ? ';' : ',' );
		$out   = array();
		$seen  = 0;
		for ( ; false !== $line; $line = strtok( "\r\n" ) ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			if ( ++$seen > self::MAX_ROWS + 1 ) {
				break;
			}
			$cols = str_getcsv( $line, $delim, '"', '' );
			if ( count( $cols ) < 5 ) {
				continue;
			}
			$url  = trim( (string) $cols[0] );
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( ! preg_match( '#^https?://#i', $url ) || preg_replace( '/^www\./', '', $host ) !== $home ) {
				continue; // the header, or an address of another site
			}
			$c   = self::number( $cols[1] );
			$i   = self::number( $cols[2] );
			$ctr = self::number( $cols[3] );
			if ( null !== $ctr && ( false !== strpos( (string) $cols[3], '%' ) || $ctr > 1 ) ) {
				$ctr = $ctr / 100;
			}
			$pos = self::number( $cols[4] );
			if ( null === $c || null === $i || null === $pos || $i < 0 || $c < 0 || $pos <= 0 ) {
				continue;
			}
			$out[] = array(
				'url' => $url,
				'c'   => (int) $c,
				'i'   => (int) $i,
				'ctr' => null === $ctr ? 0 : min( 1, $ctr ),
				'pos' => (float) $pos,
			);
		}
		return $out;
	}

	/** "1,234", "2.5%", "2,5%", "7.12" => number; null when it is not one. */
	private static function number( $v ) {
		$v = trim( str_replace( array( '%', ' ', "\xC2\xA0" ), '', (string) $v ) );
		if ( '' === $v ) {
			return null;
		}
		if ( preg_match( '/^\d{1,3}(,\d{3})+(\.\d+)?$/', $v ) ) {
			$v = str_replace( ',', '', $v ); // thousands separators
		} elseif ( preg_match( '/^\d+,\d+$/', $v ) ) {
			$v = str_replace( ',', '.', $v ); // decimal comma
		}
		return is_numeric( $v ) ? (float) $v : null;
	}

	/** The message after an import (from the redirect), or ''. */
	public static function notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only
		$code = sanitize_key( wp_unslash( $_GET['gsc'] ?? '' ) );
		$n    = absint( $_GET['gsc_n'] ?? 0 );
		$g    = absint( $_GET['gsc_g'] ?? 0 );
		// phpcs:enable
		$map = array(
			'no_file'  => __( 'No file was chosen. Choose the file you downloaded from Search Console and try again.', 'siblinks' ),
			/* translators: %s: the largest file size the site accepts, e.g. "8 MB". */
			'too_big'  => sprintf( __( 'The file is too large (the site accepts up to %s). Upload the zip file you downloaded from Search Console as it is, or only the pages file inside it.', 'siblinks' ), size_format( min( self::MAX_BYTES, wp_max_upload_size() ) ) ),
			'bad_type' => __( 'You can only upload the zip file you downloaded from Search Console, or a CSV file.', 'siblinks' ),
			'no_zip'   => __( 'The site\'s server cannot open zip files. Extract the file on your computer and upload the pages file inside it (Pages.csv).', 'siblinks' ),
			'bad_file' => __( 'The file could not be opened. Download it again from Search Console and try again.', 'siblinks' ),
			'no_pages' => __( 'No list of pages was found in the file. Make sure you exported the "Performance" report of this site.', 'siblinks' ),
			'no_match' => __( 'The pages in the file do not match the pages of this site. Make sure you chose the right site in Search Console.', 'siblinks' ),
			'cleared'  => __( 'The Search Console data was deleted.', 'siblinks' ),
		);
		if ( 'ok' === $code ) {
			/* translators: %s: number of pages found on the site. */
			$found = sprintf( _n( 'The data was imported: we found %s page on the site.', 'The data was imported: we found %s pages on the site.', $n, 'siblinks' ), number_format_i18n( $n ) );
			$more  = $g
				/* translators: %s: number of pages worth strengthening with links. */
				? sprintf( _n( '%s of them is worth strengthening with links, and it is listed here.', '%s of them are worth strengthening with links, and they are listed here.', $g, 'siblinks' ), number_format_i18n( $g ) )
				: __( 'None of them is in positions 4 to 20 right now.', 'siblinks' );
			return array( 'success', $found . ' ' . $more );
		}
		return isset( $map[ $code ] ) ? array( 'cleared' === $code ? 'success' : 'error', $map[ $code ] ) : array();
	}
}
