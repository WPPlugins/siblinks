<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Add link": put a suggested link in the page without opening the editor (0.20.0).
 *
 * The same rules as "Fix" in Link health: nothing runs by itself, the current version is kept as a
 * revision first, a page that is open in an editor is not touched, and the change is the smallest
 * one possible: an <a href> before the suggested words and an </a> after them, where the words are
 * plain text in the stored HTML (post content, or an Elementor Text Editor widget). In any doubt
 * the link is not added, and the suggestion stays open for the editor.
 *
 * The browser sends only the id of a suggestion. The page, the words and the address are read and
 * worked out here.
 *
 * After saving, the page is rendered again as a visitor sees it. If the new link is not there (a
 * page builder that keeps its content elsewhere, for example), the page is put back as it was.
 */
class SibLinks_Apply {

	const UNDO_TTL = HOUR_IN_SECONDS;
	const LOCK_TTL = 120;

	/** The lock this request holds, per page (so it never removes the lock of another request). */
	private static $locks = array();

	public static function init() {
		add_action( 'wp_ajax_siblinks_apply', array( __CLASS__, 'ajax_apply' ) );
		add_action( 'wp_ajax_siblinks_apply_undo', array( __CLASS__, 'ajax_undo' ) );
	}

	// ------------------------------------------------------------- texts

	/** What to tell the user for a refusal code. */
	public static function message( $code ) {
		switch ( $code ) {
			case 'noHint':
				return __( 'Choose the words for the link first, with "Choose other words".', 'siblinks' );
			case 'alreadyLink':
				return __( 'These words are already inside a link. Choose other words, or mark the suggestion as not relevant.', 'siblinks' );
			case 'handled':
				return __( 'This suggestion was already handled. Reload the page to see the current list.', 'siblinks' );
			case 'target':
				return __( 'The page this link leads to is no longer published. Mark the suggestion as not relevant.', 'siblinks' );
			case 'busy':
				return __( 'Another change is being saved to this page right now. Try again in a moment.', 'siblinks' );
			case 'save':
				return __( 'The page could not be saved. Try again, or add the link in the editor.', 'siblinks' );
			case 'notShown':
				return __( 'The link could not be added from here, and the page was left as it was. Add the link in the editor.', 'siblinks' );
			case 'undoGone':
				return __( 'This can no longer be undone from here. You can remove the link in the editor.', 'siblinks' );
			case 'undoChanged':
				return __( 'The page changed since the link was added, so it cannot be undone from here. You can remove the link in the editor, or restore an earlier version of the page.', 'siblinks' );
			default: // notFound, cantApply
				return __( 'This link cannot be added from here. Open the page in the editor and add it there, on the highlighted words.', 'siblinks' );
		}
	}

	private static function error( $code ) {
		return new WP_Error( $code, self::message( $code ) );
	}

	// ------------------------------------------------------------- where the words are

	private static function shortcodes() {
		global $shortcode_tags;
		return is_array( $shortcode_tags ) ? array_map( 'strval', array_keys( $shortcode_tags ) ) : array();
	}

	/**
	 * Builders that keep the page elsewhere and only leave a copy in the post content: a change
	 * there would not be seen. (Elementor is handled; any other builder is caught by the check
	 * after saving.)
	 */
	private static function builder_copy( $post_id ) {
		return 'on' === get_post_meta( $post_id, '_et_pb_use_builder', true ) || (bool) get_post_meta( $post_id, '_fl_builder_enabled', true );
	}

	/** The first Text Editor widget where the link can be added. $path is filled with the keys that lead to it. */
	private static function in_elementor( array $elements, array $row, $url, array &$path, &$worst ) {
		foreach ( $elements as $k => $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			if ( 'widget' === ( $el['elType'] ?? '' ) && 'text-editor' === ( $el['widgetType'] ?? '' )
				&& isset( $el['settings']['editor'] ) && is_string( $el['settings']['editor'] )
				&& empty( $el['settings']['__dynamic__']['editor'] ) ) {
				$edit = SibLinks_Textmatch::link_in_source( $el['settings']['editor'], $row['sentence'], (string) $row['anchor_hint'], $url, self::shortcodes() );
				if ( ! isset( $edit['error'] ) ) {
					$path = array( $k );
					return $edit;
				}
				if ( 'notFound' !== $edit['error'] ) {
					$worst = $edit['error'];
				}
			}
			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				$sub  = array();
				$edit = self::in_elementor( $el['elements'], $row, $url, $sub, $worst );
				if ( $edit ) {
					$path = array_merge( array( $k ), $sub );
					return $edit;
				}
			}
		}
		return null;
	}

	/** Elementor's data of a page, decoded the way Elementor reads it (null when there is none). */
	private static function elementor_data( $post_id, &$raw = '' ) {
		$raw = get_post_meta( $post_id, '_elementor_data', true );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}
		$data = json_decode( $raw, true );
		return is_array( $data ) ? $data : null;
	}

	/** The widget HTML at $path, by reference. Null when the data has no such widget anymore. */
	private static function &widget_html( array &$data, array $path ) {
		$null = null;
		$list = &$data;
		$last = count( $path ) - 1;
		foreach ( $path as $n => $k ) {
			if ( ! isset( $list[ $k ] ) || ! is_array( $list[ $k ] ) ) {
				return $null;
			}
			if ( $n === $last ) {
				if ( ! isset( $list[ $k ]['settings']['editor'] ) || ! is_string( $list[ $k ]['settings']['editor'] ) ) {
					return $null;
				}
				return $list[ $k ]['settings']['editor'];
			}
			if ( ! isset( $list[ $k ]['elements'] ) || ! is_array( $list[ $k ]['elements'] ) ) {
				return $null;
			}
			$list = &$list[ $k ]['elements'];
		}
		return $null;
	}

	/**
	 * Work out the change for a suggestion, without saving anything.
	 *
	 * @param array $row A row of the suggestions table.
	 * @return array|WP_Error kind (content|elementor), text (what is written), words (what it replaces),
	 *                        and content (the new post content) or data + path (Elementor).
	 */
	public static function plan( array $row ) {
		if ( 'new' !== ( $row['status'] ?? '' ) ) {
			return self::error( 'handled' );
		}
		$post_id = (int) $row['post_id'];
		$post    = get_post( $post_id );
		$target  = (int) $row['target_id'];
		if ( ! $post || ! in_array( $post->post_status, array( 'publish', 'draft', 'pending', 'future', 'private' ), true ) ) {
			return self::error( 'cantApply' ); // a page in the trash, for example
		}
		// "Read the content from the published page" in the settings means this server's own
		// rendering does not show what visitors get, so the link could not be checked after saving.
		if ( 'http' === SibLinks_Settings::get( 'extraction' ) ) {
			return self::error( 'cantApply' );
		}
		if ( '' === trim( (string) $row['anchor_hint'] ) ) {
			return self::error( 'noHint' );
		}
		// A page the site owner took out of the suggestions ("Don't suggest this page") gets no link.
		$url = $target && $target !== $post_id && SibLinks_Jobs::valid_target( $target, array_flip( SibLinks_Settings::id_list( 'excluded_ids' ) ) ) ? get_permalink( $target ) : '';
		$url = $url ? esc_url_raw( $url ) : '';
		if ( '' === $url ) {
			return self::error( 'target' );
		}

		if ( SibLinks_Content::is_elementor( $post_id ) ) {
			$raw  = '';
			$data = self::elementor_data( $post_id, $raw );
			if ( null === $data ) {
				return self::error( 'cantApply' );
			}
			$path  = array();
			$worst = 'notFound';
			$edit  = self::in_elementor( $data, $row, $url, $path, $worst );
			if ( ! $edit ) {
				return self::error( $worst );
			}
			$html = &self::widget_html( $data, $path );
			if ( null === $html ) {
				return self::error( 'cantApply' );
			}
			$was  = $html;
			$html = substr( $html, 0, $edit['start'] ) . $edit['text'] . substr( $html, $edit['end'] );
			$fine = self::core_agrees( $was, $html, $url );
			unset( $html );
			if ( ! $fine ) {
				return self::error( 'cantApply' );
			}
			return array(
				'kind'  => 'elementor',
				'url'   => $url,
				'text'  => $edit['text'],
				'words' => $edit['words'],
				'data'  => $data,
				'path'  => $path,
				'base'  => $raw,
			);
		}

		if ( self::builder_copy( $post_id ) ) {
			return self::error( 'cantApply' );
		}
		$content = (string) $post->post_content;
		$edit    = SibLinks_Textmatch::link_in_source( $content, $row['sentence'], (string) $row['anchor_hint'], $url, self::shortcodes() );
		if ( isset( $edit['error'] ) ) {
			return self::error( $edit['error'] );
		}
		// A block that keeps the same text in its attributes too would be reported as broken by
		// the editor when only its HTML changes.
		$blocks = SibLinks_Textmatch::enclosing_blocks( $content, $edit['start'] );
		if ( null === $blocks ) {
			return self::error( 'cantApply' );
		}
		$words = html_entity_decode( $edit['words'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // attributes hold the text, not its entities
		foreach ( $blocks as $block ) {
			if ( null !== $block['attrs'] && SibLinks_Textmatch::value_holds( $block['attrs'], $words ) ) {
				return self::error( 'cantApply' );
			}
		}
		$new = substr( $content, 0, $edit['start'] ) . $edit['text'] . substr( $content, $edit['end'] );
		if ( ! self::core_agrees( $content, $new, $url ) ) {
			return self::error( 'cantApply' );
		}
		return array(
			'kind'    => 'content',
			'url'     => $url,
			'text'    => $edit['text'],
			'words'   => $edit['words'],
			'content' => $new,
			'base'    => $content,
		);
	}

	/** Links (<a>) to $url that WordPress's own HTML reader sees in $html; $nested: one of them is inside another link. */
	private static function link_tags( $html, $url, &$nested ) {
		$nested = false;
		$count  = 0;
		$depth  = 0;
		$tags   = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag(
			array(
				'tag_name'    => 'a',
				'tag_closers' => 'visit',
			)
		) ) {
			if ( $tags->is_tag_closer() ) {
				$depth = max( 0, $depth - 1 );
				continue;
			}
			if ( $tags->get_attribute( 'href' ) === $url ) {
				++$count;
				$nested = $nested || $depth > 0;
			}
			++$depth;
		}
		return $count;
	}

	/**
	 * A second opinion before anything is written: WordPress's own HTML reader must see exactly one
	 * new link to the address, as a real tag (not text of a script, an attribute or a comment), and
	 * not inside another link.
	 */
	private static function core_agrees( $old, $changed, $url ) {
		$was_nested = false;
		$is_nested  = false;
		$before     = self::link_tags( $old, $url, $was_nested );
		$after      = self::link_tags( $changed, $url, $is_nested );
		return $after === $before + 1 && ( ! $is_nested || $was_nested );
	}

	/**
	 * The text around the sentence of a suggestion, in the stored page (for the approval screen).
	 *
	 * @param array $row A row of the suggestions table.
	 * @return array{before:string,after:string} Empty strings when the sentence is not found there.
	 */
	public static function context( array $row ) {
		$none    = array(
			'before' => '',
			'after'  => '',
		);
		$post_id = (int) $row['post_id'];
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return $none;
		}
		$sources = array();
		if ( SibLinks_Content::is_elementor( $post_id ) ) {
			$walk = function ( $els ) use ( &$walk, &$sources ) {
				foreach ( (array) $els as $el ) {
					if ( ! is_array( $el ) ) {
						continue;
					}
					if ( 'text-editor' === ( $el['widgetType'] ?? '' ) && isset( $el['settings']['editor'] ) && is_string( $el['settings']['editor'] ) ) {
						$sources[] = $el['settings']['editor'];
					}
					if ( ! empty( $el['elements'] ) ) {
						$walk( $el['elements'] );
					}
				}
			};
			$walk( self::elementor_data( $post_id ) );
		} else {
			$sources[] = (string) $post->post_content;
		}
		foreach ( $sources as $src ) {
			$found = SibLinks_Textmatch::context( $src, $row['sentence'] );
			if ( $found ) {
				// Shortcode tags are not text a visitor reads.
				return array(
					'before' => trim( (string) preg_replace( '/\s+/u', ' ', SibLinks_Profile::strip_shortcode_tags( $found['before'] ) ) ),
					'after'  => trim( (string) preg_replace( '/\s+/u', ' ', SibLinks_Profile::strip_shortcode_tags( $found['after'] ) ) ),
				);
			}
		}
		return $none;
	}

	/** '' when "Add link" can work for this suggestion, else the refusal code. Saves nothing. */
	public static function can_apply( array $row ) {
		$plan = self::plan( $row );
		return is_wp_error( $plan ) ? (string) $plan->get_error_code() : '';
	}

	// ------------------------------------------------------------- what a visitor sees

	/** The page as a visitor sees it, rendered on this server (never a cached copy). */
	private static function visitor_render( $post_id ) {
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		try {
			clean_post_cache( $post_id );
			return (string) SibLinks_Content::local_html( $post_id );
		} finally {
			wp_set_current_user( $user );
		}
	}

	/** Does the rendered page link to the target? */
	private static function links_to( $html, $target, $url ) {
		if ( false === stripos( $html, '<a' ) ) {
			return false;
		}
		$tags = new WP_HTML_Tag_Processor( $html );
		$want = untrailingslashit( $url );
		while ( $tags->next_tag( 'a' ) ) {
			$href = $tags->get_attribute( 'href' );
			if ( ! is_string( $href ) || '' === $href ) {
				continue;
			}
			$href = trim( $href );
			if ( untrailingslashit( $href ) === $want ) {
				return true;
			}
			$abs = SibLinks_Health::internal_url( $href );
			if ( null !== $abs && (int) SibLinks_Content::post_id_for_url( $abs ) === (int) $target ) {
				return true;
			}
		}
		return false;
	}

	// ------------------------------------------------------------- saving

	/** One change at a time for a page: two links added at once would lose one of them. */
	public static function lock( $post_id ) {
		global $wpdb;
		$key   = 'siblinks_apply_lock_' . (int) $post_id;
		$now   = time();
		$token = $now . '|' . wp_generate_password( 12, false );
		// A row of its own, written and read only here, so the options cache never answers for it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- an atomic lock row needs a single query; no WordPress API does this.
		if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, $token ) ) ) {
			self::$locks[ (int) $post_id ] = $token;
			return true;
		}
		// Left by a request that died: take it over.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- an atomic lock row needs a single query; no WordPress API does this.
		if ( 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value < %s", $token, $key, (string) ( $now - self::LOCK_TTL ) ) ) ) {
			self::$locks[ (int) $post_id ] = $token;
			return true;
		}
		return false;
	}

	public static function unlock( $post_id ) {
		global $wpdb;
		$post_id = (int) $post_id;
		if ( ! isset( self::$locks[ $post_id ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the lock row above; only the lock this request took.
		$wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => 'siblinks_apply_lock_' . $post_id,
				'option_value' => self::$locks[ $post_id ],
			)
		);
		unset( self::$locks[ $post_id ] );
	}

	/** What the change was worked out from: the stored content, or Elementor's stored data. */
	private static function stored( $post_id, $kind ) {
		clean_post_cache( $post_id );
		if ( 'elementor' === $kind ) {
			return (string) get_post_meta( $post_id, '_elementor_data', true );
		}
		$post = get_post( $post_id );
		return $post ? (string) $post->post_content : '';
	}

	/** Put the page back as it was before a change that failed. */
	private static function put_back( $post_id, $kind, $base ) {
		try {
			if ( self::stored( $post_id, $kind ) === $base ) {
				return;
			}
			if ( 'elementor' === $kind ) {
				update_metadata( 'post', $post_id, '_elementor_data', wp_slash( $base ) );
				delete_post_meta( $post_id, '_elementor_element_cache' );
				clean_post_cache( $post_id );
			} else {
				self::save( $post_id, $base, null );
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // nothing more can be done here; the revision saved before the change still holds the page
		}
	}

	/**
	 * Write a new post content, or new Elementor data, the way "Fix" does: the current version is
	 * kept as a revision first, and the content is saved as it is stored (only one link changed, so
	 * the HTML filters for users without "unfiltered_html" must not remove what an admin wrote).
	 *
	 * @return true|WP_Error
	 */
	private static function save( $post_id, $content, $data ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return self::error( 'save' );
		}
		$revisions = wp_revisions_enabled( $post );
		if ( null !== $data ) {
			if ( $revisions ) {
				SibLinks_Fix::revision( $post_id, true );
			}
			update_metadata( 'post', $post_id, '_elementor_data', wp_slash( wp_json_encode( $data ) ) );
			delete_post_meta( $post_id, '_elementor_element_cache' );
			clean_post_cache( $post_id );
			if ( $revisions ) {
				SibLinks_Fix::revision( $post_id, true ); // the new version, with Elementor's data
			}
			return true;
		}
		if ( $revisions ) {
			SibLinks_Fix::revision( $post_id, false );
		}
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
		return ( is_wp_error( $saved ) || ! $saved ) ? self::error( 'save' ) : true;
	}

	/** Mark a suggestion, only when it is in the status we expect (two screens may click at once). */
	private static function move( $id, $from, $to ) {
		global $wpdb;
		$t = SibLinks_DB::suggestions_table();
		if ( 'done' === $to ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table, one atomic statement; no WordPress API covers it.
			return 1 === (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, done_at = %s WHERE id = %d AND status = %s', $t, $to, gmdate( 'Y-m-d H:i:s' ), $id, $from ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table, one atomic statement; no WordPress API covers it.
		return 1 === (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, done_at = NULL WHERE id = %d AND status = %s', $t, $to, $id, $from ) );
	}

	/**
	 * Add the link of a suggestion to its page.
	 *
	 * @param int $id Suggestion id.
	 * @return array{revisions:bool}|WP_Error
	 */
	public static function apply( $id ) {
		$row = SibLinks_Jobs::suggestion( (int) $id );
		if ( ! $row ) {
			return self::error( 'handled' );
		}
		$post_id = (int) $row['post_id'];
		$target  = (int) $row['target_id'];
		$busy    = SibLinks_Fix::open_in_editor( $post_id, __( 'This page is open in the editor, maybe in another tab. Close the editor first (save your changes there if there are any), and then click "Add link".', 'siblinks' ) );
		if ( '' !== $busy ) {
			return new WP_Error( 'locked', $busy );
		}
		if ( ! self::lock( $post_id ) ) {
			return self::error( 'busy' );
		}
		try {
			$plan = self::plan( $row );
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}
			// The sentence came from what a visitor sees. If this server cannot render the page, or the
			// page already links to the target, nothing is written.
			$before = self::visitor_render( $post_id );
			if ( '' === trim( wp_strip_all_tags( $before ) ) ) {
				return self::error( 'cantApply' );
			}
			if ( self::links_to( $before, $target, $plan['url'] ) ) {
				self::move( (int) $id, 'new', 'done' );
				return array(
					'revisions' => true,
					'already'   => true,
				);
			}
			// The render above ran other code: if the page changed meanwhile (another screen, "Fix",
			// a scheduled task), what was worked out no longer fits it.
			if ( self::stored( $post_id, $plan['kind'] ) !== $plan['base'] ) {
				return self::error( 'busy' );
			}
			if ( ! self::move( (int) $id, 'new', 'done' ) ) {
				return self::error( 'handled' );
			}
			try {
				$saved = self::save( $post_id, $plan['content'] ?? null, $plan['data'] ?? null );
				$shown = ! is_wp_error( $saved ) && self::links_to( self::visitor_render( $post_id ), $target, $plan['url'] );
			} catch ( \Throwable $e ) {
				// Code of another plugin or the theme failed while saving or rendering.
				$saved = self::error( 'save' );
				$shown = false;
			}
			if ( is_wp_error( $saved ) || ! $shown ) {
				// Not saved, or not what visitors get: the page goes back as it was.
				self::put_back( $post_id, $plan['kind'], $plan['base'] );
				self::move( (int) $id, 'done', 'new' );
				return is_wp_error( $saved ) ? $saved : self::error( 'notShown' );
			}
			set_transient(
				'siblinks_undo_' . (int) $id,
				array(
					'kind'  => $plan['kind'],
					'text'  => $plan['text'],
					'words' => $plan['words'],
					'path'  => $plan['path'] ?? array(),
				),
				self::UNDO_TTL
			);
			SibLinks_Site::index_post( $post_id ); // the dashboard and Link health show the new link at once
			SibLinks_Health::forget_report();
			return array( 'revisions' => wp_revisions_enabled( get_post( $post_id ) ) );
		} finally {
			self::unlock( $post_id );
		}
	}

	/**
	 * Take back a link that "Add link" added: the exact text that was written is replaced with the
	 * words it replaced, when it is still in the page as it was written, once.
	 *
	 * @param int $id Suggestion id.
	 * @return true|WP_Error
	 */
	public static function undo( $id ) {
		$row  = SibLinks_Jobs::suggestion( (int) $id );
		$undo = get_transient( 'siblinks_undo_' . (int) $id );
		if ( ! $row || 'done' !== $row['status'] || ! is_array( $undo ) || empty( $undo['text'] ) || ! isset( $undo['words'] ) ) {
			return self::error( 'undoGone' );
		}
		$post_id = (int) $row['post_id'];
		$busy    = SibLinks_Fix::open_in_editor( $post_id, __( 'This page is open in the editor, maybe in another tab. Close the editor first (save your changes there if there are any), and then click "Undo".', 'siblinks' ) );
		if ( '' !== $busy ) {
			return new WP_Error( 'locked', $busy );
		}
		if ( ! self::lock( $post_id ) ) {
			return self::error( 'busy' );
		}
		try {
			$post = get_post( $post_id );
			if ( ! $post ) {
				return self::error( 'undoGone' );
			}
			if ( 'elementor' === $undo['kind'] ) {
				$data = SibLinks_Content::is_elementor( $post_id ) ? self::elementor_data( $post_id ) : null;
				$html = null;
				if ( null !== $data ) {
					$html = &self::widget_html( $data, (array) $undo['path'] );
				}
				if ( null === $html || 1 !== substr_count( $html, $undo['text'] ) ) {
					unset( $html );
					return self::error( 'undoChanged' );
				}
				$html = str_replace( $undo['text'], $undo['words'], $html );
				unset( $html );
				$saved = self::save( $post_id, null, $data );
			} else {
				$content = (string) $post->post_content;
				if ( 1 !== substr_count( $content, $undo['text'] ) ) {
					return self::error( 'undoChanged' );
				}
				$saved = self::save( $post_id, str_replace( $undo['text'], $undo['words'], $content ), null );
			}
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			delete_transient( 'siblinks_undo_' . (int) $id );
			self::move( (int) $id, 'done', 'new' );
			clean_post_cache( $post_id );
			SibLinks_Site::index_post( $post_id );
			SibLinks_Health::forget_report();
			return true;
		} finally {
			self::unlock( $post_id );
		}
	}

	// ------------------------------------------------------------- AJAX

	/** The suggestion of the request, after the nonce and the permission to edit its page. */
	private static function request_row() {
		if ( ! check_ajax_referer( 'siblinks_admin', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'This page has been open too long. Save your changes, reload the page and try again.', 'siblinks' ) ), 403 );
		}
		$id  = isset( $_POST['id'] ) && is_scalar( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$row = $id ? SibLinks_Jobs::suggestion( $id ) : null;
		if ( ! $row || ! get_post( (int) $row['post_id'] ) || ! current_user_can( 'edit_post', (int) $row['post_id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to edit this page.', 'siblinks' ) ), 403 );
		}
		return $row;
	}

	public static function ajax_apply() {
		$row = self::request_row();
		$res = self::apply( (int) $row['id'] );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error(
				array(
					'message' => $res->get_error_message(),
					'code'    => $res->get_error_code(),
				)
			);
		}
		$message = ! empty( $res['already'] )
			? __( 'The page already links to this page. The suggestion was marked as done.', 'siblinks' )
			: __( 'The link was added to the page.', 'siblinks' );
		if ( empty( $res['already'] ) && empty( $res['revisions'] ) ) {
			$message .= ' ' . __( 'Revisions are turned off on this site, so no earlier version of the page was kept.', 'siblinks' );
		}
		wp_send_json_success(
			array(
				'message' => $message,
				'undo'    => empty( $res['already'] ),
			)
		);
	}

	public static function ajax_undo() {
		$row = self::request_row();
		$res = self::undo( (int) $row['id'] );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error(
				array(
					'message' => $res->get_error_message(),
					'code'    => $res->get_error_code(),
				)
			);
		}
		wp_send_json_success( array( 'message' => __( 'The link was removed. The suggestion is back on the list.', 'siblinks' ) ) );
	}
}
