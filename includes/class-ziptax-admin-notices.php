<?php
/**
 * Admin notices for Zip-Tax Sales Tax.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZipTax_Admin_Notices {
	const TRANSIENT_FLASH   = 'ziptax_flash_notices';
	const OPTION_LAST_ERROR = 'ziptax_last_error';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'render_flash_notices' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_persisted_error' ) );
	}

	/**
	 * Add a single-use error notice.
	 *
	 * @param string $message Message to show.
	 */
	public static function add_flash_error( $message ) {
		self::add_flash( 'error', $message );
	}

	/**
	 * Add a single-use success notice.
	 *
	 * @param string $message Message to show.
	 */
	public static function add_flash_success( $message ) {
		self::add_flash( 'success', $message );
	}

	/**
	 * Persist the last error so admins see it later.
	 *
	 * @param string $message Message to store.
	 */
	public static function persist_error( $message ) {
		update_option(
			self::OPTION_LAST_ERROR,
			array(
				'message' => wp_kses_post( $message ),
				'time'    => time(),
			)
		);
	}

	/**
	 * Clear stored error notice.
	 */
	public static function clear_persisted_error() {
		delete_option( self::OPTION_LAST_ERROR );
	}

	/**
	 * Render flash notices from transient.
	 */
	public static function render_flash_notices() {
		if ( ! self::should_show_notices() ) {
			return;
		}

		$notices = get_transient( self::TRANSIENT_FLASH );
		if ( empty( $notices ) || ! is_array( $notices ) ) {
			return;
		}

		delete_transient( self::TRANSIENT_FLASH );

		foreach ( $notices as $notice ) {
			$type    = isset( $notice['type'] ) && in_array( $notice['type'], array( 'error', 'success', 'warning', 'info' ), true ) ? $notice['type'] : 'info';
			$message = isset( $notice['message'] ) ? $notice['message'] : '';
			printf( '<div class="notice notice-%1$s"><p>%2$s</p></div>', esc_attr( $type ), wp_kses_post( $message ) );
		}
	}

	/**
	 * Render persisted last error notice.
	 */
	public static function render_persisted_error() {
		if ( ! self::should_show_notices() ) {
			return;
		}

		$last_error = get_option( self::OPTION_LAST_ERROR );

		if ( empty( $last_error['message'] ) || empty( $last_error['time'] ) ) {
			return;
		}

		// Only show for 24 hours.
		if ( ( time() - (int) $last_error['time'] ) > DAY_IN_SECONDS ) {
			delete_option( self::OPTION_LAST_ERROR );
			return;
		}

		printf( '<div class="notice notice-error"><p>%s</p></div>', wp_kses_post( $last_error['message'] ) );
	}

	/**
	 * Determine if we should show notices on current screen.
	 */
	private static function should_show_notices() {
		if ( ! is_admin() || ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) ) {
			return false;
		}

		if ( ! function_exists( 'get_current_screen' ) ) {
			return true;
		}

		$screen = get_current_screen();
		if ( ! $screen ) {
			return true;
		}

		if ( false !== strpos( $screen->id, 'woocommerce' ) ) {
			return true;
		}

		if ( false !== strpos( $screen->id, 'ziptax-sales-tax' ) ) {
			return true;
		}

		if ( isset( $screen->post_type ) && 'shop_order' === $screen->post_type ) {
			return true;
		}

		return false;
	}

	/**
	 * Internal helper to add flash notice.
	 *
	 * @param string $type    Notice type.
	 * @param string $message Notice message.
	 */
	private static function add_flash( $type, $message ) {
		$notices   = get_transient( self::TRANSIENT_FLASH );
		$notices   = is_array( $notices ) ? $notices : array();
		$notices[] = array(
			'type'    => $type,
			'message' => wp_kses_post( $message ),
		);

		set_transient( self::TRANSIENT_FLASH, $notices, MINUTE_IN_SECONDS * 10 );
	}
}
