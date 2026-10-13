<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Link health: internal links inside page content that should be fixed.
 * - broken: the address does not exist (404/410, or ?p= of a post that does not exist);
 * - redirect: the address goes through a permanent redirect (old address, www, a missing slash,
 *   ?p=123, http/https when the site redirects), with the address to link to instead;
 * - unpublished: the link points to a draft, private or trashed page (visitors get an error).
 * Plus pages with no internal links in their content (dead ends), from the link index.
 *
 * Runs entirely on this site and costs no checks. Links are read, as a visitor, while the link
 * index renders a page (SibLinks_Site::index_post). Addresses that do not match a page are requested
 * from this site in the background (HEAD, GET when needed; same host only; redirects not
 * followed; a few per run, within a time budget), and only after a request for a known page
 * answered correctly, so a server that cannot reach itself never reports false errors.
 * What depends on another page (its status, its address) is checked again when shown.
 */
class SibLinks_Health {

	const META      = '_siblinks_link_check_v1'; // per page: links to look at (only pages that have some)
	const CACHE     = 'siblinks_url_status';     // address hash => array( c => HTTP code, l => redirect target, t => time, n => tries without answer )
	const MORE      = 'siblinks_health_more';    // '1' while some addresses still wait for a request
	const LOOPBACK  = 'siblinks_health_loopback'; // array( ok => bool, t => time ): can this site request itself
	const COUNTS    = 'siblinks_health_counts';  // transient: counts for the dashboard card
	const REPORT    = 'siblinks_health_report';  // transient: the whole report (lists of at most LIST_MAX)
	const CACHE_MAX = 5000;
	const PER_PAGE  = 100;                  // links kept per page
	const PER_RUN   = 10;                   // addresses requested per background run
	const BUDGET    = 15;                   // seconds of requests per background run
	const GIVE_UP   = 3;                    // runs without an answer before an address is left alone
	const LIST_MAX  = 200;                  // rows shown per list
	const PAGE      = 'siblinks-health';
	const CAP       = 'edit_others_posts';  // site-wide view: editors and admins

	public static function init() {
		add_action( 'wp_ajax_siblinks_health_rescan', array( __CLASS__, 'ajax_rescan' ) );
		// The report judges links by the state of other pages: publishing, moving or deleting one changes it.
		add_action( 'transition_post_status', array( __CLASS__, 'forget_report' ) );
		add_action( 'post_updated', array( __CLASS__, 'forget_report' ) );
		add_action( 'deleted_post', array( __CLASS__, 'forget_report' ) );
	}

	// ------------------------------------------------------------- reading links

	/** Store the links of a page that need a look. Called with the page as a visitor sees it. */
	public static function scan( $post_id, $html ) {
		$found = array();
		$more  = false;
		foreach ( self::links( (string) $html ) as $l ) {
			$c = self::classify( $l['url'] );
			if ( ! $c ) {
				continue;
			}
			$c['text'] = $l['text'];
			$found[]   = $c;
			$more      = $more || 'check' === $c['type'];
			if ( count( $found ) >= self::PER_PAGE ) {
				break;
			}
		}
		if ( $found ) {
			update_post_meta( $post_id, self::META, wp_slash( $found ) ); // update_post_meta() unslashes
		} else {
			delete_post_meta( $post_id, self::META );
		}
		if ( $more ) {
			update_option( self::MORE, '1', false );
		}
		self::forget_report();
	}

	public static function forget( $post_id ) {
		delete_post_meta( $post_id, self::META );
		self::forget_report();
	}

	/** Start over: answers, the self-request test and the counts. */
	public static function clear_cache() {
		delete_option( self::CACHE );
		delete_option( self::LOOPBACK );
		self::forget_report();
	}

	/** The stored report and counts are out of date: build them again when asked. */
	public static function forget_report() {
		delete_transient( self::COUNTS );
		delete_transient( self::REPORT );
	}

	/**
	 * Internal links in HTML: absolute address (without #fragment) and the link text.
	 *
	 * @return array<int, array{url:string, text:string}>
	 */
	public static function links( $html ) {
		$out = array();
		if ( '' === trim( $html ) ) {
			return $out;
		}
		if ( function_exists( 'mb_scrub' ) ) {
			$html = mb_scrub( $html, 'UTF-8' );
		}
		$dom = SibLinks_Content::dom( $html );
		if ( ! $dom ) {
			return $out;
		}
		$seen = array();
		$n    = 0;
		foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
			if ( ++$n > 500 ) {
				break;
			}
			$url = self::internal_url( $a->getAttribute( 'href' ) ); // getAttribute() already decodes entities
			if ( null === $url || isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;
			$text         = trim( (string) preg_replace( '/\s+/u', ' ', str_replace( "\xC2\xA0", ' ', $a->textContent ) ) );
			if ( '' === $text ) {
				$text = trim( $a->getAttribute( 'aria-label' ) . ' ' . $a->getAttribute( 'title' ) );
			}
			$out[] = array(
				'url'  => $url,
				'text' => SibLinks_Profile::cut( $text, 80 ),
			);
		}
		return $out;
	}

	/**
	 * Absolute address of a link to this site (www/no-www and http/https variants included), or
	 * null. A link to another port of the same host is another site.
	 */
	public static function internal_url( $href ) {
		$href = trim( (string) $href );
		if ( '' === $href || '#' === $href[0] || preg_match( '/^(mailto|tel|sms|javascript|data|ftp|whatsapp):/i', $href ) ) {
			return null;
		}
		$home = wp_parse_url( home_url( '/' ) );
		if ( empty( $home['host'] ) ) {
			return null;
		}
		$scheme = strtolower( $home['scheme'] ?? 'https' );
		$origin = $scheme . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		if ( str_starts_with( $href, '//' ) ) {
			$href = $scheme . ':' . $href;
		} elseif ( str_starts_with( $href, '/' ) ) {
			$href = $origin . $href;
		} elseif ( ! preg_match( '#^https?://#i', $href ) ) {
			return null; // relative to the page ("page/", "../x", "?q"): rare in content, not checked
		}
		$p = wp_parse_url( $href );
		if ( ! $p || empty( $p['host'] ) || isset( $p['user'] ) || isset( $p['pass'] ) ) {
			return null;
		}
		$host = strtolower( $p['host'] );
		$mine = strtolower( $home['host'] );
		if ( $host !== $mine && 'www.' . $host !== $mine && 'www.' . $mine !== $host ) {
			return null;
		}
		// Port: a site on a port is that port only; otherwise none or the scheme's default.
		if ( isset( $home['port'] ) ) {
			if ( (int) ( $p['port'] ?? 0 ) !== (int) $home['port'] ) {
				return null;
			}
		} elseif ( isset( $p['port'] ) ) {
			$default = 'https' === strtolower( (string) ( $p['scheme'] ?? '' ) ) ? 443 : 80;
			if ( (int) $p['port'] !== $default ) {
				return null;
			}
		}
		// Addresses of WordPress itself, feeds and searches are not pages.
		$path = (string) ( $p['path'] ?? '/' );
		$base = rtrim( (string) ( $home['path'] ?? '' ), '/' );
		$rel  = '' !== $base && str_starts_with( $path, $base ) ? substr( $path, strlen( $base ) ) : $path;
		if ( preg_match( '#(^|/)(wp-admin|wp-login\.php|wp-json|xmlrpc\.php|wp-cron\.php|wp-signup\.php|wp-activate\.php)(/|$)#i', $rel )
			|| preg_match( '#/feed/?$#i', $rel ) ) {
			return null;
		}
		$url = strtolower( $p['scheme'] ) . '://' . $host . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) . $path;
		if ( isset( $p['query'] ) && '' !== $p['query'] ) {
			$url .= '?' . $p['query'];
		}
		return $url;
	}

	/**
	 * What to do with one internal address: null (fine), a problem found here, or 'check' (ask
	 * the site in the background). Runs as a visitor (inside SibLinks_Site::index_post).
	 */
	public static function classify( $url ) {
		$id = SibLinks_Content::post_id_for_url( $url );
		if ( $id ) {
			return self::judge_target( $url, $id );
		}
		$home = home_url( '/' );
		if ( self::same_place( $url, $home ) ) {
			$why = self::redirect_reason( $url, $home );
			if ( '' === $why ) {
				return null;
			}
			return 'scheme' === $why ? array(
				'type' => 'check',
				'url'  => $url,
			) : array(
				'type'   => 'redirect',
				'url'    => $url,
				'fix'    => $home,
				'target' => 0,
			);
		}
		if ( '' !== (string) wp_parse_url( $url, PHP_URL_QUERY ) ) {
			return null; // dynamic addresses (filters, searches) that are not a page: not checked
		}
		// Uploaded files: on disk when they are there (a gallery links every image).
		$up   = wp_upload_dir( null, false );
		$bp   = rtrim( (string) wp_parse_url( (string) ( $up['baseurl'] ?? '' ), PHP_URL_PATH ), '/' );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( '' !== $bp && empty( $up['error'] ) && str_starts_with( $path, $bp . '/' ) ) {
			$rel = rawurldecode( substr( $path, strlen( $bp ) ) );
			if ( ! str_contains( $rel, '..' ) && ! str_contains( $rel, "\0" ) && file_exists( $up['basedir'] . $rel ) ) {
				return null;
			}
			// Missing here may still be served (offloaded media, a CDN): ask the site.
		}
		return array(
			'type' => 'check',
			'url'  => $url,
		);
	}

	/** A link that matched post $id: is the post there for visitors, and is this its address? */
	private static function judge_target( $url, $id ) {
		$status = get_post_status( $id );
		if ( false === $status ) {
			return array(
				'type'   => 'missing',
				'url'    => $url,
				'target' => (int) $id,
			); // ?p= of a post that does not exist
		}
		if ( 'publish' !== $status ) {
			return array(
				'type'   => 'unpublished',
				'url'    => $url,
				'status' => (string) $status,
				'target' => (int) $id,
			);
		}
		$perma = (string) get_permalink( $id );
		$why   = '' !== $perma ? self::redirect_reason( $url, $perma ) : '';
		if ( '' === $why ) {
			return null;
		}
		// http/https alone: WordPress does not redirect it, the server may. Ask the site.
		return 'scheme' === $why ? array(
			'type' => 'check',
			'url'  => $url,
		) : array(
			'type'   => 'redirect',
			'url'    => $url,
			'fix'    => $perma,
			'target' => (int) $id,
		);
	}

	/** Same host (ignoring www), path and query, ignoring the trailing slash and the scheme. */
	private static function same_place( $a, $b ) {
		$pa = wp_parse_url( $a );
		$pb = wp_parse_url( $b );
		$h  = function ( $p ) {
			return preg_replace( '/^www\./', '', strtolower( (string) ( $p['host'] ?? '' ) ) );
		};
		return $h( $pa ) === $h( $pb )
			&& rtrim( (string) ( $pa['path'] ?? '/' ), '/' ) === rtrim( (string) ( $pb['path'] ?? '/' ), '/' )
			&& (string) ( $pa['query'] ?? '' ) === (string) ( $pb['query'] ?? '' );
	}

	/**
	 * Why a link to $url reaches $perma only through a redirect: 'host' (www), 'scheme',
	 * 'query' (?p=123), 'slash', or '' (it does not). Pages of a post (/2/), language prefixes and
	 * other paths WordPress serves directly are not judged.
	 */
	public static function redirect_reason( $url, $perma ) {
		$u = wp_parse_url( $url );
		$p = wp_parse_url( $perma );
		if ( ! $u || ! $p ) {
			return '';
		}
		if ( strtolower( (string) ( $u['host'] ?? '' ) ) !== strtolower( (string) ( $p['host'] ?? '' ) ) ) {
			return 'host';
		}
		$uq = (string) ( $u['query'] ?? '' );
		$pq = (string) ( $p['query'] ?? '' );
		if ( '' === $pq && preg_match( '/(^|&)(p|page_id|post_type)=/', $uq ) ) {
			return 'query';
		}
		$up = rawurldecode( (string) ( $u['path'] ?? '/' ) );
		$pp = rawurldecode( (string) ( $p['path'] ?? '/' ) );
		if ( $up !== $pp ) {
			if ( '' === $uq && rtrim( $up, '/' ) === rtrim( $pp, '/' ) ) {
				return 'slash';
			}
			return '';
		}
		if ( strtolower( (string) ( $u['scheme'] ?? '' ) ) !== strtolower( (string) ( $p['scheme'] ?? '' ) ) ) {
			return 'scheme';
		}
		return '';
	}

	// ------------------------------------------------------------- background requests

	public static function has_pending() {
		return '1' === get_option( self::MORE, '' );
	}

	/**
	 * Request a few addresses that do not match a page. Same host only, redirects not followed,
	 * within a time budget; each answer is saved at once. Nothing is judged unless the site
	 * answers correctly for a page that surely exists.
	 */
	public static function verify_batch( $limit = self::PER_RUN ) {
		if ( ! self::has_pending() ) {
			return;
		}
		if ( ! self::loopback_ok() ) {
			return; // checked again later (loopback_ok() decides when)
		}
		$todo  = array();
		$cache = self::cache();
		foreach ( self::rows( true ) as $row ) {
			foreach ( $row['links'] as $l ) {
				if ( 'check' === ( $l['type'] ?? '' ) && ! self::fresh( $cache, $l['url'] ) ) {
					$todo[ $l['url'] ] = true;
				}
			}
		}
		$todo  = array_keys( $todo );
		$start = microtime( true );
		$done  = 0;
		$retry = false; // addresses with no answer yet, to ask again in a later run
		foreach ( $todo as $url ) {
			if ( $done >= $limit || microtime( true ) - $start > self::BUDGET ) {
				break;
			}
			$old      = self::cache()[ md5( $url ) ] ?? array();
			$res      = self::request( $url );
			$res['t'] = time();
			$res['n'] = 0 === $res['c'] ? (int) ( $old['n'] ?? 0 ) + 1 : 0;
			self::store( $url, $res ); // saved at once: a run cut short keeps what it did
			$retry = $retry || ( 0 === $res['c'] && $res['n'] < self::GIVE_UP );
			++$done;
		}
		update_option( self::MORE, ( count( $todo ) > $done || $retry ) ? '1' : '', false );
		self::forget_report();
	}

	/**
	 * Can this site request its own pages? The newest published page must answer 200. Asked
	 * again after a day when it could, after an hour when it could not.
	 */
	private static function loopback_ok() {
		$s = get_option( self::LOOPBACK, array() );
		if ( is_array( $s ) && isset( $s['ok'], $s['t'] ) && time() - (int) $s['t'] < ( $s['ok'] ? DAY_IN_SECONDS : HOUR_IN_SECONDS ) ) {
			return (bool) $s['ok'];
		}
		$ok    = false;
		$probe = get_posts(
			array(
				'post_type'      => SibLinks_Site::types(),
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'has_password'   => false,
				'fields'         => 'ids',
			)
		);
		// A page, or else the home page, must answer 200 (a slow or redirecting page alone is not proof).
		foreach ( array_filter( array( $probe ? (string) get_permalink( $probe[0] ) : '', home_url( '/' ) ) ) as $url ) {
			$r = self::request( $url, 10 );
			if ( 200 === $r['c'] ) {
				$ok = true;
				break;
			}
		}
		update_option(
			self::LOOPBACK,
			array(
				'ok' => $ok,
				't'  => time(),
			),
			false
		);
		return $ok;
	}

	/** Whether the last self-request test failed (shown on the screen instead of "waiting"). */
	public static function loopback_failed() {
		$s = get_option( self::LOOPBACK, array() );
		return is_array( $s ) && isset( $s['ok'] ) && ! $s['ok'];
	}

	/** @return array{c:int, l:string} HTTP code (0 = no answer) and redirect target. */
	private static function request( $url, $timeout = 5 ) {
		$args = array(
			'timeout'             => $timeout,
			'redirection'         => 0,
			'limit_response_size' => 4096,
			'user-agent'          => 'Mozilla/5.0 (compatible; SibLinks link check)',
		);
		$res  = wp_safe_remote_head( $url, $args );
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		if ( in_array( $code, array( 404, 405, 501 ), true ) ) {
			// Some servers or routes do not answer HEAD as they answer a visit: ask with a short GET.
			$res  = wp_safe_remote_get( $url, $args );
			$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		}
		$loc = '';
		if ( $code >= 300 && $code < 400 ) {
			$h   = wp_remote_retrieve_header( $res, 'location' );
			$loc = is_array( $h ) ? (string) reset( $h ) : (string) $h;
			if ( '' !== $loc && ! preg_match( '#^https?://#i', $loc ) ) {
				$loc = WP_Http::make_absolute_url( $loc, $url );
			}
			$loc = esc_url_raw( $loc, array( 'http', 'https' ) );
		}
		return array(
			'c' => $code,
			'l' => $loc,
		);
	}

	private static function cache() {
		wp_cache_delete( self::CACHE, 'options' );
		$c = get_option( self::CACHE, array() );
		return is_array( $c ) ? $c : array();
	}

	/** Save one answer; when the cache is full, drop expired answers first, then the oldest. */
	private static function store( $url, array $entry ) {
		$cache                = self::cache();
		$cache[ md5( $url ) ] = $entry;
		if ( count( $cache ) > self::CACHE_MAX ) {
			foreach ( $cache as $k => $e ) {
				if ( ! is_array( $e ) || time() - (int) ( $e['t'] ?? 0 ) > WEEK_IN_SECONDS ) {
					unset( $cache[ $k ] );
				}
			}
			if ( count( $cache ) > self::CACHE_MAX ) {
				uasort(
					$cache,
					function ( $a, $b ) {
						return (int) $b['t'] - (int) $a['t'];
					}
				);
				$cache = array_slice( $cache, 0, self::CACHE_MAX, true );
			}
		}
		update_option( self::CACHE, $cache, false );
	}

	/**
	 * An answer recent enough: a week when fine, two days when not, an hour when there was none.
	 * After GIVE_UP runs without an answer the address is left alone (until a rescan).
	 */
	private static function fresh( array $cache, $url ) {
		$e = $cache[ md5( $url ) ] ?? null;
		if ( ! is_array( $e ) ) {
			return false;
		}
		$code = (int) $e['c'];
		if ( 0 === $code && (int) ( $e['n'] ?? 0 ) >= self::GIVE_UP ) {
			return true;
		}
		$ttl = 0 === $code ? HOUR_IN_SECONDS : ( $code >= 200 && $code < 300 ? WEEK_IN_SECONDS : 2 * DAY_IN_SECONDS );
		return time() - (int) $e['t'] < $ttl;
	}

	/**
	 * Published pages (of the chosen types) with links to look at: array of array( id, links ).
	 * With $checks_only, only pages that have addresses to request.
	 */
	private static function rows( $checks_only = false ) {
		global $wpdb;
		$types = SibLinks_Site::types();
		if ( ! $types ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$args = array_merge( array( self::META ), $types );
		$like = '';
		if ( $checks_only ) {
			$like   = ' AND m.meta_value LIKE %s';
			$args[] = '%' . $wpdb->esc_like( '"check"' ) . '%';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $in and $like hold placeholders only; a one-off read of post meta with no WordPress API. the SQL fragment holds only placeholders and integers; every value goes through prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_status = 'publish' AND p.post_type IN ($in){$like} ORDER BY m.post_id DESC LIMIT 20000", $args ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$links = maybe_unserialize( $r['meta_value'] );
			if ( is_array( $links ) && $links ) {
				$out[] = array(
					'id'    => (int) $r['post_id'],
					'links' => $links,
				);
			}
		}
		return $out;
	}

	// ------------------------------------------------------------- report

	/**
	 * Problems found so far. What depends on another page (published or not, its address) is
	 * judged again now, so a fix on the other page shows at once.
	 *
	 * The result is kept for 10 minutes, and dropped whenever a page is scanned, an answer arrives
	 * or a page changes status or address (see forget_report()).
	 *
	 * @param bool $fresh Build it again even when a stored one exists.
	 * @param int  $max   Rows kept per list. Only the report with LIST_MAX rows is stored; a longer
	 *                    one (for the file to download) is built every time.
	 * @return array{broken:array, redirect:array, unpublished:array, counts:array, waiting:int}
	 */
	public static function report( $fresh = false, $max = self::LIST_MAX ) {
		$store = self::LIST_MAX === (int) $max;
		if ( ! $fresh && $store ) {
			$stored = get_transient( self::REPORT );
			if ( is_array( $stored ) && isset( $stored['counts'], $stored['waiting'] ) ) {
				return $stored;
			}
		}
		$cache   = self::cache();
		$rows    = self::rows();
		$out     = array(
			'broken'      => array(),
			'redirect'    => array(),
			'unpublished' => array(),
			'counts'      => array(
				'broken'      => 0,
				'redirect'    => 0,
				'unpublished' => 0,
			),
			'waiting'     => 0,
		);
		$targets = array();
		foreach ( $rows as $row ) {
			foreach ( $row['links'] as $l ) {
				if ( ! empty( $l['target'] ) ) {
					$targets[] = (int) $l['target'];
				}
			}
		}
		if ( $targets ) {
			_prime_post_caches( array_values( array_unique( $targets ) ), false, false );
		}
		$stuck = self::loopback_failed();
		foreach ( $rows as $row ) {
			foreach ( $row['links'] as $l ) {
				$item = self::judge_now( $l, $cache );
				if ( 'waiting' === $item['type'] ) {
					if ( ! $stuck ) {
						++$out['waiting'];
					}
					continue;
				}
				if ( ! isset( $out['counts'][ $item['type'] ] ) ) {
					continue; // fine now, or an answer we cannot judge
				}
				++$out['counts'][ $item['type'] ];
				if ( count( $out[ $item['type'] ] ) < (int) $max ) {
					$item['post']           = $row['id'];
					$item['text']           = (string) ( $l['text'] ?? '' );
					$item['target']         = (int) ( $l['target'] ?? 0 );
					$out[ $item['type'] ][] = $item;
				}
			}
		}
		set_transient( self::COUNTS, $out['counts'], 10 * MINUTE_IN_SECONDS );
		if ( $store ) {
			set_transient( self::REPORT, $out, 10 * MINUTE_IN_SECONDS );
		}
		if ( $out['waiting'] && ! self::has_pending() ) {
			update_option( self::MORE, '1', false ); // answers dropped from the cache: ask again
		}
		return $out;
	}

	/** One stored link, judged with what is known now. type: broken, redirect, unpublished, ok, waiting. */
	private static function judge_now( array $l, array $cache ) {
		$url  = (string) ( $l['url'] ?? '' );
		$item = array(
			'type'   => 'ok',
			'url'    => $url,
			'fix'    => '',
			'code'   => 0,
			'status' => '',
		);
		$type = (string) ( $l['type'] ?? '' );
		if ( in_array( $type, array( 'unpublished', 'redirect', 'missing' ), true ) && ! empty( $l['target'] ) ) {
			$now = self::judge_target( $url, (int) $l['target'] );
			if ( ! $now || 'check' === $now['type'] ) {
				return $item; // fixed meanwhile (published, or the address is right now)
			}
			$type = $now['type'];
			$l    = $now + $l;
			if ( 'redirect' === $type ) {
				$item['fix'] = (string) $now['fix'];
			}
			if ( 'unpublished' === $type ) {
				$item['status'] = (string) $now['status'];
			}
		} elseif ( 'redirect' === $type ) {
			$item['fix'] = (string) ( $l['fix'] ?? '' ); // the home page in another form
		}
		if ( 'missing' === $type ) {
			$item['type'] = 'broken';
			$item['code'] = 404;
			return $item;
		}
		if ( 'check' === $type ) {
			$e = $cache[ md5( $url ) ] ?? null;
			if ( ! is_array( $e ) ) {
				return array( 'type' => 'waiting' ) + $item;
			}
			$code = (int) $e['c'];
			if ( 0 === $code ) {
				return (int) ( $e['n'] ?? 0 ) >= self::GIVE_UP ? $item : array( 'type' => 'waiting' ) + $item;
			}
			if ( 404 === $code || 410 === $code ) {
				$item['type'] = 'broken';
				$item['code'] = $code;
			} elseif ( 301 === $code || 308 === $code ) {
				$item['type'] = 'redirect';
				$item['code'] = $code;
				$item['fix']  = (string) $e['l'];
				// The first hop may redirect again (an old address of a renamed page): give the page's own address.
				$to = '' !== $item['fix'] ? SibLinks_Content::post_id_for_url( $item['fix'] ) : 0;
				if ( $to && 'publish' === get_post_status( $to ) ) {
					$item['fix'] = (string) get_permalink( $to );
				}
			} else {
				return $item; // fine, a temporary redirect (login, language), or an answer we cannot judge
			}
			// A page may have been created at that address since the answer: then it is fine.
			$id = SibLinks_Content::post_id_for_url( $url );
			if ( $id && 'publish' === get_post_status( $id ) && '' === self::redirect_reason( $url, (string) get_permalink( $id ) ) ) {
				return array( 'type' => 'ok' ) + $item;
			}
			return $item;
		}
		$item['type'] = $type;
		return $item;
	}

	/**
	 * The links of one page that go through a redirect and whose right address is known, judged
	 * now: stored address => right address. Used by "Fix" (SibLinks_Fix), never trusted from the browser.
	 *
	 * @return array<string, string>
	 */
	public static function page_redirects( $post_id ) {
		$links = get_post_meta( (int) $post_id, self::META, true );
		if ( ! is_array( $links ) || 'publish' !== get_post_status( (int) $post_id ) ) {
			return array();
		}
		$cache = self::cache();
		$out   = array();
		foreach ( $links as $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$item = self::judge_now( $l, $cache );
			if ( 'redirect' === $item['type'] && '' !== $item['fix'] && $item['fix'] !== $item['url'] ) {
				$out[ $item['url'] ] = $item['fix'];
			}
		}
		return $out;
	}

	/** Links to fix, for the dashboard card (counted at most every 10 minutes). */
	public static function problem_count() {
		$c = get_transient( self::COUNTS );
		if ( ! is_array( $c ) ) {
			$c = self::report()['counts'];
		}
		return (int) array_sum( $c );
	}

	// ------------------------------------------------------------- screen

	public static function url() {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	public static function ajax_rescan() {
		if ( ! check_ajax_referer( 'siblinks_admin', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'This page has been open too long. Reload the page and try again.', 'siblinks' ) ), 403 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Only the site admin can start a new scan.', 'siblinks' ) ), 403 );
		}
		self::clear_cache();
		SibLinks_Site::reindex();
		wp_send_json_success( array( 'message' => __( 'The scan started again. The lists fill in gradually; you can come back to this page later.', 'siblinks' ) ) );
	}

	public static function status_label( $status ) {
		$labels = array(
			'draft'   => __( 'Draft', 'siblinks' ),
			'pending' => __( 'Pending review', 'siblinks' ),
			'future'  => __( 'Scheduled', 'siblinks' ),
			'private' => __( 'Private', 'siblinks' ),
			'trash'   => __( 'In the trash', 'siblinks' ),
		);
		return $labels[ $status ] ?? __( 'Not published', 'siblinks' );
	}

	/** Addresses with Hebrew are stored encoded (%d7%9e...): shown as letters. Copying keeps the stored form. */
	private static function readable( $url ) {
		$d = rawurldecode( (string) $url );
		return function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $d, 'UTF-8' ) ? (string) $url : $d;
	}

	const SCREEN_PAGES = 20; // pages (with all their links) per screen

	private static function tabs() {
		return array(
			'broken'      => __( 'Broken links', 'siblinks' ),
			'redirect'    => __( 'Through a redirect', 'siblinks' ),
			'unpublished' => __( 'To unpublished pages', 'siblinks' ),
			'dead'        => __( 'Pages without outgoing links', 'siblinks' ),
		);
	}

	private static function tab_url( $tab, array $extra = array() ) {
		return add_query_arg( array_merge( array( 'tab' => $tab ), $extra ), self::url() );
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filters
		$tab    = sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) );
		$search = trim( sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ) );
		$paged  = max( 1, absint( $_GET['paged'] ?? 1 ) );
		// phpcs:enable
		$idx   = SibLinks_Site::index_progress();
		$r     = self::report();
		$dead  = $idx['done'] ? SibLinks_Site::dead_ends( 1 ) : array( 'count' => null );
		$admin = current_user_can( 'manage_options' );
		$total = array_sum( $r['counts'] );
		$count = array(
			'broken'      => $r['counts']['broken'],
			'redirect'    => $r['counts']['redirect'],
			'unpublished' => $r['counts']['unpublished'],
			'dead'        => $dead['count'],
		);
		if ( ! isset( self::tabs()[ $tab ] ) ) {
			$tab = 'broken';
			foreach ( array( 'broken', 'redirect', 'unpublished', 'dead' ) as $k ) {
				if ( $count[ $k ] ) {
					$tab = $k;
					break;
				}
			}
		}
		?>
		<div class="wrap siblinks-wrap">
		<div class="siblinks-page">
			<div class="siblinks-head">
				<div class="siblinks-head-main">
					<h1><?php esc_html_e( 'Link health', 'siblinks' ); ?></h1>
					<p class="siblinks-head-sub">
						<span><?php esc_html_e( 'Internal links in the content that are worth fixing. The scan runs in the background on your site, and it is free.', 'siblinks' ); ?></span>
					</p>
				</div>
				<div class="siblinks-head-side">
					<span class="siblinks-pill<?php echo $total ? ' is-low' : ''; ?>"><?php echo esc_html( $total ? self::to_fix( $total ) : __( 'No links to fix', 'siblinks' ) ); ?></span>
					<?php if ( $admin ) : ?>
						<button type="button" class="button" id="siblinks-health-rescan"><?php esc_html_e( 'Scan again', 'siblinks' ); ?></button>
					<?php endif; ?>
				</div>
			</div>

			<?php if ( ! $idx['done'] || $r['waiting'] ) : ?>
				<p class="siblinks-scan-note" role="status">
					<?php
					if ( ! $idx['done'] ) {
						/* translators: 1: number of pages scanned so far, 2: number of pages on the site. */
						echo esc_html( sprintf( _n( 'Scanning the site: %1$s of %2$s page. The lists fill in gradually.', 'Scanning the site: %1$s of %2$s pages. The lists fill in gradually.', (int) $idx['total'], 'siblinks' ), number_format_i18n( $idx['indexed'] ), number_format_i18n( $idx['total'] ) ) );
					} else {
						/* translators: %s: number of links still being checked. */
						echo esc_html( sprintf( _n( '%s more link is being checked in the background.', '%s more links are being checked in the background.', (int) $r['waiting'], 'siblinks' ), number_format_i18n( $r['waiting'] ) ) );
					}
					?>
				</p>
			<?php endif; ?>
			<?php self::fixed_notice(); ?>
			<p class="siblinks-scan-note" id="siblinks-health-msg" role="status" aria-live="polite" hidden></p>
			<?php if ( self::loopback_failed() ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'The site cannot reach itself, so links to addresses that are not pages (for example files, categories or old addresses) cannot be checked here. The rest of the scan works. We will try again in an hour. If this goes on, check "Site Health" in the WordPress tools.', 'siblinks' ); ?></p></div>
			<?php endif; ?>
			<p class="screen-reader-text" id="siblinks-health-live" role="status" aria-live="polite"></p>

			<nav class="nav-tab-wrapper siblinks-tabs" aria-label="<?php esc_attr_e( 'Kinds of links to fix', 'siblinks' ); ?>">
				<?php foreach ( self::tabs() as $key => $label ) : ?>
					<a href="<?php echo esc_url( self::tab_url( $key ) ); ?>" class="nav-tab<?php echo $key === $tab ? ' nav-tab-active' : ''; ?>" <?php echo $key === $tab ? 'aria-current="page"' : ''; ?>>
						<?php echo esc_html( $label ); ?>
						<?php if ( null !== $count[ $key ] ) : ?>
							<span class="siblinks-count<?php echo $count[ $key ] && 'dead' !== $key ? ' is-warn' : ''; ?>"><?php echo esc_html( number_format_i18n( $count[ $key ] ) ); ?></span>
						<?php endif; ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<div class="siblinks-tab-body">
				<?php
				if ( 'dead' === $tab ) {
					self::tab_dead( $idx, $search, $paged );
				} else {
					self::tab_links( $tab, $r, $idx, $search, $paged );
				}
				?>
			</div>
		</div>
		</div>
		<?php
	}

	private static function intro( $tab ) {
		$text = array(
			'broken'      => __( 'The address does not exist, and a visitor who clicks lands on an error page. Fix the link or remove it.', 'siblinks' ),
			'redirect'    => __( 'The link works, but first goes through another address. This slows the visitor down and weakens the link. Click "Fix" and we replace it in the page with the right address shown next to it, or copy the address and fix it yourself.', 'siblinks' ),
			'unpublished' => __( 'The page it links to is not published yet (for example a draft, pending review, scheduled, private or in the trash). Visitors land on an error page. Publish the page or fix the link.', 'siblinks' ),
			'dead'        => __( 'The content of these pages has no link to any other page or post on the site. A link or two help visitors keep reading, and help Google understand the site.', 'siblinks' ),
		);
		echo '<p class="siblinks-tab-intro">' . esc_html( $text[ $tab ] ) . '</p>';
	}

	/** Search box and pagination (the same look as the links dashboard). */
	private static function toolbar( $tab, $search, $paged, $pages, $total_label, $top = true ) {
		?>
		<div class="siblinks-toolbar<?php echo $top ? '' : ' is-bottom'; ?>">
			<?php if ( $top ) : ?>
				<form method="get" class="siblinks-search" role="search">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
					<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">
					<label class="screen-reader-text" for="siblinks-hsearch-<?php echo esc_attr( $tab ); ?>"><?php esc_html_e( 'Search for a page on the list', 'siblinks' ); ?></label>
					<input type="search" id="siblinks-hsearch-<?php echo esc_attr( $tab ); ?>" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search by page title', 'siblinks' ); ?>">
					<button type="submit" class="button"><?php esc_html_e( 'Search', 'siblinks' ); ?></button>
					<?php if ( '' !== $search ) : ?>
						<a href="<?php echo esc_url( self::tab_url( $tab ) ); ?>"><?php esc_html_e( 'Clear', 'siblinks' ); ?></a>
					<?php endif; ?>
				</form>
				<?php SibLinks_Export::button( 'health-' . $tab, $search ); ?>
			<?php endif; ?>
			<?php if ( $pages > 1 ) : ?>
				<div class="siblinks-pager">
					<span class="siblinks-muted"><?php echo esc_html( $total_label ); ?></span>
					<?php
					echo wp_kses_post(
						paginate_links(
							array(
								'base'      => add_query_arg( 'paged', '%#%', self::tab_url( $tab, '' !== $search ? array( 's' => rawurlencode( $search ) ) : array() ) ),
								'format'    => '',
								'current'   => $paged,
								'total'     => $pages,
								'prev_text' => __( 'Previous', 'siblinks' ),
								'next_text' => __( 'Next', 'siblinks' ),
								'mid_size'  => 1,
							)
						)
					);
					?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/** "3 links to fix". */
	private static function to_fix( $n ) {
		/* translators: %s: number of links. */
		return sprintf( _n( '%s link to fix', '%s links to fix', (int) $n, 'siblinks' ), number_format_i18n( (int) $n ) );
	}

	private static function empty_state( $text ) {
		echo '<div class="siblinks-empty-box"><p>' . esc_html( $text ) . '</p></div>';
	}

	/** Links of one type, grouped by the page they are in (fix a page once, for all its links). */
	private static function tab_links( $type, array $r, array $idx, $search, $paged ) {
		self::intro( $type );
		$groups = array();
		foreach ( $r[ $type ] as $item ) {
			$groups[ (int) $item['post'] ][] = $item;
		}
		if ( '' !== $search ) {
			$needle = function_exists( 'mb_strtolower' ) ? mb_strtolower( $search ) : strtolower( $search );
			$groups = array_filter(
				$groups,
				function ( $pid ) use ( $needle ) {
					$t = (string) get_the_title( $pid );
					return false !== ( function_exists( 'mb_stripos' ) ? mb_stripos( $t, $needle ) : stripos( $t, $needle ) );
				},
				ARRAY_FILTER_USE_KEY
			);
		}
		$pages = (int) ceil( count( $groups ) / self::SCREEN_PAGES );
		$links = array_sum( array_map( 'count', $groups ) );
		if ( 1 === count( $groups ) ) {
			/* translators: %s: number of links. */
			$label = sprintf( _n( '%s link in one page', '%s links in one page', $links, 'siblinks' ), number_format_i18n( $links ) );
		} else {
			/* translators: 1: number of links, 2: number of pages (more than one). */
			$label = sprintf( _n( '%1$s link in %2$s pages', '%1$s links in %2$s pages', $links, 'siblinks' ), number_format_i18n( $links ), number_format_i18n( count( $groups ) ) );
		}
		self::toolbar( $type, $search, $paged, $pages, $label );
		if ( ! $groups ) {
			if ( '' !== $search ) {
				self::empty_state( __( 'No pages with this title were found.', 'siblinks' ) );
			} elseif ( $idx['done'] && ! $r['waiting'] ) {
				$none = array(
					'broken'      => __( 'Great: no broken links were found.', 'siblinks' ),
					'redirect'    => __( 'Great: no links through a redirect were found.', 'siblinks' ),
					'unpublished' => __( 'Great: there are no links to unpublished pages.', 'siblinks' ),
				);
				self::empty_state( $none[ $type ] );
			} else {
				self::empty_state( __( 'None found yet. The scan goes on.', 'siblinks' ) );
			}
			return;
		}
		$slice = array_slice( $groups, ( $paged - 1 ) * self::SCREEN_PAGES, self::SCREEN_PAGES, true );
		echo '<div class="siblinks-groups">';
		foreach ( $slice as $pid => $items ) {
			self::group( $pid, $items, $type );
		}
		echo '</div>';
		self::toolbar( $type, $search, $paged, $pages, $label, false );
		if ( 'redirect' === $type ) {
			echo '<p class="siblinks-foot-note">' . esc_html__( '"Fix" changes only the address of the link in the page. Before the change, WordPress keeps the current version in the page\'s revisions, so it can be restored. A page that someone is editing right now is not changed.', 'siblinks' ) . '</p>';
		}
		if ( self::LIST_MAX === count( $r[ $type ] ) ) {
			/* translators: %s: number of links shown. */
			echo '<p class="siblinks-foot-note">' . esc_html( sprintf( __( 'The first %s links are shown. After you fix them, the next ones appear.', 'siblinks' ), number_format_i18n( self::LIST_MAX ) ) ) . '</p>';
		}
	}

	/** After "Fix" the screen is loaded again with the result in the address (numbers only). */
	private static function fixed_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only numbers for a notice
		if ( ! isset( $_GET['siblinks_fixed'] ) ) {
			return;
		}
		$fixed  = absint( wp_unslash( $_GET['siblinks_fixed'] ) );
		$missed = absint( wp_unslash( $_GET['siblinks_missed'] ?? 0 ) );
		// phpcs:enable
		$parts = array();
		if ( $fixed ) {
			/* translators: %s: number of links. */
			$parts[] = sprintf( _n( '%s link was fixed in the page.', '%s links were fixed in the page.', $fixed, 'siblinks' ), number_format_i18n( $fixed ) );
		}
		if ( $missed ) {
			/* translators: %s: number of links. */
			$parts[] = sprintf( _n( '%s link could not be fixed automatically, because its address is not written in the page as it is (for example inside a shortcode or a page builder). Copy the right address and fix it in the editor.', '%s links could not be fixed automatically, because their address is not written in the page as it is (for example inside a shortcode or a page builder). Copy the right address and fix them in the editor.', $missed, 'siblinks' ), number_format_i18n( $missed ) );
		}
		if ( $parts ) {
			echo '<div class="notice notice-' . ( $missed ? 'warning' : 'success' ) . ' inline"><p>' . esc_html( implode( ' ', $parts ) ) . '</p></div>';
		}
	}

	private static function group( $pid, array $items, $type ) {
		$title = SibLinks_Admin::title( $pid );
		$n     = count( $items );
		$can   = 'redirect' === $type && SibLinks_Fix::can_fix( $pid );
		$fixes = $can ? count( array_filter( $items, fn( $i ) => SibLinks_Fix::fixable( $i['fix'] ) ) ) : 0;
		?>
		<section class="siblinks-group" aria-labelledby="siblinks-g-<?php echo (int) $pid; ?>" data-post="<?php echo (int) $pid; ?>" data-revisions="<?php echo wp_revisions_enabled( get_post( $pid ) ) ? '1' : ''; ?>">
			<header class="siblinks-group-head">
				<div>
					<h3 id="siblinks-g-<?php echo (int) $pid; ?>" class="siblinks-group-title"><?php echo esc_html( $title ); ?></h3>
					<span class="siblinks-muted"><?php echo esc_html( self::to_fix( $n ) ); ?></span>
				</div>
				<div class="siblinks-group-actions">
					<a href="<?php echo esc_url( get_permalink( $pid ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View', 'siblinks' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'siblinks' ); ?></span></a>
					<?php if ( current_user_can( 'edit_post', $pid ) ) : ?>
						<a class="button button-small" href="<?php echo esc_url( SibLinks_Content::edit_url( $pid ) ); ?>"><?php esc_html_e( 'Edit the page', 'siblinks' ); ?></a>
					<?php endif; ?>
					<?php if ( $fixes > 1 ) : ?>
						<button type="button" class="button button-small button-primary siblinks-fix-all"><?php esc_html_e( 'Fix all on this page', 'siblinks' ); ?></button>
					<?php endif; ?>
				</div>
			</header>
			<ul class="siblinks-links-list">
				<?php foreach ( $items as $item ) : ?>
					<li class="siblinks-link-row">
						<div class="siblinks-link-what">
							<span class="siblinks-link-text" dir="auto"><?php echo esc_html( '' !== $item['text'] ? $item['text'] : __( '(link without text)', 'siblinks' ) ); ?></span>
							<span class="siblinks-url ltr" dir="ltr"><?php echo esc_html( self::readable( $item['url'] ) ); ?></span>
						</div>
						<div class="siblinks-link-fix">
							<?php if ( 'broken' === $type ) : ?>
								<span class="siblinks-chip is-bad"><?php echo esc_html( 410 === $item['code'] ? __( 'The address was removed', 'siblinks' ) : __( 'The address does not exist', 'siblinks' ) ); ?></span>
							<?php elseif ( 'redirect' === $type && '' !== $item['fix'] ) : ?>
								<span class="siblinks-label"><?php esc_html_e( 'The right address', 'siblinks' ); ?></span>
								<span class="siblinks-url ltr is-fix" dir="ltr"><?php echo esc_html( self::readable( $item['fix'] ) ); ?></span>
								<span class="siblinks-fix-actions">
									<?php if ( $can && SibLinks_Fix::fixable( $item['fix'] ) ) : ?>
										<button type="button" class="button button-small siblinks-fix" data-key="<?php echo esc_attr( SibLinks_Fix::key( $item['url'] ) ); ?>"><?php esc_html_e( 'Fix', 'siblinks' ); ?></button>
									<?php endif; ?>
									<button type="button" class="button button-small siblinks-copy" data-copy="<?php echo esc_attr( $item['fix'] ); ?>"><?php esc_html_e( 'Copy address', 'siblinks' ); ?></button>
								</span>
							<?php elseif ( 'redirect' === $type ) : ?>
								<span class="siblinks-muted"><?php esc_html_e( 'Check where the link leads, and update it to the final address.', 'siblinks' ); ?></span>
							<?php else : ?>
								<span class="siblinks-chip is-warn"><?php echo esc_html( self::status_label( $item['status'] ) ); ?></span>
								<?php if ( ! empty( $item['target'] ) && current_user_can( 'edit_post', (int) $item['target'] ) && 'trash' !== $item['status'] ) : ?>
									<a href="<?php echo esc_url( SibLinks_Content::edit_url( (int) $item['target'] ) ); ?>"><?php esc_html_e( 'Open the page it links to', 'siblinks' ); ?></a>
								<?php endif; ?>
							<?php endif; ?>
						</div>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
	}

	private static function tab_dead( array $idx, $search, $paged ) {
		self::intro( 'dead' );
		if ( ! $idx['done'] ) {
			self::empty_state( __( 'The list appears when the scan finishes.', 'siblinks' ) );
			return;
		}
		$all = SibLinks_Site::dead_ends( 2000 ); // ids only, newest first
		$ids = $all['ids'];
		if ( '' !== $search ) {
			$ids = array_values( array_filter( $ids, fn( $id ) => SibLinks_Dashboard::title_has( $id, $search ) ) );
		}
		$pages = (int) ceil( count( $ids ) / SibLinks_Dashboard::PER_PAGE );
		/* translators: %s: number of pages. */
		self::toolbar( 'dead', $search, $paged, $pages, sprintf( __( '%s in total', 'siblinks' ), number_format_i18n( count( $ids ) ) ) );
		if ( ! $ids ) {
			self::empty_state( '' !== $search ? __( 'No pages with this title were found.', 'siblinks' ) : __( 'Great: every page has at least one link.', 'siblinks' ) );
			return;
		}
		?>
		<table class="widefat striped siblinks-table siblinks-list">
			<thead><tr><th scope="col"><?php esc_html_e( 'Page', 'siblinks' ); ?></th><th scope="col"><?php esc_html_e( 'Published', 'siblinks' ); ?></th><th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'siblinks' ); ?></span></th></tr></thead>
			<tbody>
			<?php foreach ( array_slice( $ids, ( $paged - 1 ) * SibLinks_Dashboard::PER_PAGE, SibLinks_Dashboard::PER_PAGE ) as $pid ) : ?>
				<tr>
					<td>
						<a class="siblinks-page-title" href="<?php echo esc_url( get_permalink( $pid ) ); ?>" target="_blank" rel="noopener" dir="auto"><?php echo esc_html( SibLinks_Admin::title( $pid ) ); ?></a>
						<?php if ( current_user_can( 'edit_post', $pid ) ) : ?>
							<div class="siblinks-row-links"><a href="<?php echo esc_url( SibLinks_Content::edit_url( $pid ) ); ?>"><?php esc_html_e( 'Edit', 'siblinks' ); ?></a></div>
						<?php endif; ?>
					</td>
					<td class="siblinks-muted"><?php echo esc_html( get_the_date( '', $pid ) ); ?></td>
					<td class="siblinks-actions-col">
						<?php if ( current_user_can( 'edit_post', $pid ) ) : ?>
							<a class="button" href="<?php echo esc_url( SibLinks_Admin::uses_classic( $pid ) ? SibLinks_Admin::classic_url( $pid ) : SibLinks_Admin::page_url( $pid ) ); ?>"><?php esc_html_e( 'Suggest links', 'siblinks' ); ?></a>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		self::toolbar( 'dead', $search, $paged, $pages, '', false );
		echo '<p class="siblinks-foot-note">' . esc_html__( '"Suggest links" opens the suggestions screen of the page. The check starts only when you click "Check the page", and it uses one check.', 'siblinks' ) . '</p>';
	}
}
