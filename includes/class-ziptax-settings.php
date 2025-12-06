<?php
/**
 * Settings management for Zip-Tax Sales Tax (standalone admin page).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZipTax_Settings {
	const OPTION_API_KEY           = 'ziptax_api_key';
	const OPTION_RETRY_COUNT       = 'ziptax_retry_count';
	const OPTION_TIMEOUT           = 'ziptax_timeout';
	const OPTION_SHIPPING_OVERRIDE = 'ziptax_shipping_override';
	const OPTION_ENABLE_CACHE      = 'ziptax_enable_cache';
	const OPTION_LAST_TEST         = 'ziptax_last_test';

	/** @var array */
	private static $last_test_inputs = array(
		'zip'   => '90001',
		'state' => 'CA',
		'city'  => 'Los Angeles',
	);

	/** @var array|WP_Error|null */
	private static $last_test_result = null;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_forms' ) );
	}

	/**
	 * Add a standalone admin page.
	 */
	public static function add_menu() {
		add_menu_page(
			__( 'Zip-Tax Sales Tax', 'ziptax-sales-tax' ),
			__( 'Zip-Tax', 'ziptax-sales-tax' ),
			'manage_options',
			'ziptax-sales-tax',
			array( __CLASS__, 'render_settings_page' ),
			'dashicons-admin-generic',
			56
		);
	}

	/**
	 * Handle form submissions for settings and testing.
	 */
	public static function handle_forms() {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Save settings form.
		if ( isset( $_POST['ziptax_settings_submit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			check_admin_referer( 'ziptax_save_settings' );
			self::save_settings_from_request( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}

		// Test form.
		if ( isset( $_POST['ziptax_test_submit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			check_admin_referer( 'ziptax_run_test' );
			self::run_test_from_request( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
	}

	/**
	 * Save settings using POST data.
	 *
	 * @param array $raw Raw POST data.
	 */
	private static function save_settings_from_request( $raw ) {
		$api_key     = isset( $raw[ self::OPTION_API_KEY ] ) ? sanitize_text_field( wp_unslash( $raw[ self::OPTION_API_KEY ] ) ) : '';
		$retry_count = isset( $raw[ self::OPTION_RETRY_COUNT ] ) ? (int) wp_unslash( $raw[ self::OPTION_RETRY_COUNT ] ) : 2;
		$timeout     = isset( $raw[ self::OPTION_TIMEOUT ] ) ? (int) wp_unslash( $raw[ self::OPTION_TIMEOUT ] ) : 5;
		$override    = ! empty( $raw[ self::OPTION_SHIPPING_OVERRIDE ] ) ? 'yes' : 'no';
		$cache       = ! empty( $raw[ self::OPTION_ENABLE_CACHE ] ) ? 'yes' : 'no';

		$retry_count = max( 0, min( 3, $retry_count ) );
		$timeout     = max( 1, min( 30, $timeout ) );

		update_option( self::OPTION_API_KEY, $api_key );
		update_option( self::OPTION_RETRY_COUNT, $retry_count );
		update_option( self::OPTION_TIMEOUT, $timeout );
		update_option( self::OPTION_SHIPPING_OVERRIDE, $override );
		update_option( self::OPTION_ENABLE_CACHE, $cache );

		ZipTax_Admin_Notices::add_flash_success( __( 'Zip-Tax settings saved.', 'ziptax-sales-tax' ) );
	}

	/**
	 * Run a live test lookup from POST data.
	 *
	 * @param array $raw Raw POST data.
	 */
	private static function run_test_from_request( $raw ) {
		$zip   = isset( $raw['ziptax_test_zip'] ) ? sanitize_text_field( wp_unslash( $raw['ziptax_test_zip'] ) ) : '90001';
		$state = isset( $raw['ziptax_test_state'] ) ? strtoupper( sanitize_text_field( wp_unslash( $raw['ziptax_test_state'] ) ) ) : 'CA';
		$city  = isset( $raw['ziptax_test_city'] ) ? sanitize_text_field( wp_unslash( $raw['ziptax_test_city'] ) ) : 'Los Angeles';

		self::$last_test_inputs = array(
			'zip'   => $zip,
			'state' => $state,
			'city'  => $city,
		);

		$client = new ZipTax_API_Client(
			self::get_api_key(),
			self::get_timeout(),
			self::get_retry_count(),
			self::is_shipping_override_enabled()
		);

		$result = $client->fetch_rate( $zip, $state, $city );
		self::$last_test_result = $result;

		$persisted = array(
			'inputs' => self::$last_test_inputs,
		);

		if ( is_wp_error( $result ) ) {
			$persisted['error'] = $result->get_error_message();
			update_option( self::OPTION_LAST_TEST, $persisted );
			ZipTax_Admin_Notices::add_flash_error( sprintf( __( 'Zip-Tax test failed: %s', 'ziptax-sales-tax' ), $result->get_error_message() ) );
			return;
		}

		$persisted['result'] = $result;
		update_option( self::OPTION_LAST_TEST, $persisted );

		$rate_display = isset( $result['rate_percent'] ) ? round( (float) $result['rate_percent'], 5 ) . '%' : 'n/a';
		ZipTax_Admin_Notices::add_flash_success(
			sprintf(
				__( 'Zip-Tax test succeeded. Rate: %1$s, Label: %2$s', 'ziptax-sales-tax' ),
				esc_html( $rate_display ),
				esc_html( $result['label'] ?? '' )
			)
		);
	}

	/**
	 * Render the standalone settings page.
	 */
	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$api_key           = self::get_api_key();
		$retry_count       = self::get_retry_count();
		$timeout           = self::get_timeout();
		$shipping_override = self::is_shipping_override_enabled();
		$cache_enabled     = self::is_cache_enabled();

		// Load persisted last test if present and no test was just run.
		$persisted_test = get_option( self::OPTION_LAST_TEST );
		if ( null === self::$last_test_result && is_array( $persisted_test ) ) {
			if ( ! empty( $persisted_test['inputs'] ) && is_array( $persisted_test['inputs'] ) ) {
				self::$last_test_inputs = array_merge( self::$last_test_inputs, $persisted_test['inputs'] );
			}

			if ( ! empty( $persisted_test['result'] ) ) {
				self::$last_test_result = $persisted_test['result'];
			} elseif ( ! empty( $persisted_test['error'] ) ) {
				self::$last_test_result = new WP_Error( 'ziptax_last_error', (string) $persisted_test['error'] );
			}
		}

		$test_inputs = self::$last_test_inputs;
		$test_result = self::$last_test_result;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Zip-Tax Sales Tax', 'ziptax-sales-tax' ); ?></h1>
			<p><?php esc_html_e( 'This plugin uses the Zip-Tax API to look up U.S. sales tax rates and apply them at checkout.', 'ziptax-sales-tax' ); ?></p>

			<h2><?php esc_html_e( 'Configuration', 'ziptax-sales-tax' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( 'ziptax_save_settings' ); ?>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><label for="ziptax_api_key"><?php esc_html_e( 'API Key', 'ziptax-sales-tax' ); ?></label></th>
							<td>
								<input type="password" name="<?php echo esc_attr( self::OPTION_API_KEY ); ?>" id="ziptax_api_key" value="<?php echo esc_attr( $api_key ); ?>" class="regular-text" autocomplete="off" />
								<p class="description"><?php esc_html_e( 'Required for lookups. Stored securely via WordPress options. Default blank.', 'ziptax-sales-tax' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="ziptax_retry_count"><?php esc_html_e( 'Max Retry Count', 'ziptax-sales-tax' ); ?></label></th>
							<td>
								<input type="number" name="<?php echo esc_attr( self::OPTION_RETRY_COUNT ); ?>" id="ziptax_retry_count" value="<?php echo esc_attr( $retry_count ); ?>" min="0" max="3" step="1" />
								<p class="description"><?php esc_html_e( 'Additional attempts after the first call (total attempts = 1 + retries).', 'ziptax-sales-tax' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="ziptax_timeout"><?php esc_html_e( 'Request Timeout (seconds)', 'ziptax-sales-tax' ); ?></label></th>
							<td>
								<input type="number" name="<?php echo esc_attr( self::OPTION_TIMEOUT ); ?>" id="ziptax_timeout" value="<?php echo esc_attr( $timeout ); ?>" min="1" max="30" step="1" />
								<p class="description"><?php esc_html_e( 'Per-request timeout when calling Zip-Tax.', 'ziptax-sales-tax' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="ziptax_shipping_override"><?php esc_html_e( 'Shipping Taxable Override', 'ziptax-sales-tax' ); ?></label></th>
							<td>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( self::OPTION_SHIPPING_OVERRIDE ); ?>" id="ziptax_shipping_override" value="yes" <?php checked( $shipping_override ); ?> />
									<?php esc_html_e( 'Force shipping taxable; otherwise follow Zip-Tax freightTaxable.', 'ziptax-sales-tax' ); ?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="ziptax_enable_cache"><?php esc_html_e( 'Enable Short Cache', 'ziptax-sales-tax' ); ?></label></th>
							<td>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( self::OPTION_ENABLE_CACHE ); ?>" id="ziptax_enable_cache" value="yes" <?php checked( $cache_enabled ); ?> />
									<?php esc_html_e( 'Cache per ZIP/state/city for 10 minutes (bypassed by the test console).', 'ziptax-sales-tax' ); ?>
								</label>
							</td>
						</tr>
					</tbody>
				</table>
				<p class="submit">
					<button type="submit" name="ziptax_settings_submit" value="1" class="button button-primary"><?php esc_html_e( 'Save Settings', 'ziptax-sales-tax' ); ?></button>
				</p>
			</form>

			<hr />

			<h2><?php esc_html_e( 'Testing', 'ziptax-sales-tax' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( 'ziptax_run_test' ); ?>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><label for="ziptax_test_zip"><?php esc_html_e( 'ZIP', 'ziptax-sales-tax' ); ?></label></th>
							<td>
								<input type="text" name="ziptax_test_zip" id="ziptax_test_zip" value="<?php echo esc_attr( $test_inputs['zip'] ); ?>" class="regular-text" style="width:140px" maxlength="10" />
								<p class="description"><?php esc_html_e( 'U.S. ZIP required. Uses saved API key/retries/timeout. Cache is bypassed.', 'ziptax-sales-tax' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="ziptax_test_state"><?php esc_html_e( 'State', 'ziptax-sales-tax' ); ?></label></th>
							<td>
								<input type="text" name="ziptax_test_state" id="ziptax_test_state" value="<?php echo esc_attr( $test_inputs['state'] ); ?>" class="regular-text" style="width:90px" maxlength="5" />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="ziptax_test_city"><?php esc_html_e( 'City', 'ziptax-sales-tax' ); ?></label></th>
							<td>
								<input type="text" name="ziptax_test_city" id="ziptax_test_city" value="<?php echo esc_attr( $test_inputs['city'] ); ?>" class="regular-text" style="width:200px" maxlength="80" />
							</td>
						</tr>
					</tbody>
				</table>
				<p class="submit">
					<button type="submit" name="ziptax_test_submit" value="1" class="button button-secondary"><?php esc_html_e( 'Run Test', 'ziptax-sales-tax' ); ?></button>
				</p>
			</form>

			<?php if ( null !== $test_result ) : ?>
				<h2><?php esc_html_e( 'Last Test Response', 'ziptax-sales-tax' ); ?></h2>
				<?php if ( is_wp_error( $test_result ) ) : ?>
					<div class="notice notice-error"><p><?php echo esc_html( $test_result->get_error_message() ); ?></p></div>
				<?php else : ?>
					<table class="widefat fixed striped" style="max-width:520px;">
						<tbody>
						<?php
						foreach (
							array(
								'rate_percent'     => __( 'Tax Rate (percent)', 'ziptax-sales-tax' ),
								'label'            => __( 'Label', 'ziptax-sales-tax' ),
								'shipping_taxable' => __( 'Shipping Taxable', 'ziptax-sales-tax' ),
								'location'         => __( 'Location', 'ziptax-sales-tax' ),
							) as $key => $label_text
						) {
							$value = isset( $test_result[ $key ] ) ? $test_result[ $key ] : '';
							if ( is_bool( $value ) ) {
								$value = $value ? __( 'Yes', 'ziptax-sales-tax' ) : __( 'No', 'ziptax-sales-tax' );
							}
							echo '<tr><th style="width:200px;">' . esc_html( $label_text ) . '</th><td>' . esc_html( is_array( $value ) ? wp_json_encode( $value ) : (string) $value ) . '</td></tr>';
						}
						?>
						</tbody>
					</table>
					<?php
					$raw         = isset( $test_result['raw'] ) ? $test_result['raw'] : $test_result;
					$pretty_json = wp_json_encode( $raw, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
					if ( $pretty_json ) {
						echo '<p><strong>' . esc_html__( 'Raw JSON', 'ziptax-sales-tax' ) . '</strong></p>';
						echo '<pre style="max-width:520px; white-space:pre-wrap;">' . esc_html( $pretty_json ) . '</pre>';
					}
					?>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Helper getters.
	 */
	public static function get_api_key() {
		return (string) get_option( self::OPTION_API_KEY, '' );
	}

	public static function get_retry_count() {
		$value = (int) get_option( self::OPTION_RETRY_COUNT, 2 );
		return max( 0, min( 3, $value ) );
	}

	public static function get_timeout() {
		$value = (int) get_option( self::OPTION_TIMEOUT, 5 );
		return max( 1, min( 30, $value ) );
	}

	public static function is_shipping_override_enabled() {
		return 'yes' === get_option( self::OPTION_SHIPPING_OVERRIDE, 'no' );
	}

	public static function is_cache_enabled() {
		return 'yes' === get_option( self::OPTION_ENABLE_CACHE, 'yes' );
	}
}
