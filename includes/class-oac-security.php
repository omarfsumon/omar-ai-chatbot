<?php
/**
 * Security, validation, sanitization, rate limiting, and capability helpers.
 *
 * @package Omar_AI_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'OAC_Security' ) ) {

	/**
	 * Centralizes capability checks, nonce verification, rate limiting, masking, and input sanitization.
	 */
	class OAC_Security {

		/**
		 * Maximum allowed user message length in characters.
		 */
		public const MAX_MESSAGE_LENGTH = 2000;

		/**
		 * Maximum allowed conversation history entries.
		 */
		public const MAX_HISTORY_ITEMS = 12;

		/**
		 * Maximum allowed characters across all history entries combined.
		 */
		public const MAX_HISTORY_TOTAL_CHARS = 12000;

		/**
		 * Maximum allowed raw REST request body size in bytes (32 KB).
		 */
		public const MAX_PAYLOAD_BYTES = 32768;

		/**
		 * Rate limit window in seconds.
		 */
		public const RATE_LIMIT_WINDOW = 60;

		/**
		 * Default maximum requests per IP per window.
		 */
		public const RATE_LIMIT_MAX_REQUESTS = 15;

		/**
		 * Check whether the current user can manage plugin settings.
		 *
		 * @return bool
		 */
		public function current_user_can_manage(): bool {
			return current_user_can( 'manage_options' );
		}

		/**
		 * Verify an admin-post or admin form nonce and manage_options capability.
		 *
		 * @param string $action      Nonce action name.
		 * @param string $nonce_field Nonce query/post field name.
		 * @return bool
		 */
		public function verify_admin_action( string $action, string $nonce_field = '_wpnonce' ): bool {
			if ( ! $this->current_user_can_manage() ) {
				return false;
			}

			return false !== check_admin_referer( $action, $nonce_field, false );
		}

		/**
		 * Sanitize a hex color value with a fallback default.
		 *
		 * @param mixed  $value   Raw color value.
		 * @param string $default Fallback hex color.
		 * @return string
		 */
		public function sanitize_hex_color_with_default( mixed $value, string $default ): string {
			if ( ! is_string( $value ) ) {
				return $default;
			}

			$color = sanitize_hex_color( trim( wp_unslash( $value ) ) );

			return is_string( $color ) && '' !== $color ? $color : $default;
		}

		/**
		 * Validate and sanitize an array of post/page IDs for a given post type.
		 *
		 * @param mixed  $value     Raw IDs array.
		 * @param string $post_type Expected post type ('page' or 'post').
		 * @return array<int, int>
		 */
		public function sanitize_post_id_list( mixed $value, string $post_type ): array {
			if ( ! is_array( $value ) ) {
				return array();
			}

			$clean_ids = array();
			foreach ( $value as $raw_id ) {
				$id = absint( $raw_id );
				if ( $id > 0 && get_post_type( $id ) === $post_type ) {
					$clean_ids[] = $id;
				}
			}

			return array_values( array_unique( $clean_ids ) );
		}

		/**
		 * Verify a WordPress REST API nonce.
		 *
		 * @param string $nonce Nonce value to verify.
		 * @return bool
		 */
		public function verify_rest_nonce( string $nonce ): bool {
			if ( '' === $nonce ) {
				return false;
			}

			return (bool) wp_verify_nonce( $nonce, 'wp_rest' );
		}

		/**
		 * Enforce per-IP rate limiting using privacy-conscious hashed transients.
		 *
		 * @return true|WP_Error True if within limits, WP_Error (429) if exceeded.
		 */
		public function check_rate_limit(): true|WP_Error {
			$ip_hash       = $this->get_anonymized_client_key();
			$transient_key = 'oac_rl_' . $ip_hash;
			$window        = (int) apply_filters( 'oac_rate_limit_window', self::RATE_LIMIT_WINDOW );
			$max_requests  = (int) apply_filters( 'oac_rate_limit_max_requests', self::RATE_LIMIT_MAX_REQUESTS );

			$record = get_transient( $transient_key );
			$now    = time();

			if ( ! is_array( $record ) || ! isset( $record['count'], $record['reset_at'] ) || $now >= (int) $record['reset_at'] ) {
				set_transient(
					$transient_key,
					array(
						'count'    => 1,
						'reset_at' => $now + $window,
					),
					$window
				);

				return true;
			}

			$count    = (int) $record['count'];
			$reset_at = (int) $record['reset_at'];

			if ( $count >= $max_requests ) {
				return new WP_Error(
					'oac_rate_limit_exceeded',
					__( 'Too many requests. Please wait a moment before sending another message.', 'omar-ai-chatbot' ),
					array( 'status' => 429 )
				);
			}

			$ttl = max( 1, $reset_at - $now );
			set_transient(
				$transient_key,
				array(
					'count'    => $count + 1,
					'reset_at' => $reset_at,
				),
				$ttl
			);

			return true;
		}

		/**
		 * Generate a privacy-preserving, site-salted hash for the client IP.
		 *
		 * Uses REMOTE_ADDR exclusively to prevent X-Forwarded-For spoofing.
		 *
		 * @return string
		 */
		private function get_anonymized_client_key(): string {
			$raw_ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
			$valid  = filter_var( $raw_ip, FILTER_VALIDATE_IP );
			$ip     = false !== $valid ? $valid : 'unknown';

			return substr( wp_hash( 'oac_ip_' . $ip ), 0, 32 );
		}

		/**
		 * Validate the raw request body size.
		 *
		 * @param string $raw_body Raw HTTP request body.
		 * @return true|WP_Error
		 */
		public function validate_payload_size( string $raw_body ): true|WP_Error {
			if ( strlen( $raw_body ) > self::MAX_PAYLOAD_BYTES ) {
				return new WP_Error(
					'oac_payload_too_large',
					__( 'Request payload exceeds the maximum allowed size.', 'omar-ai-chatbot' ),
					array( 'status' => 413 )
				);
			}

			return true;
		}

		/**
		 * Validate and sanitize a user chat message.
		 *
		 * @param mixed $raw_message Raw message input.
		 * @return string|WP_Error
		 */
		public function validate_and_sanitize_message( mixed $raw_message ): string|WP_Error {
			if ( ! is_string( $raw_message ) ) {
				return new WP_Error(
					'oac_invalid_message',
					__( 'Message must be a text string.', 'omar-ai-chatbot' ),
					array( 'status' => 400 )
				);
			}

			$message = trim( sanitize_textarea_field( $raw_message ) );

			if ( '' === $message ) {
				return new WP_Error(
					'oac_empty_message',
					__( 'Please enter a message before sending.', 'omar-ai-chatbot' ),
					array( 'status' => 400 )
				);
			}

			if ( mb_strlen( $message, 'UTF-8' ) > self::MAX_MESSAGE_LENGTH ) {
				return new WP_Error(
					'oac_message_too_long',
					sprintf(
						/* translators: %d: Maximum message length in characters. */
						__( 'Message exceeds the maximum length of %d characters.', 'omar-ai-chatbot' ),
						self::MAX_MESSAGE_LENGTH
					),
					array( 'status' => 400 )
				);
			}

			return $message;
		}

		/**
		 * Validate and sanitize conversation history.
		 *
		 * Only 'user' and 'assistant' roles are permitted.
		 *
		 * @param mixed $raw_history Raw history input.
		 * @return array<int, array<string, string>>|WP_Error
		 */
		public function validate_and_sanitize_history( mixed $raw_history ): array|WP_Error {
			if ( null === $raw_history || '' === $raw_history ) {
				return array();
			}

			if ( ! is_array( $raw_history ) ) {
				return new WP_Error(
					'oac_invalid_history',
					__( 'Conversation history must be an array.', 'omar-ai-chatbot' ),
					array( 'status' => 400 )
				);
			}

			if ( count( $raw_history ) > self::MAX_HISTORY_ITEMS ) {
				return new WP_Error(
					'oac_history_too_long',
					sprintf(
						/* translators: %d: Maximum history item count. */
						__( 'Conversation history cannot exceed %d messages.', 'omar-ai-chatbot' ),
						self::MAX_HISTORY_ITEMS
					),
					array( 'status' => 400 )
				);
			}

			$sanitized   = array();
			$total_chars = 0;

			foreach ( $raw_history as $entry ) {
				if ( ! is_array( $entry ) ) {
					return new WP_Error(
						'oac_invalid_history_entry',
						__( 'Each conversation history entry must be an object.', 'omar-ai-chatbot' ),
						array( 'status' => 400 )
					);
				}

				$role = isset( $entry['role'] ) && is_string( $entry['role'] ) ? $entry['role'] : '';

				if ( ! in_array( $role, array( 'user', 'assistant' ), true ) ) {
					return new WP_Error(
						'oac_invalid_history_role',
						__( 'Invalid conversation role. Only user and assistant roles are allowed.', 'omar-ai-chatbot' ),
						array( 'status' => 400 )
					);
				}

				if ( ! isset( $entry['content'] ) || ! is_string( $entry['content'] ) ) {
					return new WP_Error(
						'oac_invalid_history_content',
						__( 'Conversation history content must be a text string.', 'omar-ai-chatbot' ),
						array( 'status' => 400 )
					);
				}

				$content = trim( sanitize_textarea_field( $entry['content'] ) );

				if ( '' === $content ) {
					continue;
				}

				$length = mb_strlen( $content, 'UTF-8' );
				if ( $length > self::MAX_MESSAGE_LENGTH ) {
					return new WP_Error(
						'oac_history_entry_too_long',
						__( 'A conversation history message exceeds the maximum allowed length.', 'omar-ai-chatbot' ),
						array( 'status' => 400 )
					);
				}

				$total_chars += $length;
				if ( $total_chars > self::MAX_HISTORY_TOTAL_CHARS ) {
					return new WP_Error(
						'oac_history_size_exceeded',
						__( 'Total conversation history size exceeds the allowed limit.', 'omar-ai-chatbot' ),
						array( 'status' => 400 )
					);
				}

				$sanitized[] = array(
					'role'    => $role,
					'content' => $content,
				);
			}

			return $sanitized;
		}

		/**
		 * Mask a sensitive API key for safe display in the admin UI.
		 *
		 * @param string $api_key Raw API key.
		 * @return string Masked representation, or empty string if no key is stored.
		 */
		public function mask_api_key( string $api_key ): string {
			$api_key = trim( $api_key );

			if ( '' === $api_key ) {
				return '';
			}

			$length = strlen( $api_key );

			if ( $length <= 8 ) {
				return str_repeat( '•', $length );
			}

			return substr( $api_key, 0, 3 ) . str_repeat( '•', 8 ) . substr( $api_key, -4 );
		}

		/**
		 * Sanitize an API key string without altering valid key characters.
		 *
		 * @param mixed $value Raw input value.
		 * @return string
		 */
		public function sanitize_api_key( mixed $value ): string {
			if ( ! is_string( $value ) ) {
				return '';
			}

			$sanitized = sanitize_text_field( wp_unslash( $value ) );

			return trim( $sanitized );
		}

		/**
		 * Sanitize and clamp a floating-point number within a range.
		 *
		 * @param mixed $value   Raw input value.
		 * @param float $min     Minimum allowed value.
		 * @param float $max     Maximum allowed value.
		 * @param float $default Default value when input is not numeric.
		 * @return float
		 */
		public function sanitize_float_range( mixed $value, float $min, float $max, float $default ): float {
			if ( ! is_numeric( $value ) ) {
				return $default;
			}

			$float_val = (float) $value;

			if ( $float_val < $min ) {
				return $min;
			}

			if ( $float_val > $max ) {
				return $max;
			}

			return round( $float_val, 2 );
		}

		/**
		 * Sanitize and clamp an integer within a range.
		 *
		 * @param mixed $value   Raw input value.
		 * @param int   $min     Minimum allowed value.
		 * @param int   $max     Maximum allowed value.
		 * @param int   $default Default value when input is not numeric.
		 * @return int
		 */
		public function sanitize_int_range( mixed $value, int $min, int $max, int $default ): int {
			if ( ! is_numeric( $value ) ) {
				return $default;
			}

			$int_val = (int) $value;

			if ( $int_val < $min ) {
				return $min;
			}

			if ( $int_val > $max ) {
				return $max;
			}

			return $int_val;
		}
	}
}
