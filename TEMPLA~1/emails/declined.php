<?php
/**
 * Email 4: application declined (to the applicant). Returns the inner HTML for the email frame.
 *
 * The reason card appears only when an admin wrote a public reason. Internal notes are never part of this email.
 * Support details are in the customer footer of the frame, so they are not repeated here.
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
if ( ! empty( $copy['card'] ) ) {
	$spm_rows = array();
	foreach ( $copy['card'] as $spm_row ) {
		$spm_rows[] = array( $spm_row[0], $spm_row[2] );
	}
	$spm_html .= SPM_Email_Manager::card( $spm_rows );
}
foreach ( $copy['outro'] as $spm_line ) {
	$spm_html .= '<p>' . esc_html( $spm_line ) . '</p>';
}
$spm_html .= '<p>' . esc_html( $copy['signoff'] ) . '</p>';

return $spm_html;
