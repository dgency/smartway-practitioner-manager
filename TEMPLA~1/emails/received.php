<?php
/**
 * Email 1: application received (to the applicant). Returns the inner HTML for the email frame.
 *
 * Single-line markup: the frame runs wpautop(), so raw newlines would become <br> tags.
 * Never repeat applicant-typed text here except the plain first name in $copy['hello'] (the address is unverified).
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
$spm_rows = array();
foreach ( $copy['card'] as $spm_row ) {
	$spm_rows[] = array( $spm_row[0], $spm_row[2] );
}
$spm_html .= SPM_Email_Manager::card( $spm_rows );
foreach ( $copy['outro'] as $spm_line ) {
	$spm_html .= '<p>' . esc_html( $spm_line ) . '</p>';
}
$spm_html .= '<p>' . esc_html( $copy['signoff'] ) . '</p>';

return $spm_html;
