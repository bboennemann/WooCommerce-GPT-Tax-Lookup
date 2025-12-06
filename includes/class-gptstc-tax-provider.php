<?php
/**
 * WooCommerce tax hook integration for GPT Sales Tax Calculation.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class GPT_STC_Tax_Provider {
	const CACHE_TTL     = 1800; // 30 minutes.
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
	 * Replace matched tax rates with AI-driven rate when supported.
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
		$tax_class = isset( $args['tax_class'] ) ? sanitize_title( (string) $args['tax_class'] ) : '';

		if ( empty( $country ) || empty( $postcode ) ) {
			return $matched_tax_rates;
		}

		if ( ! in_array( $country, array( 'US', 'CA', 'MX' ), true ) ) {
			return $matched_tax_rates;
		}

		$api_key     = GPT_STC_Settings::get_api_key();
		$model       = GPT_STC_Settings::get_model();
		$temperature = GPT_STC_Settings::get_temperature();

		$cache_key = self::build_cache_key( $country, $state, $postcode, $tax_class );
		$cached    = get_transient( $cache_key );

		if ( is_array( $cached ) && isset( $cached['tax_rate'] ) ) {
			return self::to_wc_rates( $cached, $cache_key );
		}

		$client = new GPT_STC_API_Client( $api_key, $model, $temperature );
		$result = $client->fetch_tax_rate( $country, $state, $postcode );

		if ( is_wp_error( $result ) ) {
			self::handle_error( $result, $country, $state, $postcode, $tax_class );
			return self::zero_rate( $cache_key );
		}

		set_transient( $cache_key, $result, self::CACHE_TTL );
		GPT_STC_Admin_Notices::clear_persisted_error();

		return self::to_wc_rates( $result, $cache_key );
	}

	/**
	 * Build cache key using location and tax class.
	 */
	private static function build_cache_key( $country, $state, $postcode, $tax_class ) {
		return 'gpt_stc_tax_' . md5( implode( '|', array( $country, $state, $postcode, $tax_class ) ) );
	}

	/**
	 * Convert normalized response to WooCommerce rates array.
	 */
	private static function to_wc_rates( $data, $cache_key ) {
		$label = ! empty( $data['tax_name'] ) ? $data['tax_name'] : __( 'Tax', 'gpt-sales-tax-calculation' );
		$rate  = round( (float) $data['tax_rate'] * 100, 5 );

		return array(
			$cache_key => array(
				'rate'     => $rate,
				'label'    => $label,
				'shipping' => ! empty( $data['shipping_taxable'] ) ? 'yes' : 'no',
				'compound' => ! empty( $data['compound'] ) ? 'yes' : 'no',
			),
		);
	}

	/**
	 * Return a 0% tax rate fallback.
	 */
	private static function zero_rate( $cache_key ) {
		return array(
			$cache_key => array(
				'rate'     => 0,
				'label'    => __( 'Zero Tax (fallback)', 'gpt-sales-tax-calculation' ),
				'shipping' => 'yes',
				'compound' => 'no',
			),
		);
	}

	/**
	 * Handle errors by logging and surfacing admin notice.
	 */
	private static function handle_error( WP_Error $error, $country, $state, $postcode, $tax_class ) {
		$now            = time();
		$last_error_opt = get_option( 'gpt_stc_last_error_meta' );
		$last_error_at  = isset( $last_error_opt['time'] ) ? (int) $last_error_opt['time'] : 0;

		$context = array(
			'source'    => 'gpt-sales-tax',
			'country'   => $country,
			'state'     => $state,
			'postcode'  => $postcode,
			'tax_class' => $tax_class,
		);

		$message = sprintf(
			/* translators: 1: Country 2: State 3: Postcode 4: Error text */
			__( 'GPT Sales Tax fallback to 0%% for %1$s-%2$s %3$s: %4$s', 'gpt-sales-tax-calculation' ),
			esc_html( $country ),
			esc_html( $state ),
			esc_html( $postcode ),
			esc_html( $error->get_error_message() )
		);

		$logger = self::logger();
		if ( $logger && ( $now - $last_error_at ) >= self::ERROR_THROTTLE ) {
			$logger->error( $message, $context );
			update_option( 'gpt_stc_last_error_meta', array( 'time' => $now ) );
		}

		GPT_STC_Admin_Notices::persist_error( $message );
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
