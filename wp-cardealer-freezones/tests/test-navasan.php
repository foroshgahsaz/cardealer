<?php
/**
 * Standalone tests for ArzDigital USD→Toman helpers.
 *
 * Run: php tests/test-navasan.php
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

function add_action() {}
function add_filter() {}
function apply_filters( $tag, $value ) {
	return $value;
}
function __( $text ) {
	return $text;
}

require_once dirname( __DIR__ ) . '/includes/class-navasan.php';

$failed = 0;
$passed = 0;

function assert_same( $expected, $actual, $message ) {
	global $failed, $passed;
	if ( $expected === $actual ) {
		$passed++;
		echo "PASS  {$message}\n";
		return;
	}
	$failed++;
	echo "FAIL  {$message}\n";
	echo '      expected: ' . var_export( $expected, true ) . "\n";
	echo '      actual:   ' . var_export( $actual, true ) . "\n";
}

$arz_payload = array(
	'status' => 'success',
	'data'   => array(
		'united-states-dollar' => array(
			'symbol'         => 'USD',
			'name'           => 'United States Dollar',
			'display_name'   => 'دلار آمریکا',
			'change_24h'     => 0,
			'change_irt_24h' => -1.09,
			'price'          => 1,
			'price_irt'      => 200500,
			'updated_at'     => '2026-11-30T10:48:58.000Z',
		),
		'tether'               => array(
			'symbol'         => 'USDT',
			'name'           => 'Tether USDt',
			'display_name'   => 'تتر',
			'change_24h'     => -0.03,
			'change_irt_24h' => -0.03,
			'price'          => 0.9988,
			'price_irt'      => 198726.4,
			'updated_at'     => '2026-11-30T11:11:24.000Z',
		),
	),
);

$parsed = WP_CarDealer_Navasan::extract_rate_from_payload( $arz_payload, 'united-states-dollar' );
assert_same( 200500.0, $parsed['rate'], 'extracts price_irt for united-states-dollar' );
assert_same( 'united-states-dollar', $parsed['item'], 'keeps ArzDigital slug' );
assert_same( 'دلار آمریکا', $parsed['name'], 'extracts display_name' );
assert_same( '2026-11-30T10:48:58.000Z', $parsed['date'], 'uses updated_at' );
assert_same( strtotime( '2026-11-30T10:48:58.000Z' ), $parsed['timestamp'], 'parses updated_at to timestamp' );

$tether = WP_CarDealer_Navasan::extract_rate_from_payload( $arz_payload, 'tether' );
assert_same( 198726.0, $tether['rate'], 'rounds tether price_irt to whole Toman' );

assert_same( 'united-states-dollar', WP_CarDealer_Navasan::normalize_asset_slug( 'USD' ), 'maps legacy USD symbol to slug' );
assert_same( 'tether', WP_CarDealer_Navasan::normalize_asset_slug( 'USDT_IRT' ), 'maps legacy USDT_IRT to tether slug' );

$legacy_payload = array(
	'currency' => array(
		array(
			'date'      => '1405/06/04',
			'time'      => '18:14',
			'time_unix' => 1787755476,
			'symbol'    => 'USD',
			'name'      => 'دلار',
			'price'     => 199000,
			'unit'      => 'تومان',
		),
	),
);
$legacy = WP_CarDealer_Navasan::extract_rate_from_payload( $legacy_payload, 'USD' );
assert_same( 199000.0, $legacy['rate'], 'still parses legacy BrsApi payloads when present' );

$empty = WP_CarDealer_Navasan::extract_rate_from_payload( array( 'foo' => 'bar' ), 'united-states-dollar' );
assert_same( 0.0, $empty['rate'], 'returns 0 for invalid payload' );

$null = WP_CarDealer_Navasan::extract_rate_from_payload( null, 'united-states-dollar' );
assert_same( 0.0, $null['rate'], 'returns 0 for non-array payload' );

assert_same( 200500.0, WP_CarDealer_Navasan::price_to_toman( 200500, 'تومان' ), 'keeps Toman prices as-is' );
assert_same( 85900.0, WP_CarDealer_Navasan::price_to_toman( 859000, 'ریال' ), 'converts Rial prices to Toman' );

assert_same( 5012500000.0, WP_CarDealer_Navasan::convert_amount( 25000, 200500 ), 'converts 25000 USD at 200500 Toman' );
assert_same( 0.0, WP_CarDealer_Navasan::convert_amount( 'abc', 200500 ), 'non-numeric USD becomes 0' );
assert_same( 25000.0, WP_CarDealer_Navasan::convert_amount( 25000, 0 ), 'rate 0 leaves the USD amount unchanged' );

assert_same( 200500.0, WP_CarDealer_Navasan::resolve_cached_rate( 200500, 0 ), 'prefers transient rate' );
assert_same( 198726.0, WP_CarDealer_Navasan::resolve_cached_rate( false, 198726 ), 'falls back to last stored rate' );
assert_same( 0.0, WP_CarDealer_Navasan::resolve_cached_rate( false, 0 ), 'returns 0 when nothing is cached' );

function wp_doing_ajax() {
	return ! empty( $GLOBALS['wp_cardealer_test_doing_ajax'] );
}

function sanitize_text_field( $text ) {
	return is_string( $text ) ? trim( $text ) : '';
}

function wp_unslash( $value ) {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

$GLOBALS['wp_cardealer_test_doing_ajax'] = false;
assert_same( false, WP_CarDealer_Navasan::should_fetch_rate_synchronously(), 'frontend requests do not sync-fetch' );

$GLOBALS['wp_cardealer_test_doing_ajax'] = true;
$_REQUEST['action'] = 'wp_cardealer_navasan_test_token';
assert_same( true, WP_CarDealer_Navasan::should_fetch_rate_synchronously(), 'settings test ajax may sync-fetch' );
$GLOBALS['wp_cardealer_test_doing_ajax'] = false;
unset( $_REQUEST['action'] );

if ( ! defined( 'DOING_CRON' ) ) {
	define( 'DOING_CRON', true );
}
assert_same( true, WP_CarDealer_Navasan::should_fetch_rate_synchronously(), 'wp-cron.php may sync-fetch' );

echo "\n{$passed} passed, {$failed} failed\n";
exit( $failed > 0 ? 1 : 0 );