<?php
/**
 * Activation and deactivation.
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Activation creates or upgrades the tables, gives the admin capability to administrators and adds default
 * options (never overwriting existing ones). Deactivation deletes nothing, changes no role and grants nothing.
 */
class SPM_Activator {

	/**
	 * Activation hook.
	 *
	 * @param bool $network_wide True when network-activated on multisite.
	 * @return void
	 */
	public static function activate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide && function_exists( 'get_sites' ) ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::activate_site();
				restore_current_blog();
			}
			return;
		}
		self::activate_site();
	}

	/**
	 * Activation work for the current site.
	 *
	 * @return void
	 */
	public static function activate_site(): void {
		if ( class_exists( 'SPM_Database' ) ) {
			SPM_Database::install();
		}
		if ( class_exists( 'SPM_Roles' ) ) {
			SPM_Roles::add_cap();
		}

		// Defaults (add_option never overwrites a saved value).
		add_option( 'spm_brand', 'Detoxamin' );
		add_option( 'spm_admin_recipients', (string) get_option( 'admin_email' ) );
		if ( false === get_option( 'spm_installed_at', false ) ) {
			add_option( 'spm_installed_at', current_time( 'mysql', true ), '', false );
		}
		update_option( 'spm_version', SPM_VERSION );
	}

	/**
	 * Deactivation hook: nothing destructive. Data, roles, capabilities and settings stay, so reactivating (or rolling
	 * back to an earlier copy) continues where it left off.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		wp_cache_delete( 'counts', 'spm' );
	}
}
