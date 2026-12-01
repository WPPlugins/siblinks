<?php
// Removes the plugin's tables, options, scheduled events and user settings (on every site of a network).
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/** Clean up the current site. */
function siblinks_uninstall_site() {
	global $wpdb;
	foreach ( array( 'siblinks_jobs', 'siblinks_suggestions', 'siblinks_links' ) as $table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removes the plugin's own tables on uninstall.
	}
	foreach ( array( 'siblinks_index_state', 'siblinks_index_dirty', 'siblinks_profile_state', 'siblinks_url_status', 'siblinks_health_more', 'siblinks_health_loopback', 'siblinks_bulk_queue', 'siblinks_queue_lock', 'siblinks_settings', 'siblinks_db_version', 'siblinks_gsc', 'siblinks_server_version', 'siblinks_strength', 'siblinks_strength_dirty', 'siblinks_strength_try' ) as $opt ) {
		delete_option( $opt );
	}
	// "Add link": a lock row left by a request that died, and what is kept for "Undo".
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'siblinks_apply_lock_' ) . '%', $wpdb->esc_like( '_transient_siblinks_undo_' ) . '%', $wpdb->esc_like( '_transient_timeout_siblinks_undo_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- removes the plugin's own rows on uninstall; no WordPress API deletes by prefix.
	delete_post_meta_by_key( '_siblinks_profile_v1' ); // page profiles (what each page is about)
	delete_post_meta_by_key( '_siblinks_link_check_v1' ); // links to fix, per page
	delete_transient( 'siblinks_plan' );
	delete_transient( 'siblinks_health_counts' );
	delete_transient( 'siblinks_health_report' );
	delete_transient( 'siblinks_plan_error' );
	foreach ( array( 'siblinks_cron_poll', 'siblinks_daily_cleanup', 'siblinks_site_tick', 'siblinks_site_soon' ) as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $siblinks_blog_id ) {
		switch_to_blog( (int) $siblinks_blog_id );
		siblinks_uninstall_site();
		restore_current_blog();
	}
} else {
	siblinks_uninstall_site();
}

// User meta is shared by the whole network.
delete_metadata( 'user', 0, 'siblinks_welcome_hidden', '', true );
