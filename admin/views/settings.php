<?php
/**
 * Settings tab: admin recipients, brand name, decline email default, restricted pages, danger zone.
 *
 * Included from dashboard.php (capability already checked by the page). Saved by SPM_Admin_Actions::handle_settings().
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$spm_recipients = get_option( 'spm_admin_recipients', get_option( 'admin_email' ) );
$spm_recipients = is_array( $spm_recipients ) ? implode( ', ', array_map( 'strval', $spm_recipients ) ) : (string) $spm_recipients;
$spm_brand      = (string) get_option( 'spm_brand', 'Detoxamin' );
$spm_pages      = get_option( 'spm_restricted_pages', array( 'practitioner-welcome' ) );
$spm_pages      = is_array( $spm_pages ) ? implode( ', ', array_map( 'strval', $spm_pages ) ) : (string) $spm_pages;
$spm_delete     = SPM_Admin_Menu::opt_bool( 'spm_delete_data_on_uninstall', false );
?>
<div class="spm-tab spm-tab--settings">
	<h2><?php esc_html_e( 'Settings', 'smartway-practitioner-manager' ); ?></h2>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="spm-form spm-settings">
		<input type="hidden" name="action" value="spm_settings" />
		<?php echo SPM_Admin_Menu::nonce_fields( 'spm_settings' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="spm-admin-recipients"><?php esc_html_e( 'Admin notification recipients', 'smartway-practitioner-manager' ); ?></label></th>
				<td>
					<input type="text" id="spm-admin-recipients" name="spm_admin_recipients" class="large-text" value="<?php echo esc_attr( $spm_recipients ); ?>" autocomplete="off" />
					<p class="description"><?php esc_html_e( 'Email addresses, separated by commas. Each one gets its own copy of the “New practitioner application” email. Leave empty to use the site admin email.', 'smartway-practitioner-manager' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="spm-brand"><?php esc_html_e( 'Brand name', 'smartway-practitioner-manager' ); ?></label></th>
				<td>
					<input type="text" id="spm-brand" name="spm_brand" class="regular-text" maxlength="60" value="<?php echo esc_attr( $spm_brand ); ?>" />
					<p class="description"><?php esc_html_e( 'Shown to applicants in the emails, for example “Welcome to Detoxamin”.', 'smartway-practitioner-manager' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Decline email', 'smartway-practitioner-manager' ); ?></th>
				<td>
					<label for="spm-decline-default">
						<input type="checkbox" id="spm-decline-default" name="spm_decline_email_default" value="1"<?php checked( SPM_Admin_Menu::decline_email_default() ); ?> />
						<?php esc_html_e( 'Send the decline email by default', 'smartway-practitioner-manager' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'Sets whether “Send the decline email” and “Email applicants” start ticked. You can still change it for each decline.', 'smartway-practitioner-manager' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="spm-restricted-pages"><?php esc_html_e( 'Practitioner-only pages', 'smartway-practitioner-manager' ); ?></label></th>
				<td>
					<input type="text" id="spm-restricted-pages" name="spm_restricted_pages" class="large-text code" value="<?php echo esc_attr( $spm_pages ); ?>" />
					<p class="description"><?php esc_html_e( 'Page slugs, separated by commas. Signed-in applicants whose application is pending or declined are sent to My Account with a status message when they open one of these pages. Approved practitioners and guests are not affected.', 'smartway-practitioner-manager' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Who can review', 'smartway-practitioner-manager' ); ?></th>
				<td>
					<p class="description">
						<?php esc_html_e( 'Users with the manage_smartway_practitioners capability (administrators). Downloading license documents also needs the manage_options capability.', 'smartway-practitioner-manager' ); ?>
					</p>
				</td>
			</tr>
		</table>

		<div class="spm-danger-zone">
			<h3><?php esc_html_e( 'Danger zone', 'smartway-practitioner-manager' ); ?></h3>
			<label for="spm-delete-data">
				<input type="checkbox" id="spm-delete-data" name="spm_delete_data_on_uninstall" value="1"<?php checked( $spm_delete ); ?> />
				<strong><?php esc_html_e( 'Delete all plugin data when the plugin is deleted', 'smartway-practitioner-manager' ); ?></strong>
			</label>
			<p class="description"><?php esc_html_e( 'When ticked, deleting the plugin under Plugins removes its application records, their activity history and these settings. It cannot be undone. Users, their roles, orders and the original form submissions are never touched. Deactivating the plugin never deletes anything. Leave this unticked to keep the records if you reinstall later.', 'smartway-practitioner-manager' ); ?></p>
		</div>

		<?php submit_button( __( 'Save settings', 'smartway-practitioner-manager' ) ); ?>
	</form>
</div>
