<?php
/**
 * Elementor: a "Practitioner application" widget that renders [smartway_practitioner_registration].
 *
 * Registered only when Elementor fires elementor/widgets/register, so nothing loads without Elementor.
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the widget with Elementor.
 */
class SPM_Elementor_Integration {

	/**
	 * Whether init() already ran.
	 *
	 * @var bool
	 */
	private static $did_init = false;

	/**
	 * Hooks into Elementor (a no-op when Elementor is not active: the action never fires).
	 *
	 * @return void
	 */
	public static function init() {
		if ( self::$did_init ) {
			return;
		}
		self::$did_init = true;
		add_action( 'elementor/widgets/register', array( __CLASS__, 'register_widgets' ) );
	}

	/**
	 * Loads and registers the widget.
	 *
	 * @param object $widgets_manager \Elementor\Widgets_Manager.
	 * @return void
	 */
	public static function register_widgets( $widgets_manager ) {
		if ( ! class_exists( '\Elementor\Widget_Base' ) || ! is_object( $widgets_manager ) || ! method_exists( $widgets_manager, 'register' ) ) {
			return;
		}
		require_once __DIR__ . '/elementor/class-widget-application.php';
		if ( class_exists( 'SPM_Elementor_Widget_Application' ) ) {
			$widgets_manager->register( new SPM_Elementor_Widget_Application() );
		}
	}
}
