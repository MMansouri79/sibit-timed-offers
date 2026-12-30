<?php
/**
 * Live AJAX endpoint probe for SITO_Frontend::ajax_server_time().
 * Run from the WordPress root after installing the test site:
 *   php -d extension=pdo_sqlite -d extension=sqlite3 sito-ajax-probe.php
 * Prints a single JSON line describing the response body and headers.
 */
define( 'DOING_AJAX', true );
require __DIR__ . '/wp-load.php';

$GLOBALS['sito_ajax_probe_done'] = false;
add_filter(
	'wp_die_ajax_handler',
	function () {
		return function () {
			throw new RuntimeException( 'wp_die_ajax_probe' );
		};
	}
);

$before_ms = (int) round( microtime( true ) * 1000 );
ob_start();
try {
	SITO_Frontend::ajax_server_time();
} catch ( Throwable $e ) {
	// Expected: wp_send_json() terminates through wp_die() after printing JSON.
}
$body = ob_get_clean();
$after_ms = (int) round( microtime( true ) * 1000 );
$decoded  = json_decode( $body, true );
$headers  = headers_list();
$no_store = false;
foreach ( $headers as $header ) {
	if ( 0 === stripos( $header, 'Cache-Control:' ) && false !== stripos( $header, 'no-store' ) ) {
		$no_store = true;
	}
}
$data = ( is_array( $decoded ) && isset( $decoded['data'] ) && is_array( $decoded['data'] ) ) ? $decoded['data'] : array();
$server_ms = isset( $data['timestamp'] ) ? (int) $data['timestamp'] : 0;
echo wp_json_encode(
	array(
		'body'        => $body,
		'decoded'     => $decoded,
		'data_keys'   => array_keys( $data ),
		'server_ms'   => $server_ms,
		'within_now'  => ( $server_ms >= $before_ms - 1000 && $server_ms <= $after_ms + 1000 && $server_ms > 1000000000000 ),
		'no_store'    => $no_store,
		'has_success' => is_array( $decoded ) && ! empty( $decoded['success'] ),
	)
) . "\n";
