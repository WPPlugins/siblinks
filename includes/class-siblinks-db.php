<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Local storage: jobs and suggestions. The site is the source of truth.
 */
class SibLinks_DB {

	public static function jobs_table() {
		global $wpdb;
		return $wpdb->prefix . 'siblinks_jobs';
	}

	public static function links_table() {
		global $wpdb;
		return $wpdb->prefix . 'siblinks_links';
	}

	public static function suggestions_table() {
		global $wpdb;
		return $wpdb->prefix . 'siblinks_suggestions';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$jobs    = self::jobs_table();
		$sugg    = self::suggestions_table();

		dbDelta(
			"CREATE TABLE {$jobs} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				post_id bigint(20) unsigned NOT NULL,
				job_id varchar(64) NOT NULL,
				kind varchar(8) NOT NULL DEFAULT 'out',
				status varchar(20) NOT NULL DEFAULT 'queued',
				error varchar(64) NULL,
				stats longtext NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY post_id (post_id),
				KEY post_kind (post_id, kind),
				KEY status (status)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$sugg} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				post_id bigint(20) unsigned NOT NULL,
				job_id varchar(64) NOT NULL,
				target_id bigint(20) unsigned NOT NULL,
				kind varchar(8) NOT NULL DEFAULT 'out',
				sentence text NOT NULL,
				sentence_hash char(40) NOT NULL,
				paragraph_index int(11) NOT NULL DEFAULT 0,
				anchor_hint varchar(255) NULL,
				score float NOT NULL DEFAULT 0,
				strength varchar(8) NOT NULL DEFAULT 'mid',
				reason varchar(255) NULL,
				debug text NULL,
				status varchar(20) NOT NULL DEFAULT 'new',
				created_at datetime NOT NULL,
				done_at datetime NULL,
				PRIMARY KEY  (id),
				KEY post_status (post_id, status),
				KEY target_id (target_id)
			) {$charset};"
		);

		// Internal-link graph of the site (who links to whom), for the dashboard.
		$links = self::links_table();
		dbDelta(
			"CREATE TABLE {$links} (
				source_id bigint(20) unsigned NOT NULL,
				target_id bigint(20) unsigned NOT NULL,
				PRIMARY KEY  (source_id, target_id),
				KEY target_id (target_id)
			) {$charset};"
		);

		// Types are written as MySQL reports them, so dbDelta does not alter unchanged columns on
		// every upgrade. The version is saved only when the newest column is really there, so a
		// failed upgrade is tried again on the next request.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, or one atomic statement; no WordPress API covers it, and the rows change with every check, so they are not cached.
		$has = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $jobs, 'kind' ) );
		if ( $has ) {
			update_option( 'siblinks_db_version', SIBLINKS_DB_VERSION );
		}
	}

	public static function maybe_upgrade() {
		if ( get_option( 'siblinks_db_version' ) !== SIBLINKS_DB_VERSION ) {
			self::install();
		}
	}
}
