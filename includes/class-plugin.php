<?php
/**
 * Main plugin object: wires the services, loads the text domain and runs the database upgrade check.
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Singleton returned by smartway_pm().
 *
 * Services are created on plugins_loaded (priority 10). Each one hooks itself in its own init() method.
 * A service whose file is missing, or whose class fails to start, is left null and logged; it never stops the site.
 */
final class SPM_Plugin {

	/**
	 * The instance.
	 *
	 * @var SPM_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Static data-access classes (class names; call SPM_Applications::get() or smartway_pm()->applications::get()).
	 *
	 * @var string
	 */
	public $applications = 'SPM_Applications';

	/**
	 * Events API class name.
	 *
	 * @var string
	 */
	public $audit = 'SPM_Audit_Log';

	/**
	 * Role helpers.
	 *
	 * @var SPM_Roles|null
	 */
	public $roles = null;

	/**
	 * Approval service.
	 *
	 * @var SPM_Approval|null
	 */
	public $approval = null;

	/**
	 * Access control (status, sync hooks, gates).
	 *
	 * @var SPM_Access_Control|null
	 */
	public $access = null;

	/**
	 * Migration (report and import).
	 *
	 * @var SPM_Migration|null
	 */
	public $migration = null;

	/**
	 * Emails (SPM_Email_Manager).
	 *
	 * @var object|null
	 */
	public $email = null;

	/**
	 * Registration intake (SPM_Registration).
	 *
	 * @var object|null
	 */
	public $registration = null;

	/**
	 * Shortcodes (SPM_Shortcodes).
	 *
	 * @var object|null
	 */
	public $shortcodes = null;

	/**
	 * Front end (SPM_Frontend).
	 *
	 * @var object|null
	 */
	public $frontend = null;

	/**
	 * Elementor integration (SPM_Elementor_Integration).
	 *
	 * @var object|null
	 */
	public $elementor = null;

	/**
	 * Admin menu (SPM_Admin_Menu, admin requests only).
	 *
	 * @var object|null
	 */
	public $admin = null;

	/**
	 * Admin-post handlers (SPM_Admin_Actions, admin requests only).
	 *
	 * @var object|null
	 */
	public $actions = null;

	/**
	 * Meta box on the dxd_submission edit screen (SPM_Submission_Box, admin requests only).
	 *
	 * @var object|null
	 */
	public $submission_box = null;

	/**
	 * Whether boot() ran.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * The instance.
	 *
	 * @return SPM_Plugin
	 */
	public static function instance(): SPM_Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Use instance().
	 */
	private function __construct() {}

	/**
	 * Registers the boot hook (called once from the main file).
	 *
	 * @return void
	 */
	public function hook(): void {
		if ( did_action( 'plugins_loaded' ) ) {
			$this->boot();
			return;
		}
		add_action( 'plugins_loaded', array( $this, 'boot' ), 10 );
	}

	/**
	 * Creates the services. Runs once.
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		if ( class_exists( 'SPM_Database' ) ) {
			SPM_Database::maybe_upgrade();
		}
		if ( (string) get_option( 'spm_version', '' ) !== SPM_VERSION ) {
			update_option( 'spm_version', SPM_VERSION );
		}

		add_action( 'init', array( $this, 'load_textdomain' ), 0 );
		add_action( 'admin_init', array( $this, 'ensure_cap' ) );
		add_action( 'admin_notices', array( $this, 'dependency_notices' ) );

		// Core.
		$this->roles     = $this->make( 'SPM_Roles' );
		$this->approval  = $this->make( 'SPM_Approval' );
		$this->access    = $this->make( 'SPM_Access_Control' );
		$this->migration = $this->make( 'SPM_Migration' );

		// Front (emails first: other services send through it).
		$this->email        = $this->make( 'SPM_Email_Manager' );
		$this->registration = $this->make( 'SPM_Registration' );
		$this->shortcodes   = $this->make( 'SPM_Shortcodes' );
		$this->frontend     = $this->make( 'SPM_Frontend' );
		$this->elementor    = $this->make( 'SPM_Elementor_Integration' );

		// Admin (admin-post.php and admin-ajax.php are admin requests too).
		if ( is_admin() ) {
			$this->admin          = $this->make( 'SPM_Admin_Menu' );
			$this->actions        = $this->make( 'SPM_Admin_Actions' );
			$this->submission_box = $this->make( 'SPM_Submission_Box' );
		}

		/**
		 * Fires after the services were created.
		 *
		 * @param SPM_Plugin $plugin The plugin.
		 */
		do_action( 'smartway_pm/loaded', $this );
	}

	/**
	 * Creates one service and calls its init(). Returns null when the class is missing or fails to start.
	 *
	 * @param string $class Class name.
	 * @return object|null
	 */
	private function make( string $class ) {
		if ( ! class_exists( $class ) ) {
			return null;
		}
		try {
			try {
				$service = new $class();
			} catch ( \ArgumentCountError $e ) {
				$service = new $class( $this );
			}
			if ( method_exists( $service, 'init' ) ) {
				$service->init();
			}
			return $service;
		} catch ( \Throwable $e ) {
			error_log( 'Smartway Practitioner Manager: ' . $class . ' did not start: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return null;
		}
	}

	/**
	 * Loads translations from /languages.
	 *
	 * @return void
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'smartway-practitioner-manager', false, dirname( plugin_basename( SPM_FILE ) ) . '/languages' );
	}

	/**
	 * Makes sure administrators have the plugin capability (cheap in-memory check; writes only when missing).
	 *
	 * @return void
	 */
	public function ensure_cap(): void {
		if ( class_exists( 'SPM_Roles' ) ) {
			SPM_Roles::add_cap();
		}
	}

	/**
	 * Warnings for administrators on the plugin pages and the Plugins screen: WooCommerce missing, practitioner role
	 * missing, tables missing.
	 *
	 * @return void
	 */
	public function dependency_notices(): void {
		if ( ! class_exists( 'SPM_Roles' ) || ! current_user_can( SPM_Roles::CAP ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( 0 !== strpos( $page, 'spm-' ) && ! ( $screen && 'plugins' === $screen->id ) ) {
			return;
		}
		$messages = array();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$messages[] = __( 'Smartway Practitioner Manager needs WooCommerce for My Account links and practitioner pricing.', 'smartway-practitioner-manager' );
		}
		if ( ! SPM_Roles::role_exists() ) {
			$messages[] = __( 'The "practitioner" role does not exist on this site, so applications cannot be approved. This plugin never creates that role itself.', 'smartway-practitioner-manager' );
		}
		if ( class_exists( 'SPM_Database' ) && ! SPM_Database::tables_exist() ) {
			$messages[] = __( 'The Smartway Practitioner Manager tables are missing. Deactivate and activate the plugin to create them.', 'smartway-practitioner-manager' );
		}
		foreach ( $messages as $message ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $message ) . '</p></div>';
		}
	}

	/**
	 * Minimal intake used by smartway_pm_intake_store() only when SPM_Registration is not loaded: the application is
	 * still recorded (status pending, event `submitted`) and the emails are sent if the email service exists.
	 *
	 * @param int   $submission_id dxd_submission post ID.
	 * @param array $fields        Fields with the design's names.
	 * @param bool  $has_file      Document uploaded.
	 * @return int|WP_Error Application ID.
	 */
	public function fallback_store( int $submission_id, array $fields, bool $has_file = false ) {
		if ( ! class_exists( 'SPM_Applications' ) || ! class_exists( 'SPM_Audit_Log' ) ) {
			return new WP_Error( 'spm_unavailable', __( 'The application could not be saved.', 'smartway-practitioner-manager' ), array( 'status' => 500 ) );
		}
		$now     = current_time( 'mysql', true );
		$user_id = get_current_user_id();
		$data    = SPM_Applications::map_fields( $fields );
		if ( $user_id > 0 ) {
			$user          = get_userdata( $user_id );
			$data['email'] = $user ? (string) $user->user_email : ( isset( $data['email'] ) ? $data['email'] : '' );
		}
		$data['user_id']       = $user_id > 0 ? $user_id : null;
		$data['submission_id'] = $submission_id > 0 ? $submission_id : null;
		$data['has_document']  = $has_file;
		$data['status']        = 'pending';
		$data['source']        = 'form';
		$data['consent_at']    = isset( $fields['agreed_to_terms'] ) && 'yes' === $fields['agreed_to_terms'] ? $now : null;

		$id = SPM_Applications::insert( $data );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		SPM_Audit_Log::add( $id, 'submitted', __( 'Application received from the practitioner form.', 'smartway-practitioner-manager' ), 0, false );

		/** This action is documented by the registration service. */
		do_action( 'smartway_pm/application_created', $id );

		$app = SPM_Applications::get( $id );
		if ( $app && is_object( $this->email ) ) {
			foreach ( array( 'send_received', 'send_admin_new' ) as $method ) {
				if ( is_callable( array( $this->email, $method ) ) ) {
					$this->email->$method( $app );
				}
			}
		}
		return $id;
	}

	/**
	 * True on the development copy (new., staging. or dev. host).
	 *
	 * @return bool
	 */
	public static function is_dev_host(): bool {
		if ( class_exists( 'SPM_Approval' ) ) {
			return SPM_Approval::is_dev_host();
		}
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return 0 === strpos( $host, 'new.' ) || 0 === strpos( $host, 'staging.' ) || 0 === strpos( $host, 'dev.' );
	}
}
