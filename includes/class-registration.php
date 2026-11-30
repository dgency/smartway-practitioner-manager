<?php
/**
 * Practitioner application intake.
 *
 * The designed form on /practitioner-apply/ posts to the design plugin's REST route dxd/v1/form. For
 * practitioner applications that route calls smartway_pm_intake_validate() before it stores the submission
 * and smartway_pm_intake_store() after (bridge in the design plugin's plugin-forms.php). Both wrappers land here.
 *
 * All methods are static, so they work as SPM_Registration::validate() and as smartway_pm()->registration->validate().
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates and records practitioner applications.
 */
class SPM_Registration {

	/** Applications one connection may send per hour. */
	const RATE_LIMIT = 3;

	/**
	 * Whether init() already ran.
	 *
	 * @var bool
	 */
	private static $did_init = false;

	/**
	 * No hooks: the design plugin's route calls validate() and store() through the global wrappers.
	 *
	 * @return void
	 */
	public static function init() {
		if ( self::$did_init ) {
			return;
		}
		self::$did_init = true;
	}

	/**
	 * Practitioner types offered by the form (the chips' data-v values).
	 *
	 * @return string[]
	 */
	public static function practitioner_types() {
		return array(
			'Medical doctor (MD/DO)',
			'Naturopathic doctor (ND)',
			'Chiropractor (DC)',
			'Nurse practitioner (NP)',
			'Integrative / functional clinic',
			'Pharmacist',
			'Other licensed practitioner',
		);
	}

	/**
	 * The field names the form sends (design names), in the order they are stored.
	 *
	 * @return string[]
	 */
	public static function field_names() {
		return array( 'first_name', 'last_name', 'email', 'phone', 'practitioner_type', 'practice_name', 'practice_address', 'website', 'license_number', 'license_state', 'message', 'agreed_to_terms' );
	}

	/**
	 * Checks one application before anything is stored.
	 *
	 * @param array                $fields  Fields as the design route cleaned them (name => string).
	 * @param WP_REST_Request|null $request The REST request (honeypot "hp" and the uploaded "file").
	 * @return array|WP_Error Normalized fields (design names; empty optional fields left out; unknown fields kept),
	 *                        or WP_Error: spm_spam (silent), spm_rate 429, spm_invalid 422 (data 'field'),
	 *                        spm_exists 409, spm_pending 409, spm_approved 409.
	 */
	public static function validate( array $fields, $request = null ) {
		// Honeypot: the bridge answers {ok:true} so bots learn nothing.
		if ( '' !== trim( (string) self::param( $request, 'hp' ) ) ) {
			return new WP_Error( 'spm_spam', __( 'Spam.', 'smartway-practitioner-manager' ), array( 'status' => 200 ) );
		}

		if ( self::rate_count() >= self::RATE_LIMIT ) {
			return new WP_Error( 'spm_rate', __( 'Too many applications from this connection. Please try again later.', 'smartway-practitioner-manager' ), array( 'status' => 429 ) );
		}

		$user_id = get_current_user_id();
		$user    = $user_id ? get_userdata( $user_id ) : false;
		if ( $user_id && ! $user ) {
			$user_id = 0;
		}
		if ( $user ) {
			if ( self::is_staff( $user ) ) {
				return self::invalid( __( 'Staff accounts can’t apply.', 'smartway-practitioner-manager' ), '' );
			}
			// Signed in: the application always belongs to this account's email.
			$fields['email'] = (string) $user->user_email;
		}

		$clean = self::normalize( $fields, self::has_file( $request ) );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$email = $clean['email'];

		// A guest may never attach to, or change, an existing account.
		if ( ! $user && get_user_by( 'email', $email ) ) {
			return new WP_Error( 'spm_exists', __( 'This email already has an account. Sign in first, then send your application from the same page.', 'smartway-practitioner-manager' ), array( 'status' => 409 ) );
		}

		if ( $user && in_array( 'practitioner', (array) $user->roles, true ) ) {
			return self::duplicate( 'approved' );
		}
		if ( class_exists( 'SPM_Applications' ) ) {
			if ( $user ) {
				$mine = SPM_Applications::find_latest_by_user( (int) $user->ID );
				if ( is_object( $mine ) && isset( $mine->status ) && in_array( $mine->status, array( 'pending', 'approved' ), true ) ) {
					return self::duplicate( $mine->status );
				}
			}
			$open = SPM_Applications::find_open_by_email( $email );
			if ( is_object( $open ) && isset( $open->status ) && in_array( $open->status, array( 'pending', 'approved' ), true ) ) {
				if ( ! $user || (int) $open->user_id !== (int) $user->ID ) {
					// Signed out, or not this account's own application: answer exactly as for a new application, so the form never tells anyone whether an
					// email address has an application or what its status is. Nothing is stored and no email is sent.
					self::note_silent_duplicate( (int) $open->id );
					return new WP_Error( 'spm_silent', '', array( 'status' => 200 ) );
				}
				return self::duplicate( $open->status );
			}
		}

		return $clean;
	}

	/**
	 * Records an application that passed validate(): the application row (pending, source form), the
	 * events, the smartway_pm/application_created action, Email 1 (applicant) and Email 2 (admin recipients).
	 *
	 * @param int                  $submission_id The design plugin's dxd_submission post ID (0 when it was not stored).
	 * @param array                $fields        Normalized fields from validate().
	 * @param WP_REST_Request|null $request       The REST request.
	 * @param bool                 $has_file      Whether a license document was stored with the submission.
	 * @return int|WP_Error Application ID.
	 */
	public static function store( int $submission_id, array $fields, $request = null, bool $has_file = false ) {
		if ( ! class_exists( 'SPM_Applications' ) ) {
			return new WP_Error( 'spm_unavailable', __( 'The application store is not available.', 'smartway-practitioner-manager' ) );
		}
		unset( $request );

		$email = sanitize_email( (string) ( isset( $fields['email'] ) ? $fields['email'] : '' ) );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'spm_invalid', __( 'Enter a valid email address, like name@example.com.', 'smartway-practitioner-manager' ), array( 'status' => 422 ) );
		}

		$known = array_flip( self::field_names() );
		$extra = array();
		foreach ( $fields as $name => $value ) {
			if ( ! isset( $known[ $name ] ) && is_scalar( $value ) ) {
				$extra[ sanitize_key( (string) $name ) ] = mb_substr( sanitize_textarea_field( (string) $value ), 0, 500 );
			}
		}

		$now  = current_time( 'mysql', true );
		$data = array(
			'email'            => $email,
			'first_name'       => self::text( $fields, 'first_name', 100 ),
			'last_name'        => self::text( $fields, 'last_name', 100 ),
			'phone'            => self::text( $fields, 'phone', 40 ),
			'profession'       => self::text( $fields, 'practitioner_type', 120 ),
			'business_name'    => self::text( $fields, 'practice_name', 190 ),
			'business_address' => self::text( $fields, 'practice_address', 255 ),
			'website'          => mb_substr( esc_url_raw( (string) ( isset( $fields['website'] ) ? $fields['website'] : '' ), array( 'http', 'https' ) ), 0, 255 ),
			'license_number'   => self::text( $fields, 'license_number', 100 ),
			'license_state'    => self::text( $fields, 'license_state', 20 ),
			'message'          => mb_substr( sanitize_textarea_field( (string) ( isset( $fields['message'] ) ? $fields['message'] : '' ) ), 0, 2000 ),
			'has_document'     => $has_file ? 1 : 0,
			'extra'            => $extra ? wp_json_encode( $extra ) : null,
			'status'           => 'pending',
			'source'           => 'form',
			'flag'             => '',
		);
		if ( isset( $fields['agreed_to_terms'] ) && 'yes' === $fields['agreed_to_terms'] ) {
			$data['consent_at'] = $now;
		}
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			$data['user_id'] = $user_id;
		}
		if ( $submission_id > 0 ) {
			$data['submission_id'] = $submission_id;
		}

		$id = SPM_Applications::insert( $data );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$id = (int) $id;
		if ( $id <= 0 ) {
			return new WP_Error( 'spm_store', __( 'The application could not be saved.', 'smartway-practitioner-manager' ) );
		}

		self::rate_hit();

		if ( class_exists( 'SPM_Audit_Log' ) ) {
			$message = $has_file
				? __( 'Application submitted through the website form, with a license document.', 'smartway-practitioner-manager' )
				: __( 'Application submitted through the website form.', 'smartway-practitioner-manager' );
			SPM_Audit_Log::add( $id, 'submitted', $message, null, false );
			if ( $user_id > 0 ) {
				/* translators: %d: WordPress user ID */
				SPM_Audit_Log::add( $id, 'linked_account', sprintf( __( 'Sent while signed in, so it is linked to account #%d.', 'smartway-practitioner-manager' ), $user_id ), null, true );
			}
		}

		/**
		 * A practitioner application was recorded.
		 *
		 * @param int $id Application ID.
		 */
		do_action( 'smartway_pm/application_created', $id );

		if ( class_exists( 'SPM_Email_Manager' ) ) {
			SPM_Email_Manager::send( 'received', $id );
			SPM_Email_Manager::send( 'admin_new', $id );
		}

		return $id;
	}

	/**
	 * Applications counted for this connection in the current hour.
	 *
	 * @return int
	 */
	public static function rate_count() {
		$data = get_transient( self::rate_key() );
		if ( ! is_array( $data ) || ! isset( $data['n'], $data['t'] ) || time() - (int) $data['t'] >= HOUR_IN_SECONDS ) {
			return 0;
		}
		return (int) $data['n'];
	}

	/* ---------------------------------------------------------------------
	 * Internals
	 * ------------------------------------------------------------------- */

	/**
	 * Field checks and normalization.
	 *
	 * @param array $fields   Raw fields (design names).
	 * @param bool  $has_file Whether a document was uploaded.
	 * @return array|WP_Error
	 */
	private static function normalize( array $fields, bool $has_file ) {
		$raw = array();
		foreach ( $fields as $name => $value ) {
			if ( is_scalar( $value ) ) {
				$raw[ sanitize_key( (string) $name ) ] = trim( (string) $value );
			}
		}
		$get = function ( $key ) use ( $raw ) {
			return isset( $raw[ $key ] ) ? $raw[ $key ] : '';
		};

		// name => array( required message, label for length/line messages, max length ).
		$lines = array(
			'first_name'       => array( __( 'Enter your first name.', 'smartway-practitioner-manager' ), __( 'First name', 'smartway-practitioner-manager' ), 100 ),
			'last_name'        => array( __( 'Enter your last name.', 'smartway-practitioner-manager' ), __( 'Last name', 'smartway-practitioner-manager' ), 100 ),
			'email'            => array( __( 'Enter your email address.', 'smartway-practitioner-manager' ), __( 'Email', 'smartway-practitioner-manager' ), 190 ),
			'phone'            => array( __( 'Enter your phone number.', 'smartway-practitioner-manager' ), __( 'Phone', 'smartway-practitioner-manager' ), 40 ),
			'practitioner_type' => array( __( 'Choose your practitioner type.', 'smartway-practitioner-manager' ), __( 'Practitioner type', 'smartway-practitioner-manager' ), 120 ),
			'practice_name'    => array( __( 'Enter your practice or clinic name.', 'smartway-practitioner-manager' ), __( 'Practice name', 'smartway-practitioner-manager' ), 190 ),
			'practice_address' => array( __( 'Enter your practice address.', 'smartway-practitioner-manager' ), __( 'Practice address', 'smartway-practitioner-manager' ), 255 ),
			'website'          => array( '', __( 'Website', 'smartway-practitioner-manager' ), 255 ),
			'license_number'   => array( '', __( 'License number', 'smartway-practitioner-manager' ), 100 ),
			'license_state'    => array( '', __( 'Issuing state', 'smartway-practitioner-manager' ), 20 ),
		);

		$out = array();
		foreach ( $lines as $name => $rule ) {
			$value = $get( $name );
			// Single-line fields never contain line breaks (header-injection safety).
			if ( preg_match( '/[\r\n]/', $value ) ) {
				/* translators: %s: field label */
				return self::invalid( sprintf( __( 'Remove the line breaks from %s.', 'smartway-practitioner-manager' ), mb_strtolower( $rule[1] ) ), $name );
			}
			$value = trim( sanitize_text_field( wp_strip_all_tags( $value ) ) );
			if ( '' === $value ) {
				if ( '' !== $rule[0] ) {
					return self::invalid( $rule[0], $name );
				}
				continue;
			}
			if ( mb_strlen( $value ) > $rule[2] ) {
				/* translators: 1: field label, 2: maximum number of characters */
				return self::invalid( sprintf( __( '%1$s is too long (%2$d characters at most).', 'smartway-practitioner-manager' ), $rule[1], $rule[2] ), $name );
			}
			$out[ $name ] = $value;
		}

		// Email.
		$email = sanitize_email( $out['email'] );
		if ( ! is_email( $email ) || strtolower( $email ) !== strtolower( $out['email'] ) ) {
			return self::invalid( __( 'Enter a valid email address, like name@example.com.', 'smartway-practitioner-manager' ), 'email' );
		}
		$out['email'] = $email;

		// Phone: 7 to 20 digits once spaces, ( ) + . and - are removed.
		$digits = preg_replace( '/[\s()+.\-]/', '', $out['phone'] );
		if ( ! preg_match( '/^\d{7,20}$/', (string) $digits ) ) {
			return self::invalid( __( 'Enter a valid phone number.', 'smartway-practitioner-manager' ), 'phone' );
		}

		// Practitioner type: one of the chips.
		if ( ! in_array( $out['practitioner_type'], self::practitioner_types(), true ) ) {
			return self::invalid( __( 'Choose your practitioner type.', 'smartway-practitioner-manager' ), 'practitioner_type' );
		}

		// Website: optional; a plain domain gets https://.
		if ( isset( $out['website'] ) ) {
			$url = self::normalize_url( $out['website'] );
			if ( '' === $url ) {
				return self::invalid( __( 'Enter a valid website address, like https://yourclinic.com.', 'smartway-practitioner-manager' ), 'website' );
			}
			$out['website'] = $url;
		}

		if ( isset( $out['license_state'] ) ) {
			$out['license_state'] = strtoupper( $out['license_state'] );
		}

		// Message: optional, several lines allowed.
		$message = trim( sanitize_textarea_field( wp_strip_all_tags( $get( 'message' ) ) ) );
		if ( mb_strlen( $message ) > 2000 ) {
			/* translators: 1: field label, 2: maximum number of characters */
			return self::invalid( sprintf( __( '%1$s is too long (%2$d characters at most).', 'smartway-practitioner-manager' ), __( 'Your message', 'smartway-practitioner-manager' ), 2000 ), 'message' );
		}
		if ( '' !== $message ) {
			$out['message'] = $message;
		}

		if ( 'yes' !== strtolower( $get( 'agreed_to_terms' ) ) ) {
			return self::invalid( __( 'Please accept the practitioner terms.', 'smartway-practitioner-manager' ), 'agreed_to_terms' );
		}
		$out['agreed_to_terms'] = 'yes';

		// Something the team can verify.
		if ( empty( $out['license_number'] ) && empty( $out['website'] ) && ! $has_file ) {
			return self::invalid( __( 'Add your license number, practice website or a license document so we can verify you.', 'smartway-practitioner-manager' ), 'license_number' );
		}

		// Keep the stored order, then any other fields the route accepted (kept as they were, as the design stores them).
		$ordered = array();
		foreach ( self::field_names() as $name ) {
			if ( isset( $out[ $name ] ) ) {
				$ordered[ $name ] = $out[ $name ];
			}
		}
		$known = array_flip( self::field_names() );
		$kept  = 0;
		foreach ( $raw as $name => $value ) {
			if ( isset( $known[ $name ] ) || '' === $value || $kept >= 10 ) {
				continue;
			}
			$ordered[ $name ] = mb_substr( sanitize_textarea_field( wp_strip_all_tags( $value ) ), 0, 500 );
			++$kept;
		}
		return $ordered;
	}

	/**
	 * An http(s) URL, or '' when the value is not one.
	 *
	 * @param string $value Typed website.
	 * @return string
	 */
	private static function normalize_url( string $value ) {
		$value = trim( $value );
		if ( false === strpos( $value, '://' ) ) {
			$value = 'https://' . ltrim( $value, '/' );
		}
		if ( ! preg_match( '#^https?://#i', $value ) || false === filter_var( $value, FILTER_VALIDATE_URL ) ) {
			return '';
		}
		$host = (string) wp_parse_url( $value, PHP_URL_HOST );
		if ( '' === $host || false === strpos( $host, '.' ) ) {
			return '';
		}
		$url = esc_url_raw( $value, array( 'http', 'https' ) );
		return mb_strlen( $url ) <= 255 ? $url : '';
	}

	/**
	 * A sanitized single-line value, cut to a column's length.
	 *
	 * @param array  $fields Fields.
	 * @param string $key    Name.
	 * @param int    $max    Maximum characters.
	 * @return string
	 */
	private static function text( array $fields, string $key, int $max ) {
		$value = isset( $fields[ $key ] ) && is_scalar( $fields[ $key ] ) ? (string) $fields[ $key ] : '';
		return mb_substr( trim( sanitize_text_field( $value ) ), 0, $max );
	}

	/**
	 * spm_invalid (422) for one field.
	 *
	 * @param string $message Message shown to the applicant.
	 * @param string $field   Design field name ('' when no field applies).
	 * @return WP_Error
	 */
	private static function invalid( string $message, string $field ) {
		$data = array( 'status' => 422 );
		if ( '' !== $field ) {
			$data['field'] = $field;
		}
		return new WP_Error( 'spm_invalid', $message, $data );
	}

	/**
	 * Notes on an open application that a signed-out visitor sent the form again with its email (at most hourly).
	 *
	 * @param int $app_id Open application ID.
	 * @return void
	 */
	private static function note_silent_duplicate( int $app_id ) {
		if ( $app_id <= 0 || ! class_exists( 'SPM_Audit_Log' ) ) {
			return;
		}
		$key = 'spm_dup_' . $app_id;
		if ( get_transient( $key ) ) {
			return; // At most one note per application per hour.
		}
		set_transient( $key, 1, HOUR_IN_SECONDS );
		SPM_Audit_Log::add( $app_id, 'note', __( 'The application form was sent again, signed out, with this email while this record was open. Nothing new was created and no email was sent. The visitor saw the usual "application received" page.', 'smartway-practitioner-manager' ), null, true );
	}

	/**
	 * spm_pending / spm_approved (409): duplicate answer for a signed-in applicant (their own account, so the status may be shown).
	 *
	 * @param string $status pending | approved.
	 * @return WP_Error
	 */
	private static function duplicate( string $status ) {
		if ( 'approved' === $status ) {
			return new WP_Error( 'spm_approved', __( 'You already have a practitioner account. Sign in to see your wholesale prices.', 'smartway-practitioner-manager' ), array( 'status' => 409 ) );
		}
		return new WP_Error( 'spm_pending', __( 'We already have your application and our team is reviewing it.', 'smartway-practitioner-manager' ), array( 'status' => 409 ) );
	}

	/**
	 * Staff: anyone who can edit posts, or the design plugin's dxd_is_staff().
	 *
	 * @param WP_User $user User loaded with get_userdata().
	 * @return bool
	 */
	private static function is_staff( WP_User $user ) {
		if ( user_can( $user, 'edit_posts' ) ) {
			return true;
		}
		return function_exists( 'dxd_is_staff' ) && dxd_is_staff( $user );
	}

	/**
	 * A request parameter, from a WP_REST_Request or an array.
	 *
	 * @param WP_REST_Request|array|null $request Request.
	 * @param string                     $key     Parameter.
	 * @return string
	 */
	private static function param( $request, string $key ) {
		if ( $request instanceof WP_REST_Request ) {
			$value = $request->get_param( $key );
		} elseif ( is_array( $request ) && isset( $request[ $key ] ) ) {
			$value = $request[ $key ];
		} else {
			$value = '';
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Whether the request carries an uploaded file named "file".
	 *
	 * @param WP_REST_Request|null $request Request.
	 * @return bool
	 */
	private static function has_file( $request ) {
		if ( ! $request instanceof WP_REST_Request ) {
			return false;
		}
		$files = $request->get_file_params();
		$file  = isset( $files['file'] ) && is_array( $files['file'] ) ? $files['file'] : null;
		return $file && ! empty( $file['tmp_name'] ) && ( ! isset( $file['error'] ) || UPLOAD_ERR_OK === (int) $file['error'] ) && ! empty( $file['size'] );
	}

	/**
	 * Transient key for this connection.
	 *
	 * @return string
	 */
	private static function rate_key() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return 'spm_rl_' . md5( $ip );
	}

	/**
	 * Counts one stored application for this connection (window of one hour from the first).
	 *
	 * @return void
	 */
	private static function rate_hit() {
		$key  = self::rate_key();
		$data = get_transient( $key );
		$now  = time();
		if ( ! is_array( $data ) || ! isset( $data['n'], $data['t'] ) || $now - (int) $data['t'] >= HOUR_IN_SECONDS ) {
			$data = array(
				'n' => 0,
				't' => $now,
			);
		}
		$data['n'] = (int) $data['n'] + 1;
		set_transient( $key, $data, max( 60, HOUR_IN_SECONDS - ( $now - (int) $data['t'] ) ) );
	}
}
