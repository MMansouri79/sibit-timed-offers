<?php
ini_set( 'memory_limit', '512M' );
ini_set( 'display_errors', '1' );
error_reporting( E_ALL );
require __DIR__ . '/wp-load.php';
if ( class_exists( '\Elementor\Core\Frontend\Performance' ) ) {
	\Elementor\Core\Frontend\Performance::set_use_style_controls( true );
}
if ( method_exists( \Elementor\Plugin::$instance->breakpoints, 'set_responsive_control_duplication_mode' ) ) { \Elementor\Plugin::$instance->breakpoints->set_responsive_control_duplication_mode( 'on' ); }
if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
	require_once ELEMENTOR_PATH . 'includes/base/widget-base.php';
}
class Probe_Archive_Widget extends \Elementor\Widget_Base {
	public function get_name() { return 'woocommerce-archive-products'; }
	public function get_title() { return 'Probe Archive'; }
	public function get_icon() { return 'eicon-archive-products'; }
	public function get_categories() { return array( 'woocommerce-elements' ); }
	protected function register_controls() {}
}
$manager = \Elementor\Plugin::$instance->widgets_manager;
$manager->get_widget_types(); // Boot widgets manager + our plugin widget.
if ( ! isset( $manager->get_widget_types()['woocommerce-archive-products'] ) ) {
	$fake = new Probe_Archive_Widget();
	$manager->register( $fake );
}
$archive = $manager->get_widget_types()['woocommerce-archive-products'];
SITO_Elementor::add_archive_controls( $archive, 'section_query' );
$controls = $archive->get_controls();
echo 'control_count=' . count( $controls ) . "\n";
foreach ( array( 'sito_archive_enabled', 'sito_archive_position', 'sito_archive_label_preset', 'sito_archive_persian_digits', 'sito_archive_section_style_container', 'sito_archive_container_padding', 'sito_archive_container_padding_mobile', 'sito_archive_box_background_background', 'sito_archive_number_typography_typography', 'sito_archive_separator_color' ) as $id ) {
	echo $id . '=' . ( isset( $controls[ $id ] ) ? 'yes' : 'NO' ) . "\n";
}
$post_id = wp_insert_post( array(
	'post_title'   => 'SITO archive probe',
	'post_status'  => 'publish',
	'post_type'    => 'page',
) );
$widget_id = 'a1b2c3d';
$data = array(
	array(
		'id'       => 'sec0001',
		'elType'   => 'section',
		'settings' => array(),
		'elements' => array(
			array(
				'id'       => 'col0001',
				'elType'   => 'column',
				'settings' => array( '_column_size' => 100 ),
				'elements' => array(
					array(
						'id'         => $widget_id,
						'elType'     => 'widget',
						'widgetType' => 'woocommerce-archive-products',
						'settings'   => array(
							'sito_archive_enabled'               => 'yes',
							'sito_archive_persian_digits'        => 'yes',
							'sito_archive_container_width'       => array( 'unit' => '%', 'size' => 80 ),
							'sito_archive_container_width_mobile'=> array( 'unit' => '%', 'size' => 100 ),
							'sito_archive_container_padding'     => array( 'unit' => 'px', 'top' => '10', 'right' => '20', 'bottom' => '30', 'left' => '40', 'isLinked' => false ),
							'sito_archive_container_padding_mobile' => array( 'unit' => 'px', 'top' => '5', 'right' => '6', 'bottom' => '7', 'left' => '8', 'isLinked' => false ),
							'sito_archive_container_radius'      => array( 'unit' => 'px', 'top' => '12', 'right' => '12', 'bottom' => '12', 'left' => '12', 'isLinked' => true ),
							'sito_archive_container_radius_mobile' => array( 'unit' => 'px', 'top' => '4', 'right' => '3', 'bottom' => '2', 'left' => '1', 'isLinked' => false ),
							'sito_archive_container_alignment'   => 'center',
							'sito_archive_container_alignment_mobile' => 'flex-start',
							'sito_archive_box_padding'           => array( 'unit' => 'px', 'top' => '8', 'right' => '8', 'bottom' => '8', 'left' => '8', 'isLinked' => true ),
							'sito_archive_box_padding_mobile'    => array( 'unit' => 'px', 'top' => '2', 'right' => '3', 'bottom' => '4', 'left' => '5', 'isLinked' => false ),
							'sito_archive_box_radius'            => array( 'unit' => 'px', 'top' => '9', 'right' => '9', 'bottom' => '9', 'left' => '9', 'isLinked' => true ),
							'sito_archive_box_radius_tablet'     => array( 'unit' => 'px', 'top' => '6', 'right' => '6', 'bottom' => '6', 'left' => '6', 'isLinked' => true ),
							'sito_archive_box_width'             => array( 'unit' => 'px', 'size' => 90 ),
							'sito_archive_box_width_mobile'      => array( 'unit' => 'px', 'size' => 60 ),
							'sito_archive_boxes_gap'             => array( 'unit' => 'px', 'size' => 14 ),
							'sito_archive_number_color'          => '#ff0000',
							'sito_archive_label_color'           => '#00ff00',
							'sito_archive_label_alignment_mobile'=> 'right',
							'sito_archive_separator_show'        => 'yes',
							'sito_archive_separator_color'       => '#0000ff',
							'sito_archive_separator_spacing'     => array( 'unit' => 'px', 'size' => 7 ),
						),
					),
				),
			),
		),
	),
);
update_post_meta( $post_id, '_elementor_edit_mode', 'builder' );
update_post_meta( $post_id, '_elementor_template_type', 'wp-page' );
update_post_meta( $post_id, '_elementor_version', ELEMENTOR_VERSION );
update_post_meta( $post_id, '_elementor_data', wp_slash( wp_json_encode( $data ) ) );
delete_post_meta( $post_id, '_elementor_css' );
$css_file = new \Elementor\Core\Files\CSS\Post( $post_id );
$css = $css_file->get_content();
echo "CSS_LEN=" . strlen( $css ) . "\n";
echo $css . "\n";

