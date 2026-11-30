<?php
/**
 * Access control: status of users, role sync hooks, front-end gates and the closed legacy approval path.
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The `practitioner` ROLE stays the only switch for wholesale prices, the portal, the $500 shipping rule and the
 * practitioner login redirect (design plugin and the role-based pricing plugin). This plugin enforces approval by
 * only ever giving the role through SPM_Approval::approve(), and records role changes made elsewhere.
 *
 * Public helpers are static (SPM_Access_Control::user_status( $id ) or smartway_pm()->access->user_status( $id )).
 */
class SPM_Access_Control {

	/**
	 * Request-level status cache: "generation:user_id" => status.
	 *
	 * @var array<string,string>
	 */
	private static $cache = array();

	/**
	 * Last direction recorded per user in this request (dedupes add_user_role + set_user_role for one change).
	 *
	 * @var array<int,string>
	 */
	private static $seen = array();

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		// Role changes made outside the plugin (Users screen, other plugins).
		add_action( 'add_user_role', array( $this, 'on_add_user_role' ), 10, 2 );
		add_action( 'remove_user_role', array( $this, 'on_remove_user_role' ), 10, 2 );
		add_action( 'set_user_role', array( $this, 'on_set_user_role' ), 10, 3 );

		// Close the design plugin's old approval path.
		add_action( 'add_meta_boxes_dxd_submission', array( $this, 'remove_design_approve_box' ), 20 );
		add_action( 'admin_post_dxd_approve', array( $this, 'intercept_design_approve' ), 1 );
		add_action( 'admin_notices', array( $this, 'render_admin_notice' ) );

		// Front end: practitioner-only pages.
		add_action( 'template_redirect', array( $this, 'gate_restricted_pages' ), 0 );

		/**
		 * Whether this class also adds the My Account status notice and the login redirect for pending/declined
		 * users. SPM_Frontend owns both; this is only a fallback when that file is missing.
		 *
		 * @param bool $enabled Default: true when SPM_Frontend is not loaded.
		 */
		if ( apply_filters( 'smartway_pm/core_front_fallbacks', ! class_exists( 'SPM_Frontend' ) ) ) {
			add_action( 'woocommerce_account_dashboard', array( $this, 'render_dashboard_notice' ), 1 );
			add_filter( 'woocommerce_login_redirect', array( $this, 'login_redirect' ), 20, 2 );
		}
	}

	/* ------------------------------------------------------------------ status helpers */

	/**
	 * Practitioner status of a user: 'approved' when the user has the practitioner role; otherwise the status of the
	 * latest application linked to the user or sent with the user's email ('pending' or 'declined'); else ''.
	 * An application marked approved whose user lacks the role gives '' (the role is the source of truth).
	 * Imported rows that still wait for a check (source migration with a review flag, e.g. "Role removed") are
	 * ignored until an admin decides, so a customer is not told "under review" about a record they never sent here.
	 * Rows sent with the same email but linked to a different account are ignored too.
	 *
	 * @param int $user_id User ID.
	 * @return string 'approved' | 'pending' | 'declined' | ''
	 */
	public static function user_status( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}
		$key = SPM_Applications::generation() . ':' . $user_id;
		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}
		$status = '';
		$user   = get_userdata( $user_id );
		if ( $user instanceof WP_User ) {
			if ( in_array( SPM_Roles::ROLE, (array) $user->roles, true ) ) {
				$status = 'approved';
			} else {
				// Linked rows only: anyone can sign up with someone else's email, so an email match alone shows nothing.
				$app = SPM_Applications::find_latest_for_user( $user_id, '', true );
				if ( $app && in_array( $app->status, array( 'pending', 'declined' ), true ) ) {
					$status = (string) $app->status;
				}
			}
		}

		/**
		 * Filters a user's practitioner status.
		 *
		 * @param string $status  'approved' | 'pending' | 'declined' | ''.
		 * @param int    $user_id User ID.
		 */
		$status = (string) apply_filters( 'smartway_pm/user_status', $status, $user_id );

		self::$cache[ $key ] = $status;
		return $status;
	}

	/**
	 * True when the user is an approved practitioner (has the role). With no argument: the current user; while a
	 * manager uses the design's "View shop as", the viewed role decides, like dxd_is_pro().
	 *
	 * @param int|WP_User|null $user User.
	 * @return bool
	 */
	public static function is_approved( $user = null ): bool {
		if ( null === $user ) {
			if ( ! empty( $GLOBALS['dxd_view_as'] ) ) {
				return SPM_Roles::ROLE === $GLOBALS['dxd_view_as'];
			}
			$user = get_current_user_id();
		}
		$id = $user instanceof WP_User ? (int) $user->ID : (int) $user;
		return $id > 0 && 'approved' === self::user_status( $id );
	}

	/**
	 * Customer-facing message for a status ('' for approved or none).
	 *
	 * @param string $status Status.
	 * @return string Plain text (escape when printing).
	 */
	public static function message( string $status ): string {
		if ( 'pending' === $status ) {
			return __( 'Your practitioner application is currently under review. We will notify you by email once our team has reviewed your application.', 'smartway-practitioner-manager' );
		}
		if ( 'declined' === $status ) {
			return __( 'Your practitioner application has not been approved. Please contact our team if you require further assistance.', 'smartway-practitioner-manager' );
		}
		return '';
	}

	/**
	 * Notice markup for a signed-in user with a pending or declined status ('' otherwise, for guests and while
	 * "View shop as" is active).
	 *
	 * @param int $user_id User ID (0 = current user).
	 * @return string
	 */
	public static function notice_html( int $user_id = 0 ): string {
		if ( ! empty( $GLOBALS['dxd_view_as'] ) ) {
			return '';
		}
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();
		if ( $user_id <= 0 ) {
			return '';
		}
		$status  = self::user_status( $user_id );
		$message = self::message( $status );
		if ( '' === $message ) {
			return '';
		}
		return '<div class="woocommerce-info spm-status-notice spm-status-' . esc_attr( $status ) . '" role="status">' . esc_html( $message ) . '</div>';
	}

	/**
	 * Slugs of practitioner-only pages (option spm_restricted_pages: array or comma/space separated string).
	 *
	 * @return string[]
	 */
	public static function restricted_pages(): array {
		$value = get_option( 'spm_restricted_pages', array( 'practitioner-welcome' ) );
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\s,]+/', $value );
		}
		return array_values( array_unique( array_filter( array_map( 'sanitize_title', (array) $value ) ) ) );
	}

	/* ------------------------------------------------------------------ front end */

	/**
	 * Pending or declined users who open a practitioner-only page go to My Account, where the status notice explains
	 * why. Guests, approved practitioners, staff and "View shop as" sessions are left alone, and so is the welcome
	 * page when it carries a key + login (the design plugin checks those itself).
	 *
	 * @return void
	 */
	public function gate_restricted_pages(): void {
		if ( is_admin() || ! is_user_logged_in() || ! empty( $GLOBALS['dxd_view_as'] ) || ! function_exists( 'wc_get_page_permalink' ) ) {
			return;
		}
		$slugs = self::restricted_pages();
		if ( empty( $slugs ) || ! is_page( $slugs ) ) {
			return;
		}
		if ( is_page( 'practitioner-welcome' ) && isset( $_GET['key'], $_GET['login'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, handled by the design plugin.
			return;
		}
		$status = self::user_status( get_current_user_id() );
		if ( 'pending' !== $status && 'declined' !== $status ) {
			return;
		}
		$account = (string) wc_get_page_permalink( 'myaccount' );
		if ( '' === $account || is_page( (int) wc_get_page_id( 'myaccount' ) ) ) {
			return;
		}
		wp_safe_redirect( $account );
		exit;
	}

	/**
	 * Fallback My Account dashboard notice (only when SPM_Frontend is missing).
	 *
	 * @return void
	 */
	public function render_dashboard_notice(): void {
		echo self::notice_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in notice_html().
	}

	/**
	 * Fallback login redirect (only when SPM_Frontend is missing): pending/declined users who sign in on My Account
	 * land on My Account even with a full cart. Checkout sign-ins and explicit redirects are kept, and approved
	 * practitioners are left to the design plugin.
	 *
	 * @param string       $redirect Redirect URL.
	 * @param WP_User|null $user     User.
	 * @return string
	 */
	public function login_redirect( $redirect, $user ) {
		if ( ! $user instanceof WP_User || ! function_exists( 'wc_get_page_permalink' ) ) {
			return $redirect;
		}
		$status = self::user_status( (int) $user->ID );
		if ( 'pending' !== $status && 'declined' !== $status ) {
			return $redirect;
		}
		$account   = (string) wc_get_page_permalink( 'myaccount' );
		$requested = '';
		if ( ! empty( $_POST['redirect'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the login nonce.
			$requested = esc_url_raw( wp_unslash( $_POST['redirect'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		} elseif ( function_exists( 'wc_get_raw_referer' ) ) {
			$requested = (string) wc_get_raw_referer();
		}
		if ( '' === $requested || self::same_path( $requested, $account ) ) {
			return $account;
		}
		return $redirect;
	}

	/**
	 * True when two URLs have the same path.
	 *
	 * @param string $a URL.
	 * @param string $b URL.
	 * @return bool
	 */
	private static function same_path( string $a, string $b ): bool {
		return untrailingslashit( (string) wp_parse_url( $a, PHP_URL_PATH ) ) === untrailingslashit( (string) wp_parse_url( $b, PHP_URL_PATH ) );
	}

	/* ------------------------------------------------------------------ role sync */

	/**
	 * `add_user_role` hook.
	 *
	 * @param int    $user_id User ID.
	 * @param string $role    Role added.
	 * @return void
	 */
	public function on_add_user_role( $user_id, $role ): void {
		if ( SPM_Roles::ROLE === $role ) {
			$this->role_changed( (int) $user_id, true );
		}
	}

	/**
	 * `remove_user_role` hook.
	 *
	 * @param int    $user_id User ID.
	 * @param string $role    Role removed.
	 * @return void
	 */
	public function on_remove_user_role( $user_id, $role ): void {
		if ( SPM_Roles::ROLE === $role ) {
			$this->role_changed( (int) $user_id, false );
		}
	}

	/**
	 * `set_user_role` hook (WP_User::set_role replaces every role).
	 *
	 * @param int      $user_id   User ID.
	 * @param string   $role      New role.
	 * @param string[] $old_roles Previous roles.
	 * @return void
	 */
	public function on_set_user_role( $user_id, $role, $old_roles = array() ): void {
		$had = in_array( SPM_Roles::ROLE, (array) $old_roles, true );
		$has = SPM_Roles::ROLE === $role;
		if ( $has && ! $had ) {
			$this->role_changed( (int) $user_id, true );
		} elseif ( $had && ! $has ) {
			$this->role_changed( (int) $user_id, false );
		}
	}

	/**
	 * Records a practitioner role change made outside SPM_Approval (history only; never reverts it).
	 *
	 * @param int  $user_id User ID.
	 * @param bool $added   True = role added, false = removed.
	 * @return void
	 */
	private function role_changed( int $user_id, bool $added ): void {
		self::$cache = array();
		if ( $user_id <= 0 || ( class_exists( 'SPM_Approval' ) && SPM_Approval::$busy ) || self::is_importer_request() ) {
			return;
		}
		$direction = $added ? 'added' : 'removed';
		if ( isset( self::$seen[ $user_id ] ) && self::$seen[ $user_id ] === $direction ) {
			return;
		}
		self::$seen[ $user_id ] = $direction;
		try {
			if ( $added ) {
				self::record_role_added( $user_id );
			} else {
				self::record_role_removed( $user_id );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Smartway Practitioner Manager: role sync failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}

	/**
	 * True during the production importer's REST requests (/wp-json/dxm/...), which set roles before writing
	 * _dxm_old_id; the migration report/import classifies those users instead.
	 *
	 * @return bool
	 */
	private static function is_importer_request(): bool {
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only compared.
		$prefix = function_exists( 'rest_get_url_prefix' ) ? '/' . trim( rest_get_url_prefix(), '/' ) . '/dxm/' : '/wp-json/dxm/';
		$skip   = false !== strpos( $uri, $prefix ) || false !== strpos( $uri, '/wp-json/dxm/' );
		if ( ! $skip && isset( $_GET['rest_route'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only compared.
			$skip = 0 === strpos( ltrim( (string) wp_unslash( $_GET['rest_route'] ), '/' ), 'dxm/' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput
		}

		/**
		 * Whether role changes in this request are skipped by the sync hooks.
		 *
		 * @param bool $skip True during the importer's requests.
		 */
		return (bool) apply_filters( 'smartway_pm/skip_role_sync', $skip );
	}

	/**
	 * Role added outside: upsert an approved application for that user.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	private static function record_role_added( int $user_id ): void {
		$user = SPM_Roles::load( $user_id );
		if ( ! $user ) {
			return;
		}
		$actor = get_current_user_id();
		/* translators: %s: name of the person who changed the role, or "the system". */
		$message = sprintf( __( 'Practitioner role added in Users by %s.', 'smartway-practitioner-manager' ), SPM_Audit_Log::actor_name( $actor ) );
		$now     = SPM_Applications::now();
		$staff   = SPM_Roles::is_staff( $user );
		// Only retail-level roles are saved for a later revoke (a staff role is never given back by the plugin).
		$others = SPM_Roles::retail_roles( SPM_Roles::roles_of( $user ) );
		$app    = SPM_Applications::find_latest_for_user( $user_id, (string) $user->user_email );

		if ( $app && 'approved' === $app->status ) {
			if ( ! $app->user_id ) {
				SPM_Applications::update( (int) $app->id, array( 'user_id' => $user_id ) );
			}
			SPM_Audit_Log::add( (int) $app->id, 'role_changed_outside', $message, $actor, false );
			return;
		}
		if ( $app ) {
			// The role decides: the row becomes approved and an earlier review flag no longer applies.
			$data = array(
				'user_id'     => $user_id,
				'reviewed_by' => $actor > 0 ? $actor : null,
				'reviewed_at' => $now,
				'flag'        => $staff ? 'staff' : '',
			);
			if ( empty( $app->prev_roles ) ) {
				$data['prev_roles'] = SPM_Roles::encode( $others );
			}
			if ( SPM_Applications::transition( (int) $app->id, (string) $app->status, 'approved', $data ) ) {
				/* translators: %s: previous status label. */
				$message .= ' ' . sprintf( __( 'Status changed from %s to Approved.', 'smartway-practitioner-manager' ), SPM_Applications::status_label( (string) $app->status ) );
				if ( ! empty( $app->flag ) && $data['flag'] !== $app->flag ) {
					$message .= ' ' . __( 'The review flag was cleared.', 'smartway-practitioner-manager' );
				}
				SPM_Audit_Log::add( (int) $app->id, 'role_changed_outside', $message, $actor, false );
				return;
			}
		}

		$address = (string) get_user_meta( $user_id, 'dxd_practice_address', true );
		$id      = SPM_Applications::insert(
			array(
				'user_id'          => $user_id,
				'email'            => (string) $user->user_email,
				'first_name'       => (string) $user->first_name,
				'last_name'        => (string) $user->last_name,
				'phone'            => (string) get_user_meta( $user_id, 'billing_phone', true ),
				'business_name'    => (string) get_user_meta( $user_id, 'billing_company', true ),
				'business_address' => '' !== $address ? $address : (string) get_user_meta( $user_id, 'billing_address_1', true ),
				'status'           => 'approved',
				'source'           => 'manual',
				'flag'             => $staff ? 'staff' : '',
				'reviewed_by'      => $actor > 0 ? $actor : null,
				'reviewed_at'      => $now,
				'prev_roles'       => SPM_Roles::encode( $others ),
			)
		);
		if ( ! is_wp_error( $id ) ) {
			SPM_Audit_Log::add( (int) $id, 'role_changed_outside', $message, $actor, false );
		}
	}

	/**
	 * Role removed outside: the user's approved applications become declined.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	private static function record_role_removed( int $user_id ): void {
		$user  = SPM_Roles::load( $user_id );
		$actor = get_current_user_id();
		/* translators: %s: name of the person who changed the role, or "the system". */
		$message = sprintf( __( 'Practitioner role removed in Users by %s. Status changed to Declined.', 'smartway-practitioner-manager' ), SPM_Audit_Log::actor_name( $actor ) );
		foreach ( SPM_Applications::ids_for_user( $user_id, 'approved', $user ? (string) $user->user_email : '' ) as $id ) {
			if ( SPM_Applications::transition(
				$id,
				'approved',
				'declined',
				array(
					'reviewed_by' => $actor > 0 ? $actor : null,
					'reviewed_at' => SPM_Applications::now(),
				)
			) ) {
				SPM_Audit_Log::add( $id, 'role_changed_outside', $message, $actor, false );
			}
		}
		if ( $user && class_exists( 'SPM_Approval' ) ) {
			SPM_Approval::close_import_leftovers( $user_id, 0, __( 'the role removal in Users', 'smartway-practitioner-manager' ), (int) $actor );
		}
	}

	/* ------------------------------------------------------------------ legacy approval path */

	/**
	 * Removes the design plugin's "Practitioner account" box (registered at priority 10).
	 *
	 * @return void
	 */
	public function remove_design_approve_box(): void {
		remove_meta_box( 'dxd_approve', 'dxd_submission', 'side' );
	}

	/**
	 * Runs before the design plugin's admin_post_dxd_approve handler: same nonce, our capability, our approval
	 * (with history), then a redirect to the details page. The design handler never runs.
	 *
	 * @return void
	 */
	public function intercept_design_approve(): void {
		$submission_id = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
		check_admin_referer( 'dxd_approve_' . $submission_id );
		if ( ! current_user_can( SPM_Roles::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to approve practitioner applications.', 'smartway-practitioner-manager' ), esc_html__( 'Not allowed', 'smartway-practitioner-manager' ), array( 'response' => 403 ) );
		}

		$app    = SPM_Applications::find_by_submission( $submission_id );
		$app_id = $app ? (int) $app->id : 0;
		if ( ! $app_id && class_exists( 'SPM_Migration' ) ) {
			$created = SPM_Migration::import_submission( $submission_id );
			if ( is_wp_error( $created ) ) {
				wp_die( esc_html( $created->get_error_message() ), esc_html__( 'Practitioner application', 'smartway-practitioner-manager' ), array( 'response' => 400, 'back_link' => true ) );
			}
			$app_id = (int) $created;
		}
		if ( ! $app_id ) {
			wp_die( esc_html__( 'This submission is not a practitioner application.', 'smartway-practitioner-manager' ), esc_html__( 'Practitioner application', 'smartway-practitioner-manager' ), array( 'response' => 400, 'back_link' => true ) );
		}

		$args = array(
			'page'   => 'spm-practitioners',
			'action' => 'view',
			'id'     => $app_id,
		);
		// The admin screens print one notice per ?spm_msg= code from SPM_Admin_Actions::flash(); use it when loaded.
		$flash = class_exists( 'SPM_Admin_Actions' ) && is_callable( array( 'SPM_Admin_Actions', 'flash' ) );

		// A record with a review flag (role removed, duplicate, ...) is never approved by the one-click legacy link:
		// the admin sees the details and the flag first.
		$row = SPM_Applications::get( $app_id );
		if ( $row && 'pending' === $row->status && '' !== (string) $row->flag ) {
			$text = __( 'This record needs a check before you decide, so it was not approved. Review it here, then approve or decline it.', 'smartway-practitioner-manager' );
			if ( $flash ) {
				SPM_Admin_Actions::flash( 'error', 'warning', $text );
				$args['spm_msg'] = 'error';
			} else {
				self::store_notice( 'warning', $text );
			}
			wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
			exit;
		}

		$result = SPM_Approval::approve( $app_id );
		if ( is_wp_error( $result ) ) {
			$code = 'spm_already' === $result->get_error_code() ? 'already' : 'error';
			if ( $flash ) {
				SPM_Admin_Actions::flash( $code, 'error', $result->get_error_message() );
				$args['spm_msg'] = $code;
			} else {
				self::store_notice( 'error', $result->get_error_message() );
			}
		} else {
			$mail = ! empty( $result['mail'] );
			$link = ! empty( $result['show_link'] ) ? (string) $result['link'] : '';
			if ( '' !== $link && untrailingslashit( $link ) === untrailingslashit( SPM_Approval::account_url() ) ) {
				$link = ''; // My Account address, not a set-password link: nothing to show.
			}
			$text = $mail
				? __( 'Application approved. The approval email was sent.', 'smartway-practitioner-manager' )
				: __( 'Application approved. The approval email was not sent (mail is blocked on this site or the mailer failed).', 'smartway-practitioner-manager' );
			$args['spm_msg'] = 'approved';
			if ( $flash ) {
				SPM_Admin_Actions::flash( 'approved', $mail ? 'success' : 'warning', $text, array( 'link' => $link ) );
			} elseif ( '' !== $link || ! $mail ) {
				self::store_notice( 'warning', $text, $link );
			}
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Keeps a one-time notice for the current admin (used by the legacy path, whose redirect cannot carry details).
	 *
	 * @param string $type error | warning | success.
	 * @param string $text Message.
	 * @param string $link Optional link to show in a read-only field (dev sites only).
	 * @return void
	 */
	private static function store_notice( string $type, string $text, string $link = '' ): void {
		set_transient(
			'spm_core_notice_' . get_current_user_id(),
			array(
				'type' => $type,
				'text' => $text,
				'link' => $link,
			),
			5 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * Prints the stored one-time notice on the plugin's admin pages.
	 *
	 * @return void
	 */
	public function render_admin_notice(): void {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( 0 !== strpos( $page, 'spm-' ) || ! current_user_can( SPM_Roles::CAP ) ) {
			return;
		}
		$key    = 'spm_core_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || empty( $notice['text'] ) ) {
			return;
		}
		delete_transient( $key );
		$type = in_array( $notice['type'], array( 'error', 'warning', 'success' ), true ) ? $notice['type'] : 'info';
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $notice['text'] ) . '</p>';
		if ( ! empty( $notice['link'] ) ) {
			echo '<p><input type="text" readonly class="large-text code" value="' . esc_attr( $notice['link'] ) . '" aria-label="' . esc_attr__( 'Set-password link', 'smartway-practitioner-manager' ) . '"></p>';
		}
		echo '</div>';
	}
}
