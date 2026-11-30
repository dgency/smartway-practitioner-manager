<?php
/**
 * Practitioner emails: received (applicant), admin notice, approved, declined.
 *
 * Sends through the design plugin's branded sender (dxd_mail_send) when it is available, otherwise through
 * wp_mail() with a small inline-styled frame. One recipient per call. Every send is recorded on the
 * application (notify_status / notify_type) and in the audit log.
 *
 * All methods are static, so they work as SPM_Email_Manager::send() and as smartway_pm()->emails->send().
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds, previews and sends the four practitioner emails.
 */
class SPM_Email_Manager {

	/**
	 * Whether init() already ran.
	 *
	 * @var bool
	 */
	private static $did_init = false;

	/**
	 * Why the last send() returned false ('' after a successful send).
	 *
	 * @var string
	 */
	private static $last_error = '';

	/**
	 * Nothing to hook today: sending is triggered by SPM_Registration and SPM_Approval.
	 * Kept so every service has the same life cycle.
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
	 * The email types this class knows, with a label for admin screens.
	 *
	 * @return array type => label.
	 */
	public static function types() {
		return array(
			'received'  => __( 'Application received (to the applicant)', 'smartway-practitioner-manager' ),
			'admin_new' => __( 'New application (to the admin recipients)', 'smartway-practitioner-manager' ),
			'approved'  => __( 'Application approved (to the applicant)', 'smartway-practitioner-manager' ),
			'declined'  => __( 'Application declined (to the applicant)', 'smartway-practitioner-manager' ),
		);
	}

	/**
	 * Brand name shown to customers (option spm_brand, default "Detoxamin"), on one line.
	 *
	 * @return string
	 */
	public static function brand() {
		$brand = trim( preg_replace( '/[\r\n\t]+/', ' ', (string) get_option( 'spm_brand', 'Detoxamin' ) ) );
		return '' !== $brand ? $brand : 'Detoxamin';
	}

	/**
	 * Admin notification recipients: option spm_admin_recipients (comma separated string or array),
	 * default admin_email, then the smartway_pm/admin_recipients filter. Valid, unique addresses only.
	 *
	 * @return string[]
	 */
	public static function admin_recipients() {
		$raw = get_option( 'spm_admin_recipients', '' );
		if ( is_array( $raw ) ) {
			$list = $raw;
		} else {
			$list = preg_split( '/[\s,;]+/', (string) $raw );
		}
		$list = array_filter( array_map( 'trim', (array) $list ) );
		if ( empty( $list ) ) {
			$list = array( (string) get_option( 'admin_email' ) );
		}
		$list = (array) apply_filters( 'smartway_pm/admin_recipients', $list );
		$out  = array();
		foreach ( $list as $email ) {
			$email = sanitize_email( (string) $email );
			if ( is_email( $email ) ) {
				$out[ strtolower( $email ) ] = $email;
			}
		}
		return array_values( $out );
	}

	/**
	 * Why the last send failed ('' when it went out).
	 *
	 * @return string
	 */
	public static function last_error() {
		return self::$last_error;
	}

	/* ---------------------------------------------------------------------
	 * Rendering
	 * ------------------------------------------------------------------- */

	/**
	 * Builds one email without sending it. Used by send() and by the admin preview tab.
	 *
	 * @param string $type received | admin_new | approved | declined.
	 * @param object $app  Application row (see SPM_Applications::get()).
	 * @param array  $args approved: 'link' (string, set-password or sign-in URL), 'created' (bool, account made by the approval).
	 *                     declined: 'reason' (string, overrides the stored public_reason).
	 * @return array 'subject', 'heading', 'html' (inner HTML), 'text' (plain text), 'meta' (for dxd_mail_send);
	 *               an empty array for an unknown type.
	 */
	public static function render( string $type, object $app, array $args = array() ) {
		$copy = self::copy( $type, $app, $args );
		if ( empty( $copy ) ) {
			return array();
		}
		$html  = self::load_template( $type, $copy, $app, $args );
		$parts = array(
			'subject' => self::one_line( $copy['subject'] ),
			'heading' => self::one_line( $copy['heading'] ),
			'html'    => $html,
			'text'    => self::text_from_copy( $copy ),
			'meta'    => $copy['meta'],
		);

		/**
		 * Filters a rendered practitioner email before it is sent or previewed.
		 *
		 * @param array  $parts 'subject', 'heading', 'html', 'text', 'meta'.
		 * @param string $type  received | admin_new | approved | declined.
		 * @param object $app   Application row.
		 */
		$parts = apply_filters( 'smartway_pm/email_args', $parts, $type, $app );
		$parts = is_array( $parts ) ? $parts : array();

		return array(
			'subject' => self::one_line( isset( $parts['subject'] ) ? $parts['subject'] : '' ),
			'heading' => self::one_line( isset( $parts['heading'] ) ? $parts['heading'] : '' ),
			'html'    => isset( $parts['html'] ) ? (string) $parts['html'] : '',
			'text'    => isset( $parts['text'] ) ? (string) $parts['text'] : '',
			'meta'    => isset( $parts['meta'] ) && is_array( $parts['meta'] ) ? $parts['meta'] : array(),
		);
	}

	/**
	 * Plain-text version of one email (the same copy as the HTML).
	 *
	 * @param string $type Email type.
	 * @param object $app  Application row.
	 * @param array  $args See render().
	 * @return string
	 */
	public static function text( string $type, object $app, array $args = array() ) {
		$copy = self::copy( $type, $app, $args );
		return empty( $copy ) ? '' : self::text_from_copy( $copy );
	}

	/**
	 * The full email document for a preview. Never sends anything.
	 * With the design plugin: dxd_mail_html() (the real frame); otherwise this class's fallback frame.
	 *
	 * @param string      $type Email type.
	 * @param object|null $app  Application row; null uses sample_application().
	 * @param array       $args See render(). Previews of 'approved' get a sample link when none is given.
	 * @return string '' for an unknown type.
	 */
	public static function preview( string $type, $app = null, array $args = array() ) {
		$app = is_object( $app ) ? $app : self::sample_application();
		if ( 'approved' === $type && empty( $args['link'] ) ) {
			$created         = isset( $args['created'] ) ? (bool) $args['created'] : true;
			$args['created'] = $created;
			$args['link']    = $created ? add_query_arg( array( 'key' => 'preview', 'login' => 'preview' ), home_url( '/practitioner-welcome/' ) ) : self::account_url();
		}
		if ( 'declined' === $type && ! isset( $args['reason'] ) && '' === trim( (string) ( isset( $app->public_reason ) ? $app->public_reason : '' ) ) ) {
			$args['reason'] = __( 'We could not verify your license with the details provided.', 'smartway-practitioner-manager' );
		}
		$parts = self::render( $type, $app, $args );
		if ( empty( $parts ) ) {
			return '';
		}
		if ( function_exists( 'dxd_mail_html' ) ) {
			return (string) dxd_mail_html( $parts['heading'], $parts['html'], $parts['meta'] );
		}
		return self::fallback_document( $parts['heading'], $parts['html'], $parts['meta'] );
	}

	/**
	 * A made-up application for previews (never stored).
	 *
	 * @return object
	 */
	public static function sample_application() {
		$now = current_time( 'mysql', true );
		return (object) array(
			'id'               => 12,
			'user_id'          => 0,
			'submission_id'    => 0,
			'email'            => 'jane.doe@example.com',
			'first_name'       => 'Jane',
			'last_name'        => 'Doe',
			'phone'            => '(555) 010-2030',
			'profession'       => 'Naturopathic doctor (ND)',
			'business_name'    => 'Riverside Wellness Clinic',
			'business_address' => '100 Main Street, Springfield, IL 62701',
			'website'          => 'https://example.com',
			'license_number'   => 'ND-123456',
			'license_state'    => 'IL',
			'message'          => '',
			'has_document'     => 1,
			'extra'            => null,
			'status'           => 'pending',
			'source'           => 'form',
			'flag'             => '',
			'consent_at'       => $now,
			'submitted_at'     => $now,
			'updated_at'       => $now,
			'reviewed_by'      => null,
			'reviewed_at'      => null,
			'public_reason'    => '',
			'internal_notes'   => '',
			'notify_status'    => '',
			'notify_type'      => '',
			'prev_roles'       => null,
		);
	}

	/* ---------------------------------------------------------------------
	 * Sending
	 * ------------------------------------------------------------------- */

	/**
	 * Renders and sends one email, one recipient per call, and records the result.
	 *
	 * Applicant emails (received, approved, declined) update the application's notify_status
	 * ('sent' | 'failed' | 'not_sent') and notify_type, and add an event notification_sent or notification_failed.
	 * admin_new goes to every admin recipient separately and only adds events (the notify fields describe what
	 * the applicant was sent).
	 *
	 * @param string     $type received | admin_new | approved | declined.
	 * @param object|int $app  Application row or ID.
	 * @param array      $args See render(); plus 'record' (bool, default true) to skip recording, 'to' (string)
	 *                         to override the applicant address (applicant types only).
	 * @return bool True when every recipient's mail was accepted.
	 */
	public static function send( string $type, $app, array $args = array() ) {
		self::$last_error = '';
		$app              = self::resolve( $app );
		if ( ! $app ) {
			self::$last_error = __( 'The application was not found.', 'smartway-practitioner-manager' );
			return false;
		}
		$parts = self::render( $type, $app, $args );
		if ( empty( $parts ) ) {
			self::$last_error = __( 'Unknown email type.', 'smartway-practitioner-manager' );
			return false;
		}
		$record = ! isset( $args['record'] ) || (bool) $args['record'];

		if ( 'admin_new' === $type ) {
			$recipients = self::admin_recipients();
			$headers    = array();
			$reply      = sanitize_email( (string) self::field( $app, 'email' ) );
			if ( is_email( $reply ) ) {
				$headers[] = 'Reply-To: ' . $reply;
			}
		} else {
			$to         = isset( $args['to'] ) ? (string) $args['to'] : (string) self::field( $app, 'email' );
			$recipients = array( sanitize_email( $to ) );
			$headers    = array();
		}

		$recipients = array_values( array_filter( $recipients, 'is_email' ) );
		if ( empty( $recipients ) ) {
			self::$last_error = __( 'There is no valid email address to send to.', 'smartway-practitioner-manager' );
			if ( $record ) {
				self::record( $app, $type, '', false, false );
			}
			return false;
		}

		$all    = true;
		$errors = array();
		foreach ( $recipients as $to ) {
			$failed = false;
			$why    = '';
			$ok     = self::deliver( $to, $parts, $headers, $failed, $why );
			if ( ! $ok ) {
				$all      = false;
				$errors[] = $why;
			}
			if ( $record ) {
				self::record( $app, $type, $to, $ok, $failed, $why );
			}
		}
		self::$last_error = $all ? '' : implode( ' ', array_unique( array_filter( $errors ) ) );
		return $all;
	}

	/**
	 * Email 1: "We’ve received your practitioner application" to the applicant.
	 *
	 * @param object|int $app  Application row or ID.
	 * @param array      $args See send().
	 * @return bool
	 */
	public static function send_received( $app, $args = array() ) {
		return self::send( 'received', $app, is_array( $args ) ? $args : array() );
	}

	/**
	 * Email 2: new application notice to every admin recipient.
	 *
	 * @param object|int $app  Application row or ID.
	 * @param array      $args See send().
	 * @return bool
	 */
	public static function send_admin_new( $app, $args = array() ) {
		return self::send( 'admin_new', $app, is_array( $args ) ? $args : array() );
	}

	/**
	 * Email 3: application approved.
	 * Accepts send_approved( $app, array( 'link' => …, 'created' => … ) ) or send_approved( $app, $link, $created ).
	 *
	 * @param object|int   $app     Application row or ID.
	 * @param array|string $link    Args array (link, created), or the set-password link (new account) / sign-in URL ('' = My Account).
	 * @param bool|null    $created True when the approval created the account (null = read user meta dxd_pro_existing).
	 * @return bool
	 */
	public static function send_approved( $app, $link = '', $created = null ) {
		$args = is_array( $link ) ? $link : array( 'link' => (string) $link );
		if ( null !== $created ) {
			$args['created'] = (bool) $created;
		}
		return self::send( 'approved', $app, $args );
	}

	/**
	 * Email 4: application declined (never contains internal notes).
	 * Accepts send_declined( $app ), send_declined( $app, 'reason' ) or send_declined( $app, array( 'reason' => … ) ).
	 *
	 * @param object|int        $app    Application row or ID.
	 * @param array|string|null $reason Public reason; null uses the stored public_reason.
	 * @return bool
	 */
	public static function send_declined( $app, $reason = null ) {
		if ( is_array( $reason ) ) {
			$args = $reason;
		} else {
			$args = null !== $reason ? array( 'reason' => (string) $reason ) : array();
		}
		return self::send( 'declined', $app, $args );
	}

	/* ---------------------------------------------------------------------
	 * Small HTML helpers (design plugin when present, inline fallback otherwise)
	 * ------------------------------------------------------------------- */

	/**
	 * A button: dxd_mail_button() (lime | ink | white) or a lime pill link.
	 *
	 * @param string $label   Button text (escaped here).
	 * @param string $url     Link (escaped here).
	 * @param string $variant lime | ink | white.
	 * @return string '' without label or URL.
	 */
	public static function button( string $label, string $url, string $variant = 'lime' ) {
		if ( '' === trim( $label ) || '' === trim( $url ) ) {
			return '';
		}
		if ( function_exists( 'dxd_mail_button' ) ) {
			return (string) dxd_mail_button( $label, $url, $variant );
		}
		return '<p style="margin:8px 0 24px;"><a href="' . esc_url( $url ) . '" target="_blank" style="display:inline-block;background-color:#d9f26a;color:#0b1b3a;border-radius:999px;padding:14px 24px;font-size:16px;line-height:20px;font-weight:500;text-decoration:none;">' . esc_html( $label ) . ' &rarr;</a></p>';
	}

	/**
	 * An info card: dxd_mail_card() or a bordered table. Rows are array( label, value_html ).
	 *
	 * @param array $rows Rows; labels are escaped, values are HTML (passed through wp_kses_post).
	 * @return string
	 */
	public static function card( array $rows ) {
		if ( function_exists( 'dxd_mail_card' ) ) {
			return (string) dxd_mail_card( $rows );
		}
		$out = '';
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$label = (string) ( isset( $row[0] ) ? $row[0] : '' );
			$value = (string) ( isset( $row[1] ) ? $row[1] : '' );
			if ( '' === trim( $label ) && '' === trim( $value ) ) {
				continue;
			}
			$out .= '<tr><td style="padding:12px 18px;' . ( '' !== $out ? 'border-top:1px solid #e3e1d9;' : '' ) . '">'
				. ( '' !== trim( $label ) ? '<div style="margin:0 0 2px;font-size:13px;line-height:18px;color:#4b5567;">' . esc_html( $label ) . '</div>' : '' )
				. '<div style="margin:0;font-size:15px;line-height:22px;color:#0b1b3a;">' . str_replace( array( "\r\n", "\r", "\n" ), ' ', wp_kses_post( $value ) ) . '</div></td></tr>';
		}
		if ( '' === $out ) {
			return '';
		}
		return '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:separate;border-spacing:0;border:1px solid #e3e1d9;border-radius:20px;background-color:#ffffff;margin:0 0 24px;">' . $out . '</table>';
	}

	/**
	 * A plain first name for "Hi {name},": the first word, letters with an inner apostrophe or hyphen,
	 * at most 30 characters. Anything else (links, domains, digits, @) gives '' so the caller writes "there".
	 * Same rule as the design plugin's dxd_form_greeting_name(): the address of an applicant is unverified,
	 * so these emails never repeat other text the applicant typed.
	 *
	 * @param string $raw Typed first name.
	 * @return string
	 */
	public static function greeting_name( string $raw ) {
		$parts = preg_split( '/\s+/u', trim( $raw ) );
		$first = is_array( $parts ) ? rtrim( (string) $parts[0], '.,;:!?' ) : '';
		if ( '' === $first || mb_strlen( $first ) > 30 || ! preg_match( '/^\p{L}[\p{L}\p{M}]*(?:[\'’-]\p{L}[\p{L}\p{M}]*)*$/u', $first ) ) {
			return '';
		}
		return $first;
	}

	/* ---------------------------------------------------------------------
	 * Internals
	 * ------------------------------------------------------------------- */

	/**
	 * The words of one email, shared by the HTML templates and the plain-text builder.
	 *
	 * @param string $type Email type.
	 * @param object $app  Application row.
	 * @param array  $args See render().
	 * @return array Empty for an unknown type. Keys: subject, heading, meta, hello, intro (string[]),
	 *               card (array of array( label, plain value, html value )), button (array label/url/variant or null),
	 *               note, outro (string[]), signoff.
	 */
	private static function copy( string $type, object $app, array $args ) {
		$brand   = self::brand();
		$first   = self::greeting_name( (string) self::field( $app, 'first_name' ) );
		$hello   = sprintf( /* translators: %s: first name, or "there" */ __( 'Hi %s,', 'smartway-practitioner-manager' ), '' !== $first ? $first : __( 'there', 'smartway-practitioner-manager' ) );
		$signoff = sprintf( /* translators: %s: brand name */ __( 'The %s Team', 'smartway-practitioner-manager' ), $brand );
		$base    = array(
			'subject' => '',
			'heading' => '',
			'meta'    => array(),
			'hello'   => $hello,
			'intro'   => array(),
			'card'    => array(),
			'button'  => null,
			'note'    => '',
			'outro'   => array(),
			'signoff' => $signoff,
		);

		switch ( $type ) {
			case 'received':
				$pending = __( 'Pending review', 'smartway-practitioner-manager' );
				return array_merge(
					$base,
					array(
						/* translators: %s: brand name */
						'subject' => sprintf( __( 'We’ve Received Your Practitioner Application | %s', 'smartway-practitioner-manager' ), $brand ),
						'heading' => __( 'Thank You for Your Application', 'smartway-practitioner-manager' ),
						'meta'    => array(
							'admin'        => false,
							'eyebrow'      => __( 'Practitioner application', 'smartway-practitioner-manager' ),
							'status_label' => $pending,
							'status_tone'  => 'butter',
							'preheader'    => __( 'Our team will review your information and email you once a decision has been made.', 'smartway-practitioner-manager' ),
						),
						'intro'   => array(
							/* translators: %s: brand name */
							sprintf( __( 'Thank you for applying to become a %s practitioner.', 'smartway-practitioner-manager' ), $brand ),
							__( 'We have successfully received your application, and our team will review your information.', 'smartway-practitioner-manager' ),
							__( 'You will receive another email once a decision has been made.', 'smartway-practitioner-manager' ),
						),
						'card'    => array( array( __( 'Application status', 'smartway-practitioner-manager' ), $pending, esc_html( $pending ) ) ),
						'outro'   => array(
							/* translators: %s: brand name */
							sprintf( __( 'Thank you for your interest in %s.', 'smartway-practitioner-manager' ), $brand ),
						),
					)
				);

			case 'admin_new':
				$name    = self::full_name( $app );
				$email   = sanitize_email( (string) self::field( $app, 'email' ) );
				$website = esc_url_raw( (string) self::field( $app, 'website' ), array( 'http', 'https' ) );
				$lic     = trim( (string) self::field( $app, 'license_number' ) );
				$state   = trim( (string) self::field( $app, 'license_state' ) );
				$license = trim( $lic . ( '' !== $lic && '' !== $state ? ' · ' : '' ) . $state );
				$doc     = (int) self::field( $app, 'has_document' ) ? __( 'Yes', 'smartway-practitioner-manager' ) : __( 'No', 'smartway-practitioner-manager' );
				$ref     = self::reference( $app );
				$when    = self::site_time( (string) self::field( $app, 'submitted_at' ) );
				$status  = __( 'Pending', 'smartway-practitioner-manager' );
				$plain   = array(
					array( __( 'Name', 'smartway-practitioner-manager' ), $name, 'text' ),
					array( __( 'Email', 'smartway-practitioner-manager' ), $email, 'email' ),
					array( __( 'Phone', 'smartway-practitioner-manager' ), (string) self::field( $app, 'phone' ), 'text' ),
					array( __( 'Profession', 'smartway-practitioner-manager' ), (string) self::field( $app, 'profession' ), 'text' ),
					array( __( 'Practice name', 'smartway-practitioner-manager' ), (string) self::field( $app, 'business_name' ), 'text' ),
					array( __( 'Practice address', 'smartway-practitioner-manager' ), (string) self::field( $app, 'business_address' ), 'text' ),
					array( __( 'Website', 'smartway-practitioner-manager' ), $website, 'url' ),
					array( __( 'License number and state', 'smartway-practitioner-manager' ), $license, 'text' ),
					array( __( 'Document attached', 'smartway-practitioner-manager' ), $doc, 'text' ),
					array( __( 'Reference', 'smartway-practitioner-manager' ), $ref, 'text' ),
					array( __( 'Submitted', 'smartway-practitioner-manager' ), $when, 'text' ),
					array( __( 'Status', 'smartway-practitioner-manager' ), $status, 'text' ),
				);
				$card    = array();
				foreach ( $plain as $row ) {
					$value = self::one_line( $row[1] );
					if ( '' === $value ) {
						$value = '–';
						$html  = '&ndash;';
					} elseif ( 'email' === $row[2] && is_email( $value ) ) {
						$html = '<a href="' . esc_url( 'mailto:' . $value ) . '">' . esc_html( $value ) . '</a>';
					} elseif ( 'url' === $row[2] ) {
						$html = '<a href="' . esc_url( $value ) . '" target="_blank" rel="noopener">' . esc_html( $value ) . '</a>';
					} else {
						$html = esc_html( $value );
					}
					$card[] = array( $row[0], $value, $html );
				}
				return array_merge(
					$base,
					array(
						/* translators: %s: applicant's full name */
						'subject' => sprintf( __( 'New Practitioner Application — %s', 'smartway-practitioner-manager' ), '' !== $name ? $name : $email ),
						'heading' => __( 'New Practitioner Application Received', 'smartway-practitioner-manager' ),
						'meta'    => array(
							'admin'        => true,
							'eyebrow'      => __( 'Practitioner application', 'smartway-practitioner-manager' ),
							'status_label' => $status,
							'status_tone'  => 'butter',
							/* translators: %s: applicant's email address */
							'preheader'    => is_email( $email ) ? sprintf( __( 'From %s', 'smartway-practitioner-manager' ), $email ) : __( 'A new practitioner application is waiting for review.', 'smartway-practitioner-manager' ),
						),
						'hello'   => '',
						'intro'   => array( __( 'A new practitioner application is waiting for review. Check the details, then approve or decline it in WordPress.', 'smartway-practitioner-manager' ) ),
						'card'    => $card,
						'button'  => array(
							'label'   => __( 'Review Application', 'smartway-practitioner-manager' ),
							'url'     => admin_url( 'admin.php?page=spm-practitioners&action=view&id=' . (int) self::field( $app, 'id' ) ),
							'variant' => 'lime',
						),
						'signoff' => '',
					)
				);

			case 'approved':
				$created = isset( $args['created'] ) ? (bool) $args['created'] : self::account_was_created( $app );
				$link    = isset( $args['link'] ) ? trim( (string) $args['link'] ) : '';
				$note    = '';
				if ( $created ) {
					$label = __( 'Set Your Password', 'smartway-practitioner-manager' );
					if ( '' !== $link ) {
						$note = __( 'This link works once and expires after 24 hours.', 'smartway-practitioner-manager' );
					} else {
						$link = function_exists( 'wc_lostpassword_url' ) ? wc_lostpassword_url() : wp_lostpassword_url();
					}
				} else {
					$label = __( 'Sign In to Your Account', 'smartway-practitioner-manager' );
					$link  = '' !== $link ? $link : self::account_url();
				}
				return array_merge(
					$base,
					array(
						/* translators: %s: brand name */
						'subject' => sprintf( __( 'Your Practitioner Account Has Been Approved | %s', 'smartway-practitioner-manager' ), $brand ),
						/* translators: %s: brand name */
						'heading' => sprintf( __( 'Welcome to %s!', 'smartway-practitioner-manager' ), $brand ),
						'meta'    => array(
							'admin'        => false,
							'eyebrow'      => __( 'Practitioner account', 'smartway-practitioner-manager' ),
							'status_label' => __( 'Approved', 'smartway-practitioner-manager' ),
							'status_tone'  => 'lime',
							'preheader'    => $created && '' !== $note ? __( 'Set your password to sign in. The link works once and expires after 24 hours.', 'smartway-practitioner-manager' ) : __( 'Your practitioner application has been approved.', 'smartway-practitioner-manager' ),
						),
						'intro'   => array(
							__( 'We’re pleased to let you know that your practitioner application has been approved.', 'smartway-practitioner-manager' ),
							/* translators: %s: brand name */
							sprintf( __( 'You can now sign in to your %s practitioner account and access the features available to approved practitioners.', 'smartway-practitioner-manager' ), $brand ),
						),
						'button'  => array(
							'label'   => $label,
							'url'     => $link,
							'variant' => 'lime',
						),
						'note'    => $note,
						'outro'   => array(
							/* translators: %s: brand name */
							sprintf( __( 'Thank you for joining %s.', 'smartway-practitioner-manager' ), $brand ),
						),
					)
				);

			case 'declined':
				$reason = isset( $args['reason'] ) ? (string) $args['reason'] : (string) self::field( $app, 'public_reason' );
				$reason = trim( preg_replace( "/(?:\r\n|\r|\n)(?:[ \t]*(?:\r\n|\r|\n))+/", "\n", sanitize_textarea_field( $reason ) ) );
				$card   = array();
				if ( '' !== $reason ) {
					$card[] = array( __( 'Reason', 'smartway-practitioner-manager' ), $reason, str_replace( array( "\r\n", "\r", "\n" ), '', nl2br( esc_html( $reason ) ) ) );
				}
				return array_merge(
					$base,
					array(
						/* translators: %s: brand name */
						'subject' => sprintf( __( 'Update on Your Practitioner Application | %s', 'smartway-practitioner-manager' ), $brand ),
						'heading' => __( 'Your Application Status', 'smartway-practitioner-manager' ),
						'meta'    => array(
							'admin'        => false,
							'eyebrow'      => __( 'Practitioner application', 'smartway-practitioner-manager' ),
							'status_label' => __( 'Not approved', 'smartway-practitioner-manager' ),
							'status_tone'  => 'red',
							'preheader'    => __( 'An update on your practitioner application.', 'smartway-practitioner-manager' ),
						),
						'intro'   => array(
							/* translators: %s: brand name */
							sprintf( __( 'Thank you for your interest in becoming a %s practitioner.', 'smartway-practitioner-manager' ), $brand ),
							__( 'After reviewing your application, we are unable to approve it at this time.', 'smartway-practitioner-manager' ),
						),
						'card'    => $card,
						'outro'   => array(
							__( 'If you have any questions or would like further information, please contact our support team.', 'smartway-practitioner-manager' ),
							__( 'Thank you for your understanding.', 'smartway-practitioner-manager' ),
						),
					)
				);
		}
		return array();
	}

	/**
	 * Runs templates/emails/{type}.php (a theme can override it in smartway-practitioner-manager/emails/{type}.php).
	 * The template returns the inner HTML; it gets $copy, $app, $args and $brand.
	 *
	 * @param string $type Email type.
	 * @param array  $copy See copy().
	 * @param object $app  Application row.
	 * @param array  $args Render args.
	 * @return string
	 */
	private static function load_template( string $type, array $copy, object $app, array $args ) {
		$files = array(
			'received'  => 'received.php',
			'admin_new' => 'admin-new.php',
			'approved'  => 'approved.php',
			'declined'  => 'declined.php',
		);
		if ( ! isset( $files[ $type ] ) ) {
			return '';
		}
		$file  = self::template_file( 'emails/' . $files[ $type ] );
		$brand = self::brand();
		if ( '' === $file ) {
			return '';
		}
		$html = include $file;
		return is_string( $html ) ? $html : '';
	}

	/**
	 * Absolute path of a template: the theme's copy first, then the plugin's.
	 *
	 * @param string $relative Path below templates/, e.g. emails/received.php.
	 * @return string '' when missing.
	 */
	private static function template_file( string $relative ) {
		$theme = locate_template( array( 'smartway-practitioner-manager/' . $relative ) );
		if ( $theme ) {
			return $theme;
		}
		$base = defined( 'SPM_DIR' ) ? trailingslashit( SPM_DIR ) : trailingslashit( dirname( __DIR__ ) );
		$file = $base . 'templates/' . $relative;
		return is_readable( $file ) ? $file : '';
	}

	/**
	 * Plain text built from the same copy as the HTML.
	 *
	 * @param array $copy See copy().
	 * @return string
	 */
	private static function text_from_copy( array $copy ) {
		$blocks = array();
		if ( '' !== $copy['hello'] ) {
			$blocks[] = $copy['hello'];
		}
		foreach ( $copy['intro'] as $line ) {
			$blocks[] = $line;
		}
		if ( ! empty( $copy['card'] ) ) {
			$rows = array();
			foreach ( $copy['card'] as $row ) {
				$rows[] = $row[0] . ': ' . $row[1];
			}
			$blocks[] = implode( "\n", $rows );
		}
		if ( ! empty( $copy['button']['url'] ) ) {
			$blocks[] = $copy['button']['label'] . ': ' . $copy['button']['url'] . ( '' !== $copy['note'] ? "\n" . $copy['note'] : '' );
		}
		foreach ( $copy['outro'] as $line ) {
			$blocks[] = $line;
		}
		if ( '' !== $copy['signoff'] ) {
			$blocks[] = $copy['signoff'];
		}
		return wp_specialchars_decode( implode( "\n\n", $blocks ), ENT_QUOTES );
	}

	/**
	 * Sends one rendered email to one address.
	 *
	 * @param string $to      Recipient.
	 * @param array  $parts   From render().
	 * @param array  $headers Extra header lines.
	 * @param bool   $failed  Set to true when the mailer reported an error (wp_mail_failed).
	 * @param string $why     Set to a reason when the send returns false.
	 * @return bool
	 */
	private static function deliver( string $to, array $parts, array $headers, &$failed, &$why ) {
		$failed  = false;
		$why     = '';
		$error   = null;
		$catch   = function ( $e ) use ( &$error ) {
			$error = $e;
		};
		$text    = (string) $parts['text'];
		$alt     = null;
		$alt     = function ( $phpmailer ) use ( $text, &$alt ) {
			remove_action( 'phpmailer_init', $alt, 999 );
			if ( is_object( $phpmailer ) && '' !== $text && isset( $phpmailer->ContentType ) && 'text/html' === $phpmailer->ContentType ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName
				$phpmailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
			}
		};
		$subject = self::one_line( $parts['subject'] );
		$sent    = false;

		add_action( 'wp_mail_failed', $catch );
		add_action( 'phpmailer_init', $alt, 999 );
		try {
			if ( function_exists( 'dxd_mail_send' ) ) {
				$sent = (bool) dxd_mail_send( $to, $subject, $parts['heading'], $parts['html'], array_merge( $headers, array( 'Content-Type: text/html; charset=UTF-8' ) ), $parts['meta'] );
			} else {
				$headers[] = 'Content-Type: text/html; charset=UTF-8';
				$sent      = (bool) wp_mail( $to, $subject, self::fallback_document( $parts['heading'], $parts['html'], $parts['meta'] ), $headers );
			}
		} catch ( \Throwable $e ) {
			$sent = false;
			$why  = $e->getMessage();
		} finally {
			remove_action( 'wp_mail_failed', $catch );
			remove_action( 'phpmailer_init', $alt, 999 );
		}

		if ( ! $sent ) {
			if ( $error instanceof WP_Error ) {
				$failed = true;
				$why    = $error->get_error_message();
			} elseif ( '' === $why ) {
				$why = function_exists( 'dxd_is_staging' ) && dxd_is_staging()
					? __( 'Development site: mail only reaches administrators.', 'smartway-practitioner-manager' )
					: __( 'The mailer did not accept the message.', 'smartway-practitioner-manager' );
			} else {
				$failed = true;
			}
		}
		return $sent;
	}

	/**
	 * Records one send on the application and in the audit log.
	 *
	 * @param object $app    Application row.
	 * @param string $type   Email type.
	 * @param string $to     Recipient ('' when there was none).
	 * @param bool   $ok     Whether it was sent.
	 * @param bool   $failed Whether the mailer reported an error.
	 * @param string $why    Reason when not sent.
	 * @return void
	 */
	private static function record( object $app, string $type, string $to, bool $ok, bool $failed, string $why = '' ) {
		$id = (int) self::field( $app, 'id' );
		if ( $id <= 0 ) {
			return;
		}
		$labels = array(
			'received'  => __( 'Application received email', 'smartway-practitioner-manager' ),
			'admin_new' => __( 'Admin notification', 'smartway-practitioner-manager' ),
			'approved'  => __( 'Approval email', 'smartway-practitioner-manager' ),
			'declined'  => __( 'Decline email', 'smartway-practitioner-manager' ),
		);
		$label  = isset( $labels[ $type ] ) ? $labels[ $type ] : $type;
		$to     = '' !== $to ? $to : __( 'no address', 'smartway-practitioner-manager' );

		if ( 'admin_new' !== $type && class_exists( 'SPM_Applications' ) ) {
			SPM_Applications::update(
				$id,
				array(
					'notify_status' => $ok ? 'sent' : ( $failed ? 'failed' : 'not_sent' ),
					'notify_type'   => $type,
				)
			);
		}
		if ( ! class_exists( 'SPM_Audit_Log' ) ) {
			return;
		}
		if ( $ok ) {
			/* translators: 1: email name, 2: recipient address */
			$message = sprintf( __( '%1$s sent to %2$s.', 'smartway-practitioner-manager' ), $label, $to );
			SPM_Audit_Log::add( $id, 'notification_sent', $message, null, true );
		} else {
			/* translators: 1: email name, 2: recipient address */
			$message = sprintf( __( '%1$s to %2$s (not sent: mail blocked or failed).', 'smartway-practitioner-manager' ), $label, $to );
			$why     = trim( wp_strip_all_tags( $why ) );
			if ( '' !== $why ) {
				$message .= ' ' . $why;
			}
			SPM_Audit_Log::add( $id, 'notification_failed', $message, null, true );
		}
	}

	/**
	 * The fallback frame when the design plugin is not active: ground background, white card, ink text.
	 *
	 * @param string $heading    Heading (plain text).
	 * @param string $inner_html Body HTML.
	 * @param array  $meta       'eyebrow', 'status_label', 'status_tone', 'preheader'.
	 * @return string
	 */
	private static function fallback_document( string $heading, string $inner_html, array $meta ) {
		$tones = array(
			'lime'   => array( '#d9f26a', '#0b1b3a' ),
			'butter' => array( '#f8f4e4', '#0b1b3a' ),
			'red'    => array( '#fdf1ef', '#7a2318' ),
			'blue'   => array( '#ecf1fc', '#0b1b3a' ),
		);
		$tone  = isset( $meta['status_tone'], $tones[ $meta['status_tone'] ] ) ? $tones[ $meta['status_tone'] ] : $tones['butter'];
		$top   = '';
		if ( ! empty( $meta['eyebrow'] ) || ! empty( $meta['status_label'] ) ) {
			$top = '<p style="margin:0 0 14px;font-size:13px;line-height:20px;letter-spacing:.04em;text-transform:uppercase;color:#4b5567;">'
				. ( ! empty( $meta['eyebrow'] ) ? esc_html( (string) $meta['eyebrow'] ) : '' )
				. ( ! empty( $meta['status_label'] ) ? ' <span style="display:inline-block;margin-left:8px;padding:3px 10px;border-radius:999px;background-color:' . $tone[0] . ';color:' . $tone[1] . ';font-size:12px;line-height:16px;letter-spacing:0;text-transform:none;">' . esc_html( (string) $meta['status_label'] ) . '</span>' : '' )
				. '</p>';
		}
		$pre   = ! empty( $meta['preheader'] ) ? '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">' . esc_html( (string) $meta['preheader'] ) . '</div>' : '';
		$font  = '-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif';
		$brand = esc_html( self::brand() );
		return '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>' . $brand . '</title></head>'
			. '<body style="margin:0;padding:0;background-color:#f5f4ef;">' . $pre
			. '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="background-color:#f5f4ef;"><tr><td align="center" style="padding:24px 12px 40px;">'
			. '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="max-width:600px;font-family:' . esc_attr( $font ) . ';">'
			. '<tr><td style="padding:16px 8px 20px;font-size:22px;font-weight:500;color:#0b1b3a;">' . $brand . '</td></tr>'
			. '<tr><td style="background-color:#ffffff;border-radius:28px;padding:40px;font-size:16px;line-height:1.5;color:#0b1b3a;text-align:left;">' . $top
			. ( '' !== trim( $heading ) ? '<h1 style="margin:0 0 24px;font-size:30px;line-height:1.15;font-weight:500;color:#0b1b3a;">' . esc_html( $heading ) . '</h1>' : '' )
			. wp_kses_post( $inner_html )
			. '</td></tr></table></td></tr></table></body></html>';
	}

	/**
	 * An application row from a row or an ID.
	 *
	 * @param object|int $app Row or ID.
	 * @return object|null
	 */
	private static function resolve( $app ) {
		if ( is_object( $app ) ) {
			return $app;
		}
		if ( is_numeric( $app ) && (int) $app > 0 && class_exists( 'SPM_Applications' ) ) {
			$row = SPM_Applications::get( (int) $app );
			return is_object( $row ) ? $row : null;
		}
		return null;
	}

	/**
	 * A property of the row or ''.
	 *
	 * @param object $app Row.
	 * @param string $key Column.
	 * @return mixed
	 */
	private static function field( object $app, string $key ) {
		return isset( $app->$key ) ? $app->$key : '';
	}

	/**
	 * "First Last" (CORE's helper when loaded).
	 *
	 * @param object $app Row.
	 * @return string
	 */
	private static function full_name( object $app ) {
		if ( class_exists( 'SPM_Applications' ) && method_exists( 'SPM_Applications', 'full_name' ) ) {
			return self::one_line( (string) SPM_Applications::full_name( $app ) );
		}
		return self::one_line( trim( self::field( $app, 'first_name' ) . ' ' . self::field( $app, 'last_name' ) ) );
	}

	/**
	 * "PR-00012" (CORE's helper when loaded).
	 *
	 * @param object $app Row.
	 * @return string
	 */
	private static function reference( object $app ) {
		if ( class_exists( 'SPM_Applications' ) && method_exists( 'SPM_Applications', 'reference' ) ) {
			return (string) SPM_Applications::reference( $app );
		}
		return 'PR-' . str_pad( (string) (int) self::field( $app, 'id' ), 5, '0', STR_PAD_LEFT );
	}

	/**
	 * A UTC datetime in the site's timezone and formats.
	 *
	 * @param string $utc Y-m-d H:i:s in UTC.
	 * @return string
	 */
	private static function site_time( string $utc ) {
		if ( '' === $utc || 0 === strpos( $utc, '0000' ) ) {
			return '';
		}
		return get_date_from_gmt( $utc, get_option( 'date_format', 'F j, Y' ) . ' ' . get_option( 'time_format', 'g:i a' ) );
	}

	/**
	 * Whether the account was created by the approval (user meta dxd_pro_existing = no).
	 *
	 * @param object $app Row.
	 * @return bool
	 */
	private static function account_was_created( object $app ) {
		$user_id = (int) self::field( $app, 'user_id' );
		return $user_id > 0 && 'no' === (string) get_user_meta( $user_id, 'dxd_pro_existing', true );
	}

	/**
	 * My Account URL (WooCommerce), or the login URL.
	 *
	 * @return string
	 */
	private static function account_url() {
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			$url = wc_get_page_permalink( 'myaccount' );
			if ( $url ) {
				return $url;
			}
		}
		return wp_login_url();
	}

	/**
	 * A string with CR/LF and tabs turned into spaces (subjects, headings, names).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function one_line( $value ) {
		return trim( preg_replace( '/[\r\n\t]+/', ' ', (string) $value ) );
	}
}
