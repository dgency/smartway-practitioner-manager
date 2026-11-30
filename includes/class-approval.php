<?php
/**
 * Approval service: the single path for every decision (approve, decline, revoke, reopen, resend, notes).
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every public method is static, so it can be called as SPM_Approval::approve( $id ) or
 * smartway_pm()->approval->approve( $id ).
 *
 * Permission: without $actor, the current user needs `manage_smartway_practitioners`. Code that acts for the
 * system passes an explicit $actor (a user ID, or 0 for "system"); the capability check is then skipped.
 *
 * Concurrency: every status change goes through SPM_Applications::transition(), so a second click or a second
 * admin gets WP_Error( 'spm_already', 'This application was already processed.' ).
 */
class SPM_Approval {

	/**
	 * True while this service changes roles, so the sync hooks (SPM_Access_Control) ignore those changes.
	 *
	 * @var bool
	 */
	public static $busy = false;

	/**
	 * Service hook-up (the service is called by the admin actions; it hooks nothing itself).
	 *
	 * @return void
	 */
	public function init(): void {}

	/* ------------------------------------------------------------------ approve */

	/**
	 * Approves a pending application (declined ones must be reopened first).
	 *
	 * An application that is not linked to an account is only attached to the account that now owns its email when
	 * $confirm_link is true (the admin ticked "Link to this account" on the details page): that account got the email
	 * after the application was sent (a guest with an existing account cannot apply), so it may not be the applicant's.
	 *
	 * @param int      $id           Application ID.
	 * @param int|null $actor        Explicit actor for system calls (skips the capability check).
	 * @param bool     $confirm_link The admin confirmed linking an unlinked application to the account with its email.
	 * @return array|WP_Error array( 'user_id' => int, 'created' => bool, 'mail' => bool, 'link' => string,
	 *                        'show_link' => bool ) where show_link is true only when the mail was not sent on a dev host.
	 */
	public static function approve( int $id, $actor = null, bool $confirm_link = false ) {
		$actor = self::actor( $actor );
		if ( is_wp_error( $actor ) ) {
			return $actor;
		}
		$app = SPM_Applications::get( $id );
		if ( ! $app ) {
			return self::not_found();
		}
		if ( 'approved' === $app->status ) {
			return self::already();
		}
		if ( 'pending' !== $app->status ) {
			return new WP_Error( 'spm_status', __( 'This application was declined. Reopen it first, then approve it.', 'smartway-practitioner-manager' ), array( 'status' => 409 ) );
		}
		if ( ! SPM_Roles::role_exists() ) {
			return new WP_Error( 'spm_no_role', __( 'The practitioner role does not exist on this site, so nothing was changed.', 'smartway-practitioner-manager' ), array( 'status' => 500 ) );
		}
		$email = sanitize_email( (string) $app->email );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'spm_invalid_email', __( 'This application has no valid email address, so no account can be created.', 'smartway-practitioner-manager' ), array( 'status' => 422 ) );
		}

		// 1. Find the account: the linked user, else the account that owns the email.
		$linked   = $app->user_id ? SPM_Roles::load( $app->user_id ) : null;
		$by_email = get_user_by( 'email', $email );
		$by_email = $by_email instanceof WP_User ? SPM_Roles::load( $by_email ) : null;
		if ( $linked && $by_email && (int) $linked->ID !== (int) $by_email->ID ) {
			return new WP_Error( 'spm_mismatch', __( 'The email on this application belongs to a different account than the one linked to it, so nothing was changed.', 'smartway-practitioner-manager' ), array( 'status' => 409 ) );
		}
		$user = $linked ? $linked : $by_email;
		if ( $user && SPM_Roles::is_staff( $user ) ) {
			return new WP_Error( 'spm_staff', __( 'This email belongs to a staff account, so nothing was changed.', 'smartway-practitioner-manager' ), array( 'status' => 409 ) );
		}
		if ( ! $linked && $by_email && ! $confirm_link ) {
			return new WP_Error(
				'spm_link_confirm',
				sprintf(
					/* translators: %d: user ID. */
					__( 'This application is not linked to an account, and account #%d now uses its email. That account did not have this email when the application was recorded, so it is not linked automatically. Check that it belongs to the applicant, then tick "Link to this account" on the details page and approve again.', 'smartway-practitioner-manager' ),
					(int) $by_email->ID
				),
				array( 'status' => 409 )
			);
		}

		// Claim the application first, so a concurrent click cannot create a second account. A decision clears the
		// review flag (rollback() puts it back).
		$now = SPM_Applications::now();
		if ( ! SPM_Applications::transition(
			$id,
			'pending',
			'approved',
			array(
				'reviewed_by' => $actor > 0 ? $actor : null,
				'reviewed_at' => $now,
				'flag'        => '',
			)
		) ) {
			return self::already();
		}

		$created = false;
		$prev    = array();
		if ( ! $user ) {
			// 2. No account: create one with the practitioner role.
			$was        = self::$busy;
			self::$busy = true;
			try {
				$first   = (string) $app->first_name;
				$last    = (string) $app->last_name;
				$display = trim( $first . ' ' . $last );
				$user_id = wp_insert_user(
					array(
						'user_login'   => self::unique_login( $email ),
						'user_email'   => $email,
						'user_pass'    => wp_generate_password( 32, true, true ),
						'first_name'   => $first,
						'last_name'    => $last,
						'display_name' => '' !== $display ? $display : $email,
						'role'         => SPM_Roles::ROLE,
					)
				);
			} finally {
				self::$busy = $was;
			}
			if ( is_wp_error( $user_id ) ) {
				self::rollback( $app );
				return $user_id;
			}
			$user    = SPM_Roles::load( (int) $user_id );
			$created = true;
			if ( ! $user ) {
				self::rollback( $app );
				return new WP_Error( 'spm_no_user', __( 'The account could not be created.', 'smartway-practitioner-manager' ), array( 'status' => 500 ) );
			}
		} else {
			// 3. Existing account: snapshot roles, add practitioner, remove customer, keep the rest.
			$prev = SPM_Roles::grant( (int) $user->ID );
			if ( is_wp_error( $prev ) ) {
				self::rollback( $app );
				return $prev;
			}
			$user = SPM_Roles::load( (int) $user->ID );
			if ( ! $user ) {
				self::rollback( $app );
				return new WP_Error( 'spm_no_user', __( 'The account no longer exists.', 'smartway-practitioner-manager' ), array( 'status' => 409 ) );
			}
		}
		$user_id = (int) $user->ID;

		// An account linked only because it now uses the application's email may not belong to the applicant (WooCommerce
		// does not verify emails at sign-up). Reset its password and sign it out everywhere, so only the owner of the
		// mailbox, who gets the set-password link below, can use the practitioner access.
		$secured = false;
		if ( ! $linked && ! $created ) {
			$was        = self::$busy;
			self::$busy = true;
			try {
				wp_set_password( wp_generate_password( 32, true, true ), $user_id );
				if ( class_exists( 'WP_Session_Tokens' ) ) {
					WP_Session_Tokens::get_instance( $user_id )->destroy_all();
				}
				$secured = true;
			} finally {
				self::$busy = $was;
			}
			$user = SPM_Roles::load( $user_id );
			if ( ! $user ) {
				self::rollback( $app );
				return new WP_Error( 'spm_no_user', __( 'The account no longer exists.', 'smartway-practitioner-manager' ), array( 'status' => 409 ) );
			}
		}

		// dxd_pro_existing is written once, as the design plugin does ('no' = an approval created the account; resend()
		// uses it). It does not decide THIS email: only an account created right now gets a set-password link.
		$existing_flag = (string) get_user_meta( $user_id, 'dxd_pro_existing', true );
		if ( 'yes' !== $existing_flag && 'no' !== $existing_flag ) {
			update_user_meta( $user_id, 'dxd_pro_existing', $created ? 'no' : 'yes' );
		}

		// 4. Profile and billing details, only where empty.
		$copied = self::copy_profile( $user_id, $app );

		// 5. Compatibility with the design plugin.
		if ( $app->submission_id ) {
			update_post_meta( (int) $app->submission_id, '_dxd_approved', $user_id );
		}

		// 6. The link for the email: set-password page only for the account this approval created (its email is the
		// application email), else My Account ("Sign In to Your Account").
		$welcome = ( $created || $secured ) && 0 === strcasecmp( (string) $user->user_email, $email );
		$link    = $welcome ? self::welcome_link( $user ) : self::account_url();

		// 7. Record.
		$update = array( 'user_id' => $user_id );
		if ( ! $created ) {
			$update['prev_roles'] = SPM_Roles::encode( $prev );
		} elseif ( empty( $app->prev_roles ) ) {
			$update['prev_roles'] = SPM_Roles::encode( array() );
		}
		SPM_Applications::update( $id, $update );

		if ( ! $linked && ! $created ) {
			/* translators: 1: user ID, 2: email. */
			$linked_msg = sprintf( __( 'Linked to the existing account #%1$d (%2$s), confirmed by the admin.', 'smartway-practitioner-manager' ), $user_id, $email );
			if ( $secured ) {
				$linked_msg .= ' ' . __( 'Its password was reset and it was signed out everywhere; the approval email carries a set-password link to the application email.', 'smartway-practitioner-manager' );
			}
			if ( $copied ) {
				/* translators: %s: comma-separated user meta keys. */
				$linked_msg .= ' ' . sprintf( __( 'Empty account details filled from the application: %s.', 'smartway-practitioner-manager' ), implode( ', ', $copied ) );
			}
			SPM_Audit_Log::add( $id, 'linked_account', $linked_msg, $actor );
		}
		$by = SPM_Audit_Log::actor_name( $actor );
		if ( $created ) {
			/* translators: 1: admin name, 2: user ID. */
			$message = sprintf( __( 'Approved by %1$s. New practitioner account #%2$d created.', 'smartway-practitioner-manager' ), $by, $user_id );
		} else {
			/* translators: 1: admin name, 2: user ID, 3: role names. */
			$message = sprintf( __( 'Approved by %1$s. Practitioner role added to account #%2$d (roles before: %3$s).', 'smartway-practitioner-manager' ), $by, $user_id, SPM_Roles::names( $prev ) );
		}
		SPM_Audit_Log::add( $id, 'approved', $message . self::flag_resolved( $app ), $actor, false );

		// Email 3, to the ACCOUNT's address (the link signs that account in). A failed email never rolls back the approval.
		$fresh = SPM_Applications::get( $id );
		$mail  = self::send_mail(
			'approved',
			$fresh ? $fresh : $app,
			array(
				'link'    => $link,
				'created' => $welcome,
				'to'      => (string) $user->user_email,
			)
		);

		/**
		 * Fires after an application was approved.
		 *
		 * @param int $id      Application ID.
		 * @param int $user_id Practitioner user ID.
		 */
		do_action( 'smartway_pm/application_approved', $id, $user_id );

		return array(
			'user_id'   => $user_id,
			'created'   => $created,
			'mail'      => $mail,
			'link'      => $link,
			'show_link' => ! $mail && self::is_dev_host(),
		);
	}

	/* ------------------------------------------------------------------ decline / revoke / reopen */

	/**
	 * Declines a pending application. No role change.
	 *
	 * @param int      $id            Application ID.
	 * @param string   $public_reason Reason shown to the applicant (optional, included in the email).
	 * @param string   $internal_note Admin-only note (optional).
	 * @param bool     $notify        Send Email 4.
	 * @param int|null $actor         Explicit actor for system calls.
	 * @return array|WP_Error array( 'status' => 'declined', 'mail' => bool|null ) (null = no email requested).
	 */
	public static function decline( int $id, string $public_reason = '', string $internal_note = '', bool $notify = true, $actor = null ) {
		$actor = self::actor( $actor );
		if ( is_wp_error( $actor ) ) {
			return $actor;
		}
		$app = SPM_Applications::get( $id );
		if ( ! $app ) {
			return self::not_found();
		}
		if ( 'declined' === $app->status ) {
			return self::already();
		}
		if ( 'approved' === $app->status ) {
			return new WP_Error( 'spm_status', __( 'This application is approved. Use "Revoke practitioner access" instead.', 'smartway-practitioner-manager' ), array( 'status' => 409 ) );
		}
		$reason = self::clean_text( $public_reason );
		if ( ! SPM_Applications::transition(
			$id,
			'pending',
			'declined',
			array(
				'reviewed_by'   => $actor > 0 ? $actor : null,
				'reviewed_at'   => SPM_Applications::now(),
				'public_reason' => $reason,
				'flag'          => '',
			)
		) ) {
			return self::already();
		}
		$by      = SPM_Audit_Log::actor_name( $actor );
		$message = '' !== $reason
			/* translators: 1: admin name, 2: reason. */
			? sprintf( __( 'Declined by %1$s. Reason shown to the applicant: %2$s', 'smartway-practitioner-manager' ), $by, $reason )
			/* translators: %s: admin name. */
			: sprintf( __( 'Declined by %s. No reason given to the applicant.', 'smartway-practitioner-manager' ), $by );
		SPM_Audit_Log::add( $id, 'declined', $message . self::flag_resolved( $app ), $actor, false );

		if ( '' !== trim( $internal_note ) ) {
			self::append_note( $id, $internal_note, $actor );
		}

		$mail = null;
		if ( $notify ) {
			$fresh = SPM_Applications::get( $id );
			$mail  = self::send_mail( 'declined', $fresh ? $fresh : $app );
		}

		/**
		 * Fires after an application was declined (also after a revoke).
		 *
		 * @param int $id Application ID.
		 */
		do_action( 'smartway_pm/application_declined', $id );

		return array(
			'status' => 'declined',
			'mail'   => $mail,
		);
	}

	/**
	 * Revokes an approved application (approved -> declined): removes the practitioner role and gives back the
	 * roles saved at approval, or customer. The account keeps its orders and customer access.
	 *
	 * @param int      $id            Application ID.
	 * @param string   $public_reason Reason shown to the applicant (optional).
	 * @param string   $internal_note Admin-only note (optional).
	 * @param bool     $notify        Send Email 4 (off by default).
	 * @param int|null $actor         Explicit actor for system calls.
	 * @return array|WP_Error array( 'status' => 'declined', 'user_id' => int, 'roles' => string[], 'mail' => bool|null ).
	 */
	public static function revoke( int $id, string $public_reason = '', string $internal_note = '', bool $notify = false, $actor = null ) {
		$actor = self::actor( $actor );
		if ( is_wp_error( $actor ) ) {
			return $actor;
		}
		$app = SPM_Applications::get( $id );
		if ( ! $app ) {
			return self::not_found();
		}
		if ( 'declined' === $app->status ) {
			return self::already();
		}
		if ( 'approved' !== $app->status ) {
			return new WP_Error( 'spm_status', __( 'Only approved applications can be revoked.', 'smartway-practitioner-manager' ), array( 'status' => 409 ) );
		}
		$user = $app->user_id ? SPM_Roles::load( $app->user_id ) : null;
		if ( $user && SPM_Roles::is_staff( $user ) ) {
			return new WP_Error( 'spm_staff', __( 'This is a staff account. Change its roles in Users instead.', 'smartway-practitioner-manager' ), array( 'status' => 409 ) );
		}
		$reason = self::clean_text( $public_reason );
		if ( ! SPM_Applications::transition(
			$id,
			'approved',
			'declined',
			array(
				'reviewed_by'   => $actor > 0 ? $actor : null,
				'reviewed_at'   => SPM_Applications::now(),
				'public_reason' => $reason,
				'flag'          => '',
			)
		) ) {
			return self::already();
		}

		$by    = SPM_Audit_Log::actor_name( $actor );
		$roles = array();
		if ( $user ) {
			$skipped = array();
			$roles   = SPM_Roles::restore( (int) $user->ID, SPM_Roles::decode( $app->prev_roles ), $skipped );
			if ( is_wp_error( $roles ) ) {
				$roles = array();
			}
			/* translators: 1: admin name, 2: user ID, 3: role names. */
			$message = sprintf( __( 'Practitioner access revoked by %1$s. Account #%2$d keeps its customer access and orders; roles now: %3$s.', 'smartway-practitioner-manager' ), $by, (int) $user->ID, SPM_Roles::names( $roles ) );
			if ( $skipped ) {
				/* translators: %s: role names. */
				$message .= ' ' . sprintf( __( 'Staff roles saved earlier were not given back: %s.', 'smartway-practitioner-manager' ), SPM_Roles::names( $skipped ) );
			}
		} else {
			/* translators: %s: admin name. */
			$message = sprintf( __( 'Practitioner access revoked by %s. The linked account no longer exists, so no role was changed.', 'smartway-practitioner-manager' ), $by );
		}
		if ( '' !== $reason ) {
			/* translators: %s: reason. */
			$message .= ' ' . sprintf( __( 'Reason shown to the applicant: %s', 'smartway-practitioner-manager' ), $reason );
		}
		SPM_Audit_Log::add( $id, 'revoked', $message . self::flag_resolved( $app ), $actor, false );

		// Other approved rows of the same account (e.g. imported duplicates) follow, so status and role agree.
		if ( $user ) {
			foreach ( SPM_Applications::ids_for_user( (int) $user->ID, 'approved' ) as $other ) {
				if ( $other !== $id && SPM_Applications::transition(
					$other,
					'approved',
					'declined',
					array(
						'reviewed_by' => $actor > 0 ? $actor : null,
						'reviewed_at' => SPM_Applications::now(),
						'flag'        => '',
					)
				) ) {
					/* translators: %s: reference such as PR-00012. */
					SPM_Audit_Log::add( $other, 'status_changed', sprintf( __( 'Declined together with %s (practitioner access revoked).', 'smartway-practitioner-manager' ), SPM_Applications::reference( $app ) ), $actor, false );
				}
			}
			self::close_import_leftovers( (int) $user->ID, $id, SPM_Applications::reference( $app ), $actor );
		}

		if ( '' !== trim( $internal_note ) ) {
			self::append_note( $id, $internal_note, $actor );
		}

		$mail = null;
		if ( $notify ) {
			$fresh = SPM_Applications::get( $id );
			$mail  = self::send_mail( 'declined', $fresh ? $fresh : $app );
		}

		/** This action is documented in includes/class-approval.php (decline). */
		do_action( 'smartway_pm/application_declined', $id );

		/**
		 * Fires after practitioner access was revoked.
		 *
		 * @param int $id      Application ID.
		 * @param int $user_id User ID (0 when the account no longer exists).
		 */
		do_action( 'smartway_pm/application_revoked', $id, $user ? (int) $user->ID : 0 );

		return array(
			'status'  => 'declined',
			'user_id' => $user ? (int) $user->ID : 0,
			'roles'   => $roles,
			'mail'    => $mail,
		);
	}

	/**
	 * Moves a declined application back to pending. No email, no role change.
	 *
	 * @param int      $id    Application ID.
	 * @param int|null $actor Explicit actor for system calls.
	 * @return array|WP_Error array( 'status' => 'pending' ).
	 */
	public static function reopen( int $id, $actor = null ) {
		$actor = self::actor( $actor );
		if ( is_wp_error( $actor ) ) {
			return $actor;
		}
		$app = SPM_Applications::get( $id );
		if ( ! $app ) {
			return self::not_found();
		}
		if ( 'declined' !== $app->status ) {
			return 'pending' === $app->status ? self::already() : new WP_Error( 'spm_status', __( 'Only declined applications can be reopened.', 'smartway-practitioner-manager' ), array( 'status' => 409 ) );
		}
		if ( ! SPM_Applications::transition( $id, 'declined', 'pending' ) ) {
			return self::already();
		}
		/* translators: %s: admin name. */
		SPM_Audit_Log::add( $id, 'reopened', sprintf( __( 'Reopened by %s. The application is waiting for review again.', 'smartway-practitioner-manager' ), SPM_Audit_Log::actor_name( $actor ) ), $actor, false );

		/**
		 * Fires after a declined application was reopened.
		 *
		 * @param int $id Application ID.
		 */
		do_action( 'smartway_pm/application_reopened', $id );

		return array( 'status' => 'pending' );
	}

	/* ------------------------------------------------------------------ resend / notes */

	/**
	 * Sends the email for the current status again: pending -> Email 1, approved -> Email 3 (fresh set-password
	 * link for accounts the approval created), declined -> Email 4 with the stored public reason.
	 *
	 * @param int      $id    Application ID.
	 * @param int|null $actor Explicit actor for system calls.
	 * @return array|WP_Error array( 'type' => string, 'mail' => bool, 'link' => string, 'show_link' => bool ).
	 */
	public static function resend( int $id, $actor = null ) {
		$actor = self::actor( $actor );
		if ( is_wp_error( $actor ) ) {
			return $actor;
		}
		$app = SPM_Applications::get( $id );
		if ( ! $app ) {
			return self::not_found();
		}
		$link = '';
		switch ( $app->status ) {
			case 'pending':
				$type = 'received';
				$mail = self::send_mail( 'received', $app );
				break;
			case 'approved':
				$type = 'approved';
				$user = $app->user_id ? SPM_Roles::load( $app->user_id ) : null;
				if ( ! $user ) {
					return new WP_Error( 'spm_no_user', __( 'The linked account no longer exists, so the approval email cannot be sent.', 'smartway-practitioner-manager' ), array( 'status' => 409 ) );
				}
				if ( ! SPM_Roles::has_practitioner_role( $user ) ) {
					return new WP_Error( 'spm_no_role', __( 'This account no longer has the practitioner role, so the approval email was not sent.', 'smartway-practitioner-manager' ), array( 'status' => 409 ) );
				}
				// A fresh set-password link only for accounts an approval created, never for staff, and only while the
				// account email is still the application email (the email goes to the account; see approve()).
				$welcome = 'no' === (string) get_user_meta( (int) $user->ID, 'dxd_pro_existing', true ) && ! SPM_Roles::is_staff( $user );
				if ( $welcome && 0 !== strcasecmp( (string) $user->user_email, sanitize_email( (string) $app->email ) ) ) {
					$welcome = false;
					SPM_Audit_Log::add(
						$id,
						'linked_account',
						/* translators: 1: user ID, 2: account email, 3: application email. */
						sprintf( __( 'Account #%1$d now uses %2$s, not the application email %3$s, so the approval email was sent to the account with a sign-in link instead of a set-password link.', 'smartway-practitioner-manager' ), (int) $user->ID, (string) $user->user_email, (string) $app->email ),
						$actor
					);
				}
				$link = $welcome ? self::welcome_link( $user ) : self::account_url();
				$mail = self::send_mail(
					'approved',
					$app,
					array(
						'link'    => $link,
						'created' => $welcome,
						'to'      => (string) $user->user_email,
					)
				);
				break;
			case 'declined':
				$type = 'declined';
				$mail = self::send_mail( 'declined', $app );
				break;
			default:
				return new WP_Error( 'spm_status', __( 'Unknown application status.', 'smartway-practitioner-manager' ), array( 'status' => 409 ) );
		}
		return array(
			'type'      => $type,
			'mail'      => $mail,
			'link'      => $link,
			'show_link' => ! $mail && '' !== $link && self::is_dev_host(),
		);
	}

	/**
	 * Adds an internal note ("[Y-m-d H:i UTC] Name: text") and a `note` event. Never sent, never shown on the front end.
	 *
	 * @param int      $id    Application ID.
	 * @param string   $note  Note text.
	 * @param int|null $actor Explicit actor for system calls.
	 * @return true|WP_Error
	 */
	public static function add_note( int $id, string $note, $actor = null ) {
		$actor = self::actor( $actor );
		if ( is_wp_error( $actor ) ) {
			return $actor;
		}
		if ( ! SPM_Applications::get( $id ) ) {
			return self::not_found();
		}
		if ( '' === self::clean_text( $note ) ) {
			return new WP_Error( 'spm_empty_note', __( 'Write a note first.', 'smartway-practitioner-manager' ), array( 'status' => 422 ) );
		}
		return self::append_note( $id, $note, $actor ) ? true : new WP_Error( 'spm_db', __( 'The note could not be saved.', 'smartway-practitioner-manager' ), array( 'status' => 500 ) );
	}

	/* ------------------------------------------------------------------ bulk */

	/**
	 * Approves several applications.
	 *
	 * @param int[] $ids      Application IDs.
	 * @param float $deadline microtime(true) after which no new item starts (0 = no limit).
	 * @return array<int,array|WP_Error> Result per ID (IDs not reached are missing).
	 */
	public static function approve_many( array $ids, float $deadline = 0.0 ): array {
		$out = array();
		foreach ( self::clean_ids( $ids ) as $id ) {
			if ( $deadline > 0 && $out && microtime( true ) >= $deadline ) {
				break; // Time budget used: the rest stay pending for the next run.
			}
			$out[ $id ] = self::approve( $id );
		}
		return $out;
	}

	/**
	 * Declines several applications.
	 *
	 * @param int[]  $ids    Application IDs.
	 * @param string $reason Public reason ('' = none).
	 * @param bool   $notify Send Email 4.
	 * @param float  $deadline microtime(true) after which no new item starts (0 = no limit).
	 * @return array<int,array|WP_Error> Result per ID (IDs not reached are missing).
	 */
	public static function decline_many( array $ids, $reason = '', $notify = true, float $deadline = 0.0 ): array {
		$out = array();
		foreach ( self::clean_ids( $ids ) as $id ) {
			if ( $deadline > 0 && $out && microtime( true ) >= $deadline ) {
				break; // Time budget used: the rest stay pending for the next run.
			}
			$out[ $id ] = self::decline( $id, (string) $reason, '', (bool) $notify );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ helpers */

	/**
	 * True on the development copy (new., staging. or dev. host), like the design plugin's dxd_is_staging().
	 *
	 * @return bool
	 */
	public static function is_dev_host(): bool {
		if ( function_exists( 'dxd_is_staging' ) ) {
			return (bool) dxd_is_staging();
		}
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return 0 === strpos( $host, 'new.' ) || 0 === strpos( $host, 'staging.' ) || 0 === strpos( $host, 'dev.' );
	}

	/**
	 * The set-password link on the design's welcome page (works for users with the practitioner role).
	 * Issuing a key invalidates the previous link. Falls back to the lost-password page when no key can be made.
	 *
	 * @param WP_User $user User.
	 * @return string
	 */
	public static function welcome_link( WP_User $user ): string {
		$key = get_password_reset_key( $user );
		if ( is_wp_error( $key ) ) {
			return function_exists( 'wc_lostpassword_url' ) ? (string) wc_lostpassword_url() : wp_lostpassword_url();
		}
		return add_query_arg(
			array(
				'key'   => $key,
				'login' => rawurlencode( $user->user_login ),
			),
			home_url( '/practitioner-welcome/' )
		);
	}

	/**
	 * When practitioner access ends, declines the account's imported records that still wait for a check (pending,
	 * source migration, with a flag), so the account is not stuck as "pending" and can apply again.
	 *
	 * @param int    $user_id User ID.
	 * @param int    $except  Application ID to leave alone (0 for none).
	 * @param string $because Reference or short text for the event.
	 * @param int    $actor   Admin user ID (0 = system).
	 * @return void
	 */
	public static function close_import_leftovers( int $user_id, int $except, string $because, int $actor = 0 ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		foreach ( SPM_Applications::ids_for_user( $user_id, 'pending' ) as $pid ) {
			if ( $pid === $except ) {
				continue;
			}
			$row = SPM_Applications::get( $pid );
			if ( ! $row || 'migration' !== (string) $row->source || '' === (string) $row->flag ) {
				continue; // Only imported leftovers waiting for a check; a real new application stays pending.
			}
			if ( SPM_Applications::transition(
				$pid,
				'pending',
				'declined',
				array(
					'reviewed_by' => $actor > 0 ? $actor : null,
					'reviewed_at' => SPM_Applications::now(),
					'flag'        => '',
				)
			) ) {
				/* translators: %s: reference such as PR-00012, or a short explanation. */
				SPM_Audit_Log::add( $pid, 'status_changed', sprintf( __( 'Imported record closed together with %s (practitioner access ended), so the account can apply again.', 'smartway-practitioner-manager' ), $because ) . self::flag_resolved( $row ), $actor > 0 ? $actor : null, true );
			}
		}
	}

	/**
	 * My Account address (WooCommerce), else the login page.
	 *
	 * @return string
	 */
	public static function account_url(): string {
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			$url = (string) wc_get_page_permalink( 'myaccount' );
			if ( '' !== $url ) {
				return $url;
			}
		}
		return wp_login_url();
	}

	/**
	 * Resolves the actor: explicit ID for system calls, else the current user if they have the capability.
	 *
	 * @param int|null $actor Explicit actor.
	 * @return int|WP_Error
	 */
	private static function actor( $actor ) {
		if ( null !== $actor ) {
			return max( 0, (int) $actor );
		}
		if ( ! current_user_can( SPM_Roles::CAP ) ) {
			return new WP_Error( 'spm_forbidden', __( 'Sorry, you are not allowed to manage practitioner applications.', 'smartway-practitioner-manager' ), array( 'status' => 403 ) );
		}
		return get_current_user_id();
	}

	/**
	 * WP_Error for a missing application.
	 *
	 * @return WP_Error
	 */
	private static function not_found(): WP_Error {
		return new WP_Error( 'spm_not_found', __( 'Application not found.', 'smartway-practitioner-manager' ), array( 'status' => 404 ) );
	}

	/**
	 * WP_Error for an application that another request already changed.
	 *
	 * @return WP_Error
	 */
	private static function already(): WP_Error {
		return new WP_Error( 'spm_already', __( 'This application was already processed.', 'smartway-practitioner-manager' ), array( 'status' => 409 ) );
	}

	/**
	 * Gives a claimed application back (approved -> pending) when the account step failed.
	 *
	 * @param object $app The row as it was before the claim.
	 * @return void
	 */
	private static function rollback( $app ): void {
		SPM_Applications::transition(
			(int) $app->id,
			'approved',
			'pending',
			array(
				'reviewed_by' => $app->reviewed_by ? (int) $app->reviewed_by : null,
				'reviewed_at' => $app->reviewed_at ? $app->reviewed_at : null,
				'flag'        => isset( $app->flag ) ? (string) $app->flag : '',
			)
		);
	}

	/**
	 * Sentence appended to a decision's event when the decision cleared a review flag ('' when there was none).
	 *
	 * @param object $app The row as it was before the decision.
	 * @return string Leading space included.
	 */
	private static function flag_resolved( $app ): string {
		$flag = isset( $app->flag ) ? (string) $app->flag : '';
		if ( '' === $flag ) {
			return '';
		}
		$label = class_exists( 'SPM_Admin_Menu' ) && is_callable( array( 'SPM_Admin_Menu', 'flag_label' ) ) ? (string) SPM_Admin_Menu::flag_label( $flag ) : $flag;
		/* translators: %s: review flag label, such as "Role removed". */
		return ' ' . sprintf( __( 'Review flag "%s" resolved.', 'smartway-practitioner-manager' ), $label );
	}

	/**
	 * Sanitized multi-line text, at most 2000 characters.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function clean_text( string $text ): string {
		$text = trim( sanitize_textarea_field( $text ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 2000 ) : substr( $text, 0, 2000 );
	}

	/**
	 * Unique positive IDs.
	 *
	 * @param array $ids IDs.
	 * @return int[]
	 */
	private static function clean_ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
	}

	/**
	 * Appends a note line and records a `note` event.
	 *
	 * @param int    $id    Application ID.
	 * @param string $note  Note.
	 * @param int    $actor Actor.
	 * @return bool
	 */
	private static function append_note( int $id, string $note, int $actor ): bool {
		$note = self::clean_text( $note );
		if ( '' === $note ) {
			return false;
		}
		$name = $actor > 0 ? SPM_Audit_Log::actor_name( $actor ) : __( 'System', 'smartway-practitioner-manager' );
		$ok   = SPM_Applications::append_note( $id, sprintf( '[%s UTC] %s: %s', gmdate( 'Y-m-d H:i' ), $name, $note ) );
		if ( $ok ) {
			SPM_Audit_Log::add( $id, 'note', $note, $actor, true );
		}
		return $ok;
	}

	/**
	 * A user_login for a new account: the sanitized email, else the local part plus a number.
	 *
	 * @param string $email Email.
	 * @return string
	 */
	private static function unique_login( string $email ): string {
		$login = sanitize_user( $email, true );
		if ( '' !== $login && strlen( $login ) <= 60 && ! username_exists( $login ) ) {
			return $login;
		}
		$base = sanitize_user( (string) strstr( $email, '@', true ), true );
		$base = substr( '' !== $base ? $base : 'practitioner', 0, 50 );
		for ( $i = 1; $i < 500; $i++ ) {
			if ( ! username_exists( $base . $i ) ) {
				return $base . $i;
			}
		}
		return $base . wp_rand( 1000, 999999 );
	}

	/**
	 * Copies the application's details to the account where the account has none (same keys as the design
	 * plugin, plus billing_address_1), so the portal keeps working.
	 *
	 * @param int    $user_id User ID.
	 * @param object $app     Application row.
	 * @return string[] The meta keys that were filled.
	 */
	private static function copy_profile( int $user_id, $app ): array {
		$values = array(
			'first_name'           => (string) $app->first_name,
			'last_name'            => (string) $app->last_name,
			'billing_first_name'   => (string) $app->first_name,
			'billing_last_name'    => (string) $app->last_name,
			'billing_phone'        => (string) $app->phone,
			'billing_company'      => (string) $app->business_name,
			'billing_address_1'    => (string) $app->business_address,
			'dxd_practice_address' => (string) $app->business_address,
		);
		$filled = array();
		foreach ( $values as $key => $value ) {
			if ( '' !== trim( $value ) && '' === (string) get_user_meta( $user_id, $key, true ) ) {
				update_user_meta( $user_id, $key, sanitize_text_field( $value ) );
				$filled[] = $key;
			}
		}
		return $filled;
	}

	/**
	 * The email service (SPM_Email_Manager instance), if loaded.
	 *
	 * @return object|null
	 */
	private static function mailer() {
		if ( function_exists( 'smartway_pm' ) ) {
			$plugin = smartway_pm();
			if ( isset( $plugin->email ) && is_object( $plugin->email ) ) {
				return $plugin->email;
			}
		}
		return null;
	}

	/**
	 * Sends one of the four emails through SPM_Email_Manager, which records notify_status / notify_type and the
	 * notification_sent / notification_failed event itself. Here we only cover the case where it is missing or throws.
	 *
	 * @param string $type received | admin_new | approved | declined.
	 * @param object $app  Application row.
	 * @param array  $args For approved: link, created.
	 * @return bool
	 */
	private static function send_mail( string $type, $app, array $args = array() ): bool {
		$methods = array(
			'received'  => 'send_received',
			'admin_new' => 'send_admin_new',
			'approved'  => 'send_approved',
			'declined'  => 'send_declined',
		);
		if ( ! isset( $methods[ $type ] ) || ! is_object( $app ) ) {
			return false;
		}
		$mailer = self::mailer();
		$method = $methods[ $type ];
		$error  = '';
		if ( $mailer && is_callable( array( $mailer, $method ) ) ) {
			try {
				return (bool) ( 'approved' === $type ? $mailer->$method( $app, $args ) : $mailer->$method( $app ) );
			} catch ( \Throwable $e ) {
				error_log( 'Smartway Practitioner Manager: ' . $method . ' failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				$error = __( 'Email not sent: an error occurred while sending.', 'smartway-practitioner-manager' );
			}
		} else {
			$error = __( 'Email not sent: the email service is not available.', 'smartway-practitioner-manager' );
		}
		SPM_Applications::update(
			(int) $app->id,
			array(
				'notify_status' => 'not_sent',
				'notify_type'   => $type,
			)
		);
		SPM_Audit_Log::add( (int) $app->id, 'notification_failed', $error );
		return false;
	}
}
