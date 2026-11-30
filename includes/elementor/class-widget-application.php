<?php
/**
 * Elementor widget "Practitioner application": the designed application form, or the signed-in
 * applicant's status (same output as [smartway_practitioner_registration]).
 *
 * Loaded by SPM_Elementor_Integration only after Elementor is active; the guard below also keeps a
 * stray require from failing without Elementor.
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( '\Elementor\Widget_Base' ) && ! class_exists( 'SPM_Elementor_Widget_Application' ) ) {

	/**
	 * The widget.
	 */
	class SPM_Elementor_Widget_Application extends \Elementor\Widget_Base {

		/**
		 * Widget ID.
		 *
		 * @return string
		 */
		public function get_name() {
			return 'spm-practitioner-application';
		}

		/**
		 * Title in the panel.
		 *
		 * @return string
		 */
		public function get_title() {
			return esc_html__( 'Practitioner application', 'smartway-practitioner-manager' );
		}

		/**
		 * Panel icon.
		 *
		 * @return string
		 */
		public function get_icon() {
			return 'eicon-form-horizontal';
		}

		/**
		 * Panel category.
		 *
		 * @return string[]
		 */
		public function get_categories() {
			return array( 'general' );
		}

		/**
		 * Search keywords.
		 *
		 * @return string[]
		 */
		public function get_keywords() {
			return array( 'practitioner', 'application', 'wholesale', 'apply', 'smartway' );
		}

		/*
		 * The output depends on who is signed in. Elementor's element cache treats widgets as dynamic (not cached)
		 * unless they override is_dynamic_content() to return false, so that method is deliberately not declared here.
		 */

		/**
		 * Controls.
		 *
		 * @return void
		 */
		protected function register_controls() {
			$this->start_controls_section(
				'spm_section',
				array( 'label' => esc_html__( 'Practitioner application', 'smartway-practitioner-manager' ) )
			);
			$this->add_control(
				'eyebrow_tag',
				array(
					'label'   => esc_html__( 'Eyebrow tag', 'smartway-practitioner-manager' ),
					'type'    => \Elementor\Controls_Manager::SELECT,
					'default' => 'p',
					'options' => array(
						'p'  => esc_html__( 'Paragraph', 'smartway-practitioner-manager' ),
						'h1' => 'H1',
						'h2' => 'H2',
					),
				)
			);
			$this->add_control(
				'wrap',
				array(
					'label'        => esc_html__( 'Page section wrapper', 'smartway-practitioner-manager' ),
					'type'         => \Elementor\Controls_Manager::SWITCHER,
					'default'      => 'yes',
					'return_value' => 'yes',
				)
			);
			$this->add_control(
				'spm_note',
				array(
					'type'            => \Elementor\Controls_Manager::RAW_HTML,
					'raw'             => esc_html__( 'Uses the Detoxamin design’s form script and styles. Signed-in applicants see their application status instead of the form. One form per page.', 'smartway-practitioner-manager' ),
					'content_classes' => 'elementor-descriptor',
				)
			);
			$this->end_controls_section();
		}

		/**
		 * Front-end and editor output.
		 *
		 * @return void
		 */
		protected function render() {
			if ( ! class_exists( 'SPM_Shortcodes' ) ) {
				return;
			}
			$settings = $this->get_settings_for_display();
			echo SPM_Shortcodes::registration( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the templates.
				array(
					'eyebrow_tag' => isset( $settings['eyebrow_tag'] ) ? (string) $settings['eyebrow_tag'] : 'p',
					'wrap'        => isset( $settings['wrap'] ) && 'yes' === $settings['wrap'] ? 'yes' : 'no',
				)
			);
		}
	}
}
