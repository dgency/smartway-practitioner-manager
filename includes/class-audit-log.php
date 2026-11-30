<?php
/**
 * Append-only history of each application ({prefix}spm_events).
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Static events API. Messages are short plain text (tags are stripped); rows are never edited or deleted
 * by the plugin (only uninstall with the Danger-zone option removes the table).
 */
class SPM_Audit_Log {

	/** Known event names. Other sanitized keys are accepted too. */
	const EVENTS = array(
		'submitted',
		'imported',
		'approved',
		'declined',
		'reopened',
		'revoked',
		'status_changed',
		'note',
		'notification_sent',
		'notification_failed',
		'role_changed_outside',
		'linked_account',
	);

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table(): string {
		return SPM_Database::events_table();
	}

	/**
	 * Records one event.
	 *
	 * @param int      $app_id   Application ID.
	 * @param string   $event    Event key (see EVENTS).
	 * @param string   $message  Short plain-text message.
	 * @param int|null $actor    User ID; null = the current user; 0 = system or applicant.
	 * @param bool     $internal True = shown to admins only (all events are admin-only today; the flag marks notes).
	 * @return void
	 */
	public static function add( int $app_id, string $event, string $message = '', ?int $actor = null, bool $internal = true ): void {
		global $wpdb;
		if ( $app_id <= 0 ) {
			return;
		}
		$event = substr( sanitize_key( $event ), 0, 40 );
		if ( '' === $event ) {
			return;
		}
		if ( null === $actor ) {
			$actor = get_current_user_id();
		}
		$message = sanitize_textarea_field( wp_strip_all_tags( $message ) );
		$message = function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 2000 ) : substr( $message, 0, 2000 );

		$wpdb->insert(
			self::table(),
			array(
				'application_id' => $app_id,
				'event'          => $event,
				'actor_id'       => $actor > 0 ? $actor : null,
				'message'        => $message,
				'is_internal'    => $internal ? 1 : 0,
				'created_at'     => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%d', '%s', '%d', '%s' )
		);

		/**
		 * Fires after an event was recorded.
		 *
		 * @param int    $app_id  Application ID.
		 * @param string $event   Event key.
		 * @param string $message Message.
		 * @param int    $actor   Actor user ID (0 = system).
		 */
		do_action( 'smartway_pm/event_logged', $app_id, $event, $message, (int) $actor );
	}

	/**
	 * History of one application, oldest first.
	 *
	 * @param int $app_id Application ID.
	 * @return object[] Rows with id, application_id, event, actor_id (int, 0 = system), message, is_internal (int), created_at (UTC).
	 */
	public static function for_application( int $app_id ): array {
		global $wpdb;
		if ( $app_id <= 0 ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE application_id = %d ORDER BY created_at ASC, id ASC', $app_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$row->id             = (int) $row->id;
			$row->application_id = (int) $row->application_id;
			$row->actor_id       = (int) $row->actor_id;
			$row->is_internal    = (int) $row->is_internal;
			$out[]               = $row;
		}
		return $out;
	}

	/**
	 * Human label of an event key.
	 *
	 * @param string $event Event key.
	 * @return string
	 */
	public static function label( string $event ): string {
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
			'role_changed_outside' => __( 'Role changed outside the plugin', 'smartway-practitioner-manager' ),
			'linked_account'       => __( 'Linked to an account', 'smartway-practitioner-manager' ),
		);
		return isset( $labels[ $event ] ) ? $labels[ $event ] : ucfirst( str_replace( '_', ' ', $event ) );
	}

	/**
	 * Display name of an actor for event messages ("the system" for 0).
	 *
	 * @param int $actor User ID.
	 * @return string
	 */
	public static function actor_name( int $actor ): string {
		if ( $actor > 0 ) {
			$user = get_userdata( $actor );
			if ( $user ) {
				return '' !== (string) $user->display_name ? (string) $user->display_name : (string) $user->user_login;
			}
			/* translators: %d: user ID. */
			return sprintf( __( 'user #%d', 'smartway-practitioner-manager' ), $actor );
		}
		return __( 'the system', 'smartway-practitioner-manager' );
	}
}
