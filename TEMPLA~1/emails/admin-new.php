<?php
/**
 * Email 2: new practitioner application (to each admin recipient). Returns the inner HTML for the email frame.
 *
 * Sent with the slim staff footer ('admin' => true). The button opens the application in wp-admin
 * (admins sign in first; the URL carries no token).
 *
 * Available: $copy (see SPM_Email_Manager::copy()), $app (application row), $args, $brand.
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$spm_html = '';
foreach ( $copy['intro'] as $spm_line ) {
	$spm_html .= '<p>' . esc_html( $spm_line ) . '</p>';
}
$spm_rows = array();
foreach ( $copy['card'] as $spm_row ) {
	$spm_rows[] = array( $spm_row[0], $spm_row[2] );
}
$spm_html .= SPM_Email_Manager::card( $spm_rows );
if ( ! empty( $copy['button']['url'] ) ) {
	$spm_html .= SPM_Email_Manager::button( $copy['button']['label'], $copy['button']['url'], $copy['button']['variant'] );
}

return $spm_html;
