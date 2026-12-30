<?php
/**
 * Shared countdown renderer, asset registration and WooCommerce loop integration.
 *
 * @package SibitTimedOffers
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders countdown markup for both the Elementor widget and WooCommerce loops.
 */
class SITO_Frontend {

	/**
	 * Per-request cache for the "has applicable sale" check.
	 *
	 * @var array<int,bool>
	 */
	private static $sale_cache = array();

	/**
	 * Current product card state (scoped duplication prevention instead of per-request product IDs).
	 *
	 * @var array{id:int,rendered:bool}|null
	 */
	private static $card = null;

	/**
	 * Loop hook => position key used by the Archive Products integration.
	 *
	 * @var array<string,string>
	 */
	private static $loop_hooks = array(
		'woocommerce_before_shop_loop_item_title' => 'before_title',
		'woocommerce_after_shop_loop_item_title'  => 'after_title',
		'woocommerce_after_shop_loop_item'        => 'after_cart',
	);

	/**
	 * Default hook used for standard WooCommerce archives outside Archive Products.
	 */
	const DEFAULT_HOOK = 'woocommerce_after_shop_loop_item';

	/**
	 * Hook frontend integration.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ), 5 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue' ), 20 );
		add_action( 'woocommerce_before_shop_loop_item', array( __CLASS__, 'start_card' ), 0 );
		add_action( 'woocommerce_after_shop_loop_item', array( __CLASS__, 'end_card' ), 999 );
		add_action( 'woocommerce_after_shop_loop', array( __CLASS__, 'end_card' ), 999 );
		foreach ( array_keys( self::$loop_hooks ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'render_loop' ), 15 );
		}
		add_action( 'wp_ajax_sito_countdown_time', array( __CLASS__, 'ajax_server_time' ) );
		add_action( 'wp_ajax_nopriv_sito_countdown_time', array( __CLASS__, 'ajax_server_time' ) );
	}

	/**
	 * Lightweight non-cacheable server-time endpoint for countdown synchronization.
	 *
	 * Returns only the current server timestamp in milliseconds; no product,
	 * pricing or site configuration data is exposed.
	 */
	public static function ajax_server_time() {
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
			header( 'Pragma: no-cache' );
		}
		nocache_headers();
		wp_send_json_success(
			array(
				'timestamp' => (int) round( microtime( true ) * 1000 ),
			)
		);
	}

	/**
	 * Open a product-card context so deduplication is scoped to this card only.
	 */
	public static function start_card() {
		self::$card = array(
			'id'       => self::current_product_id(),
			'rendered' => false,
		);
	}

	/**
	 * Close the current product-card context.
	 */
	public static function end_card() {
		self::$card = null;
	}

	/**
	 * Clear per-request caches after an offer state change.
	 */
	public static function flush_cache() {
		self::$sale_cache = array();
	}

	/**
	 * Register (not enqueue) the shared countdown assets.
	 */
	public static function register_assets() {
		wp_register_style( 'sito-countdown', SITO_URL . 'assets/css/countdown.css', array(), SITO_VERSION );
		wp_register_script( 'sito-countdown', SITO_URL . 'assets/js/countdown.js', array(), SITO_VERSION, true );
		wp_localize_script(
			'sito-countdown',
			'SitoCountdownConfig',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => 'sito_countdown_time',
			)
		);
	}

	/**
	 * Pre-enqueue on shop/category archives only; other pages enqueue when a countdown actually renders.
	 * Cart, checkout and account pages never preload the assets.
	 */
	public static function maybe_enqueue() {
		if ( function_exists( 'is_shop' ) && ( is_shop() || is_product_taxonomy() ) ) {
			self::enqueue();
		}
	}

	/**
	 * Enqueue the shared assets.
	 */
	public static function enqueue() {
		if ( wp_style_is( 'sito-countdown', 'registered' ) ) {
			wp_enqueue_style( 'sito-countdown' );
		}
		if ( wp_script_is( 'sito-countdown', 'registered' ) ) {
			wp_enqueue_script( 'sito-countdown' );
		}
	}

	/**
	 * Claim the countdown slot for the current product card.
	 *
	 * Returns false when a countdown was already rendered for this product in the
	 * current card. Outside a card (e.g. independent Loop Grid items) it always
	 * returns true so the same product can show its countdown in multiple grids.
	 *
	 * @param int $product_id Product ID.
	 * @return bool Whether the caller may render.
	 */
	public static function mark_widget_rendered( $product_id ) {
		$product_id = (int) $product_id;
		if ( $product_id <= 0 ) {
			return true;
		}
		if ( self::$card && (int) self::$card['id'] === $product_id ) {
			if ( ! empty( self::$card['rendered'] ) ) {
				return false;
			}
			self::$card['rendered'] = true;
		}
		return true;
	}

	/**
	 * Resolve the current WooCommerce product ID (parent ID for variations).
	 *
	 * @return int
	 */
	public static function current_product_id() {
		global $product;
		if ( $product instanceof WC_Product ) {
			$id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
			return (int) $id;
		}
		$post = get_post();
		if ( $post && 'product' === $post->post_type ) {
			return (int) $post->ID;
		}
		return 0;
	}

	/**
	 * Fetch a product, reusing the global product when it matches.
	 *
	 * @param int $product_id Product ID.
	 * @return WC_Product|null
	 */
	private static function get_product( $product_id ) {
		global $product;
		if ( $product instanceof WC_Product && (int) $product->get_id() === (int) $product_id ) {
			return $product;
		}
		$loaded = wc_get_product( $product_id );
		return $loaded instanceof WC_Product ? $loaded : null;
	}

	/**
	 * Whether a product has a genuine, plugin-owned timed-offer sale (simple or at least one variation).
	 *
	 * @param int $product_id Product ID.
	 * @return bool
	 */
	public static function offer_has_sale( $product_id ) {
		$product_id = (int) $product_id;
		if ( isset( self::$sale_cache[ $product_id ] ) ) {
			return self::$sale_cache[ $product_id ];
		}
		$result = false;
		if ( self::get_product( $product_id ) && class_exists( 'SITO_Lifecycle' ) ) {
			$result = SITO_Lifecycle::is_participating( $product_id );
		}
		self::$sale_cache[ $product_id ] = $result;
		return $result;
	}

	/**
	 * Countdown timing for the Elementor widget.
	 *
	 * Returns the real offer window when the product has a scheduled offer with an
	 * applicable sale; in edit mode a demo window is returned when no live offer exists
	 * so the widget can be styled with a live preview.
	 *
	 * @param bool $edit_mode Whether Elementor edit mode is active.
	 * @return array{start:int,end:int,product_id:int,demo:bool}|null
	 */
	public static function widget_times( $edit_mode ) {
		$now        = time();
		$product_id = self::current_product_id();
		if ( $product_id ) {
			$offer = SITO_Offer::get( $product_id );
			if ( $offer && $now < $offer['end'] && self::offer_has_sale( $product_id ) ) {
				if ( $edit_mode && $now < $offer['start'] ) {
					return self::demo_window( $product_id );
				}
				return array(
					'start'      => $offer['start'],
					'end'        => $offer['end'],
					'product_id' => $product_id,
					'demo'       => false,
				);
			}
		}
		if ( $edit_mode ) {
			return self::demo_window( 0 );
		}
		return null;
	}

	/**
	 * Demo window used only inside the Elementor editor.
	 *
	 * @param int $product_id Product ID.
	 * @return array{start:int,end:int,product_id:int,demo:bool}
	 */
	private static function demo_window( $product_id ) {
		$now = time();
		return array(
			'start'      => $now - 60,
			'end'        => $now + ( 2 * DAY_IN_SECONDS ) + ( 3 * HOUR_IN_SECONDS ) + ( 4 * MINUTE_IN_SECONDS ) + 5,
			'product_id' => (int) $product_id,
			'demo'       => true,
		);
	}

	/**
	 * Render the countdown inside WooCommerce product loops.
	 */
	public static function render_loop() {
		$hook    = current_filter();
		$context = null;
		if ( class_exists( 'SITO_Elementor' ) ) {
			$context = SITO_Elementor::archive_context();
		}
		if ( $context ) {
			if ( empty( $context['enabled'] ) ) {
				return;
			}
			$position = $context['position'];
			if ( ( self::$loop_hooks[ $hook ] ?? '' ) !== $position ) {
				return;
			}
		} elseif ( self::DEFAULT_HOOK !== $hook ) {
			// Standard WooCommerce archives use one default position (after add to cart).
			return;
		}

		$product_id = self::current_product_id();
		if ( ! $product_id ) {
			return;
		}
		$in_card = self::$card && (int) self::$card['id'] === $product_id;
		if ( $in_card && ! empty( self::$card['rendered'] ) ) {
			return;
		}
		$offer = SITO_Offer::get( $product_id );
		if ( ! $offer ) {
			return;
		}
		$now = time();
		if ( $now < $offer['start'] || $now >= $offer['end'] || ! self::offer_has_sale( $product_id ) ) {
			return;
		}

		if ( $in_card ) {
			self::$card['rendered'] = true;
		}
		self::enqueue();
		$args = array(
			'start' => $offer['start'],
			'end'   => $offer['end'],
			'class' => 'sito-countdown--loop',
		);
		if ( $context ) {
			if ( ! empty( $context['args'] ) && is_array( $context['args'] ) ) {
				$args = array_merge( $args, $context['args'] );
			}
			if ( ! empty( $context['style'] ) ) {
				$args['style'] = $context['style'];
			}
		}
		echo self::get_markup( $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside get_markup().
	}

	/**
	 * Build countdown markup shared by the Elementor widget and loop output.
	 *
	 * @param array $args Display arguments.
	 * @return string
	 */
	public static function get_markup( $args ) {
		$defaults = array(
			'start'          => 0,
			'end'            => 0,
			'show_days'      => true,
			'show_hours'     => true,
			'show_minutes'   => true,
			'show_seconds'   => true,
			'show_labels'    => true,
			'label_position' => 'below',
			'labels'         => array(
				'days'    => __( 'Days', 'sibit-timed-offers' ),
				'hours'   => __( 'Hours', 'sibit-timed-offers' ),
				'minutes' => __( 'Minutes', 'sibit-timed-offers' ),
				'seconds' => __( 'Seconds', 'sibit-timed-offers' ),
			),
			'show_separator' => true,
			'separator'      => ':',
			'dir'            => '',
			'persian_digits' => false,
			'class'          => '',
			'style'          => '',
		);
		$args          = array_merge( $defaults, $args );
		$args['start'] = (int) $args['start'];
		$args['end']   = (int) $args['end'];
		$persian       = ! empty( $args['persian_digits'] ) && ! in_array( $args['persian_digits'], array( 'no', 'false', '0', 0, false ), true );
		if ( $args['end'] <= 0 || $args['end'] <= $args['start'] ) {
			return '';
		}

		$now     = time();
		$hidden  = ( $now < $args['start'] || $now >= $args['end'] );
		$remain  = max( 0, $args['end'] - $now );
		$values  = array(
			'days'    => (int) floor( $remain / DAY_IN_SECONDS ),
			'hours'   => (int) floor( ( $remain % DAY_IN_SECONDS ) / HOUR_IN_SECONDS ),
			'minutes' => (int) floor( ( $remain % HOUR_IN_SECONDS ) / MINUTE_IN_SECONDS ),
			'seconds' => (int) ( $remain % MINUTE_IN_SECONDS ),
		);

		$units = array();
		foreach ( array( 'days', 'hours', 'minutes', 'seconds' ) as $unit ) {
			if ( ! empty( $args[ 'show_' . $unit ] ) ) {
				$units[] = $unit;
			}
		}
		if ( ! $units ) {
			return '';
		}

		$position = in_array( $args['label_position'], array( 'above', 'below', 'beside' ), true ) ? $args['label_position'] : 'below';
		$classes  = trim( 'sito-countdown ' . (string) $args['class'] );
		$dir      = in_array( $args['dir'], array( 'ltr', 'rtl' ), true ) ? $args['dir'] : '';

		$html  = '<div class="' . esc_attr( $classes ) . '" data-sito-countdown data-start="' . esc_attr( $args['start'] ) . '" data-end="' . esc_attr( $args['end'] ) . '"';
		if ( $persian ) {
			$html .= ' data-sito-persian-digits="1"';
		}
		if ( '' !== $dir ) {
			$html .= ' dir="' . esc_attr( $dir ) . '"';
		}
		if ( '' !== $args['style'] ) {
			$html .= ' style="' . esc_attr( $args['style'] ) . '"';
		}
		$html .= ' role="timer" aria-live="off" aria-label="' . esc_attr__( 'Time remaining until the offer ends', 'sibit-timed-offers' ) . '"';
		if ( $hidden ) {
			$html .= ' hidden';
		}
		$html .= '>';

		$total = count( $units );
		foreach ( $units as $index => $unit ) {
			if ( $index > 0 && $args['show_separator'] && '' !== (string) $args['separator'] ) {
				$html .= '<span class="sito-countdown__sep" aria-hidden="true">' . esc_html( $args['separator'] ) . '</span>';
			}
			$box_class = 'sito-countdown__box';
			if ( $args['show_labels'] ) {
				$box_class .= ' sito-countdown__box--label-' . $position;
			}
			$number = str_pad( (string) $values[ $unit ], 2, '0', STR_PAD_LEFT );
			if ( $persian ) {
				$number = SITO_Jalali::to_persian_digits( $number );
			}
			$html .= '<span class="' . esc_attr( $box_class ) . '">';
			$html .= '<span class="sito-countdown__number" data-sito-unit="' . esc_attr( $unit ) . '">' . esc_html( $number ) . '</span>';
			if ( $args['show_labels'] ) {
				$label = isset( $args['labels'][ $unit ] ) ? (string) $args['labels'][ $unit ] : '';
				$html .= '<span class="sito-countdown__label">' . esc_html( $label ) . '</span>';
			}
			$html .= '</span>';
		}
		$html .= '</div>';
		return $html;
	}
}
