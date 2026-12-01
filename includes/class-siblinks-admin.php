<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin screens: settings, suggestions page, row actions, metabox, admin bar, AJAX.
 */
class SibLinks_Admin {

	const PAGE     = 'siblinks-suggestions';
	const SETTINGS = 'siblinks-settings';

	/** The SibLinks mark (viewBox 0 0 64 64) as one even-odd path. assets/editor.js has the same path. */
	const MARK_PATH = 'M54.4 12.7L54 11.5L53.6 10.8L52.9 9.7L52 8.8L50.9 8.2L50.1 7.8L49.3 7.6L48 7.5L46.7 7.6L45.9 7.8L45.1 8.2L44 8.8L43.4 9.4L42.9 10L24 10L22.8 10.1L21.8 10.2L20.8 10.4L19.8 10.7L18.9 11.1L18 11.5L17.1 12L16.2 12.6L14.9 13.7L14.2 14.4L13.4 15.5L12.5 17L11.9 18.2L11.4 19.8L11.2 20.8L11 22.1L11 23.2L11.1 24.9L11.3 25.9L11.6 26.9L12.1 28.1L12.8 29.7L13.6 30.8L14.7 32.1L15.4 32.8L16.5 33.6L18 34.5L19.2 35.1L20.1 35.4L21.8 35.8L23.1 36L24.8 36L24.6 35.6L25.1 36.6L25.8 37.4L26.6 38.2L27.4 38.9L28.8 39.6L29.9 40L30.9 40.2L32 40.2L33.6 40.1L34.7 39.8L35.6 39.4L37 38.5L37.8 37.8L38.5 37L39.2 36L40.4 36L41.5 36.2L42.3 36.5L42.9 37L43.5 37.5L44 38.1L44.6 39.1L44.9 39.8L45 40.6L45 41.4L44.9 42.2L44.6 42.9L44 43.9L43.5 44.5L42.9 45L41.9 45.6L41.2 45.9L40.4 46L21.1 46L20.3 45.1L19.6 44.6L18.9 44.2L17.7 43.7L16.8 43.6L15.6 43.5L14.7 43.6L13.5 44L12.8 44.4L12 44.8L11.4 45.4L10.8 46L10.4 46.8L10 47.5L9.6 48.7L9.5 50L9.6 50.8L9.7 51.7L10 52.5L10.4 53.2L10.8 54L11.4 54.6L12.4 55.4L13.5 56L14.7 56.4L16 56.5L17.3 56.4L18.1 56.2L18.9 55.8L20 55.2L20.6 54.6L21.1 54L40 54L41.2 53.9L42.2 53.8L43.2 53.6L44.2 53.3L45.1 52.9L46.7 52.2L47.5 51.6L48.3 51L49.1 50.3L49.8 49.6L50.6 48.5L51.2 47.7L51.9 46.1L52.3 45.2L52.7 43.9L52.9 42.9L53 41.2L53 40.1L52.8 38.8L52.4 37.1L52.1 36.2L51.5 35L50.6 33.5L49.8 32.4L49.1 31.7L48.3 31L46.9 30L45.8 29.3L44.2 28.7L43.2 28.4L42.2 28.2L40.9 28L39.2 28L39.4 28.4L38.9 27.4L38.2 26.6L37.4 25.8L36.6 25.1L35.2 24.4L34.1 24L33.1 23.8L32 23.8L30.4 23.9L29.3 24.2L28.4 24.6L27 25.5L26.2 26.2L25.5 27L24.8 28L23.6 28L22.5 27.8L21.7 27.5L21.1 27L20.2 26.2L19.7 25.6L19.4 24.9L19.1 24.2L19 23L19.1 22.2L19.2 21.5L19.5 20.7L20 20.1L20.5 19.5L21.4 18.7L22.1 18.4L22.8 18.1L23.6 18L42.9 18L43.7 18.9L44.4 19.4L45.1 19.8L45.9 20.2L46.7 20.4L48 20.5L48.8 20.4L49.7 20.3L50.9 19.8L52 19.2L52.9 18.3L53.6 17.3L54.2 16.1L54.4 14.8L54.5 14ZM36.7 32.9L36.4 33.8L35.9 34.6L35.4 35.4L34.6 35.9L33.8 36.4L32.9 36.7L32 36.8L31.1 36.7L30.2 36.4L29.4 35.9L28.6 35.4L28.1 34.6L27.6 33.8L27.3 32.9L27.2 32L27.3 31.1L27.6 30.2L28.1 29.4L28.6 28.6L29.4 28.1L30.2 27.6L31.1 27.3L32 27.2L32.9 27.3L33.8 27.6L34.6 28.1L35.4 28.6L35.9 29.4L36.4 30.2L36.7 31.1L36.8 32Z';

	public static function init() {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_init', array( 'SibLinks_Settings', 'register' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menus' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_action' ), 10, 2 );
		add_filter( 'page_row_actions', array( __CLASS__, 'row_action' ), 10, 2 );
		add_action( 'add_meta_boxes', array( __CLASS__, 'metabox' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SIBLINKS_FILE ), array( __CLASS__, 'plugin_links' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'plugin_meta' ), 10, 2 );

		add_action( 'wp_ajax_siblinks_start', array( __CLASS__, 'ajax_start' ) );
		add_action( 'wp_ajax_siblinks_poll', array( __CLASS__, 'ajax_poll' ) );
		add_action( 'wp_ajax_siblinks_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_siblinks_test', array( __CLASS__, 'ajax_test' ) );
		add_action( 'wp_ajax_siblinks_list', array( __CLASS__, 'ajax_list' ) );
		add_action( 'wp_ajax_siblinks_anchor', array( __CLASS__, 'ajax_anchor' ) );
		add_action( 'wp_ajax_siblinks_block_target', array( __CLASS__, 'ajax_block_target' ) );
	}

	public static function page_url( $post_id = 0, $run = false ) {
		$args = array( 'page' => self::PAGE );
		if ( $post_id ) {
			$args['post_id'] = (int) $post_id;
		}
		if ( $run && $post_id ) {
			// A link that starts a check carries a nonce, so a link sent by someone else cannot.
			$args['run']          = 1;
			$args['siblinks_run'] = self::run_nonce( $post_id );
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	public static function run_nonce( $post_id ) {
		return wp_create_nonce( 'siblinks_run_' . (int) $post_id );
	}

	/** True only for a run link created for this user and post, and when the user may run checks. */
	public static function run_requested( $post_id ) {
		$nonce = isset( $_GET['siblinks_run'] ) ? sanitize_text_field( wp_unslash( $_GET['siblinks_run'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- this is the nonce; verified on the next line.
		if ( ! $post_id || '' === $nonce || ! wp_verify_nonce( $nonce, 'siblinks_run_' . (int) $post_id ) ) {
			return false;
		}
		return SibLinks_Jobs::user_can_run( $post_id );
	}

	/** On-page layer URL; with $run the layer starts a check (nonce-protected). */
	public static function overlay_url( $post_id, $run = false ) {
		$args = array( 'siblinks_show' => $run ? 'run' : '1' );
		if ( $run ) {
			$args['siblinks_run'] = self::run_nonce( $post_id );
		}
		return add_query_arg( $args, get_permalink( $post_id ) );
	}

	public static function supported( $post ) {
		return $post && in_array( $post->post_type, (array) SibLinks_Settings::get( 'post_types' ), true );
	}

	/** True when the post is edited in the classic editor (not the block editor, not Elementor). */
	public static function uses_classic( $post ) {
		$post = get_post( $post );
		// use_block_editor_for_post() is in wp-includes from 6.1; before that only in wp-admin.
		if ( ! $post || ! function_exists( 'use_block_editor_for_post' ) ) {
			return false;
		}
		return ! SibLinks_Content::is_elementor( $post->ID ) && ! use_block_editor_for_post( $post );
	}

	/**
	 * The edit screen, at the "Internal links" box. It never starts a check by itself: a check uses
	 * one of the customer's checks, so it runs only when the user clicks the button in the box.
	 */
	public static function classic_url( $post_id ) {
		$url = get_edit_post_link( $post_id, 'raw' );
		return $url ? $url . '#siblinks-box' : self::page_url( $post_id );
	}

	// ------------------------------------------------------------- wiring

	/** Hook suffixes of our screens, as WordPress returned them (the submenu ones depend on the menu title). */
	private static $hooks = array(
		'dash'     => '',
		'queue'    => '',
		'health'   => '',
		'settings' => '',
	);

	/** A menu of its own: the links dashboard, link health and the settings. */
	public static function menus() {
		self::$hooks['dash'] = (string) add_menu_page( 'SibLinks', 'SibLinks', 'edit_posts', self::PAGE, array( __CLASS__, 'render_page' ), self::menu_icon(), 26 );
		add_submenu_page( self::PAGE, __( 'SibLinks: Links dashboard', 'siblinks' ), __( 'Links dashboard', 'siblinks' ), 'edit_posts', self::PAGE, array( __CLASS__, 'render_page' ) );
		// "To approve", with the number of suggestions that wait (the way WordPress shows pending comments).
		$waiting = SibLinks_Settings::is_configured() ? SibLinks_Queue::count() : 0;
		$bubble  = '';
		if ( $waiting ) {
			$bubble = ' <span class="awaiting-mod"><span class="screen-reader-text">' . esc_html__( 'Suggestions waiting:', 'siblinks' ) . '</span> <span class="siblinks-q-bubble">' . esc_html( number_format_i18n( $waiting ) ) . '</span></span>';
		}
		self::$hooks['queue']    = (string) add_submenu_page( self::PAGE, __( 'SibLinks: To approve', 'siblinks' ), esc_html__( 'To approve', 'siblinks' ) . $bubble, 'edit_posts', SibLinks_Queue::PAGE, array( 'SibLinks_Queue', 'render' ) );
		self::$hooks['health']   = (string) add_submenu_page( self::PAGE, __( 'Link health', 'siblinks' ), __( 'Link health', 'siblinks' ), SibLinks_Health::CAP, SibLinks_Health::PAGE, array( 'SibLinks_Health', 'render' ) );
		self::$hooks['settings'] = (string) add_submenu_page( self::PAGE, __( 'SibLinks: Settings', 'siblinks' ), __( 'Settings', 'siblinks' ), 'manage_options', self::SETTINGS, array( 'SibLinks_Settings', 'render' ) );
	}

	/**
	 * The menu icon: the mark as an SVG data URI with one filled path. WordPress paints a data URI
	 * icon in the colors of the admin color scheme (it rewrites the fill), like a dashicon.
	 */
	private static function menu_icon() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><path fill="black" fill-rule="evenodd" d="' . self::MARK_PATH . '"/></svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the format WordPress expects for a menu icon.
	}

	public static function settings_url() {
		return admin_url( 'admin.php?page=' . self::SETTINGS );
	}

	public static function plugin_links( $links ) {
		$own = array();
		if ( SibLinks_Settings::is_configured() ) {
			$own[] = '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Links dashboard', 'siblinks' ) . '</a>';
			$own[] = '<a href="' . esc_url( self::settings_url() ) . '">' . esc_html__( 'Settings', 'siblinks' ) . '</a>';
		} else {
			$own[] = '<a href="' . esc_url( self::settings_url() ) . '"><strong>' . esc_html__( 'Connect', 'siblinks' ) . '</strong></a>';
		}
		return array_merge( $own, $links );
	}

	/** Links under the plugin's description on the Plugins screen. */
	public static function plugin_meta( $meta, $file ) {
		if ( plugin_basename( SIBLINKS_FILE ) !== $file ) {
			return $meta;
		}
		$links = array(
			'https://www.siblinks.co.il/faq/'     => __( 'Help', 'siblinks' ),
			'https://www.siblinks.co.il/contact/' => __( 'Contact us', 'siblinks' ),
			'https://app.siblinks.co.il/'         => __( 'Customer area', 'siblinks' ),
		);
		foreach ( $links as $url => $label ) {
			$meta[] = '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $label ) . '</a>';
		}
		return $meta;
	}

	/**
	 * Enqueue a script that uses wp.i18n, with its translations (from the language pack, when there is one).
	 *
	 * @param string $handle Script handle.
	 * @param string $file   File name in assets/.
	 * @param array  $deps   Dependencies (wp-i18n is added).
	 */
	public static function i18n_script( $handle, $file, array $deps = array() ) {
		$deps[] = 'wp-i18n';
		wp_enqueue_script( $handle, SIBLINKS_URL . 'assets/' . $file, array_values( array_unique( $deps ) ), SIBLINKS_VERSION, true );
		wp_set_script_translations( $handle, 'siblinks' );
	}

	public static function assets( $hook ) {
		if ( 'post.php' === $hook ) {
			self::classic_assets();
			return;
		}
		if ( '' === $hook || ! in_array( $hook, self::$hooks, true ) ) {
			return;
		}
		wp_enqueue_style( 'siblinks-admin', SIBLINKS_URL . 'assets/admin.css', array(), SIBLINKS_VERSION );
		if ( self::$hooks['health'] === $hook ) {
			wp_enqueue_script( 'siblinks-health', SIBLINKS_URL . 'assets/health.js', array(), SIBLINKS_VERSION, true );
			wp_localize_script(
				'siblinks-health',
				'SibLinksHealth',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'siblinks_admin' ),
					'i18n'    => array(
						'copied'     => __( 'Copied', 'siblinks' ),
						'copyFailed' => __( 'Copying failed. Select the address and copy it yourself.', 'siblinks' ),
						'confirm'    => __( 'Scan the whole site again? The scan runs in the background and can take a while on a large site. Meanwhile some lists on the dashboard are not shown.', 'siblinks' ),
						'working'    => __( 'Starting…', 'siblinks' ),
						'failed'     => __( 'The action failed. Try again.', 'siblinks' ),
						'fixOne'     => __( 'Replace this link in the page with the right address? WordPress keeps the current version of the page in its revisions, so it can be restored.', 'siblinks' ),
						'fixAll'     => __( 'Replace all the links of this page that go through a redirect with the right addresses? WordPress keeps the current version of the page in its revisions, so it can be restored.', 'siblinks' ),
						'noRevs'     => __( 'Revisions are turned off on this site, so this change cannot be undone from WordPress.', 'siblinks' ),
						'fixing'     => __( 'Fixing…', 'siblinks' ),
						'expired'    => __( 'This page has been open too long. Reload the page and try again.', 'siblinks' ),
					),
				)
			);
			return;
		}
		wp_enqueue_script( 'siblinks-anchor-picker', SIBLINKS_URL . 'assets/anchor-picker.js', array(), SIBLINKS_VERSION, true );
		if ( self::$hooks['queue'] === $hook ) {
			wp_enqueue_style( 'siblinks-queue', SIBLINKS_URL . 'assets/queue.css', array( 'siblinks-admin' ), SIBLINKS_VERSION );
			wp_enqueue_script( 'siblinks-queue', SIBLINKS_URL . 'assets/queue.js', array( 'siblinks-anchor-picker' ), SIBLINKS_VERSION, true );
			wp_localize_script( 'siblinks-queue', 'SibLinksQueue', SibLinks_Queue::script_data() );
			return;
		}
		self::i18n_script( 'siblinks-admin', 'admin.js', array( 'siblinks-anchor-picker' ) );

		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen argument.
		if ( self::$hooks['dash'] === $hook && ! $post_id ) {
			self::i18n_script( 'siblinks-dashboard', 'dashboard.js' );
			wp_localize_script(
				'siblinks-dashboard',
				'SibLinksDash',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'siblinks_admin' ),
					'i18n'    => array(
						'prioritized' => __( 'Preferred', 'siblinks' ),
						'noneLeft'    => self::none_left_text(),
						'failed'      => __( 'The action failed. Try again.', 'siblinks' ),
						'expired'     => __( 'This page has been open too long. Save your changes, reload the page and try again.', 'siblinks' ),
						'netError'    => __( 'No connection to the site. Check your internet connection and try again.', 'siblinks' ),
						'gscClear'    => __( 'Delete the Search Console data from this site?', 'siblinks' ),
					),
				)
			);
		}
		wp_localize_script(
			'siblinks-admin',
			'SibLinks',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'siblinks_admin' ),
				'postId'  => $post_id,
				// wp_localize_script() stringifies values ("0" is truthy in JS), so use '1' or ''.
				'autorun' => ( ! empty( $_GET['run'] ) && self::run_requested( $post_id ) ) ? '1' : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- run_requested() verifies the run nonce.
				'pageUrl' => $post_id ? self::page_url( $post_id ) : '',
				'i18n'    => array(
					'starting'    => __( 'Collecting the page content and sending it for a check…', 'siblinks' ),
					'queued'      => __( 'Waiting in line…', 'siblinks' ),
					'processing'  => __( 'Finding suggestions…', 'siblinks' ),
					'done'        => __( 'The check is done. Loading the suggestions…', 'siblinks' ),
					'retrying'    => __( 'No answer from the server right now. Trying again…', 'siblinks' ),
					'gaveUp'      => __( 'No answer from the server for a long time. The check goes on in the background. You can reload the page later.', 'siblinks' ),
					'copied'      => __( 'Copied', 'siblinks' ),
					'copyFailed'  => __( 'Copying failed. The link:', 'siblinks' ),
					'testing'     => __( 'Testing the connection…', 'siblinks' ),
					'expired'     => __( 'This page has been open too long. Save your changes, reload the page and try again.', 'siblinks' ),
					'badResponse' => __( 'Unexpected answer from the site. Reload the page and try again.', 'siblinks' ),
					'netError'    => __( 'No connection to the site. Check your internet connection and try again.', 'siblinks' ),
					'markedDone'  => __( 'Marked as done.', 'siblinks' ),
					'markedNo'    => __( 'Marked as not relevant.', 'siblinks' ),
					'undo'        => __( 'Undo', 'siblinks' ),
					'restored'    => __( 'The suggestion is back on the list.', 'siblinks' ),
					'failed'      => __( 'The update failed. Try again.', 'siblinks' ),
					'pickHelp'    => __( 'Click the first word and the last word of the link text.', 'siblinks' ),
					'pickLast'    => __( 'Now click the last word.', 'siblinks' ),
					'anchorIs'    => __( 'Link text:', 'siblinks' ),
					'save'        => __( 'Save', 'siblinks' ),
					'cancel'      => __( 'Cancel', 'siblinks' ),
					'blockAsk'    => self::block_ask(),
					'blocked'     => __( 'This page will not be suggested any more.', 'siblinks' ),
					'inConfirm'   => __( 'Look for pages that could link to this page? The search uses one check.', 'siblinks' ),
					'inStarting'  => __( 'Choosing matching pages…', 'siblinks' ),
					'inSending'   => __( 'Reading the chosen pages and sending them…', 'siblinks' ),
					'inSearching' => __( 'Looking for matching sentences…', 'siblinks' ),
					'inDone'      => __( 'The search is done. Loading the results…', 'siblinks' ),
					'adding'      => __( 'Adding the link…', 'siblinks' ),
					'removing'    => __( 'Removing the link…', 'siblinks' ),
				),
			)
		);
	}

	/** The suggestions panel in the classic editor's "Internal links" box. */
	private static function classic_assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = get_post();
		if ( ! $screen || $screen->is_block_editor() || ! $post || ! SibLinks_Settings::is_configured()
			|| ! self::supported( $post ) || 'auto-draft' === $post->post_status
			|| SibLinks_Content::is_elementor( $post->ID ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		wp_enqueue_style( 'siblinks-classic', SIBLINKS_URL . 'assets/classic.css', array(), SIBLINKS_VERSION );
		wp_enqueue_script( 'siblinks-anchor-picker', SIBLINKS_URL . 'assets/anchor-picker.js', array(), SIBLINKS_VERSION, true );
		SibLinks_Editor::register_textmatch();
		self::i18n_script( 'siblinks-classic', 'classic.js', array( 'siblinks-anchor-picker', 'siblinks-textmatch' ) );

		$can_run = SibLinks_Jobs::user_can_run( $post->ID ) && SibLinks_Jobs::checkable_status( $post->ID );
		wp_localize_script(
			'siblinks-classic',
			'SIBLINKS_CL',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'siblinks_admin' ),
				'postId'     => (string) (int) $post->ID,
				// wp_localize_script() stringifies values ("0" is truthy in JS), so use '1' or ''.
				'canRun'     => $can_run ? '1' : '',
				'canBlock'   => current_user_can( 'edit_others_posts' ) ? '1' : '',
				'pageUrl'    => self::page_url( $post->ID ),
				'inboundUrl' => SibLinks_Inbound::can_run( $post->ID ) ? SibLinks_Inbound::url( $post->ID ) : '',
				'i18n'       => array_merge(
					SibLinks_Editor::i18n(),
					array(
						'appliedClassic'    => __( 'The link was added. You can undo it with Ctrl+Z (on a Mac: Cmd+Z). To keep it, click "Update".', 'siblinks' ),
						'addedNote'         => __( 'The link was added. The suggestion will be marked as done after you save the page.', 'siblinks' ),
						'cantApply'         => __( 'The link cannot be added automatically here. The words are selected and the link is copied: press Ctrl+K (on a Mac: Cmd+K) and paste.', 'siblinks' ),
						'textCantApply'     => __( 'In the "Text" tab a link can be added automatically only when there is no formatting inside the words. Switch to "Visual" and try again, or add the link yourself. The link is copied.', 'siblinks' ),
						'textOnlyCantApply' => __( 'The link cannot be added automatically here. The words are selected and the link is copied: add the link yourself.', 'siblinks' ),
						'noEditor'          => __( 'The regular editor is hidden on this page, for example by a page builder. The link is copied: add it yourself in the page builder.', 'siblinks' ),
						'shownText'         => __( 'The words are selected in the "Text" tab and the link is copied.', 'siblinks' ),
						'textNotFound'      => __( 'The sentence was not found in the "Text" tab. It may have formatting or a link in it. Switch to "Visual" and try again.', 'siblinks' ),
						'unsavedRun'        => __( 'This page has unsaved changes. The check runs on the saved version. Check anyway?', 'siblinks' ),
						'savedOnlyShort'    => __( 'The check runs on the saved version of the page.', 'siblinks' ),
						'markedDone'        => __( 'Marked as done.', 'siblinks' ),
						'markedNo'          => __( 'Marked as not relevant.', 'siblinks' ),
						'undo'              => __( 'Undo', 'siblinks' ),
						'restored'          => __( 'The suggestion is back on the list.', 'siblinks' ),
						'blocked'           => __( 'This page will not be suggested any more.', 'siblinks' ),
						'updateFailed'      => __( 'The update failed. Try again.', 'siblinks' ),
						'retrying'          => __( 'No answer from the server right now. Trying again…', 'siblinks' ),
						'gaveUp'            => __( 'No answer from the server for a long time. The check goes on in the background. You can reload the page later.', 'siblinks' ),
					)
				),
			)
		);
	}

	/** Confirmation before "don't suggest this page": only admins can undo it in the settings. */
	public static function block_ask() {
		return current_user_can( 'manage_options' )
			/* translators: %s: title of the page. */
			? __( 'Stop suggesting links to the page "%s" anywhere on the site? You can undo this in the settings, under "Excluded pages".', 'siblinks' )
			/* translators: %s: title of the page. */
			: __( 'Stop suggesting links to the page "%s" anywhere on the site? The site admin can undo this in the settings.', 'siblinks' );
	}

	/** "Link suggestions (3)": the row action and admin bar label for a page with open suggestions. */
	private static function suggestions_label( $count ) {
		/* translators: %s: number of open suggestions. */
		return sprintf( __( 'Link suggestions (%s)', 'siblinks' ), number_format_i18n( (int) $count ) );
	}

	public static function row_action( $actions, $post ) {
		if ( self::supported( $post ) && current_user_can( 'edit_post', $post->ID ) && SibLinks_Jobs::checkable_status( $post->ID ) ) {
			// Posts edited in the classic editor open the edit screen, where the box lists the suggestions.
			$classic = self::uses_classic( $post );
			$count   = SibLinks_Jobs::count_new( $post->ID );
			if ( $count ) {
				$url                 = $classic ? self::classic_url( $post->ID ) : self::page_url( $post->ID );
				$actions['siblinks'] = '<a href="' . esc_url( $url ) . '">' . esc_html( self::suggestions_label( $count ) ) . '</a>';
			} elseif ( SibLinks_Jobs::user_can_run( $post->ID ) ) {
				$url                 = $classic ? self::classic_url( $post->ID ) : self::page_url( $post->ID, true );
				$actions['siblinks'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Suggest links', 'siblinks' ) . '</a>';
			}
		}
		return $actions;
	}

	public static function metabox() {
		foreach ( (array) SibLinks_Settings::get( 'post_types' ) as $type ) {
			// Classic editor only: the block editor has its own sidebar panel.
			add_meta_box( 'siblinks-box', __( 'Internal links', 'siblinks' ), array( __CLASS__, 'render_metabox' ), $type, 'side', 'core', array( '__back_compat_meta_box' => true ) );
			self::place_after_publish( $type );
		}
	}

	/**
	 * Show the box right under "Publish": editors expect "Publish" at the top of the column, and this
	 * keeps the suggestions next to the editor. WordPress lists boxes of the same priority in the order
	 * they were added, and "Publish", "Categories" and "Tags" are added (as 'core') before
	 * add_meta_boxes runs, so the box is moved to follow "Publish". An order the user set by dragging
	 * boxes is kept by WordPress as before.
	 *
	 * @param string $screen_id Screen id (the post type on the edit screen).
	 */
	private static function place_after_publish( $screen_id ) {
		global $wp_meta_boxes;
		$core = $wp_meta_boxes[ $screen_id ]['side']['core'] ?? null;
		if ( ! is_array( $core ) || ! isset( $core['siblinks-box'], $core['submitdiv'] ) ) {
			return; // no "Publish" box here: leave the order as it is
		}
		$box = $core['siblinks-box'];
		unset( $core['siblinks-box'] );
		$ordered = array();
		foreach ( $core as $id => $item ) {
			$ordered[ $id ] = $item;
			if ( 'submitdiv' === $id ) {
				$ordered['siblinks-box'] = $box;
			}
		}
		$wp_meta_boxes[ $screen_id ]['side']['core'] = $ordered; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reorders our own box only.
	}

	public static function render_metabox( $post ) {
		if ( ! SibLinks_Settings::is_configured() ) {
			printf(
				'<p>%1$s <a href="%2$s">%3$s</a></p>',
				esc_html__( 'The plugin is not connected to the server yet.', 'siblinks' ),
				esc_url( self::settings_url() ),
				esc_html__( 'Go to settings', 'siblinks' )
			);
			return;
		}
		if ( 'auto-draft' === $post->post_status ) {
			echo '<p>' . esc_html__( 'Save the page as a draft to get link suggestions.', 'siblinks' ) . '</p>';
			return;
		}
		if ( SibLinks_Content::is_elementor( $post->ID ) ) {
			printf(
				'<p>%1$s</p><p><a class="button" href="%2$s">%3$s</a></p>',
				esc_html__( 'This page is built with Elementor. The suggestions are shown in the Elementor editor.', 'siblinks' ),
				esc_url( SibLinks_Content::edit_url( $post->ID ) ),
				esc_html__( 'Open in Elementor', 'siblinks' )
			);
			return;
		}
		// classic.js replaces this with the full panel; without JavaScript the links below still work.
		echo '<div id="siblinks-cl">';
		self::render_metabox_fallback( $post );
		echo '</div>';
	}

	/** Short status with links to the suggestions screen (shown until classic.js builds the panel). */
	private static function render_metabox_fallback( $post ) {
		$count = SibLinks_Jobs::count_new( $post->ID );
		$job   = SibLinks_Jobs::latest_job( $post->ID );
		echo '<p>';
		if ( $job && 'done' === $job['status'] ) {
			/* translators: 1: number of open suggestions (e.g. "3 open suggestions"), 2: time since the last check (e.g. "5 mins ago"). */
			echo esc_html( sprintf( __( '%1$s. Last check %2$s.', 'siblinks' ), self::count_label( $count ), self::ago( $job['updated_at'] ) ) );
		} elseif ( $job && in_array( $job['status'], SibLinks_Jobs::OPEN, true ) ) {
			esc_html_e( 'A check is running.', 'siblinks' );
		} elseif ( $job ) {
			esc_html_e( 'The last check failed.', 'siblinks' );
		} else {
			esc_html_e( 'This page has not been checked yet.', 'siblinks' );
		}
		echo '</p><p>';
		if ( SibLinks_Jobs::user_can_run( $post->ID ) && SibLinks_Jobs::checkable_status( $post->ID ) ) {
			printf(
				'<a class="button" href="%1$s" target="_blank" rel="noopener">%2$s</a> ',
				esc_url( self::page_url( $post->ID, true ) ),
				esc_html( $job ? __( 'Check again', 'siblinks' ) : __( 'Check now', 'siblinks' ) )
			);
		}
		if ( $count ) {
			printf( '<a href="%1$s" target="_blank" rel="noopener">%2$s</a>', esc_url( self::page_url( $post->ID ) ), esc_html__( 'See the suggestions', 'siblinks' ) );
		}
		echo '</p><p class="description">' . esc_html__( 'The check runs on the last saved version.', 'siblinks' ) . '</p>';
	}

	public static function admin_bar( $bar ) {
		if ( is_admin() || ! is_singular() || ! is_user_logged_in() || ! SibLinks_Settings::is_configured() ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || ! self::supported( $post ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		$count   = SibLinks_Jobs::count_new( $post->ID );
		$can_run = SibLinks_Jobs::user_can_run( $post->ID ) && SibLinks_Jobs::checkable_status( $post->ID );
		if ( ! $count && ! $can_run ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'siblinks',
				'title' => esc_html( $count ? self::suggestions_label( $count ) : __( 'Suggest internal links', 'siblinks' ) ),
				// Opens the on-page layer (works with any page builder); the run variant starts a check.
				'href'  => self::overlay_url( $post->ID, ! $count ),
			)
		);
	}

	// ------------------------------------------------------------- AJAX

	/** Every AJAX handler checks its nonce first (check_ajax_referer) and calls this when it fails. */
	private static function nonce_failed() {
		wp_send_json_error( array( 'message' => __( 'This page has been open too long. Save your changes, reload the page and try again.', 'siblinks' ) ), 403 );
	}

	/** Permission to work on this post (the nonce was already checked by the caller). */
	private static function check( $post_id ) {
		if ( ! $post_id || ! get_post( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to edit this page.', 'siblinks' ) ), 403 );
		}
	}

	private static function job_json( $job, $warning = '' ) {
		return array(
			'status'  => $job ? SibLinks_Jobs::public_status( $job ) : 'none',
			'error'   => ! empty( $job['error'] ) ? SibLinks_Api::error_message( $job['error'] ) : '',
			'warning' => $warning,
			'started' => ! empty( $job['created_at'] ) ? strtotime( $job['created_at'] . ' UTC' ) : 0,
			'credits' => self::credits_text(),
			'now'     => time(),
		);
	}

	public static function ajax_start() {
		if ( ! check_ajax_referer( 'siblinks_admin', 'nonce', false ) ) {
			self::nonce_failed();
		}
		$post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) );
		self::check( $post_id );
		$job = SibLinks_Jobs::start( $post_id );
		if ( is_wp_error( $job ) ) {
			wp_send_json_error( array( 'message' => $job->get_error_message() ) );
		}
		wp_send_json_success( self::job_json( $job ) );
	}

	public static function ajax_poll() {
		if ( ! check_ajax_referer( 'siblinks_admin', 'nonce', false ) ) {
			self::nonce_failed();
		}
		$post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) );
		self::check( $post_id );
		$job = SibLinks_Jobs::latest_job( $post_id );
		if ( ! $job ) {
			wp_send_json_error( array( 'message' => __( 'No check was found for this page. Click "Check the page".', 'siblinks' ) ) );
		}
		$before = $job['updated_at'];
		$job    = SibLinks_Jobs::poll( $job );
		$warn   = ( in_array( $job['status'], SibLinks_Jobs::OPEN, true ) && $job['updated_at'] === $before && SibLinks_Jobs::$last_error ) ? SibLinks_Jobs::$last_error : '';
		wp_send_json_success( self::job_json( $job, $warn ) );
	}

	public static function ajax_status() {
		if ( ! check_ajax_referer( 'siblinks_admin', 'nonce', false ) ) {
			self::nonce_failed();
		}
		$id     = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		$status = sanitize_key( wp_unslash( $_POST['status'] ?? '' ) );
		$row    = SibLinks_Jobs::suggestion( $id );
		if ( ! $row || ! current_user_can( 'edit_post', (int) $row['post_id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to update this suggestion.', 'siblinks' ) ), 403 );
		}
		if ( ! SibLinks_Jobs::set_suggestion_status( $id, $status ) ) {
			wp_send_json_error( array( 'message' => __( 'The update failed. Try again.', 'siblinks' ) ) );
		}
		wp_send_json_success( array( 'status' => $status ) );
	}

	/**
	 * "15 checks left" (empty when there is no limit or it is unknown). Monthly quotas say
	 * "this month"; account checks (packs) do not.
	 * Uses the cached plan only: never calls the server while rendering a page.
	 */
	public static function credits_text() {
		$plan = get_transient( 'siblinks_plan' );
		if ( ! is_array( $plan ) || ! isset( $plan['credits_remaining'] ) || null === $plan['credits_remaining'] ) {
			return '';
		}
		$n       = (int) $plan['credits_remaining'];
		$credits = SibLinks_Api::uses_credits( $plan );
		if ( 0 === $n ) {
			return $credits ? __( 'No checks left.', 'siblinks' ) : __( 'No checks left this month.', 'siblinks' );
		}
		if ( $credits ) {
			/* translators: %s: number of checks left. */
			return sprintf( _n( '%s check left.', '%s checks left.', $n, 'siblinks' ), number_format_i18n( $n ) );
		}
		/* translators: %s: number of checks left this month. */
		return sprintf( _n( '%s check left this month.', '%s checks left this month.', $n, 'siblinks' ), number_format_i18n( $n ) );
	}

	/** Few checks left: under 10% of a monthly quota, or 5 or fewer account checks. */
	public static function credits_low() {
		$plan = get_transient( 'siblinks_plan' );
		if ( ! is_array( $plan ) || ! isset( $plan['credits_remaining'] ) || null === $plan['credits_remaining'] ) {
			return false;
		}
		if ( SibLinks_Api::uses_credits( $plan ) ) {
			return (int) $plan['credits_remaining'] <= 5;
		}
		if ( empty( $plan['monthly_checks'] ) ) {
			return false;
		}
		return (int) $plan['credits_remaining'] <= max( 1, (int) ( 0.1 * (int) $plan['monthly_checks'] ) );
	}

	/** The "out of checks" text for a customer, with the right wording for the plan. */
	public static function none_left_text() {
		return SibLinks_Api::out_of_checks_text();
	}

	/** Save the anchor the user picked. It must be words of the suggested sentence. */
	public static function ajax_anchor() {
		if ( ! check_ajax_referer( 'siblinks_admin', 'nonce', false ) ) {
			self::nonce_failed();
		}
		$id     = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		$anchor = trim( sanitize_textarea_field( wp_unslash( $_POST['anchor'] ?? '' ) ) ); // then checked against the sentence below
		$row    = SibLinks_Jobs::suggestion( $id );
		if ( ! $row || ! current_user_can( 'edit_post', (int) $row['post_id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to update this suggestion.', 'siblinks' ) ), 403 );
		}
		if ( '' === $anchor || strlen( $anchor ) > 255 || false === strpos( $row['sentence'], $anchor )
			|| count( preg_split( '/\s+/u', $anchor ) ) > 12 ) {
			wp_send_json_error( array( 'message' => __( 'Choose words from the sentence, up to 12 words.', 'siblinks' ) ) );
		}
		global $wpdb;
		$wpdb->update( SibLinks_DB::suggestions_table(), array( 'anchor_hint' => $anchor ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; no WordPress API for it.
		wp_send_json_success( array( 'anchor' => $anchor ) );
	}

	/** Stop suggesting a target page anywhere on the site. */
	public static function ajax_block_target() {
		if ( ! check_ajax_referer( 'siblinks_admin', 'nonce', false ) ) {
			self::nonce_failed();
		}
		$target = absint( wp_unslash( $_POST['target'] ?? 0 ) );
		if ( ! $target || ! get_post( $target ) || ! current_user_can( 'edit_others_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to change the list of excluded pages.', 'siblinks' ) ), 403 );
		}
		SibLinks_Settings::exclude_target( $target );
		global $wpdb;
		$t = SibLinks_DB::suggestions_table();
		$n = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'dismissed' WHERE target_id = %d AND status = 'new'", $t, $target ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; no WordPress API for it.
		wp_send_json_success( array( 'dismissed' => (int) $n ) );
	}

	/** Suggestions for one post, shared by the editor panel and the on-page layer. */
	public static function ajax_list() {
		if ( ! check_ajax_referer( 'siblinks_admin', 'nonce', false ) ) {
			self::nonce_failed();
		}
		$post_id = absint( wp_unslash( $_POST['post_id'] ?? 0 ) );
		self::check( $post_id );
		wp_send_json_success( self::list_payload( $post_id ) );
	}

	/** Title of a page for display, with a stand-in when it has none. */
	public static function title( $post_id ) {
		$title = get_the_title( $post_id );
		return '' !== (string) $title ? $title : __( '(no title)', 'siblinks' );
	}

	public static function list_payload( $post_id ) {
		$recon = SibLinks_Jobs::reconcile( $post_id );
		$job   = SibLinks_Jobs::latest_job( $post_id );
		$items = array();
		foreach ( SibLinks_Jobs::suggestions( $post_id ) as $it ) {
			$target = (int) $it['target_id'];
			$url    = get_permalink( $target );
			if ( ! $url ) {
				continue;
			}
			list( $level, $label ) = self::strength( $it['strength'] ?? 'mid' );
			$items[]               = array(
				'id'          => (int) $it['id'],
				'status'      => $it['status'],
				'sentence'    => $it['sentence'],
				'hint'        => (string) $it['anchor_hint'],
				'targetId'    => $target,
				'targetTitle' => html_entity_decode( self::title( $target ), ENT_QUOTES, 'UTF-8' ),
				'targetUrl'   => $url,
				'targetPath'  => rawurldecode( wp_make_link_relative( $url ) ),
				'level'       => $level,
				'levelLabel'  => $label,
				'reason'      => (string) ( $it['reason'] ?? '' ),
				'stale'       => isset( $recon['stale'][ (int) $it['id'] ] ),
			);
		}
		return array(
			'job'        => $job ? array(
				'status' => SibLinks_Jobs::public_status( $job ),
				'when'   => self::ago( 'done' === $job['status'] ? $job['updated_at'] : $job['created_at'] ),
				'error'  => ! empty( $job['error'] ) ? SibLinks_Api::error_message( $job['error'] ) : '',
			) : null,
			'autoDone'   => (int) $recon['auto_done'],
			'items'      => $items,
			'emptyText'  => self::empty_text( $job, $items ),
			'editUrl'    => SibLinks_Content::edit_url( $post_id ),
			'canBlock'   => current_user_can( 'edit_others_posts' ),
			'credits'    => self::credits_text(),
			'pageUrl'    => self::page_url( $post_id ),
			// "Pages that could link here" (0.12.0): published pages, for users who may search.
			'inboundUrl' => SibLinks_Inbound::can_run( $post_id ) ? SibLinks_Inbound::url( $post_id ) : '',
		);
	}

	/**
	 * What to say when a page has no open suggestions, by the state of its last check
	 * ('' while a check runs or after a failed one: the status line says that).
	 *
	 * @param array|null $job   Latest local job row.
	 * @param array      $items Suggestions of the page (any status).
	 */
	public static function empty_text( $job, array $items ) {
		if ( ! $job ) {
			return __( 'This page has not been checked yet. The check suggests sentences on this page that are worth linking to other pages of the site.', 'siblinks' );
		}
		if ( 'done' !== $job['status'] ) {
			return '';
		}
		foreach ( $items as $it ) {
			if ( 'new' === $it['status'] ) {
				return '';
			}
		}
		if ( $items ) {
			return __( 'All the suggestions for this page were handled. After you add new content, you can check again.', 'siblinks' );
		}
		$stats = $job['stats'] ? json_decode( $job['stats'], true ) : array();
		if ( ! empty( $stats['quality_checked'] ) ) {
			return __( 'The check is done and found no suggestions. No pages on the site really match the topics of this page. When related pages are published, check again.', 'siblinks' );
		}
		return __( 'The check is done and found no suggestions. No sentences on this page fit a link to other pages of the site. Check again after you add content or new pages.', 'siblinks' );
	}

	/** Tests the values currently in the form (saved secret is used if the field is empty). */
	public static function ajax_test() {
		if ( ! check_ajax_referer( 'siblinks_admin', 'nonce', false ) ) {
			self::nonce_failed();
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to change the plugin settings.', 'siblinks' ) ), 403 );
		}
		$saved = SibLinks_Settings::all();
		$cfg   = array(
			'api_base' => SibLinks_Settings::normalize_base( sanitize_text_field( wp_unslash( $_POST['api_base'] ?? $saved['api_base'] ) ) ),
			'site_id'  => sanitize_text_field( wp_unslash( $_POST['site_id'] ?? $saved['site_id'] ) ),
			'secret'   => SibLinks_Settings::sanitize_secret( wp_unslash( $_POST['secret'] ?? '' ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_secret() keeps only the characters a secret can have.
		);
		if ( '' === $cfg['secret'] ) {
			$cfg['secret'] = $saved['secret'];
		}
		foreach ( array( 'api_base', 'site_id', 'secret' ) as $k ) {
			if ( SibLinks_Settings::locked( $k ) ) {
				$cfg[ $k ] = $saved[ $k ]; // values from wp-config.php always win
			}
		}
		if ( '' !== $cfg['api_base'] && ! SibLinks_Settings::base_allowed( $cfg['api_base'] ) ) {
			wp_send_json_error( array( 'message' => SibLinks_Api::error_message( 'insecure_base' ) ) );
		}
		if ( '' === $cfg['api_base'] ) {
			wp_send_json_error( array( 'message' => __( 'Fill in a server address.', 'siblinks' ) ) );
		}

		$health = SibLinks_Api::health( $cfg['api_base'] );
		if ( is_wp_error( $health ) ) {
			wp_send_json_error( array( 'message' => $health->get_error_message() ) );
		}
		if ( '' === $cfg['site_id'] || '' === $cfg['secret'] ) {
			wp_send_json_error( array( 'message' => __( 'The server is available. To finish the test, fill in the Site ID and the Secret.', 'siblinks' ) ) );
		}
		$res = SibLinks_Api::request( 'GET', '/v1/account', null, 20, $cfg );
		if ( is_wp_error( $res ) ) {
			/* translators: %s: the reason the connection failed. */
			wp_send_json_error( array( 'message' => sprintf( __( 'The server is available, but the connection was not completed. %s', 'siblinks' ), $res->get_error_message() ) ) );
		}
		delete_transient( 'siblinks_plan' );
		delete_transient( 'siblinks_plan_error' );
		$same = $cfg['site_id'] === $saved['site_id'] && $cfg['secret'] === $saved['secret'] && SibLinks_Settings::normalize_base( $saved['api_base'] ) === $cfg['api_base'];
		if ( $same ) {
			SibLinks_Api::remember_plan( $res ); // the settings header shows "Connected" from now on
		}
		$max  = (int) ( $res['plan']['max_targets'] ?? 0 );
		$mine = (int) SibLinks_Settings::get( 'max_targets' );
		if ( $mine > $max && $max > 0 ) {
			/* translators: %1$s: number of target pages the plan allows in one check (used twice). */
			$msg = sprintf( _n( 'Connected. Your plan allows up to %1$s target page in each check. The setting here is higher, so %1$s will be sent.', 'Connected. Your plan allows up to %1$s target pages in each check. The setting here is higher, so %1$s will be sent.', $max, 'siblinks' ), number_format_i18n( $max ) );
		} else {
			/* translators: %s: number of target pages the plan allows in one check. */
			$msg = sprintf( _n( 'Connected. Your plan allows up to %s target page in each check.', 'Connected. Your plan allows up to %s target pages in each check.', $max, 'siblinks' ), number_format_i18n( $max ) );
		}
		wp_send_json_success(
			array(
				'message' => $msg,
				'state'   => __( 'Connected', 'siblinks' ),
			)
		);
	}

	// ------------------------------------------------------------- helpers

	public static function ago( $mysql_gmt ) {
		$ts = strtotime( $mysql_gmt . ' UTC' );
		/* translators: %s: a time span, e.g. "5 mins". */
		return $ts ? sprintf( __( '%s ago', 'siblinks' ), human_time_diff( $ts, time() ) ) : '';
	}

	private static function count_label( $n ) {
		if ( 0 === (int) $n ) {
			return __( 'No open suggestions', 'siblinks' );
		}
		/* translators: %s: number of open suggestions. */
		return sprintf( _n( '%s open suggestion', '%s open suggestions', (int) $n, 'siblinks' ), number_format_i18n( (int) $n ) );
	}

	/** Match strength in words, from the level the server sends (high / mid / low). */
	public static function strength( $level ) {
		$labels = array(
			'high' => __( 'Strong match', 'siblinks' ),
			'mid'  => __( 'Good match', 'siblinks' ),
			'low'  => __( 'Fair match', 'siblinks' ),
		);
		$level  = isset( $labels[ $level ] ) ? $level : 'mid';
		return array( $level, $labels[ $level ] );
	}

	public static function highlight( $sentence, $hint ) {
		if ( $hint ) {
			$pos = strpos( $sentence, $hint );
			if ( false !== $pos ) {
				return esc_html( substr( $sentence, 0, $pos ) ) . '<mark>' . esc_html( $hint ) . '</mark>' . esc_html( substr( $sentence, $pos + strlen( $hint ) ) );
			}
		}
		return esc_html( $sentence );
	}

	private static function status_label( $post_id ) {
		$labels = array(
			'draft'   => __( 'Draft', 'siblinks' ),
			'pending' => __( 'Pending review', 'siblinks' ),
			'future'  => __( 'Scheduled', 'siblinks' ),
			'private' => __( 'Private', 'siblinks' ),
		);
		return $labels[ get_post_status( $post_id ) ] ?? '';
	}

	// ------------------------------------------------------------- pages

	public static function render_page() {
		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen argument.
		echo '<div class="wrap siblinks-wrap">';
		if ( ! SibLinks_Settings::is_configured() ) {
			echo '<h1>' . esc_html__( 'Internal link suggestions', 'siblinks' ) . '</h1>';
			if ( current_user_can( 'manage_options' ) ) {
				echo '<div class="notice notice-warning"><p>';
				printf(
					wp_kses(
						/* translators: %s: address of the settings screen. */
						__( 'The plugin is not connected to the server yet. <a href="%s">Complete the settings</a> to get started.', 'siblinks' ),
						array( 'a' => array( 'href' => array() ) )
					),
					esc_url( self::settings_url() )
				);
				echo '</p></div>';
			} else {
				echo '<div class="notice notice-warning"><p>' . esc_html__( 'The plugin is not connected to the server yet. Ask the site admin.', 'siblinks' ) . '</p></div>';
			}
			echo '</div>';
			return;
		}
		if ( $post_id ) {
			self::render_post( $post_id );
		} else {
			SibLinks_Dashboard::render();
		}
		echo '</div>';
	}

	private static function render_post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || ! current_user_can( 'edit_post', $post_id ) ) {
			echo '<h1>' . esc_html__( 'Internal link suggestions', 'siblinks' ) . '</h1><p>' . esc_html__( 'The page was not found, or you are not allowed to edit it.', 'siblinks' ) . '</p>';
			return;
		}

		$recon  = SibLinks_Jobs::reconcile( $post_id );
		$job    = SibLinks_Jobs::latest_job( $post_id );
		$items  = SibLinks_Jobs::suggestions( $post_id );
		$open   = array_filter( $items, fn( $i ) => 'new' === $i['status'] );
		$other  = array_filter( $items, fn( $i ) => 'new' !== $i['status'] );
		$state  = self::status_label( $post_id );
		$busy   = $job && in_array( $job['status'], SibLinks_Jobs::OPEN, true );
		$can    = SibLinks_Jobs::user_can_run( $post_id );
		$in_new = 'publish' === $post->post_status ? count( array_filter( SibLinks_Inbound::results( $post_id ), fn( $r ) => 'new' === $r['status'] ) ) : 0;
		$stats  = ( $job && $job['stats'] ) ? json_decode( $job['stats'], true ) : array();
		$stats  = is_array( $stats ) ? $stats : array();
		$newtab = '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'siblinks' ) . '</span>';
		?>
		<div class="siblinks-page">
		<nav class="siblinks-crumbs" aria-label="<?php esc_attr_e( 'Breadcrumbs', 'siblinks' ); ?>"><a href="<?php echo esc_url( self::page_url() ); ?>"><?php esc_html_e( 'Links dashboard', 'siblinks' ); ?></a></nav>

		<div class="siblinks-head">
			<div class="siblinks-head-main">
				<h1 class="siblinks-title"><?php echo esc_html( self::title( $post_id ) ); ?>
					<?php
					if ( $state ) :
						?>
						<span class="siblinks-badge"><?php echo esc_html( $state ); ?></span><?php endif; ?>
				</h1>
				<p class="siblinks-head-sub">
					<span id="siblinks-progress" class="siblinks-progress" role="status" aria-live="polite">
						<?php
						if ( $job && 'done' === $job['status'] ) {
							/* translators: %s: time since the check, e.g. "5 mins ago". */
							echo esc_html( sprintf( __( 'Checked %s.', 'siblinks' ), self::ago( $job['updated_at'] ) ) );
						} elseif ( $job && 'failed' === $job['status'] ) {
							/* translators: %s: the reason the check failed. */
							echo '<span class="siblinks-error">' . esc_html( sprintf( __( 'The last check failed. %s', 'siblinks' ), SibLinks_Api::error_message( $job['error'] ) ) ) . '</span>';
						} elseif ( $busy ) {
							esc_html_e( 'A check is running…', 'siblinks' );
						} elseif ( $open ) {
							esc_html_e( 'This page itself has not been checked yet. Its suggestions were found while looking for links to other pages.', 'siblinks' );
						} else {
							esc_html_e( 'This page has not been checked yet.', 'siblinks' );
						}
						?>
					</span>
					<?php if ( $can && self::credits_text() ) : ?>
						<span class="siblinks-credits<?php echo self::credits_low() ? ' is-low' : ''; ?>" id="siblinks-credits"><?php echo esc_html( self::credits_text() ); ?></span>
					<?php endif; ?>
				</p>
			</div>
			<div class="siblinks-head-side">
				<a class="button" href="<?php echo esc_url( SibLinks_Content::edit_url( $post_id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Edit the page', 'siblinks' ); ?><?php echo $newtab; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?></a>
				<?php if ( 'publish' === $post->post_status ) : ?>
					<a class="button" href="<?php echo esc_url( self::overlay_url( $post_id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Show on the page', 'siblinks' ); ?><?php echo $newtab; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?></a>
				<?php else : ?>
					<a class="button" href="<?php echo esc_url( get_permalink( $post_id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Preview', 'siblinks' ); ?><?php echo $newtab; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?></a>
				<?php endif; ?>
				<?php if ( $can ) : ?>
					<button type="button" class="button button-primary" id="siblinks-run" <?php disabled( $busy ); ?>><?php echo esc_html( $job ? __( 'Check again', 'siblinks' ) : __( 'Check the page', 'siblinks' ) ); ?></button>
				<?php endif; ?>
			</div>
		</div>
		<?php if ( $busy ) : ?>
			<span id="siblinks-resume" data-started="<?php echo (int) strtotime( $job['created_at'] . ' UTC' ); ?>" data-now="<?php echo (int) time(); ?>" hidden></span>
		<?php endif; ?>

		<?php if ( $recon['auto_done'] ) : ?>
			<div class="notice notice-success inline"><p>
				<?php
				/* translators: %s: number of links found. */
				echo esc_html( sprintf( _n( 'We found %s link you already added to the page. The suggestion was marked as done.', 'We found %s links you already added to the page. The suggestions were marked as done.', (int) $recon['auto_done'], 'siblinks' ), number_format_i18n( (int) $recon['auto_done'] ) ) );
				?>
			</p></div>
		<?php endif; ?>

		<?php // Tabs: shown by admin.js; without JS both parts are shown one after the other. ?>
		<div class="nav-tab-wrapper siblinks-tabs siblinks-page-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Kind of suggestions', 'siblinks' ); ?>" data-default="<?php echo ! $open && $in_new ? 'in' : 'out'; ?>" hidden>
			<a href="#siblinks-tab-out" class="nav-tab nav-tab-active" role="tab" id="siblinks-tabbtn-out" aria-controls="siblinks-tab-out" aria-selected="true"><?php esc_html_e( 'Links from this page', 'siblinks' ); ?>
				<?php
				if ( $open ) :
					?>
					<span class="siblinks-count"><?php echo esc_html( number_format_i18n( count( $open ) ) ); ?></span><?php endif; ?>
			</a>
			<?php if ( 'publish' === $post->post_status ) : ?>
				<a href="#siblinks-tab-in" class="nav-tab" role="tab" id="siblinks-tabbtn-in" aria-controls="siblinks-tab-in" aria-selected="false" tabindex="-1"><?php esc_html_e( 'Links to this page', 'siblinks' ); ?>
					<?php
					if ( $in_new ) :
						?>
						<span class="siblinks-count"><?php echo esc_html( number_format_i18n( $in_new ) ); ?></span><?php endif; ?>
				</a>
			<?php endif; ?>
		</div>

		<section class="siblinks-panel" id="siblinks-tab-out" role="tabpanel" aria-labelledby="siblinks-tabbtn-out" tabindex="0">
			<h2 class="siblinks-panel-head"><?php esc_html_e( 'Links from this page', 'siblinks' ); ?></h2>
			<p class="siblinks-tab-intro"><?php esc_html_e( 'Sentences on this page that are worth linking to other pages of the site. The words to link are highlighted.', 'siblinks' ); ?></p>

			<?php if ( $open ) : ?>
				<table class="widefat siblinks-table siblinks-cardlist" id="siblinks-open" role="list" aria-label="<?php esc_attr_e( 'Suggested links from this page', 'siblinks' ); ?>">
					<tbody role="presentation">
					<?php foreach ( $open as $it ) : ?>
						<?php self::render_row( $it, isset( $recon['stale'][ (int) $it['id'] ] ) ); ?>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p class="siblinks-foot-note"><?php esc_html_e( '"Add link" puts the link on the highlighted words and saves the page. The version before the change is kept in the revisions of the page. Where there is no "Add link", add the link in the editor and save: the next time you open this screen we find the link and mark the suggestion as done.', 'siblinks' ); ?></p>
			<?php elseif ( $job && 'done' === $job['status'] ) : ?>
				<div class="siblinks-empty-box"><p>
					<?php if ( $other ) : ?>
						<?php esc_html_e( 'All the suggestions for this page were handled. After you add new content, you can check again.', 'siblinks' ); ?>
					<?php elseif ( ! empty( $stats['quality_checked'] ) ) : ?>
						<?php esc_html_e( 'No pages on the site really match the topics of this page. When related pages are published, check again.', 'siblinks' ); ?>
					<?php else : ?>
						<?php esc_html_e( 'No sentences fit a link. You can mark preferred pages or raise the number of target pages in the settings, and check again.', 'siblinks' ); ?>
					<?php endif; ?>
				</p></div>
			<?php elseif ( ! $job ) : ?>
				<div class="siblinks-empty-box"><p>
					<?php
					echo esc_html(
						$can
							? __( 'This page has not been checked yet. The check suggests sentences on this page that are worth linking to other pages of the site. Click "Check the page" above.', 'siblinks' )
							: __( 'This page has not been checked yet. The check suggests sentences on this page that are worth linking to other pages of the site.', 'siblinks' )
					);
					?>
				</p></div>
			<?php endif; ?>

			<?php if ( $other ) : ?>
				<details class="siblinks-history">
					<summary>
						<?php
						/* translators: %s: number of handled suggestions. */
						echo esc_html( sprintf( __( 'Handled suggestions (%s)', 'siblinks' ), number_format_i18n( count( $other ) ) ) );
						?>
					</summary>
					<table class="widefat siblinks-table siblinks-cardlist is-muted" role="list" aria-label="<?php esc_attr_e( 'Handled suggestions', 'siblinks' ); ?>">
						<tbody role="presentation">
						<?php foreach ( $other as $it ) : ?>
							<?php self::render_row( $it, false ); ?>
						<?php endforeach; ?>
						</tbody>
					</table>
				</details>
			<?php endif; ?>
		</section>

		<?php if ( 'publish' === $post->post_status ) : ?>
			<section class="siblinks-panel" id="siblinks-tab-in" role="tabpanel" aria-labelledby="siblinks-tabbtn-in" tabindex="0">
				<?php SibLinks_Inbound::render_section( $post_id ); ?>
			</section>
		<?php endif; ?>
		</div>
		<?php
		// Calibration data (when the operator turns it on for a site) stays in the jobs table for the
		// operator; it is never shown in the plugin, since site admins are customers.
	}

	private static function render_row( $it, $stale ) {
		$target                      = (int) $it['target_id'];
		$url                         = get_permalink( $target );
		$title                       = self::title( $target );
		$labels                      = array(
			'done'      => __( 'Done', 'siblinks' ),
			'dismissed' => __( 'Not relevant', 'siblinks' ),
		);
		list( $level, $level_label ) = self::strength( $it['strength'] ?? 'mid' );
		$is_new                      = 'new' === $it['status'];
		// "Add link" only where it can work: the words are plain text in the stored page.
		$addable                     = $is_new && ! $stale && $url && '' === SibLinks_Apply::can_apply( $it );
		?>
		<tr role="listitem" data-id="<?php echo (int) $it['id']; ?>" data-target="<?php echo (int) $target; ?>" class="siblinks-row siblinks-status-<?php echo esc_attr( $it['status'] ); ?>">
			<td role="presentation" class="siblinks-col-sentence">
				<div class="siblinks-sentence" dir="auto" data-sentence="<?php echo esc_attr( $it['sentence'] ); ?>" data-hint="<?php echo esc_attr( (string) $it['anchor_hint'] ); ?>" data-editable="<?php echo $is_new ? '1' : ''; ?>"><?php echo self::highlight( $it['sentence'], $it['anchor_hint'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in highlight(). ?></div>
				<?php if ( $stale ) : ?>
					<div class="siblinks-note"><?php esc_html_e( 'The sentence changed since the check. Check the page again.', 'siblinks' ); ?></div>
				<?php endif; ?>
			</td>
			<td role="presentation" class="siblinks-col-target">
				<span class="siblinks-label"><?php esc_html_e( 'Link to', 'siblinks' ); ?></span>
				<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener" dir="auto"><?php echo esc_html( $title ); ?></a>
				<div class="siblinks-url ltr"><?php echo esc_html( rawurldecode( wp_make_link_relative( $url ) ) ); ?></div>
				<?php if ( ! empty( $it['reason'] ) ) : ?>
					<div class="siblinks-reason siblinks-strength-<?php echo esc_attr( $level ); ?>" dir="auto"><?php echo esc_html( $it['reason'] ); ?></div>
				<?php else : ?>
					<div class="siblinks-strength siblinks-strength-<?php echo esc_attr( $level ); ?>"><?php echo esc_html( $level_label ); ?></div>
				<?php endif; ?>
			</td>
			<td role="presentation" class="siblinks-col-actions">
				<?php if ( $is_new ) : ?>
					<div class="siblinks-actions">
						<?php if ( $addable ) : ?>
							<button type="button" class="button button-primary siblinks-apply"><?php esc_html_e( 'Add link', 'siblinks' ); ?></button>
						<?php endif; ?>
						<button type="button" class="button siblinks-copy" data-url="<?php echo esc_attr( $url ); ?>"><?php esc_html_e( 'Copy link', 'siblinks' ); ?></button>
						<button type="button" class="button siblinks-set" data-status="done"><?php esc_html_e( 'Done', 'siblinks' ); ?></button>
						<button type="button" class="button-link siblinks-set" data-status="dismissed"><?php esc_html_e( 'Not relevant', 'siblinks' ); ?></button>
					</div>
					<div class="siblinks-actions-secondary">
						<?php if ( ! $addable ) : ?>
							<a class="siblinks-in-editor" href="<?php echo esc_url( SibLinks_Content::edit_url( (int) $it['post_id'] ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Add in the editor', 'siblinks' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'siblinks' ); ?></span></a>
						<?php endif; ?>
						<button type="button" class="button-link siblinks-edit-anchor"><?php esc_html_e( 'Choose other words', 'siblinks' ); ?></button>
						<?php if ( current_user_can( 'edit_others_posts' ) ) : ?>
							<button type="button" class="button-link siblinks-block" data-title="<?php echo esc_attr( $title ); ?>"><?php esc_html_e( "Don't suggest this page", 'siblinks' ); ?></button>
						<?php endif; ?>
					</div>
				<?php else : ?>
					<span class="siblinks-badge"><?php echo esc_html( $labels[ $it['status'] ] ?? $it['status'] ); ?></span>
					<button type="button" class="button-link siblinks-set" data-status="new"><?php esc_html_e( 'Back to the list', 'siblinks' ); ?></button>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}
}
