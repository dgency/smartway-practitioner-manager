<?php
/**
 * Email 3: application approved (to the applicant). Returns the inner HTML for the email frame.
 *
 * New account: "Set Your Password" (the design's /practitioner-welcome/ link) plus the 24-hour note.
 * Existing account: "Sign In to Your Account" (My Account).
 *
 * Available: $copy (see SPM_Email_Manager::copy()), $app (application row), $args, $brand.
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$spm_html = '<p>' . esc_html( $copy['hello'] ) . '</p>';
foreach ( $copy['intro'] as $spm_line ) {
	$spm_html .= '<p>' . esc_html( $spm_line ) . '</p>';
}
if ( ! empty( $copy['button']['url'] ) ) {
	$spm_html .= SPM_Email_Manager::button( $copy['button']['label'], $copy['button']['url'], $copy['button']['variant'] );
}
if ( '' !== $copy['note'] ) {
	$spm_html .= '<p style="font-size:14px;color:#4b5567;">' . esc_html( $copy['note'] ) . '</p>';
}
foreach ( $copy['outro'] as $spm_line ) {
	$spm_html .= '<p>' . esc_html( $spm_line ) . '</p>';
}
$spm_html .= '<p>' . esc_html( $copy['signoff'] ) . '</p>';

return $spm_html;
