<?php
/**
 * Google Gemini Developer API (GenerateContent API) provider implementation.
 *
 * @package Omar_AI_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'OAC_Gemini_Provider' ) ) {

	/**
	 * Handles server-side requests to the official Google Gemini GenerateContent API.
	 *
	 * @see https://ai.google.dev/gemini-api/docs/text-generation
	 */
	class OAC_Gemini_Provider implements OAC_Provider_Interface {

		/**
		 * Official Google Gemini Developer API GenerateContent endpoint template.
		 */
		public const GENERATE_CONTENT_ENDPOINT_TEMPLATE = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';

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
			return 'gemini';
		}

		/**
		 * {@inheritDoc}
		 */
		public function get_name(): string {
			return __( 'Google Gemini', 'omar-ai-chatbot' );
		}

		/**
		 * {@inheritDoc}
		 */
		public function get_default_model(): string {
			return 'gemini-3.5-flash-lite';
		}

		/**
		 * {@inheritDoc}
		 *
		 * Official Gemini Developer API model IDs.
		 */
		public function get_supported_models(): array {
			return array(
				'gemini-3.5-flash-lite' => __( 'gemini-3.5-flash-lite (Default)', 'omar-ai-chatbot' ),
				'gemini-3.8-flash'      => 'gemini-3.8-flash',
				'gemini-4-hydrogen'     => 'gemini-4-hydrogen',
				'gemini-4-argon'        => 'gemini-4-argon',
				'gemini-2.5-flash-lite' => 'gemini-2.5-flash-lite (Legacy)',
			);
		}

		/**
		 * {@inheritDoc}
		 */
		public function is_configured(): bool {
			return '' !== trim( (string) $this->settings->get( 'gemini_api_key', '' ) );
		}

		/**
		 * Test Google Gemini connectivity using the official GenerateContent API.
		 *
		 * @return array{success: bool, provider: string, model: string, http_status: int, message: string, reply: string}|WP_Error
		 */
		public function test_connection(): array|WP_Error {
			$api_key = trim( (string) $this->settings->get( 'gemini_api_key', '' ) );

			if ( '' === $api_key ) {
				$this->log_debug( 'Gemini connection test aborted: API key is not configured.' );

				return new WP_Error(
					'oac_missing_api_key',
					__( 'Google Gemini API key is not saved yet. Enter your key and click Save Settings first.', 'omar-ai-chatbot' ),
					array(
						'status'      => 400,
						'http_status' => 0,
						'model'       => '',
					)
				);
			}

			$model = $this->resolve_validated_model();
			if ( is_wp_error( $model ) ) {
				return $model;
			}

			$endpoint     = sprintf( self::GENERATE_CONTENT_ENDPOINT_TEMPLATE, rawurlencode( $model ) );
			$payload      = array(
				'contents' => array(
					array(
						'role'  => 'user',
						'parts' => array(
							array(
								'text' => 'Reply with exactly: CONNECTION_OK',
							),
						),
					),
				),
			);
			$encoded_body = wp_json_encode( $payload );

			if ( false === $encoded_body ) {
				return new WP_Error(
					'oac_encode_error',
					__( 'Unable to prepare the Gemini connection test request.', 'omar-ai-chatbot' ),
					array(
						'status'      => 500,
						'http_status' => 0,
						'model'       => $model,
					)
				);
			}

			$response = wp_remote_post(
				$endpoint,
				array(
					'timeout' => self::HTTP_TIMEOUT,
					'headers' => array(
						'x-goog-api-key' => $api_key,
						'Content-Type'   => 'application/json',
					),
					'body'    => $encoded_body,
				)
			);

			$parsed = $this->parse_generate_content_response(
				$response,
				$model,
				1,
				1,
				array( 'user' )
			);

			if ( is_wp_error( $parsed ) ) {
				return $parsed;
			}

			return array(
				'success'     => true,
				'provider'    => $this->get_slug(),
				'model'       => $model,
				'http_status' => 200,
				'message'     => sprintf(
					/* translators: 1: Model ID, 2: Extracted response text. */
					__( 'Google Gemini connection verified (%1$s) — Response: %2$s', 'omar-ai-chatbot' ),
					$model,
					$parsed['message']
				),
				'reply'       => $parsed['message'],
			);
		}

		/**
		 * {@inheritDoc}
		 *
		 * Sends multi-turn chat requests using the official GenerateContent API
		 * with separate systemInstruction and validated alternating user/model contents.
		 */
		public function send_message( string $user_message, string $system_context, array $conversation_history = array() ): array|WP_Error {
			$api_key = trim( (string) $this->settings->get( 'gemini_api_key', '' ) );

			if ( '' === $api_key ) {
				$this->log_debug( 'Gemini request aborted: API key is not configured.' );

				return new WP_Error(
					'oac_missing_api_key',
					__( 'The Google Gemini API key is not configured yet. Please contact the site administrator.', 'omar-ai-chatbot' ),
					array( 'status' => 503 )
				);
			}

			$model = $this->resolve_validated_model();
			if ( is_wp_error( $model ) ) {
				return $model;
			}

			$contents      = $this->build_contents( $user_message, $conversation_history );
			$message_count = count( $contents );
			$turn_number   = (int) ceil( $message_count / 2 );
			$role_sequence = array_map(
				static fn( array $item ): string => (string) ( $item['role'] ?? '' ),
				$contents
			);

			$payload = array(
				'contents'         => $contents,
				'generationConfig' => array(
					'temperature'     => (float) $this->settings->get( 'temperature', 0.7 ),
					'maxOutputTokens' => (int) $this->settings->get( 'max_tokens', 500 ),
				),
			);

			if ( '' !== trim( $system_context ) ) {
				$payload['systemInstruction'] = array(
					'parts' => array(
						array(
							'text' => $system_context,
						),
					),
				);
			}

			$encoded_body = wp_json_encode( $payload );
			if ( false === $encoded_body ) {
				$this->log_debug( 'Failed to JSON-encode Gemini GenerateContent payload.' );

				return new WP_Error(
					'oac_encode_error',
					__( 'Unable to prepare the AI request.', 'omar-ai-chatbot' ),
					array( 'status' => 500 )
				);
			}

			$endpoint = sprintf( self::GENERATE_CONTENT_ENDPOINT_TEMPLATE, rawurlencode( $model ) );
			$attempt  = 0;

			while ( true ) {
				$response = wp_remote_post(
					$endpoint,
					array(
						'timeout' => self::HTTP_TIMEOUT,
						'headers' => array(
							'x-goog-api-key' => $api_key,
							'Content-Type'   => 'application/json',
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
									'Temporary Gemini 429 rate limit; retrying after backoff.',
									array(
										'endpoint'      => 'POST /v1beta/models/' . $model . ':generateContent',
										'turn_number'   => $turn_number,
										'message_count' => $message_count,
										'attempt'       => $attempt + 1,
										'delay_ms'      => $delay_ms,
									)
								);
								usleep( $delay_ms * 1000 );
								++$attempt;
								continue;
							}
						}
					}
				}

				return $this->parse_generate_content_response(
					$response,
					$model,
					$turn_number,
					$message_count,
					$role_sequence
				);
			}
		}

		/**
		 * Validate the configured Gemini model name.
		 *
		 * @return string|WP_Error
		 */
		private function resolve_validated_model(): string|WP_Error {
			$model     = trim( (string) $this->settings->get( 'gemini_model', $this->get_default_model() ) );
			$supported = $this->get_supported_models();

			if ( '' === $model || ! array_key_exists( $model, $supported ) ) {
				$this->log_debug(
					'Configured Gemini model is invalid.',
					array( 'model' => sanitize_text_field( $model ) )
				);

				return new WP_Error(
					'oac_invalid_model',
					__( 'The configured Google Gemini model is invalid. Please contact the site administrator.', 'omar-ai-chatbot' ),
					array(
						'status'      => 502,
						'http_status' => 0,
						'model'       => sanitize_text_field( $model ),
						'oac_debug'   => array(
							'provider' => 'gemini',
							'reason'   => 'invalid_configured_model',
							'model'    => sanitize_text_field( $model ),
						),
					)
				);
			}

			return $model;
		}

		/**
		 * Build validated GenerateContent contents[] array.
		 *
		 * - Maps 'user' -> 'user' and 'assistant' -> 'model'.
		 * - Removes empty messages and invalid roles.
		 * - Excludes static frontend welcome message if present at the start.
		 * - Ensures history starts with 'user' and alternates strictly 'user' / 'model'.
		 * - Appends current user_message exactly once and guarantees last turn is 'user'.
		 * - Enforces history count and character limits.
		 *
		 * @param string                            $user_message         Sanitized current user message.
		 * @param array<int, array<string, string>> $conversation_history Prior turns from client.
		 * @return array<int, array{role: string, parts: array<int, array{text: string}>}>
		 */
		private function build_contents( string $user_message, array $conversation_history ): array {
			$welcome_message = trim( (string) $this->settings->get( 'welcome_message', '' ) );
			$normalized      = array();
			$total_chars     = 0;

			foreach ( $conversation_history as $index => $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}

				$raw_role = isset( $entry['role'] ) ? (string) $entry['role'] : '';
				$content  = isset( $entry['content'] ) ? trim( sanitize_textarea_field( (string) $entry['content'] ) ) : '';

				if ( ! in_array( $raw_role, array( 'user', 'assistant' ), true ) || '' === $content ) {
					continue;
				}

				// Exclude static frontend welcome message if it appears as an opening assistant turn.
				if ( 0 === $index && 'assistant' === $raw_role && '' !== $welcome_message && $content === $welcome_message ) {
					continue;
				}

				$mapped_role = 'assistant' === $raw_role ? 'model' : 'user';

				// Must start with a 'user' turn.
				if ( empty( $normalized ) && 'user' !== $mapped_role ) {
					continue;
				}

				$msg_len = mb_strlen( $content, 'UTF-8' );
				if ( $msg_len > OAC_Security::MAX_MESSAGE_LENGTH ) {
					$content = mb_substr( $content, 0, OAC_Security::MAX_MESSAGE_LENGTH, 'UTF-8' );
					$msg_len = OAC_Security::MAX_MESSAGE_LENGTH;
				}

				if ( $total_chars + $msg_len > OAC_Security::MAX_HISTORY_TOTAL_CHARS ) {
					break;
				}

				$last_index = count( $normalized ) - 1;
				if ( $last_index >= 0 && $normalized[ $last_index ]['role'] === $mapped_role ) {
					// Maintain strict alternating turns by keeping the latest message for consecutive same-role entries.
					$total_chars                 -= mb_strlen( $normalized[ $last_index ]['parts'][0]['text'], 'UTF-8' );
					$normalized[ $last_index ]    = array(
						'role'  => $mapped_role,
						'parts' => array(
							array( 'text' => $content ),
						),
					);
					$total_chars                 += $msg_len;
					continue;
				}

				$normalized[] = array(
					'role'  => $mapped_role,
					'parts' => array(
						array( 'text' => $content ),
					),
				);
				$total_chars += $msg_len;

				if ( count( $normalized ) >= OAC_Security::MAX_HISTORY_ITEMS ) {
					break;
				}
			}

			// Ensure the history ends with 'model' before appending the current 'user' message.
			while ( ! empty( $normalized ) ) {
				$last = end( $normalized );
				if ( is_array( $last ) && 'model' === ( $last['role'] ?? '' ) ) {
					break;
				}
				array_pop( $normalized );
			}

			// Append the current user message exactly once as the final 'user' turn.
			$normalized[] = array(
				'role'  => 'user',
				'parts' => array(
					array( 'text' => $user_message ),
				),
			);

			return $normalized;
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
		 * Parse and validate a Gemini GenerateContent API response.
		 *
		 * Parses candidates[].content.parts[].text and logs safe diagnostic metadata.
		 *
		 * @param array<string, mixed>|WP_Error $response      HTTP response or WP_Error.
		 * @param string                        $model         Configured model ID.
		 * @param int                           $turn_number   Conversation turn number.
		 * @param int                           $message_count Number of contents[] entries sent.
		 * @param array<int, string>            $role_sequence Ordered roles sent in contents[].
		 * @return array{success: bool, message: string, provider: string, usage: array{input_tokens: int, output_tokens: int, total_tokens: int}}|WP_Error
		 */
		private function parse_generate_content_response(
			array|WP_Error $response,
			string $model,
			int $turn_number,
			int $message_count,
			array $role_sequence
		): array|WP_Error {
			$endpoint_label = 'POST /v1beta/models/' . $model . ':generateContent';

			if ( is_wp_error( $response ) ) {
				$error_code    = (string) $response->get_error_code();
				$error_message = $this->redact_secrets( (string) $response->get_error_message() );

				$this->log_debug(
					'Gemini GenerateContent HTTP transport error.',
					array(
						'endpoint'      => $endpoint_label,
						'model'         => $model,
						'turn_number'   => $turn_number,
						'message_count' => $message_count,
						'role_sequence' => $role_sequence,
						'http_status'   => 0,
						'parser_status' => 'transport_error',
						'wp_error_code' => $error_code,
						'error_details' => $error_message,
					)
				);

				if ( str_contains( strtolower( $error_message ), 'timed out' ) ) {
					return new WP_Error(
						'oac_api_timeout',
						__( 'Google Gemini took too long to respond. Please try again.', 'omar-ai-chatbot' ),
						array(
							'status'      => 504,
							'http_status' => 0,
							'model'       => $model,
							'oac_debug'   => array(
								'provider'      => 'gemini',
								'http_status'   => 0,
								'wp_error_code' => $error_code,
								'message'       => 'Request timed out',
							),
						)
					);
				}

				return new WP_Error(
					'oac_api_connection_error',
					__( 'Unable to connect to Google Gemini. Please try again later.', 'omar-ai-chatbot' ),
					array(
						'status'      => 502,
						'http_status' => 0,
						'model'       => $model,
						'oac_debug'   => array(
							'provider'      => 'gemini',
							'http_status'   => 0,
							'wp_error_code' => $error_code,
							'message'       => $error_message,
						),
					)
				);
			}

			$status_code  = (int) wp_remote_retrieve_response_code( $response );
			$content_type = sanitize_text_field( (string) wp_remote_retrieve_header( $response, 'content-type' ) );
			$raw_body     = (string) wp_remote_retrieve_body( $response );
			$decoded      = json_decode( $raw_body, true );
			$json_ok      = JSON_ERROR_NONE === json_last_error() && is_array( $decoded );

			if ( 200 !== $status_code ) {
				return $this->handle_http_error(
					$status_code,
					$content_type,
					$json_ok ? $decoded : array(),
					$response,
					$model,
					$endpoint_label,
					$turn_number,
					$message_count,
					$role_sequence
				);
			}

			if ( ! $json_ok ) {
				$this->log_debug(
					'Gemini GenerateContent returned invalid JSON.',
					array(
						'endpoint'      => $endpoint_label,
						'model'         => $model,
						'turn_number'   => $turn_number,
						'message_count' => $message_count,
						'role_sequence' => $role_sequence,
						'http_status'   => $status_code,
						'content_type'  => $content_type,
						'json_decoded'  => false,
						'parser_status' => 'invalid_json',
						'json_error'    => json_last_error_msg(),
					)
				);

				return new WP_Error(
					'oac_api_malformed_response',
					__( 'Received an invalid response from Google Gemini.', 'omar-ai-chatbot' ),
					array(
						'status'      => 502,
						'http_status' => $status_code,
						'model'       => $model,
						'oac_debug'   => array(
							'provider'    => 'gemini',
							'http_status' => $status_code,
							'reason'      => 'invalid_json',
						),
					)
				);
			}

			$candidates      = isset( $decoded['candidates'] ) && is_array( $decoded['candidates'] ) ? $decoded['candidates'] : array();
			$candidate_count = count( $candidates );
			$block_reason    = sanitize_text_field( (string) ( $decoded['promptFeedback']['blockReason'] ?? '' ) );
			$finish_reason   = '';
			$text_chunks     = array();
			$text_part_count = 0;

			foreach ( $candidates as $candidate ) {
				if ( ! is_array( $candidate ) ) {
					continue;
				}
				if ( '' === $finish_reason && isset( $candidate['finishReason'] ) ) {
					$finish_reason = sanitize_text_field( (string) $candidate['finishReason'] );
				}

				$parts = $candidate['content']['parts'] ?? null;
				if ( ! is_array( $parts ) ) {
					continue;
				}

				foreach ( $parts as $part ) {
					if ( is_array( $part ) && isset( $part['text'] ) && is_string( $part['text'] ) ) {
						$part_text = trim( $part['text'] );
						if ( '' !== $part_text ) {
							$text_chunks[] = $part_text;
							++$text_part_count;
						}
					}
				}
			}

			$extracted_text = trim( implode( "\n", $text_chunks ) );
			$text_length    = strlen( $extracted_text );

			$diag = array(
				'endpoint'              => $endpoint_label,
				'model'                 => $model,
				'turn_number'           => $turn_number,
				'message_count'         => $message_count,
				'role_sequence'         => $role_sequence,
				'http_status'           => $status_code,
				'content_type'          => $content_type,
				'json_decoded'          => true,
				'top_level_keys'        => array_keys( $decoded ),
				'candidate_count'       => $candidate_count,
				'finish_reason'         => $finish_reason,
				'block_reason'          => $block_reason,
				'text_part_count'       => $text_part_count,
				'extracted_text_length' => $text_length,
			);

			$safety_reasons = array( 'SAFETY', 'RECITATION', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'SPII' );
			if ( '' !== $block_reason || in_array( strtoupper( $finish_reason ), $safety_reasons, true ) ) {
				$diag['parser_status'] = 'safety_blocked';
				$this->log_debug( 'Gemini GenerateContent response blocked by safety filters.', $diag );

				return new WP_Error(
					'oac_api_safety_blocked',
					__( 'The response could not be displayed due to AI safety filters. Please try rephrasing your question.', 'omar-ai-chatbot' ),
					array(
						'status'      => 422,
						'http_status' => $status_code,
						'model'       => $model,
						'oac_debug'   => array_merge( $diag, array( 'reason' => 'safety_blocked' ) ),
					)
				);
			}

			if ( 'MAX_TOKENS' === strtoupper( $finish_reason ) && '' === $extracted_text ) {
				$diag['parser_status'] = 'token_limit';
				$this->log_debug( 'Gemini GenerateContent hit maxOutputTokens before producing text.', $diag );

				return new WP_Error(
					'oac_api_token_limit',
					__( 'The response exceeded the configured maximum token limit. Please increase Maximum Output Tokens in settings.', 'omar-ai-chatbot' ),
					array(
						'status'      => 502,
						'http_status' => $status_code,
						'model'       => $model,
						'oac_debug'   => array_merge( $diag, array( 'reason' => 'max_tokens_empty' ) ),
					)
				);
			}

			if ( 0 === $candidate_count || '' === $extracted_text ) {
				$diag['parser_status'] = 'empty_response';
				$this->log_debug( 'Gemini GenerateContent returned empty candidates or no text parts.', $diag );

				return new WP_Error(
					'oac_api_empty_response',
					__( 'Google Gemini returned an empty or unexpected response.', 'omar-ai-chatbot' ),
					array(
						'status'      => 502,
						'http_status' => $status_code,
						'model'       => $model,
						'oac_debug'   => array_merge( $diag, array( 'reason' => 'empty_candidates_or_text' ) ),
					)
				);
			}

			$diag['parser_status'] = 'ok';
			$this->log_debug( 'Gemini GenerateContent response parsed successfully.', $diag );

			return array(
				'success'  => true,
				'message'  => $extracted_text,
				'provider' => $this->get_slug(),
				'usage'    => array(
					'input_tokens'  => (int) ( $decoded['usageMetadata']['promptTokenCount'] ?? 0 ),
					'output_tokens' => (int) ( $decoded['usageMetadata']['candidatesTokenCount'] ?? 0 ),
					'total_tokens'  => (int) ( $decoded['usageMetadata']['totalTokenCount'] ?? 0 ),
				),
			);
		}

		/**
		 * Detect whether a Gemini error payload indicates billing, quota, or spend limit exhaustion.
		 *
		 * @param array<string, mixed> $decoded Decoded JSON error body.
		 * @return bool
		 */
		private function is_quota_or_billing_error( array $decoded ): bool {
			$status  = strtolower( (string) ( $decoded['error']['status'] ?? '' ) );
			$message = strtolower( (string) ( $decoded['error']['message'] ?? '' ) );

			if ( 'resource_exhausted' === $status ) {
				foreach ( array( 'quota', 'billing', 'credit', 'spend', 'limit exceeded', 'free tier' ) as $phrase ) {
					if ( str_contains( $message, $phrase ) ) {
						return true;
					}
				}
			}

			foreach ( array( 'billing', 'insufficient_quota', 'spend limit', 'exceeded your current quota' ) as $phrase ) {
				if ( str_contains( $message, $phrase ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Map non-200 HTTP status codes from Google Gemini to accurate, safe WP_Error objects.
		 *
		 * @param int                  $status_code    HTTP status code.
		 * @param string               $content_type   Response Content-Type header.
		 * @param array<string, mixed> $decoded        Decoded JSON body.
		 * @param array<string, mixed> $response       Full HTTP response array.
		 * @param string               $model          Configured model name.
		 * @param string               $endpoint_label Safe endpoint label.
		 * @param int                  $turn_number    Turn number.
		 * @param int                  $message_count  Contents array count.
		 * @param array<int, string>   $role_sequence  Roles sequence sent.
		 * @return WP_Error
		 */
		private function handle_http_error(
			int $status_code,
			string $content_type,
			array $decoded,
			array $response,
			string $model,
			string $endpoint_label,
			int $turn_number,
			int $message_count,
			array $role_sequence
		): WP_Error {
			$api_status  = sanitize_text_field( (string) ( $decoded['error']['status'] ?? '' ) );
			$api_code    = sanitize_text_field( (string) ( $decoded['error']['code'] ?? '' ) );
			$api_msg     = $this->redact_secrets( sanitize_text_field( (string) ( $decoded['error']['message'] ?? '' ) ) );
			$retry_after = sanitize_text_field( (string) wp_remote_retrieve_header( $response, 'retry-after' ) );

			if ( strlen( $api_msg ) > 300 ) {
				$api_msg = substr( $api_msg, 0, 300 ) . '...';
			}

			$debug_context = array(
				'provider'       => 'gemini',
				'endpoint'       => $endpoint_label,
				'model'          => $model,
				'turn_number'    => $turn_number,
				'message_count'  => $message_count,
				'role_sequence'  => $role_sequence,
				'http_status'    => $status_code,
				'content_type'   => $content_type,
				'json_decoded'   => ! empty( $decoded ),
				'top_level_keys' => array_keys( $decoded ),
				'gemini_status'  => $api_status,
				'gemini_code'    => $api_code,
				'gemini_msg'     => $api_msg,
				'parser_status'  => 'http_error',
			);

			if ( '' !== $retry_after ) {
				$debug_context['retry_after'] = $retry_after;
			}

			$this->log_debug( 'Gemini GenerateContent API error response.', $debug_context );

			$msg_lower = strtolower( $api_msg );

			if ( 401 === $status_code || str_contains( $msg_lower, 'api key not valid' ) || str_contains( $msg_lower, 'api_key_invalid' ) ) {
				return new WP_Error(
					'oac_api_invalid_key',
					__( 'Google Gemini authentication failed. Please verify your Gemini API key.', 'omar-ai-chatbot' ),
					array(
						'status'      => 502,
						'http_status' => $status_code,
						'model'       => $model,
						'oac_debug'   => $debug_context,
					)
				);
			}

			if ( 403 === $status_code || 'PERMISSION_DENIED' === $api_status ) {
				return new WP_Error(
					'oac_api_access_denied',
					__( 'Access to Google Gemini was denied. Please check your API key permissions or billing status.', 'omar-ai-chatbot' ),
					array(
						'status'      => 502,
						'http_status' => $status_code,
						'model'       => $model,
						'oac_debug'   => $debug_context,
					)
				);
			}

			if ( 404 === $status_code || 'NOT_FOUND' === $api_status ) {
				return new WP_Error(
					'oac_api_model_not_found',
					__( 'The configured Google Gemini model or endpoint is unavailable.', 'omar-ai-chatbot' ),
					array(
						'status'      => 502,
						'http_status' => $status_code,
						'model'       => $model,
						'oac_debug'   => $debug_context,
					)
				);
			}

			if ( 429 === $status_code || 'RESOURCE_EXHAUSTED' === $api_status ) {
				if ( $this->is_quota_or_billing_error( $decoded ) ) {
					return new WP_Error(
						'oac_api_quota_exceeded',
						__( 'The AI assistant is temporarily unavailable due to a Google Gemini quota or billing limit.', 'omar-ai-chatbot' ),
						array(
							'status'      => 503,
							'http_status' => $status_code,
							'model'       => $model,
							'oac_debug'   => $debug_context,
						)
					);
				}

				return new WP_Error(
					'oac_api_rate_limit',
					__( 'The AI service is currently busy. Please wait a moment and try again.', 'omar-ai-chatbot' ),
					array(
						'status'      => 429,
						'http_status' => $status_code,
						'model'       => $model,
						'oac_debug'   => $debug_context,
					)
				);
			}

			if ( str_contains( $msg_lower, 'token' ) && ( str_contains( $msg_lower, 'limit' ) || str_contains( $msg_lower, 'exceed' ) ) ) {
				return new WP_Error(
					'oac_api_token_limit',
					__( 'The conversation exceeded the token limit. Please start a shorter message or refresh the chat.', 'omar-ai-chatbot' ),
					array(
						'status'      => 400,
						'http_status' => $status_code,
						'model'       => $model,
						'oac_debug'   => $debug_context,
					)
				);
			}

			if ( $status_code >= 400 && $status_code < 500 ) {
				return new WP_Error(
					'oac_api_bad_request',
					__( 'The Google Gemini request could not be processed. Please check the model and settings.', 'omar-ai-chatbot' ),
					array(
						'status'      => 502,
						'http_status' => $status_code,
						'model'       => $model,
						'oac_debug'   => $debug_context,
					)
				);
			}

			if ( $status_code >= 500 ) {
				return new WP_Error(
					'oac_api_upstream_error',
					__( 'Google Gemini is experiencing temporary server issues. Please try again later.', 'omar-ai-chatbot' ),
					array(
						'status'      => 502,
						'http_status' => $status_code,
						'model'       => $model,
						'oac_debug'   => $debug_context,
					)
				);
			}

			return new WP_Error(
				'oac_api_http_error',
				__( 'An unexpected error occurred while communicating with Google Gemini.', 'omar-ai-chatbot' ),
				array(
					'status'      => 502,
					'http_status' => $status_code,
					'model'       => $model,
					'oac_debug'   => $debug_context,
				)
			);
		}

		/**
		 * Redact any Google API key patterns from diagnostic strings.
		 *
		 * @param string $text Input text.
		 * @return string
		 */
		private function redact_secrets( string $text ): string {
			$redacted = preg_replace( '/AIza[0-9A-Za-z\-_]{20,}/', '[REDACTED_KEY]', $text );

			return (string) $redacted;
		}

		/**
		 * Log diagnostic information when WP_DEBUG or Safe Debug Mode is enabled.
		 *
		 * Never logs API keys, authorization headers, system prompts, or user messages.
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
