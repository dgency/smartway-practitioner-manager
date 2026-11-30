<?php
/**
 * Shortcodes: [smartway_practitioner_registration] and [smartway_practitioner_status].
 *
 * The registration shortcode prints the designed application form (templates/registration/form.php), which the
 * design plugin's forms.js and site.css drive; the form posts to the design route dxd/v1/form, which hands
 * practitioner applications to this plugin. Signed-in applicants see their status instead (declined: status and form).
 *
 * [smartway_practitioner_login] is not implemented: the site's own sign-in serves practitioners.
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Front-end shortcodes and the status box.
 */
class SPM_Shortcodes {

	/**
	 * Whether init() already ran.
	 *
	 * @var bool
	 */
	private static $did_init = false;

	/**
	 * Application forms printed on this page (the design script handles one).
	 *
	 * @var int
	 */
	private static $forms = 0;

	/**
	 * Registers the shortcodes and the stylesheet.
	 *
	 * @return void
	 */
	public static function init() {
		if ( self::$did_init ) {
			return;
		}
		self::$did_init = true;
		add_shortcode( 'smartway_practitioner_registration', array( __CLASS__, 'registration' ) );
		add_shortcode( 'smartway_practitioner_status', array( __CLASS__, 'status' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ), 30 );
	}

	/**
	 * Registers public.css, and enqueues it on singular pages whose content holds one of the shortcodes.
	 * (Elementor keeps content in post meta: the shortcodes also enqueue it while rendering.)
	 *
	 * @return void
	 */
	public static function register_assets() {
		self::register_style();
		if ( is_singular() ) {
			$post = get_post();
			if ( $post && ( has_shortcode( (string) $post->post_content, 'smartway_practitioner_registration' ) || has_shortcode( (string) $post->post_content, 'smartway_practitioner_status' ) ) ) {
				wp_enqueue_style( 'spm-public' );
			}
		}
	}

	/**
	 * Enqueues public.css (printed in the footer when called after wp_head).
	 *
	 * @return void
	 */
	public static function enqueue_style() {
		self::register_style();
		wp_enqueue_style( 'spm-public' );
	}

	/**
	 * [smartway_practitioner_registration eyebrow_tag="p|h1|h2" wrap="yes|no" terms_url=""]
	 *
	 * @param array|string $atts    Attributes.
	 * @param string       $content Unused.
	 * @param string       $tag     Shortcode tag.
	 * @return string
	 */
	public static function registration( $atts = array(), $content = '', $tag = '' ) {
		unset( $content, $tag );
		$atts                = shortcode_atts(
			array(
				'eyebrow_tag' => 'p',
				'wrap'        => 'yes',
				'terms_url'   => '',
			),
			is_array( $atts ) ? $atts : array(),
			'smartway_practitioner_registration'
		);
		$atts['eyebrow_tag'] = in_array( strtolower( (string) $atts['eyebrow_tag'] ), array( 'p', 'h1', 'h2' ), true ) ? strtolower( (string) $atts['eyebrow_tag'] ) : 'p';
		$atts['wrap']        = in_array( strtolower( (string) $atts['wrap'] ), array( 'no', '0', 'false' ), true ) ? 'no' : 'yes';
		$atts['terms_url']   = esc_url_raw( (string) $atts['terms_url'] );

		$preview = self::is_builder_preview();
		$status  = $preview || ! class_exists( 'SPM_Frontend' ) ? '' : SPM_Frontend::current_status();
		self::enqueue_style();

		// Pending or approved: the status replaces the form.
		if ( in_array( $status, array( 'pending', 'approved' ), true ) ) {
			return self::page_wrap( '<div class="spm-status-wrap">' . self::render_status_box( $status, null, 'shortcode' ) . '</div>', $atts );
		}

		if ( self::$forms > 0 ) {
			return '<!-- smartway_practitioner_registration: one application form per page -->';
		}

		// The design plugin's forms.js sends the form; without it a submit would go nowhere.
		if ( ! $preview && ! wp_script_is( 'dxd-forms', 'registered' ) ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return '';
			}
			return '<div class="spm-admin-note" role="note">' . esc_html__( 'Practitioner application form: the Detoxamin Site Design plugin’s form script is not loaded on this page, so the form is hidden. Only administrators see this note.', 'smartway-practitioner-manager' ) . '</div>';
		}
		++self::$forms;

		$before = '';
		if ( 'declined' === $status ) {
			$before .= '<div class="spm-status-wrap">' . self::render_status_box( 'declined', null, 'form' ) . '</div>';
		}
		if ( ! $preview && is_user_logged_in() && current_user_can( 'edit_posts' ) && empty( $GLOBALS['dxd_view_as'] ) ) {
			$before .= '<div class="spm-admin-note" role="note">' . esc_html__( 'You are signed in with a staff account. Staff accounts can’t apply, so sending this form shows an error. Only staff see this note.', 'smartway-practitioner-manager' ) . '</div>';
		}

		return self::template(
			'registration/form.php',
			array(
				'atts'       => $atts,
				'before'     => $before,
				'spm_states' => self::states(),
			)
		);
	}

	/**
	 * [smartway_practitioner_status]: the signed-in user's application status. Guests get a sign-in link.
	 * Never looks anything up from a typed email.
	 *
	 * @param array|string $atts    Unused.
	 * @param string       $content Unused.
	 * @param string       $tag     Unused.
	 * @return string
	 */
	public static function status( $atts = array(), $content = '', $tag = '' ) {
		unset( $atts, $content, $tag );
		self::enqueue_style();
		if ( ! is_user_logged_in() ) {
			return '<p class="spm-status-signin"><a href="' . esc_url( self::account_url() ) . '">' . esc_html__( 'Sign in to see your application status', 'smartway-practitioner-manager' ) . '</a></p>';
		}
		if ( self::is_builder_preview() ) {
			return self::render_status_box( 'pending', class_exists( 'SPM_Email_Manager' ) ? SPM_Email_Manager::sample_application() : null, 'shortcode' );
		}
		$status = class_exists( 'SPM_Frontend' ) ? SPM_Frontend::current_status() : '';
		if ( '' === $status ) {
			return '<p class="spm-status-none">' . esc_html__( 'You haven’t applied for a practitioner account yet.', 'smartway-practitioner-manager' ) . ' <a href="' . esc_url( self::apply_url() ) . '">' . esc_html__( 'Apply for wholesale pricing', 'smartway-practitioner-manager' ) . '</a></p>';
		}
		return self::render_status_box( $status, null, 'shortcode' );
	}

	/**
	 * The status box HTML (templates/registration/status.php).
	 *
	 * @param string      $status  pending | approved | declined.
	 * @param object|null $app     Application row; null loads the current user's latest application.
	 * @param string      $context shortcode | form | account.
	 * @return string '' for any other status.
	 */
	public static function render_status_box( string $status, $app = null, string $context = 'shortcode' ) {
		if ( ! in_array( $status, array( 'pending', 'approved', 'declined' ), true ) ) {
			return '';
		}
		if ( ! is_object( $app ) && class_exists( 'SPM_Frontend' ) ) {
			$app = SPM_Frontend::application_for_user( get_current_user_id() );
		}
		$labels = array(
			'pending'  => __( 'Pending', 'smartway-practitioner-manager' ),
			'approved' => __( 'Approved', 'smartway-practitioner-manager' ),
			'declined' => __( 'Declined', 'smartway-practitioner-manager' ),
		);
		$titles = array(
			'pending'  => __( 'Application under review', 'smartway-practitioner-manager' ),
			'approved' => __( 'Application approved', 'smartway-practitioner-manager' ),
			'declined' => __( 'Application not approved', 'smartway-practitioner-manager' ),
		);

		$meta = array();
		if ( is_object( $app ) ) {
			if ( ! empty( $app->id ) ) {
				$meta[] = array( __( 'Reference', 'smartway-practitioner-manager' ), self::reference( $app ) );
			}
			if ( ! empty( $app->submitted_at ) && 0 !== strpos( (string) $app->submitted_at, '0000' ) ) {
				$meta[] = array( __( 'Submitted', 'smartway-practitioner-manager' ), get_date_from_gmt( (string) $app->submitted_at, get_option( 'date_format', 'F j, Y' ) ) );
			}
		}

		$reason = '';
		if ( 'declined' === $status && is_object( $app ) && isset( $app->status, $app->public_reason ) && 'declined' === $app->status ) {
			$reason = trim( sanitize_textarea_field( (string) $app->public_reason ) );
		}

		$actions = array();
		if ( 'approved' === $status && 'account' !== $context ) {
			$actions[] = array( __( 'Go to your practitioner account', 'smartway-practitioner-manager' ), self::account_url() );
		}
		if ( 'declined' === $status ) {
			if ( 'form' !== $context ) {
				$actions[] = array( __( 'Send a new application', 'smartway-practitioner-manager' ), self::apply_url() );
			}
			$actions[] = array( __( 'Contact us', 'smartway-practitioner-manager' ), self::contact_url() );
		}

		return self::template(
			'registration/status.php',
			array(
				'status'  => $status,
				'app'     => $app,
				'context' => $context,
				'label'   => $labels[ $status ],
				'title'   => $titles[ $status ],
				'message' => class_exists( 'SPM_Frontend' ) ? SPM_Frontend::status_message( $status ) : '',
				'meta'    => $meta,
				'reason'  => $reason,
				'actions' => $actions,
			)
		);
	}

	/**
	 * True inside the Elementor editor or its preview frame (the form is shown as a static preview there).
	 *
	 * @return bool
	 */
	public static function is_builder_preview() {
		if ( ! class_exists( '\Elementor\Plugin' ) || empty( \Elementor\Plugin::$instance ) ) {
			return false;
		}
		$elementor = \Elementor\Plugin::$instance;
		$edit      = isset( $elementor->editor ) && is_object( $elementor->editor ) && method_exists( $elementor->editor, 'is_edit_mode' ) && $elementor->editor->is_edit_mode();
		$preview   = isset( $elementor->preview ) && is_object( $elementor->preview ) && method_exists( $elementor->preview, 'is_preview_mode' ) && $elementor->preview->is_preview_mode();
		return $edit || $preview;
	}

	/**
	 * The practitioner application page (filter smartway_pm/apply_url).
	 *
	 * @return string
	 */
	public static function apply_url() {
		return (string) apply_filters( 'smartway_pm/apply_url', home_url( '/practitioner-apply/' ) );
	}

	/* ---------------------------------------------------------------------
	 * Internals
	 * ------------------------------------------------------------------- */

	/**
	 * Registers the stylesheet once.
	 *
	 * @return void
	 */
	private static function register_style() {
		if ( wp_style_is( 'spm-public', 'registered' ) ) {
			return;
		}
		$base    = defined( 'SPM_URL' ) ? trailingslashit( SPM_URL ) : plugin_dir_url( __DIR__ );
		$version = defined( 'SPM_VERSION' ) ? SPM_VERSION : '1.1.0';
		wp_register_style( 'spm-public', $base . 'assets/css/public.css', array(), $version );
	}

	/**
	 * Wraps content in the design's page section (same wrappers as the form) unless wrap="no".
	 *
	 * @param string $html Inner HTML.
	 * @param array  $atts Shortcode attributes.
	 * @return string
	 */
	private static function page_wrap( string $html, array $atts ) {
		if ( 'no' === $atts['wrap'] ) {
			return $html;
		}
		return '<div class="co-main spm-apply"><section class="co-sec auth"><div class="wrap">' . $html . '</div></section></div>';
	}

	/**
	 * Renders a template file with the given variables (theme override: smartway-practitioner-manager/{relative}).
	 *
	 * @param string $relative Path below templates/.
	 * @param array  $vars     Variables for the template.
	 * @return string
	 */
	private static function template( string $relative, array $vars ) {
		$file = locate_template( array( 'smartway-practitioner-manager/' . $relative ) );
		if ( ! $file ) {
			$base = defined( 'SPM_DIR' ) ? trailingslashit( SPM_DIR ) : trailingslashit( dirname( __DIR__ ) );
			$file = $base . 'templates/' . $relative;
		}
		if ( ! is_readable( $file ) ) {
			return '';
		}
		return self::include_template( $file, $vars );
	}

	/**
	 * Includes a template in its own scope.
	 *
	 * @param string $file Absolute path.
	 * @param array  $vars Variables.
	 * @return string
	 */
	private static function include_template( string $file, array $vars ) {
		$atts       = isset( $vars['atts'] ) ? $vars['atts'] : array();
		$before     = isset( $vars['before'] ) ? (string) $vars['before'] : '';
		$spm_states = isset( $vars['spm_states'] ) ? $vars['spm_states'] : array();
		$status     = isset( $vars['status'] ) ? (string) $vars['status'] : '';
		$app        = isset( $vars['app'] ) ? $vars['app'] : null;
		$context    = isset( $vars['context'] ) ? (string) $vars['context'] : '';
		$label      = isset( $vars['label'] ) ? (string) $vars['label'] : '';
		$title      = isset( $vars['title'] ) ? (string) $vars['title'] : '';
		$message    = isset( $vars['message'] ) ? (string) $vars['message'] : '';
		$meta       = isset( $vars['meta'] ) ? (array) $vars['meta'] : array();
		$reason     = isset( $vars['reason'] ) ? (string) $vars['reason'] : '';
		$actions    = isset( $vars['actions'] ) ? (array) $vars['actions'] : array();
		ob_start();
		include $file;
		return (string) ob_get_clean();
	}

	/**
	 * US states and DC, as the design's "Issuing state" select lists them.
	 *
	 * @return string[]
	 */
	private static function states() {
		return array( 'AL', 'AK', 'AZ', 'AR', 'CA', 'CO', 'CT', 'DE', 'FL', 'GA', 'HI', 'ID', 'IL', 'IN', 'IA', 'KS', 'KY', 'LA', 'ME', 'MD', 'MA', 'MI', 'MN', 'MS', 'MO', 'MT', 'NE', 'NV', 'NH', 'NJ', 'NM', 'NY', 'NC', 'ND', 'OH', 'OK', 'OR', 'PA', 'RI', 'SC', 'SD', 'TN', 'TX', 'UT', 'VT', 'VA', 'WA', 'WV', 'WI', 'WY', 'DC' );
	}

	/**
	 * "PR-00012".
	 *
	 * @param object $app Application row.
	 * @return string
	 */
	private static function reference( $app ) {
		if ( class_exists( 'SPM_Applications' ) && method_exists( 'SPM_Applications', 'reference' ) ) {
			return (string) SPM_Applications::reference( $app );
		}
		return 'PR-' . str_pad( (string) (int) $app->id, 5, '0', STR_PAD_LEFT );
	}

	/**
	 * My Account (WooCommerce) or the WordPress login.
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
	 * The contact page (filter smartway_pm/contact_url).
	 *
	 * @return string
	 */
	private static function contact_url() {
		return (string) apply_filters( 'smartway_pm/contact_url', home_url( '/contact/' ) );
	}
}
