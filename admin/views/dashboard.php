<?php
/**
 * All Practitioner / Pending Practitioner page: summary cards, status views, search, date filter, list table,
 * and on the All page the tabs Email previews, Import existing records and Settings.
 *
 * Variables: $data = array( 'mode' => all|pending, 'tab' => ''|emails|migration|settings,
 *                           'table' => SPM_Practitioner_List|null, 'counts' => array ).
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$spm_mode       = ( isset( $data['mode'] ) && 'pending' === $data['mode'] ) ? 'pending' : 'all';
$spm_tab        = isset( $data['tab'] ) ? (string) $data['tab'] : '';
$spm_counts     = isset( $data['counts'] ) && is_array( $data['counts'] ) ? $data['counts'] : SPM_Admin_Menu::get_counts();
$spm_table      = isset( $data['table'] ) ? $data['table'] : null;
$spm_is_pending = 'pending' === $spm_mode;
$spm_tabs       = array(
	''          => __( 'Applications', 'smartway-practitioner-manager' ),
	'emails'    => __( 'Email previews', 'smartway-practitioner-manager' ),
	'migration' => __( 'Import existing records', 'smartway-practitioner-manager' ),
	'settings'  => __( 'Settings', 'smartway-practitioner-manager' ),
);
?>
<div class="wrap spm-wrap">
	<h1 class="wp-heading-inline">
		<?php
		echo esc_html(
			$spm_is_pending
				? __( 'Pending practitioner applications', 'smartway-practitioner-manager' )
				: __( 'Practitioners', 'smartway-practitioner-manager' )
		);
		?>
	</h1>
	<?php if ( ! $spm_is_pending && '' === $spm_tab && $spm_counts['pending'] > 0 ) : ?>
		<a href="<?php echo esc_url( SPM_Admin_Menu::pending_url() ); ?>" class="page-title-action">
			<?php
			/* translators: %s: number of pending applications */
			echo esc_html( sprintf( __( 'Review pending (%s)', 'smartway-practitioner-manager' ), number_format_i18n( $spm_counts['pending'] ) ) );
			?>
		</a>
	<?php endif; ?>
	<hr class="wp-header-end">

	<?php
	if ( class_exists( 'SPM_Admin_Actions' ) ) {
		SPM_Admin_Actions::print_notices();
	}
	?>

	<?php if ( ! $spm_is_pending ) : ?>
		<nav class="nav-tab-wrapper wp-clearfix spm-tabs" aria-label="<?php esc_attr_e( 'Practitioner manager sections', 'smartway-practitioner-manager' ); ?>">
			<?php foreach ( $spm_tabs as $spm_key => $spm_label ) : ?>
				<?php $spm_active = ( (string) $spm_key === $spm_tab ); ?>
				<a href="<?php echo esc_url( SPM_Admin_Menu::url( '' === (string) $spm_key ? array() : array( 'tab' => $spm_key ) ) ); ?>" class="nav-tab<?php echo $spm_active ? ' nav-tab-active' : ''; ?>"<?php echo $spm_active ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $spm_label ); ?></a>
			<?php endforeach; ?>
		</nav>
	<?php endif; ?>

	<?php if ( '' === $spm_tab ) : ?>

		<?php if ( ! $spm_is_pending ) : ?>
			<?php
			$spm_filters = SPM_Admin_Menu::sanitize_filters( wp_unslash( $_GET ), 'all' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$spm_cards   = array(
				''         => array( __( 'Total', 'smartway-practitioner-manager' ), $spm_counts['total'] ),
				'pending'  => array( __( 'Pending', 'smartway-practitioner-manager' ), $spm_counts['pending'] ),
				'approved' => array( __( 'Approved', 'smartway-practitioner-manager' ), $spm_counts['approved'] ),
				'declined' => array( __( 'Declined', 'smartway-practitioner-manager' ), $spm_counts['declined'] ),
			);
			?>
			<div class="spm-stats" role="list">
				<?php foreach ( $spm_cards as $spm_status => $spm_card ) : ?>
					<?php $spm_current = ( (string) $spm_status === $spm_filters['status'] ); ?>
					<a role="listitem" class="spm-stat spm-stat--<?php echo esc_attr( '' === (string) $spm_status ? 'total' : $spm_status ); ?><?php echo $spm_current ? ' is-current' : ''; ?>" href="<?php echo esc_url( SPM_Admin_Menu::url( array( 'status' => $spm_status ) ) ); ?>"<?php echo $spm_current ? ' aria-current="page"' : ''; ?>>
						<span class="spm-stat__label"><?php echo esc_html( $spm_card[0] ); ?></span>
						<span class="spm-stat__value"><?php echo esc_html( number_format_i18n( (int) $spm_card[1] ) ); ?></span>
					</a>
				<?php endforeach; ?>
			</div>
		<?php else : ?>
			<p class="spm-pending-summary">
				<?php
				if ( $spm_counts['pending'] > 0 ) {
					/* translators: %s: number of applications */
					echo esc_html( sprintf( _n( '%s application is waiting for review.', '%s applications are waiting for review.', $spm_counts['pending'], 'smartway-practitioner-manager' ), number_format_i18n( $spm_counts['pending'] ) ) );
				} else {
					esc_html_e( 'No applications are waiting for review.', 'smartway-practitioner-manager' );
				}
				?>
				<a href="<?php echo esc_url( SPM_Admin_Menu::url() ); ?>"><?php esc_html_e( 'See all applications', 'smartway-practitioner-manager' ); ?></a>
			</p>
		<?php endif; ?>

		<?php if ( $spm_table instanceof SPM_Practitioner_List ) : ?>
			<?php
			$spm_table->prepare_items();
			$spm_table->views();
			?>
			<form id="spm-list-form" class="spm-list-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-spm-list data-spm-none="<?php esc_attr_e( 'Select at least one application first.', 'smartway-practitioner-manager' ); ?>">
				<?php /* First submit button: Enter in a search, date or page field filters; it never runs a bulk action. */ ?>
				<button type="submit" name="spm_default" value="1" class="spm-default-submit" tabindex="-1" aria-hidden="true"><?php esc_html_e( 'Search', 'smartway-practitioner-manager' ); ?></button>
				<?php
				$spm_table->hidden_fields();
				$spm_table->search_box( esc_html__( 'Search applications', 'smartway-practitioner-manager' ), 'spm-search' );
				$spm_table->display();
				?>
			</form>
			<?php $spm_table->print_row_forms(); ?>
			<p class="description spm-search-help"><?php esc_html_e( 'Search by name, email, practice name, reference (PR-00012) or ID.', 'smartway-practitioner-manager' ); ?></p>
		<?php else : ?>
			<div class="notice notice-error inline"><p><?php esc_html_e( 'The application list could not be loaded.', 'smartway-practitioner-manager' ); ?></p></div>
		<?php endif; ?>

	<?php elseif ( in_array( $spm_tab, array( 'emails', 'migration', 'settings' ), true ) ) : ?>
		<?php include dirname( __FILE__ ) . '/' . $spm_tab . '.php'; ?>
	<?php endif; ?>
</div>
