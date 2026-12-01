<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fix links that go through a redirect, with one click (0.19.0).
 *
 * Only links whose right address is known (Link health shows it) are fixed, and only where the old
 * address is found as it is: in an href of the content (classic editor, blocks, and the HTML of
 * other builders), in a block attribute that holds the same address, and in Elementor's data.
 * Anything else is left as it is, and the screen keeps "Copy address" for it.
 *
 * Before the change WordPress saves the current version as a revision (when revisions are on), so
 * it can be restored from the page's revisions. Nothing runs by itself: only a click on "Fix".
 */
class SibLinks_Fix {

	public static function init() {
		add_action( 'wp_ajax_siblinks_health_fix', array( __CLASS__, 'ajax_fix' ) );
	}

	/** May the current user fix the links of this page? */
	public static function can_fix( $post_id ) {
		return current_user_can( SibLinks_Health::CAP ) && current_user_can( 'edit_post', (int) $post_id );
	}

	/** Is the right address one we may write (an address of this site)? */
	public static function fixable( $fix ) {
		return '' !== (string) $fix && null !== SibLinks_Health::internal_url( (string) $fix );
	}

	/** The key the screen sends for a link (the browser never sends an address to write). */
	public static function key( $url ) {
		return md5( (string) $url );
	}

	public static function ajax_fix() {
		if ( ! check_ajax_referer( 'siblinks_admin', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'This page has been open too long. Reload the page and try again.', 'siblinks' ) ), 403 );
		}
		$post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) );
		if ( ! $post_id || ! get_post( $post_id ) || ! self::can_fix( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to edit this page.', 'siblinks' ) ), 403 );
		}
		$keys = isset( $_POST['keys'] ) ? map_deep( wp_unslash( $_POST['keys'] ), 'sanitize_key' ) : array();
		$keys = array_filter( (array) $keys, 'is_string' );
		$res  = self::fix_page( $post_id, array_values( array_filter( $keys ) ) );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( $res );
	}

	/**
	 * Someone has the page open in an editor right now, the current user included (in another
	 * tab, a save from there would bring the old links back). WordPress's own lock only reports
	 * other users, so the lock time is read here too.
	 *
	 * @param int    $post_id The page.
	 * @param string $own     What to say when the current user has it open (default: the text for "Fix").
	 * @return string '' when the page is free, else the message to show.
	 */
	public static function open_in_editor( $post_id, $own = '' ) {
		if ( function_exists( 'wp_check_post_lock' ) ) {
			$editor = wp_check_post_lock( $post_id );
			if ( $editor ) {
				$user = get_userdata( $editor );
				/* translators: %s: name of the user who is editing the page. */
				return sprintf( __( '%s is editing this page right now. Try again after they save it and close the editor.', 'siblinks' ), $user ? $user->display_name : __( 'Someone', 'siblinks' ) );
			}
		}
		$lock = explode( ':', (string) get_post_meta( $post_id, '_edit_lock', true ) );
		/** This filter is documented in wp-admin/includes/post.php */
		$window = (int) apply_filters( 'wp_check_post_lock_window', 150 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the core filter, read with its default.
		if ( isset( $lock[1] ) && get_current_user_id() === (int) $lock[1] && (int) $lock[0] > time() - $window ) {
			return '' !== $own ? $own : __( 'This page is open in the editor, maybe in another tab. Close the editor first (save your changes there if there are any), and then click "Fix".', 'siblinks' );
		}
		return '';
	}

	/**
	 * Fix the given links of a page (all of them when $only is empty).
	 *
	 * @param int      $post_id The page that holds the links.
	 * @param string[] $only    Keys (see key()) of the links to fix; empty = every link of the page that can be fixed.
	 * @return array{fixed:int, missed:int}|WP_Error
	 */
	public static function fix_page( $post_id, array $only = array() ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'not_found', __( 'The page was not found.', 'siblinks' ) );
		}
		$busy = self::open_in_editor( $post_id );
		if ( '' !== $busy ) {
			return new WP_Error( 'locked', $busy );
		}
		// The same lock as "Add link": two changes to one page at once would lose one of them.
		if ( ! SibLinks_Apply::lock( $post_id ) ) {
			return new WP_Error( 'busy', SibLinks_Apply::message( 'busy' ) );
		}
		try {
			return self::fix_locked( $post_id, $post, $only );
		} finally {
			SibLinks_Apply::unlock( $post_id );
		}
	}

	/** fix_page(), once the page is locked for this request. */
	private static function fix_locked( $post_id, $post, array $only ) {
		$map = array();
		foreach ( SibLinks_Health::page_redirects( $post_id ) as $url => $fix ) {
			if ( self::fixable( $fix ) && ( ! $only || in_array( self::key( $url ), $only, true ) ) ) {
				$map[ $url ] = $fix;
			}
		}
		if ( ! $map ) {
			return new WP_Error( 'nothing', __( 'There is nothing to fix here anymore. Reload the page to see the current list.', 'siblinks' ) );
		}

		$done    = array();
		$content = self::in_content( (string) $post->post_content, $map, $done );
		$data    = null;
		$old_raw = SibLinks_Content::is_elementor( $post_id ) ? get_post_meta( $post_id, '_elementor_data', true ) : '';
		if ( is_string( $old_raw ) && '' !== $old_raw ) {
			$decoded = json_decode( $old_raw, true ); // as Elementor reads it
			if ( is_array( $decoded ) ) {
				$changed = false;
				$decoded = self::in_value( $decoded, $map, $done, $changed );
				$data    = $changed ? $decoded : null;
			}
		}
		if ( $content === $post->post_content && null === $data ) {
			return array(
				'fixed'  => 0,
				'missed' => count( $map ),
			);
		}

		// Keep the current version as a revision first (Elementor copies its data into it). When
		// only Elementor's data changes, WordPress sees no change in the post itself, so the revision
		// is made anyway.
		$revisions = wp_revisions_enabled( $post );
		if ( $revisions ) {
			self::revision( $post_id, null !== $data );
		}
		if ( null !== $data ) {
			// The same way Elementor saves its data; its cached render of the elements is dropped.
			update_metadata( 'post', $post_id, '_elementor_data', wp_slash( wp_json_encode( $data ) ) );
			delete_post_meta( $post_id, '_elementor_element_cache' );
		}
		if ( $content !== $post->post_content ) {
			// Only addresses changed, so the content is saved as it is stored: the HTML filters for
			// users without "unfiltered_html" would otherwise remove what an admin wrote.
			kses_remove_filters();
			try {
				$saved = wp_update_post(
					wp_slash(
						array(
							'ID'           => $post_id,
							'post_content' => $content,
						)
					),
					true
				);
			} finally {
				kses_init();
			}
			if ( is_wp_error( $saved ) || ! $saved ) {
				if ( null !== $data ) {
					update_metadata( 'post', $post_id, '_elementor_data', wp_slash( $old_raw ) ); // all or nothing
				}
				return new WP_Error( 'save_failed', __( 'The page could not be saved. Try again, or fix the link in the editor.', 'siblinks' ) );
			}
		} else {
			clean_post_cache( $post_id );
			if ( $revisions ) {
				self::revision( $post_id, true ); // the new version, with Elementor's data
			}
		}
		SibLinks_Site::index_post( $post_id ); // read the page again: the list shows the change at once
		SibLinks_Health::forget_report();
		$fixed = count( array_intersect_key( $done, $map ) );
		return array(
			'fixed'  => $fixed,
			'missed' => count( $map ) - $fixed,
		);
	}

	/** Save a revision of the page as it is now; with $always, even when its post fields did not change. */
	public static function revision( $post_id, $always ) {
		if ( $always ) {
			add_filter( 'wp_save_post_revision_check_for_changes', '__return_false' );
		}
		try {
			wp_save_post_revision( $post_id );
		} finally {
			if ( $always ) {
				remove_filter( 'wp_save_post_revision_check_for_changes', '__return_false' );
			}
		}
	}

	// ------------------------------------------------------------- replacing

	/**
	 * The address to write instead of $raw: the right address, kept relative when the link was
	 * relative to the site, with the #part of the old link.
	 */
	private static function new_href( $raw, $fix ) {
		$hash = '';
		$pos  = strpos( $raw, '#' );
		if ( false !== $pos ) {
			$hash = substr( $raw, $pos );
		}
		$href = $fix;
		if ( str_starts_with( $raw, '/' ) && ! str_starts_with( $raw, '//' ) ) {
			$p    = wp_parse_url( $fix );
			$href = (string) ( $p['path'] ?? '/' ) . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
		}
		return $href . $hash;
	}

	/** The stored address a link value stands for (null: not a link of this site). */
	private static function key_of( $raw ) {
		$raw = trim( (string) $raw );
		$pos = strpos( $raw, '#' );
		if ( false !== $pos ) {
			$raw = substr( $raw, 0, $pos );
		}
		return '' === $raw ? null : SibLinks_Health::internal_url( $raw );
	}

	/**
	 * Replace the href of links (<a>) whose address is one of $map's keys. The HTML is read with
	 * WordPress's own tag processor: only real href attributes of <a> tags change (not data-href,
	 * not text in another attribute, not script, comments or textarea), and nothing else is touched.
	 *
	 * @param string $html HTML.
	 * @param array  $map  Stored address => right address.
	 * @param array  $done Filled with the stored addresses that were replaced.
	 */
	public static function in_html( $html, array $map, array &$done ) {
		if ( false === stripos( $html, 'href' ) ) {
			return $html;
		}
		$tags = new WP_HTML_Tag_Processor( $html );
		$any  = false;
		while ( $tags->next_tag( 'a' ) ) {
			$raw = $tags->get_attribute( 'href' ); // decoded
			if ( ! is_string( $raw ) ) {
				continue;
			}
			$key = self::key_of( $raw );
			if ( null === $key || ! isset( $map[ $key ] ) ) {
				continue;
			}
			$tags->set_attribute( 'href', esc_url_raw( self::new_href( $raw, $map[ $key ] ) ) );
			$done[ $key ] = true;
			$any          = true;
		}
		return $any ? $tags->get_updated_html() : $html;
	}

	/**
	 * Post content: the HTML, and the attributes of blocks (a block may keep the address in its
	 * attributes too; both must change, or the editor reports the block as changed). Attributes
	 * are read as objects, so {} stays {} when they are written back.
	 */
	public static function in_content( $content, array $map, array &$done ) {
		$content = self::in_html( $content, $map, $done );
		if ( false === strpos( $content, '<!-- wp:' ) ) {
			return $content;
		}
		return (string) preg_replace_callback(
			'/<!--\s+wp:([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)\s+(\{.*?\})\s+(\/)?-->/s',
			function ( $m ) use ( $map, &$done ) {
				$attrs = json_decode( $m[3] );
				if ( ! is_object( $attrs ) ) {
					return $m[0];
				}
				$changed = false;
				$attrs   = self::in_value( $attrs, $map, $done, $changed );
				if ( ! $changed ) {
					return $m[0];
				}
				return '<!-- wp:' . $m[1] . $m[2] . ' ' . serialize_block_attributes( $attrs ) . ' ' . ( isset( $m[4] ) && '/' === $m[4] ? '/' : '' ) . '-->';
			},
			$content
		);
	}

	/**
	 * Walk a decoded structure (block attributes, Elementor's data): a string that is exactly a
	 * link to replace gets the right address; a string with HTML links gets them replaced.
	 */
	public static function in_value( $value, array $map, array &$done, &$changed ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = self::in_value( $v, $map, $done, $changed );
			}
			return $value;
		}
		if ( is_object( $value ) ) {
			foreach ( get_object_vars( $value ) as $k => $v ) {
				$value->$k = self::in_value( $v, $map, $done, $changed );
			}
			return $value;
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		if ( false !== stripos( $value, '<a' ) ) {
			$new = self::in_html( $value, $map, $done );
			if ( $new !== $value ) {
				$changed = true;
			}
			return $new;
		}
		if ( strlen( $value ) > 2000 || preg_match( '/\s/', $value ) ) {
			return $value; // not an address
		}
		$key = self::key_of( $value );
		if ( null === $key || ! isset( $map[ $key ] ) ) {
			return $value;
		}
		$done[ $key ] = true;
		$changed      = true;
		return esc_url_raw( self::new_href( $value, $map[ $key ] ) );
	}
}
