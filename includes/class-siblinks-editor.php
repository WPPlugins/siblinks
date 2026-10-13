<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Brings suggestions to where links are made:
 * - a sidebar in the block editor (Gutenberg), with "show" and one-click "add link";
 * - an on-page layer on the published page (?siblinks_show=1), which works with any page builder.
 */
class SibLinks_Editor {

	public static function init() {
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'block_editor' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'frontend' ) );
		add_action( 'elementor/editor/after_enqueue_scripts', array( __CLASS__, 'elementor' ) );
	}

	/** Shared sentence-matching helper (window.SibLinksTextMatch), used by the editor panels and the on-page layer. */
	public static function register_textmatch() {
		if ( ! wp_script_is( 'siblinks-textmatch', 'registered' ) ) {
			wp_register_script( 'siblinks-textmatch', SIBLINKS_URL . 'assets/textmatch.js', array(), SIBLINKS_VERSION, true );
		}
	}

	/** Suggestions panel inside the Elementor editor. */
	public static function elementor() {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen argument; permissions are checked below.
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || ! SibLinks_Settings::is_configured() || ! SibLinks_Admin::supported( $post ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		wp_enqueue_script( 'siblinks-anchor-picker', SIBLINKS_URL . 'assets/anchor-picker.js', array(), SIBLINKS_VERSION, true );
		self::register_textmatch();
		SibLinks_Admin::i18n_script( 'siblinks-elementor', 'elementor.js', array( 'siblinks-anchor-picker', 'siblinks-textmatch' ) );
		wp_enqueue_style( 'siblinks-elementor', SIBLINKS_URL . 'assets/elementor.css', array(), SIBLINKS_VERSION );
		$cfg           = self::config( $post_id );
		$cfg['canRun'] = ( SibLinks_Jobs::user_can_run( $post_id ) && SibLinks_Jobs::checkable_status( $post_id ) ) ? '1' : '';
		$cfg['i18n']   = array_merge(
			$cfg['i18n'],
			array(
				'saveNote'  => __( 'The check reads the saved version of the page. After you add links, remember to save the page.', 'siblinks' ),
				'manual'    => __( 'The sentence is in a widget where a link cannot be added automatically. The widget is selected and the link is copied: select the words and paste the link.', 'siblinks' ),
				'noHint'    => __( 'No words were chosen for the link. Click "Choose other words".', 'siblinks' ),
				'applied'   => __( 'The link was added. You can undo it with Ctrl+Z (on a Mac: Cmd+Z). Remember to save the page.', 'siblinks' ),
				'cantApply' => __( 'The link cannot be added automatically here (for example because of formatting inside the words). The widget is selected and the link is copied.', 'siblinks' ),
			)
		);
		wp_localize_script( 'siblinks-elementor', 'SIBLINKS_EL', $cfg );
	}

	public static function i18n() {
		return array(
			'title'       => __( 'Internal links', 'siblinks' ),
			'check'       => __( 'Check the page', 'siblinks' ),
			'recheck'     => __( 'Check again', 'siblinks' ),
			'starting'    => __( 'Collecting the page content and sending it for a check…', 'siblinks' ),
			'queued'      => __( 'Waiting in line…', 'siblinks' ),
			'processing'  => __( 'Finding suggestions…', 'siblinks' ),
			/* translators: %s: time since the last check, e.g. "5 mins ago". */
			'lastCheck'   => __( 'Last check %s.', 'siblinks' ),
			'failed'      => __( 'The last check failed.', 'siblinks' ),
			'notChecked'  => __( 'This page has not been checked yet. The check suggests sentences on this page that are worth linking to other pages of the site.', 'siblinks' ),
			'noneOpen'    => __( 'There are no open suggestions for this page.', 'siblinks' ),
			'allHandled'  => __( 'All the suggestions for this page were handled. After you add new content, you can check again.', 'siblinks' ),
			'savedOnly'   => __( 'The check runs on the saved version. Save your changes before the check.', 'siblinks' ),
			'saveFirst'   => __( 'Save the page as a draft to get link suggestions.', 'siblinks' ),
			'addLink'     => __( 'Add link', 'siblinks' ),
			'show'        => __( 'Show', 'siblinks' ),
			'copy'        => __( 'Copy link', 'siblinks' ),
			'copied'      => __( 'Link copied', 'siblinks' ),
			'done'        => __( 'Done', 'siblinks' ),
			'dismiss'     => __( 'Not relevant', 'siblinks' ),
			'linkTo'      => __( 'Link to', 'siblinks' ),
			'handled'     => __( 'Handled suggestions', 'siblinks' ),
			'allSugg'     => __( 'All the suggestions on the full screen', 'siblinks' ),
			'inbound'     => __( 'Pages that could link here', 'siblinks' ),
			'inAction'    => __( 'Find pages that could link here', 'siblinks' ),
			'published'   => __( 'You can search the site for existing pages that should link to the new page. The search uses one check.', 'siblinks' ),
			'noHint'      => __( 'No words were chosen for the link. Click "Choose other words", or select words in the editor and add a link.', 'siblinks' ),
			'shown'       => __( 'The words are selected and the link is copied. Press Ctrl+K (on a Mac: Cmd+K) and paste the link.', 'siblinks' ),
			'shownNoHint' => __( 'The sentence was found and the link is copied. Select the words to link, press Ctrl+K (on a Mac: Cmd+K) and paste.', 'siblinks' ),
			'notFound'    => __( 'The sentence was not found in the editor. The text may have changed since the check.', 'siblinks' ),
			'cantApply'   => __( 'A link cannot be added automatically in this block. Click "Show" and add the link yourself.', 'siblinks' ),
			'alreadyLink' => __( 'These words already have a link.', 'siblinks' ),
			'applied'     => __( 'The link was added. You can undo it with Ctrl+Z (on a Mac: Cmd+Z). Remember to save.', 'siblinks' ),
			'stale'       => __( 'The sentence changed since the check.', 'siblinks' ),
			'expired'     => __( 'This page has been open too long. Save your changes, reload the page and try again.', 'siblinks' ),
			'badResponse' => __( 'Unexpected answer from the site. Reload the page and try again.', 'siblinks' ),
			'netError'    => __( 'No connection to the site. Check the connection and try again.', 'siblinks' ),
			'prePublish'  => __( 'This page has internal link suggestions that were not handled yet.', 'siblinks' ),
			'openPanel'   => __( 'Open the suggestions', 'siblinks' ),
			'notOnPage'   => __( 'The sentence was not found on the page. It may have changed.', 'siblinks' ),
			'editPage'    => __( 'Edit the page', 'siblinks' ),
			'close'       => __( 'Close', 'siblinks' ),
			'collapse'    => __( 'Hide the suggestions', 'siblinks' ),
			'expand'      => __( 'Show the suggestions', 'siblinks' ),
			'openCount'   => __( 'Open suggestions', 'siblinks' ),
			'editAnchor'  => __( 'Choose other words', 'siblinks' ),
			'block'       => __( "Don't suggest this page", 'siblinks' ),
			'blockAsk'    => SibLinks_Admin::block_ask(),
			'pickHelp'    => __( 'Click the first word and the last word of the link text.', 'siblinks' ),
			'pickLast'    => __( 'Now click the last word.', 'siblinks' ),
			'anchorIs'    => __( 'Link text:', 'siblinks' ),
			'save'        => __( 'Save', 'siblinks' ),
			'cancel'      => __( 'Cancel', 'siblinks' ),
			'anchorSaved' => __( 'The link text was updated.', 'siblinks' ),
		);
	}

	private static function config( $post_id = 0 ) {
		return array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'siblinks_admin' ),
			'postId'  => (string) (int) $post_id,
			// The panels follow the direction of the user's admin language, not of the page content.
			'rtl'     => is_rtl() ? '1' : '',
			'i18n'    => self::i18n(),
		);
	}

	public static function block_editor() {
		if ( ! SibLinks_Settings::is_configured() || ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base || ! in_array( $screen->post_type, (array) SibLinks_Settings::get( 'post_types' ), true ) ) {
			return;
		}
		wp_enqueue_script( 'siblinks-anchor-picker', SIBLINKS_URL . 'assets/anchor-picker.js', array(), SIBLINKS_VERSION, true );
		self::register_textmatch();
		SibLinks_Admin::i18n_script(
			'siblinks-editor',
			'editor.js',
			array( 'siblinks-anchor-picker', 'siblinks-textmatch', 'wp-plugins', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-rich-text', 'wp-notices' )
		);
		wp_enqueue_style( 'siblinks-editor', SIBLINKS_URL . 'assets/editor.css', array(), SIBLINKS_VERSION );
		$cfg           = self::config();
		$pid           = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen argument.
		$cfg['canRun'] = $pid ? ( SibLinks_Jobs::user_can_run( $pid ) ? '1' : '' ) : ( current_user_can( (string) SibLinks_Settings::get( 'run_cap' ) ) ? '1' : '' );
		wp_localize_script( 'siblinks-editor', 'SIBLINKS_ED', $cfg );
	}

	public static function frontend() {
		// "1" shows the layer; "run" also starts a check (only with a valid run nonce, see run_requested()).
		$show = isset( $_GET['siblinks_show'] ) ? sanitize_key( wp_unslash( $_GET['siblinks_show'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display switch; a check starts only after run_requested() verifies its nonce.
		if ( '' === $show || '0' === $show || ! is_singular() || ! is_user_logged_in() || ! SibLinks_Settings::is_configured() ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || ! SibLinks_Admin::supported( $post ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		wp_enqueue_script( 'siblinks-anchor-picker', SIBLINKS_URL . 'assets/anchor-picker.js', array(), SIBLINKS_VERSION, true );
		self::register_textmatch();
		SibLinks_Admin::i18n_script( 'siblinks-overlay', 'overlay.js', array( 'siblinks-anchor-picker', 'siblinks-textmatch' ) );
		wp_enqueue_style( 'siblinks-overlay', SIBLINKS_URL . 'assets/overlay.css', array(), SIBLINKS_VERSION );
		$cfg            = self::config( $post->ID );
		$cfg['autorun'] = ( 'run' === $show && SibLinks_Admin::run_requested( $post->ID ) ) ? '1' : '';
		$cfg['canRun']  = ( SibLinks_Jobs::user_can_run( $post->ID ) && SibLinks_Jobs::checkable_status( $post->ID ) ) ? '1' : '';
		wp_localize_script( 'siblinks-overlay', 'SIBLINKS_OV', $cfg );
	}
}
