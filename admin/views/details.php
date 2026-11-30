<?php
/**
 * Details of one application: Personal, Professional, Application, Activity history, and the actions for its status.
 *
 * Variables: $data = array( 'app' => object|null, 'events' => array, 'from' => all|pending, 'id' => int ).
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$spm_app  = isset( $data['app'] ) && is_object( $data['app'] ) ? $data['app'] : null;
$spm_from = ( isset( $data['from'] ) && 'pending' === $data['from'] ) ? 'pending' : 'all';
$spm_back = 'pending' === $spm_from ? SPM_Admin_Menu::pending_url() : SPM_Admin_Menu::url();

if ( ! $spm_app ) : ?>
	<div class="wrap spm-wrap">
		<p class="spm-back"><a href="<?php echo esc_url( $spm_back ); ?>">&larr; <?php esc_html_e( 'Back to applications', 'smartway-practitioner-manager' ); ?></a></p>
		<h1><?php esc_html_e( 'Application not found', 'smartway-practitioner-manager' ); ?></h1>
		<p><?php esc_html_e( 'This application does not exist or was deleted.', 'smartway-practitioner-manager' ); ?></p>
	</div>
	<?php
	return;
endif;

// Values (every field read defensively so an older row never raises notices).
$spm_get = function ( $key ) use ( $spm_app ) {
	return isset( $spm_app->$key ) && null !== $spm_app->$key ? (string) $spm_app->$key : '';
};
$spm_id        = (int) $spm_app->id;
$spm_status    = $spm_get( 'status' );
$spm_reference = SPM_Applications::reference( $spm_app );
$spm_name      = trim( (string) SPM_Applications::full_name( $spm_app ) );
$spm_email     = $spm_get( 'email' );
$spm_title     = '' !== $spm_name ? $spm_name : ( '' !== $spm_email ? $spm_email : $spm_reference );
$spm_post_url  = admin_url( 'admin-post.php' );
$spm_nonce     = 'spm_action_' . $spm_id;
$spm_user_id   = (int) $spm_get( 'user_id' );
$spm_user      = $spm_user_id > 0 ? get_userdata( $spm_user_id ) : false;
$spm_by_email  = ( ! $spm_user && is_email( $spm_email ) ) ? get_user_by( 'email', $spm_email ) : false;
$spm_sub_id    = (int) $spm_get( 'submission_id' );
$spm_notify    = $spm_get( 'notify_status' );
$spm_retry     = in_array( $spm_notify, array( 'failed', 'not_sent' ), true );
$spm_who       = $spm_reference . ' (' . $spm_title . ')';
$spm_events    = isset( $data['events'] ) && is_array( $data['events'] ) ? $data['events'] : array();
$spm_dash      = '—';

/**
 * One <dt>/<dd> pair; $html is already escaped.
 */
$spm_row = function ( $label, $html ) use ( $spm_dash ) {
	echo '<dt>' . esc_html( $label ) . '</dt><dd>' . ( '' !== (string) $html ? $html : esc_html( $spm_dash ) ) . '</dd>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- callers pass escaped HTML.
};
$spm_text = function ( $value ) {
	return '' !== (string) $value ? esc_html( (string) $value ) : '';
};
?>
<div class="wrap spm-wrap spm-details">
	<p class="spm-back"><a href="<?php echo esc_url( $spm_back ); ?>">&larr; <?php esc_html_e( 'Back to applications', 'smartway-practitioner-manager' ); ?></a></p>
	<h1 class="wp-heading-inline"><?php echo esc_html( $spm_title ); ?></h1>
	<span class="spm-title-meta"><span class="spm-ref"><?php echo esc_html( $spm_reference ); ?></span> <?php echo SPM_Admin_Menu::status_badge( $spm_status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
	<hr class="wp-header-end">

	<?php
	if ( class_exists( 'SPM_Admin_Actions' ) ) {
		SPM_Admin_Actions::print_notices();
	}
	?>

	<?php if ( '' !== $spm_get( 'flag' ) ) : ?>
		<div class="notice notice-warning inline spm-flag-notice">
			<p><strong><?php echo esc_html( SPM_Admin_Menu::flag_label( $spm_get( 'flag' ) ) ); ?>:</strong> <?php echo esc_html( SPM_Admin_Menu::flag_help( $spm_get( 'flag' ) ) ); ?></p>
		</div>
	<?php endif; ?>

	<div class="spm-details__grid">
		<div class="spm-details__main">

			<section class="spm-card" aria-labelledby="spm-sec-personal">
				<h2 id="spm-sec-personal"><?php esc_html_e( 'Personal', 'smartway-practitioner-manager' ); ?></h2>
				<dl class="spm-dl">
					<?php
					$spm_row( __( 'Name', 'smartway-practitioner-manager' ), $spm_text( $spm_name ) );
					$spm_row( __( 'Email', 'smartway-practitioner-manager' ), '' !== $spm_email ? '<a href="' . esc_url( 'mailto:' . $spm_email ) . '">' . esc_html( $spm_email ) . '</a>' : '' );
					$spm_row( __( 'Phone', 'smartway-practitioner-manager' ), $spm_text( $spm_get( 'phone' ) ) );
					?>
				</dl>
			</section>

			<section class="spm-card" aria-labelledby="spm-sec-professional">
				<h2 id="spm-sec-professional"><?php esc_html_e( 'Professional', 'smartway-practitioner-manager' ); ?></h2>
				<dl class="spm-dl">
					<?php
					$spm_row( __( 'Profession', 'smartway-practitioner-manager' ), $spm_text( $spm_get( 'profession' ) ) );
					$spm_row( __( 'Practice name', 'smartway-practitioner-manager' ), $spm_text( $spm_get( 'business_name' ) ) );
					$spm_row( __( 'Practice address', 'smartway-practitioner-manager' ), $spm_text( $spm_get( 'business_address' ) ) );

					$spm_site = $spm_get( 'website' );
					$spm_row(
						__( 'Website', 'smartway-practitioner-manager' ),
						( '' !== $spm_site && esc_url( $spm_site ) )
							? '<a href="' . esc_url( $spm_site ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $spm_site ) . '</a>'
							: $spm_text( $spm_site )
					);

					$spm_license = implode( ' · ', array_filter( array( trim( $spm_get( 'license_number' ) ), trim( $spm_get( 'license_state' ) ) ), 'strlen' ) );
					$spm_row( __( 'License number / state', 'smartway-practitioner-manager' ), $spm_text( $spm_license ) );
					$spm_row( __( 'Message', 'smartway-practitioner-manager' ), '' !== $spm_get( 'message' ) ? '<div class="spm-pre">' . esc_html( $spm_get( 'message' ) ) . '</div>' : '' );

					$spm_doc = '';
					if ( ! empty( $spm_app->has_document ) ) {
						if ( $spm_sub_id > 0 && current_user_can( 'manage_options' ) ) {
							$spm_doc_url = wp_nonce_url( admin_url( 'admin-post.php?action=dxd_file&id=' . $spm_sub_id ), 'dxd_file_' . $spm_sub_id );
							$spm_doc     = '<a class="button button-small" href="' . esc_url( $spm_doc_url ) . '">' . esc_html__( 'Download document', 'smartway-practitioner-manager' ) . '</a>';
						} else {
							$spm_doc = esc_html__( 'A document is attached. Administrators can download it.', 'smartway-practitioner-manager' );
						}
					} else {
						$spm_doc = esc_html__( 'No document', 'smartway-practitioner-manager' );
					}
					$spm_row( __( 'Document', 'smartway-practitioner-manager' ), $spm_doc );

					// Other submitted fields (JSON), read-only.
					$spm_extra = json_decode( $spm_get( 'extra' ), true );
					if ( is_array( $spm_extra ) && ! empty( $spm_extra ) ) {
						$spm_extra_html = '<dl class="spm-dl spm-dl--nested">';
						foreach ( $spm_extra as $spm_k => $spm_v ) {
							$spm_v           = is_scalar( $spm_v ) ? (string) $spm_v : wp_json_encode( $spm_v );
							$spm_extra_html .= '<dt>' . esc_html( SPM_Admin_Menu::humanize( $spm_k ) ) . '</dt><dd>' . esc_html( (string) $spm_v ) . '</dd>';
						}
						$spm_extra_html .= '</dl>';
						$spm_row( __( 'Other details', 'smartway-practitioner-manager' ), $spm_extra_html );
					}
					?>
				</dl>
			</section>

			<section class="spm-card" aria-labelledby="spm-sec-application">
				<h2 id="spm-sec-application"><?php esc_html_e( 'Application', 'smartway-practitioner-manager' ); ?></h2>
				<dl class="spm-dl">
					<?php
					$spm_row( __( 'Reference', 'smartway-practitioner-manager' ), esc_html( $spm_reference ) );
					$spm_row( __( 'Registered', 'smartway-practitioner-manager' ), $spm_text( SPM_Admin_Menu::registered_label( $spm_app ) ) );
					$spm_row( __( 'Status', 'smartway-practitioner-manager' ), SPM_Admin_Menu::status_badge( $spm_status ) );
					$spm_row( __( 'Source', 'smartway-practitioner-manager' ), $spm_text( SPM_Admin_Menu::source_label( $spm_get( 'source' ) ) ) );
					if ( '' !== $spm_get( 'consent_at' ) ) {
						$spm_row( __( 'Terms accepted', 'smartway-practitioner-manager' ), $spm_text( SPM_Admin_Menu::format_date( $spm_get( 'consent_at' ) ) ) );
					}

					$spm_reviewed = SPM_Admin_Menu::format_date( $spm_get( 'reviewed_at' ) );
					if ( '' !== $spm_reviewed || (int) $spm_get( 'reviewed_by' ) > 0 ) {
						$spm_row(
							__( 'Reviewed', 'smartway-practitioner-manager' ),
							esc_html(
								trim(
									( '' !== $spm_reviewed ? $spm_reviewed : '' )
									/* translators: %s: admin name */
									. ( (int) $spm_get( 'reviewed_by' ) > 0 ? ' ' . sprintf( __( 'by %s', 'smartway-practitioner-manager' ), SPM_Admin_Menu::actor_name( $spm_get( 'reviewed_by' ) ) ) : '' )
								)
							)
						);
					} else {
						$spm_row( __( 'Reviewed', 'smartway-practitioner-manager' ), esc_html__( 'Not reviewed yet', 'smartway-practitioner-manager' ) );
					}

					$spm_row(
						__( 'Reason shown to the applicant', 'smartway-practitioner-manager' ),
						'' !== $spm_get( 'public_reason' ) ? '<div class="spm-pre">' . esc_html( $spm_get( 'public_reason' ) ) . '</div>' : ''
					);
					$spm_row(
						__( 'Internal notes (admins only)', 'smartway-practitioner-manager' ),
						'' !== $spm_get( 'internal_notes' ) ? '<div class="spm-pre spm-internal">' . esc_html( $spm_get( 'internal_notes' ) ) . '</div>' : ''
					);

					// Linked WordPress account.
					if ( $spm_user ) {
						$spm_account = current_user_can( 'edit_user', $spm_user->ID )
							? '<a href="' . esc_url( get_edit_user_link( $spm_user->ID ) ) . '">' . esc_html( SPM_Admin_Menu::actor_name( $spm_user->ID ) ) . '</a>'
							: esc_html( SPM_Admin_Menu::actor_name( $spm_user->ID ) );
						$spm_account .= ' <span class="spm-muted">' . esc_html( (string) $spm_user->user_email ) . '</span>';
						$spm_roles    = SPM_Admin_Menu::role_names( $spm_user );
						/* translators: %s: comma-separated role names */
						$spm_account .= '<br><span class="spm-muted">' . esc_html( sprintf( __( 'Roles: %s', 'smartway-practitioner-manager' ), ! empty( $spm_roles ) ? implode( ', ', $spm_roles ) : __( 'none', 'smartway-practitioner-manager' ) ) ) . '</span>';
					} elseif ( $spm_user_id > 0 ) {
						/* translators: %d: user ID */
						$spm_account = esc_html( sprintf( __( 'The linked account (#%d) no longer exists.', 'smartway-practitioner-manager' ), $spm_user_id ) );
					} elseif ( $spm_by_email ) {
						$spm_account = esc_html__( 'Not linked yet. An account now uses this email, but it did not when the application was recorded, so approving asks you to confirm the link:', 'smartway-practitioner-manager' ) . ' ';
						$spm_account .= current_user_can( 'edit_user', $spm_by_email->ID )
							? '<a href="' . esc_url( get_edit_user_link( $spm_by_email->ID ) ) . '">' . esc_html( SPM_Admin_Menu::actor_name( $spm_by_email->ID ) ) . '</a>'
							: esc_html( SPM_Admin_Menu::actor_name( $spm_by_email->ID ) );
						$spm_roles    = SPM_Admin_Menu::role_names( $spm_by_email );
						/* translators: %s: comma-separated role names */
						$spm_account .= '<br><span class="spm-muted">' . esc_html( sprintf( __( 'Roles: %s', 'smartway-practitioner-manager' ), ! empty( $spm_roles ) ? implode( ', ', $spm_roles ) : __( 'none', 'smartway-practitioner-manager' ) ) ) . '</span>';
					} else {
						$spm_account = esc_html__( 'No account yet. One is created when the application is approved.', 'smartway-practitioner-manager' );
					}
					$spm_row( __( 'WordPress account', 'smartway-practitioner-manager' ), $spm_account );

					$spm_last_mail = '' !== $spm_get( 'notify_type' )
						? SPM_Admin_Menu::notify_type_label( $spm_get( 'notify_type' ) ) . ' · ' . SPM_Admin_Menu::notify_status_label( $spm_notify )
						: SPM_Admin_Menu::notify_status_label( $spm_notify );
					$spm_row( __( 'Last email', 'smartway-practitioner-manager' ), esc_html( $spm_last_mail ) );

					if ( $spm_sub_id > 0 && current_user_can( 'edit_post', $spm_sub_id ) ) {
						$spm_sub_link = get_edit_post_link( $spm_sub_id );
						if ( $spm_sub_link ) {
							/* translators: %d: post ID */
							$spm_row( __( 'Form submission', 'smartway-practitioner-manager' ), '<a href="' . esc_url( $spm_sub_link ) . '">' . esc_html( sprintf( __( 'Open submission #%d', 'smartway-practitioner-manager' ), $spm_sub_id ) ) . '</a>' );
						}
					}
					?>
				</dl>
			</section>

			<section class="spm-card" aria-labelledby="spm-sec-history">
				<h2 id="spm-sec-history"><?php esc_html_e( 'Activity history', 'smartway-practitioner-manager' ); ?></h2>
				<?php if ( empty( $spm_events ) ) : ?>
					<p class="spm-muted"><?php esc_html_e( 'No activity recorded yet.', 'smartway-practitioner-manager' ); ?></p>
				<?php else : ?>
					<ol class="spm-timeline">
						<?php foreach ( $spm_events as $spm_event ) : ?>
							<?php
							$spm_event = is_array( $spm_event ) ? (object) $spm_event : $spm_event;
							if ( ! is_object( $spm_event ) ) {
								continue;
							}
							$spm_ev_key   = isset( $spm_event->event ) ? (string) $spm_event->event : '';
							$spm_ev_actor = isset( $spm_event->actor_id ) ? (int) $spm_event->actor_id : 0;
							$spm_ev_none  = in_array( $spm_ev_key, array( 'submitted' ), true ) ? __( 'Applicant', 'smartway-practitioner-manager' ) : __( 'System', 'smartway-practitioner-manager' );
							$spm_ev_time  = SPM_Admin_Menu::format_date( isset( $spm_event->created_at ) ? $spm_event->created_at : '' );
							$spm_ev_int   = ! empty( $spm_event->is_internal );
							$spm_ev_msg   = isset( $spm_event->message ) ? trim( (string) $spm_event->message ) : '';
							?>
							<li class="spm-timeline__item spm-timeline__item--<?php echo esc_attr( sanitize_html_class( $spm_ev_key ) ); ?>">
								<div class="spm-timeline__head">
									<strong><?php echo esc_html( SPM_Admin_Menu::event_label( $spm_ev_key ) ); ?></strong>
									<?php if ( $spm_ev_int ) : ?>
										<span class="spm-tag"><?php esc_html_e( 'Internal', 'smartway-practitioner-manager' ); ?></span>
									<?php endif; ?>
								</div>
								<div class="spm-timeline__meta">
									<?php
									/* translators: 1: date and time, 2: person */
									echo esc_html( sprintf( __( '%1$s · %2$s', 'smartway-practitioner-manager' ), '' !== $spm_ev_time ? $spm_ev_time : $spm_dash, SPM_Admin_Menu::actor_name( $spm_ev_actor, $spm_ev_none ) ) );
									?>
								</div>
								<?php if ( '' !== $spm_ev_msg ) : ?>
									<div class="spm-timeline__msg spm-pre"><?php echo esc_html( $spm_ev_msg ); ?></div>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ol>
				<?php endif; ?>
			</section>
		</div>

		<aside class="spm-details__side">
			<section class="spm-card spm-actions" aria-labelledby="spm-sec-decision">
				<h2 id="spm-sec-decision"><?php esc_html_e( 'Decision', 'smartway-practitioner-manager' ); ?></h2>

				<?php if ( 'pending' === $spm_status ) : ?>
					<form method="post" action="<?php echo esc_url( $spm_post_url ); ?>" class="spm-form spm-inline-form"
						data-spm-confirm="<?php /* translators: %s: reference and name */ echo esc_attr( sprintf( __( 'Approve %s? The applicant gets the practitioner role (wholesale prices) and the approval email.', 'smartway-practitioner-manager' ), $spm_who ) ); ?>">
						<input type="hidden" name="action" value="spm_approve" />
						<input type="hidden" name="id" value="<?php echo (int) $spm_id; ?>" />
						<?php echo SPM_Admin_Menu::nonce_fields( $spm_nonce ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<?php if ( ! $spm_user && $spm_by_email ) : ?>
							<p class="spm-confirm-link">
								<label><input type="checkbox" name="confirm_link" value="1" />
								<?php
								/* translators: %d: user ID */
								echo esc_html( sprintf( __( 'Link to this account (#%d). I checked that it belongs to the applicant. Its password is reset and it is signed out; the approval email sends a set-password link to the application email.', 'smartway-practitioner-manager' ), (int) $spm_by_email->ID ) );
								?>
								</label>
							</p>
						<?php endif; ?>
						<button type="submit" class="button button-primary button-large"><?php esc_html_e( 'Approve application', 'smartway-practitioner-manager' ); ?></button>
					</form>
					<button type="button" class="button button-large spm-button-danger" data-spm-toggle="spm-decline" aria-expanded="false" aria-controls="spm-decline"><?php esc_html_e( 'Decline…', 'smartway-practitioner-manager' ); ?></button>
					<p class="description"><?php esc_html_e( 'Approving gives the practitioner role: wholesale prices, the practitioner portal and the practitioner sign-in. A new account gets an email with a link to set a password.', 'smartway-practitioner-manager' ); ?></p>

					<div id="spm-decline" class="spm-panel" hidden>
						<h3><?php esc_html_e( 'Decline this application', 'smartway-practitioner-manager' ); ?></h3>
						<form method="post" action="<?php echo esc_url( $spm_post_url ); ?>" class="spm-form">
							<input type="hidden" name="action" value="spm_decline" />
							<input type="hidden" name="id" value="<?php echo (int) $spm_id; ?>" />
							<?php echo SPM_Admin_Menu::nonce_fields( $spm_nonce ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<div class="spm-field spm-field--public">
								<label for="spm-decline-reason"><?php esc_html_e( 'Reason shown to the applicant (optional, included in the email)', 'smartway-practitioner-manager' ); ?></label>
								<textarea id="spm-decline-reason" name="public_reason" rows="3" maxlength="2000"></textarea>
							</div>
							<div class="spm-field spm-field--internal">
								<label for="spm-decline-note"><?php esc_html_e( 'Internal note (only admins see this)', 'smartway-practitioner-manager' ); ?></label>
								<textarea id="spm-decline-note" name="internal_note" rows="3" maxlength="2000"></textarea>
							</div>
							<p>
								<label><input type="checkbox" name="notify" value="1"<?php checked( SPM_Admin_Menu::decline_email_default() ); ?> /> <?php esc_html_e( 'Send the decline email', 'smartway-practitioner-manager' ); ?></label>
							</p>
							<p class="spm-panel__buttons">
								<button type="submit" class="button spm-button-danger"><?php esc_html_e( 'Decline application', 'smartway-practitioner-manager' ); ?></button>
								<button type="button" class="button-link" data-spm-toggle="spm-decline"><?php esc_html_e( 'Cancel', 'smartway-practitioner-manager' ); ?></button>
							</p>
						</form>
					</div>

				<?php elseif ( 'approved' === $spm_status ) : ?>
					<p><?php esc_html_e( 'This practitioner is approved.', 'smartway-practitioner-manager' ); ?></p>
					<button type="button" class="button spm-button-danger" data-spm-toggle="spm-revoke" aria-expanded="false" aria-controls="spm-revoke"><?php esc_html_e( 'Revoke practitioner access…', 'smartway-practitioner-manager' ); ?></button>

					<div id="spm-revoke" class="spm-panel" hidden>
						<h3><?php esc_html_e( 'Revoke practitioner access', 'smartway-practitioner-manager' ); ?></h3>
						<p><?php esc_html_e( 'This removes the practitioner role. Wholesale prices, the practitioner portal and the referral link stop at once. The account keeps its customer access and its orders; its earlier roles are restored.', 'smartway-practitioner-manager' ); ?></p>
						<form method="post" action="<?php echo esc_url( $spm_post_url ); ?>" class="spm-form"
							data-spm-confirm="<?php /* translators: %s: reference and name */ echo esc_attr( sprintf( __( 'Revoke practitioner access for %s? Wholesale prices stop at once.', 'smartway-practitioner-manager' ), $spm_who ) ); ?>">
							<input type="hidden" name="action" value="spm_revoke" />
							<input type="hidden" name="id" value="<?php echo (int) $spm_id; ?>" />
							<?php echo SPM_Admin_Menu::nonce_fields( $spm_nonce ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<div class="spm-field spm-field--public">
								<label for="spm-revoke-reason"><?php esc_html_e( 'Reason shown to the applicant (optional, included in the email)', 'smartway-practitioner-manager' ); ?></label>
								<textarea id="spm-revoke-reason" name="public_reason" rows="3" maxlength="2000"></textarea>
							</div>
							<div class="spm-field spm-field--internal">
								<label for="spm-revoke-note"><?php esc_html_e( 'Internal note (only admins see this)', 'smartway-practitioner-manager' ); ?></label>
								<textarea id="spm-revoke-note" name="internal_note" rows="3" maxlength="2000"></textarea>
							</div>
							<p>
								<label><input type="checkbox" name="notify" value="1" /> <?php esc_html_e( 'Send the decline email', 'smartway-practitioner-manager' ); ?></label>
							</p>
							<p>
								<label><input type="checkbox" name="confirm_revoke" value="1" required /> <?php esc_html_e( 'I understand that this removes practitioner access from this account.', 'smartway-practitioner-manager' ); ?></label>
							</p>
							<p class="spm-panel__buttons">
								<button type="submit" class="button spm-button-danger"><?php esc_html_e( 'Revoke access', 'smartway-practitioner-manager' ); ?></button>
								<button type="button" class="button-link" data-spm-toggle="spm-revoke"><?php esc_html_e( 'Cancel', 'smartway-practitioner-manager' ); ?></button>
							</p>
						</form>
					</div>

				<?php elseif ( 'declined' === $spm_status ) : ?>
					<p><?php esc_html_e( 'This application was declined. Reopen it to review it again.', 'smartway-practitioner-manager' ); ?></p>
					<form method="post" action="<?php echo esc_url( $spm_post_url ); ?>" class="spm-form"
						data-spm-confirm="<?php /* translators: %s: reference and name */ echo esc_attr( sprintf( __( 'Reopen %s? It moves back to pending. No email is sent.', 'smartway-practitioner-manager' ), $spm_who ) ); ?>">
						<input type="hidden" name="action" value="spm_reopen" />
						<input type="hidden" name="id" value="<?php echo (int) $spm_id; ?>" />
						<?php echo SPM_Admin_Menu::nonce_fields( $spm_nonce ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<button type="submit" class="button"><?php esc_html_e( 'Reopen (move back to pending)', 'smartway-practitioner-manager' ); ?></button>
					</form>
				<?php else : ?>
					<p><?php esc_html_e( 'This status has no actions.', 'smartway-practitioner-manager' ); ?></p>
				<?php endif; ?>
			</section>

			<section class="spm-card" aria-labelledby="spm-sec-email">
				<h2 id="spm-sec-email"><?php esc_html_e( 'Email', 'smartway-practitioner-manager' ); ?></h2>
				<p>
					<?php esc_html_e( 'Last email:', 'smartway-practitioner-manager' ); ?>
					<strong><?php echo esc_html( $spm_last_mail ); ?></strong>
				</p>
				<?php if ( in_array( $spm_status, array( 'pending', 'approved', 'declined' ), true ) ) : ?>
					<?php
					$spm_resend_what = array(
						'pending'  => __( 'the “application received” email', 'smartway-practitioner-manager' ),
						'approved' => __( 'the approval email', 'smartway-practitioner-manager' ),
						'declined' => __( 'the decline email (with the saved reason)', 'smartway-practitioner-manager' ),
					);
					?>
					<form method="post" action="<?php echo esc_url( $spm_post_url ); ?>" class="spm-form"
						data-spm-confirm="<?php /* translators: 1: which email, 2: address */ echo esc_attr( sprintf( __( 'Send %1$s again to %2$s?', 'smartway-practitioner-manager' ), $spm_resend_what[ $spm_status ], $spm_email ) ); ?>">
						<input type="hidden" name="action" value="spm_resend" />
						<input type="hidden" name="id" value="<?php echo (int) $spm_id; ?>" />
						<?php echo SPM_Admin_Menu::nonce_fields( $spm_nonce ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<button type="submit" class="button"><?php echo esc_html( $spm_retry ? __( 'Retry email', 'smartway-practitioner-manager' ) : __( 'Resend last email', 'smartway-practitioner-manager' ) ); ?></button>
					</form>
					<p class="description">
						<?php
						/* translators: %s: which email */
						echo esc_html( sprintf( __( 'Sends %s, the one that matches the current status.', 'smartway-practitioner-manager' ), $spm_resend_what[ $spm_status ] ) );
						?>
					</p>
				<?php endif; ?>
			</section>

			<section class="spm-card" aria-labelledby="spm-sec-note">
				<h2 id="spm-sec-note"><?php esc_html_e( 'Add internal note', 'smartway-practitioner-manager' ); ?></h2>
				<form method="post" action="<?php echo esc_url( $spm_post_url ); ?>" class="spm-form">
					<input type="hidden" name="action" value="spm_note" />
					<input type="hidden" name="id" value="<?php echo (int) $spm_id; ?>" />
					<?php echo SPM_Admin_Menu::nonce_fields( $spm_nonce ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<label for="spm-note" class="screen-reader-text"><?php esc_html_e( 'Internal note', 'smartway-practitioner-manager' ); ?></label>
					<textarea id="spm-note" name="note" rows="3" class="widefat" maxlength="2000" required></textarea>
					<p class="description"><?php esc_html_e( 'Only admins see notes. They are never emailed or shown to the applicant.', 'smartway-practitioner-manager' ); ?></p>
					<p><button type="submit" class="button"><?php esc_html_e( 'Add note', 'smartway-practitioner-manager' ); ?></button></p>
				</form>
			</section>
		</aside>
	</div>
</div>
