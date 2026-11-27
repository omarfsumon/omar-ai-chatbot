<?php
/**
 * OpenAI Chat Completions provider implementation.
 *
 * @package Omar_AI_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'OAC_OpenAI_Provider' ) ) {

	/**
	 * Handles server-side requests to the OpenAI Chat Completions API.
	 */
	class OAC_OpenAI_Provider implements OAC_Provider_Interface {

		/**
		 * Official OpenAI Chat Completions API endpoint.
		 */
		public const ENDPOINT = 'https://api.openai.com/v1/chat/completions';

		/**
		 * HTTP request timeout in seconds.
		 */
		public const HTTP_TIMEOUT = 30;

		/**
		 * Maximum automatic retries for temporary rate limits.
		 */
		private const MAX_RETRIES = 2;

		/**
		 * Maximum seconds allowed for Retry-After / backoff sleep.
		 */
		private const MAX_RETRY_DELAY_SECONDS = 5;

		/**
		 * Settings manager instance.
		 *
		 * @var OAC_Settings
		 */
		private OAC_Settings $settings;

		/**
		 * Constructor.
		 *
		 * @param OAC_Settings $settings Settings manager instance.
		 */
		public function __construct( OAC_Settings $settings ) {
			$this->settings = $settings;
		}

		/**
		 * {@inheritDoc}
		 */
		public function get_slug(): string {
			return 'openai';
		}

		/**
		 * {@inheritDoc}
		 */
		public function get_name(): string {
			return __( 'OpenAI', 'omar-ai-chatbot' );
		}

		/**
		 * {@inheritDoc}
		 */
		public function get_default_model(): string {
			return 'gpt-4.1-mini';
		}

		/**
		 * {@inheritDoc}
		 */
		public function get_supported_models(): array {
			return array(
				'gpt-4.1-mini' => __( 'gpt-4.1-mini (Default)', 'omar-ai-chatbot' ),
				'gpt-4.1'      => 'gpt-4.1',
				'gpt-4.1-nano' => 'gpt-4.1-nano',
				'gpt-4o-mini'  => 'gpt-4o-mini',
				'gpt-4o'       => 'gpt-4o',
			);
		}

		/**
		 * {@inheritDoc}
		 */
		public function is_configured(): bool {
			return '' !== trim( (string) $this->settings->get( 'api_key', '' ) );
		}

		/**
		 * {@inheritDoc}
		 */
		public function test_connection(): array|WP_Error {
			$model  = (string) $this->settings->get( 'model', $this->get_default_model() );
			$result = $this->send_message( 'Reply with exactly: CONNECTION_OK', 'You are a connection test. Reply with exactly: CONNECTION_OK', array() );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$reply = trim( (string) ( $result['message'] ?? '' ) );
			if ( empty( $result['success'] ) || '' === $reply ) {
				return new WP_Error(
					'oac_api_malformed_response',
					__( 'OpenAI returned an empty connection test response.', 'omar-ai-chatbot' ),
					array(
						'status' => 502,
						'model'  => $model,
					)
				);
			}

			return array(
				'success'     => true,
				'provider'    => $this->get_slug(),
				'model'       => $model,
				'http_status' => 200,
				'message'     => sprintf(
					/* translators: %s: Model ID. */
					__( 'OpenAI connection verified (%s).', 'omar-ai-chatbot' ),
					$model
				),
				'reply'       => $reply,
			);
		}

		/**
		 * {@inheritDoc}
		 */
		public function send_message( string $user_message, string $system_context, array $conversation_history = array() ): array|WP_Error {
			$api_key = trim( (string) $this->settings->get( 'api_key', '' ) );

			if ( '' === $api_key ) {
				$this->log_debug( 'OpenAI request aborted: API key is not configured.' );

				return new WP_Error(
					'oac_missing_api_key',
					__( 'The OpenAI API key is not configured yet. Please contact the site administrator.', 'omar-ai-chatbot' ),
					array( 'status' => 503 )
				);
			}

			$model = $this->resolve_validated_model();
			if ( is_wp_error( $model ) ) {
				return $model;
			}

			$messages = $this->build_messages( $user_message, $system_context, $conversation_history );
			$payload  = array(
				'model'       => $model,
				'messages'    => $messages,
				'temperature' => (float) $this->settings->get( 'temperature', 0.7 ),
				'max_tokens'  => (int) $this->settings->get( 'max_tokens', 500 ),
			);

			$encoded_body = wp_json_encode( $payload );
			if ( false === $encoded_body ) {
				$this->log_debug( 'Failed to JSON-encode OpenAI request payload.' );

				return new WP_Error(
					'oac_encode_error',
					__( 'Unable to prepare the AI request.', 'omar-ai-chatbot' ),
					array( 'status' => 500 )
				);
			}

			$attempt = 0;

			while ( true ) {
				$response = wp_remote_post(
					self::ENDPOINT,
					array(
						'timeout' => self::HTTP_TIMEOUT,
						'headers' => array(
							'Authorization' => 'Bearer ' . $api_key,
							'Content-Type'  => 'application/json',
						),
						'body'    => $encoded_body,
					)
				);

				if ( ! is_wp_error( $response ) ) {
					$status_code = (int) wp_remote_retrieve_response_code( $response );

					if ( 429 === $status_code && $attempt < self::MAX_RETRIES ) {
						$raw_body = (string) wp_remote_retrieve_body( $response );
						$decoded  = json_decode( $raw_body, true );
						$decoded  = is_array( $decoded ) ? $decoded : array();

						if ( ! $this->is_quota_or_billing_error( $decoded ) ) {
							$delay_ms = $this->compute_retry_delay_ms( $response, $attempt );
							if ( null !== $delay_ms ) {
								$this->log_debug(
									'Temporary OpenAI 429 rate limit; retrying after backoff.',
									array(
										'attempt'  => $attempt + 1,
										'delay_ms' => $delay_ms,
										'model'    => $model,
									)
								);
								usleep( $delay_ms * 1000 );
								++$attempt;
								continue;
							}
						}
					}
				}

				return $this->parse_response( $response, $model );
			}
		}

		/**
		 * Validate the configured OpenAI model name.
		 *
		 * @return string|WP_Error
		 */
		private function resolve_validated_model(): string|WP_Error {
			$model     = trim( (string) $this->settings->get( 'model', $this->get_default_model() ) );
			$supported = $this->get_supported_models();

			if ( '' === $model || ! array_key_exists( $model, $supported ) ) {
				$this->log_debug(
					'Configured OpenAI model is invalid.',
					array( 'model' => sanitize_text_field( $model ) )
				);

				return new WP_Error(
					'oac_invalid_model',
					__( 'The configured OpenAI model is invalid. Please contact the site administrator.', 'omar-ai-chatbot' ),
					array(
						'status'    => 502,
						'oac_debug' => array(
							'provider' => 'openai',
							'reason'   => 'invalid_configured_model',
							'model'    => sanitize_text_field( $model ),
						),
					)
				);
			}

			return $model;
		}

		/**
		 * Build OpenAI Chat Completions messages array.
		 *
		 * @param string                            $user_message         Latest user message.
		 * @param string                            $system_context       Server-side system context.
		 * @param array<int, array<string, string>> $conversation_history Prior turns.
		 * @return array<int, array<string, string>>
		 */
		private function build_messages( string $user_message, string $system_context, array $conversation_history ): array {
			$messages = array();

			if ( '' !== $system_context ) {
				$messages[] = array(
					'role'    => 'system',
					'content' => $system_context,
				);
			}

			foreach ( $conversation_history as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$role    = isset( $entry['role'] ) ? (string) $entry['role'] : '';
				$content = isset( $entry['content'] ) ? trim( sanitize_textarea_field( (string) $entry['content'] ) ) : '';
				if ( ! in_array( $role, array( 'user', 'assistant' ), true ) || '' === $content ) {
					continue;
				}
				$messages[] = array(
					'role'    => $role,
					'content' => $content,
				);
			}

			$messages[] = array(
				'role'    => 'user',
				'content' => $user_message,
			);

			return $messages;
		}

		/**
		 * Compute retry delay in milliseconds using Retry-After or bounded exponential backoff with jitter.
		 *
		 * @param array<string, mixed> $response HTTP response array.
		 * @param int                  $attempt  Zero-based retry attempt index.
		 * @return int|null
		 */
		private function compute_retry_delay_ms( array $response, int $attempt ): ?int {
			$retry_after = trim( (string) wp_remote_retrieve_header( $response, 'retry-after' ) );

			if ( '' !== $retry_after && is_numeric( $retry_after ) ) {
				$seconds = (float) $retry_after;
				if ( $seconds > self::MAX_RETRY_DELAY_SECONDS ) {
					return null;
				}
				if ( $seconds > 0 ) {
					return (int) round( $seconds * 1000 );
				}
			}

			$base_ms   = 400 * ( 2 ** $attempt );
			$jitter_ms = wp_rand( 50, 300 );

			return min( self::MAX_RETRY_DELAY_SECONDS * 1000, $base_ms + $jitter_ms );
		}

		/**
		 * Parse and validate the OpenAI HTTP response.
		 *
		 * @param array<string, mixed>|WP_Error $response HTTP response or WP_Error.
		 * @param string                        $model    Configured model name.
		 * @return array{success: bool, message: string, provider: string, usage: array{input_tokens: int, output_tokens: int, total_tokens: int}}|WP_Error
		 */
		private function parse_response( array|WP_Error $response, string $model ): array|WP_Error {
			if ( is_wp_error( $response ) ) {
				$error_code    = (string) $response->get_error_code();
				$error_message = $this->redact_secrets( (string) $response->get_error_message() );

				$this->log_debug(
					'OpenAI HTTP transport error.',
					array(
						'wp_error_code' => $error_code,
						'message'       => $error_message,
						'model'         => $model,
					)
				);

				if ( str_contains( strtolower( $error_message ), 'timed out' ) ) {
					return new WP_Error(
						'oac_api_timeout',
						__( 'The AI service took too long to respond. Please try again.', 'omar-ai-chatbot' ),
						array(
							'status'    => 504,
							'oac_debug' => array(
								'provider'      => 'openai',
								'http_status'   => 0,
								'wp_error_code' => $error_code,
								'message'       => 'Request timed out',
							),
						)
					);
				}

				return new WP_Error(
					'oac_api_connection_error',
					__( 'Unable to connect to OpenAI. Please try again later.', 'omar-ai-chatbot' ),
					array(
						'status'    => 502,
						'oac_debug' => array(
							'provider'      => 'openai',
							'http_status'   => 0,
							'wp_error_code' => $error_code,
							'message'       => $error_message,
						),
					)
				);
			}

			$status_code = (int) wp_remote_retrieve_response_code( $response );
			$raw_body    = (string) wp_remote_retrieve_body( $response );
			$decoded     = json_decode( $raw_body, true );

			if ( 200 !== $status_code ) {
				return $this->handle_http_error(
					$status_code,
					is_array( $decoded ) ? $decoded : array(),
					$response,
					$model
				);
			}

			if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
				$this->log_debug(
					'OpenAI returned invalid JSON.',
					array(
						'status_code' => $status_code,
						'json_error'  => json_last_error_msg(),
						'model'       => $model,
					)
				);

				return new WP_Error(
					'oac_api_malformed_response',
					__( 'Received an invalid response from OpenAI.', 'omar-ai-chatbot' ),
					array(
						'status'    => 502,
						'oac_debug' => array(
							'provider'    => 'openai',
							'http_status' => $status_code,
							'reason'      => 'invalid_json',
						),
					)
				);
			}

			$assistant_message = $decoded['choices'][0]['message']['content'] ?? null;

			if ( ! is_string( $assistant_message ) || '' === trim( $assistant_message ) ) {
				$this->log_debug(
					'OpenAI response missing choices[0].message.content.',
					array(
						'status_code' => $status_code,
						'model'       => $model,
					)
				);

				return new WP_Error(
					'oac_api_malformed_response',
					__( 'OpenAI returned an empty or unexpected response.', 'omar-ai-chatbot' ),
					array(
						'status'    => 502,
						'oac_debug' => array(
							'provider'    => 'openai',
							'http_status' => $status_code,
							'reason'      => 'empty_assistant_content',
						),
					)
				);
			}

			return array(
				'success'  => true,
				'message'  => trim( $assistant_message ),
				'provider' => $this->get_slug(),
				'usage'    => array(
					'input_tokens'  => (int) ( $decoded['usage']['prompt_tokens'] ?? 0 ),
					'output_tokens' => (int) ( $decoded['usage']['completion_tokens'] ?? 0 ),
					'total_tokens'  => (int) ( $decoded['usage']['total_tokens'] ?? 0 ),
				),
			);
		}

		/**
		 * Detect whether an OpenAI error payload indicates billing, credits, quota, or spend limit exhaustion.
		 *
		 * @param array<string, mixed> $decoded Decoded JSON error body.
		 * @return bool
		 */
		private function is_quota_or_billing_error( array $decoded ): bool {
			$error_type = strtolower( (string) ( $decoded['error']['type'] ?? '' ) );
			$error_code = strtolower( (string) ( $decoded['error']['code'] ?? '' ) );
			$error_msg  = strtolower( (string) ( $decoded['error']['message'] ?? '' ) );

			$quota_codes = array(
				'insufficient_quota',
				'billing_hard_limit_reached',
				'billing_not_active',
				'account_deactivated',
			);

			if ( in_array( $error_code, $quota_codes, true ) || in_array( $error_type, $quota_codes, true ) ) {
				return true;
			}

			foreach ( array( 'exceeded your current quota', 'insufficient_quota', 'billing', 'hard limit', 'spend limit', 'credit balance' ) as $phrase ) {
				if ( str_contains( $error_msg, $phrase ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Map non-200 HTTP status codes from OpenAI to accurate, safe WP_Error objects.
		 *
		 * @param int                  $status_code HTTP status code.
		 * @param array<string, mixed> $decoded     Decoded JSON body.
		 * @param array<string, mixed> $response    Full HTTP response array.
		 * @param string               $model       Configured model name.
		 * @return WP_Error
		 */
		private function handle_http_error( int $status_code, array $decoded, array $response, string $model ): WP_Error {
			$api_error_type = sanitize_text_field( (string) ( $decoded['error']['type'] ?? '' ) );
			$api_error_code = sanitize_text_field( (string) ( $decoded['error']['code'] ?? '' ) );
			$api_error_msg  = $this->redact_secrets( sanitize_text_field( (string) ( $decoded['error']['message'] ?? '' ) ) );
			$retry_after    = sanitize_text_field( (string) wp_remote_retrieve_header( $response, 'retry-after' ) );

			if ( strlen( $api_error_msg ) > 300 ) {
				$api_error_msg = substr( $api_error_msg, 0, 300 ) . '...';
			}

			$debug_context = array(
				'provider'    => 'openai',
				'http_status' => $status_code,
				'openai_type' => $api_error_type,
				'openai_code' => $api_error_code,
				'openai_msg'  => $api_error_msg,
				'model'       => $model,
			);

			if ( '' !== $retry_after ) {
				$debug_context['retry_after'] = $retry_after;
			}

			$this->log_debug( 'OpenAI API error response.', $debug_context );

			if ( 401 === $status_code ) {
				return new WP_Error(
					'oac_api_invalid_key',
					__( 'OpenAI authentication failed. Please verify your API key.', 'omar-ai-chatbot' ),
					array(
						'status'    => 502,
						'oac_debug' => $debug_context,
					)
				);
			}

			if ( 403 === $status_code ) {
				return new WP_Error(
					'oac_api_access_denied',
					__( 'Access to OpenAI was denied. Please check your project permissions.', 'omar-ai-chatbot' ),
					array(
						'status'    => 502,
						'oac_debug' => $debug_context,
					)
				);
			}

			if ( 404 === $status_code || 'model_not_found' === $api_error_code ) {
				return new WP_Error(
					'oac_api_model_not_found',
					__( 'The configured OpenAI model or endpoint is unavailable.', 'omar-ai-chatbot' ),
					array(
						'status'    => 502,
						'oac_debug' => $debug_context,
					)
				);
			}

			if ( 429 === $status_code ) {
				if ( $this->is_quota_or_billing_error( $decoded ) ) {
					return new WP_Error(
						'oac_api_quota_exceeded',
						__( 'The AI assistant is temporarily unavailable due to an OpenAI quota or billing limit.', 'omar-ai-chatbot' ),
						array(
							'status'    => 503,
							'oac_debug' => $debug_context,
						)
					);
				}

				return new WP_Error(
					'oac_api_rate_limit',
					__( 'The AI service is currently busy. Please wait a moment and try again.', 'omar-ai-chatbot' ),
					array(
						'status'    => 429,
						'oac_debug' => $debug_context,
					)
				);
			}

			if ( $status_code >= 400 && $status_code < 500 ) {
				return new WP_Error(
					'oac_api_bad_request',
					__( 'The OpenAI request could not be processed. Please check the model and settings.', 'omar-ai-chatbot' ),
					array(
						'status'    => 502,
						'oac_debug' => $debug_context,
					)
				);
			}

			if ( $status_code >= 500 ) {
				return new WP_Error(
					'oac_api_upstream_error',
					__( 'OpenAI is experiencing temporary server issues. Please try again later.', 'omar-ai-chatbot' ),
					array(
						'status'    => 502,
						'oac_debug' => $debug_context,
					)
				);
			}

			return new WP_Error(
				'oac_api_http_error',
				__( 'An unexpected error occurred while communicating with OpenAI.', 'omar-ai-chatbot' ),
				array(
					'status'    => 502,
					'oac_debug' => $debug_context,
				)
			);
		}

		/**
		 * Redact any API key or Bearer token patterns from diagnostic strings.
		 *
		 * @param string $text Input text.
		 * @return string
		 */
		private function redact_secrets( string $text ): string {
			$redacted = preg_replace( '/sk-[A-Za-z0-9_\-]{8,}/', '[REDACTED_KEY]', $text );
			$redacted = preg_replace( '/Bearer\s+[A-Za-z0-9_\-\.]+/i', 'Bearer [REDACTED]', (string) $redacted );

			return (string) $redacted;
		}

		/**
		 * Log diagnostic information when WP_DEBUG or Safe Debug Mode is enabled.
		 *
		 * @param string               $message Log message.
		 * @param array<string, mixed> $context Non-sensitive context.
		 * @return void
		 */
		private function log_debug( string $message, array $context = array() ): void {
			$debug_enabled = ( defined( 'WP_DEBUG' ) && WP_DEBUG ) || (bool) $this->settings->get( 'debug_logging', false );
			if ( ! $debug_enabled ) {
				return;
			}

			$formatted = '[Omar AI Chatbot] ' . $message;
			if ( ! empty( $context ) ) {
				$encoded_context = wp_json_encode( $context );
				if ( false !== $encoded_context ) {
					$formatted .= ' | Context: ' . $encoded_context;
				}
			}

			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( $formatted );
		}
	}
}
