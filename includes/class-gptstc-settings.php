<?php
/**
 * Settings management for GPT Sales Tax Calculation (standalone admin page).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GPT_STC_Settings {
	const OPTION_API_KEY     = 'gpt_stc_api_key';
	const OPTION_MODEL       = 'gpt_stc_model';
	const OPTION_TEMPERATURE = 'gpt_stc_temperature';
	const OPTION_LAST_TEST   = 'gpt_stc_last_test';

	/** @var array */
	private static $last_test_inputs = array(
		'country'  => 'US',
		'state'    => 'CA',
		'postcode' => '90001',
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
			__( 'GPT Sales Tax', 'gpt-sales-tax-calculation' ),
			__( 'GPT Sales Tax', 'gpt-sales-tax-calculation' ),
			'manage_options',
			'gpt-sales-tax',
			array( __CLASS__, 'render_settings_page' ),
			'dashicons-calculator',
			57
		);
	}

	/**
	 * Handle form submissions for settings and testing.
	 */
	public static function handle_forms() {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( isset( $_POST['gptstc_settings_submit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			check_admin_referer( 'gptstc_save_settings' );
			self::save_settings_from_request( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}

		if ( isset( $_POST['gptstc_test_submit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			check_admin_referer( 'gptstc_run_test' );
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
		$model       = isset( $raw[ self::OPTION_MODEL ] ) ? sanitize_text_field( wp_unslash( $raw[ self::OPTION_MODEL ] ) ) : 'gpt-4.1-mini';
		$temperature = isset( $raw[ self::OPTION_TEMPERATURE ] ) ? (float) wp_unslash( $raw[ self::OPTION_TEMPERATURE ] ) : 0.0;

		$temperature = max( 0, min( 2, $temperature ) );

		update_option( self::OPTION_API_KEY, $api_key );
		update_option( self::OPTION_MODEL, $model );
		update_option( self::OPTION_TEMPERATURE, $temperature );

		GPT_STC_Admin_Notices::add_flash_success( __( 'GPT Sales Tax settings saved.', 'gpt-sales-tax-calculation' ) );
	}

	/**
	 * Run a live test lookup from POST data.
	 *
	 * @param array $raw Raw POST data.
	 */
	private static function run_test_from_request( $raw ) {
		$country  = isset( $raw['gptstc_test_country'] ) ? strtoupper( sanitize_text_field( wp_unslash( $raw['gptstc_test_country'] ) ) ) : 'US';
		$state    = isset( $raw['gptstc_test_state'] ) ? strtoupper( sanitize_text_field( wp_unslash( $raw['gptstc_test_state'] ) ) ) : 'CA';
		$postcode = isset( $raw['gptstc_test_postcode'] ) ? sanitize_text_field( wp_unslash( $raw['gptstc_test_postcode'] ) ) : '90001';

		self::$last_test_inputs = array(
			'country'  => $country,
			'state'    => $state,
			'postcode' => $postcode,
		);

		$client = new GPT_STC_API_Client( self::get_api_key(), self::get_model(), self::get_temperature() );
		$result = $client->fetch_tax_rate( $country, $state, $postcode );
		self::$last_test_result = $result;

		$persisted = array( 'inputs' => self::$last_test_inputs );

		if ( is_wp_error( $result ) ) {
			$persisted['error'] = $result->get_error_message();
			update_option( self::OPTION_LAST_TEST, $persisted );
			GPT_STC_Admin_Notices::add_flash_error( sprintf( __( 'GPT Sales Tax test failed: %s', 'gpt-sales-tax-calculation' ), $result->get_error_message() ) );
			return;
		}

		$persisted['result'] = $result;
		update_option( self::OPTION_LAST_TEST, $persisted );

		$rate_display = isset( $result['tax_rate'] ) ? round( (float) $result['tax_rate'] * 100, 4 ) . '%' : 'n/a';
		GPT_STC_Admin_Notices::add_flash_success(
			sprintf(
				__( 'GPT Sales Tax test succeeded. Rate: %1$s, Name: %2$s', 'gpt-sales-tax-calculation' ),
				esc_html( $rate_display ),
				esc_html( $result['tax_name'] ?? '' )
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

		$api_key     = self::get_api_key();
		$model       = self::get_model();
		$temperature = self::get_temperature();

		$persisted_test = get_option( self::OPTION_LAST_TEST );
		if ( null === self::$last_test_result && is_array( $persisted_test ) ) {
			if ( ! empty( $persisted_test['inputs'] ) && is_array( $persisted_test['inputs'] ) ) {
				self::$last_test_inputs = array_merge( self::$last_test_inputs, $persisted_test['inputs'] );
			}

			if ( ! empty( $persisted_test['result'] ) ) {
				self::$last_test_result = $persisted_test['result'];
			} elseif ( ! empty( $persisted_test['error'] ) ) {
				self::$last_test_result = new WP_Error( 'gptstc_last_error', (string) $persisted_test['error'] );
			}
		}

		$test_inputs = self::$last_test_inputs;
		$test_result = self::$last_test_result;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'GPT Sales Tax Calculation', 'gpt-sales-tax-calculation' ); ?></h1>
			<p><?php esc_html_e( 'This plugin calls GPT to calculate sales tax for US, Canada, and Mexico using a strict JSON schema.', 'gpt-sales-tax-calculation' ); ?></p>

			<h2><?php esc_html_e( 'Configuration', 'gpt-sales-tax-calculation' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( 'gptstc_save_settings' ); ?>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><label for="gptstc_api_key"><?php esc_html_e( 'OpenAI API Token', 'gpt-sales-tax-calculation' ); ?></label></th>
							<td>
								<input type="password" name="<?php echo esc_attr( self::OPTION_API_KEY ); ?>" id="gptstc_api_key" value="<?php echo esc_attr( $api_key ); ?>" class="regular-text" autocomplete="off" />
								<p class="description"><?php esc_html_e( 'Stored via WordPress options. Required for tax lookups.', 'gpt-sales-tax-calculation' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="gptstc_model"><?php esc_html_e( 'Model Name', 'gpt-sales-tax-calculation' ); ?></label></th>
							<td>
								<input type="text" name="<?php echo esc_attr( self::OPTION_MODEL ); ?>" id="gptstc_model" value="<?php echo esc_attr( $model ); ?>" class="regular-text" placeholder="gpt-4.1-mini" />
								<p class="description"><?php esc_html_e( 'OpenAI model to use for tax requests.', 'gpt-sales-tax-calculation' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="gptstc_temperature"><?php esc_html_e( 'Temperature', 'gpt-sales-tax-calculation' ); ?></label></th>
							<td>
								<input type="number" name="<?php echo esc_attr( self::OPTION_TEMPERATURE ); ?>" id="gptstc_temperature" value="<?php echo esc_attr( $temperature ); ?>" min="0" max="2" step="0.1" />
								<p class="description"><?php esc_html_e( 'Keep low for deterministic tax results.', 'gpt-sales-tax-calculation' ); ?></p>
							</td>
						</tr>
					</tbody>
				</table>
				<p class="submit">
					<button type="submit" name="gptstc_settings_submit" value="1" class="button button-primary"><?php esc_html_e( 'Save Settings', 'gpt-sales-tax-calculation' ); ?></button>
				</p>
			</form>

			<hr />

			<h2><?php esc_html_e( 'Testing', 'gpt-sales-tax-calculation' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( 'gptstc_run_test' ); ?>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><label for="gptstc_test_country"><?php esc_html_e( 'Country', 'gpt-sales-tax-calculation' ); ?></label></th>
							<td>
								<input type="text" name="gptstc_test_country" id="gptstc_test_country" value="<?php echo esc_attr( $test_inputs['country'] ); ?>" class="regular-text" style="width:90px" maxlength="2" />
								<p class="description"><?php esc_html_e( 'US/CA/MX supported.', 'gpt-sales-tax-calculation' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="gptstc_test_state"><?php esc_html_e( 'State/Province', 'gpt-sales-tax-calculation' ); ?></label></th>
							<td>
								<input type="text" name="gptstc_test_state" id="gptstc_test_state" value="<?php echo esc_attr( $test_inputs['state'] ); ?>" class="regular-text" style="width:120px" maxlength="10" />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="gptstc_test_postcode"><?php esc_html_e( 'Postcode', 'gpt-sales-tax-calculation' ); ?></label></th>
							<td>
								<input type="text" name="gptstc_test_postcode" id="gptstc_test_postcode" value="<?php echo esc_attr( $test_inputs['postcode'] ); ?>" class="regular-text" style="width:180px" />
							</td>
						</tr>
					</tbody>
				</table>
				<p class="submit">
					<button type="submit" name="gptstc_test_submit" value="1" class="button button-secondary"><?php esc_html_e( 'Run Test', 'gpt-sales-tax-calculation' ); ?></button>
				</p>
			</form>

			<?php if ( null !== $test_result ) : ?>
				<h2><?php esc_html_e( 'Last Test Response', 'gpt-sales-tax-calculation' ); ?></h2>
				<?php if ( is_wp_error( $test_result ) ) : ?>
					<div class="notice notice-error"><p><?php echo esc_html( $test_result->get_error_message() ); ?></p></div>
				<?php else : ?>
					<table class="widefat fixed striped" style="max-width:520px;">
						<tbody>
						<?php
						foreach (
							array(
								'tax_rate'         => __( 'Tax Rate (decimal)', 'gpt-sales-tax-calculation' ),
								'tax_name'         => __( 'Tax Name', 'gpt-sales-tax-calculation' ),
								'tax_authority'    => __( 'Tax Authority', 'gpt-sales-tax-calculation' ),
								'priority'         => __( 'Priority', 'gpt-sales-tax-calculation' ),
								'compound'         => __( 'Compound', 'gpt-sales-tax-calculation' ),
								'shipping_taxable' => __( 'Shipping Taxable', 'gpt-sales-tax-calculation' ),
							) as $key => $label_text
						) {
							$value = isset( $test_result[ $key ] ) ? $test_result[ $key ] : '';
							if ( is_bool( $value ) ) {
								$value = $value ? __( 'Yes', 'gpt-sales-tax-calculation' ) : __( 'No', 'gpt-sales-tax-calculation' );
							}
							echo '<tr><th style="width:200px;">' . esc_html( $label_text ) . '</th><td>' . esc_html( is_array( $value ) ? wp_json_encode( $value ) : (string) $value ) . '</td></tr>';
						}
						?>
						</tbody>
					</table>
					<?php
					$pretty_json = wp_json_encode( $test_result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
					if ( $pretty_json ) {
						echo '<p><strong>' . esc_html__( 'Raw JSON', 'gpt-sales-tax-calculation' ) . '</strong></p>';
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

	public static function get_model() {
		return (string) get_option( self::OPTION_MODEL, 'gpt-4.1-mini' );
	}

	public static function get_temperature() {
		return (float) get_option( self::OPTION_TEMPERATURE, 0 );
	}
}
