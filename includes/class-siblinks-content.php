<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds what is sent to the server: the full content of the page being checked,
 * and short summaries of the target pages.
 */
class SibLinks_Content {

	public static function is_elementor( $post_id ) {
		return did_action( 'elementor/loaded' )
			&& 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true );
	}

	public static function edit_url( $post_id ) {
		if ( self::is_elementor( $post_id ) ) {
			return admin_url( 'post.php?post=' . (int) $post_id . '&action=elementor' );
		}
		return get_edit_post_link( $post_id, 'raw' );
	}

	/** Rendered HTML of the page's content area. */
	public static function source_html( $post_id ) {
		$mode = SibLinks_Settings::get( 'extraction' );
		$html = '';

		if ( 'http' !== $mode ) {
			$html = self::render_locally( $post_id );
		}
		if ( 'http' === $mode || '' === trim( wp_strip_all_tags( $html ) ) ) {
			$fetched = self::fetch_rendered( $post_id );
			if ( '' !== trim( wp_strip_all_tags( $fetched ) ) ) {
				$html = $fetched;
			} elseif ( 'http' === $mode ) {
				$html = self::render_locally( $post_id ); // drafts cannot be fetched
			}
		}
		return $html;
	}

	/**
	 * The page's content as a logged-out visitor sees it (what a check sends): text only members or
	 * logged-in users see never leaves the site. The current user is restored afterwards.
	 */
	public static function visitor_html( $post_id ) {
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		try {
			return self::source_html( $post_id );
		} finally {
			wp_set_current_user( $user );
		}
	}

	/** Page HTML rendered on this server only (no HTTP request); used by the site link index. */
	public static function local_html( $post_id ) {
		return self::render_locally( $post_id );
	}

	private static function render_locally( $post_id ) {
		global $post;
		$post_obj = get_post( $post_id );
		if ( ! $post_obj ) {
			return '';
		}

		// Rendering may run inside an AJAX request: a shortcode or widget that echoes instead of
		// returning must not break the JSON answer (or spill into an admin screen).
		ob_start();
		try {
			if ( self::is_elementor( $post_id ) && class_exists( '\Elementor\Plugin' ) ) {
				try {
					$html = \Elementor\Plugin::$instance->frontend->get_builder_content( $post_id, false );
					if ( is_string( $html ) && '' !== trim( $html ) ) {
						return $html;
					}
				} catch ( \Throwable $e ) {
					// fall through to the_content
				}
			}

			$prev = $post;
			$post = $post_obj; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- set for the_content filters and restored right after.
			setup_postdata( $post_obj );
			try {
				$html = apply_filters( 'the_content', $post_obj->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter
			} finally {
				$post = $prev; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- set for the_content filters and restored right after.
				if ( $prev ) {
					setup_postdata( $prev );
				} else {
					wp_reset_postdata();
				}
			}
			return is_string( $html ) ? $html : '';
		} finally {
			ob_end_clean();
		}
	}

	/** Fetch the published page and cut out the content area. */
	private static function fetch_rendered( $post_id ) {
		if ( 'publish' !== get_post_status( $post_id ) ) {
			return '';
		}
		// Only this site's own address, no redirects: a filtered permalink must not make us fetch another host.
		$url  = get_permalink( $post_id );
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		if ( ! $url || '' === $host || strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) !== $host ) {
			return '';
		}
		$res = wp_safe_remote_get(
			$url,
			array(
				'timeout'     => 30,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return ''; // the caller falls back to rendering the content locally
		}
		$body = wp_remote_retrieve_body( $res );
		$dom  = self::dom( $body );
		if ( ! $dom ) {
			return '';
		}
		$xpath = new DOMXPath( $dom );
		foreach ( array( 'script', 'style', 'noscript', 'header', 'footer', 'nav', 'aside', 'form' ) as $tag ) {
			foreach ( iterator_to_array( $dom->getElementsByTagName( $tag ) ) as $node ) {
				$node->parentNode->removeChild( $node );
			}
		}

		$selectors = array_filter( array( SibLinks_Settings::get( 'content_selector' ), 'main', 'article', '.entry-content', 'body' ) );
		foreach ( $selectors as $sel ) {
			$query = self::selector_to_xpath( $sel );
			if ( ! $query ) {
				continue;
			}
			$nodes = $xpath->query( $query );
			if ( $nodes && $nodes->length > 0 ) {
				return $dom->saveHTML( $nodes->item( 0 ) );
			}
		}
		return '';
	}

	/** Minimal CSS -> XPath: tag, #id, .class, tag.class, tag#id. */
	public static function selector_to_xpath( $sel ) {
		$sel = trim( (string) $sel );
		if ( ! preg_match( '/^([a-z][a-z0-9]*)?(?:([#.])([A-Za-z0-9_-]+))?$/', $sel, $m ) || '' === $sel ) {
			return null;
		}
		$tag = ! empty( $m[1] ) ? $m[1] : '*';
		if ( empty( $m[2] ) ) {
			return '//' . $tag;
		}
		if ( '#' === $m[2] ) {
			return sprintf( '//%s[@id="%s"]', $tag, $m[3] );
		}
		return sprintf( '//%s[contains(concat(" ", normalize-space(@class), " "), " %s ")]', $tag, $m[3] );
	}

	public static function dom( $html ) {
		if ( '' === trim( (string) $html ) || ! class_exists( 'DOMDocument' ) ) {
			return null;
		}
		$dom  = new DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		return $dom;
	}

	/** url_to_postid(), remembered for this request (the link index and the link check ask about the same URLs). */
	public static function post_id_for_url( $url ) {
		static $memo = array();
		$url         = (string) $url;
		if ( ! array_key_exists( $url, $memo ) ) {
			if ( count( $memo ) > 2000 ) {
				$memo = array();
			}
			$memo[ $url ] = (int) url_to_postid( $url );
		}
		return $memo[ $url ];
	}

	/** IDs of internal posts the HTML already links to. */
	public static function existing_link_ids( $html ) {
		$dom = self::dom( $html );
		if ( ! $dom ) {
			return array();
		}
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		$ids  = array();
		$seen = 0;
		foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
			if ( ++$seen > 300 ) {
				break;
			}
			$href = trim( $a->getAttribute( 'href' ) );
			if ( '' === $href || str_starts_with( $href, '#' ) || str_starts_with( $href, 'mailto:' ) || str_starts_with( $href, 'tel:' ) ) {
				continue;
			}
			$host = wp_parse_url( $href, PHP_URL_HOST );
			if ( $host && strtolower( $host ) !== strtolower( (string) $home ) ) {
				continue;
			}
			if ( ! $host ) {
				$href = home_url( '/' . ltrim( $href, '/' ) );
			}
			$id = self::post_id_for_url( $href );
			if ( $id ) {
				$ids[ $id ] = true;
			}
		}
		return array_map( 'intval', array_keys( $ids ) );
	}

	/** Taxonomies that say nothing about what a page is about. */
	const SKIP_TAXONOMIES = array( 'post_format', 'language', 'post_translations', 'term_language', 'term_translations', 'product_type', 'product_visibility', 'product_shipping_class' );

	/** What the server reads of a target's excerpt (target_fields on the server): no need to send more. */
	const EXCERPT_MAX = 800;

	/**
	 * Target summaries, up to $limit: priority pages first, then pages that share a category, tag
	 * or other term with the page being checked, then the newest. On a multilingual site (Polylang,
	 * WPML) only pages in the language of the page being checked, and pages that have no language.
	 */
	public static function targets( $source_id, $limit ) {
		$types      = (array) SibLinks_Settings::get( 'post_types' );
		$excluded   = SibLinks_Settings::id_list( 'excluded_ids' );
		$excluded[] = (int) $source_id;
		// Pages the admin marked first, then cornerstone pages (0.19.0), then pages Search Console shows
		// are worth strengthening. The last two together are at most a fifth of the targets, so pages
		// related to this one are not crowded out.
		$manual    = SibLinks_Settings::id_list( 'priority_ids' );
		$auto      = array_values( array_diff( array_unique( array_merge( SibLinks_Graph::cornerstone_ids( 100 ), SibLinks_GSC::priority_ids() ) ), $manual, $excluded ) );
		$lang      = self::language( $source_id );
		$switched  = self::wpml_switch( $lang );
		$lang_args = self::language_args( $lang, null !== $switched );
		// When the language cannot be narrowed in the query, fetch more and filter after it.
		$factor = ( '' !== $lang && ! $lang_args['exact'] ) ? 3 : 1;
		$base   = array_merge(
			array(
				'post_type'     => $types,
				'post_status'   => 'publish',
				'fields'        => 'ids',
				'no_found_rows' => true,
			),
			$lang_args['args']
		);

		// The queries narrow by language when possible; this makes sure of it, query by query, so
		// the counts below are of pages that will really be sent.
		$same_lang = function ( array $found ) use ( $lang ) {
			if ( '' === $lang ) {
				return $found;
			}
			_prime_post_caches( array_map( 'intval', $found ), function_exists( 'pll_get_post_language' ), false ); // Polylang reads the language from terms
			return array_values(
				array_filter(
					array_map( 'intval', $found ),
					function ( $id ) use ( $lang ) {
						$l = self::language( $id );
						return '' === $l || $l === $lang;
					}
				)
			);
		};

		// The cap counts pages in the language of this page only (the others are dropped below anyway).
		$auto     = array_slice( $same_lang( $auto ), 0, min( max( 1, intdiv( (int) $limit, 5 ) ), SibLinks_GSC::MAX_PRIORITY ) );
		$priority = array_values( array_diff( array_unique( array_merge( $manual, $auto ) ), $excluded ) );

		$ids = array();
		try {
			if ( $priority ) {
				$args = array_merge(
					$base,
					array(
						'post__in'       => $priority,
						'orderby'        => 'post__in',
						'posts_per_page' => count( $priority ),
					)
				);
				if ( ! SibLinks_Settings::get( 'include_private' ) ) {
					$args['has_password'] = false; // pages behind a password are not sent
				}
				$ids = $same_lang( self::query( $args, $lang_args['tax'] ) );
			}
			// Then pages that share a term with the page being checked: on large sites these are the
			// likeliest relevant targets, and they must not be crowded out by newer posts.
			$remaining = $limit - count( $ids );
			$shared    = self::shared_terms_query( $source_id );
			if ( $remaining > 0 && $shared ) {
				$related = $same_lang(
					self::query(
						array_merge(
							$base,
							array(
								'post__not_in'   => array_merge( $excluded, $ids ),
								'orderby'        => 'date',
								'order'          => 'DESC',
								'posts_per_page' => $remaining * $factor,
								'has_password'   => false,
							)
						),
						$lang_args['tax'],
						$shared
					)
				);
				$ids     = array_merge( $ids, array_slice( $related, 0, $remaining ) );
			}
			$remaining = $limit - count( $ids );
			if ( $remaining > 0 ) {
				$more = $same_lang(
					self::query(
						array_merge(
							$base,
							array(
								'post__not_in'   => array_merge( $excluded, $ids ),
								'orderby'        => 'date',
								'order'          => 'DESC',
								'posts_per_page' => $remaining * $factor,
								'has_password'   => false,
							)
						),
						$lang_args['tax']
					)
				);
				$ids  = array_merge( $ids, array_slice( $more, 0, $remaining ) );
			}
		} finally {
			self::wpml_restore( $switched );
		}

		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		// Term caches only where the language is a term (Polylang); meta for the SEO fields and profiles.
		_prime_post_caches( $ids, function_exists( 'pll_get_post_language' ), true );

		$ids = array_slice( $ids, 0, max( 0, (int) $limit ) );

		self::prime_aioseo( $ids );
		$priority_set = array_flip( $priority );
		$out          = array();
		foreach ( $ids as $id ) {
			$out[] = self::summary( (int) $id, isset( $priority_set[ $id ] ) );
		}
		return $out;
	}

	/** get_posts() with the language clause and an optional extra tax_query, both required. */
	private static function query( array $args, $lang_tax, $extra_tax = null ) {
		$tax = array_values( array_filter( array( $lang_tax, $extra_tax ) ) );
		if ( $tax ) {
			// Always AND at the top: with a top-level OR on its taxonomy, Polylang would set its own language filter.
			$args['tax_query'] = array_merge( array( 'relation' => 'AND' ), $tax ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- needed to keep targets in the same language; limited by posts_per_page.
		}
		return get_posts( $args );
	}

	// ------------------------------------------------------------- languages (Polylang, WPML)

	/** Language slug of a post on a multilingual site, '' when there is none or it is unknown. */
	public static function language( $post_id ) {
		if ( function_exists( 'pll_get_post_language' ) ) {
			$l = pll_get_post_language( (int) $post_id, 'slug' );
			return is_string( $l ) ? $l : '';
		}
		if ( has_filter( 'wpml_post_language_details' ) ) {
			$d = apply_filters( 'wpml_post_language_details', null, (int) $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API
			return is_array( $d ) && ! empty( $d['language_code'] ) ? (string) $d['language_code'] : '';
		}
		return '';
	}

	/** Two-letter language of a post for the server ("he"), from its locale; '' when unknown. */
	public static function language_code( $post_id ) {
		$locale = '';
		if ( function_exists( 'pll_get_post_language' ) ) {
			$l      = pll_get_post_language( (int) $post_id, 'locale' );
			$locale = is_string( $l ) ? $l : '';
		} elseif ( has_filter( 'wpml_post_language_details' ) ) {
			$d      = apply_filters( 'wpml_post_language_details', null, (int) $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API
			$locale = is_array( $d ) ? (string) ( $d['locale'] ?? $d['language_code'] ?? '' ) : '';
		}
		return strtolower( substr( $locale, 0, 2 ) );
	}

	/**
	 * How to limit the target queries to one language.
	 * - Polylang: an explicit clause on its "language" taxonomy (this language, or no language at
	 *   all), and 'lang' => '' so Polylang adds no filter of its own. Its 'lang' parameter alone
	 *   would drop pages without a language (types it does not translate).
	 * - WPML: its own query filter, for the language switched to in wpml_switch().
	 *
	 * @return array{args:array, tax:array|null, exact:bool}
	 */
	private static function language_args( $lang, $wpml_switched ) {
		$none = array(
			'args'  => array(),
			'tax'   => null,
			'exact' => false,
		);
		if ( '' === $lang ) {
			// A page without a language: all languages. With Polylang, say so, or in its front-end
			// mode (our AJAX) it would filter by the visitor's language.
			if ( function_exists( 'pll_get_post_language' ) ) {
				$none['args'] = array( 'lang' => '' );
			}
			return $none;
		}
		if ( function_exists( 'pll_get_post_language' ) && taxonomy_exists( 'language' ) ) {
			return array(
				'args'  => array( 'lang' => '' ), // set, so Polylang adds no filter; '' (not 'all', which it removes and then translates post__in)
				'tax'   => array(
					'relation' => 'OR',
					array(
						'taxonomy' => 'language',
						'field'    => 'slug',
						'terms'    => array( $lang ),
					),
					array(
						'taxonomy' => 'language',
						'operator' => 'NOT EXISTS',
					),
				),
				'exact' => true,
			);
		}
		if ( $wpml_switched ) {
			return array(
				'args'  => array( 'suppress_filters' => false ),
				'tax'   => null,
				'exact' => true,
			);
		}
		return $none;
	}

	/** WPML: make $lang the current language for the target queries. Returns the language to go back to. */
	private static function wpml_switch( $lang ) {
		if ( '' === $lang || function_exists( 'pll_get_post_language' ) || ! has_action( 'wpml_switch_language' ) ) {
			return null;
		}
		$prev = apply_filters( 'wpml_current_language', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API
		if ( ! is_string( $prev ) || '' === $prev ) {
			return null;
		}
		do_action( 'wpml_switch_language', $lang ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API
		return $prev;
	}

	private static function wpml_restore( $prev ) {
		if ( is_string( $prev ) && '' !== $prev ) {
			do_action( 'wpml_switch_language', $prev ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API
		}
	}

	/** tax_query matching any public term of the source post (categories, tags, product categories...), or null. */
	private static function shared_terms_query( $post_id ) {
		$clauses = array( 'relation' => 'OR' );
		foreach ( get_object_taxonomies( get_post_type( $post_id ), 'objects' ) as $tax ) {
			if ( empty( $tax->public ) || in_array( $tax->name, self::SKIP_TAXONOMIES, true ) || str_starts_with( $tax->name, 'pa_' ) ) {
				continue; // pa_*: WooCommerce attributes (color, size) relate unrelated products
			}
			$terms = wp_get_post_terms( $post_id, $tax->name, array( 'fields' => 'ids' ) );
			if ( is_wp_error( $terms ) || ! $terms ) {
				continue;
			}
			if ( 'category' === $tax->name ) {
				// "Uncategorized" says nothing about relatedness
				$terms = array_values( array_diff( $terms, array( (int) get_option( 'default_category' ) ) ) );
			}
			if ( $terms ) {
				$clauses[] = array(
					'taxonomy' => $tax->name,
					'field'    => 'term_id',
					'terms'    => array_slice( array_map( 'intval', $terms ), 0, 20 ),
				);
			}
		}
		return count( $clauses ) > 1 ? $clauses : null;
	}

	// ------------------------------------------------------------- summaries

	/** Text from a database field (may hold tags and entities). */
	private static function clean( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		return self::squash( $text );
	}

	/** Text that is already plain (the profile): only whitespace is normalized. */
	private static function squash( $text ) {
		return trim( (string) preg_replace( '/\s+/u', ' ', (string) $text ) );
	}

	private static function lower( $text ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/**
	 * What the page is about, the same way on every site:
	 * - title and h1 (the h1 from the rendered page, when it differs from the title);
	 * - description: the SEO plugin's meta description, else the excerpt the site wrote
	 *   (WooCommerce: the short description), else the first sentences of the page;
	 * - focus keyword when an SEO plugin has one;
	 * - excerpt: a few section headings and the page's opening text (without the part already
	 *   used as the description), up to what the server reads.
	 */
	public static function summary( $id, $is_priority = false ) {
		$post    = get_post( $id );
		$seo     = self::seo_meta( $id );
		$profile = SibLinks_Profile::get( $id );

		$title = self::clean( get_the_title( $id ) );
		$h1    = self::squash( $profile['h1'] );
		if ( self::lower( $h1 ) === self::lower( $title ) ) {
			$h1 = '';
		}
		$lead = self::squash( $profile['lead'] );

		$desc = $seo['description'];
		if ( '' === $desc && $post ) {
			$desc = self::clean( $post->post_excerpt );
		}
		if ( '' === $desc ) {
			$desc = SibLinks_Profile::first_sentences( $lead );
			if ( '' !== $desc && str_starts_with( $lead, $desc ) ) {
				$lead = ltrim( substr( $lead, strlen( $desc ) ) ); // not the same text twice
			}
		}

		$headings = array();
		$used     = 0;
		foreach ( (array) $profile['headings'] as $h ) {
			$h = rtrim( self::squash( $h ), '.:;,' );
			if ( '' === $h ) {
				continue;
			}
			$used += strlen( $h );
			if ( count( $headings ) >= 6 || $used > 600 ) { // bytes: about 300 Hebrew characters
				break;
			}
			$headings[] = $h;
		}
		$body = trim( ( $headings ? implode( '. ', $headings ) . '. ' : '' ) . $lead );
		if ( '' === $body && '' === $desc && $post ) {
			// Last resort: the stored text without shortcodes.
			$body = wp_trim_words( self::clean( SibLinks_Profile::plain_content( $post->post_content ) ), 60, '' );
		}

		return array(
			'id'            => $id,
			'url'           => get_permalink( $id ),
			'title'         => $title,
			'h1'            => $h1,
			'description'   => $desc,
			'focus_keyword' => $seo['focus'],
			'excerpt'       => SibLinks_Profile::cut( $body, self::EXCERPT_MAX ),
			'priority'      => $is_priority ? 'money' : 'normal',
		);
	}

	/**
	 * The SEO plugins we read, each with its template variables (not text, removed).
	 * Active plugins are read first, so a value left behind by a plugin that was replaced
	 * does not win over the current one.
	 */
	private static function seo_sources() {
		$yoast   = '/%%[^%\s]+%%/';                                    // %%title%%, %%cf_my-field%%
		$rank    = '/%[a-z_][\w-]*(?:\([^%()]*\))?%/i';                // %title%, %customfield(price)%, %date(Y)%
		$sources = array(
			'yoast'    => array( defined( 'WPSEO_VERSION' ), '_yoast_wpseo_metadesc', '_yoast_wpseo_focuskw', false, $yoast ),
			'rankmath' => array( defined( 'RANK_MATH_VERSION' ), 'rank_math_description', 'rank_math_focus_keyword', true, $rank ),
			'seopress' => array( defined( 'SEOPRESS_VERSION' ), '_seopress_titles_desc', '_seopress_analysis_target_kw', true, $yoast ),
			'tsf'      => array( defined( 'THE_SEO_FRAMEWORK_VERSION' ), '_genesis_description', '', false, null ),
		);
		uasort(
			$sources,
			function ( $a, $b ) {
				return (int) $b[0] - (int) $a[0]; // active first; stable order otherwise (PHP 8)
			}
		);
		return $sources;
	}

	/**
	 * Meta description and focus keyword from the common SEO plugins: Yoast, Rank Math, SEOPress,
	 * The SEO Framework (description only), All in One SEO. Active plugins first.
	 *
	 * @return array{description:string, focus:string}
	 */
	public static function seo_meta( $id ) {
		$desc  = '';
		$focus = '';
		$aio   = function_exists( 'aioseo' );
		if ( $aio ) {
			$a     = self::aioseo( $id );
			$desc  = $a['description'];
			$focus = $a['focus'];
		}
		foreach ( self::seo_sources() as $s ) {
			if ( '' !== $desc && '' !== $focus ) {
				break;
			}
			list( , $desc_key, $focus_key, $list, $vars ) = $s;
			if ( '' === $desc ) {
				$desc = self::template_text( get_post_meta( $id, $desc_key, true ), $vars );
			}
			if ( '' === $focus && '' !== $focus_key ) {
				$f = (string) get_post_meta( $id, $focus_key, true );
				if ( $list ) {
					$f = explode( ',', $f )[0];
				}
				$focus = self::template_text( $f, $vars );
			}
		}
		return array(
			'description' => $desc,
			'focus'       => $focus,
		);
	}

	/** A field that may hold template variables: tags and entities out, variables out, whitespace normalized. */
	private static function template_text( $value, $vars ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' );
		if ( $vars ) {
			$text = (string) preg_replace( $vars, ' ', $text );
		}
		return self::squash( $text );
	}

	/** @var array|null post_id => row of All in One SEO's table (null = not loaded). */
	private static $aioseo_rows = null;

	/** All in One SEO's table and the columns we read ('' when the plugin or table is missing). */
	private static function aioseo_table() {
		static $table = null;
		static $cols  = array();
		if ( null === $table ) {
			global $wpdb;
			$table = '';
			if ( function_exists( 'aioseo' ) ) {
				$name = $wpdb->prefix . 'aioseo_posts';
				if ( $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- SHOW TABLES / SHOW COLUMNS of another plugin's table; no WordPress API.
					$table = $name;
					$have  = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- SHOW TABLES / SHOW COLUMNS of another plugin's table; no WordPress API.
					// Only small columns: the table also holds large JSON (analysis, schema).
					$cols = array_values( array_intersect( array( 'post_id', 'description', 'focus_keyword', 'keyphrases' ), $have ) );
					if ( ! in_array( 'post_id', $have, true ) || ! in_array( 'description', $have, true ) ) {
						$table = '';
					}
				}
			}
		}
		return array( $table, $cols );
	}

	/** Load All in One SEO's rows for many posts in one query per 500. */
	private static function prime_aioseo( array $ids ) {
		list( $table, $cols ) = self::aioseo_table();
		if ( '' === $table || ! $ids ) {
			return;
		}
		global $wpdb;
		self::$aioseo_rows = array();
		foreach ( array_chunk( array_map( 'intval', $ids ), 500 ) as $chunk ) {
			$in   = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$sel  = implode( ', ', array_fill( 0, count( $cols ), '%i' ) ); // each column name goes through prepare() as %i
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$sel} FROM %i WHERE post_id IN ($in)", array_merge( $cols, array( $table ), $chunk ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $sel: %i placeholders; $in: %d placeholders
			foreach ( (array) $rows as $row ) {
				self::$aioseo_rows[ (int) $row['post_id'] ] = $row;
			}
		}
	}

	/** @return array{description:string, focus:string} */
	private static function aioseo( $id ) {
		$none                 = array(
			'description' => '',
			'focus'       => '',
		);
		list( $table, $cols ) = self::aioseo_table();
		if ( '' === $table ) {
			return $none;
		}
		if ( is_array( self::$aioseo_rows ) && array_key_exists( (int) $id, self::$aioseo_rows ) ) {
			$row = self::$aioseo_rows[ (int) $id ];
		} elseif ( is_array( self::$aioseo_rows ) ) {
			return $none; // primed, and this post has no row
		} else {
			global $wpdb;
			$sel = implode( ', ', array_fill( 0, count( $cols ), '%i' ) ); // each column name goes through prepare() as %i
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$sel} FROM %i WHERE post_id = %d LIMIT 1", array_merge( $cols, array( $table, $id ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $sel: %i placeholders, one per column
		}
		if ( ! is_array( $row ) ) {
			return $none;
		}
		// Smart tags (#post_title, #separator_sa, #custom_field-price) are templates, not text.
		$tags  = '/#(?:post_|site_|separator_sa|tagline|author_|categor|current_|custom_field-|tax_|taxonomy_|permalink|page_number|parent_title|search_term|archive_|attachment_|woocommerce_|product_|breadcrumb_)[\w-]*/i';
		$desc  = self::template_text( (string) ( $row['description'] ?? '' ), $tags );
		$focus = self::clean( (string) ( $row['focus_keyword'] ?? '' ) );
		if ( '' === $focus && ! empty( $row['keyphrases'] ) ) {
			$k     = json_decode( (string) $row['keyphrases'], true );
			$focus = is_array( $k ) && isset( $k['focus']['keyphrase'] ) && is_scalar( $k['focus']['keyphrase'] ) ? self::clean( (string) $k['focus']['keyphrase'] ) : '';
		}
		return array(
			'description' => $desc,
			'focus'       => $focus,
		);
	}
}
