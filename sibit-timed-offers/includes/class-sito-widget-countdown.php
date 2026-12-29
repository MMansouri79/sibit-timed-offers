<?php
/**
 * Elementor widget: Timed Offer Countdown.
 *
 * @package SibitTimedOffers
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Elementor\Controls_Manager;
use Elementor\Widget_Base;

/**
 * Native Elementor countdown widget driven by the current WooCommerce product's offer.
 */
class SITO_Widget_Countdown extends Widget_Base {

	/**
	 * Widget slug.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'sito_timed_offer_countdown';
	}

	/**
	 * Widget title.
	 *
	 * @return string
	 */
	public function get_title() {
		return __( 'Timed Offer Countdown', 'sibit-timed-offers' );
	}

	/**
	 * Widget icon.
	 *
	 * @return string
	 */
	public function get_icon() {
		return 'eicon-countdown';
	}

	/**
	 * Widget categories.
	 *
	 * @return array
	 */
	public function get_categories() {
		return array( 'woocommerce-elements', 'general' );
	}

	/**
	 * Search keywords.
	 *
	 * @return array
	 */
	public function get_keywords() {
		return array( 'countdown', 'timer', 'offer', 'sale', 'woocommerce', 'sibit' );
	}

	/**
	 * Shared countdown script.
	 *
	 * @return array
	 */
	public function get_script_depends() {
		return array( 'sito-countdown' );
	}

	/**
	 * Shared countdown stylesheet.
	 *
	 * @return array
	 */
	public function get_style_depends() {
		return array( 'sito-countdown' );
	}

	/**
	 * Register Content and Style controls.
	 */
	protected function register_controls() {
		$this->start_controls_section(
			'section_content',
			array(
				'label' => __( 'Countdown', 'sibit-timed-offers' ),
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);
		SITO_Countdown_Controls::content_controls( $this, '' );
		$this->end_controls_section();

		SITO_Countdown_Controls::register_style_controls( $this, '' );
	}

	/**
	 * Render the widget on the frontend and in the editor preview.
	 */
	protected function render() {
		$settings  = $this->get_settings_for_display();
		$edit_mode = \Elementor\Plugin::$instance->editor->is_edit_mode();
		$times     = SITO_Frontend::widget_times( $edit_mode );
		if ( ! $times ) {
			return;
		}
		if ( ! empty( $times['product_id'] ) ) {
			// Something already printed a countdown for this product card in this context.
			if ( ! SITO_Frontend::mark_widget_rendered( (int) $times['product_id'] ) ) {
				return;
			}
		}

		$args = SITO_Countdown_Controls::content_args( $settings, '' );
		$args['start'] = $times['start'];
		$args['end']   = $times['end'];
		$args['class'] = 'sito-countdown--elementor';
		if ( '' === $args['dir'] ) {
			$args['dir'] = is_rtl() ? 'rtl' : 'ltr';
		}

		echo SITO_Frontend::get_markup( $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside get_markup().
	}
}
