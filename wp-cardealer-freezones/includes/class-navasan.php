<?php
/**
 * USD to Toman conversion via ArzDigital market prices API.
 *
 * Listing prices are stored in USD. Frontend output is converted to Toman
 * so any theme using the plugin formatters shows Tomans without theme changes.
 *
 * @link https://console.arzdigital.com/dollar-price-api/
 * @package wp-cardealer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WP_CarDealer_Navasan {

	const TRANSIENT_RATE = 'wp_cardealer_navasan_usd_toman_rate';
	const TRANSIENT_REFRESH_LOCK = 'wp_cardealer_navasan_refresh_lock';
	const OPTION_RATE = 'wp_cardealer_navasan_usd_rate';
	const OPTION_LAST_RESULT = 'wp_cardealer_navasan_last_result';
	const DEFAULT_ITEM = 'united-states-dollar';
	const DEFAULT_CACHE_MINUTES = 60;
	const API_URL = 'https://api.arzdigital.com/v1/prices';
	const API_TIMEOUT = 20;
	const REFRESH_LOCK_SECONDS = 300;
	const BUILD = '20261210-arzdigital';

	/**
	 * Per-request memoization so listing archives do not hit the DB dozens of times.
	 *
	 * @var float|null
	 */
	private static $request_rate_cache = null;

	/**
	 * @var bool|null
	 */
	private static $is_enabled_cache = null;

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'maybe_refresh_stale_rate_in_admin' ) );
		add_action( 'wp_cardealer_navasan_refresh_rate', array( __CLASS__, 'refresh_rate' ) );

		add_action( 'wp_ajax_wp_cardealer_navasan_test_token', array( __CLASS__, 'ajax_test_token' ) );
		add_action( 'wpcd_ajax_wp_cardealer_navasan_test_token', array( __CLASS__, 'ajax_test_token' ) );

		add_action( 'update_option_wp_cardealer_settings', array( __CLASS__, 'maybe_flush_rate_cache' ), 10, 2 );
		add_action( 'wp_footer', array( __CLASS__, 'render_build_marker' ), 9999 );

		add_filter( 'wp_cardealer_profiler_report_lines', array( __CLASS__, 'add_profiler_context' ) );
	}

	/**
	 * Surface conversion state inside the shared profiler report.
	 *
	 * @param array $lines
	 * @return array
	 */
	public static function add_profiler_context( $lines ) {
		$lines[] = sprintf(
			'navasan build=%s enabled=%s mode=%s rate=%s cron_bytes=%s',
			self::BUILD,
			self::is_enabled() ? 'yes' : 'no',
			self::use_client_side_conversion() ? 'client' : 'server',
			self::get_usd_toman_rate(),
			self::get_cron_option_bytes()
		);

		return $lines;
	}

	/**
	 * Conversion is active when enabled in settings and an API key exists.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		if ( null !== self::$is_enabled_cache ) {
			return self::$is_enabled_cache;
		}

		if ( wp_cardealer_get_option( 'enable_usd_to_toman', 'yes' ) !== 'yes' ) {
			self::$is_enabled_cache = false;
			return false;
		}

		self::$is_enabled_cache = self::get_api_key() !== '';
		return self::$is_enabled_cache;
	}

	/**
	 * Frontend performance mode: render USD in PHP, convert to Toman in the browser.
	 *
	 * @return bool
	 */
	public static function use_client_side_conversion() {
		if ( ! self::is_enabled() || is_admin() || wp_doing_ajax() ) {
			return false;
		}

		return wp_cardealer_get_option( 'navasan_frontend_convert', 'client' ) !== 'server';
	}

	/**
	 * @return string
	 */
	public static function get_api_key() {
		$key = wp_cardealer_get_option( 'navasan_api_key', '' );

		if ( ! is_string( $key ) ) {
			return '';
		}

		return trim( $key );
	}

	/**
	 * ArzDigital asset slug used as the USD market rate.
	 *
	 * @return string
	 */
	public static function get_usd_item() {
		$item = wp_cardealer_get_option( 'navasan_usd_item', self::DEFAULT_ITEM );

		return self::normalize_asset_slug( $item );
	}

	/**
	 * Map legacy BrsApi symbols and bare USD to ArzDigital slugs.
	 *
	 * @param mixed $item
	 * @return string
	 */
	public static function normalize_asset_slug( $item ) {
		if ( empty( $item ) || ! is_string( $item ) ) {
			return self::DEFAULT_ITEM;
		}

		$item  = trim( $item );
		$lower = strtolower( $item );

		$legacy = array(
			'usd'               => 'united-states-dollar',
			'usd_sell'          => 'united-states-dollar',
			'usd_buy'           => 'united-states-dollar',
			'mex_usd_sell'      => 'united-states-dollar',
			'mob_usd'           => 'united-states-dollar',
			'harat_naghdi_sell' => 'united-states-dollar',
			'usdt_irt'          => 'tether',
		);

		if ( isset( $legacy[ $lower ] ) ) {
			return $legacy[ $lower ];
		}

		return $item;
	}

	/**
	 * @return int
	 */
	public static function get_cache_seconds() {
		$minutes = absint( wp_cardealer_get_option( 'navasan_cache_minutes', self::DEFAULT_CACHE_MINUTES ) );

		if ( $minutes < 5 ) {
			$minutes = 5;
		}

		if ( $minutes > 1440 ) {
			$minutes = 1440;
		}

		return $minutes * MINUTE_IN_SECONDS;
	}

	/**
	 * @return string
	 */
	public static function get_toman_symbol() {
		return apply_filters( 'wp_cardealer_navasan_toman_symbol', __( 'تومان', 'wp-cardealer' ) );
	}

	/**
	 * Cached USD→Toman rate. Reads local cache only — never calls ArzDigital during page render.
	 *
	 * On the frontend only the autoloaded option is consulted, so rendering a
	 * page costs no extra query. Freshness is a wp-admin concern.
	 *
	 * @return float
	 */
	public static function get_usd_toman_rate() {
		if ( null !== self::$request_rate_cache ) {
			return self::$request_rate_cache;
		}

		if ( ! self::is_enabled() ) {
			self::$request_rate_cache = 0.0;
			return self::$request_rate_cache;
		}

		$transient = is_admin() ? get_transient( self::TRANSIENT_RATE ) : false;

		self::$request_rate_cache = self::resolve_cached_rate( $transient, self::get_stored_rate() );

		return self::$request_rate_cache;
	}

	/**
	 * Pick the best locally available rate without calling the API.
	 *
	 * @param mixed $transient
	 * @param mixed $fallback
	 * @return float
	 */
	public static function resolve_cached_rate( $transient, $fallback ) {
		if ( is_numeric( $transient ) && (float) $transient > 0 ) {
			return (float) $transient;
		}

		if ( is_numeric( $fallback ) && (float) $fallback > 0 ) {
			return (float) $fallback;
		}

		return 0.0;
	}

	/**
	 * @return float
	 */
	public static function get_stored_rate() {
		$rate = get_option( self::OPTION_RATE, 0 );
		if ( is_numeric( $rate ) && (float) $rate > 0 ) {
			return (float) $rate;
		}

		return self::get_fallback_rate();
	}

	/**
	 * @return float
	 */
	public static function get_fallback_rate() {
		$last = get_option( self::OPTION_LAST_RESULT, array() );
		if ( ! is_array( $last ) || empty( $last['rate'] ) ) {
			return 0.0;
		}

		return is_numeric( $last['rate'] ) ? (float) $last['rate'] : 0.0;
	}

	/**
	 * Restore the transient when we still have a valid last-known rate.
	 *
	 * @param float $rate
	 * @return void
	 */
	public static function backfill_transient_from_rate( $rate ) {
		$rate = (float) $rate;
		if ( $rate <= 0 ) {
			return;
		}

		set_transient( self::TRANSIENT_RATE, $rate, self::get_cache_seconds() );
	}

	/**
	 * Queue a deferred refresh for WP-Cron. Does not spawn HTTP or call ArzDigital now.
	 *
	 * @return void
	 */
	public static function schedule_immediate_refresh() {
		if ( get_transient( self::TRANSIENT_REFRESH_LOCK ) ) {
			return;
		}

		set_transient( self::TRANSIENT_REFRESH_LOCK, 1, self::REFRESH_LOCK_SECONDS );

		if ( is_admin() ) {
			self::fetch_and_store_rate();
		}
	}

	/**
	 * Never call ArzDigital during a normal visitor/admin page request.
	 * WP-Cron often runs due jobs at shutdown of the same HTTP request (output
	 * buffering keeps TTFB at zero until then), which blocked the homepage for 5–8s+.
	 *
	 * @return bool
	 */
	public static function should_fetch_rate_synchronously() {
		if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
			return true;
		}

		if ( wp_doing_ajax() ) {
			$action = isset( $_REQUEST['action'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) : '';
			if ( in_array( $action, array( 'wp_cardealer_navasan_test_token', 'wpcd_ajax_wp_cardealer_navasan_test_token' ), true ) ) {
				return true;
			}
		}

		return (bool) apply_filters( 'wp_cardealer_navasan_allow_sync_fetch', false );
	}

	/**
	 * @return int
	 */
	public static function get_cron_option_bytes() {
		return class_exists( 'WP_CarDealer_Cron_Repair' ) ? WP_CarDealer_Cron_Repair::get_option_bytes() : 0;
	}

	/**
	 * Refresh the cached rate from wp-admin when the transient expired.
	 *
	 * @return void
	 */
	public static function maybe_refresh_stale_rate_in_admin() {
		if ( ! is_admin() || ! self::is_enabled() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( self::has_fresh_transient_rate() ) {
			return;
		}

		if ( get_transient( 'wp_cardealer_navasan_admin_refresh_lock' ) ) {
			return;
		}

		set_transient( 'wp_cardealer_navasan_admin_refresh_lock', 1, 15 * MINUTE_IN_SECONDS );
		self::fetch_and_store_rate();
	}

	/**
	 * @return bool
	 */
	public static function has_fresh_transient_rate() {
		$cached = get_transient( self::TRANSIENT_RATE );

		return is_numeric( $cached ) && (float) $cached > 0;
	}

	/**
	 * @return void
	 */
	public static function reset_request_rate_cache() {
		self::$request_rate_cache = null;
		self::$is_enabled_cache   = null;
	}

	/**
	 * Convert a USD amount to Toman using the live (cached) rate.
	 *
	 * @param mixed $usd
	 * @return float|mixed
	 */
	public static function convert_usd_to_toman( $usd ) {
		if ( ! is_numeric( $usd ) ) {
			return $usd;
		}

		$rate = self::get_usd_toman_rate();

		return self::convert_amount( $usd, $rate );
	}

	/**
	 * Pure conversion helper (testable without WordPress I/O).
	 *
	 * @param mixed $usd
	 * @param mixed $rate
	 * @return float
	 */
	public static function convert_amount( $usd, $rate ) {
		if ( ! is_numeric( $usd ) || ! is_numeric( $rate ) || (float) $rate <= 0 ) {
			return is_numeric( $usd ) ? (float) $usd : 0.0;
		}

		$toman = round( (float) $usd * (float) $rate );

		return (float) apply_filters( 'wp_cardealer_navasan_converted_amount', $toman, $usd, $rate );
	}

	/**
	 * Stored listing price as entered in USD.
	 *
	 * @param int $post_id
	 * @return mixed
	 */
	public static function get_stored_usd_price( $post_id ) {
		return get_post_meta( $post_id, WP_CARDEALER_LISTING_PREFIX . 'price', true );
	}

	/**
	 * Fetch the latest rate from ArzDigital and cache it.
	 *
	 * @param string $api_key Optional override (settings form test).
	 * @param string $item    Optional override.
	 * @return float
	 */
	public static function refresh_rate( $api_key = '', $item = '' ) {
		if ( ! self::should_fetch_rate_synchronously() ) {
			return (float) self::get_stored_rate();
		}

		return self::fetch_and_store_rate( $api_key, $item );
	}

	/**
	 * Always performs a remote fetch (admin / cron / tests only).
	 *
	 * @param string $api_key
	 * @param string $item
	 * @return float
	 */
	public static function fetch_and_store_rate( $api_key = '', $item = '' ) {
		$result = self::fetch_latest_rate( $api_key, $item );

		if ( empty( $result['success'] ) || empty( $result['rate'] ) ) {
			return 0;
		}

		self::store_rate_result( $result );
		self::$request_rate_cache = (float) $result['rate'];

		return self::$request_rate_cache;
	}

	/**
	 * Persist a successful API payload.
	 *
	 * @param array $result
	 * @return void
	 */
	public static function store_rate_result( $result ) {
		$rate = (float) $result['rate'];
		set_transient( self::TRANSIENT_RATE, $rate, self::get_cache_seconds() );
		update_option( self::OPTION_RATE, $rate, true );
		update_option(
			self::OPTION_LAST_RESULT,
			array(
				'rate'       => $rate,
				'item'       => isset( $result['item'] ) ? $result['item'] : self::get_usd_item(),
				'name'       => isset( $result['name'] ) ? $result['name'] : '',
				'date'       => isset( $result['date'] ) ? $result['date'] : '',
				'timestamp'  => isset( $result['timestamp'] ) ? (int) $result['timestamp'] : time(),
				'unit'       => isset( $result['unit'] ) ? $result['unit'] : 'تومان',
				'fetched_at' => current_time( 'mysql' ),
			),
			false
		);
	}

	/**
	 * Call ArzDigital GET /v1/prices for the configured asset slug.
	 *
	 * @param string $api_key
	 * @param string $item
	 * @return array
	 */
	public static function fetch_latest_rate( $api_key = '', $item = '' ) {
		if ( $api_key === '' ) {
			$api_key = self::get_api_key();
		}

		if ( $item === '' ) {
			$item = self::get_usd_item();
		} else {
			$item = self::normalize_asset_slug( $item );
		}

		if ( $api_key === '' ) {
			return array(
				'success' => false,
				'message' => 'کلید API خالی است.',
			);
		}

		$url = add_query_arg(
			array(
				'slugs' => $item,
			),
			self::API_URL
		);

		$url = apply_filters( 'wp_cardealer_navasan_latest_url', $url, $api_key, $item );

		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => self::API_TIMEOUT,
				'sslverify'   => true,
				'redirection' => 0,
				'headers'     => array(
					'Accept'          => 'application/json',
					'X-API-Key'       => $api_key,
					'Accept-Language' => 'fa-IR',
				),
				'user-agent'  => 'WP-CarDealer-Freezones/' . ( defined( 'WP_CARDEALER_FREEZONES_VERSION' ) ? WP_CARDEALER_FREEZONES_VERSION : '1.0' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( $code === 401 || $code === 403 ) {
			return array(
				'success' => false,
				'message' => 'کلید API نامعتبر است یا درخواست مسدود شد.',
				'code'    => $code,
			);
		}

		if ( $code !== 200 ) {
			$message = 'دریافت نرخ دلار از ارزدیجیتال ممکن نشد.';
			if ( is_array( $data ) && ! empty( $data['message'] ) ) {
				$message = $data['message'];
			} elseif ( is_array( $data ) && ! empty( $data['message_error'] ) ) {
				$message = $data['message_error'];
			}

			return array(
				'success' => false,
				'message' => $message,
				'code'    => $code,
			);
		}

		if ( is_array( $data ) && isset( $data['status'] ) && $data['status'] !== 'success' ) {
			$message = ! empty( $data['message'] ) ? (string) $data['message'] : 'دریافت نرخ دلار از ارزدیجیتال ممکن نشد.';

			return array(
				'success' => false,
				'message' => $message,
				'code'    => $code,
			);
		}

		$parsed = self::extract_rate_from_payload( $data, $item );
		if ( $parsed['rate'] <= 0 ) {
			return array(
				'success' => false,
				'message' => 'ارزدیجیتال نرخ دلار معتبری برنگرداند.',
			);
		}

		$parsed['success'] = true;

		return $parsed;
	}

	/**
	 * Parse ArzDigital (or legacy BrsApi) JSON into a Toman-per-USD rate.
	 *
	 * ArzDigital shape:
	 * { "status": "success", "data": { "united-states-dollar": { "price_irt": 299200, ... } } }
	 *
	 * @param mixed  $data
	 * @param string $item
	 * @return array
	 */
	public static function extract_rate_from_payload( $data, $item = self::DEFAULT_ITEM ) {
		$slug = self::normalize_asset_slug( $item );

		$arz = self::extract_rate_from_arzdigital_payload( $data, $slug );
		if ( $arz['rate'] > 0 ) {
			return $arz;
		}

		return self::extract_rate_from_brs_payload( $data, $item );
	}

	/**
	 * @param mixed  $data
	 * @param string $slug
	 * @return array
	 */
	public static function extract_rate_from_arzdigital_payload( $data, $slug ) {
		$result = array(
			'rate'      => 0.0,
			'item'      => $slug,
			'name'      => '',
			'date'      => '',
			'timestamp' => 0,
			'change'    => '',
			'unit'      => 'تومان',
		);

		if ( ! is_array( $data ) || empty( $data['data'] ) || ! is_array( $data['data'] ) ) {
			return $result;
		}

		$assets = $data['data'];
		$match  = isset( $assets[ $slug ] ) && is_array( $assets[ $slug ] ) ? $assets[ $slug ] : null;

		if ( ! is_array( $match ) ) {
			foreach ( $assets as $key => $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				if ( (string) $key === $slug ) {
					$match = $row;
					break;
				}
				if ( ! empty( $row['symbol'] ) && strcasecmp( (string) $row['symbol'], 'USD' ) === 0 && $slug === 'united-states-dollar' ) {
					$match = $row;
					break;
				}
				if ( ! empty( $row['symbol'] ) && strcasecmp( (string) $row['symbol'], 'USDT' ) === 0 && $slug === 'tether' ) {
					$match = $row;
					break;
				}
			}
		}

		if ( ! is_array( $match ) || ! isset( $match['price_irt'] ) || ! is_numeric( $match['price_irt'] ) ) {
			return $result;
		}

		$rate = round( (float) $match['price_irt'] );
		if ( $rate <= 0 ) {
			return $result;
		}

		$updated_at = isset( $match['updated_at'] ) ? (string) $match['updated_at'] : '';
		$name       = '';
		if ( ! empty( $match['display_name'] ) ) {
			$name = (string) $match['display_name'];
		} elseif ( ! empty( $match['name'] ) ) {
			$name = (string) $match['name'];
		}

		$result['rate']      = $rate;
		$result['item']      = $slug;
		$result['name']      = $name;
		$result['date']      = $updated_at;
		$result['timestamp'] = $updated_at !== '' ? (int) strtotime( $updated_at ) : 0;
		$result['change']    = isset( $match['change_irt_24h'] ) ? $match['change_irt_24h'] : '';
		$result['unit']      = 'تومان';

		return $result;
	}

	/**
	 * Legacy BrsApi payload parser (kept for older cached responses).
	 *
	 * @param mixed  $data
	 * @param string $item
	 * @return array
	 */
	public static function extract_rate_from_brs_payload( $data, $item ) {
		$result = array(
			'rate'      => 0.0,
			'item'      => self::normalize_asset_slug( $item ),
			'name'      => '',
			'date'      => '',
			'timestamp' => 0,
			'change'    => '',
			'unit'      => 'تومان',
		);

		$symbol = $item;
		if ( $item === 'united-states-dollar' || strcasecmp( (string) $item, 'usd' ) === 0 ) {
			$symbol = 'USD';
		} elseif ( $item === 'tether' ) {
			$symbol = 'USDT_IRT';
		}

		$rows = self::flatten_brs_items( $data );
		if ( empty( $rows ) ) {
			return $result;
		}

		$match = null;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['symbol'] ) ) {
				continue;
			}
			if ( strcasecmp( (string) $row['symbol'], (string) $symbol ) === 0 ) {
				$match = $row;
				break;
			}
		}

		if ( ! is_array( $match ) || ! isset( $match['price'] ) || ! is_numeric( $match['price'] ) ) {
			return $result;
		}

		$unit = isset( $match['unit'] ) ? (string) $match['unit'] : 'تومان';
		$rate = self::price_to_toman( (float) $match['price'], $unit );
		if ( $rate <= 0 ) {
			return $result;
		}

		$date = isset( $match['date'] ) ? (string) $match['date'] : '';
		$time = isset( $match['time'] ) ? (string) $match['time'] : '';

		$result['rate']      = $rate;
		$result['item']      = self::normalize_asset_slug( (string) $match['symbol'] );
		$result['name']      = isset( $match['name'] ) ? (string) $match['name'] : '';
		$result['date']      = trim( $date . ( $time !== '' ? ' ' . $time : '' ) );
		$result['timestamp'] = isset( $match['time_unix'] ) ? (int) $match['time_unix'] : 0;
		$result['change']    = isset( $match['change_value'] ) ? $match['change_value'] : '';
		$result['unit']      = 'تومان';

		return $result;
	}

	/**
	 * Collect gold/currency/cryptocurrency rows from a BrsApi payload.
	 *
	 * @param mixed $data
	 * @return array
	 */
	public static function flatten_brs_items( $data ) {
		if ( ! is_array( $data ) ) {
			return array();
		}

		if ( isset( $data['data'] ) && is_array( $data['data'] ) ) {
			$data = $data['data'];
		}

		$rows = array();
		foreach ( array( 'gold', 'currency', 'cryptocurrency' ) as $section ) {
			if ( isset( $data[ $section ] ) && is_array( $data[ $section ] ) ) {
				foreach ( $data[ $section ] as $row ) {
					if ( is_array( $row ) ) {
						$rows[] = $row;
					}
				}
			}
		}

		if ( ! empty( $rows ) ) {
			return $rows;
		}

		if ( isset( $data[0] ) && is_array( $data[0] ) ) {
			return $data;
		}

		return array();
	}

	/**
	 * Normalize a BrsApi price to Toman. Pro docs use Rial; free API uses Toman.
	 *
	 * @param float  $price
	 * @param string $unit
	 * @return float
	 */
	public static function price_to_toman( $price, $unit ) {
		if ( ! is_numeric( $price ) || (float) $price <= 0 ) {
			return 0.0;
		}

		$price = (float) $price;
		$unit  = trim( (string) $unit );

		if ( $unit === 'ریال' || strcasecmp( $unit, 'rial' ) === 0 || strcasecmp( $unit, 'irr' ) === 0 ) {
			return $price / 10;
		}

		return $price;
	}

	/**
	 * @return array
	 */
	public static function get_last_result() {
		$last = get_option( self::OPTION_LAST_RESULT, array() );

		return is_array( $last ) ? $last : array();
	}

	/**
	 * HTML comment so production deploys can be verified via view-source.
	 *
	 * @return void
	 */
	public static function render_build_marker() {
		if ( ! self::is_enabled() ) {
			return;
		}

		echo '<!-- wpcd-navasan-' . esc_attr( self::BUILD ) . ' -->' . "\n";
	}

	public static function schedule_refresh() {
		wp_clear_scheduled_hook( 'wp_cardealer_navasan_refresh_rate' );
	}

	public static function maybe_flush_rate_cache( $old_value, $new_value ) {
		if ( ! is_array( $old_value ) ) {
			$old_value = array();
		}
		if ( ! is_array( $new_value ) ) {
			$new_value = array();
		}
		$keys = array( 'navasan_api_key', 'navasan_usd_item', 'enable_usd_to_toman' );
		$changed = false;
		foreach ( $keys as $key ) {
			$old = isset( $old_value[ $key ] ) ? $old_value[ $key ] : '';
			$new = isset( $new_value[ $key ] ) ? $new_value[ $key ] : '';
			if ( $old !== $new ) {
				$changed = true;
				break;
			}
		}

		if ( ! $changed ) {
			return;
		}

		delete_transient( self::TRANSIENT_RATE );
		delete_transient( self::TRANSIENT_REFRESH_LOCK );
		self::reset_request_rate_cache();
		wp_clear_scheduled_hook( 'wp_cardealer_navasan_refresh_rate' );
		self::schedule_immediate_refresh();
	}

	public static function ajax_test_token() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'اجازهٔ این کار را ندارید.' ) );
		}

		check_ajax_referer( 'wp_cardealer_navasan_test', 'nonce' );

		$api_key = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
		$item    = isset( $_POST['item'] ) ? sanitize_text_field( wp_unslash( $_POST['item'] ) ) : self::DEFAULT_ITEM;

		$result = self::fetch_latest_rate( $api_key, $item );

		if ( empty( $result['success'] ) || empty( $result['rate'] ) ) {
			wp_send_json_error(
				array(
					'message' => isset( $result['message'] ) ? $result['message'] : 'درخواست ناموفق بود.',
				)
			);
		}

		self::store_rate_result( $result );

		wp_send_json_success(
			array(
				'message' => sprintf(
					'اتصال برقرار شد. نرخ فعلی: %1$s تومان به‌ازای هر ۱ دلار (%2$s).',
					number_format_i18n( $result['rate'] ),
					self::get_usd_item_label( $result['item'] )
				),
				'rate'    => $result['rate'],
				'date'    => isset( $result['date'] ) ? $result['date'] : '',
			)
		);
	}

	/**
	 * USD market sources supported by ArzDigital /v1/prices.
	 *
	 * @return array
	 */
	public static function get_usd_item_options() {
		return array(
			'united-states-dollar' => 'دلار آمریکا',
			'tether'               => 'تتر (USDT)',
		);
	}

	/**
	 * Persian label for an ArzDigital asset slug.
	 *
	 * @param string $item
	 * @return string
	 */
	public static function get_usd_item_label( $item ) {
		$slug    = self::normalize_asset_slug( $item );
		$options = self::get_usd_item_options();

		if ( isset( $options[ $slug ] ) ) {
			return $options[ $slug ];
		}

		return 'دلار آمریکا';
	}
}

WP_CarDealer_Navasan::init();
