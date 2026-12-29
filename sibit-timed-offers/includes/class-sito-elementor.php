<?php
/**
 * Elementor integration: widget registration and Archive Products widget controls.
 *
 * @package SibitTimedOffers
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hooks the countdown widget and archive integration into Elementor (and Elementor Pro).
 */
class SITO_Elementor {

	/**
	 * Stack of active Archive Products widget contexts.
	 *
	 * @var array<int,array>
	 */
	private static $archive_stack = array();

	/**
	 * Whether the archive controls were already added to the Archive Products widget.
	 *
	 * @var bool
	 */
	private static $archive_controls_added = false;

	/**
	 * Register Elementor hooks.
	 */
	public static function init() {
		add_action( 'elementor/widgets/register', array( __CLASS__, 'register_widgets' ) );

		// Section IDs differ between Elementor Pro versions; the first existing section wins.
		foreach ( array( 'section_query', 'section_layout', 'section_style', 'section_content' ) as $section ) {
			add_action( "elementor/element/woocommerce-archive-products/{$section}/after_section_end", array( __CLASS__, 'add_archive_controls' ), 10, 2 );
		}

		add_action( 'elementor/frontend/widget/before_render', array( __CLASS__, 'before_widget_render' ) );
		add_action( 'elementor/frontend/widget/after_render', array( __CLASS__, 'after_widget_render' ) );
	}

	/**
	 * Register the Timed Offer Countdown widget.
	 *
	 * @param \Elementor\Widgets_Manager $widgets_manager Widgets manager.
	 */
	public static function register_widgets( $widgets_manager ) {
		// Elementor loads Widget_Base when its widgets manager boots; guard for older/newer loaders.
		if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
			$base = defined( 'ELEMENTOR_PATH' ) ? ELEMENTOR_PATH . 'includes/base/widget-base.php' : '';
			if ( $base && file_exists( $base ) ) {
				require_once $base;
			}
		}
		if ( ! class_exists( '\Elementor\Widget_Base' ) || ! class_exists( '\Elementor\Controls_Manager' ) ) {
			return;
		}
		if ( ! class_exists( 'SITO_Widget_Countdown' ) ) {
			require_once SITO_DIR . 'includes/class-sito-widget-countdown.php';
		}
		if ( class_exists( 'SITO_Widget_Countdown' ) ) {
			$widgets_manager->register( new SITO_Widget_Countdown() );
		}
	}

	/**
	 * Add countdown position and style controls to Elementor Pro's Archive Products widget.
	 *
	 * @param \Elementor\Controls_Stack $element    Widget instance.
	 * @param string                    $section_id Section ID.
	 */
	public static function add_archive_controls( $element, $section_id ) {
		if ( self::$archive_controls_added || ! is_object( $element ) || ! method_exists( $element, 'get_name' ) ) {
			return;
		}
		if ( 'woocommerce-archive-products' !== $element->get_name() ) {
			return;
		}
		if ( ! class_exists( '\Elementor\Controls_Manager' ) ) {
			return;
		}
		self::$archive_controls_added = true;

		$element->start_controls_section(
			'sito_archive_content',
			array(
				'label' => __( 'Timed Offer Countdown', 'sibit-timed-offers' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			)
		);
		$element->add_control(
			'sito_archive_enabled',
			array(
				'label'        => __( 'Show countdown in product cards', 'sibit-timed-offers' ),
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'label_on'     => __( 'Show', 'sibit-timed-offers' ),
				'label_off'    => __( 'Hide', 'sibit-timed-offers' ),
				'return_value' => 'yes',
				'default'      => 'yes',
			)
		);
		$element->add_control(
			'sito_archive_position',
			array(
				'label'     => __( 'Countdown position', 'sibit-timed-offers' ),
				'type'      => \Elementor\Controls_Manager::SELECT,
				'default'   => 'after_cart',
				'options'   => array(
					'before_title' => __( 'Before product title', 'sibit-timed-offers' ),
					'after_title'  => __( 'After product title', 'sibit-timed-offers' ),
					'after_cart'   => __( 'After add to cart', 'sibit-timed-offers' ),
				),
				'condition' => array( 'sito_archive_enabled' => 'yes' ),
			)
		);
		if ( class_exists( 'SITO_Countdown_Controls' ) ) {
			// Labels, units, layout, alignment, separator and direction, prefixed with sito_archive_.
			SITO_Countdown_Controls::content_controls( $element, 'sito_archive_' );
		}
		$element->end_controls_section();

		if ( class_exists( 'SITO_Countdown_Controls' ) ) {
			// Same container/box/number/label/separator controls as the countdown widget.
			// Selectors use {{WRAPPER}}, so Elementor generates scoped responsive CSS,
			// global colors/fonts and RTL-aware declarations automatically.
			SITO_Countdown_Controls::register_style_controls(
				$element,
				'sito_archive_',
				array( 'sito_archive_enabled' => 'yes' )
			);
		}
	}

	/**
	 * Capture settings of an Archive Products widget before it renders its loop.
	 *
	 * @param \Elementor\Widget_Base $widget Widget instance.
	 */
	public static function before_widget_render( $widget ) {
		if ( ! is_object( $widget ) || ! method_exists( $widget, 'get_name' ) || 'woocommerce-archive-products' !== $widget->get_name() ) {
			return;
		}
		$settings = method_exists( $widget, 'get_settings_for_display' ) ? $widget->get_settings_for_display() : array();
		$position = isset( $settings['sito_archive_position'] ) ? sanitize_key( $settings['sito_archive_position'] ) : 'after_cart';
		if ( ! in_array( $position, array( 'before_title', 'after_title', 'after_cart' ), true ) ) {
			$position = 'after_cart';
		}
		self::$archive_stack[] = array(
			'enabled'  => ! isset( $settings['sito_archive_enabled'] ) || 'yes' === $settings['sito_archive_enabled'],
			'position' => $position,
			'args'     => class_exists( 'SITO_Countdown_Controls' ) ? SITO_Countdown_Controls::content_args( $settings, 'sito_archive_' ) : array(),
			'style'    => self::build_archive_style( $settings ),
		);
	}

	/**
	 * Pop the Archive Products widget context.
	 *
	 * @param \Elementor\Widget_Base $widget Widget instance.
	 */
	public static function after_widget_render( $widget ) {
		if ( is_object( $widget ) && method_exists( $widget, 'get_name' ) && 'woocommerce-archive-products' === $widget->get_name() && self::$archive_stack ) {
			array_pop( self::$archive_stack );
		}
	}

	/**
	 * Current Archive Products context, or null outside that widget.
	 *
	 * @return array|null
	 */
	public static function archive_context() {
		if ( ! self::$archive_stack ) {
			return null;
		}
		return end( self::$archive_stack );
	}

	/**
	 * Legacy v1.0.0 Archive Products style settings (sito_archive_bg/color/padding/radius).
	 *
	 * New controls generate scoped CSS through Elementor selectors. These inline
	 * declarations only keep sites upgraded from v1.0.0 rendering until they resave.
	 *
	 * @param array $settings Widget settings.
	 * @return string
	 */
	private static function build_archive_style( $settings ) {
		$style = array();
		$bg    = isset( $settings['sito_archive_bg'] ) ? self::css_color( $settings['sito_archive_bg'] ) : '';
		if ( '' !== $bg ) {
			$style[] = 'background-color:' . $bg;
		}
		$color = isset( $settings['sito_archive_color'] ) ? self::css_color( $settings['sito_archive_color'] ) : '';
		if ( '' !== $color ) {
			$style[] = 'color:' . $color;
		}
		$padding = self::css_box( $settings['sito_archive_padding'] ?? null, 'padding' );
		if ( '' !== $padding ) {
			$style[] = $padding;
		}
		$radius = self::css_box( $settings['sito_archive_radius'] ?? null, 'border-radius' );
		if ( '' !== $radius ) {
			$style[] = $radius;
		}
		return implode( ';', $style ) . ( $style ? ';' : '' );
	}

	/**
	 * Sanitize a CSS color value.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function css_color( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		return preg_replace( '/[^#a-zA-Z0-9(),.%\s-]/', '', $value );
	}

	/**
	 * Build a padding/border-radius declaration from an Elementor dimensions array.
	 *
	 * @param mixed  $value     Dimensions value.
	 * @param string $property  CSS property.
	 * @return string
	 */
	private static function css_box( $value, $property ) {
		if ( ! is_array( $value ) ) {
			return '';
		}
		$unit = isset( $value['unit'] ) ? $value['unit'] : 'px';
		if ( ! in_array( $unit, array( 'px', '%', 'em', 'rem', 'vw', 'vh' ), true ) ) {
			$unit = 'px';
		}
		$sides = array();
		foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
			if ( ! isset( $value[ $side ] ) || '' === $value[ $side ] || ! is_numeric( $value[ $side ] ) ) {
				return '';
			}
			$sides[] = (float) $value[ $side ] . $unit;
		}
		return $property . ':' . implode( ' ', $sides );
	}
}
