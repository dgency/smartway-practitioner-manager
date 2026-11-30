<?php
/**
 * Uninstall (runs only when the plugin is DELETED from the Plugins screen, never on deactivation).
 *
 * By default nothing is removed: applications, history and settings stay in the database, so installing the plugin
 * again continues where it left off. Data is removed only when an administrator turned on the Danger-zone setting
 * "Delete all plugin data when the plugin is deleted" (option spm_delete_data_on_uninstall).
 *
 * Even then, the plugin never touches: the `practitioner` role definition, any user's roles, user accounts, orders,
 * the design plugin's dxd_submission posts, their meta (_dxd_fields, _dxd_approved) or license files (dxd_file_*).
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Removes this plugin's own data from the current site, when the Danger-zone option is on.
 *
 * @return void
 */
function smartway_pm_uninstall_site() {
	global $wpdb;

	$flag   = get_option( 'spm_delete_data_on_uninstall', 'no' );
	$delete = in_array( $flag, array( true, 1, '1', 'yes', 'on', 'true' ), true );
	if ( ! $delete ) {
		return;
	}

	// Tables.
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'spm_events' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- table name from $wpdb->prefix.
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'spm_applications' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- table name from $wpdb->prefix.

	// Options (the spm_ prefix is reserved for this plugin) and transients.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'spm_' ) . '%' ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_spm_' ) . '%', $wpdb->esc_like( '_transient_timeout_spm_' ) . '%' ) );

	// This plugin's own user meta and post meta (_spm_*). Roles and the design plugin's meta are left alone.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_spm_' ) . '%' ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_spm_' ) . '%' ) );

	// Screen options of the admin list screens: "Applications per page" (spm_per_page) and the hidden columns
	// (manage{screen id}columnshidden, where the screen ids contain the page slugs spm-practitioners / spm-pending).
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key = %s OR meta_key LIKE %s OR meta_key LIKE %s", 'spm_per_page', 'manage%' . $wpdb->esc_like( 'spm-practitioners' ) . '%columnshidden', 'manage%' . $wpdb->esc_like( 'spm-pending' ) . '%columnshidden' ) );

	// The admin capability.
	$roles = wp_roles();
	foreach ( array_keys( $roles->roles ) as $name ) {
		$role = get_role( $name );
		if ( $role && $role->has_cap( 'manage_smartway_practitioners' ) ) {
			$role->remove_cap( 'manage_smartway_practitioners' );
		}
	}

	wp_cache_delete( 'counts', 'spm' );
	// The options were deleted with SQL: drop their cached copies too (persistent object caches such as Memcached).
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
		wp_cache_flush();
	}
}

if ( is_multisite() && function_exists( 'get_sites' ) ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $smartway_pm_site_id ) {
		switch_to_blog( (int) $smartway_pm_site_id );
		smartway_pm_uninstall_site();
		restore_current_blog();
	}
} else {
	smartway_pm_uninstall_site();
}
