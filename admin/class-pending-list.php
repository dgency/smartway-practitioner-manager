<?php
/**
 * List table of pending applications (Pending Practitioner page).
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'SPM_Practitioner_List' ) ) {
	require_once dirname( __FILE__ ) . '/class-practitioner-list.php';
}

/**
 * The same table, always filtered to pending, with explicit View details / Approve / Decline buttons per row.
 */
class SPM_Pending_List extends SPM_Practitioner_List {

	/**
	 * Mode (forces status pending in SPM_Admin_Menu::sanitize_filters()).
	 *
	 * @var string
	 */
	protected $list_mode = 'pending';

	/**
	 * Columns plus the buttons column.
	 *
	 * @return array
	 */
	public function get_columns() {
		$columns            = parent::get_columns();
		$columns['actions'] = __( 'Actions', 'smartway-practitioner-manager' );
		return $columns;
	}

	/**
	 * No status views on this page (everything here is pending).
	 *
	 * @return array
	 */
	protected function get_views() {
		return array();
	}

	/**
	 * Only "View" as a row action: the decisions are the buttons in the Actions column.
	 *
	 * @param object $item Row.
	 * @return array
	 */
	protected function row_action_links( $item ) {
		return array(
			'view' => '<a href="' . esc_url( SPM_Admin_Menu::view_url( $item->id, 'pending' ) ) . '">' . esc_html__( 'View', 'smartway-practitioner-manager' ) . '</a>',
		);
	}

	/**
	 * View details · Approve · Decline.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function column_actions( $item ) {
		$view = SPM_Admin_Menu::view_url( $item->id, 'pending' );
		$html = '<div class="spm-row-buttons">';
		$html .= '<a class="button button-small" href="' . esc_url( $view ) . '">' . esc_html__( 'View details', 'smartway-practitioner-manager' ) . '</a>';
		if ( 'pending' === (string) $item->status ) {
			$html .= $this->form_button( 'approve', $item, __( 'Approve', 'smartway-practitioner-manager' ), 'button button-small button-primary' );
			$html .= '<a class="button button-small spm-button-danger" href="' . esc_url( $view . '#spm-decline' ) . '">' . esc_html__( 'Decline', 'smartway-practitioner-manager' ) . '</a>';
		}
		return $html . '</div>';
	}

	/**
	 * Empty state.
	 *
	 * @return void
	 */
	public function no_items() {
		if ( $this->has_filters() ) {
			esc_html_e( 'No pending applications match your search or dates.', 'smartway-practitioner-manager' );
			return;
		}
		esc_html_e( 'No applications are waiting for review.', 'smartway-practitioner-manager' );
	}
}
