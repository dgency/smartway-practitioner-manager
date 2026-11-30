<?php
/**
 * Practitioner application status box (signed-in users only).
 *
 * Used by [smartway_practitioner_status], by [smartway_practitioner_registration] for signed-in applicants,
 * and on the WooCommerce My Account dashboard. Styles: assets/css/public.css.
 * A theme can override this file in smartway-practitioner-manager/registration/status.php.
 *
 * Available:
 * - $status   'pending' | 'approved' | 'declined'
 * - $app      application row or null (approved practitioners imported without an application have none)
 * - $context  'shortcode' | 'form' (above the reapply form) | 'account' (My Account dashboard)
 * - $label    status label (Pending / Approved / Declined)
 * - $title    box title
 * - $message  main message
 * - $meta     array of array( label, value ) (reference, submitted date)
 * - $reason   public decline reason ('' when none)
 * - $actions  array of array( label, url )
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="spm-status spm-status--<?php echo esc_attr( $status ); ?> spm-status--in-<?php echo esc_attr( $context ); ?>">
	<div class="spm-status__head">
		<span class="spm-badge spm-badge--<?php echo esc_attr( $status ); ?>"><?php echo esc_html( $label ); ?></span>
		<h2 class="spm-status__title"><?php echo esc_html( $title ); ?></h2>
	</div>
	<p class="spm-status__msg"><?php echo esc_html( $message ); ?></p>
	<?php if ( ! empty( $meta ) ) : ?>
		<dl class="spm-status__meta">
			<?php foreach ( $meta as $spm_row ) : ?>
				<div><dt><?php echo esc_html( $spm_row[0] ); ?></dt><dd><?php echo esc_html( $spm_row[1] ); ?></dd></div>
			<?php endforeach; ?>
		</dl>
	<?php endif; ?>
	<?php if ( '' !== $reason ) : ?>
		<div class="spm-status__reason">
			<b><?php esc_html_e( 'Reason', 'smartway-practitioner-manager' ); ?></b>
			<p><?php echo nl2br( esc_html( $reason ) ); ?></p>
		</div>
	<?php endif; ?>
	<?php if ( ! empty( $actions ) ) : ?>
		<p class="spm-status__actions">
			<?php foreach ( $actions as $spm_action ) : ?>
				<a class="spm-status__link" href="<?php echo esc_url( $spm_action[1] ); ?>"><?php echo esc_html( $spm_action[0] ); ?></a>
			<?php endforeach; ?>
		</p>
	<?php endif; ?>
</div>
