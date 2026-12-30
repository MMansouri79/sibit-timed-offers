<?php
/**
 * Reusable Elementor control definitions shared by the countdown widget and
 * the Elementor Pro Archive Products integration.
 *
 * @package SibitTimedOffers
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers content/style controls on any Elementor controls stack.
 *
 * Prefixing control IDs lets the same definitions be attached to another widget
 * (Archive Products) without collisions. Selectors use {{WRAPPER}}, so Elementor
 * scopes and generates the CSS (including responsive, global colors and fonts).
 */
class SITO_Countdown_Controls {

	/**
	 * Register countdown content controls (labels, units, layout, separator, direction).
	 *
	 * The caller starts and ends the controls section.
	 *
	 * @param object $stack  Elementor widget/controls stack.
	 * @param string $prefix Control ID prefix.
	 */
	public static function content_controls( $stack, $prefix = '' ) {
		$p = (string) $prefix;

		$stack->add_control(
			$p . 'label_preset',
			array(
				'label'   => __( 'Labels', 'sibit-timed-offers' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'english',
				'options' => array(
					'english' => __( 'English (Days, Hours, Minutes, Seconds)', 'sibit-timed-offers' ),
					'persian' => __( 'Persian (روز، ساعت، دقیقه، ثانیه)', 'sibit-timed-offers' ),
					'custom'  => __( 'Custom labels', 'sibit-timed-offers' ),
				),
			)
		);

		$label_fields = array(
			'days'    => __( 'Days label', 'sibit-timed-offers' ),
			'hours'   => __( 'Hours label', 'sibit-timed-offers' ),
			'minutes' => __( 'Minutes label', 'sibit-timed-offers' ),
			'seconds' => __( 'Seconds label', 'sibit-timed-offers' ),
		);
		foreach ( $label_fields as $unit => $label ) {
			$stack->add_control(
				$p . 'label_' . $unit,
				array(
					'label'     => $label,
					'type'      => \Elementor\Controls_Manager::TEXT,
					'default'   => '',
					'condition' => array( $p . 'label_preset' => 'custom' ),
				)
			);
		}

		$stack->add_control(
			$p . 'persian_digits',
			array(
				'label'        => __( 'Persian numerals', 'sibit-timed-offers' ),
				'description'  => __( 'Display countdown numbers using Persian digits (۰-۹).', 'sibit-timed-offers' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => __( 'Show', 'sibit-timed-offers' ),
				'label_off'    => __( 'Hide', 'sibit-timed-offers' ),
				'return_value' => 'yes',
				'default'      => '',
			)
		);

		$stack->add_control(
			$p . 'show_labels',
			array(
				'label'        => __( 'Show labels', 'sibit-timed-offers' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => __( 'Show', 'sibit-timed-offers' ),
				'label_off'    => __( 'Hide', 'sibit-timed-offers' ),
				'return_value' => 'yes',
				'default'      => 'yes',
			)
		);

		$stack->add_control(
			$p . 'label_position',
			array(
				'label'     => __( 'Label position', 'sibit-timed-offers' ),
				'type'      => \Elementor\Controls_Manager::SELECT,
				'default'   => 'below',
				'options'   => array(
					'above'  => __( 'Above numbers', 'sibit-timed-offers' ),
					'below'  => __( 'Below numbers', 'sibit-timed-offers' ),
					'beside' => __( 'Beside numbers', 'sibit-timed-offers' ),
				),
				'condition' => array( $p . 'show_labels' => 'yes' ),
			)
		);

		foreach ( array( 'days', 'hours', 'minutes', 'seconds' ) as $unit ) {
			$stack->add_control(
				$p . 'show_' . $unit,
				array(
					'label'        => sprintf(
						/* translators: %s: unit name (days, hours, minutes, seconds) */
						__( 'Show %s', 'sibit-timed-offers' ),
						$unit
					),
					'type'         => \Elementor\Controls_Manager::SWITCHER,
					'label_on'     => __( 'Show', 'sibit-timed-offers' ),
					'label_off'    => __( 'Hide', 'sibit-timed-offers' ),
					'return_value' => 'yes',
					'default'      => 'yes',
				)
			);
		}

		$stack->add_control(
			$p . 'layout',
			array(
				'label'   => __( 'Layout', 'sibit-timed-offers' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'horizontal',
				'options' => array(
					'horizontal' => __( 'Horizontal', 'sibit-timed-offers' ),
					'vertical'   => __( 'Vertical', 'sibit-timed-offers' ),
				),
				'selectors' => array(
					'{{WRAPPER}} .sito-countdown' => 'flex-direction: {{VALUE}};',
				),
				'selectors_dictionary' => array(
					'horizontal' => 'row',
					'vertical'   => 'column',
				),
			)
		);

		$stack->add_responsive_control(
			$p . 'alignment',
			array(
				'label'     => __( 'Alignment', 'sibit-timed-offers' ),
				'type'      => \Elementor\Controls_Manager::CHOOSE,
				'default'   => 'center',
				'options'   => array(
					'flex-start' => array(
						'title' => __( 'Start', 'sibit-timed-offers' ),
						'icon'  => 'eicon-text-align-left',
					),
					'center'     => array(
						'title' => __( 'Center', 'sibit-timed-offers' ),
						'icon'  => 'eicon-text-align-center',
					),
					'flex-end'   => array(
						'title' => __( 'End', 'sibit-timed-offers' ),
						'icon'  => 'eicon-text-align-right',
					),
				),
				'selectors' => array(
					'{{WRAPPER}} .sito-countdown' => 'justify-content: {{VALUE}}; align-items: {{VALUE}};',
				),
			)
		);

		$stack->add_control(
			$p . 'separator_show',
			array(
				'label'        => __( 'Show separators', 'sibit-timed-offers' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => __( 'Show', 'sibit-timed-offers' ),
				'label_off'    => __( 'Hide', 'sibit-timed-offers' ),
				'return_value' => 'yes',
				'default'      => 'yes',
			)
		);
		$stack->add_control(
			$p . 'separator_char',
			array(
				'label'     => __( 'Separator character', 'sibit-timed-offers' ),
				'type'      => \Elementor\Controls_Manager::TEXT,
				'default'   => ':',
				'condition' => array( $p . 'separator_show' => 'yes' ),
			)
		);

		$stack->add_control(
			$p . 'direction',
			array(
				'label'   => __( 'Direction', 'sibit-timed-offers' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'auto',
				'options' => array(
					'auto' => __( 'Auto (site direction)', 'sibit-timed-offers' ),
					'ltr'  => __( 'Left to right', 'sibit-timed-offers' ),
					'rtl'  => __( 'Right to left', 'sibit-timed-offers' ),
				),
			)
		);
	}

	/**
	 * Whether a switcher value is enabled (missing defaults to yes).
	 *
	 * @param array  $settings Settings.
	 * @param string $key      Control key.
	 * @return bool
	 */
	public static function is_on( $settings, $key ) {
		return ! isset( $settings[ $key ] ) || 'yes' === $settings[ $key ];
	}

	/**
	 * Resolve unit labels for the selected preset.
	 *
	 * @param array  $settings Settings.
	 * @param string $prefix   Control ID prefix.
	 * @return array<string,string>
	 */
	public static function get_labels( $settings, $prefix = '' ) {
		$p       = (string) $prefix;
		$preset  = isset( $settings[ $p . 'label_preset' ] ) ? $settings[ $p . 'label_preset' ] : 'english';
		if ( 'persian' === $preset ) {
			return array(
				'days'    => 'روز',
				'hours'   => 'ساعت',
				'minutes' => 'دقیقه',
				'seconds' => 'ثانیه',
			);
		}
		if ( 'custom' === $preset ) {
			return array(
				'days'    => isset( $settings[ $p . 'label_days' ] ) ? (string) $settings[ $p . 'label_days' ] : '',
				'hours'   => isset( $settings[ $p . 'label_hours' ] ) ? (string) $settings[ $p . 'label_hours' ] : '',
				'minutes' => isset( $settings[ $p . 'label_minutes' ] ) ? (string) $settings[ $p . 'label_minutes' ] : '',
				'seconds' => isset( $settings[ $p . 'label_seconds' ] ) ? (string) $settings[ $p . 'label_seconds' ] : '',
			);
		}
		return array(
			'days'    => __( 'Days', 'sibit-timed-offers' ),
			'hours'   => __( 'Hours', 'sibit-timed-offers' ),
			'minutes' => __( 'Minutes', 'sibit-timed-offers' ),
			'seconds' => __( 'Seconds', 'sibit-timed-offers' ),
		);
	}

	/**
	 * Map saved settings to SITO_Frontend::get_markup() arguments.
	 *
	 * @param array  $settings Settings.
	 * @param string $prefix   Control ID prefix.
	 * @return array
	 */
	public static function content_args( $settings, $prefix = '' ) {
		$p         = (string) $prefix;
		$direction = isset( $settings[ $p . 'direction' ] ) ? $settings[ $p . 'direction' ] : 'auto';
		if ( ! in_array( $direction, array( 'ltr', 'rtl' ), true ) ) {
			$direction = '';
		}
		$position = isset( $settings[ $p . 'label_position' ] ) ? $settings[ $p . 'label_position' ] : 'below';

		return array(
			'show_days'      => self::is_on( $settings, $p . 'show_days' ),
			'show_hours'     => self::is_on( $settings, $p . 'show_hours' ),
			'show_minutes'   => self::is_on( $settings, $p . 'show_minutes' ),
			'show_seconds'   => self::is_on( $settings, $p . 'show_seconds' ),
			'show_labels'    => self::is_on( $settings, $p . 'show_labels' ),
			'label_position' => $position,
			'labels'         => self::get_labels( $settings, $p ),
			'show_separator' => self::is_on( $settings, $p . 'separator_show' ),
			'separator'      => isset( $settings[ $p . 'separator_char' ] ) ? (string) $settings[ $p . 'separator_char' ] : ':',
			'dir'            => $direction,
			'persian_digits' => isset( $settings[ $p . 'persian_digits' ] ) && 'yes' === $settings[ $p . 'persian_digits' ],
		);
	}

	/**
	 * Register the full style tab control set on an Elementor stack.
	 *
	 * @param object $stack             Elementor widget/controls stack.
	 * @param string $prefix            Control ID prefix.
	 * @param array  $section_condition Optional condition applied to each style section.
	 */
	public static function register_style_controls( $stack, $prefix = '', $section_condition = array() ) {
		$p  = (string) $prefix;
		$sp = '' === $p ? '' : $p;

		// Main container.
		$stack->start_controls_section(
			$sp . 'section_style_container',
			self::section_args( __( 'Main Container', 'sibit-timed-offers' ), $section_condition )
		);
		$stack->add_group_control(
			\Elementor\Group_Control_Background::get_type(),
			array(
				'name'     => $p . 'container_background',
				'types'    => array( 'classic', 'gradient' ),
				'selector' => '{{WRAPPER}} .sito-countdown',
			)
		);
		$stack->add_responsive_control(
			$p . 'container_width',
			array(
				'label'      => __( 'Width', 'sibit-timed-offers' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => array( 'px', '%', 'vw', 'em', 'rem' ),
				'range'      => array(
					'px' => array( 'min' => 0, 'max' => 2000 ),
					'%'  => array( 'min' => 0, 'max' => 100 ),
				),
				'selectors'  => array(
					'{{WRAPPER}} .sito-countdown' => 'width: {{SIZE}}{{UNIT}};',
				),
			)
		);
		$stack->add_responsive_control(
			$p . 'container_height',
			array(
				'label'      => __( 'Height', 'sibit-timed-offers' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => array( 'px', 'vh', 'em', 'rem' ),
				'range'      => array(
					'px' => array( 'min' => 0, 'max' => 1000 ),
				),
				'selectors'  => array(
					'{{WRAPPER}} .sito-countdown' => 'height: {{SIZE}}{{UNIT}};',
				),
			)
		);
		$stack->add_responsive_control(
			$p . 'container_alignment',
			array(
				'label'     => __( 'Alignment', 'sibit-timed-offers' ),
				'type'      => \Elementor\Controls_Manager::CHOOSE,
				'default'   => 'center',
				'options'   => array(
					'flex-start' => array(
						'title' => __( 'Start', 'sibit-timed-offers' ),
						'icon'  => 'eicon-text-align-left',
					),
					'center'     => array(
						'title' => __( 'Center', 'sibit-timed-offers' ),
						'icon'  => 'eicon-text-align-center',
					),
					'flex-end'   => array(
						'title' => __( 'End', 'sibit-timed-offers' ),
						'icon'  => 'eicon-text-align-right',
					),
				),
				'selectors' => array(
					'{{WRAPPER}} .sito-countdown' => 'justify-content: {{VALUE}}; align-items: {{VALUE}};',
				),
			)
		);
		$stack->add_responsive_control(
			$p . 'container_padding',
			array(
				'label'      => __( 'Padding', 'sibit-timed-offers' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', 'em', 'rem', '%' ),
				'selectors'  => array(
					'{{WRAPPER}} .sito-countdown' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				),
			)
		);
		$stack->add_responsive_control(
			$p . 'container_margin',
			array(
				'label'      => __( 'Margin', 'sibit-timed-offers' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', 'em', 'rem', '%' ),
				'selectors'  => array(
					'{{WRAPPER}} .sito-countdown' => 'margin: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				),
			)
		);
		$stack->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			array(
				'name'     => $p . 'container_border',
				'selector' => '{{WRAPPER}} .sito-countdown',
			)
		);
		$stack->add_responsive_control(
			$p . 'container_radius',
			array(
				'label'      => __( 'Border radius', 'sibit-timed-offers' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', '%', 'em', 'rem' ),
				'selectors'  => array(
					'{{WRAPPER}} .sito-countdown' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				),
			)
		);
		$stack->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			array(
				'name'     => $p . 'container_box_shadow',
				'selector' => '{{WRAPPER}} .sito-countdown',
			)
		);
		$stack->end_controls_section();

		// Countdown boxes.
		$stack->start_controls_section(
			$sp . 'section_style_boxes',
			self::section_args( __( 'Countdown Boxes', 'sibit-timed-offers' ), $section_condition )
		);
		$stack->add_group_control(
			\Elementor\Group_Control_Background::get_type(),
			array(
				'name'     => $p . 'box_background',
				'types'    => array( 'classic', 'gradient' ),
				'selector' => '{{WRAPPER}} .sito-countdown__box',
			)
		);
		$stack->add_responsive_control(
			$p . 'box_width',
			array(
				'label'      => __( 'Width', 'sibit-timed-offers' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => array( 'px', '%', 'em', 'rem' ),
				'range'      => array(
					'px' => array( 'min' => 0, 'max' => 400 ),
				),
				'selectors'  => array(
					'{{WRAPPER}} .sito-countdown__box' => 'width: {{SIZE}}{{UNIT}};',
				),
			)
		);
		$stack->add_responsive_control(
			$p . 'box_height',
			array(
				'label'      => __( 'Height', 'sibit-timed-offers' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => array( 'px', 'em', 'rem' ),
				'range'      => array(
					'px' => array( 'min' => 0, 'max' => 400 ),
				),
				'selectors'  => array(
					'{{WRAPPER}} .sito-countdown__box' => 'height: {{SIZE}}{{UNIT}};',
				),
			)
		);
		$stack->add_responsive_control(
			$p . 'box_min_width',
			array(
				'label'      => __( 'Minimum width', 'sibit-timed-offers' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => array( 'px', 'em', 'rem' ),
				'range'      => array(
					'px' => array( 'min' => 0, 'max' => 400 ),
				),
				'selectors'  => array(
					'{{WRAPPER}} .sito-countdown__box' => 'min-width: {{SIZE}}{{UNIT}};',
				),
			)
		);
		$stack->add_responsive_control(
			$p . 'box_padding',
			array(
				'label'      => __( 'Padding', 'sibit-timed-offers' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', 'em', 'rem', '%' ),
				'selectors'  => array(
					'{{WRAPPER}} .sito-countdown__box' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				),
			)
		);
		$stack->add_responsive_control(
			$p . 'boxes_gap',
			array(
				'label'      => __( 'Gap between boxes', 'sibit-timed-offers' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => array( 'px', 'em', 'rem' ),
				'range'      => array(
					'px' => array( 'min' => 0, 'max' => 100 ),
				),
				'selectors'  => array(
					'{{WRAPPER}} .sito-countdown' => 'gap: {{SIZE}}{{UNIT}};',
				),
			)
		);
		$stack->add_group_control(
			\Elementor\Group_Control_Border::get_type(),
			array(
				'name'     => $p . 'box_border',
				'selector' => '{{WRAPPER}} .sito-countdown__box',
			)
		);
		$stack->add_responsive_control(
			$p . 'box_radius',
			array(
				'label'      => __( 'Border radius', 'sibit-timed-offers' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', '%', 'em', 'rem' ),
				'selectors'  => array(
					'{{WRAPPER}} .sito-countdown__box' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				),
			)
		);
		$stack->add_group_control(
			\Elementor\Group_Control_Box_Shadow::get_type(),
			array(
				'name'     => $p . 'box_box_shadow',
				'selector' => '{{WRAPPER}} .sito-countdown__box',
			)
		);
		$stack->end_controls_section();

		// Numbers.
		$stack->start_controls_section(
			$sp . 'section_style_numbers',
			self::section_args( __( 'Numbers', 'sibit-timed-offers' ), $section_condition )
		);
		$stack->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			array(
				'name'     => $p . 'number_typography',
				'selector' => '{{WRAPPER}} .sito-countdown__number',
			)
		);
		$stack->add_control(
			$p . 'number_color',
			array(
				'label'     => __( 'Text color', 'sibit-timed-offers' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .sito-countdown__number' => 'color: {{VALUE}};',
				),
			)
		);
		$stack->add_group_control(
			\Elementor\Group_Control_Text_Shadow::get_type(),
			array(
				'name'     => $p . 'number_text_shadow',
				'selector' => '{{WRAPPER}} .sito-countdown__number',
			)
		);
		$stack->end_controls_section();

		// Labels.
		$stack->start_controls_section(
			$sp . 'section_style_labels',
			self::section_args( __( 'Labels', 'sibit-timed-offers' ), $section_condition )
		);
		$stack->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			array(
				'name'     => $p . 'label_typography',
				'selector' => '{{WRAPPER}} .sito-countdown__label',
			)
		);
		$stack->add_control(
			$p . 'label_color',
			array(
				'label'     => __( 'Text color', 'sibit-timed-offers' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .sito-countdown__label' => 'color: {{VALUE}};',
				),
			)
		);
		$stack->add_group_control(
			\Elementor\Group_Control_Text_Shadow::get_type(),
			array(
				'name'     => $p . 'label_text_shadow',
				'selector' => '{{WRAPPER}} .sito-countdown__label',
			)
		);
		$stack->add_responsive_control(
			$p . 'label_padding',
			array(
				'label'      => __( 'Padding', 'sibit-timed-offers' ),
				'type'       => \Elementor\Controls_Manager::DIMENSIONS,
				'size_units' => array( 'px', 'em', 'rem', '%' ),
				'selectors'  => array(
					'{{WRAPPER}} .sito-countdown__label' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				),
			)
		);
		$stack->add_responsive_control(
			$p . 'label_alignment',
			array(
				'label'     => __( 'Alignment', 'sibit-timed-offers' ),
				'type'      => \Elementor\Controls_Manager::CHOOSE,
				'options'   => array(
					'left'   => array(
						'title' => __( 'Left', 'sibit-timed-offers' ),
						'icon'  => 'eicon-text-align-left',
					),
					'center' => array(
						'title' => __( 'Center', 'sibit-timed-offers' ),
						'icon'  => 'eicon-text-align-center',
					),
					'right'  => array(
						'title' => __( 'Right', 'sibit-timed-offers' ),
						'icon'  => 'eicon-text-align-right',
					),
				),
				'selectors' => array(
					'{{WRAPPER}} .sito-countdown__label' => 'text-align: {{VALUE}};',
				),
			)
		);
		$stack->add_responsive_control(
			$p . 'label_spacing',
			array(
				'label'      => __( 'Spacing from numbers', 'sibit-timed-offers' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => array( 'px', 'em', 'rem' ),
				'range'      => array(
					'px' => array( 'min' => 0, 'max' => 100 ),
				),
				'selectors'  => array(
					'{{WRAPPER}} .sito-countdown__box' => 'gap: {{SIZE}}{{UNIT}};',
				),
			)
		);
		$stack->end_controls_section();

		// Separators.
		$sep_condition = array_merge( $section_condition, array( $p . 'separator_show' => 'yes' ) );
		$stack->start_controls_section(
			$sp . 'section_style_separators',
			self::section_args( __( 'Separators', 'sibit-timed-offers' ), $sep_condition )
		);
		$stack->add_group_control(
			\Elementor\Group_Control_Typography::get_type(),
			array(
				'name'     => $p . 'separator_typography',
				'selector' => '{{WRAPPER}} .sito-countdown__sep',
			)
		);
		$stack->add_control(
			$p . 'separator_color',
			array(
				'label'     => __( 'Color', 'sibit-timed-offers' ),
				'type'      => \Elementor\Controls_Manager::COLOR,
				'selectors' => array(
					'{{WRAPPER}} .sito-countdown__sep' => 'color: {{VALUE}};',
				),
			)
		);
		$stack->add_responsive_control(
			$p . 'separator_size',
			array(
				'label'      => __( 'Size', 'sibit-timed-offers' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => array( 'px', 'em', 'rem' ),
				'range'      => array(
					'px' => array( 'min' => 0, 'max' => 200 ),
				),
				'selectors'  => array(
					'{{WRAPPER}} .sito-countdown__sep' => 'font-size: {{SIZE}}{{UNIT}};',
				),
			)
		);
		$stack->add_responsive_control(
			$p . 'separator_alignment',
			array(
				'label'   => __( 'Alignment', 'sibit-timed-offers' ),
				'type'    => \Elementor\Controls_Manager::CHOOSE,
				'options' => array(
					'flex-start' => array(
						'title' => __( 'Start', 'sibit-timed-offers' ),
						'icon'  => 'eicon-text-align-left',
					),
					'center'     => array(
						'title' => __( 'Center', 'sibit-timed-offers' ),
						'icon'  => 'eicon-text-align-center',
					),
					'flex-end'   => array(
						'title' => __( 'End', 'sibit-timed-offers' ),
						'icon'  => 'eicon-text-align-right',
					),
				),
				'selectors' => array(
					'{{WRAPPER}} .sito-countdown__sep' => 'align-self: {{VALUE}};',
				),
			)
		);
		$stack->add_responsive_control(
			$p . 'separator_spacing',
			array(
				'label'      => __( 'Spacing', 'sibit-timed-offers' ),
				'type'       => \Elementor\Controls_Manager::SLIDER,
				'size_units' => array( 'px', 'em', 'rem' ),
				'range'      => array(
					'px' => array( 'min' => 0, 'max' => 100 ),
				),
				'selectors'  => array(
					'{{WRAPPER}} .sito-countdown__sep' => 'padding-inline: {{SIZE}}{{UNIT}};',
				),
			)
		);
		$stack->end_controls_section();
	}

	/**
	 * Build section arguments.
	 *
	 * @param string $label     Section label.
	 * @param array  $condition Optional condition.
	 * @return array
	 */
	private static function section_args( $label, $condition ) {
		$args = array(
			'label' => $label,
			'tab'   => \Elementor\Controls_Manager::TAB_STYLE,
		);
		if ( ! empty( $condition ) ) {
			$args['condition'] = $condition;
		}
		return $args;
	}
}
