<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings: server connection, which content to use, and calibration.
 */
class SibLinks_Settings {

	const OPTION = 'siblinks_settings';

	/** Public post types that are not pages of the site: media, and Elementor's templates and floating buttons. */
	const NOT_CONTENT = array( 'attachment', 'elementor_library', 'e-floating-buttons' );

	public static function defaults() {
		return array(
			'api_base'         => 'https://api.siblinks.co.il',
			'site_id'          => '',
			'secret'           => '',
			'post_types'       => array( 'post', 'page' ),
			'max_targets'      => 100,
			'max_links'        => 15,
			'priority_ids'     => '',
			'excluded_ids'     => '',
			'extraction'       => 'auto',
			'content_selector' => '',
			'include_private'  => 0,
			'run_cap'          => 'publish_posts',
			'use_cornerstone'  => 1,
		);
	}

	/** Connection values that may be set in wp-config.php instead of the database. */
	const CONSTANTS = array(
		'api_base' => 'SIBLINKS_API_BASE',
		'site_id'  => 'SIBLINKS_SITE_ID',
		'secret'   => 'SIBLINKS_SECRET',
	);

	/** Who may start a check (each capability includes the roles above it). */
	public static function run_caps() {
		return array(
			'edit_posts'        => __( 'Everyone who can write (including contributors)', 'siblinks' ),
			'publish_posts'     => __( 'Authors, editors and admins', 'siblinks' ),
			'edit_others_posts' => __( 'Editors and admins', 'siblinks' ),
			'manage_options'    => __( 'Admins only', 'siblinks' ),
		);
	}

	public static function locked( $key ) {
		return isset( self::CONSTANTS[ $key ] ) && defined( self::CONSTANTS[ $key ] );
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		$all   = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		// Settings saved before 0.10.0 may hold types that are not pages (Elementor templates).
		$types             = array_values( array_diff( (array) $all['post_types'], self::NOT_CONTENT ) );
		$all['post_types'] = $types ? $types : array( 'post', 'page' );
		foreach ( self::CONSTANTS as $key => $const ) {
			if ( defined( $const ) ) {
				$all[ $key ] = 'api_base' === $key ? self::normalize_base( constant( $const ) ) : trim( (string) constant( $const ) );
			}
		}
		return $all;
	}

	/** True on a local or development install (WP 5.5+ environment type). */
	public static function is_dev_env() {
		return function_exists( 'wp_get_environment_type' ) && in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
	}

	/** localhost, 127.0.0.1, [::1], *.local, *.localhost, *.test */
	public static function is_local_host( $host ) {
		$host = strtolower( trim( (string) $host ) );
		return in_array( $host, array( 'localhost', '127.0.0.1', '[::1]', '::1' ), true )
			|| (bool) preg_match( '/\.(local|localhost|test)$/', $host );
	}

	/**
	 * Plain HTTP only for local hosts on a local/development install, or when SIBLINKS_ALLOW_HTTP is
	 * defined: page content and signed requests must not travel unencrypted.
	 */
	public static function base_allowed( $url ) {
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		if ( 'https' === $scheme ) {
			return true;
		}
		if ( 'http' !== $scheme ) {
			return false;
		}
		if ( defined( 'SIBLINKS_ALLOW_HTTP' ) && SIBLINKS_ALLOW_HTTP ) {
			return true;
		}
		return self::is_dev_env() && self::is_local_host( wp_parse_url( $url, PHP_URL_HOST ) );
	}

	public static function get( $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	public static function is_configured() {
		$s = self::all();
		return '' !== $s['api_base'] && '' !== $s['site_id'] && '' !== $s['secret'];
	}

	/** Parse a comma/space/newline separated list of post IDs. */
	public static function id_list( $key ) {
		$raw = (string) self::get( $key );
		$ids = array_filter( array_map( 'absint', preg_split( '/[\s,]+/', $raw ) ) );
		return array_values( array_unique( $ids ) );
	}

	/**
	 * A Secret is printable ASCII without spaces (the service issues URL-safe base64). Only spaces,
	 * line breaks and other characters a Secret cannot hold are removed: sanitize_text_field() would
	 * also change sequences like "%ab", and the signature would then fail.
	 */
	public static function sanitize_secret( $secret ) {
		return (string) preg_replace( '/[^\x21-\x7E]/', '', is_string( $secret ) ? $secret : '' );
	}

	/** https://api.example.com/v1/ -> https://api.example.com */
	public static function normalize_base( $url ) {
		$url = untrailingslashit( trim( (string) $url ) );
		$url = preg_replace( '#/v1$#', '', $url );
		return esc_url_raw( untrailingslashit( $url ), array( 'http', 'https' ) );
	}

	/** Add a page to "excluded pages" (used by "don't suggest this page"). */
	public static function exclude_target( $post_id ) {
		self::add_to_list( 'excluded_ids', $post_id );
	}

	/** Add a page to "priority pages" (used by the dashboard for pages nobody links to). */
	public static function prioritize( $post_id ) {
		self::add_to_list( 'priority_ids', $post_id );
	}

	private static function add_to_list( $key, $post_id ) {
		$saved = get_option( self::OPTION, array() );
		$saved = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		$ids   = self::id_list( $key );
		if ( ! in_array( (int) $post_id, $ids, true ) ) {
			$ids[]         = (int) $post_id;
			$saved[ $key ] = implode( ', ', $ids );
			update_option( self::OPTION, $saved ); // goes through sanitize(), which keeps the other values
		}
	}

	public static function register() {
		register_setting(
			'siblinks_settings_group',
			self::OPTION,
			array( 'sanitize_callback' => array( __CLASS__, 'sanitize' ) )
		);
	}

	public static function sanitize( $input ) {
		$old = self::all();
		$out = self::defaults();
		$in  = is_array( $input ) ? $input : array();

		$base = self::normalize_base( $in['api_base'] ?? '' );
		if ( '' === $base ) {
			$base = $out['api_base']; // empty field: the service's address
		}
		if ( '' !== $base && ! self::base_allowed( $base ) ) {
			add_settings_error( self::OPTION, 'siblinks_https', __( 'The server address must start with https:// so the page content travels encrypted. The previous address was kept.', 'siblinks' ) );
			$base = $old['api_base'];
		}
		$out['api_base'] = $base;
		$out['site_id']  = sanitize_text_field( $in['site_id'] ?? '' );
		$secret          = self::sanitize_secret( $in['secret'] ?? '' );
		$saved           = get_option( self::OPTION, array() );
		$saved_secret    = is_array( $saved ) ? (string) ( $saved['secret'] ?? '' ) : '';
		$out['secret']   = '' !== $secret ? $secret : $saved_secret; // blank keeps the saved secret
		// Values defined in wp-config.php are never written to the database.
		foreach ( self::CONSTANTS as $key => $const ) {
			if ( defined( $const ) ) {
				$out[ $key ] = '';
			}
		}

		// Only public, existing content types may be sent to the server.
		$public            = array_keys( get_post_types( array( 'public' => true ) ) );
		$types             = array_values( array_intersect( array_map( 'sanitize_key', (array) ( $in['post_types'] ?? array() ) ), $public ) );
		$types             = array_values( array_diff( $types, self::NOT_CONTENT ) );
		$out['post_types'] = $types ? $types : array_values( array_intersect( array( 'post', 'page' ), $public ) );

		$out['include_private'] = empty( $in['include_private'] ) ? 0 : 1;
		$cap                    = (string) ( $in['run_cap'] ?? 'publish_posts' );
		$out['run_cap']         = array_key_exists( $cap, self::run_caps() ) ? $cap : 'publish_posts';

		$out['max_targets'] = max( 1, min( 10000, absint( $in['max_targets'] ?? 100 ) ) );
		$out['max_links']   = max( 1, min( 20, absint( $in['max_links'] ?? 15 ) ) );

		$out['priority_ids']     = sanitize_textarea_field( $in['priority_ids'] ?? '' );
		$out['use_cornerstone']  = empty( $in['use_cornerstone'] ) ? 0 : 1;
		$out['excluded_ids']     = sanitize_textarea_field( $in['excluded_ids'] ?? '' );
		$ext                     = $in['extraction'] ?? 'auto';
		$out['extraction']       = in_array( $ext, array( 'auto', 'http' ), true ) ? $ext : 'auto';
		$out['content_selector'] = sanitize_text_field( $in['content_selector'] ?? '' );

		// The cached plan (limits, balance) belongs to the connection: forget it only when that changed.
		$old = (array) get_option( self::OPTION, array() );
		foreach ( array( 'api_base', 'site_id', 'secret' ) as $k ) {
			if ( (string) ( $old[ $k ] ?? '' ) !== (string) ( $out[ $k ] ?? ( $old[ $k ] ?? '' ) ) ) {
				delete_transient( 'siblinks_plan' );
				delete_transient( 'siblinks_plan_error' );
				break;
			}
		}
		return $out;
	}

	/** Where a new customer signs up and gets a Site ID and a Secret. */
	const SIGNUP_URL = 'https://app.siblinks.co.il/';

	/**
	 * Connection state for the settings header, from the cache only (never calls the server).
	 *
	 * @return array{label:string, class:string, note:string}
	 */
	private static function connection_state() {
		if ( ! self::is_configured() ) {
			return array(
				'label' => __( 'Not connected', 'siblinks' ),
				'class' => '',
				'note'  => '',
			);
		}
		$problem = SibLinks_Api::access_problem();
		if ( '' !== $problem ) {
			return array(
				'label' => __( 'Connection problem', 'siblinks' ),
				'class' => ' is-low',
				'note'  => $problem,
			);
		}
		if ( is_array( get_transient( 'siblinks_plan' ) ) ) {
			return array(
				'label' => __( 'Connected', 'siblinks' ),
				'class' => ' is-good',
				'note'  => SibLinks_Admin::credits_text(),
			);
		}
		return array(
			'label' => __( 'Not tested yet', 'siblinks' ),
			'class' => '',
			'note'  => '',
		);
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s     = self::all();
		$types = get_post_types( array( 'public' => true ), 'objects' );
		foreach ( self::NOT_CONTENT as $nc ) {
			unset( $types[ $nc ] );
		}
		$name   = self::OPTION;
		$config = esc_html__( 'Set in the wp-config.php file.', 'siblinks' );
		$state  = self::connection_state();
		?>
		<div class="wrap siblinks-wrap">
		<div class="siblinks-page siblinks-settings">
			<div class="siblinks-head">
				<div class="siblinks-head-main">
					<h1><?php esc_html_e( 'SibLinks: Settings', 'siblinks' ); ?></h1>
					<p class="siblinks-head-sub"><span><?php esc_html_e( 'The connection to the service, privacy, and the content that checks use.', 'siblinks' ); ?></span></p>
				</div>
				<div class="siblinks-head-side">
					<span class="siblinks-pill<?php echo esc_attr( $state['class'] ); ?>" id="siblinks-conn-state"><?php echo esc_html( $state['label'] ); ?></span>
					<?php if ( '' !== $state['note'] ) : ?>
						<span class="siblinks-muted"><?php echo esc_html( $state['note'] ); ?></span>
					<?php endif; ?>
				</div>
			</div>

			<?php settings_errors(); // our own menu: WordPress prints these itself only under Settings ?>

			<?php if ( ! self::is_configured() ) : ?>
				<div class="siblinks-box siblinks-start">
					<h2><?php esc_html_e( 'Connect the site in three steps', 'siblinks' ); ?></h2>
					<ol class="siblinks-steps">
						<li>
							<strong><?php esc_html_e( 'Sign up and add your site', 'siblinks' ); ?></strong>
							<span><?php esc_html_e( 'In the SibLinks customer area. There you get a Site ID and a Secret for this site.', 'siblinks' ); ?></span>
							<a class="button button-primary" href="<?php echo esc_url( self::SIGNUP_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'To the customer area', 'siblinks' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'siblinks' ); ?></span></a>
						</li>
						<li>
							<strong><?php esc_html_e( 'Paste the Site ID and the Secret below', 'siblinks' ); ?></strong>
							<span><?php esc_html_e( 'Then click "Save settings" at the bottom of the screen.', 'siblinks' ); ?></span>
						</li>
						<li>
							<strong><?php esc_html_e( 'Click "Test connection"', 'siblinks' ); ?></strong>
							<span><?php esc_html_e( 'If it says "Connected", you can check your first page.', 'siblinks' ); ?></span>
						</li>
					</ol>
					<p class="siblinks-muted">
						<?php
						printf(
							wp_kses(
								/* translators: %s: address of the Link health screen. */
								__( 'Meanwhile, <a href="%s">Link health</a> already works, with no connection and at no cost: it finds broken internal links on the site.', 'siblinks' ),
								array( 'a' => array( 'href' => array() ) )
							),
							esc_url( admin_url( 'admin.php?page=' . SibLinks_Health::PAGE ) )
						);
						?>
					</p>
				</div>
			<?php elseif ( SibLinks_Dashboard::show_welcome() ) : ?>
				<div class="notice notice-info inline"><p>
					<?php
					printf(
						wp_kses(
							/* translators: %s: address of the links dashboard. */
							__( 'The connection is set. Click "Test connection" below, and then <a href="%s"><strong>go on to the first steps</strong></a>.', 'siblinks' ),
							array(
								'a'      => array( 'href' => array() ),
								'strong' => array(),
							)
						),
						esc_url( SibLinks_Admin::page_url() )
					);
					?>
				</p></div>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php settings_fields( 'siblinks_settings_group' ); ?>

				<div class="siblinks-box">
					<h2><?php esc_html_e( 'Connection to the server', 'siblinks' ); ?></h2>
					<p class="siblinks-box-intro">
						<?php
						printf(
							wp_kses(
								/* translators: %s: address of the SibLinks customer area. */
								__( 'The Site ID and the Secret are in the <a href="%s" target="_blank" rel="noopener">customer area</a>, on the page of this site.', 'siblinks' ),
								array(
									'a' => array(
										'href'   => array(),
										'target' => array(),
										'rel'    => array(),
									),
								)
							),
							esc_url( self::SIGNUP_URL )
						);
						?>
					</p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="siblinks-site-id">Site ID</label></th>
							<td>
								<input id="siblinks-site-id" type="text" class="regular-text ltr" name="<?php echo esc_attr( $name ); ?>[site_id]" value="<?php echo esc_attr( $s['site_id'] ); ?>" autocomplete="off" <?php disabled( self::locked( 'site_id' ) ); ?>>
								<?php if ( self::locked( 'site_id' ) ) : ?>
									<p class="description"><?php echo $config; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?></p>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="siblinks-secret">Secret</label></th>
							<td>
								<input id="siblinks-secret" type="password" class="regular-text ltr" name="<?php echo esc_attr( $name ); ?>[secret]" value="" autocomplete="new-password" placeholder="<?php echo $s['secret'] ? esc_attr__( '•••••••• (saved)', 'siblinks' ) : ''; ?>" <?php disabled( self::locked( 'secret' ) ); ?>>
								<?php if ( self::locked( 'secret' ) ) : ?>
									<p class="description"><?php esc_html_e( 'Set in the wp-config.php file and not saved in the database.', 'siblinks' ); ?></p>
								<?php else : ?>
									<p class="description"><?php esc_html_e( 'Leave empty to keep the saved value. For better security you can set it in the wp-config.php file:', 'siblinks' ); ?><br><code class="ltr">define( 'SIBLINKS_SECRET', '...' );</code></p>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Connection test', 'siblinks' ); ?></th>
							<td>
								<button type="button" class="button" id="siblinks-test"><?php esc_html_e( 'Test connection', 'siblinks' ); ?></button>
								<span id="siblinks-test-result" class="siblinks-inline-result" aria-live="polite"></span>
								<p class="description"><?php esc_html_e( 'The test uses the values in the form, even before you save.', 'siblinks' ); ?></p>
							</td>
						</tr>
					</table>
				</div>

				<div class="siblinks-box">
					<h2><?php esc_html_e( 'Privacy and permissions', 'siblinks' ); ?></h2>
					<p class="siblinks-box-intro"><?php esc_html_e( 'Each check sends the links server the content of the page being checked, as a visitor sees it, and a short summary of each target page: address, headings, description, focus keyword and the start of the text. A search for "pages that could link here" sends the summary of the page and summaries of other pages on the site, and then the content of up to 20 published pages. The server processes this to compute the suggestions and does not keep it. Search Console data you import on the links dashboard stays on the site and is not sent anywhere. It is a good idea to mention this in the site\'s privacy policy.', 'siblinks' ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="siblinks-run-cap"><?php esc_html_e( 'Who can run a check', 'siblinks' ); ?></label></th>
							<td>
								<select id="siblinks-run-cap" name="<?php echo esc_attr( $name ); ?>[run_cap]">
									<?php foreach ( self::run_caps() as $cap => $label ) : ?>
										<option value="<?php echo esc_attr( $cap ); ?>" <?php selected( $s['run_cap'], $cap ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
								<p class="description"><?php esc_html_e( 'Every check sends content to the server and is counted. Only these users see the check buttons. Searching for pages that could link to a page is open only to the editors and admins among them.', 'siblinks' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Private pages', 'siblinks' ); ?></th>
							<td>
								<label class="siblinks-check"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[include_private]" value="1" <?php checked( $s['include_private'], 1 ); ?>> <?php esc_html_e( 'Allow checking private and password-protected pages', 'siblinks' ); ?></label>
								<p class="description"><?php esc_html_e( 'Off by default, so content that is not public is not sent to the server. Drafts and scheduled pages can always be checked.', 'siblinks' ); ?></p>
							</td>
						</tr>
					</table>
				</div>

				<div class="siblinks-box">
					<h2><?php esc_html_e( 'Content', 'siblinks' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Content types', 'siblinks' ); ?></th>
							<td>
								<?php foreach ( $types as $type ) : ?>
									<label class="siblinks-check">
										<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[post_types][]" value="<?php echo esc_attr( $type->name ); ?>" <?php checked( in_array( $type->name, $s['post_types'], true ) ); ?>>
										<?php echo esc_html( $type->labels->name ); ?>
									</label>
								<?php endforeach; ?>
								<p class="description"><?php esc_html_e( 'Both pages to check and targets to link to.', 'siblinks' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="siblinks-max-targets"><?php esc_html_e( 'Maximum target pages', 'siblinks' ); ?></label></th>
							<td>
								<input id="siblinks-max-targets" type="number" min="1" max="10000" name="<?php echo esc_attr( $name ); ?>[max_targets]" value="<?php echo esc_attr( $s['max_targets'] ); ?>">
								<p class="description"><?php esc_html_e( 'No more than your plan on the server allows. Preferred pages are sent first, then pages from the same categories, then the newest. On a multilingual site only pages in the same language are sent.', 'siblinks' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="siblinks-max-links"><?php esc_html_e( 'Maximum suggestions per page', 'siblinks' ); ?></label></th>
							<td><input id="siblinks-max-links" type="number" min="1" max="20" name="<?php echo esc_attr( $name ); ?>[max_links]" value="<?php echo esc_attr( $s['max_links'] ); ?>"></td>
						</tr>
						<tr>
							<th scope="row"><label for="siblinks-priority"><?php esc_html_e( 'Preferred pages', 'siblinks' ); ?></label></th>
							<td>
								<textarea id="siblinks-priority" class="large-text ltr" rows="2" name="<?php echo esc_attr( $name ); ?>[priority_ids]"><?php echo esc_textarea( $s['priority_ids'] ); ?></textarea>
								<p class="description"><?php esc_html_e( 'Page IDs separated by commas. Important pages, like product or service pages, that are worth linking to more.', 'siblinks' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Cornerstone pages', 'siblinks' ); ?></th>
							<td>
								<label class="siblinks-check"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[use_cornerstone]" value="1" <?php checked( $s['use_cornerstone'], 1 ); ?>> <?php esc_html_e( 'Prefer the cornerstone pages marked in Yoast SEO or Rank Math', 'siblinks' ); ?></label>
								<p class="description"><?php echo esc_html( SibLinks_Graph::cornerstone_note() ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="siblinks-excluded"><?php esc_html_e( 'Excluded pages', 'siblinks' ); ?></label></th>
							<td>
								<textarea id="siblinks-excluded" class="large-text ltr" rows="2" name="<?php echo esc_attr( $name ); ?>[excluded_ids]"><?php echo esc_textarea( $s['excluded_ids'] ); ?></textarea>
								<p class="description"><?php esc_html_e( 'IDs of pages that are never suggested as targets, for example terms of use or contact.', 'siblinks' ); ?></p>
							</td>
						</tr>
					</table>
				</div>

				<details class="siblinks-box siblinks-advanced"<?php echo ( 'auto' !== $s['extraction'] || '' !== $s['content_selector'] || ! self::is_default_base( $s['api_base'] ) || self::locked( 'api_base' ) ) ? ' open' : ''; ?>>
					<summary><?php esc_html_e( 'Advanced settings', 'siblinks' ); ?></summary>
					<p class="siblinks-box-intro"><?php esc_html_e( 'Usually there is no need to change these.', 'siblinks' ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Reading the content', 'siblinks' ); ?></th>
							<td>
								<label class="siblinks-check"><input type="radio" name="<?php echo esc_attr( $name ); ?>[extraction]" value="auto" <?php checked( $s['extraction'], 'auto' ); ?>> <?php esc_html_e( 'Automatic (Elementor, block editor, classic editor)', 'siblinks' ); ?></label>
								<label class="siblinks-check"><input type="radio" name="<?php echo esc_attr( $name ); ?>[extraction]" value="http" <?php checked( $s['extraction'], 'http' ); ?>> <?php esc_html_e( 'Load the published page', 'siblinks' ); ?></label>
								<p class="description"><?php esc_html_e( 'Loading the page suits other page builders. It works only for published pages.', 'siblinks' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="siblinks-selector"><?php esc_html_e( 'Content area on the page (advanced)', 'siblinks' ); ?></label></th>
							<td>
								<input id="siblinks-selector" type="text" class="regular-text ltr" name="<?php echo esc_attr( $name ); ?>[content_selector]" value="<?php echo esc_attr( $s['content_selector'] ); ?>" placeholder="main">
								<p class="description"><?php esc_html_e( 'Only when loading the published page. Supported:', 'siblinks' ); ?> <code>tag</code>, <code>#id</code>, <code>.class</code>, <code>tag.class</code>.</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="siblinks-api-base"><?php esc_html_e( 'Server address', 'siblinks' ); ?></label></th>
							<td>
								<input id="siblinks-api-base" type="url" class="regular-text ltr" name="<?php echo esc_attr( $name ); ?>[api_base]" value="<?php echo esc_attr( $s['api_base'] ); ?>" placeholder="https://api.siblinks.co.il" <?php disabled( self::locked( 'api_base' ) ); ?>>
								<p class="description">
									<?php
									if ( self::locked( 'api_base' ) ) {
										echo $config; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
									} else {
										/* translators: %s: the default server address. */
										echo esc_html( sprintf( __( 'Usually there is no need to change it: %s', 'siblinks' ), 'https://api.siblinks.co.il' ) );
									}
									?>
								</p>
							</td>
						</tr>
					</table>
				</details>

				<div class="siblinks-save">
					<?php submit_button( __( 'Save settings', 'siblinks' ), 'primary', 'submit', false ); ?>
					<?php if ( self::is_configured() ) : ?>
						<a href="<?php echo esc_url( SibLinks_Admin::page_url() ); ?>"><?php esc_html_e( "To the site's links dashboard", 'siblinks' ); ?></a>
					<?php endif; ?>
				</div>
			</form>
		</div>
		</div>
		<?php
	}

	/** True for the default server address (or an empty one, which means the default). */
	private static function is_default_base( $base ) {
		return '' === (string) $base || self::normalize_base( (string) $base ) === self::normalize_base( self::defaults()['api_base'] );
	}
}
