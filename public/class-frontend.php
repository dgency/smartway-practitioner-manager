<?php
/**
 * Front end for signed-in applicants: the status card on the WooCommerce My Account dashboard and the
 * login redirect for pending/declined applicants.
 *
 * The practitioner ROLE stays the only switch for wholesale prices, the portal and the practitioner login
 * redirect (design plugin + role-based pricing). Nothing here blocks sign-in. The template_redirect gate for
 * practitioner-only pages and the role sync hooks live in SPM_Access_Control (CORE).
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * My Account status card, login redirect, body class.
 */
class SPM_Frontend {

	/**
	 * Whether init() already ran.
	 *
	 * @var bool
	 */
	private static $did_init = false;

	/**
	 * Whether the My Account card was printed on this request.
	 *
	 * @var bool
	 */
	private static $card_done = false;

	/**
	 * The login redirect target before other filters changed it.
	 *
	 * @var string|null
	 */
	private static $login_target = null;

	/**
	 * Status of the current user, cached for the request (null = not computed).
	 *
	 * @var string|null
	 */
	private static $status = null;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		if ( self::$did_init ) {
			return;
		}
		self::$did_init = true;

		// The design's dashboard template prints its whole layout before woocommerce_account_dashboard, so the card
		// goes on woocommerce_account_content just before WooCommerce's notices (priority 5) and the dashboard (10);
		// woocommerce_account_dashboard is the fallback for themes that skip woocommerce_account_content.
		add_action( 'woocommerce_account_content', array( __CLASS__, 'account_card' ), 4 );
		add_action( 'woocommerce_account_dashboard', array( __CLASS__, 'account_card' ), 1 );

		add_filter( 'woocommerce_login_redirect', array( __CLASS__, 'remember_login_target' ), 1, 2 );
		add_filter( 'woocommerce_login_redirect', array( __CLASS__, 'login_redirect' ), 20, 2 );

		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 31 );
	}

	/**
	 * The customer-facing message for a status.
	 *
	 * @param string $status pending | approved | declined.
	 * @return string
	 */
	public static function status_message( string $status ) {
		switch ( $status ) {
			case 'pending':
				return __( 'Your practitioner application is currently under review. We will notify you by email once our team has reviewed your application.', 'smartway-practitioner-manager' );
			case 'declined':
				return __( 'Your practitioner application has not been approved. Please contact our team if you require further assistance.', 'smartway-practitioner-manager' );
			case 'approved':
				return __( 'Your practitioner account is active. Your wholesale prices are applied across the shop when you are signed in.', 'smartway-practitioner-manager' );
		}
		return '';
	}

	/**
	 * Status of the signed-in user ('' for guests, while a manager uses the design's "View shop as", or with no application).
	 *
	 * @return string approved | pending | declined | ''.
	 */
	public static function current_status() {
		if ( ! is_user_logged_in() || self::viewing_as() ) {
			return '';
		}
		if ( null === self::$status ) {
			self::$status = self::status_for( get_current_user_id() );
		}
		return self::$status;
	}

	/**
	 * Status of any user: smartway_pm_user_status() or SPM_Access_Control::user_status() (CORE), with a small fallback.
	 *
	 * @param int $user_id User ID.
	 * @return string approved | pending | declined | ''.
	 */
	public static function status_for( int $user_id ) {
		if ( $user_id <= 0 ) {
			return '';
		}
		$status = null;
		if ( function_exists( 'smartway_pm_user_status' ) ) {
			$status = (string) smartway_pm_user_status( $user_id );
		} elseif ( class_exists( 'SPM_Access_Control' ) && is_callable( array( 'SPM_Access_Control', 'user_status' ) ) ) {
			$status = (string) SPM_Access_Control::user_status( $user_id );
		}
		if ( null !== $status ) {
			return in_array( $status, array( 'approved', 'pending', 'declined' ), true ) ? $status : '';
		}
		$user = get_userdata( $user_id );
		if ( $user && in_array( 'practitioner', (array) $user->roles, true ) ) {
			return 'approved';
		}
		$app = self::application_for_user( $user_id );
		return is_object( $app ) && isset( $app->status ) && in_array( $app->status, array( 'pending', 'approved', 'declined' ), true ) ? (string) $app->status : '';
	}

	/**
	 * The user's latest application, linked by user ID only: anyone can sign up with someone else's email, so an email
	 * match alone shows nothing. Imported rows that still wait for an admin check are ignored too (same rule as
	 * SPM_Access_Control::user_status(), so the box shows the row the status came from).
	 *
	 * @param int $user_id User ID.
	 * @return object|null
	 */
	public static function application_for_user( int $user_id ) {
		if ( $user_id <= 0 || ! class_exists( 'SPM_Applications' ) ) {
			return null;
		}
		if ( is_callable( array( 'SPM_Applications', 'find_latest_for_user' ) ) ) {
			$app = SPM_Applications::find_latest_for_user( $user_id, '', true );
			return is_object( $app ) ? $app : null;
		}
		$app = SPM_Applications::find_latest_by_user( $user_id );
		if ( ! is_object( $app ) ) {
			return null;
		}
		if ( ! empty( $app->user_id ) && (int) $app->user_id !== $user_id ) {
			return null;
		}
		return $app;
	}

	/**
	 * The status card on the My Account dashboard, for pending and declined applicants. Printed once.
	 *
	 * @return void
	 */
	public static function account_card() {
		if ( self::$card_done || ! is_user_logged_in() || self::viewing_as() ) {
			return;
		}
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url() ) {
			return; // Dashboard only.
		}
		$status = self::current_status();
		if ( ! in_array( $status, array( 'pending', 'declined' ), true ) || ! class_exists( 'SPM_Shortcodes' ) ) {
			return;
		}
		self::$card_done = true;
		self::drop_duplicate_notice( $status );
		echo SPM_Shortcodes::render_status_box( $status, null, 'account' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the template.
	}

	/**
	 * Keeps the login redirect target as WooCommerce first set it (before the design plugin's filter).
	 *
	 * @param string       $redirect Target.
	 * @param WP_User|null $user     User.
	 * @return string
	 */
	public static function remember_login_target( $redirect, $user = null ) {
		unset( $user );
		self::$login_target = (string) $redirect;
		return $redirect;
	}

	/**
	 * Pending and declined applicants who sign in on the account form land on My Account, where the card
	 * explains their status. An explicit destination (checkout, a product…) is kept, and approved
	 * practitioners are left to the design plugin's own redirect.
	 *
	 * @param string       $redirect Target after the design plugin's filter.
	 * @param WP_User|null $user     User who signed in.
	 * @return string
	 */
	public static function login_redirect( $redirect, $user = null ) {
		if ( ! $user instanceof WP_User || ! function_exists( 'wc_get_page_permalink' ) ) {
			return $redirect;
		}
		$account = (string) wc_get_page_permalink( 'myaccount' );
		$target  = null !== self::$login_target ? self::$login_target : (string) $redirect;
		if ( '' === $account || self::without_query( $target ) !== self::without_query( $account ) ) {
			return $redirect;
		}
		$fresh = get_userdata( (int) $user->ID );
		if ( ! $fresh || in_array( 'practitioner', (array) $fresh->roles, true ) ) {
			return $redirect;
		}
		$status = self::status_for( (int) $fresh->ID );
		return in_array( $status, array( 'pending', 'declined' ), true ) ? $account : $redirect;
	}

	/**
	 * Body classes spm-app-pending / spm-app-declined on My Account pages (public.css hides the design's
	 * "Are you a practitioner? Apply" card for pending applicants).
	 *
	 * @param array $classes Classes.
	 * @return array
	 */
	public static function body_class( $classes ) {
		$classes = (array) $classes;
		if ( ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
			return $classes;
		}
		$status = self::current_status();
		if ( in_array( $status, array( 'pending', 'declined' ), true ) ) {
			$classes[] = 'spm-app-' . $status;
		}
		return $classes;
	}

	/**
	 * public.css on My Account for pending and declined applicants.
	 *
	 * @return void
	 */
	public static function enqueue() {
		if ( ! function_exists( 'is_account_page' ) || ! is_account_page() || ! class_exists( 'SPM_Shortcodes' ) ) {
			return;
		}
		if ( in_array( self::current_status(), array( 'pending', 'declined' ), true ) ) {
			SPM_Shortcodes::enqueue_style();
		}
	}

	/* ---------------------------------------------------------------------
	 * Internals
	 * ------------------------------------------------------------------- */

	/**
	 * True while a manager previews the shop as another role (design plugin "View shop as").
	 *
	 * @return bool
	 */
	private static function viewing_as() {
		return ! empty( $GLOBALS['dxd_view_as'] );
	}

	/**
	 * Removes a WooCommerce notice that repeats the card's message (for example one added by a redirect
	 * from a practitioner-only page), so the message shows once.
	 *
	 * @param string $status pending | declined.
	 * @return void
	 */
	private static function drop_duplicate_notice( string $status ) {
		if ( ! function_exists( 'wc_get_notices' ) || ! function_exists( 'wc_set_notices' ) || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$message = self::status_message( $status );
		$notices = wc_get_notices();
		$changed = false;
		foreach ( (array) $notices as $type => $list ) {
			foreach ( (array) $list as $key => $notice ) {
				$text = is_array( $notice ) && isset( $notice['notice'] ) ? (string) $notice['notice'] : ( is_string( $notice ) ? $notice : '' );
				if ( '' !== $text && trim( wp_strip_all_tags( $text ) ) === $message ) {
					unset( $notices[ $type ][ $key ] );
					$changed = true;
				}
			}
			if ( empty( $notices[ $type ] ) ) {
				unset( $notices[ $type ] );
			}
		}
		if ( $changed ) {
			wc_set_notices( $notices );
		}
	}

	/**
	 * A URL without query string or trailing slash, for comparisons.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function without_query( string $url ) {
		$parts = explode( '?', $url, 2 );
		return untrailingslashit( $parts[0] );
	}
}
