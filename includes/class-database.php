<?php
/**
 * Database schema: the applications table and the append-only events table.
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates and upgrades the plugin tables with dbDelta and keeps the schema version in `spm_db_version`.
 */
class SPM_Database {

	/** Option that stores the installed schema version. */
	const VERSION_OPTION = 'spm_db_version';

	/**
	 * Applications table name for the current site (multisite aware, read at call time).
	 *
	 * @return string
	 */
	public static function applications_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'spm_applications';
	}

	/**
	 * Events (audit history) table name for the current site.
	 *
	 * @return string
	 */
	public static function events_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'spm_events';
	}

	/**
	 * The CREATE TABLE statements in dbDelta format.
	 *
	 * Column types are written in lower case with display widths (bigint(20), tinyint(1)) because that is how
	 * MySQL/MariaDB report them, so running dbDelta again changes nothing.
	 *
	 * @return string
	 */
	public static function schema(): string {
		global $wpdb;
		$collate = $wpdb->get_charset_collate();
		$apps    = self::applications_table();
		$events  = self::events_table();

		return "CREATE TABLE {$apps} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
user_id bigint(20) unsigned NULL,
submission_id bigint(20) unsigned NULL,
email varchar(190) NOT NULL,
first_name varchar(100) NOT NULL DEFAULT '',
last_name varchar(100) NOT NULL DEFAULT '',
phone varchar(40) NOT NULL DEFAULT '',
profession varchar(120) NOT NULL DEFAULT '',
business_name varchar(190) NOT NULL DEFAULT '',
business_address varchar(255) NOT NULL DEFAULT '',
website varchar(255) NOT NULL DEFAULT '',
license_number varchar(100) NOT NULL DEFAULT '',
license_state varchar(20) NOT NULL DEFAULT '',
message text NULL,
has_document tinyint(1) NOT NULL DEFAULT 0,
extra longtext NULL,
status varchar(20) NOT NULL DEFAULT 'pending',
source varchar(20) NOT NULL DEFAULT 'form',
flag varchar(40) NOT NULL DEFAULT '',
consent_at datetime NULL,
submitted_at datetime NOT NULL,
updated_at datetime NOT NULL,
reviewed_by bigint(20) unsigned NULL,
reviewed_at datetime NULL,
public_reason text NULL,
internal_notes longtext NULL,
notify_status varchar(20) NOT NULL DEFAULT '',
notify_type varchar(20) NOT NULL DEFAULT '',
prev_roles text NULL,
PRIMARY KEY  (id),
KEY status_submitted (status,submitted_at),
KEY email (email),
KEY user_id (user_id),
KEY submission_id (submission_id)
) {$collate};
CREATE TABLE {$events} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
application_id bigint(20) unsigned NOT NULL,
event varchar(40) NOT NULL,
actor_id bigint(20) unsigned NULL,
message text NULL,
is_internal tinyint(1) NOT NULL DEFAULT 1,
created_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY app_time (application_id,created_at)
) {$collate};";
	}

	/**
	 * Transient set when an install left the tables missing; maybe_upgrade() retries after it expires.
	 */
	const RETRY_TRANSIENT = 'spm_db_install_retry';

	/**
	 * Creates or upgrades both tables and records the schema version, but only when both tables exist afterwards
	 * (otherwise maybe_upgrade() tries again later instead of believing the install worked).
	 *
	 * @return bool True when both tables exist.
	 */
	public static function install(): bool {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$from = (string) get_option( self::VERSION_OPTION, '' );
		dbDelta( self::schema() );
		$ok = self::tables_exist();
		if ( $ok ) {
			if ( '' !== $from && version_compare( $from, '2', '<' ) ) {
				self::upgrade_2();
			}
			update_option( self::VERSION_OPTION, SPM_DB_VERSION );
			delete_transient( self::RETRY_TRANSIENT );
		} else {
			set_transient( self::RETRY_TRANSIENT, 1, 10 * MINUTE_IN_SECONDS );
			error_log( 'Smartway Practitioner Manager: the database tables could not be created; retrying in 10 minutes.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
		if ( class_exists( 'SPM_Applications' ) ) {
			SPM_Applications::flush_cache();
		}
		return $ok;
	}

	/**
	 * Runs on every request (plugins_loaded): installs or upgrades when the stored version differs.
	 * Also covers updates that replaced the files without running the activation hook. After a failed install it
	 * waits for the retry transient to expire, so a broken database is not hit with dbDelta on every request.
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		if ( (string) get_option( self::VERSION_OPTION, '' ) === (string) SPM_DB_VERSION ) {
			return;
		}
		if ( get_transient( self::RETRY_TRANSIENT ) ) {
			return;
		}
		self::install();
		if ( class_exists( 'SPM_Roles' ) ) {
			SPM_Roles::add_cap();
		}
	}

	/**
	 * DB version 2: records imported for accounts without a registration date (0000-00-00) stored the import time as
	 * "Registered". They get the "unknown" date instead, so they sort last and stay out of date filters.
	 *
	 * @return void
	 */
	private static function upgrade_2(): void {
		global $wpdb;
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'UPDATE ' . self::applications_table() . " a INNER JOIN {$wpdb->users} u ON u.ID = a.user_id SET a.submitted_at = %s WHERE a.source IN ( 'imported', 'manual' ) AND ( u.user_registered IS NULL OR CAST( u.user_registered AS CHAR ) LIKE %s )", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				'1970-01-01 00:00:01',
				'0000-00-00%'
			)
		);
		if ( class_exists( 'SPM_Applications' ) ) {
			SPM_Applications::flush_cache();
		}
	}

	/**
	 * True when both tables exist.
	 *
	 * @return bool
	 */
	public static function tables_exist(): bool {
		global $wpdb;
		foreach ( array( self::applications_table(), self::events_table() ) as $table ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			if ( ! is_string( $found ) || 0 !== strcasecmp( $found, $table ) ) { // Case-insensitive: lower_case_table_names hosts.
				return false;
			}
		}
		return true;
	}

	/**
	 * Drops both tables. Only uninstall.php (with the Danger-zone option on) removes data; this helper is
	 * here for completeness and is never called on deactivation.
	 *
	 * @return void
	 */
	public static function drop_tables(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::events_table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name built from $wpdb->prefix.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::applications_table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name built from $wpdb->prefix.
		delete_option( self::VERSION_OPTION );
	}
}
