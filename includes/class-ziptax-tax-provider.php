<?php
/**
 * WooCommerce tax hook integration for Zip-Tax Sales Tax.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZipTax_Tax_Provider {
	const CACHE_TTL      = 600; // 10 minutes.
	const ERROR_THROTTLE = 300; // 5 minutes between error logs.

	/** @var WC_Logger_Interface|null */
	private static $logger = null;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'woocommerce_find_rates', array( __CLASS__, 'override_rates' ), 20, 2 );
	}

	/**
	 * Replace matched tax rates with Zip-Tax driven rate when supported.
	 *
	 * @param array $matched_tax_rates Default rates.
	 * @param array $args              Location args.
	 * @return array
	 */
	public static function override_rates( $matched_tax_rates, $args ) {
		if ( ! wc_tax_enabled() ) {
			return $matched_tax_rates;
		}

		$country   = isset( $args['country'] ) ? strtoupper( trim( (string) $args['country'] ) ) : '';
		$state     = isset( $args['state'] ) ? strtoupper( trim( (string) $args['state'] ) ) : '';
		$postcode  = isset( $args['postcode'] ) ? trim( (string) $args['postcode'] ) : '';
		$city      = isset( $args['city'] ) ? trim( (string) $args['city'] ) : '';
		$tax_class = isset( $args['tax_class'] ) ? sanitize_title( (string) $args['tax_class'] ) : '';

		if ( 'US' !== $country || empty( $postcode ) ) {
			return $matched_tax_rates;
		}

		$api_key           = ZipTax_Settings::get_api_key();
		$retry_count       = ZipTax_Settings::get_retry_count();
		$timeout           = ZipTax_Settings::get_timeout();
		$shipping_override = ZipTax_Settings::is_shipping_override_enabled();
		$cache_enabled     = ZipTax_Settings::is_cache_enabled();

		$cache_key = self::build_cache_key( $postcode, $state, $city, $tax_class, $shipping_override );
		if ( $cache_enabled ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && isset( $cached['rate_percent'] ) ) {
				return self::to_wc_rates( $cached, $cache_key, $state, $city );
			}
		}

		$client = new ZipTax_API_Client( $api_key, $timeout, $retry_count, $shipping_override );
		$result = $client->fetch_rate( $postcode, $state, $city );

		if ( is_wp_error( $result ) ) {
			self::handle_error( $result, $country, $state, $postcode, $city, $tax_class );
			return self::zero_rate( $cache_key, $state, $city );
		}

		if ( $cache_enabled ) {
			set_transient( $cache_key, $result, self::CACHE_TTL );
		}

		ZipTax_Admin_Notices::clear_persisted_error();

		return self::to_wc_rates( $result, $cache_key, $state, $city );
	}

	/**
	 * Build cache key using location and relevant flags.
	 */
	private static function build_cache_key( $postcode, $state, $city, $tax_class, $shipping_override ) {
		return 'ziptax_tax_' . md5( implode( '|', array( $postcode, $state, $city, $tax_class, $shipping_override ? 'ship_yes' : 'ship_auto' ) ) );
	}

	/**
	 * Convert normalized response to WooCommerce rates array.
	 */
	private static function to_wc_rates( $data, $cache_key, $state, $city ) {
		$label = ! empty( $data['label'] ) ? $data['label'] : __( 'Sales Tax', 'ziptax-sales-tax' );
		$rate  = round( (float) $data['rate_percent'], 5 );

		return array(
			$cache_key => array(
				'rate'              => $rate,
				'label'             => $label,
				'shipping'          => ! empty( $data['shipping_taxable'] ) ? 'yes' : 'no',
				'compound'          => 'no',
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => $state,
				'tax_rate_name'     => $label,
				'tax_rate_priority' => 1,
				'city'              => $city,
			),
		);
	}

	/**
	 * Return a 0% tax rate fallback.
	 */
	private static function zero_rate( $cache_key, $state, $city ) {
		return array(
			$cache_key => array(
				'rate'              => 0,
				'label'             => __( 'Zero Tax (fallback)', 'ziptax-sales-tax' ),
				'shipping'          => 'yes',
				'compound'          => 'no',
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => $state,
				'tax_rate_name'     => __( 'Zero Tax (fallback)', 'ziptax-sales-tax' ),
				'tax_rate_priority' => 1,
				'city'              => $city,
			),
		);
	}

	/**
	 * Handle errors by logging and surfacing admin notice.
	 *
	 * @param WP_Error $error    Error object.
	 * @param string   $country  Country code.
	 * @param string   $state    State code.
	 * @param string   $postcode ZIP.
	 * @param string   $city     City.
	 * @param string   $tax_class Tax class.
	 */
	private static function handle_error( WP_Error $error, $country, $state, $postcode, $city, $tax_class ) {
		$now            = time();
		$last_error_opt = get_option( 'ziptax_last_error_meta' );
		$last_error_at  = isset( $last_error_opt['time'] ) ? (int) $last_error_opt['time'] : 0;

		$context = array(
			'source'    => 'ziptax',
			'country'   => $country,
			'state'     => $state,
			'postcode'  => $postcode,
			'city'      => $city,
			'tax_class' => $tax_class,
		);

		$message = sprintf(
			/* translators: 1: Country 2: State 3: Postcode 4: Error text */
			__( 'Zip-Tax fallback to 0%% for %1$s-%2$s %3$s: %4$s', 'ziptax-sales-tax' ),
			esc_html( $country ),
			esc_html( $state ),
			esc_html( $postcode ),
			esc_html( $error->get_error_message() )
		);

		$logger = self::logger();
		if ( $logger && ( $now - $last_error_at ) >= self::ERROR_THROTTLE ) {
			$logger->error( $message, $context );
			update_option( 'ziptax_last_error_meta', array( 'time' => $now ) );
		}

		ZipTax_Admin_Notices::persist_error( $message );
	}

	/**
	 * Get logger instance.
	 */
	private static function logger() {
		if ( ! self::$logger ) {
			self::$logger = function_exists( 'wc_get_logger' ) ? wc_get_logger() : null;
		}

		return self::$logger;
	}
}
