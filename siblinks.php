<?php
/**
 * Plugin Name:       SibLinks
 * Plugin URI:        https://www.siblinks.co.il/
 * Description:       Internal link suggestions for every page and post: which sentence to link, and to which page. Uses the SibLinks service.
 * Version:           0.21.0
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            SibLinks
 * Author URI:        https://www.lexa.co.il/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       siblinks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SIBLINKS_VERSION', '0.21.0' );
define( 'SIBLINKS_DB_VERSION', '3' );
define( 'SIBLINKS_FILE', __FILE__ );
define( 'SIBLINKS_DIR', plugin_dir_path( __FILE__ ) );
define( 'SIBLINKS_URL', plugin_dir_url( __FILE__ ) );

require_once SIBLINKS_DIR . 'includes/class-siblinks-db.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-settings.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-api.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-content.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-profile.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-health.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-jobs.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-inbound.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-gsc.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-site.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-graph.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-fix.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-textmatch.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-apply.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-queue.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-export.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-dashboard.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-admin.php';
require_once SIBLINKS_DIR . 'includes/class-siblinks-editor.php';

register_activation_hook( __FILE__, array( 'SibLinks_DB', 'install' ) );
register_deactivation_hook( __FILE__, 'siblinks_deactivate' );

/** Remove the plugin's scheduled events (on every site, for a network deactivation). */
function siblinks_deactivate( $network_wide = false ) {
	if ( $network_wide && is_multisite() && function_exists( 'get_sites' ) ) {
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $blog_id ) {
			switch_to_blog( (int) $blog_id );
			SibLinks_Jobs::unschedule();
			SibLinks_Site::unschedule();
			restore_current_blog();
		}
		return;
	}
	SibLinks_Jobs::unschedule();
	SibLinks_Site::unschedule();
}

add_action( 'plugins_loaded', array( 'SibLinks_DB', 'maybe_upgrade' ) );
add_action( SibLinks_Jobs::CRON_HOOK, array( 'SibLinks_Jobs', 'cron_poll' ) );
add_action( SibLinks_Jobs::CLEAN_HOOK, array( 'SibLinks_Jobs', 'cleanup' ) );
add_action( 'deleted_post', array( 'SibLinks_Jobs', 'on_deleted_post' ) );
add_action( 'admin_init', array( 'SibLinks_Jobs', 'schedule_cleanup' ) );

SibLinks_Site::init();
add_action( 'init', array( 'SibLinks_Admin', 'init' ) );
add_action( 'init', array( 'SibLinks_Dashboard', 'init' ) );
add_action( 'init', array( 'SibLinks_Health', 'init' ) );
add_action( 'init', array( 'SibLinks_Inbound', 'init' ) );
add_action( 'init', array( 'SibLinks_GSC', 'init' ) );
add_action( 'init', array( 'SibLinks_Editor', 'init' ) );
add_action( 'init', array( 'SibLinks_Graph', 'init' ) );
add_action( 'init', array( 'SibLinks_Fix', 'init' ) );
add_action( 'init', array( 'SibLinks_Apply', 'init' ) );
add_action( 'init', array( 'SibLinks_Queue', 'init' ) );
add_action( 'init', array( 'SibLinks_Export', 'init' ) );
add_action( 'admin_bar_menu', array( 'SibLinks_Admin', 'admin_bar' ), 90 );
