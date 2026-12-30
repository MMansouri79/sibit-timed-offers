<?php
ini_set( 'memory_limit', '512M' );
ini_set( 'display_errors', '1' );
error_reporting( E_ALL );
require __DIR__ . '/wp-load.php';
if ( class_exists( '\Elementor\Core\Frontend\Performance' ) ) {
	// CLI is detected as frontend, where Elementor 4.4.4 splits style controls out of get_controls().
	\Elementor\Core\Frontend\Performance::set_use_style_controls( true );
}

function p( $label, $value ) {
	echo $label . ': ' . ( is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value ) . "\n";
}

p( 'elementor/loaded', did_action( 'elementor/loaded' ) );
p( 'Elementor version', defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : 'n/a' );
p( 'SITO_Elementor class loaded', class_exists( 'SITO_Elementor' ) );
p( 'SITO_Widget_Countdown loaded before widgets manager boot', class_exists( 'SITO_Widget_Countdown' ) );

$manager = \Elementor\Plugin::$instance->widgets_manager;
$types   = $manager->get_widget_types();
p( 'registered widget count', count( $types ) );
p( 'sito widget registered', isset( $types['sito_timed_offer_countdown'] ) );
p( 'SITO_Widget_Countdown class loaded after widgets manager boot', class_exists( 'SITO_Widget_Countdown' ) );
if ( ! isset( $types['sito_timed_offer_countdown'] ) ) {
	exit( 1 );
}
p( 'woocommerce-archive-products available (Elementor Pro needed)', isset( $types['woocommerce-archive-products'] ) );
p( 'loop-grid available', isset( $types['loop-grid'] ) );

$widget = $types['sito_timed_offer_countdown'];
p( 'widget name', $widget->get_name() );
p( 'widget title', $widget->get_title() );
p( 'widget categories', implode( ',', $widget->get_categories() ) );
p( 'script depends', implode( ',', $widget->get_script_depends() ) );
p( 'style depends', implode( ',', $widget->get_style_depends() ) );

try {
	$controls = $widget->get_controls();
	p( 'control count', count( $controls ) );
	$names = array_keys( $controls );
	$want  = array( 'section_content', 'label_preset', 'label_days', 'label_hours', 'label_minutes', 'label_seconds', 'show_labels', 'label_position', 'persian_digits', 'show_days', 'show_hours', 'show_minutes', 'show_seconds', 'layout', 'alignment', 'separator_show', 'separator_char', 'direction', 'section_style_container', 'container_width', 'container_padding', 'section_style_boxes', 'box_background_background', 'box_width', 'boxes_gap', 'section_style_numbers', 'number_typography_typography', 'number_typography_font_size', 'number_color', 'number_text_shadow_text_shadow', 'section_style_labels', 'label_typography_typography', 'label_color', 'label_padding', 'label_alignment', 'label_spacing', 'section_style_separators', 'separator_color', 'separator_size', 'separator_alignment', 'separator_spacing', 'separator_typography_typography' );
	foreach ( $want as $name ) {
		if ( ! in_array( $name, $names, true ) ) {
			p( 'MISSING CONTROL', $name );
		}
	}
	$sections = array();
	foreach ( $controls as $name => $control ) {
		if ( isset( $control['type'] ) && 'section' === $control['type'] ) {
			$sections[] = $name;
		}
	}
	p( 'sections', implode( ',', $sections ) );
} catch ( \Throwable $e ) {
	p( 'CONTROLS ERROR', get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() );
}

$render_widget = function ( $settings ) use ( $widget ) {
	$w = new SITO_Widget_Countdown( array( 'id' => 'probe' . wp_generate_password( 6, false ), 'settings' => $settings, 'elements' => array() ), array() );
	ob_start();
	try {
		$m = new ReflectionMethod( $w, 'render' );
		$m->setAccessible( true );
		$m->invoke( $w );
	} catch ( \Throwable $e ) {
		ob_end_clean();
		return 'ERROR ' . get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
	}
	return ob_get_clean();
};

// 1. Frontend, no product / no offer => nothing.
$GLOBALS['post']    = null;
$GLOBALS['product'] = null;
p( 'no product frontend render empty', '' === trim( $render_widget( array() ) ) );

// 2. Live offer on a simple product => real window.
$product = new WC_Product_Simple();
$product->set_name( 'Elementor probe offer' );
$product->set_status( 'publish' );
$product->set_regular_price( '200' );
$product->set_sale_price( '120' );
$pid = $product->save();
$term = wp_insert_term( 'Elementor Probe Cat ' . wp_generate_password( 4, false ), 'product_cat' );
$now  = time();
SITO_Lifecycle::apply_offer( $pid, array( 'start' => $now - 60, 'end' => $now + 90061, 'category' => (int) $term['term_id'] ), null );
$GLOBALS['post']    = get_post( $pid );
$GLOBALS['product'] = wc_get_product( $pid );
setup_postdata( $GLOBALS['post'] );

$html = $render_widget( array(
	'show_days'      => 'yes',
	'show_hours'     => 'yes',
	'show_minutes'   => 'yes',
	'show_seconds'   => 'yes',
	'show_labels'    => 'yes',
	'label_position' => 'below',
	'label_preset'   => 'english',
	'show_separator' => 'yes',
	'separator_char' => ':',
	'direction'      => 'auto',
) );
p( 'live render has data-sito-countdown', false !== strpos( $html, 'data-sito-countdown' ) );
p( 'live render has data-start/data-end', false !== strpos( $html, 'data-start="' . ( $now - 60 ) . '"' ) && false !== strpos( $html, 'data-end="' . ( $now + 90061 ) . '"' ) );
p( 'live render not hidden', false === strpos( $html, ' hidden' ) );
p( 'live render labels', ( false !== strpos( $html, 'Days' ) && false !== strpos( $html, 'Seconds' ) ) );
p( 'live render numbers', false !== strpos( $html, 'data-sito-unit="days">01<' ) && false !== strpos( $html, 'data-sito-unit="hours">01<' ) );
p( 'live render separator', false !== strpos( $html, 'sito-countdown__sep' ) );

$html_fa = $render_widget( array(
	'label_preset'   => 'persian',
	'show_labels'    => 'yes',
	'label_position' => 'above',
	'separator_show' => 'yes',
	'separator_char' => '–',
	'direction'      => 'rtl',
	'show_days'      => 'yes',
	'show_hours'     => 'yes',
	'show_minutes'   => 'yes',
	'show_seconds'   => 'yes',
) );
p( 'persian render labels', false !== strpos( $html_fa, 'روز' ) && false !== strpos( $html_fa, 'ساعت' ) && false !== strpos( $html_fa, 'دقیقه' ) && false !== strpos( $html_fa, 'ثانیه' ) );
p( 'persian rtl dir attr', false !== strpos( $html_fa, 'dir="rtl"' ) );
p( 'label position above class', false !== strpos( $html_fa, 'sito-countdown__box--label-above' ) );

$html_pfa = $render_widget( array(
	'label_preset'   => 'persian',
	'show_labels'    => 'yes',
	'persian_digits' => 'yes',
	'show_days'      => 'yes',
	'show_hours'     => 'yes',
	'show_minutes'   => 'yes',
	'show_seconds'   => 'yes',
	'direction'      => 'rtl',
) );
p( 'persian digits option attr', false !== strpos( $html_pfa, 'data-sito-persian-digits="1"' ) );
p( 'persian digits initial output', false !== strpos( $html_pfa, 'data-sito-unit="days">۰۱<' ) && false !== strpos( $html_pfa, 'data-sito-unit="hours">۰۱<' ) );

$html_custom = $render_widget( array(
	'label_preset'   => 'custom',
	'label_days'     => 'D',
	'label_hours'    => 'H',
	'label_minutes'  => 'M',
	'label_seconds'  => 'S',
	'show_labels'    => 'yes',
	'show_days'      => 'yes',
	'show_hours'     => 'yes',
	'show_minutes'   => 'no',
	'show_seconds'   => 'no',
	'separator_show' => '',
) );
p( 'custom labels + unit subset', false !== strpos( $html_custom, '>D<' ) && false === strpos( $html_custom, 'data-sito-unit="seconds"' ) && false !== strpos( $html_custom, 'data-sito-unit="hours"' ) && false === strpos( $html_custom, 'sito-countdown__sep' ) );

// 3. Ordinary product (no offer) in frontend => empty.
$normal = new WC_Product_Simple();
$normal->set_name( 'Elementor probe normal' );
$normal->set_status( 'publish' );
$normal->set_regular_price( '50' );
$nid = $normal->save();
$GLOBALS['post']    = get_post( $nid );
$GLOBALS['product'] = wc_get_product( $nid );
p( 'ordinary product frontend render empty', '' === trim( $render_widget( array() ) ) );

// 4. Expired offer => empty.
$GLOBALS['post']    = get_post( $pid );
$GLOBALS['product'] = wc_get_product( $pid );
global $wpdb;
$wpdb->update( $wpdb->postmeta, array( 'meta_value' => (string) ( $now - 10 ) ), array( 'post_id' => $pid, 'meta_key' => '_sito_offer_end' ) );
update_post_meta( $pid, '_sito_offer_end', $now - 10 );
$prop = new ReflectionProperty( 'SITO_Frontend', 'sale_cache' );
$prop->setAccessible( true );
$prop->setValue( null, array() );
p( 'expired offer frontend render empty', '' === trim( $render_widget( array() ) ) );

echo "PROBE DONE\n";
