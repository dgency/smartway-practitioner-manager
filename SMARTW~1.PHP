<?php
/**
 * Plugin Name:          Smartway Practitioner Manager
 * Description:          Practitioner applications, review and approval for WooCommerce.
 * Version:              1.1.0
 * Author:               Dgency - Anik Khan
 * Text Domain:          smartway-practitioner-manager
 * Domain Path:          /languages
 * Requires at least:    6.4
 * Requires PHP:         7.4
 * WC requires at least: 8.0
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Another copy of this plugin is already loaded (for example a rollback copy in a second folder): stop quietly.
if ( defined( 'SPM_VERSION' ) ) {
	return;
}

define( 'SPM_VERSION', '1.1.0' );
define( 'SPM_DB_VERSION', '2' );
define( 'SPM_FILE', __FILE__ );
define( 'SPM_DIR', plugin_dir_path( __FILE__ ) );
define( 'SPM_URL', plugin_dir_url( __FILE__ ) );

if ( ! function_exists( 'smartway_pm_load_files' ) ) {
	/**
	 * Loads the class files of all three parts (core, front end, admin). A missing file is skipped, never fatal.
	 * Loaded later, only where needed:
	 * - the Elementor widget (includes/elementor/class-widget-application.php) by SPM_Elementor_Integration on
	 *   `elementor/widgets/register`, because its base class exists only then;
	 * - the two list tables (admin/class-practitioner-list.php, admin/class-pending-list.php, which need
	 *   WP_List_Table) by SPM_Admin_Menu::load_list_classes() on the plugin's own list screens.
	 *
	 * @return void
	 */
	function smartway_pm_load_files() {
		$files = array(
			// Core.
			'includes/class-database.php',
			'includes/class-applications.php',
			'includes/class-audit-log.php',
			'includes/class-roles.php',
			'includes/class-approval.php',
			'includes/class-access-control.php',
			'includes/class-migration.php',
			'includes/class-activator.php',
			'includes/class-plugin.php',
			// Front end.
			'includes/class-email-manager.php',
			'includes/class-registration.php',
			'includes/class-elementor-integration.php',
			'public/class-shortcodes.php',
			'public/class-frontend.php',
		);
		foreach ( $files as $file ) {
			if ( file_exists( SPM_DIR . $file ) ) {
				require_once SPM_DIR . $file;
			}
		}

		if ( ! is_admin() ) {
			return;
		}
		// admin-post.php and admin-ajax.php are admin requests too (the action handlers live here).
		$admin = array(
			'admin/class-admin-actions.php',
			'admin/class-submission-box.php',
			'admin/class-admin-menu.php',
		);
		foreach ( $admin as $file ) {
			if ( file_exists( SPM_DIR . $file ) ) {
				require_once SPM_DIR . $file;
			}
		}
	}
}
smartway_pm_load_files();

if ( ! function_exists( 'smartway_pm_activate' ) ) {
	/**
	 * Activation: tables, admin capability, default options.
	 *
	 * @param bool $network_wide Network activation.
	 * @return void
	 */
	function smartway_pm_activate( $network_wide = false ) {
		if ( class_exists( 'SPM_Activator' ) ) {
			SPM_Activator::activate( (bool) $network_wide );
		}
	}
}
register_activation_hook( __FILE__, 'smartway_pm_activate' );

if ( ! function_exists( 'smartway_pm_deactivate' ) ) {
	/**
	 * Deactivation: deletes nothing, changes no role.
	 *
	 * @return void
	 */
	function smartway_pm_deactivate() {
		if ( class_exists( 'SPM_Activator' ) ) {
			SPM_Activator::deactivate();
		}
	}
}
register_deactivation_hook( __FILE__, 'smartway_pm_deactivate' );

if ( ! function_exists( 'smartway_pm_declare_wc_compatibility' ) ) {
	/**
	 * WooCommerce: compatible with High-Performance Order Storage (the plugin never reads or writes orders).
	 *
	 * @return void
	 */
	function smartway_pm_declare_wc_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
}
add_action( 'before_woocommerce_init', 'smartway_pm_declare_wc_compatibility' );

if ( ! class_exists( 'SPM_Plugin' ) ) {
	/**
	 * Admin notice when the core files are missing (the plugin then does nothing at all).
	 *
	 * @return void
	 */
	function smartway_pm_missing_files_notice() {
		if ( current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Smartway Practitioner Manager is incomplete (core files are missing) and is not running. Upload the full plugin again.', 'smartway-practitioner-manager' ) . '</p></div>';
		}
	}
	add_action( 'admin_notices', 'smartway_pm_missing_files_notice' );
	return;
}

/* ---------- Global API (section 5 of the spec): thin wrappers around the services ---------- */

if ( ! function_exists( 'smartway_pm' ) ) {
	/**
	 * The plugin object.
	 *
	 * @return SPM_Plugin
	 */
	function smartway_pm(): SPM_Plugin {
		return SPM_Plugin::instance();
	}

	/**
	 * Validates a practitioner application sent by the design plugin's form route (dxd/v1/form).
	 *
	 * @param array                $fields  Fields with the design's names (first_name, last_name, email, phone,
	 *                                      practitioner_type, practice_name, practice_address, website, license_number,
	 *                                      license_state, message, agreed_to_terms).
	 * @param WP_REST_Request|null $request The REST request (file params, hp, current user).
	 * @return array|WP_Error Normalized fields, or an error with a 'status' (spm_invalid 422, spm_exists 409,
	 *                        spm_pending 409, spm_approved 409, spm_rate 429, spm_spam).
	 */
	function smartway_pm_intake_validate( array $fields, $request = null ) {
		$service = smartway_pm()->registration;
		if ( ! is_object( $service ) || ! is_callable( array( $service, 'validate' ) ) ) {
			return $fields; // Registration service missing: the design plugin's own checks apply.
		}
		try {
			return $service->validate( $fields, $request );
		} catch ( \Throwable $e ) {
			error_log( 'Smartway Practitioner Manager: intake validation failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return new WP_Error( 'spm_error', __( 'We could not check your application right now. Please try again in a few minutes.', 'smartway-practitioner-manager' ), array( 'status' => 500 ) );
		}
	}

	/**
	 * Stores a validated application for a saved dxd_submission post and sends Email 1 (applicant) and Email 2 (admins).
	 *
	 * @param int                  $submission_id dxd_submission post ID (holds the license file).
	 * @param array                $fields        Normalized fields from smartway_pm_intake_validate().
	 * @param WP_REST_Request|null $request       The REST request.
	 * @param bool                 $has_file      True when a document was uploaded.
	 * @return int|WP_Error Application ID.
	 */
	function smartway_pm_intake_store( int $submission_id, array $fields, $request = null, bool $has_file = false ) {
		$plugin  = smartway_pm();
		$service = $plugin->registration;
		try {
			if ( is_object( $service ) && is_callable( array( $service, 'store' ) ) ) {
				return $service->store( $submission_id, $fields, $request, $has_file );
			}
			return $plugin->fallback_store( $submission_id, $fields, $has_file );
		} catch ( \Throwable $e ) {
			error_log( 'Smartway Practitioner Manager: intake store failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return new WP_Error( 'spm_error', __( 'The application could not be saved.', 'smartway-practitioner-manager' ), array( 'status' => 500 ) );
		}
	}

	/**
	 * Practitioner status of a user.
	 *
	 * @param int $user_id User ID.
	 * @return string 'approved' (has the practitioner role) | 'pending' | 'declined' (latest application) | ''.
	 */
	function smartway_pm_user_status( int $user_id ): string {
		return class_exists( 'SPM_Access_Control' ) ? SPM_Access_Control::user_status( $user_id ) : '';
	}

	/**
	 * True when the user (default: the current user) is an approved practitioner.
	 *
	 * @param int|WP_User|null $user User.
	 * @return bool
	 */
	function smartway_pm_is_approved( $user = null ): bool {
		if ( class_exists( 'SPM_Access_Control' ) ) {
			return SPM_Access_Control::is_approved( $user );
		}
		$user = null === $user ? wp_get_current_user() : ( $user instanceof WP_User ? $user : get_userdata( (int) $user ) );
		return $user instanceof WP_User && in_array( 'practitioner', (array) $user->roles, true );
	}
}

smartway_pm()->hook();
