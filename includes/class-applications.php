<?php
/**
 * Data access for practitioner applications ({prefix}spm_applications).
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Static data-access API. Every query is prepared; every write whitelists columns and flushes the counts cache.
 *
 * Rows are returned as stdClass objects with id, user_id, submission_id, has_document and reviewed_by cast to int
 * (NULL columns become 0). Times are UTC 'Y-m-d H:i:s' strings; show them with get_date_from_gmt().
 */
class SPM_Applications {

	/** Allowed application statuses. */
	const STATUSES = array( 'pending', 'approved', 'declined' );

	/** Allowed record sources. */
	const SOURCES = array( 'form', 'imported', 'manual', 'migration' );

	/** Review flags. */
	const FLAGS = array( 'role_removed', 'orphan', 'duplicate', 'incomplete', 'staff' );

	/** Object cache group. */
	const CACHE_GROUP = 'spm';

	/**
	 * Request-level copy of the status counts.
	 *
	 * @var array|null
	 */
	private static $counts = null;

	/**
	 * Increases on every write so request-level caches elsewhere (status lookups) can tell they are stale.
	 *
	 * @var int
	 */
	private static $generation = 0;

	/* ------------------------------------------------------------------ helpers */

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table(): string {
		return SPM_Database::applications_table();
	}

	/**
	 * Current time in UTC, MySQL format.
	 *
	 * @return string
	 */
	public static function now(): string {
		return current_time( 'mysql', true );
	}

	/**
	 * Status labels.
	 *
	 * @return array<string,string>
	 */
	public static function statuses(): array {
		return array(
			'pending'  => __( 'Pending', 'smartway-practitioner-manager' ),
			'approved' => __( 'Approved', 'smartway-practitioner-manager' ),
			'declined' => __( 'Declined', 'smartway-practitioner-manager' ),
		);
	}

	/**
	 * Label of one status ('' for unknown values).
	 *
	 * @param string $status Status key.
	 * @return string
	 */
	public static function status_label( string $status ): string {
		$labels = self::statuses();
		return isset( $labels[ $status ] ) ? $labels[ $status ] : '';
	}

	/**
	 * Write counter for request-level caches.
	 *
	 * @return int
	 */
	public static function generation(): int {
		return self::$generation;
	}

	/**
	 * Clears the cached counts (static and object cache).
	 *
	 * @return void
	 */
	public static function flush_cache(): void {
		self::$counts = null;
		++self::$generation;
		wp_cache_delete( 'counts', self::CACHE_GROUP );
	}

	/**
	 * Casts the numeric columns of a row.
	 *
	 * @param object|null $row Database row.
	 * @return object|null
	 */
	private static function normalize( $row ) {
		if ( ! is_object( $row ) ) {
			return null;
		}
		foreach ( array( 'id', 'user_id', 'submission_id', 'has_document', 'reviewed_by' ) as $key ) {
			if ( property_exists( $row, $key ) ) {
				$row->$key = (int) $row->$key;
			}
		}
		return $row;
	}

	/**
	 * Column rules for the whitelist. An integer means a single-line text column of that maximum length.
	 *
	 * @return array<string,string|int>
	 */
	private static function column_rules(): array {
		return array(
			'user_id'          => 'id',
			'submission_id'    => 'id',
			'email'            => 'email',
			'first_name'       => 100,
			'last_name'        => 100,
			'phone'            => 40,
			'profession'       => 120,
			'business_name'    => 190,
			'business_address' => 255,
			'website'          => 'url',
			'license_number'   => 100,
			'license_state'    => 20,
			'message'          => 'textarea',
			'has_document'     => 'bool',
			'extra'            => 'json',
			'status'           => 'status',
			'source'           => 'source',
			'flag'             => 'flag',
			'consent_at'       => 'datetime_null',
			'submitted_at'     => 'datetime',
			'updated_at'       => 'datetime',
			'reviewed_by'      => 'id',
			'reviewed_at'      => 'datetime_null',
			'public_reason'    => 'textarea',
			'internal_notes'   => 'longtext',
			'notify_status'    => 'key20',
			'notify_type'      => 'key20',
			'prev_roles'       => 'json',
		);
	}

	/**
	 * Truncates to a number of characters.
	 *
	 * @param string $value Value.
	 * @param int    $max   Maximum characters.
	 * @return string
	 */
	private static function cut( string $value, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}

	/**
	 * True for a 'Y-m-d H:i:s' string.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	const UNKNOWN_DATE = '1970-01-01 00:00:01';

	/**
	 * True for UNKNOWN_DATE: an imported account without a registration date (sorts last, outside date filters).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function is_unknown_date( $value ): bool {
		return is_string( $value ) && 0 === strpos( $value, '1970-01-01' );
	}

	/**
	 * Valid DATETIME string (not the zero date).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_datetime( $value ): bool {
		return is_string( $value ) && (bool) preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) && '0000-00-00 00:00:00' !== $value;
	}

	/**
	 * Whitelists and sanitizes columns.
	 *
	 * @param array $data Column => value.
	 * @return array|WP_Error array( 'values' => col => value, 'formats' => col => format )
	 */
	private static function prepare( array $data ) {
		$rules   = self::column_rules();
		$values  = array();
		$formats = array();
		foreach ( $data as $column => $value ) {
			if ( ! isset( $rules[ $column ] ) ) {
				continue;
			}
			$rule   = $rules[ $column ];
			$format = '%s';
			if ( is_int( $rule ) ) {
				$value = self::cut( sanitize_text_field( (string) $value ), $rule );
			} else {
				switch ( $rule ) {
					case 'id':
						$value  = ( null === $value || '' === $value || 0 === absint( $value ) ) ? null : absint( $value );
						$format = '%d';
						break;
					case 'email':
						$value = self::cut( sanitize_email( (string) $value ), 190 );
						break;
					case 'url':
						$value = self::cut( esc_url_raw( trim( (string) $value ), array( 'http', 'https' ) ), 255 );
						break;
					case 'textarea':
						$value = null === $value ? null : self::cut( sanitize_textarea_field( (string) $value ), 10000 );
						break;
					case 'longtext':
						$value = null === $value ? null : self::cut( sanitize_textarea_field( (string) $value ), 200000 );
						break;
					case 'bool':
						$value  = $value ? 1 : 0;
						$format = '%d';
						break;
					case 'json':
						if ( is_array( $value ) || is_object( $value ) ) {
							$value = wp_json_encode( $value );
						}
						$value = ( null === $value || false === $value ) ? null : (string) $value;
						break;
					case 'status':
						$value = (string) $value;
						if ( ! in_array( $value, self::STATUSES, true ) ) {
							return new WP_Error( 'spm_invalid_status', __( 'Unknown application status.', 'smartway-practitioner-manager' ) );
						}
						break;
					case 'source':
						$value = (string) $value;
						if ( ! in_array( $value, self::SOURCES, true ) ) {
							return new WP_Error( 'spm_invalid_source', __( 'Unknown application source.', 'smartway-practitioner-manager' ) );
						}
						break;
					case 'flag':
						$value = self::cut( sanitize_key( (string) $value ), 40 );
						break;
					case 'key20':
						$value = self::cut( sanitize_key( (string) $value ), 20 );
						break;
					case 'datetime':
						$value = self::is_datetime( $value ) ? $value : self::now();
						break;
					case 'datetime_null':
						$value = self::is_datetime( $value ) ? $value : null;
						break;
				}
			}
			$values[ $column ]  = $value;
			$formats[ $column ] = $format;
		}
		return array(
			'values'  => $values,
			'formats' => $formats,
		);
	}

	/* ------------------------------------------------------------------ reads */

	/**
	 * One application.
	 *
	 * @param int $id Application ID.
	 * @return object|null
	 */
	public static function get( int $id ): ?object {
		global $wpdb;
		if ( $id <= 0 ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return self::normalize( $row );
	}

	/**
	 * Latest pending or approved application for an email.
	 *
	 * @param string $email Email.
	 * @return object|null
	 */
	public static function find_open_by_email( string $email ): ?object {
		global $wpdb;
		$email = sanitize_email( $email );
		if ( '' === $email ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE email = %s AND status IN ('pending','approved') ORDER BY id DESC LIMIT 1", $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return self::normalize( $row );
	}

	/**
	 * Latest application linked to a user ID.
	 *
	 * @param int $user_id User ID.
	 * @return object|null
	 */
	public static function find_latest_by_user( int $user_id ): ?object {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE user_id = %d ORDER BY id DESC LIMIT 1', $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return self::normalize( $row );
	}

	/**
	 * Latest application for an email (any status).
	 *
	 * @param string $email Email.
	 * @return object|null
	 */
	public static function find_latest_by_email( string $email ): ?object {
		global $wpdb;
		$email = sanitize_email( $email );
		if ( '' === $email ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE email = %s ORDER BY id DESC LIMIT 1', $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return self::normalize( $row );
	}

	/**
	 * Latest application linked to the user OR sent with the user's email and not linked to any account (whichever
	 * is newer). A row with the same email that is linked to a DIFFERENT account never matches (same rule as
	 * ids_for_user()).
	 *
	 * @param int    $user_id             User ID.
	 * @param string $email               The user's email ('' = user ID only).
	 * @param bool   $skip_flagged_import Ignore imported rows that still wait for a check (source migration with a
	 *                                    review flag), so they do not change what the customer sees until an admin
	 *                                    decides (deciding clears the flag).
	 * @return object|null
	 */
	public static function find_latest_for_user( int $user_id, string $email = '', bool $skip_flagged_import = false ): ?object {
		global $wpdb;
		$email = sanitize_email( $email );
		if ( $user_id <= 0 && '' === $email ) {
			return null;
		}
		if ( '' !== $email ) {
			$where  = '( user_id = %d OR ( user_id IS NULL AND email = %s ) )';
			$params = array( max( 0, $user_id ), $email );
		} else {
			$where  = 'user_id = %d';
			$params = array( $user_id );
		}
		if ( $skip_flagged_import ) {
			$where .= " AND NOT ( source = 'migration' AND flag <> '' )";
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE ' . $where . ' ORDER BY id DESC LIMIT 1', $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return self::normalize( $row );
	}

	/**
	 * The application created for a dxd_submission post.
	 *
	 * @param int $submission_id Submission post ID.
	 * @return object|null
	 */
	public static function find_by_submission( int $submission_id ): ?object {
		global $wpdb;
		if ( $submission_id <= 0 ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE submission_id = %d ORDER BY id DESC LIMIT 1', $submission_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return self::normalize( $row );
	}

	/**
	 * IDs of the applications that belong to a user: linked by user ID, or (when $email is given) unlinked rows
	 * sent with that email. Optionally limited to one status. Newest first.
	 *
	 * @param int    $user_id User ID.
	 * @param string $status  '' = any status.
	 * @param string $email   Also match unlinked rows with this email.
	 * @return int[]
	 */
	public static function ids_for_user( int $user_id, string $status = '', string $email = '' ): array {
		global $wpdb;
		$where  = array();
		$params = array();
		$email  = sanitize_email( $email );
		if ( '' !== $email ) {
			$where[]  = '( user_id = %d OR ( user_id IS NULL AND email = %s ) )';
			$params[] = max( 0, $user_id );
			$params[] = $email;
		} else {
			$where[]  = 'user_id = %d';
			$params[] = max( 0, $user_id );
		}
		if ( in_array( $status, self::STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY id DESC', $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Counts per status, from one GROUP BY query (cached per request and in the object cache).
	 *
	 * @return array{total:int,pending:int,approved:int,declined:int}
	 */
	public static function counts(): array {
		global $wpdb;
		if ( is_array( self::$counts ) ) {
			return self::$counts;
		}
		$cached = wp_cache_get( 'counts', self::CACHE_GROUP );
		if ( is_array( $cached ) && isset( $cached['total'] ) ) {
			self::$counts = $cached;
			return $cached;
		}
		$out  = array(
			'total'    => 0,
			'pending'  => 0,
			'approved' => 0,
			'declined' => 0,
		);
		$rows = $wpdb->get_results( 'SELECT status, COUNT(*) AS n FROM ' . self::table() . ' GROUP BY status' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- no input.
		foreach ( (array) $rows as $row ) {
			$n             = (int) $row->n;
			$out['total'] += $n;
			if ( isset( $out[ $row->status ] ) && 'total' !== $row->status ) {
				$out[ $row->status ] = $n;
			}
		}
		self::$counts = $out;
		wp_cache_set( 'counts', $out, self::CACHE_GROUP, 5 * MINUTE_IN_SECONDS );
		return $out;
	}

	/**
	 * Paged list for the admin tables.
	 *
	 * Args: status ('' = all), search (numeric id or PR-123 matches the id; otherwise email, first, last, full name and
	 * business name with LIKE), date_from / date_to (Y-m-d in the site timezone, on submitted_at), flag ('' = any,
	 * 'any' = flagged only, or one flag), orderby (id, name, email, profession, business_name, submitted_at, status,
	 * updated_at), order (ASC|DESC), per_page (1..100), paged (1..).
	 *
	 * @param array $args Query arguments.
	 * @return array{items:object[],total:int}
	 */
	public static function query( array $args ): array {
		global $wpdb;
		$args = wp_parse_args(
			$args,
			array(
				'status'    => '',
				'search'    => '',
				'date_from' => '',
				'date_to'   => '',
				'flag'      => '',
				'orderby'   => 'submitted_at',
				'order'     => 'DESC',
				'per_page'  => 20,
				'paged'     => 1,
			)
		);

		$where  = array( '1=1' );
		$params = array();

		$status = (string) $args['status'];
		if ( in_array( $status, self::STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}

		$search = trim( sanitize_text_field( (string) $args['search'] ) );
		if ( '' !== $search ) {
			if ( preg_match( '/^(?:PR-?)?0*(\d{1,18})$/i', $search, $m ) ) {
				$where[]  = 'id = %d';
				$params[] = (int) $m[1];
			} else {
				$like     = '%' . $wpdb->esc_like( $search ) . '%';
				$where[]  = "( email LIKE %s OR first_name LIKE %s OR last_name LIKE %s OR CONCAT(first_name, ' ', last_name) LIKE %s OR business_name LIKE %s )";
				$params[] = $like;
				$params[] = $like;
				$params[] = $like;
				$params[] = $like;
				$params[] = $like;
			}
		}

		foreach ( array( 'date_from' => array( '>=', '00:00:00' ), 'date_to' => array( '<=', '23:59:59' ) ) as $key => $bound ) {
			$date = (string) $args[ $key ];
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) && checkdate( (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ), (int) substr( $date, 0, 4 ) ) ) {
				$where[]  = 'submitted_at ' . $bound[0] . ' %s';
				$params[] = get_gmt_from_date( $date . ' ' . $bound[1], 'Y-m-d H:i:s' );
			}
		}

		$flag = (string) $args['flag'];
		if ( 'any' === $flag ) {
			$where[] = "flag <> ''";
		} elseif ( in_array( $flag, self::FLAGS, true ) ) {
			$where[]  = 'flag = %s';
			$params[] = $flag;
		}

		$order   = 'ASC' === strtoupper( (string) $args['order'] ) ? 'ASC' : 'DESC';
		$aliases = array(
			'reference'     => 'id',
			'full_name'     => 'name',
			'practice'      => 'business_name',
			'practice_name' => 'business_name',
			'registered'    => 'submitted_at',
			'date'          => 'submitted_at',
			'updated'       => 'updated_at',
			'last_updated'  => 'updated_at',
		);
		$orderby = sanitize_key( (string) $args['orderby'] );
		if ( isset( $aliases[ $orderby ] ) ) {
			$orderby = $aliases[ $orderby ];
		}
		$sorts = array(
			'id'            => "id {$order}",
			'name'          => "first_name {$order}, last_name {$order}, id {$order}",
			'email'         => "email {$order}, id {$order}",
			'profession'    => "profession {$order}, id {$order}",
			'business_name' => "business_name {$order}, id {$order}",
			'submitted_at'  => "submitted_at {$order}, id {$order}",
			'status'        => "status {$order}, submitted_at DESC, id DESC",
			'updated_at'    => "updated_at {$order}, id {$order}",
		);
		$sort = isset( $sorts[ $orderby ] ) ? $sorts[ $orderby ] : $sorts['submitted_at'];

		$per_page = min( 100, max( 1, (int) $args['per_page'] ) );
		$paged    = max( 1, (int) $args['paged'] );
		$offset   = ( $paged - 1 ) * $per_page;

		$table     = self::table();
		$where_sql = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		$items = array();
		if ( $total > 0 && $offset < $total ) {
			$list_params = array_merge( $params, array( $per_page, $offset ) );
			$rows        = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$sort} LIMIT %d OFFSET %d", $list_params ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( (array) $rows as $row ) {
				$items[] = self::normalize( $row );
			}
		}

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/* ------------------------------------------------------------------ writes */

	/**
	 * Inserts an application. Fills submitted_at / updated_at when missing; status defaults to pending, source to form.
	 * Sends nothing and fires no hook (the registration and approval services do that).
	 *
	 * @param array $data Column => value (unknown columns are ignored).
	 * @return int|WP_Error New application ID.
	 */
	public static function insert( array $data ) {
		global $wpdb;
		unset( $data['id'] );
		$now  = self::now();
		$data = array_merge(
			array(
				'email'  => '',
				'status' => 'pending',
				'source' => 'form',
			),
			$data
		);
		if ( empty( $data['submitted_at'] ) ) {
			$data['submitted_at'] = $now;
		}
		if ( empty( $data['updated_at'] ) ) {
			$data['updated_at'] = $now;
		}
		$clean = self::prepare( $data );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$ok = $wpdb->insert( self::table(), $clean['values'], array_values( $clean['formats'] ) );
		self::flush_cache();
		if ( false === $ok || ! $wpdb->insert_id ) {
			return new WP_Error( 'spm_db', __( 'The application could not be saved.', 'smartway-practitioner-manager' ), array( 'status' => 500 ) );
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Updates whitelisted columns and sets updated_at. Use transition() for status changes made by people.
	 *
	 * @param int   $id   Application ID.
	 * @param array $data Column => value.
	 * @return bool True when the query ran without error.
	 */
	public static function update( int $id, array $data ): bool {
		global $wpdb;
		if ( $id <= 0 ) {
			return false;
		}
		unset( $data['id'] );
		$data['updated_at'] = self::now();
		$clean              = self::prepare( $data );
		if ( is_wp_error( $clean ) || empty( $clean['values'] ) ) {
			return false;
		}
		$result = $wpdb->update( self::table(), $clean['values'], array( 'id' => $id ), array_values( $clean['formats'] ), array( '%d' ) );
		self::flush_cache();
		return false !== $result;
	}

	/**
	 * Atomic status change: UPDATE ... SET status = $to, ... WHERE id = $id AND status = $from.
	 * Returns true only when exactly one row changed, so a second click or a concurrent admin gets false.
	 *
	 * @param int    $id   Application ID.
	 * @param string $from Expected current status.
	 * @param string $to   New status.
	 * @param array  $data Other columns to set in the same statement.
	 * @return bool
	 */
	public static function transition( int $id, string $from, string $to, array $data = array() ): bool {
		global $wpdb;
		if ( $id <= 0 || $from === $to || ! in_array( $from, self::STATUSES, true ) || ! in_array( $to, self::STATUSES, true ) ) {
			return false;
		}
		unset( $data['id'], $data['status'] );
		$data['updated_at'] = self::now();
		$clean              = self::prepare( $data );
		if ( is_wp_error( $clean ) ) {
			return false;
		}
		$sets   = array( '`status` = %s' );
		$params = array( $to );
		foreach ( $clean['values'] as $column => $value ) {
			if ( null === $value ) {
				$sets[] = "`{$column}` = NULL";
				continue;
			}
			$sets[]   = "`{$column}` = " . $clean['formats'][ $column ];
			$params[] = $value;
		}
		$params[] = $id;
		$params[] = $from;
		$sql      = 'UPDATE ' . self::table() . ' SET ' . implode( ', ', $sets ) . ' WHERE id = %d AND status = %s';
		$rows     = $wpdb->query( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- columns are whitelisted, values are placeholders.
		self::flush_cache();
		return 1 === (int) $rows;
	}

	/**
	 * Appends text to internal_notes in one statement (no lost updates when two admins add notes at once).
	 *
	 * @param int    $id   Application ID.
	 * @param string $line Text to append (already formatted, including the trailing newline).
	 * @return bool
	 */
	public static function append_note( int $id, string $line ): bool {
		global $wpdb;
		if ( $id <= 0 || '' === $line ) {
			return false;
		}
		$line   = self::cut( sanitize_textarea_field( $line ), 5000 ) . "\n";
		$result = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET internal_notes = CONCAT(COALESCE(internal_notes, ''), %s), updated_at = %s WHERE id = %d", $line, self::now(), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		self::flush_cache();
		return false !== $result && (int) $result > 0;
	}

	/* ------------------------------------------------------------------ formatting */

	/**
	 * Public reference, e.g. PR-00012.
	 *
	 * @param object $app Application row.
	 * @return string
	 */
	public static function reference( object $app ): string {
		return 'PR-' . str_pad( (string) (int) ( isset( $app->id ) ? $app->id : 0 ), 5, '0', STR_PAD_LEFT );
	}

	/**
	 * First and last name (falls back to the email).
	 *
	 * @param object $app Application row.
	 * @return string
	 */
	public static function full_name( object $app ): string {
		$name = trim( ( isset( $app->first_name ) ? (string) $app->first_name : '' ) . ' ' . ( isset( $app->last_name ) ? (string) $app->last_name : '' ) );
		return '' !== $name ? $name : ( isset( $app->email ) ? (string) $app->email : '' );
	}

	/**
	 * Roles saved before approval (decoded prev_roles).
	 *
	 * @param object $app Application row.
	 * @return string[]
	 */
	public static function prev_roles( object $app ): array {
		$roles = isset( $app->prev_roles ) ? json_decode( (string) $app->prev_roles, true ) : null;
		return is_array( $roles ) ? array_values( array_filter( array_map( 'sanitize_key', $roles ) ) ) : array();
	}

	/**
	 * Other submitted fields (decoded extra).
	 *
	 * @param object $app Application row.
	 * @return array
	 */
	public static function extra( object $app ): array {
		$extra = isset( $app->extra ) ? json_decode( (string) $app->extra, true ) : null;
		return is_array( $extra ) ? $extra : array();
	}

	/**
	 * Maps the design form's field names to columns. Column names are accepted too. Fields without a column
	 * (except agreed_to_terms, which becomes consent_at elsewhere) go into `extra` as JSON.
	 *
	 * @param array $fields Submitted fields (first_name, last_name, email, phone, practitioner_type, practice_name,
	 *                      practice_address, website, license_number, license_state, message, agreed_to_terms, ...).
	 * @return array Column => value.
	 */
	public static function map_fields( array $fields ): array {
		$map   = array(
			'first_name'        => 'first_name',
			'last_name'         => 'last_name',
			'email'             => 'email',
			'phone'             => 'phone',
			'practitioner_type' => 'profession',
			'profession'        => 'profession',
			'practice_name'     => 'business_name',
			'business_name'     => 'business_name',
			'practice_address'  => 'business_address',
			'business_address'  => 'business_address',
			'website'           => 'website',
			'license_number'    => 'license_number',
			'license_state'     => 'license_state',
			'message'           => 'message',
		);
		$skip  = array( 'agreed_to_terms', 'hp', 'nonce', 'form', 'ms', 'file', 'test' );
		$out   = array();
		$extra = array();
		foreach ( $fields as $key => $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$key = sanitize_key( (string) $key );
			if ( isset( $map[ $key ] ) ) {
				$out[ $map[ $key ] ] = trim( (string) $value );
			} elseif ( '' !== $key && ! in_array( $key, $skip, true ) && '' !== trim( (string) $value ) ) {
				$extra[ $key ] = self::cut( sanitize_textarea_field( (string) $value ), 2000 );
			}
		}
		$out['extra'] = $extra ? wp_json_encode( $extra ) : null;
		return $out;
	}
}
