<?php
/**
 * Zip-Tax API client.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZipTax_API_Client {
	const ENDPOINT    = 'https://api.zip-tax.com/request/v40';
	const BACKOFF_US  = 300000; // 300ms between retries.

	/** @var string */
	private $api_key;

	/** @var int */
	private $timeout;

	/** @var int */
	private $max_attempts;

	/** @var bool */
	private $shipping_override;

	/**
	 * @param string $api_key            API key.
	 * @param int    $timeout            Per-request timeout in seconds.
	 * @param int    $retry_count        Additional attempts after the first call.
	 * @param bool   $shipping_override  Force shipping taxable when true.
	 */
	public function __construct( $api_key, $timeout = 5, $retry_count = 2, $shipping_override = false ) {
		$this->api_key           = (string) $api_key;
		$this->timeout           = max( 1, (int) $timeout );
		$this->max_attempts      = 1 + max( 0, min( 3, (int) $retry_count ) );
		$this->shipping_override = (bool) $shipping_override;
	}

	/**
	 * Perform a tax rate lookup.
	 *
	 * @param string $zip   ZIP code (5-digit or ZIP+4).
	 * @param string $state State code (optional).
	 * @param string $city  City (optional).
	 * @return array|WP_Error Normalized data or error.
	 */
	public function fetch_rate( $zip, $state = '', $city = '' ) {
		if ( empty( $this->api_key ) ) {
			return new WP_Error( 'ziptax_missing_key', __( 'Zip-Tax API key is missing.', 'ziptax-sales-tax' ) );
		}

		$zip   = preg_replace( '/[^0-9-]/', '', trim( (string) $zip ) );
		$state = strtoupper( trim( (string) $state ) );
		$city  = trim( (string) $city );

		if ( empty( $zip ) ) {
			return new WP_Error( 'ziptax_missing_zip', __( 'ZIP code is required for Zip-Tax lookup.', 'ziptax-sales-tax' ) );
		}

		$args = array(
			'key'        => $this->api_key,
			'postalcode' => $zip,
		);

		if ( ! empty( $state ) ) {
			$args['state'] = $state;
		}

		if ( ! empty( $city ) ) {
			$args['city'] = $city;
		}

		$url     = add_query_arg( $args, self::ENDPOINT );
		$attempt = 0;
		$error   = null;

		while ( $attempt < $this->max_attempts ) {
			$response = wp_remote_get(
				$url,
				array(
					'timeout' => $this->timeout,
				)
			);
			$attempt++;

			if ( is_wp_error( $response ) ) {
				$error = $response;
				$this->backoff( $attempt );
				continue;
			}

			$code = wp_remote_retrieve_response_code( $response );
			$body = wp_remote_retrieve_body( $response );

			if ( $code < 200 || $code >= 300 ) {
				$error = new WP_Error( 'ziptax_http_error', sprintf( __( 'Zip-Tax returned HTTP %d.', 'ziptax-sales-tax' ), $code ) );
				$this->backoff( $attempt );
				continue;
			}

			$parsed = json_decode( $body, true );
			if ( ! is_array( $parsed ) || empty( $parsed['results'] ) || ! is_array( $parsed['results'] ) ) {
				$error = new WP_Error( 'ziptax_invalid_response', __( 'Unexpected Zip-Tax response.', 'ziptax-sales-tax' ) );
				$this->backoff( $attempt );
				continue;
			}

			$entry = $parsed['results'][0];
			$normalized = $this->normalize_result( $entry, $state, $city );

			if ( is_wp_error( $normalized ) ) {
				$error = $normalized;
				$this->backoff( $attempt );
				continue;
			}

			$normalized['raw'] = $entry;
			return $normalized;
		}

		return $error ? $error : new WP_Error( 'ziptax_request_failed', __( 'Zip-Tax request failed.', 'ziptax-sales-tax' ) );
	}

	/**
	 * Normalize a single Zip-Tax result entry.
	 *
	 * @param array  $entry Raw result entry.
	 * @param string $state State code.
	 * @param string $city  City name.
	 * @return array|WP_Error
	 */
	private function normalize_result( $entry, $state, $city ) {
		if ( ! isset( $entry['taxSales'] ) || ! is_numeric( $entry['taxSales'] ) ) {
			return new WP_Error( 'ziptax_missing_rate', __( 'Zip-Tax response missing taxSales.', 'ziptax-sales-tax' ) );
		}

		$raw_rate = (float) $entry['taxSales'];
		// Zip-Tax can return either percent (e.g., 8.875) or decimal (e.g., 0.08875). WooCommerce expects percent.
		$rate_percent = $raw_rate < 1 ? $raw_rate * 100 : $raw_rate;
		$rate_percent = round( $rate_percent, 5 );
		$geo_city     = ! empty( $entry['geoCity'] ) ? $entry['geoCity'] : $city;
		$geo_county   = ! empty( $entry['geoCounty'] ) ? $entry['geoCounty'] : '';
		$geo_state    = ! empty( $entry['geoState'] ) ? $entry['geoState'] : $state;

		$label_parts = array();
		if ( ! empty( $geo_city ) ) {
			$label_parts[] = $geo_city;
		} elseif ( ! empty( $geo_county ) ) {
			$label_parts[] = $geo_county;
		}
		$label_parts[] = __( 'Sales Tax', 'ziptax-sales-tax' );
		$label         = implode( ' ', $label_parts );

		$shipping_taxable = $this->shipping_override ? true : $this->to_bool( $entry['freightTaxable'] ?? false );

		return array(
			'rate_percent'     => $rate_percent,
			'label'            => sanitize_text_field( $label ),
			'shipping_taxable' => $shipping_taxable,
			'location'         => array(
				'city'   => sanitize_text_field( $geo_city ),
				'county' => sanitize_text_field( $geo_county ),
				'state'  => sanitize_text_field( $geo_state ),
			),
		);
	}

	/**
	 * Back off between attempts.
	 *
	 * @param int $attempt Attempt number (1-based).
	 */
	private function backoff( $attempt ) {
		if ( $attempt < $this->max_attempts ) {
			usleep( self::BACKOFF_US );
		}
	}

	/**
	 * Normalize boolean-like values.
	 *
	 * @param mixed $value Value to normalize.
	 * @return bool
	 */
	private function to_bool( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_numeric( $value ) ) {
			return (bool) $value;
		}

		$value = strtolower( trim( (string) $value ) );
		return in_array( $value, array( '1', 'true', 'yes', 'on' ), true );
	}
}
