<?php
/**
 * Import existing records tab: the dry-run report of SPM_Migration::report(), then an explicit "Run import" POST.
 *
 * Included from dashboard.php (capability already checked by the page).
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$spm_available = class_exists( 'SPM_Migration' ) && method_exists( 'SPM_Migration', 'report' ) && method_exists( 'SPM_Migration', 'run_batch' );
$spm_report    = null;
$spm_error     = '';
if ( $spm_available ) {
	try {
		$spm_report = SPM_Migration::report();
		if ( is_wp_error( $spm_report ) ) {
			$spm_error  = $spm_report->get_error_message();
			$spm_report = null;
		}
	} catch ( Throwable $spm_e ) {
		$spm_error = $spm_e->getMessage();
	}
}

$spm_state    = get_option( 'spm_migration', array() );
$spm_state    = is_array( $spm_state ) ? $spm_state : ( is_object( $spm_state ) ? get_object_vars( $spm_state ) : array() );
$spm_last_run = isset( $spm_state['last_run'] ) ? SPM_Admin_Menu::format_date( (string) $spm_state['last_run'] ) : '';
$spm_done     = ! empty( $spm_state['done'] );
$spm_total    = isset( $spm_state['total'] ) ? (int) $spm_state['total'] : 0;
// Resume point: the redirect's spm_offset, else the stored progress of an unfinished run.
$spm_offset   = isset( $_GET['spm_offset'] ) ? absint( wp_unslash( $_GET['spm_offset'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
if ( 0 === $spm_offset && ! $spm_done && isset( $spm_state['offset'] ) ) {
	$spm_offset = (int) $spm_state['offset'];
}
$spm_continue = ! $spm_done && $spm_offset > 0 && ( 0 === $spm_total || $spm_offset < $spm_total );
$spm_post_url = admin_url( 'admin-post.php' );
?>
<div class="spm-tab spm-tab--migration">
	<h2><?php esc_html_e( 'Import existing records', 'smartway-practitioner-manager' ); ?></h2>
	<p><?php esc_html_e( 'Practitioners who had the practitioner role before this plugin, and practitioner form submissions sent before it, have no application record yet. The report below reads them without changing anything. The import then creates the missing records.', 'smartway-practitioner-manager' ); ?></p>
	<ul class="spm-list">
		<li><?php esc_html_e( 'Users with the practitioner role become approved records (imported or manual). Their approval date is unknown.', 'smartway-practitioner-manager' ); ?></li>
		<li><?php esc_html_e( 'Form submissions become records with the status they really have. Unclear ones become pending with a flag for you to check.', 'smartway-practitioner-manager' ); ?></li>
		<li><?php esc_html_e( 'The import never changes a user’s roles or details and never sends an email. It skips what is already imported, so you can run it again safely (for example after a data sync).', 'smartway-practitioner-manager' ); ?></li>
	</ul>

	<?php if ( ! $spm_available ) : ?>
		<div class="notice notice-error inline"><p><?php esc_html_e( 'The import service is not loaded.', 'smartway-practitioner-manager' ); ?></p></div>
	<?php else : ?>

		<section class="spm-card" aria-labelledby="spm-mig-status">
			<h3 id="spm-mig-status"><?php esc_html_e( 'Import status', 'smartway-practitioner-manager' ); ?></h3>
			<dl class="spm-dl">
				<dt><?php esc_html_e( 'Last run', 'smartway-practitioner-manager' ); ?></dt>
				<dd><?php echo esc_html( '' !== $spm_last_run ? $spm_last_run : __( 'Never', 'smartway-practitioner-manager' ) ); ?></dd>
				<dt><?php esc_html_e( 'Finished', 'smartway-practitioner-manager' ); ?></dt>
				<dd><?php echo esc_html( $spm_done ? __( 'Yes', 'smartway-practitioner-manager' ) : __( 'No', 'smartway-practitioner-manager' ) ); ?></dd>
				<?php if ( $spm_continue && $spm_total > 0 ) : ?>
					<dt><?php esc_html_e( 'Progress', 'smartway-practitioner-manager' ); ?></dt>
					<dd>
						<?php
						/* translators: 1: records done, 2: records in total */
						echo esc_html( sprintf( __( '%1$s of %2$s records', 'smartway-practitioner-manager' ), number_format_i18n( $spm_offset ), number_format_i18n( $spm_total ) ) );
						?>
					</dd>
				<?php endif; ?>
				<?php if ( isset( $spm_state['counts'] ) && ! empty( $spm_state['counts'] ) ) : ?>
					<dt><?php esc_html_e( 'Totals since the import started', 'smartway-practitioner-manager' ); ?></dt>
					<dd><?php echo SPM_Admin_Menu::render_report_value( $spm_state['counts'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by render_report_value(). ?></dd>
				<?php endif; ?>
			</dl>

			<div class="spm-mig-actions">
				<?php if ( $spm_continue ) : ?>
					<form method="post" action="<?php echo esc_url( $spm_post_url ); ?>" class="spm-form spm-inline-form">
						<input type="hidden" name="action" value="spm_migrate" />
						<input type="hidden" name="offset" value="<?php echo (int) $spm_offset; ?>" />
						<?php echo SPM_Admin_Menu::nonce_fields( 'spm_migrate' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Continue', 'smartway-practitioner-manager' ); ?></button>
					</form>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( $spm_post_url ); ?>" class="spm-form spm-inline-form"
					data-spm-confirm="<?php esc_attr_e( 'Run the import now? It creates application records for existing practitioners and submissions. It changes no roles and sends no email.', 'smartway-practitioner-manager' ); ?>">
					<input type="hidden" name="action" value="spm_migrate" />
					<input type="hidden" name="offset" value="0" />
					<?php echo SPM_Admin_Menu::nonce_fields( 'spm_migrate' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<button type="submit" class="button<?php echo $spm_continue ? '' : ' button-primary'; ?>"><?php echo esc_html( $spm_continue ? __( 'Start again from the beginning', 'smartway-practitioner-manager' ) : __( 'Run import', 'smartway-practitioner-manager' ) ); ?></button>
				</form>
			</div>
			<p class="description"><?php esc_html_e( 'Each request imports for about 12 seconds. When there is more to do, a Continue button appears.', 'smartway-practitioner-manager' ); ?></p>
		</section>

		<section class="spm-card spm-report" aria-labelledby="spm-mig-report">
			<h3 id="spm-mig-report"><?php esc_html_e( 'Report (dry run, nothing changed)', 'smartway-practitioner-manager' ); ?></h3>
			<?php if ( '' !== $spm_error ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $spm_error ); ?></p></div>
			<?php elseif ( ! is_array( $spm_report ) || empty( $spm_report ) ) : ?>
				<p class="spm-muted"><?php esc_html_e( 'The report is empty.', 'smartway-practitioner-manager' ); ?></p>
			<?php elseif ( isset( $spm_report['summary'] ) && is_array( $spm_report['summary'] ) ) : ?>
				<?php
				// SPM_Migration::report(): summary rows (label, value), then up to 50 uncertain submissions.
				if ( ! empty( $spm_report['generated_at'] ) ) {
					/* translators: %s: date and time */
					echo '<p class="spm-muted">' . esc_html( sprintf( __( 'Counted on %s.', 'smartway-practitioner-manager' ), SPM_Admin_Menu::format_date( (string) $spm_report['generated_at'] ) ) ) . '</p>';
				}
				echo '<table class="widefat striped spm-summary-table"><tbody>';
				foreach ( $spm_report['summary'] as $spm_line ) {
					$spm_line = is_object( $spm_line ) ? get_object_vars( $spm_line ) : (array) $spm_line;
					if ( ! isset( $spm_line['label'] ) ) {
						continue;
					}
					$spm_label  = (string) $spm_line['label'];
					$spm_is_sub = 0 === strpos( $spm_label, '…' );
					echo '<tr' . ( $spm_is_sub ? ' class="spm-summary-sub"' : '' ) . '><th scope="row">' . esc_html( $spm_label ) . '</th><td class="spm-num">'
						. SPM_Admin_Menu::render_report_value( isset( $spm_line['value'] ) ? $spm_line['value'] : '' ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by render_report_value().
						. '</td></tr>';
				}
				echo '</tbody></table>';

				$spm_uncertain = isset( $spm_report['uncertain'] ) && is_array( $spm_report['uncertain'] ) ? $spm_report['uncertain'] : array();
				$spm_flagged   = isset( $spm_report['uncertain_total'] ) ? (int) $spm_report['uncertain_total'] : count( $spm_uncertain );
				echo '<h4>' . esc_html__( 'Records that need a check', 'smartway-practitioner-manager' ) . '</h4>';
				if ( empty( $spm_uncertain ) ) {
					echo '<p class="spm-muted">' . esc_html__( 'None. Every submission has a clear status.', 'smartway-practitioner-manager' ) . '</p>';
				} else {
					echo '<p>' . esc_html(
						sprintf(
							/* translators: 1: number shown, 2: number flagged */
							__( 'Showing %1$s of %2$s. They are imported as pending with a flag, so you can decide each one in the list.', 'smartway-practitioner-manager' ),
							number_format_i18n( count( $spm_uncertain ) ),
							number_format_i18n( max( $spm_flagged, count( $spm_uncertain ) ) )
						)
					) . ' <a href="' . esc_url( SPM_Admin_Menu::url( array( 'flag' => 'any' ) ) ) . '">' . esc_html__( 'Show flagged records in the list', 'smartway-practitioner-manager' ) . '</a></p>';
					$spm_heads = array(
						__( 'Submission', 'smartway-practitioner-manager' ),
						__( 'Name', 'smartway-practitioner-manager' ),
						__( 'Email', 'smartway-practitioner-manager' ),
						__( 'Account', 'smartway-practitioner-manager' ),
						__( 'Check', 'smartway-practitioner-manager' ),
						__( 'Note', 'smartway-practitioner-manager' ),
						__( 'Imported', 'smartway-practitioner-manager' ),
					);
					echo '<div class="spm-table-scroll"><table class="widefat striped spm-report-table"><thead><tr>';
					foreach ( $spm_heads as $spm_head ) {
						echo '<th scope="col">' . esc_html( $spm_head ) . '</th>';
					}
					echo '</tr></thead><tbody>';
					foreach ( $spm_uncertain as $spm_rec ) {
						$spm_rec   = is_object( $spm_rec ) ? get_object_vars( $spm_rec ) : (array) $spm_rec;
						$spm_sid   = isset( $spm_rec['submission_id'] ) ? (int) $spm_rec['submission_id'] : 0;
						$spm_uid   = isset( $spm_rec['user_id'] ) ? (int) $spm_rec['user_id'] : 0;
						$spm_edit  = isset( $spm_rec['edit_url'] ) ? (string) $spm_rec['edit_url'] : '';
						$spm_rflag = isset( $spm_rec['flag'] ) ? (string) $spm_rec['flag'] : '';
						echo '<tr>';
						if ( '' !== $spm_edit && $spm_sid > 0 ) {
							echo '<td><a href="' . esc_url( $spm_edit ) . '">#' . esc_html( (string) $spm_sid ) . '</a></td>';
						} else {
							echo '<td>' . esc_html( $spm_sid > 0 ? '#' . $spm_sid : '—' ) . '</td>';
						}
						echo '<td>' . esc_html( isset( $spm_rec['name'] ) && '' !== (string) $spm_rec['name'] ? (string) $spm_rec['name'] : '—' ) . '</td>';
						echo '<td>' . esc_html( isset( $spm_rec['email'] ) && '' !== (string) $spm_rec['email'] ? (string) $spm_rec['email'] : '—' ) . '</td>';
						if ( $spm_uid > 0 && current_user_can( 'edit_user', $spm_uid ) ) {
							echo '<td><a href="' . esc_url( get_edit_user_link( $spm_uid ) ) . '">' . esc_html( SPM_Admin_Menu::actor_name( $spm_uid ) ) . '</a></td>';
						} else {
							echo '<td>' . esc_html( $spm_uid > 0 ? SPM_Admin_Menu::actor_name( $spm_uid ) : '—' ) . '</td>';
						}
						if ( '' !== $spm_rflag ) {
							echo '<td><span class="spm-flag" title="' . esc_attr( SPM_Admin_Menu::flag_help( $spm_rflag ) ) . '">' . esc_html( SPM_Admin_Menu::flag_label( $spm_rflag ) ) . '</span></td>';
						} else {
							echo '<td>—</td>';
						}
						echo '<td>' . esc_html( isset( $spm_rec['note'] ) && '' !== (string) $spm_rec['note'] ? (string) $spm_rec['note'] : '—' ) . '</td>';
						echo '<td>' . esc_html( ! empty( $spm_rec['imported'] ) ? __( 'Yes', 'smartway-practitioner-manager' ) : __( 'Not yet', 'smartway-practitioner-manager' ) ) . '</td>';
						echo '</tr>';
					}
					echo '</tbody></table></div>';
				}

				if ( isset( $spm_report['applications'] ) && is_array( $spm_report['applications'] ) ) {
					$spm_ac = $spm_report['applications'];
					echo '<p class="spm-muted">' . esc_html(
						sprintf(
							/* translators: 1: total, 2: pending, 3: approved, 4: declined */
							__( 'Application records now: %1$s in total · %2$s pending · %3$s approved · %4$s declined.', 'smartway-practitioner-manager' ),
							number_format_i18n( isset( $spm_ac['total'] ) ? (int) $spm_ac['total'] : 0 ),
							number_format_i18n( isset( $spm_ac['pending'] ) ? (int) $spm_ac['pending'] : 0 ),
							number_format_i18n( isset( $spm_ac['approved'] ) ? (int) $spm_ac['approved'] : 0 ),
							number_format_i18n( isset( $spm_ac['declined'] ) ? (int) $spm_ac['declined'] : 0 )
						)
					) . '</p>';
				}
				?>
			<?php else : ?>
				<?php
				// Unknown report shape: scalars first as one summary list, then each group or record list under its own heading.
				$spm_scalars = array();
				$spm_groups  = array();
				foreach ( $spm_report as $spm_key => $spm_value ) {
					if ( is_array( $spm_value ) || is_object( $spm_value ) ) {
						$spm_groups[ $spm_key ] = $spm_value;
					} else {
						$spm_scalars[ $spm_key ] = $spm_value;
					}
				}
				if ( ! empty( $spm_scalars ) ) {
					echo SPM_Admin_Menu::render_report_value( $spm_scalars ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by render_report_value().
				}
				foreach ( $spm_groups as $spm_key => $spm_value ) {
					echo '<h4>' . esc_html( SPM_Admin_Menu::humanize( $spm_key ) ) . '</h4>';
					echo SPM_Admin_Menu::render_report_value( $spm_value ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by render_report_value().
				}
				?>
			<?php endif; ?>
		</section>

	<?php endif; ?>
</div>
