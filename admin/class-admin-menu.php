<?php
/**
 * Practitioner admin menu, its pages, and the helpers the admin views share.
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers "Practitioner" in wp-admin (All Practitioner, Pending Practitioner with a count bubble)
 * and renders the list, details, email previews, import and settings screens.
 */
class SPM_Admin_Menu {

	/** Capability for every page and action of the plugin. */
	const CAP = 'manage_smartway_practitioners';

	/** Slug of the top-level page (All Practitioner). */
	const SLUG = 'spm-practitioners';

	/** Slug of the Pending Practitioner page. */
	const SLUG_PENDING = 'spm-pending';

	/** User option for the screen option "Applications per page". */
	const PER_PAGE = 'spm_per_page';

	/**
	 * Hook suffix of the All page.
	 *
	 * @var string
	 */
	protected $hook_all = '';

	/**
	 * Hook suffix of the Pending page.
	 *
	 * @var string
	 */
	protected $hook_pending = '';

	/**
	 * List table of the current screen (created on load-{hook}).
	 *
	 * @var SPM_Practitioner_List|null
	 */
	protected $table = null;

	/**
	 * Adds the hooks. Must run before `admin_menu` (plugins_loaded or init).
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'set-screen-option', array( $this, 'save_screen_option' ), 10, 3 );
		add_filter( 'set_screen_option_' . self::PER_PAGE, array( $this, 'save_screen_option' ), 10, 3 );
		add_filter( 'default_hidden_columns', array( $this, 'default_hidden_columns' ), 10, 2 );
	}

	/* ---------------------------------------------------------------------
	 * Menu and screens
	 * ------------------------------------------------------------------- */

	/**
	 * Top-level "Practitioner" menu with "All Practitioner" and "Pending Practitioner".
	 * The pending count is read on every admin page load, so the bubble follows each submit/approve/decline.
	 *
	 * @return void
	 */
	public function register_menu() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$counts  = self::get_counts();
		$pending = (int) $counts['pending'];

		// The top-level title stays plain so the hook suffixes never change with the count.
		$this->hook_all = (string) add_menu_page(
			__( 'Practitioners', 'smartway-practitioner-manager' ),
			__( 'Practitioner', 'smartway-practitioner-manager' ),
			self::CAP,
			self::SLUG,
			array( $this, 'render_all_page' ),
			'dashicons-id-alt',
			56
		);
		add_submenu_page(
			self::SLUG,
			__( 'All practitioners', 'smartway-practitioner-manager' ),
			__( 'All Practitioner', 'smartway-practitioner-manager' ),
			self::CAP,
			self::SLUG,
			array( $this, 'render_all_page' )
		);
		$this->hook_pending = (string) add_submenu_page(
			self::SLUG,
			__( 'Pending practitioners', 'smartway-practitioner-manager' ),
			__( 'Pending Practitioner', 'smartway-practitioner-manager' ) . ( $pending > 0 ? ' ' . self::count_bubble( $pending ) : '' ),
			self::CAP,
			self::SLUG_PENDING,
			array( $this, 'render_pending_page' )
		);

		if ( '' !== $this->hook_all ) {
			add_action( 'load-' . $this->hook_all, array( $this, 'load_all_page' ) );
		}
		if ( '' !== $this->hook_pending ) {
			add_action( 'load-' . $this->hook_pending, array( $this, 'load_pending_page' ) );
		}

		// Same bubble on the top-level item, added after registration (like core's Comments menu).
		if ( $pending > 0 && isset( $GLOBALS['menu'] ) && is_array( $GLOBALS['menu'] ) ) {
			foreach ( $GLOBALS['menu'] as $i => $item ) {
				if ( isset( $item[2] ) && self::SLUG === $item[2] ) {
					$GLOBALS['menu'][ $i ][0] .= ' ' . self::count_bubble( $pending );
					break;
				}
			}
		}
	}

	/**
	 * The WordPress count bubble.
	 *
	 * @param int $count Number.
	 * @return string
	 */
	public static function count_bubble( $count ) {
		$count = (int) $count;
		return '<span class="awaiting-mod count-' . $count . '"><span class="pending-count">' . esc_html( number_format_i18n( $count ) ) . '</span></span>';
	}

	/**
	 * load-{hook} of the All page: screen option and list table (list view only).
	 *
	 * @return void
	 */
	public function load_all_page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		if ( 'view' === self::current_action() || '' !== self::current_tab() ) {
			return;
		}
		$this->setup_list( 'all' );
	}

	/**
	 * load-{hook} of the Pending page.
	 *
	 * @return void
	 */
	public function load_pending_page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$this->setup_list( 'pending' );
	}

	/**
	 * Screen option "per page" and the list table for this screen.
	 *
	 * @param string $mode all | pending.
	 * @return void
	 */
	protected function setup_list( $mode ) {
		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'Applications per page', 'smartway-practitioner-manager' ),
				'default' => 20,
				'option'  => self::PER_PAGE,
			)
		);
		self::load_list_classes();
		$this->table = ( 'pending' === $mode ) ? new SPM_Pending_List() : new SPM_Practitioner_List();
	}

	/**
	 * Loads the WP_List_Table subclasses (they are only needed on the two list screens).
	 *
	 * @return void
	 */
	public static function load_list_classes() {
		if ( ! class_exists( 'SPM_Practitioner_List' ) ) {
			require_once dirname( __FILE__ ) . '/class-practitioner-list.php';
		}
		if ( ! class_exists( 'SPM_Pending_List' ) ) {
			require_once dirname( __FILE__ ) . '/class-pending-list.php';
		}
	}

	/**
	 * Saves "Applications per page" (1..100).
	 *
	 * @param mixed  $status Value to save, or false.
	 * @param string $option Option name.
	 * @param mixed  $value  Submitted value.
	 * @return mixed
	 */
	public function save_screen_option( $status, $option, $value ) {
		if ( self::PER_PAGE === $option ) {
			return max( 1, min( 100, absint( $value ) ) );
		}
		return $status;
	}

	/**
	 * On the Pending screen, Status and Last updated start hidden (Screen Options can show them).
	 *
	 * @param array          $hidden Hidden column keys.
	 * @param WP_Screen|null $screen Screen.
	 * @return array
	 */
	public function default_hidden_columns( $hidden, $screen ) {
		if ( '' !== $this->hook_pending && is_object( $screen ) && isset( $screen->id ) && $screen->id === $this->hook_pending ) {
			$hidden = array_merge( (array) $hidden, array( 'status', 'updated_at' ) );
		}
		return $hidden;
	}

	/**
	 * Admin CSS/JS on the plugin's pages; CSS also on the dxd_submission edit screen (meta box).
	 *
	 * @param string $hook Hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		$ours = '' !== (string) $hook && in_array( $hook, array( $this->hook_all, $this->hook_pending ), true );
		$box  = false;
		if ( ! $ours && in_array( $hook, array( 'post.php', 'post-new.php' ), true ) && function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			$box    = $screen && 'dxd_submission' === $screen->post_type;
		}
		if ( ! $ours && ! $box ) {
			return;
		}
		$base = self::asset_base();
		$ver  = defined( 'SPM_VERSION' ) ? SPM_VERSION : '1.1.0';
		wp_enqueue_style( 'spm-admin', $base . 'assets/css/admin.css', array(), $ver );
		if ( $ours ) {
			wp_enqueue_script( 'spm-admin', $base . 'assets/js/admin.js', array(), $ver, true );
		}
	}

	/**
	 * Plugin root URL with a trailing slash.
	 *
	 * @return string
	 */
	protected static function asset_base() {
		if ( defined( 'SPM_URL' ) ) {
			return trailingslashit( SPM_URL );
		}
		return plugin_dir_url( dirname( __FILE__ ) );
	}

	/* ---------------------------------------------------------------------
	 * Page callbacks
	 * ------------------------------------------------------------------- */

	/**
	 * All page: list (with tabs) or the details view.
	 *
	 * @return void
	 */
	public function render_all_page() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'smartway-practitioner-manager' ), '', array( 'response' => 403 ) );
		}
		if ( 'view' === self::current_action() ) {
			$this->render_details();
			return;
		}
		$tab = self::current_tab();
		if ( '' === $tab && ! $this->table ) {
			self::load_list_classes();
			$this->table = new SPM_Practitioner_List();
		}
		$this->render_view(
			'dashboard',
			array(
				'mode'   => 'all',
				'tab'    => $tab,
				'table'  => '' === $tab ? $this->table : null,
				'counts' => self::get_counts(),
			)
		);
	}

	/**
	 * Pending page: the same table filtered to pending.
	 *
	 * @return void
	 */
	public function render_pending_page() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'smartway-practitioner-manager' ), '', array( 'response' => 403 ) );
		}
		if ( ! $this->table instanceof SPM_Pending_List ) {
			self::load_list_classes();
			$this->table = new SPM_Pending_List();
		}
		$this->render_view(
			'dashboard',
			array(
				'mode'   => 'pending',
				'tab'    => '',
				'table'  => $this->table,
				'counts' => self::get_counts(),
			)
		);
	}

	/**
	 * Details of one application (&action=view&id=N).
	 *
	 * @return void
	 */
	protected function render_details() {
		$id     = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$from   = ( isset( $_GET['from'] ) && 'pending' === $_GET['from'] ) ? 'pending' : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$app    = ( $id && class_exists( 'SPM_Applications' ) ) ? SPM_Applications::get( $id ) : null;
		$events = array();
		if ( $app && class_exists( 'SPM_Audit_Log' ) ) {
			$events = SPM_Audit_Log::for_application( $id );
			$events = is_array( $events ) ? $events : array();
		}
		$this->render_view(
			'details',
			array(
				'app'    => is_object( $app ) ? $app : null,
				'events' => $events,
				'from'   => $from,
				'id'     => $id,
			)
		);
	}

	/**
	 * Includes admin/views/{name}.php with $data in scope.
	 *
	 * @param string $name View name.
	 * @param array  $data Variables for the view.
	 * @return void
	 */
	protected function render_view( $name, array $data ) {
		$file = dirname( __FILE__ ) . '/views/' . sanitize_key( $name ) . '.php';
		if ( is_readable( $file ) ) {
			include $file;
		}
	}

	/* ---------------------------------------------------------------------
	 * Shared helpers (used by the list tables, the views and the actions)
	 * ------------------------------------------------------------------- */

	/**
	 * Counts by status (SPM_Applications::counts()), zero-filled.
	 *
	 * @return array total, pending, approved, declined.
	 */
	public static function get_counts() {
		$out = array(
			'total'    => 0,
			'pending'  => 0,
			'approved' => 0,
			'declined' => 0,
		);
		if ( class_exists( 'SPM_Applications' ) ) {
			$counts = SPM_Applications::counts();
			if ( is_array( $counts ) ) {
				foreach ( $out as $key => $zero ) {
					$out[ $key ] = isset( $counts[ $key ] ) ? (int) $counts[ $key ] : $zero;
				}
			}
		}
		return $out;
	}

	/**
	 * Tab of the All page: '' (list), emails, migration, settings.
	 *
	 * @return string
	 */
	public static function current_tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return in_array( $tab, array( 'emails', 'migration', 'settings' ), true ) ? $tab : '';
	}

	/**
	 * 'view' on the details screen, '' otherwise.
	 *
	 * @return string
	 */
	public static function current_action() {
		return ( isset( $_GET['action'] ) && 'view' === $_GET['action'] ) ? 'view' : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * URL of a plugin page with query args (values are encoded here).
	 *
	 * @param array  $args Query args; empty values are dropped.
	 * @param string $page Page slug.
	 * @return string
	 */
	public static function url( array $args = array(), $page = self::SLUG ) {
		$query = array( 'page' => $page );
		foreach ( $args as $key => $value ) {
			if ( null === $value || false === $value || '' === $value || is_array( $value ) ) {
				continue;
			}
			$query[ $key ] = rawurlencode( (string) $value );
		}
		return add_query_arg( $query, admin_url( 'admin.php' ) );
	}

	/**
	 * URL of the Pending page.
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	public static function pending_url( array $args = array() ) {
		return self::url( $args, self::SLUG_PENDING );
	}

	/**
	 * URL of the list for a mode.
	 *
	 * @param string $mode all | pending.
	 * @param array  $args Query args.
	 * @return string
	 */
	public static function list_url( $mode, array $args = array() ) {
		return 'pending' === $mode ? self::pending_url( $args ) : self::url( $args );
	}

	/**
	 * Details URL of one application.
	 *
	 * @param int    $id   Application ID.
	 * @param string $from 'pending' to return to the Pending page.
	 * @return string
	 */
	public static function view_url( $id, $from = '' ) {
		return self::url(
			array(
				'action' => 'view',
				'id'     => (int) $id,
				'from'   => 'pending' === $from ? 'pending' : '',
			)
		);
	}

	/**
	 * List filters from a request array (unslashed), whitelisted.
	 *
	 * @param array  $src  Request values (for example wp_unslash( $_GET )).
	 * @param string $mode all | pending (pending forces status pending).
	 * @return array status, s, date_from, date_to, orderby, order (lower case asc|desc), flag ('' | any | one flag),
	 *               all strings.
	 */
	public static function sanitize_filters( array $src, $mode = 'all' ) {
		$out = array(
			'status'    => '',
			's'         => '',
			'date_from' => '',
			'date_to'   => '',
			'orderby'   => '',
			'order'     => '',
			'flag'      => '',
		);

		$status = isset( $src['status'] ) && is_scalar( $src['status'] ) ? sanitize_key( (string) $src['status'] ) : '';
		if ( array_key_exists( $status, self::status_labels() ) ) {
			$out['status'] = $status;
		}
		if ( 'pending' === $mode ) {
			$out['status'] = 'pending';
		}

		if ( isset( $src['s'] ) && is_scalar( $src['s'] ) ) {
			$out['s'] = self::cut( trim( sanitize_text_field( (string) $src['s'] ) ), 190 );
		}

		foreach ( array( 'date_from', 'date_to' ) as $key ) {
			$value = isset( $src[ $key ] ) && is_scalar( $src[ $key ] ) ? trim( (string) $src[ $key ] ) : '';
			if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
				$out[ $key ] = $value;
			}
		}
		if ( '' !== $out['date_from'] && '' !== $out['date_to'] && $out['date_from'] > $out['date_to'] ) {
			$swap             = $out['date_from'];
			$out['date_from'] = $out['date_to'];
			$out['date_to']   = $swap;
		}

		$orderby = isset( $src['orderby'] ) && is_scalar( $src['orderby'] ) ? sanitize_key( (string) $src['orderby'] ) : '';
		if ( in_array( $orderby, array( 'id', 'name', 'email', 'profession', 'business_name', 'submitted_at', 'status', 'updated_at' ), true ) ) {
			$out['orderby'] = $orderby;
		}
		$order = isset( $src['order'] ) && is_scalar( $src['order'] ) ? strtolower( (string) $src['order'] ) : '';
		if ( in_array( $order, array( 'asc', 'desc' ), true ) ) {
			$out['order'] = $order;
		}
		$flag = isset( $src['flag'] ) && is_scalar( $src['flag'] ) ? sanitize_key( (string) $src['flag'] ) : '';
		if ( in_array( $flag, array( 'any', 'role_removed', 'orphan', 'duplicate', 'incomplete', 'staff' ), true ) ) {
			$out['flag'] = $flag;
		}
		return $out;
	}

	/**
	 * Hidden nonce + referer fields without element IDs (several forms share one page).
	 *
	 * @param string $action Nonce action.
	 * @param string $name   Nonce field name.
	 * @return string
	 */
	public static function nonce_fields( $action, $name = '_wpnonce' ) {
		return '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( wp_create_nonce( $action ) ) . '" />'
			. '<input type="hidden" name="_wp_http_referer" value="' . esc_attr( self::current_uri() ) . '" />';
	}

	/**
	 * Current request URI without our one-time message argument.
	 *
	 * @return string
	 */
	public static function current_uri() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		return remove_query_arg( array( 'spm_msg' ), (string) $uri );
	}

	/**
	 * Status labels.
	 *
	 * @return array status => label.
	 */
	public static function status_labels() {
		return array(
			'pending'  => __( 'Pending', 'smartway-practitioner-manager' ),
			'approved' => __( 'Approved', 'smartway-practitioner-manager' ),
			'declined' => __( 'Declined', 'smartway-practitioner-manager' ),
		);
	}

	/**
	 * Label of a status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function status_label( $status ) {
		$labels = self::status_labels();
		$status = (string) $status;
		if ( isset( $labels[ $status ] ) ) {
			return $labels[ $status ];
		}
		return '' !== $status ? ucfirst( $status ) : __( 'Unknown', 'smartway-practitioner-manager' );
	}

	/**
	 * Status badge (colour plus the text label).
	 *
	 * @param string $status Status.
	 * @return string HTML.
	 */
	public static function status_badge( $status ) {
		$status = (string) $status;
		$class  = array_key_exists( $status, self::status_labels() ) ? $status : 'unknown';
		return '<span class="spm-badge spm-badge--' . esc_attr( $class ) . '">' . esc_html( self::status_label( $status ) ) . '</span>';
	}

	/**
	 * A UTC database date in the site's timezone and formats.
	 *
	 * @param string|null $utc       Y-m-d H:i:s (UTC).
	 * @param bool        $with_time Include the time.
	 * @return string '' when empty.
	 */
	public static function format_date( $utc, $with_time = true ) {
		$utc = (string) $utc;
		if ( '' === $utc || 0 === strpos( $utc, '0000-00-00' ) ) {
			return '';
		}
		$format = get_option( 'date_format', 'F j, Y' ) . ( $with_time ? ' ' . get_option( 'time_format', 'g:i a' ) : '' );
		return (string) get_date_from_gmt( $utc, $format );
	}

	/**
	 * "Registered" value of an application. Records imported for accounts without a registration date (legacy accounts
	 * copied with 0000-00-00) store SPM_Applications::UNKNOWN_DATE and read "Unknown".
	 *
	 * @param object $app Application row.
	 * @return string Plain text ('' when there is no date).
	 */
	public static function registered_label( $app ) {
		$date = isset( $app->submitted_at ) ? (string) $app->submitted_at : '';
		if ( SPM_Applications::is_unknown_date( $date ) ) {
			return __( 'Unknown (the account has no registration date)', 'smartway-practitioner-manager' );
		}
		return self::format_date( $date );
	}

	/**
	 * Label of an application source.
	 *
	 * @param string $source form | imported | manual | migration.
	 * @return string
	 */
	public static function source_label( $source ) {
		$labels = array(
			'form'      => __( 'Application form', 'smartway-practitioner-manager' ),
			'imported'  => __( 'Imported (had the practitioner role before this plugin)', 'smartway-practitioner-manager' ),
			'manual'    => __( 'Manual (practitioner role given in Users)', 'smartway-practitioner-manager' ),
			'migration' => __( 'Import of an earlier form submission', 'smartway-practitioner-manager' ),
		);
		$source = (string) $source;
		return isset( $labels[ $source ] ) ? $labels[ $source ] : ( '' !== $source ? $source : '—' );
	}

	/**
	 * Short label of a review flag.
	 *
	 * @param string $flag Flag.
	 * @return string
	 */
	public static function flag_label( $flag ) {
		$labels = array(
			'role_removed' => __( 'Role removed', 'smartway-practitioner-manager' ),
			'orphan'       => __( 'Account deleted', 'smartway-practitioner-manager' ),
			'duplicate'    => __( 'Duplicate', 'smartway-practitioner-manager' ),
			'incomplete'   => __( 'Incomplete', 'smartway-practitioner-manager' ),
			'staff'        => __( 'Staff email', 'smartway-practitioner-manager' ),
		);
		$flag = (string) $flag;
		return isset( $labels[ $flag ] ) ? $labels[ $flag ] : $flag;
	}

	/**
	 * What a review flag means and what to do.
	 *
	 * @param string $flag Flag.
	 * @return string
	 */
	public static function flag_help( $flag ) {
		$help = array(
			'role_removed' => __( 'This application was approved earlier, but the account no longer has the practitioner role. Approve it again or decline it.', 'smartway-practitioner-manager' ),
			'orphan'       => __( 'The account this application was approved for no longer exists.', 'smartway-practitioner-manager' ),
			'duplicate'    => __( 'This email already belongs to an account with the practitioner role. Check the account before you approve.', 'smartway-practitioner-manager' ),
			'incomplete'   => __( 'Some required details are missing from this application.', 'smartway-practitioner-manager' ),
			'staff'        => __( 'This email belongs to a staff account. Staff accounts can’t be approved as practitioners.', 'smartway-practitioner-manager' ),
		);
		$flag = (string) $flag;
		return isset( $help[ $flag ] ) ? $help[ $flag ] : __( 'This record needs a check before you decide.', 'smartway-practitioner-manager' );
	}

	/**
	 * Label of a notify_status value.
	 *
	 * @param string $status '' | sent | failed | not_sent.
	 * @return string
	 */
	public static function notify_status_label( $status ) {
		switch ( (string) $status ) {
			case 'sent':
				return __( 'Sent', 'smartway-practitioner-manager' );
			case 'failed':
				return __( 'Failed (the mailer did not accept it)', 'smartway-practitioner-manager' );
			case 'not_sent':
				return __( 'Not sent (mail blocked on this site or no mailer)', 'smartway-practitioner-manager' );
			default:
				return __( 'No email recorded yet', 'smartway-practitioner-manager' );
		}
	}

	/**
	 * Label of a notify_type value.
	 *
	 * @param string $type received | admin_new | approved | declined.
	 * @return string
	 */
	public static function notify_type_label( $type ) {
		$labels = array(
			'received'  => __( 'Application received', 'smartway-practitioner-manager' ),
			'admin_new' => __( 'New application (admin notice)', 'smartway-practitioner-manager' ),
			'approved'  => __( 'Approved', 'smartway-practitioner-manager' ),
			'declined'  => __( 'Declined', 'smartway-practitioner-manager' ),
		);
		$type = (string) $type;
		return isset( $labels[ $type ] ) ? $labels[ $type ] : $type;
	}

	/**
	 * Label of an audit event.
	 *
	 * @param string $event Event key.
	 * @return string
	 */
	public static function event_label( $event ) {
		$labels = array(
			'submitted'            => __( 'Application submitted', 'smartway-practitioner-manager' ),
			'imported'             => __( 'Imported', 'smartway-practitioner-manager' ),
			'approved'             => __( 'Approved', 'smartway-practitioner-manager' ),
			'declined'             => __( 'Declined', 'smartway-practitioner-manager' ),
			'reopened'             => __( 'Reopened', 'smartway-practitioner-manager' ),
			'revoked'              => __( 'Practitioner access revoked', 'smartway-practitioner-manager' ),
			'status_changed'       => __( 'Status changed', 'smartway-practitioner-manager' ),
			'note'                 => __( 'Internal note', 'smartway-practitioner-manager' ),
			'notification_sent'    => __( 'Email sent', 'smartway-practitioner-manager' ),
			'notification_failed'  => __( 'Email not sent', 'smartway-practitioner-manager' ),
			'role_changed_outside' => __( 'Role changed outside the manager', 'smartway-practitioner-manager' ),
			'linked_account'       => __( 'Account linked', 'smartway-practitioner-manager' ),
		);
		$event = (string) $event;
		return isset( $labels[ $event ] ) ? $labels[ $event ] : ucfirst( str_replace( '_', ' ', $event ) );
	}

	/**
	 * Display name of a user ID; "System" for 0/NULL.
	 *
	 * @param int|null $user_id User ID.
	 * @param string   $none    Label when there is no user.
	 * @return string
	 */
	public static function actor_name( $user_id, $none = '' ) {
		$user_id = (int) $user_id;
		if ( $user_id > 0 ) {
			$user = get_userdata( $user_id );
			if ( $user ) {
				return '' !== (string) $user->display_name ? (string) $user->display_name : (string) $user->user_login;
			}
			/* translators: %d: user ID */
			return sprintf( __( 'Deleted user #%d', 'smartway-practitioner-manager' ), $user_id );
		}
		return '' !== $none ? $none : __( 'System', 'smartway-practitioner-manager' );
	}

	/**
	 * Translated role names of a user.
	 *
	 * @param WP_User $user User.
	 * @return string[]
	 */
	public static function role_names( $user ) {
		$out = array();
		if ( ! $user instanceof WP_User ) {
			return $out;
		}
		$names = function_exists( 'wp_roles' ) ? wp_roles()->get_names() : array();
		foreach ( (array) $user->roles as $role ) {
			$out[] = isset( $names[ $role ] ) ? translate_user_role( $names[ $role ] ) : (string) $role;
		}
		return $out;
	}

	/**
	 * Whether "Send the decline email" starts checked (option spm_decline_email_default, default yes).
	 *
	 * @return bool
	 */
	public static function decline_email_default() {
		return self::opt_bool( 'spm_decline_email_default', true );
	}

	/**
	 * Reads a yes/no style option, whatever way it was stored.
	 *
	 * @param string $name    Option name.
	 * @param bool   $default Value when the option is missing or unreadable.
	 * @return bool
	 */
	public static function opt_bool( $name, $default ) {
		$value = get_option( $name, null );
		if ( null === $value ) {
			return (bool) $default;
		}
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return 0 != $value; // phpcs:ignore Universal.Operators.StrictComparisons
		}
		if ( ! is_string( $value ) ) {
			return (bool) $default;
		}
		$value = strtolower( trim( $value ) );
		if ( in_array( $value, array( 'yes', '1', 'true', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $value, array( 'no', '0', 'false', 'off', '' ), true ) ) {
			return false;
		}
		return (bool) $default;
	}

	/**
	 * Multibyte-safe cut.
	 *
	 * @param string $text Text.
	 * @param int    $max  Max characters.
	 * @return string
	 */
	public static function cut( $text, $max ) {
		$text = (string) $text;
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}

	/**
	 * Human label for a report or result key ("users_with_role" => "Users with role").
	 *
	 * @param string|int $key Key.
	 * @return string
	 */
	public static function humanize( $key ) {
		$labels = array(
			'practitioners'           => __( 'Users with the practitioner role', 'smartway-practitioner-manager' ),
			'practitioner_users'      => __( 'Users with the practitioner role', 'smartway-practitioner-manager' ),
			'users_with_role'         => __( 'Users with the practitioner role', 'smartway-practitioner-manager' ),
			'with_old_id'             => __( 'Imported from production (_dxm_old_id)', 'smartway-practitioner-manager' ),
			'without_old_id'          => __( 'Not imported from production', 'smartway-practitioner-manager' ),
			'with_application'        => __( 'Already have an application record', 'smartway-practitioner-manager' ),
			'without_application'     => __( 'Still need an application record', 'smartway-practitioner-manager' ),
			'submissions'             => __( 'Practitioner form submissions', 'smartway-practitioner-manager' ),
			'uncertain'               => __( 'Records that need a check', 'smartway-practitioner-manager' ),
			'role_removed'            => __( 'Approved earlier, role removed since', 'smartway-practitioner-manager' ),
			'orphan'                  => __( 'Approved account deleted (orphan)', 'smartway-practitioner-manager' ),
			'duplicate'               => __( 'Email already belongs to a practitioner', 'smartway-practitioner-manager' ),
			'staff'                   => __( 'Email belongs to a staff account', 'smartway-practitioner-manager' ),
			'incomplete'              => __( 'Incomplete', 'smartway-practitioner-manager' ),
			'done'                    => __( 'Finished', 'smartway-practitioner-manager' ),
			'last_run'                => __( 'Last run', 'smartway-practitioner-manager' ),
			'user_id'                 => __( 'User', 'smartway-practitioner-manager' ),
			'submission_id'           => __( 'Submission', 'smartway-practitioner-manager' ),
			'processed'               => __( 'Records checked', 'smartway-practitioner-manager' ),
			'inserted'                => __( 'Records created', 'smartway-practitioner-manager' ),
			'linked'                  => __( 'Linked to existing records', 'smartway-practitioner-manager' ),
			'skipped'                 => __( 'Already imported (skipped)', 'smartway-practitioner-manager' ),
			'failed'                  => __( 'Failed', 'smartway-practitioner-manager' ),
			'users'                   => __( 'Practitioner users', 'smartway-practitioner-manager' ),
			'errors'                  => __( 'Problems', 'smartway-practitioner-manager' ),
			'to_import'               => __( 'Records the import will create or link', 'smartway-practitioner-manager' ),
			'total'                   => __( 'Total', 'smartway-practitioner-manager' ),
			'pending'                 => __( 'Pending', 'smartway-practitioner-manager' ),
			'approved'                => __( 'Approved', 'smartway-practitioner-manager' ),
			'declined'                => __( 'Declined', 'smartway-practitioner-manager' ),
			'note'                    => __( 'Note', 'smartway-practitioner-manager' ),
			'name'                    => __( 'Name', 'smartway-practitioner-manager' ),
			'email'                   => __( 'Email', 'smartway-practitioner-manager' ),
			'flag'                    => __( 'Check', 'smartway-practitioner-manager' ),
			'imported'                => __( 'Imported', 'smartway-practitioner-manager' ),
		);
		$key = (string) $key;
		if ( isset( $labels[ $key ] ) ) {
			return $labels[ $key ];
		}
		return ucfirst( trim( str_replace( array( '_', '-' ), ' ', $key ) ) );
	}

	/**
	 * Renders any report value (as returned by SPM_Migration::report()) as escaped HTML:
	 * scalars as text, lists of records as a table, other arrays as a nested definition list.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Nesting depth.
	 * @return string HTML.
	 */
	public static function render_report_value( $value, $depth = 0 ) {
		if ( is_bool( $value ) ) {
			return esc_html( $value ? __( 'Yes', 'smartway-practitioner-manager' ) : __( 'No', 'smartway-practitioner-manager' ) );
		}
		if ( null === $value || '' === $value ) {
			return '—';
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return esc_html( number_format_i18n( $value ) );
		}
		if ( is_scalar( $value ) ) {
			return esc_html( (string) $value );
		}
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) || $depth > 3 ) {
			return '—';
		}
		if ( empty( $value ) ) {
			return esc_html__( 'None', 'smartway-practitioner-manager' );
		}

		// A list of records: table with the union of the first records' keys.
		$is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );
		$first   = reset( $value );
		if ( $is_list && ( is_array( $first ) || is_object( $first ) ) ) {
			$columns = array();
			foreach ( array_slice( $value, 0, 50 ) as $row ) {
				foreach ( array_keys( is_object( $row ) ? get_object_vars( $row ) : (array) $row ) as $col ) {
					$columns[ $col ] = true;
				}
			}
			$columns = array_keys( $columns );
			$html    = '<div class="spm-table-scroll"><table class="widefat striped spm-report-table"><thead><tr>';
			foreach ( $columns as $col ) {
				$html .= '<th scope="col">' . esc_html( self::humanize( $col ) ) . '</th>';
			}
			$html .= '</tr></thead><tbody>';
			foreach ( array_slice( $value, 0, 50 ) as $row ) {
				$row   = is_object( $row ) ? get_object_vars( $row ) : (array) $row;
				$html .= '<tr>';
				foreach ( $columns as $col ) {
					$cell  = isset( $row[ $col ] ) ? $row[ $col ] : '';
					$html .= '<td>' . self::render_report_cell( $col, $cell, $depth ) . '</td>';
				}
				$html .= '</tr>';
			}
			$html .= '</tbody></table></div>';
			if ( count( $value ) > 50 ) {
				/* translators: %d: number of rows not shown */
				$html .= '<p class="description">' . esc_html( sprintf( __( '%d more not shown.', 'smartway-practitioner-manager' ), count( $value ) - 50 ) ) . '</p>';
			}
			return $html;
		}
		if ( $is_list ) {
			$parts = array();
			foreach ( $value as $item ) {
				$parts[] = self::render_report_value( $item, $depth + 1 );
			}
			return implode( ', ', $parts );
		}

		$html = '<dl class="spm-dl spm-dl--report">';
		foreach ( $value as $key => $item ) {
			$html .= '<dt>' . esc_html( self::humanize( $key ) ) . '</dt><dd>' . self::render_report_value( $item, $depth + 1 ) . '</dd>';
		}
		return $html . '</dl>';
	}

	/**
	 * One table cell of a report record; user and submission IDs become links.
	 *
	 * @param string $column Column key.
	 * @param mixed  $value  Value.
	 * @param int    $depth  Depth.
	 * @return string HTML.
	 */
	protected static function render_report_cell( $column, $value, $depth ) {
		$id = is_numeric( $value ) ? (int) $value : 0;
		if ( $id > 0 && 'user_id' === $column && current_user_can( 'edit_user', $id ) ) {
			return '<a href="' . esc_url( get_edit_user_link( $id ) ) . '">' . esc_html( self::actor_name( $id ) ) . '</a>';
		}
		if ( $id > 0 && in_array( $column, array( 'submission_id', 'post_id' ), true ) && current_user_can( 'edit_post', $id ) ) {
			$link = get_edit_post_link( $id );
			if ( $link ) {
				return '<a href="' . esc_url( $link ) . '">#' . esc_html( (string) $id ) . '</a>';
			}
		}
		if ( $id > 0 && in_array( $column, array( 'application_id', 'app_id' ), true ) ) {
			return '<a href="' . esc_url( self::view_url( $id ) ) . '">' . esc_html( 'PR-' . str_pad( (string) $id, 5, '0', STR_PAD_LEFT ) ) . '</a>';
		}
		if ( 'flag' === $column && is_string( $value ) && '' !== $value ) {
			return esc_html( self::flag_label( $value ) );
		}
		if ( in_array( $column, array( 'status', 'state' ), true ) && is_string( $value ) && array_key_exists( $value, self::status_labels() ) ) {
			return self::status_badge( $value );
		}
		return self::render_report_value( $value, $depth + 1 );
	}
}
