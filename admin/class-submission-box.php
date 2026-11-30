<?php
/**
 * "Practitioner application" meta box on the design plugin's dxd_submission edit screen.
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shows the status of the application linked to a practitioner form submission and links to the manager.
 * Decisions are made in the manager (one approval path); the design's old "Practitioner account" box is
 * removed by SPM_Access_Control.
 */
class SPM_Submission_Box {

	/** Capability. */
	const CAP = 'manage_smartway_practitioners';

	/**
	 * Per-request cache: submission ID => application row or false.
	 *
	 * @var array
	 */
	protected static $cache = array();

	/**
	 * Adds the hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'add_meta_boxes_dxd_submission', array( $this, 'add_box' ), 20 );
	}

	/**
	 * Registers the box for practitioner submissions only.
	 *
	 * @param WP_Post $post Submission.
	 * @return void
	 */
	public function add_box( $post ) {
		if ( ! $post instanceof WP_Post || ! current_user_can( self::CAP ) ) {
			return;
		}
		if ( 'practitioner' !== get_post_meta( $post->ID, '_dxd_form', true ) ) {
			return;
		}
		add_meta_box(
			'spm_application',
			__( 'Practitioner application', 'smartway-practitioner-manager' ),
			array( $this, 'render' ),
			'dxd_submission',
			'side',
			'high'
		);
	}

	/**
	 * Box content: status badge, reference, dates, flag, link to the manager.
	 *
	 * @param WP_Post $post Submission.
	 * @return void
	 */
	public function render( $post ) {
		$app = self::find_for_submission( (int) $post->ID );
		echo '<div class="spm-box">';
		if ( ! $app ) {
			echo '<p>' . esc_html__( 'This submission is not in the Practitioner manager yet.', 'smartway-practitioner-manager' ) . '</p>';
			echo '<p><a class="button" href="' . esc_url( SPM_Admin_Menu::url( array( 'tab' => 'migration' ) ) ) . '">' . esc_html__( 'Import existing records', 'smartway-practitioner-manager' ) . '</a></p>';
			echo '</div>';
			return;
		}

		$reference = class_exists( 'SPM_Applications' ) ? SPM_Applications::reference( $app ) : '';
		echo '<p class="spm-box__status">' . SPM_Admin_Menu::status_badge( $app->status ) . ' <span class="spm-ref">' . esc_html( $reference ) . '</span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge is escaped.

		$submitted = SPM_Admin_Menu::format_date( isset( $app->submitted_at ) ? $app->submitted_at : '' );
		if ( '' !== $submitted ) {
			/* translators: %s: date */
			echo '<p>' . esc_html( sprintf( __( 'Registered: %s', 'smartway-practitioner-manager' ), $submitted ) ) . '</p>';
		}
		$reviewed = SPM_Admin_Menu::format_date( isset( $app->reviewed_at ) ? $app->reviewed_at : '' );
		if ( '' !== $reviewed ) {
			/* translators: 1: date, 2: name */
			echo '<p>' . esc_html( sprintf( __( 'Reviewed: %1$s by %2$s', 'smartway-practitioner-manager' ), $reviewed, SPM_Admin_Menu::actor_name( isset( $app->reviewed_by ) ? $app->reviewed_by : 0 ) ) ) . '</p>';
		}
		if ( ! empty( $app->flag ) ) {
			echo '<p class="spm-box__flag"><span class="spm-flag">' . esc_html( SPM_Admin_Menu::flag_label( $app->flag ) ) . '</span> ' . esc_html( SPM_Admin_Menu::flag_help( $app->flag ) ) . '</p>';
		}
		echo '<p><a class="button button-primary" href="' . esc_url( SPM_Admin_Menu::view_url( $app->id ) ) . '">' . esc_html__( 'Open in Practitioner manager', 'smartway-practitioner-manager' ) . '</a></p>';
		if ( 'pending' === (string) $app->status ) {
			echo '<p class="description">' . esc_html__( 'Approve or decline the application in the Practitioner manager.', 'smartway-practitioner-manager' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * The application row stored for a submission (SPM_Applications::find_by_submission() when CORE has it;
	 * otherwise the applicant email from _dxd_fields narrows SPM_Applications::query() to a few rows).
	 *
	 * @param int $submission_id dxd_submission post ID.
	 * @return object|null
	 */
	public static function find_for_submission( $submission_id ) {
		$submission_id = (int) $submission_id;
		if ( $submission_id <= 0 || ! class_exists( 'SPM_Applications' ) ) {
			return null;
		}
		if ( array_key_exists( $submission_id, self::$cache ) ) {
			return self::$cache[ $submission_id ] ? self::$cache[ $submission_id ] : null;
		}

		$found = null;
		if ( method_exists( 'SPM_Applications', 'find_by_submission' ) ) {
			$found = SPM_Applications::find_by_submission( $submission_id );
		} else {
			$fields = json_decode( (string) get_post_meta( $submission_id, '_dxd_fields', true ), true );
			$email  = ( is_array( $fields ) && isset( $fields['email'] ) ) ? sanitize_email( (string) $fields['email'] ) : '';
			if ( '' !== $email ) {
				$result = SPM_Applications::query(
					array(
						'status'   => '',
						'search'   => $email,
						'per_page' => 100,
						'paged'    => 1,
						'orderby'  => 'submitted_at',
						'order'    => 'DESC',
					)
				);
				$items  = ( is_array( $result ) && isset( $result['items'] ) ) ? (array) $result['items'] : array();
				foreach ( $items as $row ) {
					$row = is_array( $row ) ? (object) $row : $row;
					if ( is_object( $row ) && isset( $row->submission_id ) && (int) $row->submission_id === $submission_id ) {
						$found = $row;
						break;
					}
				}
			}
		}
		$found                          = is_object( $found ) ? $found : null;
		self::$cache[ $submission_id ] = $found ? $found : false;
		return $found;
	}
}
