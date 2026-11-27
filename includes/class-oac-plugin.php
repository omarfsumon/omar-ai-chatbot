<?php
/**
 * Core plugin orchestrator.
 *
 * @package Omar_AI_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'OAC_Plugin' ) ) {

	/**
	 * Main plugin class responsible for wiring modules and lifecycle hooks.
	 */
	final class OAC_Plugin {

		/**
		 * Singleton instance.
		 *
		 * @var self|null
		 */
		private static ?self $instance = null;

		/**
		 * Security helper instance.
		 *
		 * @var OAC_Security
		 */
		private OAC_Security $security;

		/**
		 * Settings manager instance.
		 *
		 * @var OAC_Settings
		 */
		private OAC_Settings $settings;

		/**
		 * Provider manager instance.
		 *
		 * @var OAC_Provider_Manager
		 */
		private OAC_Provider_Manager $provider_manager;

		/**
		 * FAQ knowledge base manager instance.
		 *
		 * @var OAC_FAQ
		 */
		private OAC_FAQ $faq;

		/**
		 * Admin handler instance.
		 *
		 * @var OAC_Admin
		 */
		private OAC_Admin $admin;

		/**
		 * REST API handler instance.
		 *
		 * @var OAC_API
		 */
		private OAC_API $api;

		/**
		 * Public chat handler instance.
		 *
		 * @var OAC_Chat
		 */
		private OAC_Chat $chat;

		/**
		 * Retrieve the singleton instance of the plugin.
		 *
		 * @return self
		 */
		public static function get_instance(): self {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}

			return self::$instance;
		}

		/**
		 * Constructor. Initializes all plugin components and registers hooks.
		 */
		private function __construct() {
			$this->security         = new OAC_Security();
			$this->settings         = new OAC_Settings( $this->security );
			$this->provider_manager = new OAC_Provider_Manager( $this->settings );
			$this->faq              = new OAC_FAQ();
			$this->admin            = new OAC_Admin( $this->settings, $this->security, $this->faq, $this->provider_manager );
			$this->api              = new OAC_API( $this->settings, $this->security, $this->faq, $this->provider_manager );
			$this->chat             = new OAC_Chat( $this->settings, $this->security );

			$this->register_hooks();
		}

		/**
		 * Register core WordPress hooks.
		 *
		 * @return void
		 */
		private function register_hooks(): void {
			add_action( 'init', array( $this, 'load_textdomain' ) );
		}

		/**
		 * Load plugin translation files.
		 *
		 * @return void
		 */
		public function load_textdomain(): void {
			load_plugin_textdomain(
				'omar-ai-chatbot',
				false,
				dirname( OAC_PLUGIN_BASENAME ) . '/languages'
			);
		}

		/**
		 * Run on plugin activation.
		 *
		 * @return void
		 */
		public static function activate(): void {
			if ( version_compare( PHP_VERSION, OAC_MIN_PHP_VERSION, '<' ) ) {
				if ( ! function_exists( 'deactivate_plugins' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				deactivate_plugins( OAC_PLUGIN_BASENAME );
				wp_die(
					sprintf(
						/* translators: %s: Minimum required PHP version. */
						esc_html__( 'Omar AI Chatbot requires PHP %s or higher.', 'omar-ai-chatbot' ),
						esc_html( OAC_MIN_PHP_VERSION )
					),
					esc_html__( 'Plugin Activation Error', 'omar-ai-chatbot' ),
					array( 'back_link' => true )
				);
			}

			if ( version_compare( get_bloginfo( 'version' ), OAC_MIN_WP_VERSION, '<' ) ) {
				if ( ! function_exists( 'deactivate_plugins' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				deactivate_plugins( OAC_PLUGIN_BASENAME );
				wp_die(
					sprintf(
						/* translators: %s: Minimum required WordPress version. */
						esc_html__( 'Omar AI Chatbot requires WordPress %s or higher.', 'omar-ai-chatbot' ),
						esc_html( OAC_MIN_WP_VERSION )
					),
					esc_html__( 'Plugin Activation Error', 'omar-ai-chatbot' ),
					array( 'back_link' => true )
				);
			}

			OAC_Settings::install_defaults();
		}

		/**
		 * Run on plugin deactivation.
		 *
		 * @return void
		 */
		public static function deactivate(): void {
			// Reserved for cleanup tasks that should run on deactivation.
		}
	}
}
