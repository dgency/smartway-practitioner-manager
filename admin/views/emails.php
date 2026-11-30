<?php
/**
 * Email previews tab: the practitioner emails rendered with a made-up application. Nothing is sent.
 *
 * Included from dashboard.php (capability already checked by the page).
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The renderer: smartway_pm()->email->render() (spec), else the static SPM_Email_Manager::render().
$spm_renderer = null;
$spm_plugin   = function_exists( 'smartway_pm' ) ? smartway_pm() : null;
if ( is_object( $spm_plugin ) ) {
	foreach ( array( 'email', 'emails' ) as $spm_prop ) {
		if ( isset( $spm_plugin->$spm_prop ) && is_object( $spm_plugin->$spm_prop ) && is_callable( array( $spm_plugin->$spm_prop, 'render' ) ) ) {
			$spm_renderer = array( $spm_plugin->$spm_prop, 'render' );
			break;
		}
	}
}
if ( ! $spm_renderer && class_exists( 'SPM_Email_Manager' ) && is_callable( array( 'SPM_Email_Manager', 'render' ) ) ) {
	$spm_renderer = array( 'SPM_Email_Manager', 'render' );
}

// A made-up application (never stored).
$spm_now    = current_time( 'mysql', true );
$spm_sample = function ( $status, array $extra = array() ) use ( $spm_now ) {
	return (object) array_merge(
		array(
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
			'status'           => $status,
			'source'           => 'form',
			'flag'             => '',
			'consent_at'       => $spm_now,
			'submitted_at'     => $spm_now,
			'updated_at'       => $spm_now,
			'reviewed_by'      => null,
			'reviewed_at'      => 'pending' === $status ? null : $spm_now,
			'public_reason'    => '',
			'internal_notes'   => 'Internal notes are never included in an email.',
			'notify_status'    => '',
			'notify_type'      => '',
			'prev_roles'       => null,
		),
		$extra
	);
};

$spm_account_url = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : '';
$spm_account_url = $spm_account_url ? $spm_account_url : wp_login_url();
if ( class_exists( 'SPM_Email_Manager' ) && is_callable( array( 'SPM_Email_Manager', 'admin_recipients' ) ) ) {
	$spm_recipients = (array) SPM_Email_Manager::admin_recipients();
} else {
	$spm_raw        = get_option( 'spm_admin_recipients', get_option( 'admin_email' ) );
	$spm_recipients = array_filter( array_map( 'trim', is_array( $spm_raw ) ? array_map( 'strval', $spm_raw ) : explode( ',', (string) $spm_raw ) ) );
}

$spm_previews = array(
	array(
		'type'  => 'received',
		'label' => __( '1. Application received', 'smartway-practitioner-manager' ),
		'to'    => __( 'The applicant', 'smartway-practitioner-manager' ),
		'app'   => $spm_sample( 'pending' ),
		'args'  => array(),
	),
	array(
		'type'  => 'admin_new',
		'label' => __( '2. New application (admin notice)', 'smartway-practitioner-manager' ),
		'to'    => ! empty( $spm_recipients ) ? implode( ', ', $spm_recipients ) : __( 'Admin recipients (Settings)', 'smartway-practitioner-manager' ),
		'app'   => $spm_sample( 'pending' ),
		'args'  => array(),
	),
	array(
		'type'  => 'approved',
		'label' => __( '3. Approved: new account (set your password)', 'smartway-practitioner-manager' ),
		'to'    => __( 'The applicant', 'smartway-practitioner-manager' ),
		'app'   => $spm_sample( 'approved' ),
		'args'  => array(
			'created' => true,
			'link'    => add_query_arg(
				array(
					'key'   => 'preview',
					'login' => 'preview',
				),
				home_url( '/practitioner-welcome/' )
			),
		),
	),
	array(
		'type'  => 'approved',
		'label' => __( '3b. Approved: existing account (sign in)', 'smartway-practitioner-manager' ),
		'to'    => __( 'The applicant', 'smartway-practitioner-manager' ),
		'app'   => $spm_sample( 'approved' ),
		'args'  => array(
			'created' => false,
			'link'    => $spm_account_url,
		),
	),
	array(
		'type'  => 'declined',
		'label' => __( '4. Declined (with a reason)', 'smartway-practitioner-manager' ),
		'to'    => __( 'The applicant', 'smartway-practitioner-manager' ),
		'app'   => $spm_sample( 'declined', array( 'public_reason' => __( 'We could not verify your license with the details provided.', 'smartway-practitioner-manager' ) ) ),
		'args'  => array(),
	),
);

// Minimal frame when the design plugin's dxd_mail_html() is not available.
$spm_frame = function ( $heading, $inner_html ) {
	return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html( $heading ) . '</title></head>'
		. '<body style="margin:0;padding:24px 12px;background:#f5f4ef;color:#0b1b3a;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;font-size:16px;line-height:1.55;">'
		. '<div style="max-width:600px;margin:0 auto;background:#ffffff;border-radius:16px;padding:32px;">'
		. '<h1 style="margin:0 0 16px;font-size:26px;line-height:1.25;color:#0b1b3a;">' . esc_html( $heading ) . '</h1>'
		. $inner_html
		. '</div></body></html>';
};

// Render everything with mail blocked, just in case a renderer tries to send.
$spm_block = function () {
	return false;
};
$spm_rendered = array();
add_filter( 'pre_wp_mail', $spm_block, PHP_INT_MAX );
foreach ( $spm_previews as $spm_preview ) {
	$spm_item = array(
		'label'   => $spm_preview['label'],
		'to'      => $spm_preview['to'],
		'subject' => '',
		'doc'     => '',
		'text'    => '',
		'error'   => '',
	);
	if ( $spm_renderer ) {
		try {
			$spm_parts = call_user_func( $spm_renderer, $spm_preview['type'], $spm_preview['app'], $spm_preview['args'] );
			if ( is_array( $spm_parts ) && isset( $spm_parts['html'] ) && '' !== (string) $spm_parts['html'] ) {
				$spm_heading       = isset( $spm_parts['heading'] ) ? (string) $spm_parts['heading'] : '';
				$spm_meta          = isset( $spm_parts['meta'] ) && is_array( $spm_parts['meta'] ) ? $spm_parts['meta'] : array();
				$spm_item['subject'] = isset( $spm_parts['subject'] ) ? (string) $spm_parts['subject'] : '';
				$spm_item['text']    = isset( $spm_parts['text'] ) ? (string) $spm_parts['text'] : '';
				$spm_item['doc']     = function_exists( 'dxd_mail_html' )
					? (string) dxd_mail_html( $spm_heading, (string) $spm_parts['html'], $spm_meta )
					: $spm_frame( $spm_heading, (string) $spm_parts['html'] );
			} else {
				$spm_item['error'] = __( 'This email could not be rendered.', 'smartway-practitioner-manager' );
			}
		} catch ( Throwable $spm_e ) {
			/* translators: %s: error message */
			$spm_item['error'] = sprintf( __( 'This email could not be rendered: %s', 'smartway-practitioner-manager' ), $spm_e->getMessage() );
		}
	} else {
		$spm_item['error'] = __( 'The email manager is not loaded.', 'smartway-practitioner-manager' );
	}
	$spm_rendered[] = $spm_item;
}
remove_filter( 'pre_wp_mail', $spm_block, PHP_INT_MAX );
?>
<div class="spm-tab spm-tab--emails">
	<h2><?php esc_html_e( 'Email previews', 'smartway-practitioner-manager' ); ?></h2>
	<p>
		<?php esc_html_e( 'These are the emails the practitioner manager sends, shown with a made-up application (Jane Doe, PR-00012). Nothing is sent from this page.', 'smartway-practitioner-manager' ); ?>
		<?php
		/* translators: %s: brand name */
		echo esc_html( sprintf( __( 'Brand name in the emails: %s (change it under Settings).', 'smartway-practitioner-manager' ), class_exists( 'SPM_Email_Manager' ) && is_callable( array( 'SPM_Email_Manager', 'brand' ) ) ? SPM_Email_Manager::brand() : (string) get_option( 'spm_brand', 'Detoxamin' ) ) );
		?>
	</p>
	<?php if ( class_exists( 'SPM_Admin_Actions' ) && SPM_Admin_Actions::is_dev_host() ) : ?>
		<div class="notice notice-info inline"><p><?php esc_html_e( 'Development site: emails to applicants are blocked here; only administrators receive mail. Use these previews to check the wording.', 'smartway-practitioner-manager' ); ?></p></div>
	<?php endif; ?>
	<?php if ( ! function_exists( 'dxd_mail_html' ) ) : ?>
		<div class="notice notice-warning inline"><p><?php esc_html_e( 'The design plugin’s email frame is not available, so the previews use a simple frame. Real emails use the same fallback.', 'smartway-practitioner-manager' ); ?></p></div>
	<?php endif; ?>

	<div class="spm-previews">
		<?php foreach ( $spm_rendered as $spm_index => $spm_item ) : ?>
			<section class="spm-card spm-preview" aria-labelledby="spm-preview-<?php echo (int) $spm_index; ?>">
				<h3 id="spm-preview-<?php echo (int) $spm_index; ?>"><?php echo esc_html( $spm_item['label'] ); ?></h3>
				<dl class="spm-dl spm-dl--compact">
					<dt><?php esc_html_e( 'To', 'smartway-practitioner-manager' ); ?></dt>
					<dd><?php echo esc_html( $spm_item['to'] ); ?></dd>
					<?php if ( '' !== $spm_item['subject'] ) : ?>
						<dt><?php esc_html_e( 'Subject', 'smartway-practitioner-manager' ); ?></dt>
						<dd><?php echo esc_html( $spm_item['subject'] ); ?></dd>
					<?php endif; ?>
				</dl>
				<?php if ( '' !== $spm_item['error'] ) : ?>
					<div class="notice notice-error inline"><p><?php echo esc_html( $spm_item['error'] ); ?></p></div>
				<?php else : ?>
					<iframe class="spm-preview__frame" data-spm-preview title="<?php echo esc_attr( $spm_item['label'] ); ?>" sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox" loading="lazy" srcdoc="<?php echo htmlspecialchars( $spm_item['doc'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- attribute-encoded with double encoding, so the document's own entities survive. ?>"></iframe>
					<?php if ( '' !== trim( $spm_item['text'] ) ) : ?>
						<details class="spm-preview__text">
							<summary><?php esc_html_e( 'Plain-text version', 'smartway-practitioner-manager' ); ?></summary>
							<pre><?php echo esc_html( $spm_item['text'] ); ?></pre>
						</details>
					<?php endif; ?>
				<?php endif; ?>
			</section>
		<?php endforeach; ?>
	</div>
</div>
