<?php
/**
 * Provider Manager for routing requests to the active AI provider.
 *
 * @package Omar_AI_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'OAC_Provider_Manager' ) ) {

	/**
	 * Manages registered AI providers and delegates requests to the active provider.
	 */
	class OAC_Provider_Manager {

		/**
		 * Settings manager instance.
		 *
		 * @var OAC_Settings
		 */
		private OAC_Settings $settings;

		/**
		 * Registered providers keyed by slug.
		 *
		 * @var array<string, OAC_Provider_Interface>
		 */
		private array $providers = array();

		/**
		 * Constructor.
		 *
		 * @param OAC_Settings $settings Settings manager instance.
		 */
		public function __construct( OAC_Settings $settings ) {
			$this->settings = $settings;

			$this->register_provider( new OAC_OpenAI_Provider( $settings ) );
			$this->register_provider( new OAC_Gemini_Provider( $settings ) );
		}

		/**
		 * Register an AI provider instance.
		 *
		 * @param OAC_Provider_Interface $provider Provider instance.
		 * @return void
		 */
		public function register_provider( OAC_Provider_Interface $provider ): void {
			$this->providers[ $provider->get_slug() ] = $provider;
		}

		/**
		 * Retrieve all registered providers.
		 *
		 * @return array<string, OAC_Provider_Interface>
		 */
		public function get_all_providers(): array {
			return $this->providers;
		}

		/**
		 * Retrieve a specific provider by slug.
		 *
		 * @param string $slug Provider slug.
		 * @return OAC_Provider_Interface|null
		 */
		public function get_provider( string $slug ): ?OAC_Provider_Interface {
			return $this->providers[ $slug ] ?? null;
		}

		/**
		 * Retrieve the currently active provider from settings.
		 *
		 * @return OAC_Provider_Interface
		 */
		public function get_active_provider(): OAC_Provider_Interface {
			$slug = (string) $this->settings->get( 'provider', 'openai' );

			if ( isset( $this->providers[ $slug ] ) ) {
				return $this->providers[ $slug ];
			}

			return $this->providers['openai'];
		}

		/**
		 * Send a chat message through the active provider.
		 *
		 * @param string                            $user_message         Sanitized latest user message.
		 * @param string                            $system_context       Trusted server-side system context.
		 * @param array<int, array<string, string>> $conversation_history Validated prior turns.
		 * @return array{success: bool, message: string, provider: string, usage: array{input_tokens: int, output_tokens: int, total_tokens: int}}|WP_Error
		 */
		public function send_message( string $user_message, string $system_context, array $conversation_history = array() ): array|WP_Error {
			return $this->get_active_provider()->send_message( $user_message, $system_context, $conversation_history );
		}

		/**
		 * Test connection for a specific provider slug.
		 *
		 * @param string $provider_slug Provider slug.
		 * @return array{success: bool, provider: string, model: string, http_status: int, message: string, reply: string}|WP_Error
		 */
		public function test_connection( string $provider_slug ): array|WP_Error {
			$provider = $this->get_provider( $provider_slug );

			if ( null === $provider ) {
				return new WP_Error(
					'oac_unknown_provider',
					__( 'Unknown AI provider.', 'omar-ai-chatbot' )
				);
			}

			return $provider->test_connection();
		}
	}
}
