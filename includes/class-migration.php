<?php
/**
 * Migration: a dry-run report of the existing practitioners and applications, then an idempotent, batched import.
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates application rows for what existed before the plugin:
 * - users with the practitioner role (about 993 imported from production) -> approved, source imported/manual;
 * - the design plugin's practitioner submissions (dxd_submission, _dxd_form = practitioner) -> status derived from
 *   _dxd_approved and the accounts, with a review flag for uncertain ones.
 *
 * It NEVER changes a user's roles or meta and never sends email. Running it again only adds what is missing.
 * The work list is stable (users by ID, then submissions by ID), so batches can be run with offset += limit,
 * or with the 'next_offset' each batch returns.
 *
 * Public methods are static (SPM_Migration::report() or smartway_pm()->migration->report()).
 */
class SPM_Migration {

	/** Option with the progress: done, last_run (UTC), counts, offset, total. */
	const OPTION = 'spm_migration';

	/** Fields the application form requires. */
	const REQUIRED = array( 'first_name', 'last_name', 'email', 'phone', 'practitioner_type', 'practice_name', 'practice_address' );

	/**
	 * Service hook-up (nothing to hook; the admin page calls report() and run_batch()).
	 *
	 * @return void
	 */
	public function init(): void {}

	/* ------------------------------------------------------------------ public API */

	/**
	 * Dry run: counts and a list of uncertain records. Writes nothing.
	 *
	 * @return array {
	 *     @type string $generated_at    UTC time.
	 *     @type array  $users           total, with_old_id, without_old_id, with_application, to_import.
	 *     @type array  $submissions     total, with_application, to_import, approved, role_removed, orphan, pending,
	 *                                   duplicate, staff, incomplete (derived states of all non-trashed submissions).
	 *     @type array  $uncertain       Up to 50 rows: submission_id, user_id, email, name, flag, note, imported (bool), edit_url.
	 *     @type int    $uncertain_total Number of flagged submissions.
	 *     @type int    $to_import       Rows the import would create or link.
	 *     @type int    $total_items     Length of the batch work list (users + submissions).
	 *     @type array  $applications    SPM_Applications::counts().
	 *     @type array  $state           The stored progress (see state()).
	 *     @type array  $summary         array( array( 'label' => string, 'value' => int ) ... ) for a simple table.
	 * }
	 */
	public static function report(): array {
		$users = self::practitioner_user_ids();
		$subs  = self::practitioner_submission_ids();
		$ctx   = self::context( $subs );
		$old   = self::users_with_meta( '_dxm_old_id' );

		$u = array(
			'total'            => count( $users ),
			'with_old_id'      => 0,
			'without_old_id'   => 0,
			'with_application' => 0,
			'to_import'        => 0,
		);
		$consumed = array();
		if ( function_exists( 'cache_users' ) ) {
			cache_users( array_values( array_diff( $users, array_keys( $ctx['linked_users'] ) ) ) ); // One query instead of one per user below.
		}
		foreach ( $users as $user_id ) {
			if ( isset( $old[ $user_id ] ) ) {
				++$u['with_old_id'];
			} else {
				++$u['without_old_id'];
			}
			if ( isset( $ctx['linked_users'][ $user_id ] ) ) {
				++$u['with_application'];
				continue;
			}
			++$u['to_import'];
			$user = get_userdata( $user_id );
			if ( $user && self::pending_row_id( $ctx, $user_id, (string) $user->user_email ) > 0 ) {
				continue; // process_user() turns the pending row into the record; no submission is consumed.
			}
			if ( isset( $ctx['approved_by_user'][ $user_id ] ) && ! isset( $ctx['linked_submissions'][ $ctx['approved_by_user'][ $user_id ] ] ) ) {
				$consumed[ $ctx['approved_by_user'][ $user_id ] ] = true;
			}
		}

		$s = array(
			'total'            => count( $subs ),
			'with_application' => 0,
			'to_import'        => 0,
			'approved'         => 0,
			'role_removed'     => 0,
			'orphan'           => 0,
			'pending'          => 0,
			'duplicate'        => 0,
			'staff'            => 0,
			'incomplete'       => 0,
		);
		$uncertain = array();
		$flagged   = 0;
		foreach ( $subs as $sid ) {
			$d        = self::derive_submission( $sid, $ctx );
			$imported = isset( $ctx['linked_submissions'][ $sid ] );
			if ( ! $imported && ! isset( $consumed[ $sid ] ) && 'approved' === $d['state'] && $d['user_id'] > 0 ) {
				// Same rule as process_submission(): when the account's record already holds a submission (now, or
				// once process_user() approves its pending row), this one is filed as a pending duplicate.
				$holder = self::approved_holder( (int) $d['user_id'] );
				if ( ! $holder ) {
					$owner   = get_userdata( (int) $d['user_id'] );
					$pending = $owner ? self::pending_row_id( $ctx, (int) $d['user_id'], (string) $owner->user_email ) : 0;
					$prow    = $pending > 0 ? SPM_Applications::get( $pending ) : null;
					$holder  = $prow && $prow->submission_id ? $prow : null;
				}
				if ( $holder ) {
					$d['state'] = 'pending';
					$d['flag']  = 'duplicate';
					/* translators: %s: reference such as PR-00012. */
					$d['note'] = sprintf( __( 'The account already has the approved record %s; this submission is a second one.', 'smartway-practitioner-manager' ), SPM_Applications::reference( $holder ) );
				}
			}
			if ( $imported ) {
				++$s['with_application'];
			} elseif ( ! isset( $consumed[ $sid ] ) ) {
				++$s['to_import'];
			}
			$state = '' !== $d['flag'] ? $d['flag'] : $d['state'];
			if ( isset( $s[ $state ] ) ) {
				++$s[ $state ];
			}
			if ( '' !== $d['flag'] ) {
				++$flagged;
				if ( count( $uncertain ) < 50 ) {
					$uncertain[] = array(
						'submission_id' => $sid,
						'user_id'       => $d['user_id'],
						'email'         => $d['email'],
						'name'          => $d['name'],
						'flag'          => $d['flag'],
						'note'          => $d['note'],
						'imported'      => $imported,
						'edit_url'      => (string) get_edit_post_link( $sid, 'raw' ),
					);
				}
			}
		}

		$to_import = $u['to_import'] + $s['to_import'];
		$summary   = array(
			array(
				'label' => __( 'Users with the practitioner role', 'smartway-practitioner-manager' ),
				'value' => $u['total'],
			),
			array(
				'label' => __( '… imported from the old site (_dxm_old_id)', 'smartway-practitioner-manager' ),
				'value' => $u['with_old_id'],
			),
			array(
				'label' => __( '… added on this site', 'smartway-practitioner-manager' ),
				'value' => $u['without_old_id'],
			),
			array(
				'label' => __( '… already have an approved application record', 'smartway-practitioner-manager' ),
				'value' => $u['with_application'],
			),
			array(
				'label' => __( 'Practitioner form submissions (not in trash)', 'smartway-practitioner-manager' ),
				'value' => $s['total'],
			),
			array(
				'label' => __( '… approved (account still has the role)', 'smartway-practitioner-manager' ),
				'value' => $s['approved'],
			),
			array(
				'label' => __( '… waiting for review', 'smartway-practitioner-manager' ),
				'value' => $s['pending'],
			),
			array(
				'label' => __( '… approved before, role removed since', 'smartway-practitioner-manager' ),
				'value' => $s['role_removed'],
			),
			array(
				'label' => __( '… approved before, account deleted', 'smartway-practitioner-manager' ),
				'value' => $s['orphan'],
			),
			array(
				'label' => __( '… duplicate (already a practitioner, or a newer application exists)', 'smartway-practitioner-manager' ),
				'value' => $s['duplicate'],
			),
			array(
				'label' => __( '… email belongs to a staff account', 'smartway-practitioner-manager' ),
				'value' => $s['staff'],
			),
			array(
				'label' => __( '… missing required details', 'smartway-practitioner-manager' ),
				'value' => $s['incomplete'],
			),
			array(
				'label' => __( 'Records the import will create or link', 'smartway-practitioner-manager' ),
				'value' => $to_import,
			),
		);

		return array(
			'generated_at'    => current_time( 'mysql', true ),
			'users'           => $u,
			'submissions'     => $s,
			'uncertain'       => $uncertain,
			'uncertain_total' => $flagged,
			'to_import'       => $to_import,
			'total_items'     => count( $users ) + count( $subs ),
			'applications'    => SPM_Applications::counts(),
			'state'           => self::state(),
			'summary'         => $summary,
		);
	}

	/**
	 * Imports one slice of the work list (users with the role, then practitioner submissions). Idempotent.
	 *
	 * @param int $offset Position in the work list.
	 * @param int $limit  Items per batch (1..500).
	 * @return array offset, next_offset, limit, total, processed, inserted, linked, skipped, failed, errors (string[]),
	 *               done (bool), counts (totals since offset 0), and 'error' (string) when not allowed.
	 */
	public static function run_batch( int $offset, int $limit = 200 ): array {
		$offset = max( 0, $offset );
		$limit  = min( 500, max( 1, $limit ) );
		if ( ! current_user_can( SPM_Roles::CAP ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return array(
				'error'       => __( 'Sorry, you are not allowed to import practitioner records.', 'smartway-practitioner-manager' ),
				'offset'      => $offset,
				'next_offset' => $offset,
				'limit'       => $limit,
				'total'       => 0,
				'processed'   => 0,
				'inserted'    => 0,
				'linked'      => 0,
				'skipped'     => 0,
				'failed'      => 0,
				'errors'      => array(),
				'done'        => false,
				'counts'      => self::empty_counts(),
			);
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}

		$users = self::practitioner_user_ids();
		$subs  = self::practitioner_submission_ids();
		$nu    = count( $users );
		$total = $nu + count( $subs );
		$end   = max( $offset, min( $total, $offset + $limit ) );
		$ctx   = self::context( $subs );
		$batch = self::empty_counts();

		if ( $offset < $nu && function_exists( 'cache_users' ) ) {
			cache_users( array_slice( $users, $offset, $end - $offset ) );
		}
		for ( $i = $offset; $i < $end; $i++ ) {
			if ( $i < $nu ) {
				self::process_user( $users[ $i ], $ctx, $batch );
			} else {
				self::process_submission( $subs[ $i - $nu ], $ctx, $batch );
			}
		}

		$state  = self::state();
		$counts = 0 === $offset ? self::empty_counts() : array_merge( self::empty_counts(), (array) $state['counts'] );
		foreach ( array( 'users', 'submissions', 'inserted', 'linked', 'skipped', 'failed' ) as $key ) {
			$counts[ $key ] = (int) $counts[ $key ] + (int) $batch[ $key ];
		}
		$counts['errors'] = array_slice( array_merge( (array) $counts['errors'], $batch['errors'] ), 0, 20 );
		$done             = $end >= $total;

		update_option(
			self::OPTION,
			array(
				'done'     => $done,
				'last_run' => current_time( 'mysql', true ),
				'counts'   => $counts,
				'offset'   => $end,
				'total'    => $total,
			),
			false
		);
		SPM_Applications::flush_cache();

		return array(
			'offset'      => $offset,
			'next_offset' => $end,
			'limit'       => $limit,
			'total'       => $total,
			'processed'   => $end - $offset,
			'inserted'    => $batch['inserted'],
			'linked'      => $batch['linked'],
			'skipped'     => $batch['skipped'],
			'failed'      => $batch['failed'],
			'errors'      => $batch['errors'],
			'done'        => $done,
			'counts'      => $counts,
		);
	}

	/**
	 * Runs batches from $offset until done or until $seconds have passed (for one admin request; the page then
	 * offers "Continue" with the returned next_offset).
	 *
	 * @param int $offset  Start position.
	 * @param int $seconds Time budget (1..20).
	 * @param int $limit   Items per batch.
	 * @return array The last batch result, with inserted/linked/skipped/failed/processed summed over this call.
	 */
	public static function run( int $offset = 0, int $seconds = 20, int $limit = 200 ): array {
		$start   = microtime( true );
		$seconds = min( 20, max( 1, $seconds ) );
		$sum     = array(
			'processed' => 0,
			'inserted'  => 0,
			'linked'    => 0,
			'skipped'   => 0,
			'failed'    => 0,
		);
		do {
			$result = self::run_batch( $offset, $limit );
			foreach ( array_keys( $sum ) as $key ) {
				$sum[ $key ] += (int) $result[ $key ];
			}
			$offset = (int) $result['next_offset'];
		} while ( empty( $result['error'] ) && ! $result['done'] && $result['processed'] > 0 && ( microtime( true ) - $start ) < $seconds * 0.75 );
		return array_merge( $result, $sum );
	}

	/**
	 * Stored progress.
	 *
	 * @return array{done:bool,last_run:string,counts:array,offset:int,total:int}
	 */
	public static function state(): array {
		$state = get_option( self::OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		return array(
			'done'     => ! empty( $state['done'] ),
			'last_run' => isset( $state['last_run'] ) ? (string) $state['last_run'] : '',
			'counts'   => isset( $state['counts'] ) && is_array( $state['counts'] ) ? array_merge( self::empty_counts(), $state['counts'] ) : self::empty_counts(),
			'offset'   => isset( $state['offset'] ) ? (int) $state['offset'] : 0,
			'total'    => isset( $state['total'] ) ? (int) $state['total'] : 0,
		);
	}

	/**
	 * Creates (or finds) the application for one practitioner submission, with the derived status. Used when an old
	 * design approve link is opened for a submission that has no row yet.
	 *
	 * @param int $submission_id dxd_submission post ID.
	 * @return int|WP_Error Application ID.
	 */
	public static function import_submission( int $submission_id ) {
		if ( $submission_id <= 0 || 'dxd_submission' !== get_post_type( $submission_id ) || 'practitioner' !== get_post_meta( $submission_id, '_dxd_form', true ) || 'trash' === get_post_status( $submission_id ) ) {
			return new WP_Error( 'spm_not_practitioner', __( 'This submission is not a practitioner application.', 'smartway-practitioner-manager' ), array( 'status' => 400 ) );
		}
		$existing = SPM_Applications::find_by_submission( $submission_id );
		if ( $existing ) {
			return (int) $existing->id;
		}
		$ctx    = self::context( self::practitioner_submission_ids() );
		$counts = self::empty_counts();
		self::process_submission( $submission_id, $ctx, $counts );
		$row = SPM_Applications::find_by_submission( $submission_id );
		if ( ! $row ) {
			return new WP_Error( 'spm_db', $counts['errors'] ? (string) $counts['errors'][0] : __( 'The application could not be saved.', 'smartway-practitioner-manager' ), array( 'status' => 500 ) );
		}
		return (int) $row->id;
	}

	/* ------------------------------------------------------------------ sources */

	/**
	 * Users with the practitioner role, by ID.
	 *
	 * @return int[]
	 */
	public static function practitioner_user_ids(): array {
		$ids = get_users(
			array(
				'role'        => SPM_Roles::ROLE,
				'fields'      => 'ID',
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'number'      => -1,
				'count_total' => false,
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Practitioner submissions that are not in the trash, by ID.
	 *
	 * @return int[]
	 */
	public static function practitioner_submission_ids(): array {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_dxd_form' WHERE p.post_type = %s AND p.post_status NOT IN ('trash','auto-draft') AND m.meta_value = %s GROUP BY p.ID ORDER BY p.ID ASC",
				'dxd_submission',
				'practitioner'
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/* ------------------------------------------------------------------ internals */

	/**
	 * Empty counters.
	 *
	 * @return array
	 */
	private static function empty_counts(): array {
		return array(
			'users'       => 0,
			'submissions' => 0,
			'inserted'    => 0,
			'linked'      => 0,
			'skipped'     => 0,
			'failed'      => 0,
			'errors'      => array(),
		);
	}

	/**
	 * User IDs that have a meta key (as a set).
	 *
	 * @param string $key Meta key.
	 * @return array<int,bool>
	 */
	private static function users_with_meta( string $key ): array {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value <> ''", $key ) );
		return array_fill_keys( array_map( 'intval', (array) $ids ), true );
	}

	/**
	 * Lookup tables shared by the report and the import.
	 *
	 * @param int[] $submission_ids Practitioner submissions.
	 * @return array
	 */
	private static function context( array $submission_ids ): array {
		global $wpdb;
		$table = SPM_Applications::table();
		$ctx   = array(
			'linked_users'       => array(), // users with an approved application row.
			'linked_submissions' => array(), // submissions with an application row.
			'approved_by_user'   => array(), // user ID => newest submission whose _dxd_approved points to it.
			'documents'          => array(), // submission ID => true when the dxd_file_{id} option exists.
			'newest'             => array(), // lower-case email => newest submission ID.
			'fields'             => array(), // submission ID => decoded _dxd_fields.
			'latest_rows'        => array(), // 'u{user_id}' (linked) or 'e{email}' (unlinked) => array( row ID, status ) of the newest row.
		);
		foreach ( (array) $wpdb->get_col( "SELECT DISTINCT user_id FROM {$table} WHERE user_id IS NOT NULL AND status = 'approved'" ) as $id ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$ctx['linked_users'][ (int) $id ] = true;
		}
		// Same matching rule as SPM_Applications::find_latest_for_user(): linked rows by user, unlinked rows by email.
		foreach ( (array) $wpdb->get_results( "SELECT id, user_id, email, status FROM {$table} ORDER BY id ASC" ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$key = (int) $row->user_id > 0 ? 'u' . (int) $row->user_id : 'e' . strtolower( (string) $row->email );
			if ( 'e' !== $key ) {
				$ctx['latest_rows'][ $key ] = array( (int) $row->id, (string) $row->status );
			}
		}
		foreach ( (array) $wpdb->get_col( "SELECT DISTINCT submission_id FROM {$table} WHERE submission_id IS NOT NULL" ) as $id ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$ctx['linked_submissions'][ (int) $id ] = true;
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id INNER JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = '_dxd_form' AND f.meta_value = %s WHERE m.meta_key = '_dxd_approved' AND p.post_type = %s AND p.post_status NOT IN ('trash','auto-draft') ORDER BY m.post_id ASC",
				'practitioner',
				'dxd_submission'
			)
		);
		foreach ( (array) $rows as $row ) {
			if ( (int) $row->meta_value > 0 ) {
				$ctx['approved_by_user'][ (int) $row->meta_value ] = (int) $row->post_id;
			}
		}
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'dxd_file_' ) . '%' ) );
		foreach ( (array) $names as $name ) {
			$id = (int) substr( (string) $name, 9 );
			if ( $id > 0 ) {
				$ctx['documents'][ $id ] = true;
			}
		}
		if ( $submission_ids ) {
			update_meta_cache( 'post', $submission_ids );
		}
		foreach ( $submission_ids as $sid ) {
			$fields                = self::submission_fields( $sid );
			$ctx['fields'][ $sid ] = $fields;
			$email                 = strtolower( sanitize_email( isset( $fields['email'] ) ? (string) $fields['email'] : '' ) );
			if ( '' !== $email && ( ! isset( $ctx['newest'][ $email ] ) || $sid > $ctx['newest'][ $email ] ) ) {
				$ctx['newest'][ $email ] = $sid;
			}
		}
		return $ctx;
	}

	/**
	 * Decoded _dxd_fields of a submission.
	 *
	 * @param int $sid Submission ID.
	 * @return array
	 */
	private static function submission_fields( int $sid ): array {
		$fields = json_decode( (string) get_post_meta( $sid, '_dxd_fields', true ), true );
		return is_array( $fields ) ? $fields : array();
	}

	/**
	 * Derives the status (audit-synth.md section 1) and the row for one submission.
	 *
	 * @param int   $sid Submission ID.
	 * @param array $ctx Context.
	 * @return array row, state ('approved'|'pending'), flag, note, user_id, email, name.
	 */
	private static function derive_submission( int $sid, array $ctx ): array {
		$fields = isset( $ctx['fields'][ $sid ] ) ? $ctx['fields'][ $sid ] : self::submission_fields( $sid );
		$post   = get_post( $sid );
		$email  = sanitize_email( isset( $fields['email'] ) ? (string) $fields['email'] : '' );
		$date   = $post && '0000-00-00 00:00:00' !== $post->post_date_gmt ? $post->post_date_gmt : ( $post ? get_gmt_from_date( $post->post_date ) : current_time( 'mysql', true ) );

		$missing = array();
		foreach ( self::REQUIRED as $key ) {
			if ( ! isset( $fields[ $key ] ) || '' === trim( (string) $fields[ $key ] ) ) {
				$missing[] = $key;
			}
		}
		if ( ! is_email( $email ) && ! in_array( 'email', $missing, true ) ) {
			$missing[] = 'email';
		}

		$state    = 'pending';
		$flag     = '';
		$note     = '';
		$user_id  = 0;
		$approved = (int) get_post_meta( $sid, '_dxd_approved', true );
		if ( $approved > 0 ) {
			$user = SPM_Roles::load( $approved );
			if ( ! $user ) {
				$flag = 'orphan';
				/* translators: %d: user ID. */
				$note = sprintf( __( 'Approved before for account #%d, which no longer exists.', 'smartway-practitioner-manager' ), $approved );
			} elseif ( SPM_Roles::has_practitioner_role( $user ) ) {
				$user_id = (int) $user->ID;
				$newest  = isset( $ctx['approved_by_user'][ $user_id ] ) ? (int) $ctx['approved_by_user'][ $user_id ] : $sid;
				if ( $newest > $sid ) {
					// The same account was approved again through a newer submission, which becomes the record;
					// this older one is superseded (pending + flag, so the Approved count matches the practitioners).
					$flag = 'duplicate';
					/* translators: 1: user ID, 2: submission ID. */
					$note = sprintf( __( 'Account #%1$d was approved again through the newer submission #%2$d; this older one is superseded.', 'smartway-practitioner-manager' ), $user_id, $newest );
				} else {
					$state = 'approved';
				}
			} else {
				$flag    = 'role_removed';
				$user_id = (int) $user->ID;
				/* translators: %d: user ID. */
				$note = sprintf( __( 'Approved before, but account #%d no longer has the practitioner role.', 'smartway-practitioner-manager' ), $user_id );
			}
		} else {
			$user   = is_email( $email ) ? get_user_by( 'email', $email ) : false;
			$key    = strtolower( $email );
			$newest = '' !== $key && isset( $ctx['newest'][ $key ] ) ? (int) $ctx['newest'][ $key ] : $sid;
			if ( $user && SPM_Roles::is_staff( $user ) ) {
				$flag = 'staff';
				$note = __( 'The email belongs to a staff account, so approval is blocked.', 'smartway-practitioner-manager' );
			} elseif ( $user && SPM_Roles::has_practitioner_role( $user ) ) {
				$flag    = 'duplicate';
				$user_id = (int) $user->ID;
				/* translators: %d: user ID. */
				$note = sprintf( __( 'The email belongs to account #%d, which already has the practitioner role.', 'smartway-practitioner-manager' ), $user_id );
			} elseif ( $newest !== $sid ) {
				$flag    = 'duplicate';
				$user_id = $user ? (int) $user->ID : 0;
				/* translators: %d: submission ID. */
				$note = sprintf( __( 'A newer application with the same email exists (submission #%d).', 'smartway-practitioner-manager' ), $newest );
			} elseif ( $missing ) {
				$flag    = 'incomplete';
				$user_id = $user ? (int) $user->ID : 0;
				/* translators: %s: list of field names. */
				$note = sprintf( __( 'Missing: %s.', 'smartway-practitioner-manager' ), implode( ', ', $missing ) );
			} else {
				$user_id = $user ? (int) $user->ID : 0;
			}
		}

		$row                  = SPM_Applications::map_fields( $fields );
		$row['email']         = $email;
		$row['submission_id'] = $sid;
		$row['user_id']       = $user_id > 0 ? $user_id : null;
		$row['has_document']  = isset( $ctx['documents'][ $sid ] ) ? 1 : 0;
		$row['status']        = $state;
		$row['source']        = 'migration';
		$row['flag']          = $flag;
		$row['submitted_at']  = $date;
		$row['consent_at']    = isset( $fields['agreed_to_terms'] ) && 'yes' === $fields['agreed_to_terms'] ? $date : null;

		$name = trim( ( isset( $fields['first_name'] ) ? (string) $fields['first_name'] : '' ) . ' ' . ( isset( $fields['last_name'] ) ? (string) $fields['last_name'] : '' ) );
		return array(
			'row'     => $row,
			'state'   => $state,
			'flag'    => $flag,
			'note'    => $note,
			'user_id' => $user_id,
			'email'   => $email,
			'name'    => sanitize_text_field( '' !== $name ? $name : $email ),
		);
	}

	/**
	 * Users pass: one practitioner-role user without an approved application row.
	 *
	 * @param int   $user_id User ID.
	 * @param array $ctx     Context (updated).
	 * @param array $counts  Counters (updated).
	 * @return void
	 */
	private static function process_user( int $user_id, array &$ctx, array &$counts ): void {
		++$counts['users'];
		if ( isset( $ctx['linked_users'][ $user_id ] ) ) {
			++$counts['skipped'];
			return;
		}
		$user = SPM_Roles::load( $user_id );
		if ( ! $user || ! SPM_Roles::has_practitioner_role( $user ) ) {
			++$counts['skipped'];
			return;
		}

		// The account's newest application is still pending (the role was given while the sync hooks were off, e.g. by
		// the production importer or the design's approve box while this plugin was inactive): that row becomes the
		// approved record, like SPM_Access_Control::record_role_added(), instead of a second row.
		$pending = self::pending_row_id( $ctx, $user_id, (string) $user->user_email );
		if ( $pending > 0 ) {
			$before = SPM_Applications::get( $pending );
			if ( SPM_Applications::transition(
				$pending,
				'pending',
				'approved',
				array(
					'user_id'     => $user_id,
					'reviewed_by' => null,
					'reviewed_at' => null,
					'flag'        => SPM_Roles::is_staff( $user ) ? 'staff' : '',
				)
			) ) {
				$message = __( 'The account already had the practitioner role before Smartway Practitioner Manager recorded it; status changed from Pending to Approved (approval date unknown).', 'smartway-practitioner-manager' );
				if ( $before && ! empty( $before->flag ) ) {
					$message .= ' ' . __( 'The review flag was cleared.', 'smartway-practitioner-manager' );
				}
				SPM_Audit_Log::add( $pending, 'imported', $message, null, false );
				$ctx['linked_users'][ $user_id ]      = true;
				$ctx['latest_rows'][ 'u' . $user_id ] = array( $pending, 'approved' );
				$email_key                            = 'e' . strtolower( (string) $user->user_email );
				if ( isset( $ctx['latest_rows'][ $email_key ] ) && $pending === $ctx['latest_rows'][ $email_key ][0] ) {
					unset( $ctx['latest_rows'][ $email_key ] );
				}
				++$counts['linked'];
				return;
			}
		}

		// Approved through a design submission that has no row yet: that submission becomes the record.
		if ( isset( $ctx['approved_by_user'][ $user_id ] ) ) {
			$sid = (int) $ctx['approved_by_user'][ $user_id ];
			if ( ! isset( $ctx['linked_submissions'][ $sid ] ) ) {
				$d = self::derive_submission( $sid, $ctx );
				if ( 'approved' === $d['state'] && (int) $d['user_id'] === $user_id ) {
					$id = SPM_Applications::insert( $d['row'] );
					if ( self::failed( $id, $counts ) ) {
						return;
					}
					/* translators: %d: submission ID. */
					SPM_Audit_Log::add( (int) $id, 'imported', sprintf( __( 'Approved before Smartway Practitioner Manager (practitioner form submission #%d); approval date unknown.', 'smartway-practitioner-manager' ), $sid ), null, false );
					$ctx['linked_users'][ $user_id ]   = true;
					$ctx['linked_submissions'][ $sid ] = true;
					++$counts['inserted'];
					return;
				}
			}
		}

		$registered = (string) $user->user_registered;
		$address    = (string) get_user_meta( $user_id, 'dxd_practice_address', true );
		$old_id     = (string) get_user_meta( $user_id, '_dxm_old_id', true );
		$id         = SPM_Applications::insert(
			array(
				'user_id'          => $user_id,
				'email'            => (string) $user->user_email,
				'first_name'       => '' !== (string) $user->first_name ? (string) $user->first_name : (string) get_user_meta( $user_id, 'billing_first_name', true ),
				'last_name'        => '' !== (string) $user->last_name ? (string) $user->last_name : (string) get_user_meta( $user_id, 'billing_last_name', true ),
				'phone'            => (string) get_user_meta( $user_id, 'billing_phone', true ),
				'business_name'    => (string) get_user_meta( $user_id, 'billing_company', true ),
				'business_address' => '' !== $address ? $address : (string) get_user_meta( $user_id, 'billing_address_1', true ),
				'status'           => 'approved',
				'source'           => '' !== $old_id ? 'imported' : 'manual',
				'flag'             => SPM_Roles::is_staff( $user ) ? 'staff' : '',
				'submitted_at'     => preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $registered ) && '0000-00-00 00:00:00' !== $registered ? $registered : SPM_Applications::UNKNOWN_DATE, // No registration date on the account: "Unknown".
				'reviewed_at'      => null,
			)
		);
		if ( self::failed( $id, $counts ) ) {
			return;
		}
		SPM_Audit_Log::add( (int) $id, 'imported', __( 'Had the practitioner role before Smartway Practitioner Manager; approval date unknown.', 'smartway-practitioner-manager' ), null, false );
		$ctx['linked_users'][ $user_id ] = true;
		++$counts['inserted'];
	}

	/**
	 * Submissions pass: one practitioner submission without an application row.
	 *
	 * @param int   $sid    Submission ID.
	 * @param array $ctx    Context (updated).
	 * @param array $counts Counters (updated).
	 * @return void
	 */
	private static function process_submission( int $sid, array &$ctx, array &$counts ): void {
		++$counts['submissions'];
		if ( isset( $ctx['linked_submissions'][ $sid ] ) ) {
			++$counts['skipped'];
			return;
		}
		$d   = self::derive_submission( $sid, $ctx );
		$row = $d['row'];

		if ( 'approved' === $d['state'] && $d['user_id'] > 0 ) {
			$existing = self::approved_record( (int) $d['user_id'] );
			if ( $existing && 'approved' === $existing->status && ! $existing->submission_id ) {
				// The users pass already created the record: attach this submission and fill empty details.
				$update = array(
					'submission_id' => $sid,
					'has_document'  => $row['has_document'],
				);
				foreach ( array( 'first_name', 'last_name', 'phone', 'profession', 'business_name', 'business_address', 'website', 'license_number', 'license_state', 'message', 'extra', 'consent_at' ) as $key ) {
					if ( isset( $row[ $key ] ) && '' !== (string) $row[ $key ] && ( ! isset( $existing->$key ) || '' === (string) $existing->$key ) ) {
						$update[ $key ] = $row[ $key ];
					}
				}
				if ( SPM_Applications::update( (int) $existing->id, $update ) ) {
					/* translators: %d: submission ID. */
					SPM_Audit_Log::add( (int) $existing->id, 'imported', sprintf( __( 'Linked to practitioner form submission #%d (approved before Smartway Practitioner Manager).', 'smartway-practitioner-manager' ), $sid ), null, false );
					$ctx['linked_submissions'][ $sid ] = true;
					++$counts['linked'];
				} else {
					++$counts['failed'];
				}
				return;
			}
			if ( $existing && 'approved' === $existing->status ) {
				// The account already has its approved record: this submission is a second one (spec section 9:
				// uncertain records are pending with a flag), so the Approved count matches the practitioners.
				$row['status'] = 'pending';
				$row['flag']   = 'duplicate';
				$d['state']    = 'pending';
				/* translators: %s: reference such as PR-00012. */
				$d['note'] = sprintf( __( 'The account already has the approved record %s; this submission is a second one.', 'smartway-practitioner-manager' ), SPM_Applications::reference( $existing ) );
			}
		}

		$id = SPM_Applications::insert( $row );
		if ( self::failed( $id, $counts ) ) {
			return;
		}
		if ( 'approved' === $d['state'] ) {
			/* translators: %d: submission ID. */
			$message = sprintf( __( 'Approved before Smartway Practitioner Manager (practitioner form submission #%d); approval date unknown.', 'smartway-practitioner-manager' ), $sid );
		} else {
			/* translators: %d: submission ID. */
			$message = sprintf( __( 'Imported from practitioner form submission #%d.', 'smartway-practitioner-manager' ), $sid );
		}
		if ( '' !== $d['note'] ) {
			/* translators: %s: why the record needs review. */
			$message .= ' ' . sprintf( __( 'Needs review: %s', 'smartway-practitioner-manager' ), $d['note'] );
		}
		SPM_Audit_Log::add( (int) $id, 'imported', $message, null, false );
		$ctx['linked_submissions'][ $sid ] = true;
		if ( 'approved' === $d['state'] && $d['user_id'] > 0 ) {
			$ctx['linked_users'][ (int) $d['user_id'] ] = true;
		}
		++$counts['inserted'];
	}

	/**
	 * ID of the user's newest application when it is pending (linked to the user, or unlinked with the user's email;
	 * the SPM_Applications::find_latest_for_user() rule), else 0. Read from the context, so the report and the import
	 * agree without one query per user.
	 *
	 * @param array  $ctx     Context.
	 * @param int    $user_id User ID.
	 * @param string $email   The user's email.
	 * @return int
	 */
	private static function pending_row_id( array $ctx, int $user_id, string $email ): int {
		$best = null;
		foreach ( array( 'u' . $user_id, 'e' . strtolower( sanitize_email( $email ) ) ) as $key ) {
			if ( 'e' !== $key && isset( $ctx['latest_rows'][ $key ] ) && ( null === $best || $ctx['latest_rows'][ $key ][0] > $best[0] ) ) {
				$best = $ctx['latest_rows'][ $key ];
			}
		}
		return null !== $best && 'pending' === $best[1] ? (int) $best[0] : 0;
	}

	/**
	 * The user's newest application when it is approved and already holds a form submission, i.e. a further
	 * approved submission of that user would be a second record (process_submission() files it as a duplicate).
	 *
	 * @param int $user_id User ID.
	 * @return object|null
	 */
	private static function approved_holder( int $user_id ): ?object {
		$existing = self::approved_record( $user_id );
		return $existing && 'approved' === $existing->status && $existing->submission_id ? $existing : null;
	}

	/**
	 * The account's approved record (newest), not just its newest row: a pending duplicate inserted earlier in the
	 * same run must not hide it.
	 *
	 * @param int $user_id User ID.
	 * @return object|null
	 */
	private static function approved_record( int $user_id ): ?object {
		if ( $user_id <= 0 ) {
			return null;
		}
		$ids = SPM_Applications::ids_for_user( $user_id, 'approved' );
		$row = $ids ? SPM_Applications::get( (int) $ids[0] ) : null;
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Counts a failed insert.
	 *
	 * @param int|WP_Error $id     Insert result.
	 * @param array        $counts Counters (updated).
	 * @return bool True when it failed.
	 */
	private static function failed( $id, array &$counts ): bool {
		if ( ! is_wp_error( $id ) ) {
			return false;
		}
		++$counts['failed'];
		if ( count( $counts['errors'] ) < 20 ) {
			$counts['errors'][] = $id->get_error_message();
		}
		return true;
	}
}
