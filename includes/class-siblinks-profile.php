<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What a page is about, read from the content visitors see: the main heading, the section
 * headings and the first real paragraphs. Built from the rendered page (Elementor, blocks,
 * classic, page builders), so it does not depend on an SEO plugin.
 *
 * Stored in post meta on this site (never on the SibLinks server) while the link index renders each
 * page as a visitor, and refreshed when the page is saved. Used for the target summaries sent
 * with a check.
 */
class SibLinks_Profile {

	/** Meta key. A new key (not a version field) when the format changes, so old rows are rebuilt. */
	const META = '_siblinks_profile_v1';

	const H1_MAX       = 200;
	const HEADING_MAX  = 120;
	const HEADINGS_MAX = 8;
	const LEAD_MAX     = 700;

	/**
	 * Elements that are never the page's own text. Not header/footer/aside: the content area is
	 * rendered without the theme's chrome, and builders let a content section use those tags.
	 */
	const DROP_TAGS = array( 'script', 'style', 'noscript', 'template', 'svg', 'iframe', 'object', 'embed', 'nav', 'form', 'button', 'select', 'textarea', 'input' );

	/**
	 * Containers that the_content filters, blocks or builders add around the text: sharing,
	 * related posts, post lists, breadcrumbs, comments, buttons, forms. Whole class names only
	 * (never ids, which are often made from the heading text).
	 */
	const DROP_CLASSES = array(
		'sharedaddy',
		'sd-sharing',
		'sd-sharing-enabled',
		'jp-relatedposts',
		'yarpp',
		'yarpp-related',
		'crp_related',
		'related-posts',
		'related_posts',
		'relatedposts',
		'post-related',
		'share-buttons',
		'social-share',
		'social-icons',
		'screen-reader-text',
		'sr-only',
		'visually-hidden',
		'breadcrumb',
		'breadcrumbs',
		'woocommerce-breadcrumb',
		'rank-math-breadcrumb',
		'yoast-breadcrumbs',
		'comments-area',
		'comment-respond',
		'author-box',
		'about-author',
		'wp-block-buttons',
		'wp-block-button',
		'wp-block-query',
		'wp-block-latest-posts',
		'wp-block-post-template',
		'wp-block-social-links',
		'products',
		'elementor-widget-button',
		'elementor-widget-share-buttons',
		'elementor-widget-social-icons',
		'elementor-widget-form',
		'elementor-widget-posts',
		'elementor-widget-loop-grid',
		'elementor-widget-loop-carousel',
		'elementor-widget-portfolio',
		'elementor-widget-breadcrumbs',
		'elementor-widget-post-comments',
		'elementor-widget-author-box',
		'elementor-widget-post-navigation',
	);

	/** Class name prefixes of sharing plugins. */
	const DROP_PREFIX = '/^(?:addtoany|a2a_|shareaholic|heateor|swp_|sharethis|mc4wp)/i';

	const EMPTY_PROFILE = array(
		'h1'       => '',
		'headings' => array(),
		'lead'     => '',
	);

	/**
	 * Profile of a rendered page.
	 *
	 * @return array{h1:string, headings:string[], lead:string}
	 */
	public static function from_html( $html ) {
		$html = (string) $html;
		if ( '' === trim( $html ) ) {
			return self::EMPTY_PROFILE;
		}
		if ( function_exists( 'mb_scrub' ) ) {
			$html = mb_scrub( $html, 'UTF-8' ); // one bad byte would make libxml read the rest as Latin-1
		}
		// A space before block tags, so text of adjacent blocks does not run together.
		$spaced = preg_replace( '#<(/?)(p|div|li|ul|ol|h[1-6]|br|tr|td|th|section|article|header|footer|blockquote|figure|figcaption|dd|dt|table)\b#i', ' <$1$2', $html );
		$dom    = SibLinks_Content::dom( null === $spaced ? $html : $spaced );
		if ( ! $dom ) {
			return self::EMPTY_PROFILE;
		}
		self::strip_noise( $dom );

		$h1 = '';
		foreach ( $dom->getElementsByTagName( 'h1' ) as $node ) {
			$h1 = self::cut( self::text( $node ), self::H1_MAX );
			if ( '' !== $h1 ) {
				break;
			}
		}

		$xpath    = new DOMXPath( $dom );
		$headings = array();
		$seen     = array( self::key( $h1 ) => true );
		$nodes    = $xpath->query( '//h2 | //h3' );
		if ( $nodes ) {
			foreach ( $nodes as $node ) {
				$t = self::cut( self::text( $node ), self::HEADING_MAX );
				$k = self::key( $t );
				if ( '' === $t || isset( $seen[ $k ] ) || self::is_link_title( $node ) ) {
					continue;
				}
				$seen[ $k ] = true;
				$headings[] = $t;
				if ( count( $headings ) >= self::HEADINGS_MAX ) {
					break;
				}
			}
		}

		return array(
			'h1'       => $h1,
			'headings' => $headings,
			'lead'     => self::lead( $dom ),
		);
	}

	/**
	 * Profile from the stored content, for pages the index has not rendered yet.
	 * See plain_content() for how shortcodes are handled.
	 */
	public static function from_raw( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return self::EMPTY_PROFILE;
		}
		return self::from_html( self::plain_content( (string) $post->post_content ) );
	}

	/**
	 * Stored content without shortcodes, without rendering it:
	 * - layout shortcodes of page builders (WPBakery, Divi, Avada...) wrap the whole page, so only
	 *   their tags are removed and the text inside is kept;
	 * - other registered shortcodes are removed with what they enclose, as WordPress does, since
	 *   they may hide text from visitors (members only, logged in only);
	 * - tags of shortcodes that are not registered here are removed, their text kept.
	 */
	public static function plain_content( $content ) {
		$keep = function ( $tags ) {
			return array_values( array_filter( (array) $tags, array( __CLASS__, 'is_hidden_capable' ) ) );
		};
		add_filter( 'strip_shortcodes_tagnames', $keep );
		$content = strip_shortcodes( (string) $content );
		remove_filter( 'strip_shortcodes_tagnames', $keep );
		return self::strip_shortcode_tags( $content );
	}

	/** False for layout shortcodes of page builders (their content is the page itself). */
	public static function is_hidden_capable( $tag ) {
		return ! preg_match( '/^(?:vc_|et_pb_|fusion_|av_|ux_|mk_|cs_|tatsu_|themify_|thb_|trx_|cz_|bt_bb_|kc_|tm_|section_|row|col|column|one_|two_|three_|four_|five_|six_)/i', (string) $tag );
	}

	/** [vc_row][vc_column_text]Text[/vc_column_text][/vc_row] -> Text. Never crosses an HTML tag or a line. */
	public static function strip_shortcode_tags( $content ) {
		$out = preg_replace( '/\[\/?[a-zA-Z][\w-]*(?:\s[^\]<\n]{0,2000})?\/?\]/u', ' ', (string) $content );
		return null === $out ? (string) $content : $out; // PCRE failure (bad UTF-8, limits): keep the input
	}

	/** The stored profile, or one read from the stored content when the page was not rendered yet. */
	public static function get( $post_id ) {
		$p = get_post_meta( $post_id, self::META, true );
		if ( is_array( $p ) && isset( $p['lead'] ) ) {
			return wp_parse_args( $p, self::EMPTY_PROFILE );
		}
		return self::from_raw( $post_id );
	}

	/** Render-based profile for a published page (called by the link index, which already rendered it). */
	public static function save( $post_id, $rendered_html ) {
		// Shortcodes of a builder that is not loaded in this request stay in the HTML as text.
		$p = self::from_html( self::strip_shortcode_tags( (string) $rendered_html ) );
		if ( '' === $p['lead'] && ! $p['headings'] ) {
			// Nothing came out of the render (e.g. a builder that does not render here): use the stored content.
			$raw = self::from_raw( $post_id );
			$p   = array(
				'h1'       => '' !== $p['h1'] ? $p['h1'] : $raw['h1'],
				'headings' => $raw['headings'],
				'lead'     => $raw['lead'],
			);
		}
		$p['at'] = time();
		update_post_meta( $post_id, self::META, wp_slash( $p ) ); // update_post_meta() unslashes
	}

	public static function forget( $post_id ) {
		delete_post_meta( $post_id, self::META );
	}

	/**
	 * The first sentences of the lead, as a stand-in for a meta description.
	 * Whole sentences up to about $max characters.
	 */
	public static function first_sentences( $lead, $max = 300 ) {
		$lead = trim( (string) $lead );
		if ( '' === $lead ) {
			return '';
		}
		$parts = preg_split( '/(?<=[.!?\x{05C3}])\s+/u', $lead );
		$out   = '';
		foreach ( (array) $parts as $s ) {
			if ( '' !== $out && self::len( $out . ' ' . $s ) > $max ) {
				break;
			}
			$out = trim( $out . ' ' . $s );
			if ( self::len( $out ) >= 120 ) {
				break;
			}
		}
		return self::cut( $out, $max );
	}

	// ------------------------------------------------------------- internals

	private static function strip_noise( DOMDocument $dom ) {
		foreach ( self::DROP_TAGS as $tag ) {
			foreach ( iterator_to_array( $dom->getElementsByTagName( $tag ) ) as $node ) {
				if ( $node->parentNode ) {
					$node->parentNode->removeChild( $node );
				}
			}
		}
		// Two or more <article> in a page's content are cards of other posts (a post list).
		$articles = iterator_to_array( $dom->getElementsByTagName( 'article' ) );
		if ( count( $articles ) > 1 ) {
			foreach ( $articles as $node ) {
				if ( $node->parentNode ) {
					$node->parentNode->removeChild( $node );
				}
			}
		}
		$xpath = new DOMXPath( $dom );
		$nodes = $xpath->query( '//*[@class or @aria-hidden or @hidden]' );
		if ( ! $nodes ) {
			return;
		}
		$drop  = array_flip( self::DROP_CLASSES );
		$never = array(
			'screen-reader-text' => true,
			'sr-only'            => true,
			'visually-hidden'    => true,
		);
		foreach ( iterator_to_array( $nodes ) as $node ) {
			if ( ! $node->parentNode ) {
				continue; // already removed with an ancestor
			}
			$classes = preg_split( '/\s+/', strtolower( $node->getAttribute( 'class' ) ), -1, PREG_SPLIT_NO_EMPTY );
			// Hidden from visitors: always dropped.
			$hide = 'true' === $node->getAttribute( 'aria-hidden' ) || $node->hasAttribute( 'hidden' ) || array_intersect_key( array_flip( $classes ), $never );
			// Noise containers: only containers, never a heading or a paragraph itself.
			if ( ! $hide && ! in_array( strtolower( $node->nodeName ), array( 'h1', 'h2', 'h3', 'p' ), true ) ) {
				foreach ( $classes as $c ) {
					if ( isset( $drop[ $c ] ) || preg_match( self::DROP_PREFIX, $c ) ) {
						$hide = true;
						break;
					}
				}
			}
			if ( $hide ) {
				$node->parentNode->removeChild( $node );
			}
		}
	}

	/** A heading that is only a link to another page (a card title). Links to a section of this page are fine. */
	private static function is_link_title( DOMElement $node ) {
		$links = $node->getElementsByTagName( 'a' );
		if ( 1 !== $links->length || self::text( $links->item( 0 ) ) !== self::text( $node ) ) {
			return false;
		}
		$href = trim( (string) $links->item( 0 )->getAttribute( 'href' ) );
		return '' !== $href && ! str_starts_with( $href, '#' );
	}

	/**
	 * Paragraphs with real text (not a button label or a caption), up to LEAD_MAX characters.
	 * Elementor's text editor may hold text without <p>: its widget counts as a paragraph then.
	 */
	private static function lead( DOMDocument $dom ) {
		$xpath = new DOMXPath( $dom );
		$nodes = $xpath->query( "//p | //div[contains(concat(' ', normalize-space(@class), ' '), ' elementor-widget-text-editor ')][not(.//p)]" );
		$out   = '';
		foreach ( $nodes ? $nodes : array() as $node ) {
			$t = self::text( $node );
			if ( self::len( $t ) < 40 || count( preg_split( '/\s+/u', $t ) ) < 6 ) {
				continue;
			}
			$out = trim( $out . ' ' . $t );
			if ( self::len( $out ) >= self::LEAD_MAX ) {
				break;
			}
		}
		if ( '' === $out ) {
			// No real paragraphs (a thin page): the page text, without the headings already taken.
			foreach ( iterator_to_array( $xpath->query( '//h1 | //h2 | //h3 | //h4 | //h5 | //h6' ) ) as $h ) {
				if ( $h->parentNode ) {
					$h->parentNode->removeChild( $h );
				}
			}
			$body = $dom->getElementsByTagName( 'body' )->item( 0 );
			$out  = $body ? self::text( $body ) : '';
		}
		return self::cut( $out, self::LEAD_MAX );
	}

	private static function text( DOMNode $node ) {
		$t = str_replace( array( "\xC2\xA0", "\xE2\x80\x8B", "\xC2\xAD" ), array( ' ', '', '' ), (string) $node->textContent );
		return trim( (string) preg_replace( '/\s+/u', ' ', $t ) );
	}

	private static function key( $text ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	private static function len( $text ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	}

	/** Cut at a word boundary. */
	public static function cut( $text, $max ) {
		$text = trim( (string) $text );
		if ( self::len( $text ) <= $max ) {
			return $text;
		}
		$cut   = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max, 'UTF-8' ) : substr( $text, 0, $max );
		$space = function_exists( 'mb_strrpos' ) ? mb_strrpos( $cut, ' ', 0, 'UTF-8' ) : strrpos( $cut, ' ' );
		if ( false !== $space && $space > $max * 0.6 ) {
			$cut = function_exists( 'mb_substr' ) ? mb_substr( $cut, 0, $space, 'UTF-8' ) : substr( $cut, 0, $space );
		}
		return rtrim( $cut, ' ,;:-' );
	}
}
