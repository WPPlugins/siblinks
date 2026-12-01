<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finding a suggested sentence, and the words to link, in stored HTML (0.20.0).
 *
 * The PHP side of assets/textmatch.js. Suggestions come from the rendered page (after
 * wptexturize), while the database holds the HTML as it was typed, so matching runs on a
 * normalized copy of the text with a map back to byte offsets in the source:
 *   - all whitespace and invisible marks are dropped;
 *   - typographic quotes, primes and Hebrew geresh/gershayim become ' or ";
 *   - any run of dashes becomes a single "-"; "…" becomes "...".
 *
 * Unlike linkInSource() in the script, the sentence may hold inline tags and entities: the text is
 * read through the tags. The words to link themselves must still be plain text in the source, so
 * the only change ever made is one <a href> before them and one </a> after them.
 *
 * No WordPress function is called here: the class is tested on its own, with the same cases as
 * the script.
 */
class SibLinks_Textmatch {

	const IN_A   = 1; // inside a link
	const NOLINK = 2; // inside an element that must not get a link (pre, code, button…)

	/** Stands in the text for a block boundary, so a sentence never matches across two blocks. */
	const BREAK_CHAR = "\x00B";

	/** Inline tags: a sentence may run through them (a line break too). Any other tag is a boundary. */
	const INLINE = array( 'a', 'abbr', 'acronym', 'b', 'bdi', 'bdo', 'big', 'br', 'cite', 'code', 'del', 'dfn', 'em', 'font', 'i', 'img', 'ins', 'kbd', 'label', 'mark', 'q', 's', 'samp', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'time', 'tt', 'u', 'var', 'wbr' );

	/** Elements whose text never gets a link. */
	const NOLINK_TAGS = array( 'pre', 'code', 'kbd', 'samp', 'button', 'select', 'option', 'label', 'svg', 'math', 'canvas', 'audio', 'video', 'object' );

	/** Elements whose content is not text of the page. */
	const RAW = array( 'script', 'style', 'textarea', 'noscript', 'template', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'plaintext' );

	/** Elements that have no content. On any other element HTML ignores "/>", so it does not close it. */
	const VOID_TAGS = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );

	private static $sets = null;

	/** The last view() (the suggestions of one page ask about the same content). */
	private static $last = array( null, null );

	// ------------------------------------------------------------- characters

	/** UTF-8 bytes of a code point. */
	private static function utf8( $cp ) {
		if ( $cp < 0x80 ) {
			return chr( $cp );
		}
		if ( $cp < 0x800 ) {
			return chr( 0xC0 | ( $cp >> 6 ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}
		if ( $cp < 0x10000 ) {
			return chr( 0xE0 | ( $cp >> 12 ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}
		return chr( 0xF0 | ( $cp >> 18 ) ) . chr( 0x80 | ( ( $cp >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
	}

	/** The character classes of textmatch.js (SKIP, DQ, SQ, DASH), as char => true. */
	private static function sets() {
		if ( null !== self::$sets ) {
			return self::$sets;
		}
		$ranges = array(
			'skip' => array( 0x09, 0x0A, 0x0B, 0x0C, 0x0D, 0x20, 0xA0, 0xAD, 0x1680, array( 0x2000, 0x200F ), 0x2028, 0x2029, array( 0x202A, 0x202F ), 0x205F, array( 0x2066, 0x2069 ), 0x3000, 0xFEFF, 0xFFFC ),
			'dq'   => array( 0x22, 0x201C, 0x201D, 0x201E, 0x201F, 0x2033, 0x05F4, 0xAB, 0xBB ),
			'sq'   => array( 0x27, 0x2018, 0x2019, 0x201A, 0x201B, 0x2032, 0x05F3, 0x60, 0xB4 ),
			'dash' => array( 0x2D, array( 0x2010, 0x2015 ), 0x2212, 0x05BE ),
		);
		$sets   = array();
		foreach ( $ranges as $name => $list ) {
			$sets[ $name ] = array();
			foreach ( $list as $item ) {
				$from = is_array( $item ) ? $item[0] : $item;
				$to   = is_array( $item ) ? $item[1] : $item;
				for ( $cp = $from; $cp <= $to; $cp++ ) {
					$sets[ $name ][ self::utf8( $cp ) ] = true;
				}
			}
		}
		$sets['none'] = array();
		foreach ( array( array( 0xAD, 0xAD ), array( 0x200B, 0x200F ), array( 0x202A, 0x202E ), array( 0x2066, 0x2069 ), array( 0xFEFF, 0xFEFF ), array( 0xFFFC, 0xFFFC ) ) as $r ) {
			for ( $cp = $r[0]; $cp <= $r[1]; $cp++ ) {
				$sets['none'][ self::utf8( $cp ) ] = true;
			}
		}
		$sets['ellipsis'] = self::utf8( 0x2026 );
		$sets['times']    = self::utf8( 0xD7 );
		self::$sets       = $sets;
		return $sets;
	}

	/** The characters of a UTF-8 string, or null when it is not valid UTF-8. */
	public static function chars( $text ) {
		$text = (string) $text;
		if ( '' === $text ) {
			return array();
		}
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $chars ) ? $chars : null;
	}

	/**
	 * Normalize a list of characters.
	 *
	 * @param string[] $chars Characters (see chars()).
	 * @return array{0:string[],1:int[]} The normalized characters and, for each, its index in $chars.
	 */
	public static function normalize( array $chars ) {
		$sets = self::sets();
		$out  = array();
		$map  = array();
		$last = '';
		foreach ( $chars as $i => $c ) {
			if ( isset( $sets['skip'][ $c ] ) ) {
				continue;
			}
			if ( isset( $sets['dq'][ $c ] ) ) {
				$c = '"';
			} elseif ( isset( $sets['sq'][ $c ] ) ) {
				$c = "'";
			} elseif ( isset( $sets['dash'][ $c ] ) ) {
				if ( '-' === $last ) {
					continue; // "--" and "—" are the same dash
				}
				$c = '-';
			} elseif ( $c === $sets['ellipsis'] ) {
				array_push( $out, '.', '.', '.' );
				array_push( $map, $i, $i, $i );
				$last = '.';
				continue;
			} elseif ( $c === $sets['times'] ) {
				$c = 'x'; // wptexturize: 3x4 -> 3×4
			}
			$out[] = $c;
			$map[] = $i;
			$last  = $c;
		}
		return array( $out, $map );
	}

	/** Normalized text, as one string (the same as key() in the script). */
	public static function key( $text ) {
		$chars = self::chars( $text );
		if ( null === $chars ) {
			return '';
		}
		list( $norm ) = self::normalize( $chars );
		return implode( '', $norm );
	}

	/** Characters as cells of 4 bytes, so a byte search can only match whole characters. */
	private static function pack( array $chars ) {
		$out = '';
		foreach ( $chars as $c ) {
			$out .= str_pad( $c, 4, "\0" );
		}
		return $out;
	}

	/** First cell at or after $from where $needle starts in $hay (both packed), before cell $to; -1 when none. */
	private static function find( $hay, $needle, $from, $to ) {
		$n = strlen( $needle );
		if ( 0 === $n ) {
			return -1;
		}
		$pos = $from * 4;
		$max = $to * 4 - $n;
		while ( $pos <= $max ) {
			$pos = strpos( $hay, $needle, $pos );
			if ( false === $pos || $pos > $max ) {
				return -1;
			}
			if ( 0 === $pos % 4 ) {
				return intdiv( $pos, 4 );
			}
			$pos += 4 - ( $pos % 4 );
		}
		return -1;
	}

	// ------------------------------------------------------------- the text of stored HTML

	/** Index just after the ">" that closes the tag starting at $i (quoted values may hold ">"). */
	private static function tag_end( $src, $i, $len ) {
		$quote = '';
		$prev  = ''; // the last character that is not a space
		for ( $j = $i + 1; $j < $len; $j++ ) {
			$c = $src[ $j ];
			if ( '' !== $quote ) {
				if ( $c === $quote ) {
					$quote = '';
					$prev  = $c;
				}
				continue;
			}
			if ( ( '"' === $c || "'" === $c ) && '=' === $prev ) {
				$quote = $c; // as in HTML, a quote opens a value only right after "="
			} elseif ( '>' === $c ) {
				return $j + 1;
			}
			if ( ' ' !== $c && "\t" !== $c && "\n" !== $c && "\r" !== $c && "\f" !== $c ) {
				$prev = $c;
			}
		}
		return $len;
	}

	/**
	 * The text a visitor reads in stored HTML, one entry per character, with the bytes of the
	 * source each character came from. Tags, comments, scripts and styles are not text. An entity
	 * is the character it stands for, and maps to the whole entity.
	 *
	 * @param string $src HTML as stored (post content, or the HTML of one widget).
	 * @return array{chars:string[],start:int[],end:int[],flag:int[]}|null Null when $src is not valid UTF-8.
	 */
	public static function view( $src ) {
		$src = (string) $src;
		if ( $src === self::$last[0] ) {
			return self::$last[1];
		}
		$len   = strlen( $src );
		$v     = array(
			'chars' => array(),
			'start' => array(),
			'end'   => array(),
			'flag'  => array(),
		);
		$in_a  = 0;
		$nolnk = 0;
		$i     = 0;
		$break = function ( $at ) use ( &$v ) {
			$n = count( $v['chars'] );
			if ( $n && self::BREAK_CHAR === $v['chars'][ $n - 1 ] ) {
				return;
			}
			$v['chars'][] = self::BREAK_CHAR;
			$v['start'][] = $at;
			$v['end'][]   = $at;
			$v['flag'][]  = 0;
		};
		while ( $i < $len ) {
			$lt  = strpos( $src, '<', $i );
			$end = false === $lt ? $len : $lt;
			if ( $end > $i && ! self::text_run( $src, $i, $end, ( $in_a ? self::IN_A : 0 ) | ( $nolnk ? self::NOLINK : 0 ), $v ) ) {
				return null;
			}
			if ( false === $lt ) {
				break;
			}
			$i = $lt;
			if ( 0 === substr_compare( $src, '<!--', $i, 4 ) ) {
				// A comment is not text, and not a boundary either: "<!--more-->" may sit in a sentence.
				$close = strpos( $src, '-->', $i + 4 );
				$i     = false === $close ? $len : $close + 3;
				continue;
			}
			$next = $i + 1 < $len ? $src[ $i + 1 ] : '';
			if ( '' === $next || ! preg_match( '/[a-zA-Z\/!?]/', $next ) ) {
				// A "<" that opens no tag is text.
				$v['chars'][] = '<';
				$v['start'][] = $i;
				$v['end'][]   = $i + 1;
				$v['flag'][]  = ( $in_a ? self::IN_A : 0 ) | ( $nolnk ? self::NOLINK : 0 );
				++$i;
				continue;
			}
			$tag_end = self::tag_end( $src, $i, $len );
			$tag     = substr( $src, $i, $tag_end - $i );
			if ( ! preg_match( '/^<(\/?)([a-zA-Z][a-zA-Z0-9:-]*)/', $tag, $m ) ) {
				$break( $i ); // <!doctype …>, <?…>
				$i = $tag_end;
				continue;
			}
			$closing = '/' === $m[1];
			$name    = strtolower( $m[2] );
			$void    = in_array( $name, self::VOID_TAGS, true );
			if ( 'a' === $name ) {
				if ( $closing ) {
					$in_a = max( 0, $in_a - 1 );
				} elseif ( ! $void ) {
					++$in_a;
				}
			}
			if ( in_array( $name, self::NOLINK_TAGS, true ) ) {
				if ( $closing ) {
					$nolnk = max( 0, $nolnk - 1 );
				} elseif ( ! $void ) {
					++$nolnk;
				}
			}
			if ( ! in_array( $name, self::INLINE, true ) ) {
				$break( $i );
			} elseif ( 'br' === $name ) {
				// A line break separates words. Matching ignores white space, so only the text shown
				// around a sentence changes.
				$v['chars'][] = "\n";
				$v['start'][] = $i;
				$v['end'][]   = $tag_end;
				$v['flag'][]  = ( $in_a ? self::IN_A : 0 ) | ( $nolnk ? self::NOLINK : 0 );
			}
			$i = $tag_end;
			if ( ! $closing && ! $void && in_array( $name, self::RAW, true ) ) {
				// The element ends at "</name" followed by a space, "/" or ">" ("</scripts" is not its end).
				$i = preg_match( '/<\/' . $name . '[\s\/>]/i', $src, $m2, PREG_OFFSET_CAPTURE, $i ) ? $m2[0][1] : $len;
			}
		}
		self::$last = array( $src, $v );
		return $v;
	}

	/**
	 * The view, normalized and packed for searching. Kept with the last view: the suggestions of
	 * one page ask about the same content many times.
	 *
	 * @return array{0:string[],1:int[],2:string}
	 */
	private static function normalized( $src, array $v ) {
		if ( $src === self::$last[0] && isset( self::$last[2] ) ) {
			return self::$last[2];
		}
		list( $vn, $vmap ) = self::normalize( $v['chars'] );
		$out               = array( $vn, $vmap, self::pack( $vn ) );
		if ( $src === self::$last[0] ) {
			self::$last[2] = $out;
		}
		return $out;
	}

	/** Add the text of $src[$from, $to) (no "<" inside) to the view. False when it is not valid UTF-8. */
	private static function text_run( $src, $from, $to, $flag, array &$v ) {
		$i = $from;
		while ( $i < $to ) {
			$amp = strpos( $src, '&', $i );
			$end = ( false === $amp || $amp >= $to ) ? $to : $amp;
			if ( $end > $i ) {
				$chars = self::chars( substr( $src, $i, $end - $i ) );
				if ( null === $chars ) {
					return false;
				}
				$at = $i;
				foreach ( $chars as $c ) {
					$n            = strlen( $c );
					$v['chars'][] = $c;
					$v['start'][] = $at;
					$v['end'][]   = $at + $n;
					$v['flag'][]  = $flag;
					$at          += $n;
				}
			}
			if ( $end >= $to ) {
				break;
			}
			$i = $end; // at "&"
			if ( preg_match( '/^&(?:#[0-9]{1,7}|#[xX][0-9a-fA-F]{1,6}|[a-zA-Z][a-zA-Z0-9]{1,31});/', substr( $src, $i, 40 ), $m ) && $i + strlen( $m[0] ) <= $to ) {
				$decoded = html_entity_decode( $m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$chars   = $decoded !== $m[0] ? self::chars( $decoded ) : null;
				if ( $chars ) {
					foreach ( $chars as $c ) {
						$v['chars'][] = $c;
						$v['start'][] = $i;
						$v['end'][]   = $i + strlen( $m[0] );
						$v['flag'][]  = $flag;
					}
					$i += strlen( $m[0] );
					continue;
				}
			}
			$v['chars'][] = '&';
			$v['start'][] = $i;
			$v['end'][]   = $i + 1;
			$v['flag'][]  = $flag;
			++$i;
		}
		return true;
	}

	// ------------------------------------------------------------- shortcodes and blocks

	/**
	 * Is the text at [$start, $end) the content of an enclosing shortcode ([tag]…[/tag])?
	 *
	 * @param string   $src   HTML as stored.
	 * @param int      $start Byte offset.
	 * @param int      $end   Byte offset.
	 * @param string[] $tags  Names of the registered shortcodes.
	 */
	public static function inside_shortcode( $src, $start, $end, array $tags ) {
		$tags = array_filter( array_map( 'strval', $tags ), 'strlen' );
		if ( ! $tags || false === strpos( $src, '[' ) ) {
			return false;
		}
		$re = '/\[(\/?)(' . implode( '|', array_map( 'preg_quote', $tags ) ) . ')(?![\w-])[^\]]*\]/';
		if ( ! preg_match_all( $re, substr( $src, 0, $start ), $all, PREG_SET_ORDER ) ) {
			return false;
		}
		$open = array();
		foreach ( $all as $m ) {
			$open[ $m[2] ] = max( 0, ( $open[ $m[2] ] ?? 0 ) + ( '/' === $m[1] ? -1 : 1 ) );
		}
		$after = substr( $src, $end );
		foreach ( $open as $tag => $n ) {
			if ( $n > 0 && false !== strpos( $after, '[/' . $tag . ']' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The blocks that hold byte $pos of block content, outermost first.
	 *
	 * @return array<int,array{name:string,attrs:mixed}>|null Null when the content could not be read.
	 */
	public static function enclosing_blocks( $src, $pos ) {
		$before = substr( (string) $src, 0, $pos );
		if ( false === strpos( $before, '<!-- wp:' ) ) {
			return array();
		}
		$n = preg_match_all( '/<!--\s+(\/)?wp:([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)\s+(\{.*?\}\s+)?(\/)?-->/s', $before, $all, PREG_SET_ORDER );
		if ( false === $n ) {
			return null; // too large for the pattern: the caller refuses
		}
		$stack = array();
		foreach ( $all as $m ) {
			if ( '/' === ( $m[1] ?? '' ) ) {
				array_pop( $stack );
			} elseif ( '/' !== ( $m[5] ?? '' ) ) {
				$stack[] = array(
					'name'  => ( '' !== ( $m[2] ?? '' ) ? $m[2] : 'core/' ) . $m[3],
					'attrs' => '' !== trim( $m[4] ?? '' ) ? json_decode( trim( $m[4] ), true ) : null,
				);
			}
		}
		return $stack;
	}

	/** Does any string of a decoded value hold these words (ignoring the differences of normalize())? */
	public static function value_holds( $value, $words ) {
		$k = self::key( $words );
		if ( '' === $k ) {
			return false;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $v ) {
				if ( self::value_holds( $v, $words ) ) {
					return true;
				}
			}
			return false;
		}
		return is_string( $value ) && '' !== $value && false !== strpos( self::key( self::plain( $value ) ), $k );
	}

	// ------------------------------------------------------------- the text around a sentence

	/**
	 * The text before and after a sentence in the same paragraph of stored HTML, for showing the
	 * sentence in its place (0.21.0). Plain text, cut at a word.
	 *
	 * @param string $src      HTML as stored.
	 * @param string $sentence The sentence.
	 * @param int    $max      At most this many characters on each side.
	 * @return array{before:string,after:string}|null Null when the sentence is not found.
	 */
	public static function context( $src, $sentence, $max = 200 ) {
		$sc = self::chars( $sentence );
		$v  = self::view( $src );
		if ( ! $sc || null === $v ) {
			return null;
		}
		list( $vn, $vmap, $hay ) = self::normalized( (string) $src, $v );
		list( $sn )              = self::normalize( $sc );
		$p                       = $sn ? self::find( $hay, self::pack( $sn ), 0, count( $vn ) ) : -1;
		if ( $p < 0 ) {
			return null;
		}
		$a      = $vmap[ $p ];
		$b      = $vmap[ $p + count( $sn ) - 1 ];
		$chars  = $v['chars'];
		$n      = count( $chars );
		$before = array();
		// A paragraph ends at a block tag, and in content without tags at an empty line.
		$stop = max( 0, $a - 4 * $max ); // far more than is shown
		for ( $i = $a - 1; $i >= $stop && self::BREAK_CHAR !== $chars[ $i ]; $i-- ) {
			if ( "\n" === $chars[ $i ] && $i > 0 && ( "\n" === $chars[ $i - 1 ] || ( "\r" === $chars[ $i - 1 ] && $i > 1 && "\n" === $chars[ $i - 2 ] ) ) ) {
				break;
			}
			$before[] = $chars[ $i ];
		}
		$after = array();
		$stop  = min( $n, $b + 1 + 4 * $max );
		for ( $i = $b + 1; $i < $stop && self::BREAK_CHAR !== $chars[ $i ]; $i++ ) {
			if ( "\n" === $chars[ $i ] && $i + 1 < $n && ( "\n" === $chars[ $i + 1 ] || ( "\r" === $chars[ $i + 1 ] && $i + 2 < $n && "\n" === $chars[ $i + 2 ] ) ) ) {
				break;
			}
			$after[] = $chars[ $i ];
		}
		return array(
			'before' => self::cut_words( array_reverse( $before ), $max, true ),
			'after'  => self::cut_words( $after, $max, false ),
		);
	}

	/** Characters as tidy text of at most $max characters, cut at a space ($tail: keep the end). */
	private static function cut_words( array $chars, $max, $tail ) {
		$sets = self::sets();
		$out  = array();
		$gap  = false;
		foreach ( $chars as $c ) {
			if ( isset( $sets['skip'][ $c ] ) ) {
				// White space becomes one space; marks that take no room (a soft hyphen, zero-width
				// and direction marks) are dropped, so they never split a word.
				if ( strlen( $c ) < 2 || ! isset( $sets['none'][ $c ] ) ) {
					$gap = (bool) $out;
				}
				continue;
			}
			if ( $gap ) {
				$out[] = ' ';
				$gap   = false;
			}
			$out[] = $c;
		}
		if ( count( $out ) <= $max ) {
			return implode( '', $out );
		}
		$dots = self::sets()['ellipsis'];
		if ( $tail ) {
			$out = array_slice( $out, -$max );
			$cut = array_search( ' ', $out, true );
			return $dots . ' ' . implode( '', false === $cut ? $out : array_slice( $out, $cut + 1 ) );
		}
		$out  = array_slice( $out, 0, $max );
		$keys = array_keys( $out, ' ', true );
		return implode( '', $keys ? array_slice( $out, 0, end( $keys ) ) : $out ) . ' ' . $dots;
	}

	// ------------------------------------------------------------- the edit

	/**
	 * The edit that links the words in stored HTML: replace bytes [start, end) with `text`.
	 *
	 * @param string   $src        HTML as stored.
	 * @param string   $sentence   The suggested sentence (text of the rendered page).
	 * @param string   $hint       The words to link, part of the sentence.
	 * @param string   $url        Address of the link.
	 * @param string[] $shortcodes Names of the registered shortcodes.
	 * @return array{start:int,end:int,text:string,words:string}|array{error:string}
	 *         error: noHint, notFound, alreadyLink or cantApply.
	 */
	public static function link_in_source( $src, $sentence, $hint, $url, array $shortcodes = array() ) {
		$src = (string) $src;
		$hc  = self::chars( $hint );
		$sc  = self::chars( $sentence );
		if ( ! $hc ) {
			return array( 'error' => 'noHint' );
		}
		$v = self::view( $src );
		if ( null === $v || ! $sc ) {
			return array( 'error' => null === $v ? 'cantApply' : 'notFound' );
		}
		list( $vn, $vmap, $hay ) = self::normalized( $src, $v );
		list( $sn )              = self::normalize( $sc );
		list( $hn )              = self::normalize( $hc );
		if ( ! $sn ) {
			return array( 'error' => 'notFound' );
		}
		if ( ! $hn ) {
			return array( 'error' => 'noHint' );
		}
		$needle = self::pack( $sn );
		$words  = self::pack( $hn );
		$total  = count( $vn );
		$found  = false;
		$at     = -1;
		$from   = 0;
		while ( true ) {
			$p = self::find( $hay, $needle, $from, $total );
			if ( $p < 0 ) {
				break;
			}
			$found = true;
			$at    = self::find( $hay, $words, $p, $p + count( $sn ) );
			if ( $at >= 0 ) {
				break;
			}
			$from = $p + 1;
		}
		if ( ! $found ) {
			return array( 'error' => 'notFound' );
		}
		if ( $at < 0 ) {
			return array( 'error' => 'cantApply' ); // the words are not in the sentence
		}

		// The words, as characters of the view: all plain text of one run, outside a link.
		$a = $vmap[ $at ];
		$b = $vmap[ $at + count( $hn ) - 1 ];
		for ( $i = $a; $i <= $b; $i++ ) {
			if ( $v['flag'][ $i ] & self::IN_A ) {
				return array( 'error' => 'alreadyLink' );
			}
			if ( ( $v['flag'][ $i ] & self::NOLINK ) || self::BREAK_CHAR === $v['chars'][ $i ] ) {
				return array( 'error' => 'cantApply' );
			}
			if ( $i > $a && $v['start'][ $i ] !== $v['end'][ $i - 1 ] && $v['start'][ $i ] !== $v['start'][ $i - 1 ] ) {
				return array( 'error' => 'cantApply' ); // a tag between the words
			}
		}
		$start = $v['start'][ $a ];
		$end   = $v['end'][ $b ];
		$inner = substr( $src, $start, $end - $start );
		if ( '' === $inner || preg_match( '/[<>\[\]\r\n]/', $inner ) ) {
			return array( 'error' => 'cantApply' ); // a tag, a shortcode or a line break inside the words
		}
		// Inside a shortcode tag ([tag attr="…words…"], the value may hold tags): the nearest
		// bracket before the words opens one.
		for ( $i = $a - 1; $i >= 0; $i-- ) {
			if ( ']' === $v['chars'][ $i ] ) {
				break;
			}
			if ( '[' === $v['chars'][ $i ] ) {
				return array( 'error' => 'cantApply' );
			}
		}
		if ( self::inside_shortcode( $src, $start, $end, $shortcodes ) ) {
			return array( 'error' => 'cantApply' );
		}
		return array(
			'start' => $start,
			'end'   => $end,
			'words' => $inner,
			'text'  => '<a href="' . htmlspecialchars( (string) $url, ENT_COMPAT | ENT_HTML401, 'UTF-8' ) . '">' . $inner . '</a>',
		);
	}

	/** Text of a string that may hold HTML (tags removed, entities decoded). */
	private static function plain( $value ) {
		return html_entity_decode( (string) preg_replace( '/<[^>]*>/', '', (string) $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
