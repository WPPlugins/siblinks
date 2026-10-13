<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin's main screen (SibLinks > Links dashboard, without a post): site numbers, and
 * tabs with one list each (pages waiting for you, pages nobody links to, pages never checked with
 * checking many at once, pages checked), with search and pages of 20.
 */
class SibLinks_Dashboard {

	public static function init() {
		add_action( 'wp_ajax_siblinks_dash_tick', array( __CLASS__, 'ajax_tick' ) );
		add_action( 'wp_ajax_siblinks_bulk_start', array( __CLASS__, 'ajax_bulk_start' ) );
		add_action( 'wp_ajax_siblinks_bulk_cancel', array( __CLASS__, 'ajax_bulk_cancel' ) );
		add_action( 'wp_ajax_siblinks_prioritize', array( __CLASS__, 'ajax_prioritize' ) );
		add_action( 'wp_ajax_siblinks_welcome_hide', array( __CLASS__, 'ajax_welcome_hide' ) );
	}

	public static function ajax_welcome_hide() {
		self::nonce();
		update_user_meta( get_current_user_id(), 'siblinks_welcome_hidden', 1 );
		wp_send_json_success();
	}

	/** True until the first suggestion was added to a page (or the user hid the guide). */
	public static function show_welcome() {
		if ( get_user_meta( get_current_user_id(), 'siblinks_welcome_hidden', true ) ) {
			return false;
		}
		global $wpdb;
		$t = SibLinks_DB::suggestions_table();
		return ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE status = 'done' LIMIT 1", $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; no WordPress API for it.
	}

	/** First steps: connect, check a first page, add a first link. */
	private static function render_welcome() {
		global $wpdb;
		$jt      = SibLinks_DB::jobs_table();
		$checked = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE status = 'done' AND kind = 'out' LIMIT 1", $jt ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; no WordPress API for it.
		$recent  = get_posts(
			array(
				'post_type'      => SibLinks_Site::types(),
				'post_status'    => 'publish',
				'posts_per_page' => 15,
				'orderby'        => 'date',
				'order'          => 'DESC',
			)
		);
		$recent  = array_filter( $recent, fn( $p ) => SibLinks_Jobs::user_can_run( $p->ID ) && '' !== trim( $p->post_content ) );
		$first   = SibLinks_Site::open_suggestions() ? self::first_open_page() : 0;
		$done    = esc_html__( 'Done.', 'siblinks' );
		?>
		<div class="siblinks-welcome" id="siblinks-welcome">
			<button type="button" class="button-link siblinks-welcome-hide" id="siblinks-welcome-hide"><?php esc_html_e( 'Hide', 'siblinks' ); ?></button>
			<h2><?php esc_html_e( 'Three steps to get started', 'siblinks' ); ?></h2>
			<ol class="siblinks-steps">
				<li class="is-done"><strong><?php esc_html_e( 'Connection to the server', 'siblinks' ); ?></strong> <span class="siblinks-muted"><?php echo $done; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?></span></li>
				<li class="<?php echo $checked ? 'is-done' : 'is-current'; ?>">
					<strong><?php esc_html_e( 'A first check', 'siblinks' ); ?></strong>
					<?php if ( $checked ) : ?>
						<span class="siblinks-muted"><?php echo $done; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?></span>
					<?php elseif ( $recent ) : ?>
						<span><?php esc_html_e( 'Choose a page with a lot of text, and we will find sentences in it that are worth linking to other pages of the site.', 'siblinks' ); ?></span>
						<span class="siblinks-welcome-pick">
							<label class="screen-reader-text" for="siblinks-first-page"><?php esc_html_e( 'Page to check', 'siblinks' ); ?></label>
							<select id="siblinks-first-page">
								<?php foreach ( $recent as $p ) : ?>
									<option value="<?php echo esc_url( SibLinks_Admin::page_url( $p->ID, true ) ); ?>"><?php echo esc_html( SibLinks_Admin::title( $p->ID ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<button type="button" class="button button-primary" id="siblinks-first-run"><?php esc_html_e( 'Check the page', 'siblinks' ); ?></button>
						</span>
					<?php else : ?>
						<span><?php esc_html_e( 'Choose "Suggest links" next to a page in the list of pages.', 'siblinks' ); ?></span>
					<?php endif; ?>
				</li>
				<li class="<?php echo $checked ? 'is-current' : ''; ?>">
					<strong><?php esc_html_e( 'Adding a link', 'siblinks' ); ?></strong>
					<span><?php esc_html_e( 'Open the suggestions, pick a sentence, and add the link in the editor with one click (or copy it).', 'siblinks' ); ?></span>
					<?php if ( $first ) : ?>
						<a class="button" href="<?php echo esc_url( SibLinks_Admin::page_url( $first ) ); ?>">
							<?php
							/* translators: %s: title of the page (shortened). */
							echo esc_html( sprintf( __( 'To the suggestions for "%s"', 'siblinks' ), wp_trim_words( get_the_title( $first ), 6 ) ) );
							?>
						</a>
					<?php endif; ?>
				</li>
			</ol>
		</div>
		<?php
	}

	private static function first_open_page() {
		global $wpdb;
		$t   = SibLinks_DB::suggestions_table();
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM %i WHERE status = 'new' GROUP BY post_id ORDER BY MAX(id) DESC LIMIT 20", $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; no WordPress API for it.
		foreach ( $ids as $id ) {
			if ( current_user_can( 'edit_post', (int) $id ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	private static function nonce() {
		if ( ! check_ajax_referer( 'siblinks_admin', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'This page has been open too long. Save your changes, reload the page and try again.', 'siblinks' ) ), 403 );
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this. Ask the site admin.', 'siblinks' ) ), 403 );
		}
	}

	private static function can_bulk() {
		return SibLinks_Site::can_bulk();
	}

	/** Background work while the screen is open, plus the numbers to refresh. */
	public static function ajax_tick() {
		self::nonce();
		if ( self::can_bulk() ) {
			SibLinks_Site::tick( false ); // the one-off profile pass runs from cron, not on every poll
		}
		wp_send_json_success( self::live() );
	}

	/** "Scanning the links on the site: 12 of 40 pages…" */
	private static function index_message( array $idx ) {
		/* translators: 1: number of pages scanned so far, 2: number of pages on the site. */
		return sprintf( _n( 'Scanning the links on the site: %1$s of %2$s page…', 'Scanning the links on the site: %1$s of %2$s pages…', (int) $idx['total'], 'siblinks' ), number_format_i18n( $idx['indexed'] ), number_format_i18n( $idx['total'] ) );
	}

	private static function live() {
		$idx = SibLinks_Site::index_progress();
		return array(
			'index'    => $idx,
			'indexMsg' => $idx['done'] ? '' : self::index_message( $idx ),
			'bulk'     => self::bulk_view(),
			'left'     => self::credits_left(),
		);
	}

	/** Checks left from the cached plan; null = unlimited or unknown. */
	private static function credits_left() {
		$plan = get_transient( 'siblinks_plan' );
		return ( is_array( $plan ) && isset( $plan['credits_remaining'] ) ) ? (int) $plan['credits_remaining'] : null;
	}

	private static function bulk_view() {
		$b     = SibLinks_Site::bulk_progress();
		$parts = array();
		if ( $b['error'] ) {
			/* translators: 1: number of pages checked, 2: the reason the checks stopped. */
			$parts[] = sprintf( _n( 'The checks stopped after %1$s page: %2$s', 'The checks stopped after %1$s pages: %2$s', (int) $b['done'], 'siblinks' ), number_format_i18n( $b['done'] ), $b['error'] );
		} elseif ( $b['active'] ) {
			/* translators: 1: number of pages done, 2: number of pages in the run. */
			$parts[] = sprintf( _n( 'Checking pages: %1$s of %2$s page done…', 'Checking pages: %1$s of %2$s pages done…', (int) $b['total'], 'siblinks' ), number_format_i18n( $b['done'] ), number_format_i18n( $b['total'] ) );
			if ( $b['waiting'] ) {
				$parts[] = __( 'No connection to the server right now. We will try again in a few minutes.', 'siblinks' );
			}
		} elseif ( $b['total'] ) {
			/* translators: %s: number of pages checked. */
			$parts[] = sprintf( _n( 'The check is done: %s page was checked.', 'The check is done: %s pages were checked.', (int) $b['done'], 'siblinks' ), number_format_i18n( $b['done'] ) );
		}
		if ( $b['skipped'] && ! $b['active'] ) {
			/* translators: %s: number of pages that were not checked. */
			$parts[] = sprintf( _n( '%s page was not checked. You can open it and check it on its own to see why.', '%s pages were not checked. You can open each of them and check it on its own to see why.', (int) $b['skipped'], 'siblinks' ), number_format_i18n( $b['skipped'] ) );
		}
		$b['message'] = implode( ' ', $parts );
		return $b;
	}

	public static function ajax_bulk_start() {
		self::nonce();
		if ( ! self::can_bulk() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to run checks.', 'siblinks' ) ), 403 );
		}
		$ids = array_map( 'absint', (array) wp_unslash( $_POST['ids'] ?? array() ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in self::nonce().
		$ids = array_slice( array_filter( $ids ), 0, 500 );
		$n   = SibLinks_Site::enqueue( $ids );
		if ( is_wp_error( $n ) ) {
			wp_send_json_error( array( 'message' => $n->get_error_message() ) );
		}
		if ( ! $n ) {
			wp_send_json_error( array( 'message' => __( 'None of the chosen pages can be checked.', 'siblinks' ) ) );
		}
		SibLinks_Site::run_queue();
		wp_send_json_success( self::live() );
	}

	public static function ajax_bulk_cancel() {
		self::nonce();
		// Only whoever started the run, or an admin, may stop it.
		$q = SibLinks_Site::queue();
		if ( ! self::can_bulk() || ( (int) $q['user'] !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Only whoever started the checks, or the site admin, can stop them.', 'siblinks' ) ), 403 );
		}
		SibLinks_Site::cancel();
		wp_send_json_success( self::live() );
	}

	public static function ajax_prioritize() {
		self::nonce();
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Only the site admin can mark preferred pages.', 'siblinks' ) ), 403 );
		}
		$id = absint( wp_unslash( $_POST['id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in self::nonce().
		if ( ! $id || 'publish' !== get_post_status( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'The page was not found.', 'siblinks' ) ) );
		}
		// Pages behind a password are never sent to the server as targets (unless private content is allowed).
		if ( '' !== (string) get_post_field( 'post_password', $id ) && ! SibLinks_Settings::get( 'include_private' ) ) {
			wp_send_json_error( array( 'message' => __( 'A password-protected page cannot be marked as preferred.', 'siblinks' ) ) );
		}
		SibLinks_Settings::prioritize( $id );
		wp_send_json_success( array( 'message' => __( 'Marked as preferred. In the next checks we will suggest linking to it more.', 'siblinks' ) ) );
	}

	// ------------------------------------------------------------- screen

	private static function card( $num, $label, $note = '', $cls = '', $href = '' ) {
		$inner = sprintf( '<span class="siblinks-card-num">%s</span><span class="siblinks-card-label">%s</span>%s', esc_html( $num ), esc_html( $label ), $note ? '<span class="siblinks-card-note">' . esc_html( $note ) . '</span>' : '' );
		if ( $href ) {
			printf( '<a class="siblinks-card %s" href="%s">%s</a>', esc_attr( $cls ), esc_url( $href ), $inner ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part of $inner is escaped above.
		} else {
			printf( '<div class="siblinks-card %s">%s</div>', esc_attr( $cls ), $inner ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part of $inner is escaped above.
		}
	}

	/** The dashboard's lists, one per tab. */
	const PER_PAGE = 20;

	private static function tabs() {
		$tabs = array(
			'open'      => __( 'Pages with suggestions', 'siblinks' ),
			'orphans'   => __( 'No links to them', 'siblinks' ),
			'unchecked' => __( 'Not checked', 'siblinks' ),
			'checked'   => __( 'Checked', 'siblinks' ),
			'links'     => __( 'All pages', 'siblinks' ),
		);
		if ( SibLinks_GSC::can_view() ) {
			$tabs['growth'] = __( 'Worth strengthening', 'siblinks' );
		}
		return $tabs;
	}

	private static function tab_url( $tab, array $extra = array() ) {
		return add_query_arg( array_merge( array( 'tab' => $tab ), $extra ), SibLinks_Admin::page_url() );
	}

	/** SQL limiting a list to the user's own pages when they may not edit other people's. */
	private static function own_only( $alias, array &$args ) {
		if ( current_user_can( 'edit_others_posts' ) ) {
			return '';
		}
		$args[] = get_current_user_id();
		return " AND {$alias}.post_author = %d";
	}

	public static function render() {
		// Keep the index moving even if the screen is opened only now and then.
		if ( self::can_bulk() ) {
			SibLinks_Site::index_batch( 3 ); // a few pages per visit, also for the one-off profile pass
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filters
		$tab    = sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) );
		$search = trim( sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ) );
		$paged  = max( 1, absint( $_GET['paged'] ?? 1 ) );
		// phpcs:enable

		$idx    = SibLinks_Site::index_progress();
		$counts = array(
			'open'      => self::open_pages_count(),
			'orphans'   => $idx['done'] ? SibLinks_Site::orphans( 1 )['count'] : null,
			'unchecked' => SibLinks_Site::unchecked( 1, 0, '', current_user_can( 'edit_others_posts' ) ? 0 : get_current_user_id() )['count'],
			'checked'   => self::checked_count(),
			'links'     => null,
			'growth'    => SibLinks_GSC::can_view() && SibLinks_GSC::data() ? count( SibLinks_GSC::growth() ) : null,
		);
		if ( ! isset( self::tabs()[ $tab ] ) ) {
			// Start where there is something to do.
			$tab = $counts['open'] ? 'open' : ( $counts['orphans'] ? 'orphans' : 'unchecked' );
		}
		$added = SibLinks_Site::links_added( 30 );
		$plan  = SibLinks_Api::plan(); // cached for an hour
		$left  = ( is_array( $plan ) && isset( $plan['credits_remaining'] ) ) ? (int) $plan['credits_remaining'] : null;
		$bulk  = self::bulk_view();
		?>
		<div class="siblinks-page">
		<div class="siblinks-head">
			<div class="siblinks-head-main">
				<h1><?php esc_html_e( 'SibLinks: Links dashboard', 'siblinks' ); ?></h1>
				<p class="siblinks-head-sub"><?php esc_html_e( 'All the pages of the site in one place: what is waiting for you, which pages no page links to, and what has not been checked yet.', 'siblinks' ); ?></p>
			</div>
			<div class="siblinks-head-side">
				<?php if ( null !== $left ) : ?>
					<span class="siblinks-pill<?php echo SibLinks_Admin::credits_low() ? ' is-low' : ''; ?>"><?php echo esc_html( SibLinks_Admin::credits_text() ); ?></span>
				<?php endif; ?>
				<?php if ( current_user_can( SibLinks_Health::CAP ) ) : ?>
					<a class="button" href="<?php echo esc_url( SibLinks_Health::url() ); ?>"><?php esc_html_e( 'Link health', 'siblinks' ); ?></a>
				<?php endif; ?>
			</div>
		</div>

		<?php
		if ( self::show_welcome() ) {
			self::render_welcome();
		}
		?>

		<div class="siblinks-cards">
			<?php
			// The lists have their own counts on the tabs below: the cards show what the tabs do not.
			self::card( number_format_i18n( SibLinks_Site::open_suggestions() ), __( 'Suggestions waiting for you', 'siblinks' ), '', '', self::tab_url( 'open' ) );
			self::card( number_format_i18n( $added ), __( 'Links added in the last 30 days', 'siblinks' ), '', 'is-good' );
			if ( current_user_can( SibLinks_Health::CAP ) ) {
				$fix = SibLinks_Health::problem_count();
				self::card( number_format_i18n( $fix ), __( 'Links to fix', 'siblinks' ), $fix ? __( 'In link health', 'siblinks' ) : __( 'None found', 'siblinks' ), $fix ? 'is-warn' : '', SibLinks_Health::url() );
			}
			?>
		</div>

		<p class="siblinks-index-msg" id="siblinks-index-msg" role="status" <?php echo $idx['done'] ? 'hidden' : ''; ?>>
			<?php echo esc_html( self::index_message( $idx ) ); ?>
		</p>
		<?php self::render_low_credits( $plan, $left ); ?>

		<div class="siblinks-bulk" id="siblinks-bulk" data-active="<?php echo $bulk['active'] ? '1' : ''; ?>" data-left="<?php echo null === $left ? '' : (int) $left; ?>" data-index="<?php echo $idx['done'] ? '' : '1'; ?>">
			<p class="siblinks-progress" id="siblinks-bulk-msg" role="status" aria-live="polite"><?php echo esc_html( $bulk['message'] ); ?></p>
			<button type="button" class="button-link siblinks-bulk-cancel" id="siblinks-bulk-cancel" <?php echo $bulk['active'] ? '' : 'hidden'; ?>><?php esc_html_e( 'Stop', 'siblinks' ); ?></button>
		</div>

		<nav class="nav-tab-wrapper siblinks-tabs" aria-label="<?php esc_attr_e( 'Lists of pages', 'siblinks' ); ?>">
			<?php foreach ( self::tabs() as $key => $label ) : ?>
				<a href="<?php echo esc_url( self::tab_url( $key ) ); ?>" class="nav-tab<?php echo $key === $tab ? ' nav-tab-active' : ''; ?>" <?php echo $key === $tab ? 'aria-current="page"' : ''; ?>>
					<?php echo esc_html( $label ); ?>
					<?php if ( null !== $counts[ $key ] ) : ?>
						<span class="siblinks-count"><?php echo esc_html( number_format_i18n( $counts[ $key ] ) ); ?></span>
					<?php endif; ?>
				</a>
			<?php endforeach; ?>
		</nav>

		<div class="siblinks-tab-body">
			<?php
			$offset = ( $paged - 1 ) * self::PER_PAGE;
			if ( 'orphans' === $tab ) {
				self::tab_orphans( $idx, $search, $paged, $offset );
			} elseif ( 'unchecked' === $tab ) {
				self::tab_unchecked( $search, $paged, $offset );
			} elseif ( 'checked' === $tab ) {
				self::tab_checked( $search, $paged, $offset );
			} elseif ( 'growth' === $tab ) {
				self::tab_growth( $search, $paged, $offset );
			} elseif ( 'links' === $tab ) {
				self::tab_links( $idx, $search, $paged, $offset );
			} else {
				self::tab_open( $search, $paged, $offset );
			}
			?>
		</div>
		</div>
		<?php
	}

	private static function render_low_credits( $plan, $left ) {
		if ( ! SibLinks_Admin::credits_low() ) {
			return;
		}
		if ( SibLinks_Api::uses_credits( $plan ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( 0 === $left ? __( 'No checks left.', 'siblinks' ) : __( 'You are running out of checks.', 'siblinks' ) ) . ' ';
			if ( SibLinks_Api::buy_url() ) {
				echo '<a href="' . esc_url( SibLinks_Api::buy_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get more checks in the customer area', 'siblinks' ) . '</a>';
			} else {
				esc_html_e( 'For more checks, contact the service provider.', 'siblinks' );
			}
			echo '</p></div>';
		} else {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( "This month's checks are running out. For more checks, contact the service provider.", 'siblinks' ) . '</p></div>';
		}
	}

	/** Search box and pagination above (or below) a list. */
	private static function toolbar( $tab, $search, $paged, $total, $top = true, array $keep = array() ) {
		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( '' !== $search ) {
			$keep['s'] = rawurlencode( $search );
		}
		?>
		<div class="siblinks-toolbar<?php echo $top ? '' : ' is-bottom'; ?>">
			<?php if ( $top ) : ?>
				<form method="get" class="siblinks-search" role="search">
					<input type="hidden" name="page" value="siblinks-suggestions">
					<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">
					<label class="screen-reader-text" for="siblinks-search-<?php echo esc_attr( $tab ); ?>"><?php esc_html_e( 'Search for a page on the list', 'siblinks' ); ?></label>
					<input type="search" id="siblinks-search-<?php echo esc_attr( $tab ); ?>" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search by page title', 'siblinks' ); ?>">
					<button type="submit" class="button"><?php esc_html_e( 'Search', 'siblinks' ); ?></button>
					<?php if ( '' !== $search ) : ?>
						<a href="<?php echo esc_url( self::tab_url( $tab ) ); ?>"><?php esc_html_e( 'Clear', 'siblinks' ); ?></a>
					<?php endif; ?>
				</form>
				<?php if ( $total ) : ?>
					<?php SibLinks_Export::button( $tab, $search ); ?>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( $pages > 1 ) : ?>
				<div class="siblinks-pager">
					<span class="siblinks-muted">
						<?php
						/* translators: %s: number of pages. */
						echo esc_html( sprintf( __( '%s in total', 'siblinks' ), number_format_i18n( $total ) ) );
						?>
					</span>
					<?php
					echo wp_kses_post(
						paginate_links(
							array(
								'base'      => add_query_arg( 'paged', '%#%', self::tab_url( $tab, $keep ) ),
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

	private static function empty_state( $text, $search ) {
		echo '<div class="siblinks-empty-box"><p>' . esc_html( '' !== $search ? __( 'No pages with this title were found.', 'siblinks' ) : $text ) . '</p></div>';
	}

	/** The page title (to its suggestions screen) with small "view" and "edit" links under it. */
	private static function page_cell( $pid, $to_screen = true, $tags = false ) {
		$title = SibLinks_Admin::title( $pid );
		?>
		<a class="siblinks-page-title" href="<?php echo esc_url( $to_screen ? SibLinks_Admin::page_url( $pid ) : get_permalink( $pid ) ); ?>" dir="auto"><?php echo esc_html( $title ); ?></a>
		<?php if ( $tags && SibLinks_Graph::is_cornerstone( $pid ) ) : ?>
			<span class="siblinks-tag is-key"><?php esc_html_e( 'Cornerstone page', 'siblinks' ); ?></span>
		<?php endif; ?>
		<div class="siblinks-row-links">
			<a href="<?php echo esc_url( get_permalink( $pid ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View', 'siblinks' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'siblinks' ); ?></span></a>
			<?php if ( current_user_can( 'edit_post', $pid ) ) : ?>
				<a href="<?php echo esc_url( SibLinks_Content::edit_url( $pid ) ); ?>"><?php esc_html_e( 'Edit', 'siblinks' ); ?></a>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Table head cells used by several lists. */
	private static function th( $text, $cls = '' ) {
		printf( '<th scope="col"%s>%s</th>', $cls ? ' class="' . esc_attr( $cls ) . '"' : '', esc_html( $text ) );
	}

	private static function th_actions() {
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'siblinks' ) . '</span></th>';
	}

	// ------------------------------------------------------------- tab: waiting for you

	private static function open_where( $search, array &$args ) {
		global $wpdb;
		$args[] = SibLinks_DB::suggestions_table(); // the three %i tables, in the order of the query
		$args[] = $wpdb->posts;
		$args[] = $wpdb->posts;
		$like   = '';
		if ( '' !== $search ) {
			$like   = ' AND sp.post_title LIKE %s';
			$args[] = '%' . $wpdb->esc_like( $search ) . '%';
		}
		$own = self::own_only( 'sp', $args );
		// Only suggestions to published pages (as the lists themselves show).
		return "FROM %i s INNER JOIN %i p ON p.ID = s.target_id AND p.post_status = 'publish' INNER JOIN %i sp ON sp.ID = s.post_id WHERE s.status = 'new'{$like}{$own}";
	}

	private static function open_pages_count( $search = '' ) {
		global $wpdb;
		$args  = array();
		$where = self::open_where( $search, $args );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT s.post_id) {$where}", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where holds placeholders only; the plugin's own table. the SQL fragment holds only placeholders and integers; every value goes through prepare().
	}

	/** Pages with open suggestions and how many (for the file to download). */
	public static function open_rows( $search, $limit ) {
		global $wpdb;
		$args   = array();
		$where  = self::open_where( $search, $args );
		$args[] = (int) $limit;
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT s.post_id, COUNT(*) AS n, MAX(s.id) AS last {$where} GROUP BY s.post_id ORDER BY n DESC, last DESC LIMIT %d", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where holds placeholders only; the plugin's own table. every value goes through prepare().
	}

	/** The last check of each checked page (for the file to download). */
	public static function checked_rows( $search, $limit ) {
		global $wpdb;
		$args   = array();
		$where  = self::checked_where( $search, $args );
		$args[] = (int) $limit;
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT j.* {$where} ORDER BY j.id DESC LIMIT %d", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where holds placeholders only; the plugin's own table. every value goes through prepare().
	}

	private static function tab_open( $search, $paged, $offset ) {
		global $wpdb;
		$args  = array();
		$where = self::open_where( $search, $args );
		$total = self::open_pages_count( $search );
		$args  = array_merge( $args, array( self::PER_PAGE, $offset ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT s.post_id, COUNT(*) AS n, MAX(s.id) AS last {$where} GROUP BY s.post_id ORDER BY n DESC, last DESC LIMIT %d OFFSET %d", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where holds placeholders only; the plugin's own table. the SQL fragment holds only placeholders and integers; every value goes through prepare().

		echo '<p class="siblinks-tab-intro">' . esc_html__( 'Pages with link suggestions you have not handled yet. Open a page to add the links.', 'siblinks' ) . '</p>';
		self::toolbar( 'open', $search, $paged, $total );
		if ( ! $rows ) {
			self::empty_state( __( 'No suggestions are waiting for you right now. To get new suggestions, check pages from the "Not checked" tab.', 'siblinks' ), $search );
			return;
		}
		$ids  = array_map( 'intval', wp_list_pluck( $rows, 'post_id' ) );
		$last = self::last_checks( $ids );
		?>
		<table class="widefat striped siblinks-table siblinks-list">
			<thead><tr>
				<?php
				self::th( __( 'Page', 'siblinks' ) );
				self::th( __( 'Open suggestions', 'siblinks' ), 'siblinks-num-col' );
				self::th( __( 'Last check', 'siblinks' ) );
				self::th_actions();
				?>
			</tr></thead>
			<tbody>
			<?php foreach ( $rows as $r ) : ?>
				<?php
				$pid = (int) $r['post_id'];
				if ( ! current_user_can( 'edit_post', $pid ) ) {
					continue;
				}
				?>
				<tr>
					<td><?php self::page_cell( $pid ); ?></td>
					<td class="siblinks-num-col"><span class="siblinks-count is-strong"><?php echo esc_html( number_format_i18n( (int) $r['n'] ) ); ?></span></td>
					<td class="siblinks-muted"><?php echo wp_kses_post( self::last_check_label( $last[ $pid ] ?? null ) ); ?></td>
					<td class="siblinks-actions-col"><a class="button button-primary" href="<?php echo esc_url( SibLinks_Admin::page_url( $pid ) ); ?>"><?php esc_html_e( 'Open the suggestions', 'siblinks' ); ?></a></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		self::toolbar( 'open', $search, $paged, $total, false );
	}

	/** Latest own check of each page: post ID => job row. */
	private static function last_checks( array $ids ) {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$jt   = SibLinks_DB::jobs_table();
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT j.* FROM %i j INNER JOIN (SELECT post_id, MAX(id) AS id FROM %i WHERE kind = 'out' AND post_id IN ($in) GROUP BY post_id) l ON l.id = j.id", array_merge( array( $jt, $jt ), $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in is a list of %d placeholders; the plugin's own table.
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r['post_id'] ] = $r;
		}
		return $out;
	}

	private static function last_check_label( $job ) {
		if ( ! $job ) {
			return esc_html__( 'The page itself has not been checked yet', 'siblinks' );
		}
		if ( 'failed' === $job['status'] ) {
			/* translators: %s: time since the check, e.g. "5 mins ago". */
			return '<span class="siblinks-error">' . esc_html( sprintf( __( 'Failed %s', 'siblinks' ), SibLinks_Admin::ago( $job['created_at'] ) ) ) . '</span>';
		}
		if ( in_array( $job['status'], SibLinks_Jobs::OPEN, true ) ) {
			return esc_html__( 'Being checked now', 'siblinks' );
		}
		return esc_html( SibLinks_Admin::ago( $job['updated_at'] ) );
	}

	// ------------------------------------------------------------- tab: orphans

	private static function tab_orphans( $idx, $search, $paged, $offset ) {
		echo '<p class="siblinks-tab-intro">' . esc_html__( 'Pages that no page links to. They are harder to find, both for visitors and for Google. Only links inside the content of pages are counted, not links in the menu or the footer.', 'siblinks' ) . '</p>';
		if ( ! $idx['done'] ) {
			self::empty_state( __( 'The list appears when the scan finishes. You can leave the page open or come back later.', 'siblinks' ), '' );
			return;
		}
		$list = SibLinks_Site::orphans( self::PER_PAGE, $offset, $search );
		self::toolbar( 'orphans', $search, $paged, $list['count'] );
		if ( ! $list['ids'] ) {
			self::empty_state( __( 'Great: every page on the site has at least one link from another page.', 'siblinks' ), $search );
			return;
		}
		$admin    = current_user_can( 'manage_options' );
		$priority = SibLinks_Settings::id_list( 'priority_ids' );
		$ready    = SibLinks_Inbound::server_ready();
		$counts   = SibLinks_Graph::counts( $list['ids'] );
		$out_head = __( 'Links from it', 'siblinks' );
		?>
		<table class="widefat striped siblinks-table siblinks-list">
			<thead><tr>
				<?php
				self::th( __( 'Page', 'siblinks' ) );
				self::th( __( 'Published', 'siblinks' ) );
				self::th( $out_head, 'siblinks-num-col' );
				self::th_actions();
				?>
			</tr></thead>
			<tbody>
			<?php foreach ( $list['ids'] as $pid ) : ?>
				<?php $in_url = SibLinks_Inbound::can_run( $pid ) ? SibLinks_Inbound::url( $pid ) : ''; ?>
				<tr>
					<td><?php self::page_cell( $pid, true, true ); ?></td>
					<td class="siblinks-muted"><?php echo esc_html( get_the_date( '', $pid ) ); ?></td>
					<td class="siblinks-num-col" data-label="<?php echo esc_attr( $out_head ); ?>"><?php echo esc_html( number_format_i18n( $counts[ $pid ]['out'] ?? 0 ) ); ?></td>
					<td class="siblinks-actions-col">
						<div class="siblinks-actions">
							<?php if ( '' !== $in_url ) : ?>
								<a class="button" href="<?php echo esc_url( $in_url ); ?>"><?php esc_html_e( 'Find pages to link to it', 'siblinks' ); ?></a>
							<?php endif; ?>
							<?php if ( $admin ) : ?>
								<?php if ( in_array( $pid, $priority, true ) ) : ?>
									<span class="siblinks-tag"><?php esc_html_e( 'Preferred', 'siblinks' ); ?></span>
								<?php else : ?>
									<button type="button" class="button-link siblinks-prioritize" data-id="<?php echo (int) $pid; ?>"><?php esc_html_e( 'Mark as preferred', 'siblinks' ); ?></button>
								<?php endif; ?>
							<?php endif; ?>
						</div>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		self::toolbar( 'orphans', $search, $paged, $list['count'], false );
		$notes = array();
		if ( $ready ) {
			$notes[] = __( '"Find pages to link to it" searches the site for matching pages, and uses one check.', 'siblinks' );
		}
		if ( $admin ) {
			$notes[] = __( 'A preferred page is suggested as a target before other pages in the next checks.', 'siblinks' );
		}
		if ( $notes ) {
			echo '<p class="siblinks-foot-note">' . esc_html( implode( ' ', $notes ) ) . '</p>';
		}
	}

	// ------------------------------------------------------------- tab: not checked

	private static function tab_unchecked( $search, $paged, $offset ) {
		$list     = SibLinks_Site::unchecked( self::PER_PAGE, $offset, $search, current_user_can( 'edit_others_posts' ) ? 0 : get_current_user_id() );
		$can_bulk = self::can_bulk();
		echo '<p class="siblinks-tab-intro">' . esc_html(
			$can_bulk
				? __( 'Published pages we have not checked yet for links worth adding. Select several pages and check them all together.', 'siblinks' )
				: __( 'Published pages we have not checked yet for links worth adding.', 'siblinks' )
		) . '</p>';
		self::toolbar( 'unchecked', $search, $paged, $list['count'] );
		if ( ! $list['ids'] ) {
			self::empty_state( __( 'All the published pages were already checked.', 'siblinks' ), $search );
			return;
		}
		?>
		<?php if ( $can_bulk ) : ?>
			<div class="siblinks-bulkbar">
				<button type="button" class="button button-primary" id="siblinks-bulk-start" disabled><?php esc_html_e( 'Check the selected pages', 'siblinks' ); ?></button>
				<span class="siblinks-muted" id="siblinks-bulk-count"></span>
			</div>
		<?php endif; ?>
		<table class="widefat striped siblinks-table siblinks-list siblinks-unchecked">
			<thead><tr>
				<?php if ( $can_bulk ) : ?>
					<td class="check-column"><input type="checkbox" id="siblinks-check-all" aria-label="<?php esc_attr_e( 'Select all the pages on the list', 'siblinks' ); ?>"></td>
				<?php endif; ?>
				<?php
				self::th( __( 'Page', 'siblinks' ) );
				self::th( __( 'Published', 'siblinks' ) );
				?>
			</tr></thead>
			<tbody>
			<?php foreach ( $list['ids'] as $pid ) : ?>
				<?php
				if ( ! current_user_can( 'edit_post', $pid ) ) {
					continue;
				}
				?>
				<tr>
					<?php if ( $can_bulk ) : ?>
						<th scope="row" class="check-column"><input type="checkbox" class="siblinks-pick" value="<?php echo (int) $pid; ?>" aria-label="<?php echo esc_attr( get_the_title( $pid ) ); ?>"></th>
					<?php endif; ?>
					<td><?php self::page_cell( $pid ); ?></td>
					<td class="siblinks-muted"><?php echo esc_html( get_the_date( '', $pid ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		self::toolbar( 'unchecked', $search, $paged, $list['count'], false );
		if ( $can_bulk ) {
			echo '<p class="siblinks-foot-note">' . esc_html__( 'Every page checked uses one check. The checks run in the background, two at a time. You can close the page, but while it is open the checks move faster. The selection is kept only on this page of the list.', 'siblinks' ) . '</p>';
		}
	}

	// ------------------------------------------------------------- tab: checked

	private static function checked_where( $search, array &$args ) {
		global $wpdb;
		$jt     = SibLinks_DB::jobs_table();
		$args[] = $jt; // the three %i tables, in the order of the query
		$args[] = $jt;
		$args[] = $wpdb->posts;
		$like   = '';
		if ( '' !== $search ) {
			$like   = ' AND p.post_title LIKE %s';
			$args[] = '%' . $wpdb->esc_like( $search ) . '%';
		}
		$own = self::own_only( 'p', $args );
		return "FROM %i j INNER JOIN (SELECT post_id, MAX(id) AS id FROM %i WHERE kind = 'out' GROUP BY post_id) l ON l.id = j.id INNER JOIN %i p ON p.ID = j.post_id WHERE p.post_status NOT IN ('trash','auto-draft','inherit'){$like}{$own}";
	}

	private static function checked_count( $search = '' ) {
		global $wpdb;
		$args  = array();
		$where = self::checked_where( $search, $args );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$where}", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where holds placeholders only; the plugin's own table. the SQL fragment holds only placeholders and integers; every value goes through prepare().
	}

	private static function tab_checked( $search, $paged, $offset ) {
		global $wpdb;
		$args  = array();
		$where = self::checked_where( $search, $args );
		$total = self::checked_count( $search );
		$jobs  = $wpdb->get_results( $wpdb->prepare( "SELECT j.* {$where} ORDER BY j.id DESC LIMIT %d OFFSET %d", array_merge( $args, array( self::PER_PAGE, $offset ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where holds placeholders only; the plugin's own table. the SQL fragment holds only placeholders and integers; every value goes through prepare().

		echo '<p class="siblinks-tab-intro">' . esc_html__( 'Pages that were already checked. The most recently checked are at the top.', 'siblinks' ) . '</p>';
		self::toolbar( 'checked', $search, $paged, $total );
		if ( ! $jobs ) {
			self::empty_state( __( 'No pages have been checked yet.', 'siblinks' ), $search );
			return;
		}
		$counts = SibLinks_Jobs::count_new_many( wp_list_pluck( $jobs, 'post_id' ) );
		?>
		<table class="widefat striped siblinks-table siblinks-list">
			<thead><tr>
				<?php
				self::th( __( 'Page', 'siblinks' ) );
				self::th( __( 'Last check', 'siblinks' ) );
				self::th( __( 'Open suggestions', 'siblinks' ), 'siblinks-num-col' );
				?>
			</tr></thead>
			<tbody>
			<?php foreach ( $jobs as $j ) : ?>
				<?php
				$pid = (int) $j['post_id'];
				if ( ! current_user_can( 'edit_post', $pid ) ) {
					continue;
				}
				$n = $counts[ $pid ] ?? 0;
				?>
				<tr>
					<td><?php self::page_cell( $pid ); ?></td>
					<td class="siblinks-muted"><?php echo wp_kses_post( self::last_check_label( $j ) ); ?></td>
					<td class="siblinks-num-col"><?php echo $n ? '<span class="siblinks-count is-strong">' . esc_html( number_format_i18n( $n ) ) . '</span>' : '<span class="siblinks-muted">0</span>'; ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		self::toolbar( 'checked', $search, $paged, $total, false );
	}

	// ------------------------------------------------------------- tab: all pages (0.19.0)

	/** A column heading that sorts the list (and says how it is sorted). */
	private static function th_sort( $text, $key, $orderby, $order, $search, $cls = '' ) {
		$on   = $key === $orderby;
		$next = $on ? ( 'asc' === $order ? 'desc' : 'asc' ) : ( 'title' === $key ? 'asc' : 'desc' );
		$args = array(
			'orderby' => $key,
			'order'   => $next,
		);
		if ( '' !== $search ) {
			$args['s'] = rawurlencode( $search );
		}
		$sort = $on ? ( 'asc' === $order ? 'ascending' : 'descending' ) : 'none';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped below; the arrows are fixed HTML entities.
		printf(
			'<th scope="col" aria-sort="%1$s"%2$s><a class="siblinks-sort%3$s" href="%4$s">%5$s<span class="siblinks-sort-arrow" aria-hidden="true">%6$s</span></a></th>',
			esc_attr( $sort ),
			$cls ? ' class="' . esc_attr( $cls ) . '"' : '',
			$on ? ' is-on' : '',
			esc_url( self::tab_url( 'links', $args ) ),
			esc_html( $text ),
			$on ? ( 'asc' === $order ? '&#8593;' : '&#8595;' ) : '&#8597;'
		);
	}

	/** On a phone the column headings are hidden: a small form sorts the list there. */
	private static function sort_form( $orderby, $order, $search, $big ) {
		$by = array(
			'in-asc'        => __( 'Fewest pages linking to it first', 'siblinks' ),
			'in-desc'       => __( 'Most pages linking to it first', 'siblinks' ),
			'out-asc'       => __( 'Fewest links from it first', 'siblinks' ),
			'title-asc'     => __( 'By title', 'siblinks' ),
			'strength-desc' => __( 'Strongest first', 'siblinks' ),
			'strength-asc'  => __( 'Weakest first', 'siblinks' ),
		);
		if ( $big ) {
			unset( $by['strength-desc'], $by['strength-asc'] );
		}
		$now = $orderby . '-' . $order;
		?>
		<form method="get" class="siblinks-sort-form">
			<input type="hidden" name="page" value="siblinks-suggestions">
			<input type="hidden" name="tab" value="links">
			<?php if ( '' !== $search ) : ?>
				<input type="hidden" name="s" value="<?php echo esc_attr( $search ); ?>">
			<?php endif; ?>
			<label for="siblinks-sort-by"><?php esc_html_e( 'Sort', 'siblinks' ); ?></label>
			<select id="siblinks-sort-by" name="sort">
				<?php foreach ( $by as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $now, $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Sort', 'siblinks' ); ?></button>
		</form>
		<?php
	}

	private static function tab_links( $idx, $search, $paged, $offset ) {
		echo '<p class="siblinks-tab-intro">' . esc_html__( 'Every published page: how many pages link to it, to how many pages it links, and how strong it is in the links of the site. A link from a strong page helps more, so a link from a strong page to a weak page that matters to you is worth adding. Only links inside the content are counted.', 'siblinks' ) . '</p>';
		if ( ! $idx['done'] ) {
			self::empty_state( __( 'The list appears when the scan finishes. You can leave the page open or come back later.', 'siblinks' ), '' );
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only sort of the list
		$big     = SibLinks_Graph::too_large();
		$orderby = sanitize_key( wp_unslash( $_GET['orderby'] ?? ( $big ? 'in' : 'strength' ) ) );
		$order   = sanitize_key( wp_unslash( $_GET['order'] ?? '' ) );
		$pair = explode( '-', sanitize_key( wp_unslash( $_GET['sort'] ?? '' ) ) );
		if ( 2 === count( $pair ) ) {
			list( $orderby, $order ) = $pair;
		}
		// phpcs:enable
		$orderby = in_array( $orderby, $big ? array( 'in', 'out', 'title' ) : array( 'strength', 'in', 'out', 'title' ), true ) ? $orderby : ( $big ? 'in' : 'strength' );
		$order   = in_array( $order, array( 'asc', 'desc' ), true ) ? $order : ( 'title' === $orderby ? 'asc' : 'desc' );
		$author  = current_user_can( 'edit_others_posts' ) ? 0 : get_current_user_id();
		$list    = SibLinks_Graph::pages( $search, $author, $orderby, $order, self::PER_PAGE, $offset );
		$keep    = array(
			'orderby' => $orderby,
			'order'   => $order,
		);
		self::toolbar( 'links', $search, $paged, $list['count'], true, $keep );
		if ( ! $list['rows'] ) {
			self::empty_state( __( 'There are no published pages yet.', 'siblinks' ), $search );
			return;
		}
		if ( $big ) {
			echo '<p class="siblinks-scan-note" role="status">' . esc_html__( 'This site has too many pages or links to work out their strength, so only the numbers of links are shown.', 'siblinks' ) . '</p>';
		} elseif ( ! SibLinks_Graph::data() ) {
			echo '<p class="siblinks-scan-note" role="status">' . esc_html__( 'The strength of the pages is being worked out. It appears here in a few minutes.', 'siblinks' ) . '</p>';
		}
		self::sort_form( $orderby, $order, $search, $big );
		$head = array(
			'in'       => __( 'Pages linking to it', 'siblinks' ),
			'out'      => __( 'Links from it', 'siblinks' ),
			'strength' => __( 'Strength', 'siblinks' ),
		);
		?>
		<table class="widefat striped siblinks-table siblinks-list siblinks-all">
			<thead><tr>
				<?php
				self::th_sort( __( 'Page', 'siblinks' ), 'title', $orderby, $order, $search );
				self::th_sort( $head['in'], 'in', $orderby, $order, $search, 'siblinks-num-col' );
				self::th_sort( $head['out'], 'out', $orderby, $order, $search, 'siblinks-num-col' );
				if ( ! $big ) {
					self::th_sort( $head['strength'], 'strength', $orderby, $order, $search, 'siblinks-num-col' );
				}
				self::th_actions();
				?>
			</tr></thead>
			<tbody>
			<?php foreach ( $list['rows'] as $r ) : ?>
				<?php
				$pid    = $r['id'];
				$level  = SibLinks_Graph::level( $pid );
				$in_url = 'high' !== $level && SibLinks_Inbound::can_run( $pid ) ? SibLinks_Inbound::url( $pid ) : '';
				?>
				<tr>
					<td><?php self::page_cell( $pid, true, true ); ?></td>
					<td class="siblinks-num-col" data-label="<?php echo esc_attr( $head['in'] ); ?>"><?php echo $r['in'] ? esc_html( number_format_i18n( $r['in'] ) ) : '<span class="siblinks-count is-warn">0</span>'; ?></td>
					<td class="siblinks-num-col" data-label="<?php echo esc_attr( $head['out'] ); ?>"><?php echo esc_html( number_format_i18n( $r['out'] ) ); ?></td>
					<?php if ( ! $big ) : ?>
						<td class="siblinks-num-col" data-label="<?php echo esc_attr( $head['strength'] ); ?>">
							<?php if ( '' !== $level ) : ?>
								<span class="siblinks-strength siblinks-strength-<?php echo esc_attr( $level ); ?>"><?php echo esc_html( SibLinks_Graph::level_label( $level ) ); ?></span>
							<?php endif; ?>
						</td>
					<?php endif; ?>
					<td class="siblinks-actions-col">
						<?php if ( '' !== $in_url ) : ?>
							<a class="button" href="<?php echo esc_url( $in_url ); ?>"><?php esc_html_e( 'Find pages to link to it', 'siblinks' ); ?></a>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		self::toolbar( 'links', $search, $paged, $list['count'], false, $keep );
		echo '<p class="siblinks-foot-note">' . esc_html__( 'The strength is worked out on your site from the links between the pages: a page that many pages link to, especially strong pages, is stronger. It is updated a few minutes after pages change. A link through a redirect is counted after it is fixed in Link health. "Find pages to link to it" uses one check.', 'siblinks' ) . '</p>';
	}

	// ------------------------------------------------------------- tab: growth (Search Console)

	private static function tab_growth( $search, $paged, $offset ) {
		$note = SibLinks_GSC::notice();
		if ( $note ) {
			echo '<div class="notice notice-' . esc_attr( $note[0] ) . ' inline"><p>' . esc_html( $note[1] ) . '</p></div>';
		}
		$data = SibLinks_GSC::data();
		if ( ! $data ) {
			self::gsc_intro();
			return;
		}
		$rows = SibLinks_GSC::growth();
		if ( '' !== $search ) {
			$rows = array_values( array_filter( $rows, fn( $g ) => self::title_has( $g['id'], $search ) ) );
		}
		echo '<p class="siblinks-tab-intro">' . esc_html__( 'Pages Google already shows a lot in searches, but in positions 4 to 20. Internal links from related pages help Google understand that they matter, and can move them up. They are suggested as targets before other pages in every check.', 'siblinks' ) . '</p>';
		self::gsc_status( $data );
		self::toolbar( 'growth', $search, $paged, count( $rows ) );
		if ( ! $rows ) {
			self::empty_state( __( 'No pages in positions 4 to 20 with enough impressions were found. After you import new data, the list is updated.', 'siblinks' ), $search );
			return;
		}
		$slice = array_slice( $rows, $offset, self::PER_PAGE );
		$links = self::inbound_counts( wp_list_pluck( $slice, 'id' ) );
		$head  = array(
			'i'     => __( 'Impressions', 'siblinks' ),
			'c'     => __( 'Clicks', 'siblinks' ),
			'pos'   => __( 'Average position', 'siblinks' ),
			'links' => __( 'Pages linking to it', 'siblinks' ),
		);
		?>
		<table class="widefat striped siblinks-table siblinks-list siblinks-growth">
			<thead><tr>
				<?php
				self::th( __( 'Page', 'siblinks' ) );
				foreach ( $head as $label ) {
					self::th( $label, 'siblinks-num-col' );
				}
				self::th_actions();
				?>
			</tr></thead>
			<tbody>
			<?php foreach ( $slice as $g ) : ?>
				<?php $in_url = SibLinks_Inbound::can_run( $g['id'] ) ? SibLinks_Inbound::url( $g['id'] ) : ''; ?>
				<tr>
					<td><?php self::page_cell( $g['id'] ); ?></td>
					<td class="siblinks-num-col" data-label="<?php echo esc_attr( $head['i'] ); ?>"><?php echo esc_html( number_format_i18n( $g['i'] ) ); ?></td>
					<td class="siblinks-num-col" data-label="<?php echo esc_attr( $head['c'] ); ?>"><?php echo esc_html( number_format_i18n( $g['c'] ) ); ?></td>
					<td class="siblinks-num-col" data-label="<?php echo esc_attr( $head['pos'] ); ?>"><?php echo esc_html( number_format_i18n( $g['pos'], 1 ) ); ?></td>
					<td class="siblinks-num-col" data-label="<?php echo esc_attr( $head['links'] ); ?>"><?php echo esc_html( number_format_i18n( $links[ $g['id'] ] ?? 0 ) ); ?></td>
					<td class="siblinks-actions-col">
						<?php if ( '' !== $in_url ) : ?>
							<a class="button" href="<?php echo esc_url( $in_url ); ?>"><?php esc_html_e( 'Find pages to link to it', 'siblinks' ); ?></a>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		self::toolbar( 'growth', $search, $paged, count( $rows ), false );
		if ( SibLinks_Inbound::server_ready() ) {
			echo '<p class="siblinks-foot-note">' . esc_html__( '"Find pages to link to it" searches the site for matching pages, and uses one check.', 'siblinks' ) . '</p>';
		}
		if ( SibLinks_GSC::can_manage() ) {
			echo '<details class="siblinks-gsc-again"><summary>' . esc_html__( 'Update or delete the data', 'siblinks' ) . '</summary>';
			self::gsc_steps();
			self::gsc_form( true );
			echo '</details>';
		}
	}

	/** Case-insensitive title match (mbstring when available). */
	public static function title_has( $pid, $search ) {
		$t = (string) get_the_title( $pid );
		return false !== ( function_exists( 'mb_stripos' ) ? mb_stripos( $t, $search ) : stripos( $t, $search ) );
	}

	/** How many pages link to each of these (from the link index). */
	private static function inbound_counts( array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$l    = SibLinks_DB::links_table();
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT target_id, COUNT(*) AS n FROM %i WHERE target_id IN ($in) AND source_id <> target_id GROUP BY target_id", array_merge( array( $l ), $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- $in is a list of %d placeholders; the plugin's own table.
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r['target_id'] ] = (int) $r['n'];
		}
		return $out;
	}

	private static function gsc_status( array $data ) {
		$pages = count( $data['pages'] );
		/* translators: 1: time since the import, e.g. "3 days ago", 2: number of pages found on the site. */
		$text = sprintf( _n( 'The data was imported %1$s · %2$s page found on the site.', 'The data was imported %1$s · %2$s pages found on the site.', $pages, 'siblinks' ), SibLinks_Admin::ago( gmdate( 'Y-m-d H:i:s', (int) $data['at'] ) ), number_format_i18n( $pages ) );
		echo '<p class="siblinks-scan-note">' . esc_html( $text );
		if ( (int) $data['at'] < time() - 45 * DAY_IN_SECONDS ) {
			echo ' <strong>' . esc_html__( 'The data is more than a month and a half old. Import new data.', 'siblinks' ) . '</strong>';
		}
		echo '</p>';
	}

	/** First visit: what this is, why, and how to get the file. */
	private static function gsc_intro() {
		$strong = array( 'strong' => array() );
		?>
		<div class="siblinks-gsc-intro">
			<h2><?php esc_html_e( 'Strengthen pages with data from Google', 'siblinks' ); ?></h2>
			<p><?php esc_html_e( 'Google Search Console shows which pages of your site Google already shows in the search results, and how often. A page that shows up a lot, but in positions 4 to 20, is an opportunity: internal links from related pages help Google understand that it matters, and can move it up to the top results.', 'siblinks' ); ?></p>
			<p><?php echo wp_kses( __( '<strong>What we do with the data:</strong> we list these pages here, with a button that finds pages on the site that could link to them, and we suggest them as targets before other pages in every check.', 'siblinks' ), $strong ); ?></p>
			<p><?php echo wp_kses( __( '<strong>Privacy:</strong> there is no need to connect to Google and no need for a key. The file is read here, on your site, and is not kept. Only the numbers of each page (impressions, clicks and position) are kept, only on your site, and they are not sent anywhere. Only the choice of which pages to suggest first affects the checks.', 'siblinks' ), $strong ); ?></p>
			<?php self::gsc_steps(); ?>
			<?php self::gsc_form( false ); ?>
		</div>
		<?php
	}

	private static function gsc_steps() {
		?>
		<h3 class="siblinks-gsc-steps-title"><?php esc_html_e( 'How to download the file', 'siblinks' ); ?></h3>
		<ol class="siblinks-gsc-steps">
			<li>
				<?php
				printf(
					/* translators: %s: link to Google Search Console. */
					esc_html__( 'Go to %s and choose the site.', 'siblinks' ),
					'<a href="https://search.google.com/search-console" target="_blank" rel="noopener">Google Search Console<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'siblinks' ) . '</span></a>'
				);
				?>
			</li>
			<li><?php esc_html_e( 'In the side menu, click "Performance", and then "Search results".', 'siblinks' ); ?></li>
			<li><?php esc_html_e( 'At the top, choose a date range. 3 months is recommended.', 'siblinks' ); ?></li>
			<li><?php esc_html_e( 'Click "Export" in the top corner, and choose "Download CSV". A zip file is downloaded.', 'siblinks' ); ?></li>
			<li><?php esc_html_e( 'Upload the zip file here, as it is. There is no need to open it.', 'siblinks' ); ?></li>
		</ol>
		<p class="siblinks-foot-note"><?php esc_html_e( 'Searches change over time. It is worth doing this once a month.', 'siblinks' ); ?></p>
		<?php
	}

	private static function gsc_form( $has_data ) {
		if ( ! SibLinks_GSC::can_manage() ) {
			echo '<p class="siblinks-foot-note">' . esc_html__( 'The site admin can import the data.', 'siblinks' ) . '</p>';
			return;
		}
		?>
		<form class="siblinks-gsc-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
			<input type="hidden" name="action" value="siblinks_gsc_import">
			<?php wp_nonce_field( 'siblinks_gsc_import' ); ?>
			<label for="siblinks-gsc-file" class="siblinks-label"><?php esc_html_e( 'The file from Search Console (zip or CSV)', 'siblinks' ); ?></label>
			<input type="file" id="siblinks-gsc-file" name="siblinks_gsc_file" accept=".zip,.csv" required aria-describedby="siblinks-gsc-max">
			<span class="siblinks-muted" id="siblinks-gsc-max">
				<?php
				/* translators: %s: the largest file size the site accepts, e.g. "8 MB". */
				echo esc_html( sprintf( __( 'Up to %s', 'siblinks' ), size_format( min( SibLinks_GSC::MAX_BYTES, wp_max_upload_size() ) ) ) );
				?>
			</span>
			<button type="submit" class="button button-primary"><?php echo esc_html( $has_data ? __( 'Import new data', 'siblinks' ) : __( 'Import the data', 'siblinks' ) ); ?></button>
		</form>
		<?php if ( $has_data ) : ?>
			<form class="siblinks-gsc-form siblinks-gsc-clear" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="siblinks_gsc_clear">
				<?php wp_nonce_field( 'siblinks_gsc_clear' ); ?>
				<button type="submit" class="button-link siblinks-danger"><?php esc_html_e( 'Delete the data', 'siblinks' ); ?></button>
			</form>
		<?php endif; ?>
		<?php
	}
}
