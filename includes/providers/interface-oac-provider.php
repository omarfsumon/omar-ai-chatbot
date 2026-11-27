<?php
/**
 * AI Provider interface for Omar AI Chatbot.
 *
 * @package Omar_AI_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! interface_exists( 'OAC_Provider_Interface' ) ) {

	/**
	 * Contract implemented by all AI service providers.
	 */
	interface OAC_Provider_Interface {

		/**
		 * Return the unique provider slug (e.g. 'openai', 'gemini').
		 *
		 * @return string
		 */
		public function get_slug(): string;

		/**
		 * Return the human-readable provider name.
		 *
		 * @return string
		 */
		public function get_name(): string;

		/**
		 * Return supported model IDs mapped to display labels.
		 *
		 * @return array<string, string>
		 */
		public function get_supported_models(): array;

		/**
		 * Return the default model ID for this provider.
		 *
		 * @return string
		 */
		public function get_default_model(): string;

		/**
		 * Check whether this provider has a non-empty API key configured.
		 *
		 * @return bool
		 */
		public function is_configured(): bool;

		/**
		 * Send a chat message with server-side system context and conversation history.
		 *
		 * @param string                            $user_message         Sanitized latest user message.
		 * @param string                            $system_context       Trusted server-side system context.
		 * @param array<int, array<string, string>> $conversation_history Validated prior user/assistant turns.
		 * @return array{success: bool, message: string, provider: string, usage: array{input_tokens: int, output_tokens: int, total_tokens: int}}|WP_Error
		 */
		public function send_message( string $user_message, string $system_context, array $conversation_history = array() ): array|WP_Error;

		/**
		 * Verify API connectivity and credentials with a minimal request.
		 *
		 * @return array{success: bool, provider: string, model: string, http_status: int, message: string, reply: string}|WP_Error
		 */
		public function test_connection(): array|WP_Error;
	}
}
