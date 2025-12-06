<?php
/**
 * OpenAI API client for GPT Sales Tax Calculation.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class GPT_STC_API_Client {
	const ENDPOINT      = 'https://api.openai.com/v1/chat/completions';
	const MAX_ATTEMPTS  = 3; // 1 initial + 2 retries.
	const TIMEOUT       = 10;

	/**
	 * @var string
	 */
	private $api_key;

	/**
	 * @var string
	 */
	private $model;

	/**
	 * @var float
	 */
	private $temperature;

	/**
	 * @param string $api_key API key.
	 * @param string $model Model name.
	 * @param float  $temperature Sampling temperature.
	 */
	public function __construct( $api_key, $model, $temperature ) {
		$this->api_key     = (string) $api_key;
		$this->model       = $model ? (string) $model : 'gpt-4.1-mini';
		$this->temperature = is_numeric( $temperature ) ? (float) $temperature : 0.0;
	}

	/**
	 * Fetch tax rate from the OpenAI API.
	 *
	 * @param string $country ISO country code.
	 * @param string $state   State/region code.
	 * @param string $zip     Postal code.
	 * @return array|WP_Error
	 */
	public function fetch_tax_rate( $country, $state, $zip ) {
		if ( empty( $this->api_key ) ) {
			return new WP_Error( 'gpt_stc_missing_key', __( 'OpenAI API key is missing.', 'gpt-sales-tax-calculation' ) );
		}

		$body = $this->build_request_body( $country, $state, $zip );
		$args = array(
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->api_key,
				'Content-Type'  => 'application/json',
			),
			'timeout' => self::TIMEOUT,
			'body'    => wp_json_encode( $body ),
		);

		$attempt  = 0;
		$last_err = null;

		while ( $attempt < self::MAX_ATTEMPTS ) {
			$response = wp_remote_post( self::ENDPOINT, $args );
			$attempt++;

			if ( is_wp_error( $response ) ) {
				$last_err = $response;
				continue;
			}

			$code = wp_remote_retrieve_response_code( $response );
			$body = wp_remote_retrieve_body( $response );

			if ( $code < 200 || $code >= 300 ) {
				$last_err = new WP_Error( 'gpt_stc_http_error', sprintf( __( 'OpenAI API returned HTTP %d', 'gpt-sales-tax-calculation' ), $code ) );
				continue;
			}

			$parsed = json_decode( $body, true );

			if ( ! is_array( $parsed ) || empty( $parsed['choices'][0]['message']['content'] ) ) {
				$last_err = new WP_Error( 'gpt_stc_invalid_response', __( 'Unexpected OpenAI response shape.', 'gpt-sales-tax-calculation' ) );
				continue;
			}

			$content = $parsed['choices'][0]['message']['content'];
			$data    = is_string( $content ) ? json_decode( $content, true ) : $content;

			if ( null === $data ) {
				$last_err = new WP_Error( 'gpt_stc_invalid_json', __( 'OpenAI returned non-JSON content.', 'gpt-sales-tax-calculation' ) );
				continue;
			}

			$normalized = $this->normalize_response( $data );

			if ( is_wp_error( $normalized ) ) {
				$last_err = $normalized;
				continue;
			}

			return $normalized;
		}

		return $last_err ? $last_err : new WP_Error( 'gpt_stc_request_failed', __( 'OpenAI request failed.', 'gpt-sales-tax-calculation' ) );
	}

	/**
	 * Build request body.
	 */
	private function build_request_body( $country, $state, $zip ) {
		$country = strtoupper( trim( (string) $country ) );
		$state   = strtoupper( trim( (string) $state ) );
		$zip     = trim( (string) $zip );

		return array(
			'model'            => $this->model,
			'temperature'      => $this->temperature,
			'response_format'  => $this->get_response_format_schema(),
			'messages'         => array(
				array(
					'role'    => 'system',
					'content' => 'You are a tax calculation model. Return only valid JSON.',
				),
				array(
					'role'    => 'user',
					'content' => sprintf( 'Calculate the combined sales tax based on the following location: country=%s, state=%s, zip=%s. Cover US, Canada, and Mexico tax rules. Return all mandatory fields.', $country, $state, $zip ),
				),
			),
		);
	}

	/**
	 * JSON schema matching the spec.
	 */
	private function get_response_format_schema() {
		return array(
			'type'        => 'json_schema',
			'json_schema' => array(
				'name'   => 'tax_response',
				'schema' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'tax_rate'        => array( 'type' => 'number', 'minimum' => 0, 'maximum' => 1 ),
						'tax_name'        => array( 'type' => 'string', 'minLength' => 1 ),
						'tax_authority'   => array( 'type' => 'string' ),
						'priority'        => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 10 ),
						'compound'        => array( 'type' => 'boolean' ),
						'shipping_taxable'=> array( 'type' => 'boolean' ),
					),
					'required'            => array( 'tax_rate', 'tax_name', 'priority', 'compound', 'shipping_taxable' ),
				),
			),
		);
	}

	/**
	 * Validate and normalize response payload.
	 *
	 * @param array $data Parsed data.
	 * @return array|WP_Error
	 */
	private function normalize_response( $data ) {
		$required = array( 'tax_rate', 'tax_name', 'priority', 'compound', 'shipping_taxable' );

		foreach ( $required as $field ) {
			if ( ! array_key_exists( $field, $data ) ) {
				return new WP_Error( 'gpt_stc_missing_field', sprintf( __( 'Missing field in response: %s', 'gpt-sales-tax-calculation' ), $field ) );
			}
		}

		$tax_rate = (float) $data['tax_rate'];
		if ( $tax_rate < 0 || $tax_rate > 1 ) {
			return new WP_Error( 'gpt_stc_invalid_rate', __( 'Tax rate must be between 0 and 1.', 'gpt-sales-tax-calculation' ) );
		}
		$tax_rate = round( $tax_rate, 5 );

		$priority = (int) $data['priority'];
		$priority = max( 0, min( 10, $priority ) );

		$normalized = array(
			'tax_rate'         => $tax_rate,
			'tax_name'         => sanitize_text_field( (string) $data['tax_name'] ),
			'tax_authority'    => isset( $data['tax_authority'] ) ? sanitize_text_field( (string) $data['tax_authority'] ) : '',
			'priority'         => $priority,
			'compound'         => $this->to_bool( $data['compound'] ),
			'shipping_taxable' => $this->to_bool( $data['shipping_taxable'] ),
		);

		return $normalized;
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
