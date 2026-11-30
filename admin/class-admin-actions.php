<?php
/**
 * admin-post.php handlers of the practitioner manager, and the admin notices that report their result.
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every state change of the admin UI: POST only, nonce, capability, then a redirect with spm_msg=<code>.
 * Decisions go through smartway_pm()->approval (the single approval path); this class never changes roles itself.
 */
class SPM_Admin_Actions {

	/** Capability for every action. */
	const CAP = 'manage_smartway_practitioners';

	/** Seconds a result notice waits to be shown. */
	const FLASH_TTL = 300;

	/** Seconds after which a bulk approve/decline starts no new item (the rest stay pending). */
	const BULK_BUDGET = 15;

	/** Migration batch size. */
	const MIGRATE_LIMIT = 200;

	/** Seconds after which no new migration batch starts in this request (requests stay under 20 s). */
	const MIGRATE_BUDGET = 12;

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public function init() {
		foreach ( array( 'approve', 'decline', 'revoke', 'reopen', 'resend', 'note', 'bulk', 'migrate', 'settings' ) as $action ) {
			add_action( 'admin_post_spm_' . $action, array( $this, 'handle_' . $action ) );
		}
		add_filter( 'removable_query_args', array( $this, 'removable_query_args' ) );
	}

	/**
	 * Lets WordPress strip spm_msg from the address bar after the notice is shown.
	 *
	 * @param array $args Removable args.
	 * @return array
	 */
	public function removable_query_args( $args ) {
		$args   = (array) $args;
		$args[] = 'spm_msg';
		return $args;
	}

	/* ---------------------------------------------------------------------
	 * Single-application actions
	 * ------------------------------------------------------------------- */

	/**
	 * Approve (pending → approved).
	 *
	 * @return void
	 */
	public function handle_approve() {
		$id  = $this->posted_id();
		$svc = $this->start( 'spm_action_' . $id, $id );

		// Ticked on the details page when an unlinked application is to be attached to the account with its email.
		$confirm_link = ! empty( $_POST['confirm_link'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in start().
		$result       = $svc->approve( $id, null, $confirm_link );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result, $id );
		}
		$mail    = $this->mail_flag( $result );
		$created = is_array( $result ) && ! empty( $result['created'] );
		$message = $created
			? __( 'Application approved. A new practitioner account was created.', 'smartway-practitioner-manager' )
			: __( 'Application approved. The account now has the practitioner role.', 'smartway-practitioner-manager' );
		$type    = 'success';
		if ( false === $mail ) {
			$message .= ' ' . __( 'The approval email was not sent (mail is blocked on this site or the mailer failed).', 'smartway-practitioner-manager' );
			$type     = 'warning';
		} elseif ( true === $mail ) {
			$message .= ' ' . __( 'The approval email was sent.', 'smartway-practitioner-manager' );
		}
		self::flash( 'approved', $type, $message, array( 'link' => $this->dev_link( $result, $mail ) ) );
		$this->back( 'approved', $id );
	}

	/**
	 * Decline (pending → declined), optional public reason, internal note and email.
	 *
	 * @return void
	 */
	public function handle_decline() {
		$id     = $this->posted_id();
		$svc    = $this->start( 'spm_action_' . $id, $id );
		$reason = $this->posted_text( 'public_reason' );
		$note   = $this->posted_text( 'internal_note' );
		$notify = ! empty( $_POST['notify'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in start().

		$result = $svc->decline( $id, $reason, $note, $notify );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result, $id );
		}
		list( $type, $tail ) = $this->mail_sentence( $notify, $this->mail_flag( $result ), __( 'decline email', 'smartway-practitioner-manager' ) );
		self::flash( 'declined', $type, trim( __( 'Application declined.', 'smartway-practitioner-manager' ) . ' ' . $tail ) );
		$this->back( 'declined', $id );
	}

	/**
	 * Revoke (approved → declined): removes the practitioner role and restores the earlier roles.
	 *
	 * @return void
	 */
	public function handle_revoke() {
		$id  = $this->posted_id();
		$svc = $this->start( 'spm_action_' . $id, $id );
		if ( empty( $_POST['confirm_revoke'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in start().
			self::flash( 'revoke_unconfirmed', 'error', self::message_text( 'revoke_unconfirmed' ) );
			$this->back( 'revoke_unconfirmed', $id );
		}
		$reason = $this->posted_text( 'public_reason' );
		$note   = $this->posted_text( 'internal_note' );
		$notify = ! empty( $_POST['notify'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$result = $svc->revoke( $id, $reason, $note, $notify );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result, $id );
		}
		list( $type, $tail ) = $this->mail_sentence( $notify, $this->mail_flag( $result ), __( 'decline email', 'smartway-practitioner-manager' ) );
		self::flash(
			'revoked',
			$type,
			trim( __( 'Practitioner access revoked. The account keeps its customer access and its orders.', 'smartway-practitioner-manager' ) . ' ' . $tail )
		);
		$this->back( 'revoked', $id );
	}

	/**
	 * Reopen (declined → pending). No email.
	 *
	 * @return void
	 */
	public function handle_reopen() {
		$id  = $this->posted_id();
		$svc = $this->start( 'spm_action_' . $id, $id );

		$result = $svc->reopen( $id );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result, $id );
		}
		self::flash( 'reopened', 'success', self::message_text( 'reopened' ) );
		$this->back( 'reopened', $id );
	}

	/**
	 * Resend the email of the current status.
	 *
	 * @return void
	 */
	public function handle_resend() {
		$id  = $this->posted_id();
		$svc = $this->start( 'spm_action_' . $id, $id );

		$result = $svc->resend( $id );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result, $id );
		}
		$mail = is_bool( $result ) ? $result : $this->mail_flag( $result );
		if ( false === $mail ) {
			self::flash( 'resend_failed', 'warning', self::message_text( 'resend_failed' ), array( 'link' => $this->dev_link( $result, $mail ) ) );
			$this->back( 'resend_failed', $id );
		}
		self::flash( 'resent', 'success', self::message_text( 'resent' ) );
		$this->back( 'resent', $id );
	}

	/**
	 * Add an internal note (admins only, never emailed).
	 *
	 * @return void
	 */
	public function handle_note() {
		$id   = $this->posted_id();
		$svc  = $this->start( 'spm_action_' . $id, $id );
		$note = $this->posted_text( 'note' );
		if ( '' === $note ) {
			self::flash( 'note_empty', 'error', self::message_text( 'note_empty' ) );
			$this->back( 'note_empty', $id );
		}

		$result = $svc->add_note( $id, $note );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result, $id );
		}
		self::flash( 'note_added', 'success', self::message_text( 'note_added' ) );
		$this->back( 'note_added', $id );
	}

	/* ---------------------------------------------------------------------
	 * List form: bulk actions, and the redirect for search / dates / page box
	 * ------------------------------------------------------------------- */

	/**
	 * The list form posts here. With a bulk action (Apply button) it approves or declines the checked rows;
	 * otherwise it only redirects to the GET list with the search, dates and page (no state change).
	 *
	 * @return void
	 */
	public function handle_bulk() {
		$this->guard( 'spm_bulk', 'spm_bulk_nonce' );
		$src  = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$mode = ( isset( $src['spm_page'] ) && SPM_Admin_Menu::SLUG_PENDING === $src['spm_page'] ) ? 'pending' : 'all';

		$filters = SPM_Admin_Menu::sanitize_filters(
			array(
				'status'    => isset( $src['spm_status'] ) ? $src['spm_status'] : '',
				's'         => isset( $src['s'] ) ? $src['s'] : '',
				'date_from' => isset( $src['date_from'] ) ? $src['date_from'] : '',
				'date_to'   => isset( $src['date_to'] ) ? $src['date_to'] : '',
				'orderby'   => isset( $src['spm_orderby'] ) ? $src['spm_orderby'] : '',
				'order'     => isset( $src['spm_order'] ) ? $src['spm_order'] : '',
				'flag'      => isset( $src['spm_flag'] ) ? $src['spm_flag'] : '',
			),
			$mode
		);
		$query = $filters;
		if ( 'pending' === $mode ) {
			$query['status'] = '';
		}
		$cur_paged = isset( $src['spm_cur_paged'] ) && is_scalar( $src['spm_cur_paged'] ) ? max( 1, absint( $src['spm_cur_paged'] ) ) : 1;

		$suffix = null;
		if ( isset( $src['spm_doaction'] ) ) {
			$suffix = '';
		} elseif ( isset( $src['spm_doaction2'] ) ) {
			$suffix = '2';
		}
		$bulk = ( null !== $suffix && isset( $src[ 'spm_bulk_action' . $suffix ] ) && is_scalar( $src[ 'spm_bulk_action' . $suffix ] ) )
			? sanitize_key( (string) $src[ 'spm_bulk_action' . $suffix ] )
			: '';

		if ( ! in_array( $bulk, array( 'approve', 'decline' ), true ) ) {
			// Search, Filter, Enter in the page box: back to the GET list.
			$paged = 1;
			if ( empty( $src['spm_filter'] ) && isset( $src['paged'] ) && is_scalar( $src['paged'] ) && absint( $src['paged'] ) !== $cur_paged ) {
				$paged = max( 1, absint( $src['paged'] ) );
			}
			if ( $paged > 1 ) {
				$query['paged'] = $paged;
			}
			wp_safe_redirect( SPM_Admin_Menu::list_url( $mode, $query ) );
			exit;
		}

		if ( $cur_paged > 1 ) {
			$query['paged'] = $cur_paged;
		}
		$ids = array();
		if ( isset( $src['ids'] ) && is_array( $src['ids'] ) ) {
			$ids = array_values( array_unique( array_filter( array_map( 'absint', $src['ids'] ) ) ) );
		}
		if ( empty( $ids ) ) {
			self::flash( 'bulk_none', 'error', self::message_text( 'bulk_none' ) );
			$query['spm_msg'] = 'bulk_none';
			wp_safe_redirect( SPM_Admin_Menu::list_url( $mode, $query ) );
			exit;
		}
		$ids = array_slice( $ids, 0, 100 );

		$svc = $this->approval();
		if ( ! $svc ) {
			self::flash( 'unavailable', 'error', self::message_text( 'unavailable' ) );
			$query['spm_msg'] = 'unavailable';
			wp_safe_redirect( SPM_Admin_Menu::list_url( $mode, $query ) );
			exit;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		ignore_user_abort( true );
		// Same idea as the import: stop starting new items after about 15 seconds; the rest stay pending.
		$deadline = microtime( true ) + self::BULK_BUDGET;

		$notify = false;
		if ( 'approve' === $bulk ) {
			$results = $svc->approve_many( $ids, $deadline );
		} else {
			$notify  = ! empty( $src[ 'spm_bulk_notify' . $suffix ] );
			$results = $svc->decline_many( $ids, '', $notify, $deadline );
		}
		$left = 0;
		if ( is_array( $results ) ) {
			$done = array_map( 'intval', array_keys( $results ) );
			$left = count( array_diff( $ids, $done ) );
			$ids  = array_values( array_intersect( $ids, $done ) );
		}
		if ( is_wp_error( $results ) ) {
			self::flash( 'error', 'error', $results->get_error_message() );
			$query['spm_msg'] = 'error';
			wp_safe_redirect( SPM_Admin_Menu::list_url( $mode, $query ) );
			exit;
		}

		$summary = $this->summarize_bulk( $ids, is_array( $results ) ? $results : array(), 'approve' === $bulk || $notify );
		if ( 'approve' === $bulk ) {
			/* translators: %d: number of applications */
			$message = sprintf( _n( '%d application approved.', '%d applications approved.', $summary['ok'], 'smartway-practitioner-manager' ), $summary['ok'] );
		} else {
			/* translators: %d: number of applications */
			$message = sprintf( _n( '%d application declined.', '%d applications declined.', $summary['ok'], 'smartway-practitioner-manager' ), $summary['ok'] );
			if ( ! $notify && $summary['ok'] > 0 ) {
				$message .= ' ' . __( 'No email was sent.', 'smartway-practitioner-manager' );
			}
		}
		if ( $summary['no_mail'] > 0 ) {
			/* translators: %d: number of emails */
			$message .= ' ' . sprintf( _n( '%d email was not sent (mail blocked on this site or the mailer failed).', '%d emails were not sent (mail blocked on this site or the mailer failed).', $summary['no_mail'], 'smartway-practitioner-manager' ), $summary['no_mail'] );
		}
		if ( $left > 0 ) {
			/* translators: %d: number of applications */
			$message .= ' ' . sprintf( _n( '%d selected application was not processed yet (time limit). Select it and run the action again.', '%d selected applications were not processed yet (time limit). Select them and run the action again.', $left, 'smartway-practitioner-manager' ), $left );
		}
		if ( $summary['failed'] > 0 ) {
			/* translators: %d: number of applications */
			$message .= ' ' . sprintf( _n( '%d was skipped:', '%d were skipped:', $summary['failed'], 'smartway-practitioner-manager' ), $summary['failed'] );
		}
		$type = ( $summary['failed'] > 0 || $left > 0 ) ? ( $summary['ok'] > 0 ? 'warning' : 'error' ) : ( $summary['no_mail'] > 0 ? 'warning' : 'success' );
		self::flash( 'bulk_done', $type, $message, array( 'details' => $summary['details'] ) );
		$query['spm_msg'] = 'bulk_done';
		wp_safe_redirect( SPM_Admin_Menu::list_url( $mode, $query ) );
		exit;
	}

	/**
	 * Counts the per-ID results of approve_many() / decline_many().
	 *
	 * @param int[] $ids        Requested IDs.
	 * @param array $results    Results keyed by ID (or in request order).
	 * @param bool  $mail_check Whether an email was expected.
	 * @return array ok, failed, no_mail, details (string[]).
	 */
	protected function summarize_bulk( array $ids, array $results, $mail_check ) {
		$out    = array(
			'ok'      => 0,
			'failed'  => 0,
			'no_mail' => 0,
			'details' => array(),
		);
		$by_key = count( array_diff( array_map( 'intval', array_keys( $results ) ), $ids ) ) === 0;
		$i      = 0;
		foreach ( $results as $key => $result ) {
			$id = $by_key ? (int) $key : ( isset( $ids[ $i ] ) ? (int) $ids[ $i ] : 0 );
			++$i;
			if ( is_wp_error( $result ) || false === $result ) {
				++$out['failed'];
				if ( count( $out['details'] ) < 10 ) {
					$why              = is_wp_error( $result ) ? $result->get_error_message() : __( 'The action could not be completed.', 'smartway-practitioner-manager' );
					$out['details'][] = $this->ref( $id ) . ': ' . $why;
				}
				continue;
			}
			++$out['ok'];
			if ( $mail_check && false === $this->mail_flag( $result ) ) {
				++$out['no_mail'];
			}
		}
		return $out;
	}

	/* ---------------------------------------------------------------------
	 * Import existing records
	 * ------------------------------------------------------------------- */

	/**
	 * Runs SPM_Migration::run_batch() in a loop until it is done or about 12 seconds have passed, then
	 * returns to the import tab (with a Continue button when there is more to do).
	 *
	 * @return void
	 */
	public function handle_migrate() {
		$this->guard( 'spm_migrate' );
		$tab = array( 'tab' => 'migration' );

		if ( ! class_exists( 'SPM_Migration' ) || ! method_exists( 'SPM_Migration', 'run_batch' ) ) {
			self::flash( 'unavailable', 'error', self::message_text( 'unavailable' ) );
			wp_safe_redirect( SPM_Admin_Menu::url( $tab + array( 'spm_msg' => 'unavailable' ) ) );
			exit;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$offset  = isset( $_POST['offset'] ) ? absint( wp_unslash( $_POST['offset'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$start   = microtime( true );
		$totals  = array();
		$issues  = array();
		$total   = null;
		$done    = false;
		$error   = '';
		$batches = 0;

		do {
			try {
				$result = SPM_Migration::run_batch( $offset, self::MIGRATE_LIMIT );
			} catch ( Throwable $e ) {
				$error = $e->getMessage();
				break;
			}
			if ( is_wp_error( $result ) ) {
				$error = $result->get_error_message();
				break;
			}
			$result = is_array( $result ) ? $result : array();
			if ( ! empty( $result['error'] ) && is_string( $result['error'] ) ) {
				$error = $result['error'];
				break;
			}
			++$batches;
			$this->add_totals( $totals, $result );
			if ( isset( $result['errors'] ) && is_array( $result['errors'] ) ) {
				foreach ( $result['errors'] as $issue ) {
					if ( is_scalar( $issue ) && count( $issues ) < 10 ) {
						$issues[ (string) $issue ] = (string) $issue;
					}
				}
			}
			if ( isset( $result['total'] ) && is_numeric( $result['total'] ) ) {
				$total = (int) $result['total'];
			}

			list( $done, $next ) = self::batch_state( $result, $offset, self::MIGRATE_LIMIT );
			if ( $done ) {
				break;
			}
			if ( $next <= $offset ) {
				$error = __( 'The import did not move forward, so it stopped. Check the report below.', 'smartway-practitioner-manager' );
				break;
			}
			$offset = $next;
		} while ( ( microtime( true ) - $start ) < self::MIGRATE_BUDGET && $batches < 100 );

		$details = array();
		foreach ( $totals as $key => $number ) {
			$details[] = SPM_Admin_Menu::humanize( $key ) . ': ' . number_format_i18n( $number );
		}
		if ( ! $done && '' === $error && null !== $total && $total > 0 ) {
			/* translators: 1: records done, 2: records in total */
			$details[] = sprintf( __( 'Progress: %1$s of %2$s records', 'smartway-practitioner-manager' ), number_format_i18n( min( $offset, $total ) ), number_format_i18n( $total ) );
		}
		foreach ( $issues as $issue ) {
			$details[] = $issue;
		}

		if ( '' !== $error ) {
			self::flash( 'error', 'error', $error, array( 'details' => $details ) );
			wp_safe_redirect( SPM_Admin_Menu::url( $tab + array( 'spm_msg' => 'error' ) ) );
			exit;
		}
		if ( $done ) {
			self::flash( 'migrate_done', 'success', self::message_text( 'migrate_done' ), array( 'details' => $details ) );
			wp_safe_redirect( SPM_Admin_Menu::url( $tab + array( 'spm_msg' => 'migrate_done' ) ) );
			exit;
		}
		self::flash( 'migrate_continue', 'info', self::message_text( 'migrate_continue' ), array( 'details' => $details ) );
		wp_safe_redirect(
			SPM_Admin_Menu::url(
				$tab + array(
					'spm_offset' => $offset,
					'spm_msg'    => 'migrate_continue',
				)
			)
		);
		exit;
	}

	/**
	 * Whether a batch result says the import is complete, and the next offset.
	 * Reads 'done' (bool) and 'next_offset' (int); falls back to 'processed' or offset + limit.
	 *
	 * @param array $result Batch result.
	 * @param int   $offset Offset of this batch.
	 * @param int   $limit  Batch size.
	 * @return array array( bool $done, int $next ).
	 */
	public static function batch_state( array $result, $offset, $limit ) {
		$done = null;
		foreach ( array( 'done', 'complete', 'finished' ) as $key ) {
			if ( isset( $result[ $key ] ) ) {
				$done = (bool) $result[ $key ];
				break;
			}
		}
		$next = null;
		foreach ( array( 'next_offset', 'next' ) as $key ) {
			if ( isset( $result[ $key ] ) && is_numeric( $result[ $key ] ) ) {
				$next = (int) $result[ $key ];
				break;
			}
		}
		if ( null === $next ) {
			$processed = isset( $result['processed'] ) && is_numeric( $result['processed'] ) ? (int) $result['processed'] : null;
			$next      = $offset + ( null !== $processed ? $processed : $limit );
			if ( null === $done ) {
				// Without a done flag: finished when the batch was not full (or when nothing tells us).
				$done = null !== $processed ? $processed < $limit : true;
			}
		}
		if ( null === $done ) {
			$done = false;
		}
		return array( (bool) $done, (int) $next );
	}

	/**
	 * Adds the per-batch numbers of a result (processed, inserted, linked, skipped, failed...) to this request's
	 * totals. Positions, the work-list size and the cumulative 'counts' are not summed.
	 *
	 * @param array $totals Totals (by reference).
	 * @param array $result Batch result.
	 * @return void
	 */
	protected function add_totals( array &$totals, array $result ) {
		$skip = array( 'done', 'complete', 'finished', 'next_offset', 'next', 'offset', 'limit', 'total' );
		foreach ( $result as $key => $value ) {
			if ( in_array( $key, $skip, true ) || ! ( is_int( $value ) || is_float( $value ) ) ) {
				continue;
			}
			$totals[ $key ] = ( isset( $totals[ $key ] ) ? $totals[ $key ] : 0 ) + $value;
		}
	}

	/* ---------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------- */

	/**
	 * Saves the Settings tab.
	 *
	 * @return void
	 */
	public function handle_settings() {
		$this->guard( 'spm_settings' );
		$src    = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$errors = array();

		// Admin notification recipients: comma-separated, every address valid, stored as "a@x.com, b@y.com".
		$raw     = isset( $src['spm_admin_recipients'] ) && is_string( $src['spm_admin_recipients'] ) ? $src['spm_admin_recipients'] : '';
		$parts   = array_filter( array_map( 'trim', (array) preg_split( '/[\s,;]+/', $raw ) ) );
		$valid   = array();
		$invalid = array();
		foreach ( $parts as $part ) {
			$email = sanitize_email( $part );
			if ( '' !== $email && is_email( $email ) && $email === $part ) {
				$valid[ strtolower( $email ) ] = $email;
			} else {
				$invalid[] = SPM_Admin_Menu::cut( sanitize_text_field( $part ), 80 );
			}
		}
		if ( ! empty( $invalid ) ) {
			/* translators: %s: list of invalid addresses */
			$errors[] = sprintf( __( 'Recipients not saved. These are not valid email addresses: %s', 'smartway-practitioner-manager' ), implode( ', ', $invalid ) );
		} else {
			if ( empty( $valid ) ) {
				$valid = array( (string) get_option( 'admin_email' ) );
			}
			update_option( 'spm_admin_recipients', implode( ', ', array_values( $valid ) ) );
		}

		// Brand name shown to customers.
		$brand = isset( $src['spm_brand'] ) && is_string( $src['spm_brand'] ) ? $src['spm_brand'] : '';
		$brand = trim( preg_replace( '/[\r\n\t]+/', ' ', sanitize_text_field( $brand ) ) );
		$brand = SPM_Admin_Menu::cut( $brand, 60 );
		update_option( 'spm_brand', '' !== $brand ? $brand : 'Detoxamin' );

		// Decline email checked by default.
		update_option( 'spm_decline_email_default', empty( $src['spm_decline_email_default'] ) ? 'no' : 'yes' );

		// Restricted page slugs (array of slugs).
		$raw_slugs = isset( $src['spm_restricted_pages'] ) && is_string( $src['spm_restricted_pages'] ) ? $src['spm_restricted_pages'] : '';
		$slugs     = array();
		foreach ( (array) preg_split( '/[\s,]+/', $raw_slugs ) as $slug ) {
			$slug = sanitize_title( trim( (string) $slug, " \t/" ) );
			if ( '' !== $slug ) {
				$slugs[ $slug ] = $slug;
			}
		}
		update_option( 'spm_restricted_pages', array_values( $slugs ) );

		// Danger zone: 'yes' keeps the wish to delete; off removes the option so uninstall falls back to "keep".
		if ( ! empty( $src['spm_delete_data_on_uninstall'] ) ) {
			update_option( 'spm_delete_data_on_uninstall', 'yes', false );
		} else {
			delete_option( 'spm_delete_data_on_uninstall' );
		}

		$tab = array( 'tab' => 'settings' );
		if ( ! empty( $errors ) ) {
			self::flash( 'settings_partial', 'error', self::message_text( 'settings_partial' ), array( 'details' => $errors ) );
			wp_safe_redirect( SPM_Admin_Menu::url( $tab + array( 'spm_msg' => 'settings_partial' ) ) );
			exit;
		}
		self::flash( 'settings_saved', 'success', self::message_text( 'settings_saved' ) );
		wp_safe_redirect( SPM_Admin_Menu::url( $tab + array( 'spm_msg' => 'settings_saved' ) ) );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Notices
	 * ------------------------------------------------------------------- */

	/**
	 * Fixed message map: code => array( type, text ).
	 *
	 * @return array
	 */
	public static function messages() {
		return array(
			'approved'           => array( 'success', __( 'Application approved.', 'smartway-practitioner-manager' ) ),
			'declined'           => array( 'success', __( 'Application declined.', 'smartway-practitioner-manager' ) ),
			'revoked'            => array( 'success', __( 'Practitioner access revoked.', 'smartway-practitioner-manager' ) ),
			'reopened'           => array( 'success', __( 'Application reopened. It is pending again.', 'smartway-practitioner-manager' ) ),
			'resent'             => array( 'success', __( 'The email was sent again.', 'smartway-practitioner-manager' ) ),
			'resend_failed'      => array( 'warning', __( 'The email was not sent (mail is blocked on this site or the mailer failed).', 'smartway-practitioner-manager' ) ),
			'note_added'         => array( 'success', __( 'Internal note added.', 'smartway-practitioner-manager' ) ),
			'note_empty'         => array( 'error', __( 'Write a note first.', 'smartway-practitioner-manager' ) ),
			'revoke_unconfirmed' => array( 'error', __( 'Tick the confirmation box to revoke practitioner access.', 'smartway-practitioner-manager' ) ),
			'bulk_done'          => array( 'success', __( 'Bulk action finished.', 'smartway-practitioner-manager' ) ),
			'bulk_none'          => array( 'error', __( 'Select at least one application and a bulk action.', 'smartway-practitioner-manager' ) ),
			'settings_saved'     => array( 'success', __( 'Settings saved.', 'smartway-practitioner-manager' ) ),
			'settings_partial'   => array( 'error', __( 'Some settings were not saved.', 'smartway-practitioner-manager' ) ),
			'migrate_done'       => array( 'success', __( 'Import finished.', 'smartway-practitioner-manager' ) ),
			'migrate_continue'   => array( 'info', __( 'Import paused to keep each request short. Press Continue to import the next records.', 'smartway-practitioner-manager' ) ),
			'already'            => array( 'error', __( 'This application was already processed.', 'smartway-practitioner-manager' ) ),
			'not_found'          => array( 'error', __( 'Application not found.', 'smartway-practitioner-manager' ) ),
			'unavailable'        => array( 'error', __( 'The practitioner manager service is not available. Check that the plugin is fully installed and active.', 'smartway-practitioner-manager' ) ),
			'error'              => array( 'error', __( 'The action could not be completed.', 'smartway-practitioner-manager' ) ),
		);
	}

	/**
	 * Text of a fixed message.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	public static function message_text( $code ) {
		$map = self::messages();
		return isset( $map[ $code ] ) ? $map[ $code ][1] : $map['error'][1];
	}

	/**
	 * Stores the result of an action for the next page view of this user.
	 *
	 * @param string $code    Message code (also in the URL as spm_msg).
	 * @param string $type    success | error | warning | info.
	 * @param string $message Plain text.
	 * @param array  $extra   'details' (string[]), 'link' (dev-site set-password link).
	 * @return void
	 */
	public static function flash( $code, $type, $message, array $extra = array() ) {
		$data = array(
			'code'    => (string) $code,
			'type'    => (string) $type,
			'message' => (string) $message,
			'details' => isset( $extra['details'] ) ? array_map( 'strval', (array) $extra['details'] ) : array(),
			'link'    => isset( $extra['link'] ) ? (string) $extra['link'] : '',
		);
		set_transient( 'spm_flash_' . get_current_user_id(), $data, self::FLASH_TTL );
	}

	/**
	 * Prints the notice for ?spm_msg=<code>: the stored result when it matches, else the fixed text.
	 *
	 * @return void
	 */
	public static function print_notices() {
		$code = isset( $_GET['spm_msg'] ) ? sanitize_key( wp_unslash( $_GET['spm_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $code ) {
			return;
		}
		$key   = 'spm_flash_' . get_current_user_id();
		$flash = get_transient( $key );
		if ( is_array( $flash ) && isset( $flash['code'] ) && $flash['code'] === $code ) {
			delete_transient( $key );
		} else {
			$map = self::messages();
			if ( ! isset( $map[ $code ] ) ) {
				return;
			}
			$flash = array(
				'type'    => $map[ $code ][0],
				'message' => $map[ $code ][1],
			);
		}
		$type    = isset( $flash['type'] ) && in_array( $flash['type'], array( 'success', 'error', 'warning', 'info' ), true ) ? $flash['type'] : 'info';
		$details = isset( $flash['details'] ) ? (array) $flash['details'] : array();
		$link    = isset( $flash['link'] ) ? (string) $flash['link'] : '';

		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible spm-notice"><p>' . esc_html( (string) $flash['message'] ) . '</p>';
		if ( ! empty( $details ) ) {
			echo '<ul class="spm-notice__details">';
			foreach ( $details as $line ) {
				echo '<li>' . esc_html( (string) $line ) . '</li>';
			}
			echo '</ul>';
		}
		if ( '' !== $link ) {
			echo '<div class="spm-dev-link"><p><label for="spm-dev-link"><strong>' . esc_html__( 'Set-password link (development site only)', 'smartway-practitioner-manager' ) . '</strong></label></p>';
			echo '<input type="text" id="spm-dev-link" class="large-text code" readonly data-spm-select value="' . esc_attr( $link ) . '" />';
			echo '<p class="description">' . esc_html__( 'The email was not sent, so the link is shown here for testing. It works once and expires after 24 hours. Customers never see this box.', 'smartway-practitioner-manager' ) . '</p></div>';
		}
		echo '</div>';
	}

	/**
	 * True on a development copy (host starts with new., staging. or dev.).
	 *
	 * @return bool
	 */
	public static function is_dev_host() {
		if ( function_exists( 'dxd_is_staging' ) ) {
			return (bool) dxd_is_staging();
		}
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		foreach ( array( 'new.', 'staging.', 'dev.' ) as $prefix ) {
			if ( 0 === strpos( $host, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/* ---------------------------------------------------------------------
	 * Internals
	 * ------------------------------------------------------------------- */

	/**
	 * POST only, capability, nonce. Dies otherwise.
	 *
	 * @param string $nonce_action Nonce action.
	 * @param string $nonce_field  Nonce field.
	 * @return void
	 */
	protected function guard( $nonce_action, $nonce_field = '_wpnonce' ) {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			wp_die( esc_html__( 'This action only works from its form.', 'smartway-practitioner-manager' ), '', array( 'response' => 405, 'back_link' => true ) );
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage practitioner applications.', 'smartway-practitioner-manager' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $nonce_action, $nonce_field );
	}

	/**
	 * Guard + approval service + an ID. Redirects with an error when something is missing.
	 *
	 * @param string $nonce_action Nonce action.
	 * @param int    $id           Application ID.
	 * @return object Approval service.
	 */
	protected function start( $nonce_action, $id ) {
		$this->guard( $nonce_action );
		if ( $id <= 0 ) {
			self::flash( 'not_found', 'error', self::message_text( 'not_found' ) );
			$this->back( 'not_found', 0 );
		}
		$svc = $this->approval();
		if ( ! $svc ) {
			self::flash( 'unavailable', 'error', self::message_text( 'unavailable' ) );
			$this->back( 'unavailable', $id );
		}
		return $svc;
	}

	/**
	 * smartway_pm()->approval, or null.
	 *
	 * @return object|null
	 */
	protected function approval() {
		$plugin = function_exists( 'smartway_pm' ) ? smartway_pm() : null;
		if ( ! is_object( $plugin ) ) {
			return null;
		}
		$svc = ( isset( $plugin->approval ) || method_exists( $plugin, '__get' ) ) ? $plugin->approval : null;
		return is_object( $svc ) ? $svc : null;
	}

	/**
	 * Error notice from a WP_Error, then redirect.
	 *
	 * @param WP_Error $error Error.
	 * @param int      $id    Application ID.
	 * @return void
	 */
	protected function fail( $error, $id ) {
		$code = ( 'spm_already' === $error->get_error_code() ) ? 'already' : 'error';
		$text = trim( (string) $error->get_error_message() );
		self::flash( $code, 'error', '' !== $text ? $text : self::message_text( $code ) );
		$this->back( $code, $id );
	}

	/**
	 * Redirects back to the page the form was on (one of ours), else to the details view.
	 *
	 * @param string $code Message code.
	 * @param int    $id   Application ID.
	 * @return void
	 */
	protected function back( $code, $id ) {
		$referer = wp_get_referer();
		$ours    = is_string( $referer ) && ( false !== strpos( $referer, 'page=spm-' ) || false !== strpos( $referer, 'post.php' ) );
		$url     = $ours ? $referer : ( $id > 0 ? SPM_Admin_Menu::view_url( $id ) : SPM_Admin_Menu::url() );
		$url     = add_query_arg( 'spm_msg', rawurlencode( (string) $code ), remove_query_arg( 'spm_msg', $url ) );
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Posted application ID.
	 *
	 * @return int
	 */
	protected function posted_id() {
		return isset( $_POST['id'] ) && is_scalar( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce includes this ID.
	}

	/**
	 * Posted multi-line text, sanitized and cut to 2000 characters.
	 *
	 * @param string $key Field.
	 * @return string
	 */
	protected function posted_text( $key ) {
		if ( ! isset( $_POST[ $key ] ) || ! is_string( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return '';
		}
		return trim( SPM_Admin_Menu::cut( sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ), 2000 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Whether the result says the email went out: true, false, or null when it does not say.
	 *
	 * @param mixed $result Service result.
	 * @return bool|null
	 */
	protected function mail_flag( $result ) {
		if ( is_array( $result ) ) {
			foreach ( array( 'mail', 'sent', 'mail_sent' ) as $key ) {
				if ( array_key_exists( $key, $result ) && null !== $result[ $key ] ) {
					return (bool) $result[ $key ];
				}
			}
		}
		return null;
	}

	/**
	 * Notice type and sentence about an optional email.
	 *
	 * @param bool      $notify Email requested.
	 * @param bool|null $mail   Result.
	 * @param string    $what   Email name.
	 * @return array array( type, sentence ).
	 */
	protected function mail_sentence( $notify, $mail, $what ) {
		if ( ! $notify ) {
			return array( 'success', __( 'No email was sent.', 'smartway-practitioner-manager' ) );
		}
		if ( false === $mail ) {
			/* translators: %s: email name, for example "decline email" */
			return array( 'warning', sprintf( __( 'The %s was not sent (mail is blocked on this site or the mailer failed).', 'smartway-practitioner-manager' ), $what ) );
		}
		if ( true === $mail ) {
			/* translators: %s: email name */
			return array( 'success', sprintf( __( 'The %s was sent.', 'smartway-practitioner-manager' ), $what ) );
		}
		return array( 'success', '' );
	}

	/**
	 * Set-password link to show the admin: only when the email was not sent and on a development host.
	 *
	 * @param mixed     $result Service result.
	 * @param bool|null $mail   Mail result.
	 * @return string
	 */
	protected function dev_link( $result, $mail ) {
		if ( ! is_array( $result ) || empty( $result['link'] ) ) {
			return '';
		}
		$show = array_key_exists( 'show_link', $result ) ? (bool) $result['show_link'] : ( false === $mail && self::is_dev_host() );
		// Only a set-password link is worth showing; the plain My Account address (existing accounts) is not.
		if ( $show && class_exists( 'SPM_Approval' ) && method_exists( 'SPM_Approval', 'account_url' ) && untrailingslashit( (string) $result['link'] ) === untrailingslashit( SPM_Approval::account_url() ) ) {
			$show = false;
		}
		return $show ? esc_url_raw( (string) $result['link'] ) : '';
	}

	/**
	 * PR-00012 for an ID.
	 *
	 * @param int $id ID.
	 * @return string
	 */
	protected function ref( $id ) {
		if ( class_exists( 'SPM_Applications' ) ) {
			return (string) SPM_Applications::reference( (object) array( 'id' => (int) $id ) );
		}
		return 'PR-' . str_pad( (string) (int) $id, 5, '0', STR_PAD_LEFT );
	}
}
