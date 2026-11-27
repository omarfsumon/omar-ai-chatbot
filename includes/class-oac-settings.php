<?php
/**
 * Plugin settings management via WordPress Settings API.
 *
 * @package Omar_AI_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'OAC_Settings' ) ) {

	/**
	 * Manages plugin options, defaults, Settings API registration, and sanitization.
	 */
	class OAC_Settings {

		/**
		 * WordPress option name for plugin settings.
		 */
		public const OPTION_NAME = 'oac_settings';

		/**
		 * Settings API option group name.
		 */
		public const SETTINGS_GROUP = 'oac_settings_group';

		/**
		 * Settings page slug under Settings menu.
		 */
		public const PAGE_SLUG = 'omar-ai-chatbot';

		/**
		 * Minimum allowed temperature.
		 */
		public const MIN_TEMPERATURE = 0.0;

		/**
		 * Maximum allowed temperature.
		 */
		public const MAX_TEMPERATURE = 2.0;

		/**
		 * Minimum allowed response tokens.
		 */
		public const MIN_TOKENS = 1;

		/**
		 * Maximum allowed response tokens.
		 */
		public const MAX_TOKENS = 16384;

		/**
		 * Security helper instance.
		 *
		 * @var OAC_Security
		 */
		private OAC_Security $security;

		/**
		 * Per-request in-memory cache of merged settings.
		 *
		 * @var array<string, mixed>|null
		 */
		private ?array $cached_settings = null;

		/**
		 * Constructor.
		 *
		 * @param OAC_Security $security Security helper instance.
		 */
		public function __construct( OAC_Security $security ) {
			$this->security = $security;

			$this->register_hooks();
		}

		/**
		 * Register Settings API hooks.
		 *
		 * @return void
		 */
		private function register_hooks(): void {
			if ( is_admin() ) {
				add_action( 'admin_init', array( $this, 'register_settings' ) );
			}

			add_action( 'update_option_' . self::OPTION_NAME, array( $this, 'clear_runtime_cache' ) );
		}

		/**
		 * Clear the in-memory settings cache when options are updated.
		 *
		 * @return void
		 */
		public function clear_runtime_cache(): void {
			$this->cached_settings = null;
		}

		/**
		 * Install default plugin options if they do not exist yet.
		 *
		 * @return void
		 */
		public static function install_defaults(): void {
			if ( false === get_option( self::OPTION_NAME, false ) ) {
				add_option( self::OPTION_NAME, self::get_defaults() );
			}
		}

		/**
		 * Retrieve the default small-business customer support system prompt.
		 *
		 * @return string
		 */
		public static function get_default_system_prompt(): string {
			return implode(
				"\n",
				array(
					'You are a professional, friendly, and concise customer support representative for this business.',
					'Help visitors by answering their questions clearly using only the provided business information and published FAQs.',
					'Keep responses polite, accurate, and directly focused on customer support for this business.',
					'If a question is outside the scope of this business or you do not have enough information to answer, politely let the customer know and recommend contacting the business directly.',
				)
			);
		}

		/**
		 * Retrieve default appearance settings.
		 *
		 * @return array<string, mixed>
		 */
		public static function get_appearance_defaults(): array {
			return array(
				'chatbot_title'          => '',
				'chatbot_subtitle'       => 'Online',
				'launcher_icon'          => 'chat',
				'launcher_color'         => '#111827',
				'window_bg_color'        => '#ffffff',
				'primary_color'          => '#111827',
				'user_bubble_color'      => '#111827',
				'assistant_bubble_color' => '#f1f5f9',
				'text_color'             => '#0f172a',
				'border_radius'          => 16,
				'window_width'           => 380,
				'window_height'          => 560,
				'launcher_size'          => 56,
				'position'               => 'bottom-right',
				'avatar_id'              => 0,
				'show_branding'          => true,
			);
		}

		/**
		 * Retrieve default plugin settings.
		 *
		 * @return array<string, mixed>
		 */
		public static function get_defaults(): array {
			return array_merge(
				array(
					// Master & Global Display.
					'enabled'              => false,
					'global_enabled'       => false,
					'display_scope'        => 'entire_site',
					'include_pages'        => array(),
					'include_posts'        => array(),
					'exclude_pages'        => array(),
					'exclude_posts'        => array(),
					'hide_on_mobile'       => false,
					'hide_on_desktop'      => false,
					'show_on_woocommerce'  => true,

					// AI & API.
					'provider'             => 'openai',
					'api_key'              => '',
					'model'                => 'gpt-4.1-mini',
					'gemini_api_key'       => '',
					'gemini_model'         => 'gemini-3.5-flash-lite',
					'temperature'          => 0.7,
					'max_tokens'           => 500,

					// Business Information.
					'business_name'        => '',
					'business_description' => '',
					'contact_info'         => '',
					'website_url'          => '',

					// Chatbot Behavior.
					'system_prompt'        => self::get_default_system_prompt(),
					'welcome_message'      => 'Hello! How can I help you today?',
					'input_placeholder'    => 'Type your message...',

					// Advanced.
					'rate_limit_max'       => OAC_Security::RATE_LIMIT_MAX_REQUESTS,
					'rate_limit_window'    => OAC_Security::RATE_LIMIT_WINDOW,
					'debug_logging'        => false,
				),
				self::get_appearance_defaults()
			);
		}

		/**
		 * Retrieve all plugin settings merged with defaults.
		 *
		 * @return array<string, mixed>
		 */
		public function get_all(): array {
			if ( null !== $this->cached_settings ) {
				return $this->cached_settings;
			}

			$saved = get_option( self::OPTION_NAME, array() );
			if ( ! is_array( $saved ) ) {
				$saved = array();
			}

			$this->cached_settings = wp_parse_args( $saved, self::get_defaults() );

			return $this->cached_settings;
		}

		/**
		 * Retrieve a single setting value.
		 *
		 * @param string $key     Setting key.
		 * @param mixed  $default Optional fallback if key does not exist.
		 * @return mixed
		 */
		public function get( string $key, mixed $default = null ): mixed {
			$all = $this->get_all();

			return $all[ $key ] ?? $default;
		}

		/**
		 * Update specific settings keys safely while preserving all other keys (including API key).
		 *
		 * @param array<string, mixed> $updates Key-value pairs to update.
		 * @return bool
		 */
		public function update_partial( array $updates ): bool {
			$current = $this->get_all();
			$merged  = array_merge( $current, $updates );
			$updated = update_option( self::OPTION_NAME, $merged );
			$this->clear_runtime_cache();

			return $updated;
		}

		/**
		 * Validate whether required configuration is present for the active provider before publishing.
		 *
		 * @return true|WP_Error
		 */
		public function is_ready_to_publish(): true|WP_Error {
			$provider = (string) $this->get( 'provider', 'openai' );

			if ( 'gemini' === $provider ) {
				$gemini_key = trim( (string) $this->get( 'gemini_api_key', '' ) );
				if ( '' === $gemini_key ) {
					return new WP_Error(
						'oac_missing_api_key',
						__( 'Cannot publish chatbot: Please configure and save your Google Gemini API key under the AI & API tab first.', 'omar-ai-chatbot' )
					);
				}

				$gemini_model = (string) $this->get( 'gemini_model', '' );
				if ( ! array_key_exists( $gemini_model, $this->get_supported_gemini_models() ) ) {
					return new WP_Error(
						'oac_invalid_model',
						__( 'Cannot publish chatbot: Please select a valid Google Gemini model.', 'omar-ai-chatbot' )
					);
				}

				return true;
			}

			$api_key = trim( (string) $this->get( 'api_key', '' ) );
			if ( '' === $api_key ) {
				return new WP_Error(
					'oac_missing_api_key',
					__( 'Cannot publish chatbot: Please configure and save your OpenAI API key under the AI & API tab first.', 'omar-ai-chatbot' )
				);
			}

			$model = (string) $this->get( 'model', '' );
			if ( ! array_key_exists( $model, $this->get_supported_models() ) ) {
				return new WP_Error(
					'oac_invalid_model',
					__( 'Cannot publish chatbot: Please select a valid OpenAI model.', 'omar-ai-chatbot' )
				);
			}

			return true;
		}

		/**
		 * Retrieve only non-sensitive settings safe for frontend exposure.
		 *
		 * @return array<string, mixed>
		 */
		public function get_public_settings(): array {
			$all       = $this->get_all();
			$avatar_id = (int) $all['avatar_id'];
			$avatar    = $avatar_id > 0 ? wp_get_attachment_image_url( $avatar_id, 'thumbnail' ) : '';

			$title = '' !== trim( (string) $all['chatbot_title'] )
				? (string) $all['chatbot_title']
				: (string) $all['business_name'];

			return array(
				'enabled'                => (bool) $all['enabled'],
				'global_enabled'         => (bool) $all['global_enabled'],
				'business_name'          => (string) $all['business_name'],
				'chatbot_title'          => $title,
				'chatbot_subtitle'       => (string) $all['chatbot_subtitle'],
				'welcome_message'        => (string) $all['welcome_message'],
				'input_placeholder'      => (string) $all['input_placeholder'],
				'launcher_icon'          => (string) $all['launcher_icon'],
				'launcher_color'         => (string) $all['launcher_color'],
				'window_bg_color'        => (string) $all['window_bg_color'],
				'primary_color'          => (string) $all['primary_color'],
				'user_bubble_color'      => (string) $all['user_bubble_color'],
				'assistant_bubble_color' => (string) $all['assistant_bubble_color'],
				'text_color'             => (string) $all['text_color'],
				'border_radius'          => (int) $all['border_radius'],
				'window_width'           => (int) $all['window_width'],
				'window_height'          => (int) $all['window_height'],
				'launcher_size'          => (int) $all['launcher_size'],
				'position'               => (string) $all['position'],
				'avatar_url'             => is_string( $avatar ) ? $avatar : '',
				'show_branding'          => (bool) $all['show_branding'],
				'hide_on_mobile'         => (bool) $all['hide_on_mobile'],
				'hide_on_desktop'        => (bool) $all['hide_on_desktop'],
			);
		}

		/**
		 * Supported AI providers.
		 *
		 * @return array<string, string>
		 */
		public function get_supported_providers(): array {
			return array(
				'openai' => __( 'OpenAI', 'omar-ai-chatbot' ),
				'gemini' => __( 'Google Gemini', 'omar-ai-chatbot' ),
			);
		}

		/**
		 * Supported OpenAI models.
		 *
		 * @return array<string, string>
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
		 * Supported Google Gemini models.
		 *
		 * @return array<string, string>
		 */
		public function get_supported_gemini_models(): array {
			return array(
				'gemini-3.5-flash-lite' => __( 'gemini-3.5-flash-lite (Default)', 'omar-ai-chatbot' ),
				'gemini-3.8-flash'      => 'gemini-3.8-flash',
				'gemini-4-hydrogen'     => 'gemini-4-hydrogen',
				'gemini-4-argon'        => 'gemini-4-argon',
				'gemini-2.5-flash-lite' => 'gemini-2.5-flash-lite (Legacy)',
			);
		}

		/**
		 * Supported display scopes.
		 *
		 * @return array<string, string>
		 */
		public function get_display_scopes(): array {
			return array(
				'entire_site'    => __( 'Entire website', 'omar-ai-chatbot' ),
				'homepage'       => __( 'Homepage only', 'omar-ai-chatbot' ),
				'selected_pages' => __( 'Selected pages only', 'omar-ai-chatbot' ),
				'selected_posts' => __( 'Selected posts only', 'omar-ai-chatbot' ),
			);
		}

		/**
		 * Supported launcher icons.
		 *
		 * @return array<string, string>
		 */
		public function get_launcher_icons(): array {
			return array(
				'chat'     => __( 'Chat Bubble', 'omar-ai-chatbot' ),
				'message'  => __( 'Message Square', 'omar-ai-chatbot' ),
				'sparkles' => __( 'AI Sparkles', 'omar-ai-chatbot' ),
				'help'     => __( 'Help / Support', 'omar-ai-chatbot' ),
			);
		}

		/**
		 * Register settings with the WordPress Settings API.
		 *
		 * @return void
		 */
		public function register_settings(): void {
			register_setting(
				self::SETTINGS_GROUP,
				self::OPTION_NAME,
				array(
					'type'              => 'array',
					'sanitize_callback' => array( $this, 'sanitize_settings' ),
					'default'           => self::get_defaults(),
				)
			);
		}

		/**
		 * Sanitize and validate all submitted settings.
		 *
		 * @param mixed $input Raw submitted settings array.
		 * @return array<string, mixed>
		 */
		public function sanitize_settings( mixed $input ): array {
			$existing = $this->get_all();

			if ( ! $this->security->current_user_can_manage() ) {
				add_settings_error(
					self::OPTION_NAME,
					'oac_unauthorized',
					__( 'You do not have permission to modify these settings.', 'omar-ai-chatbot' )
				);

				return $existing;
			}

			if ( ! is_array( $input ) ) {
				return $existing;
			}

			$defaults  = self::get_defaults();
			$sanitized = array();

			// Master & Global Display.
			$sanitized['enabled']        = ! empty( $input['enabled'] );
			$sanitized['global_enabled'] = ! empty( $input['global_enabled'] );

			// AI & API provider selection (must happen before checking active provider key).
			$provider = isset( $input['provider'] ) ? sanitize_key( (string) $input['provider'] ) : (string) $defaults['provider'];
			if ( ! array_key_exists( $provider, $this->get_supported_providers() ) ) {
				$provider = (string) $defaults['provider'];
				add_settings_error(
					self::OPTION_NAME,
					'oac_invalid_provider',
					__( 'Invalid AI provider selected. Reverted to OpenAI.', 'omar-ai-chatbot' )
				);
			}
			$sanitized['provider'] = $provider;

			// Preserve OpenAI API key when left blank unless explicitly cleared.
			$clear_key = ! empty( $input['clear_api_key'] );
			$raw_key   = isset( $input['api_key'] ) ? $this->security->sanitize_api_key( $input['api_key'] ) : '';
			if ( $clear_key ) {
				$sanitized['api_key'] = '';
			} elseif ( '' !== $raw_key ) {
				$sanitized['api_key'] = $raw_key;
			} else {
				$sanitized['api_key'] = (string) $existing['api_key'];
			}

			// Preserve Gemini API key independently when left blank unless explicitly cleared.
			$clear_gemini_key = ! empty( $input['clear_gemini_api_key'] );
			$raw_gemini_key   = isset( $input['gemini_api_key'] ) ? $this->security->sanitize_api_key( $input['gemini_api_key'] ) : '';
			if ( $clear_gemini_key ) {
				$sanitized['gemini_api_key'] = '';
			} elseif ( '' !== $raw_gemini_key ) {
				$sanitized['gemini_api_key'] = $raw_gemini_key;
			} else {
				$sanitized['gemini_api_key'] = (string) ( $existing['gemini_api_key'] ?? '' );
			}

			// Verify active provider has an API key if enabling chatbot.
			$active_key = 'gemini' === $provider ? $sanitized['gemini_api_key'] : $sanitized['api_key'];
			if ( $sanitized['enabled'] && '' === trim( (string) $active_key ) ) {
				$sanitized['enabled']        = false;
				$sanitized['global_enabled'] = false;
				add_settings_error(
					self::OPTION_NAME,
					'oac_missing_api_key_enable',
					__( 'Chatbot cannot be enabled without a valid API key for the active provider. Settings were saved with chatbot disabled.', 'omar-ai-chatbot' )
				);
			}

			// Display Rules.
			$scope = isset( $input['display_scope'] ) ? sanitize_key( (string) $input['display_scope'] ) : (string) $defaults['display_scope'];
			if ( ! array_key_exists( $scope, $this->get_display_scopes() ) ) {
				$scope = (string) $defaults['display_scope'];
			}
			$sanitized['display_scope']       = $scope;
			$sanitized['include_pages']       = $this->security->sanitize_post_id_list( $input['include_pages'] ?? array(), 'page' );
			$sanitized['include_posts']       = $this->security->sanitize_post_id_list( $input['include_posts'] ?? array(), 'post' );
			$sanitized['exclude_pages']       = $this->security->sanitize_post_id_list( $input['exclude_pages'] ?? array(), 'page' );
			$sanitized['exclude_posts']       = $this->security->sanitize_post_id_list( $input['exclude_posts'] ?? array(), 'post' );
			$sanitized['hide_on_mobile']      = ! empty( $input['hide_on_mobile'] );
			$sanitized['hide_on_desktop']     = ! empty( $input['hide_on_desktop'] );
			$sanitized['show_on_woocommerce'] = ! empty( $input['show_on_woocommerce'] );

			// Models.
			$model = isset( $input['model'] ) ? sanitize_text_field( wp_unslash( (string) $input['model'] ) ) : (string) $defaults['model'];
			if ( ! array_key_exists( $model, $this->get_supported_models() ) ) {
				$model = (string) $defaults['model'];
				add_settings_error(
					self::OPTION_NAME,
					'oac_invalid_model',
					__( 'Invalid OpenAI model selected. Reverted to default model.', 'omar-ai-chatbot' )
				);
			}
			$sanitized['model'] = $model;

			$gemini_model = isset( $input['gemini_model'] ) ? sanitize_text_field( wp_unslash( (string) $input['gemini_model'] ) ) : (string) $defaults['gemini_model'];
			if ( ! array_key_exists( $gemini_model, $this->get_supported_gemini_models() ) ) {
				$gemini_model = (string) $defaults['gemini_model'];
				add_settings_error(
					self::OPTION_NAME,
					'oac_invalid_gemini_model',
					__( 'Invalid Google Gemini model selected. Reverted to default model.', 'omar-ai-chatbot' )
				);
			}
			$sanitized['gemini_model'] = $gemini_model;

			$raw_temp = $input['temperature'] ?? $defaults['temperature'];
			if ( ! is_numeric( $raw_temp ) || (float) $raw_temp < self::MIN_TEMPERATURE || (float) $raw_temp > self::MAX_TEMPERATURE ) {
				add_settings_error(
					self::OPTION_NAME,
					'oac_invalid_temperature',
					__( 'Temperature must be between 0.0 and 2.0. Value was adjusted to the valid range.', 'omar-ai-chatbot' )
				);
			}
			$sanitized['temperature'] = $this->security->sanitize_float_range(
				$raw_temp,
				self::MIN_TEMPERATURE,
				self::MAX_TEMPERATURE,
				(float) $defaults['temperature']
			);

			$raw_tokens = $input['max_tokens'] ?? $defaults['max_tokens'];
			if ( ! is_numeric( $raw_tokens ) || (int) $raw_tokens < self::MIN_TOKENS || (int) $raw_tokens > self::MAX_TOKENS ) {
				add_settings_error(
					self::OPTION_NAME,
					'oac_invalid_max_tokens',
					__( 'Maximum response tokens must be between 1 and 16384. Value was adjusted to the valid range.', 'omar-ai-chatbot' )
				);
			}
			$sanitized['max_tokens'] = $this->security->sanitize_int_range(
				$raw_tokens,
				self::MIN_TOKENS,
				self::MAX_TOKENS,
				(int) $defaults['max_tokens']
			);

			// Business Information.
			$sanitized['business_name']        = isset( $input['business_name'] ) ? sanitize_text_field( wp_unslash( (string) $input['business_name'] ) ) : '';
			$sanitized['business_description'] = isset( $input['business_description'] ) ? sanitize_textarea_field( wp_unslash( (string) $input['business_description'] ) ) : '';
			$sanitized['contact_info']         = isset( $input['contact_info'] ) ? sanitize_textarea_field( wp_unslash( (string) $input['contact_info'] ) ) : '';

			$raw_url = isset( $input['website_url'] ) ? trim( (string) wp_unslash( $input['website_url'] ) ) : '';
			if ( '' === $raw_url ) {
				$sanitized['website_url'] = '';
			} else {
				$clean_url = esc_url_raw( $raw_url, array( 'http', 'https' ) );
				if ( '' === $clean_url || ! wp_http_validate_url( $clean_url ) ) {
					$sanitized['website_url'] = (string) $existing['website_url'];
					add_settings_error(
						self::OPTION_NAME,
						'oac_invalid_website_url',
						__( 'Website URL must be a valid http or https URL.', 'omar-ai-chatbot' )
					);
				} else {
					$sanitized['website_url'] = $clean_url;
				}
			}

			// Chatbot Behavior.
			$sanitized['system_prompt']     = isset( $input['system_prompt'] ) ? sanitize_textarea_field( wp_unslash( (string) $input['system_prompt'] ) ) : (string) $defaults['system_prompt'];
			$sanitized['welcome_message']   = isset( $input['welcome_message'] ) ? sanitize_text_field( wp_unslash( (string) $input['welcome_message'] ) ) : (string) $defaults['welcome_message'];
			$sanitized['input_placeholder'] = isset( $input['input_placeholder'] ) ? sanitize_text_field( wp_unslash( (string) $input['input_placeholder'] ) ) : (string) $defaults['input_placeholder'];

			// Appearance.
			$appearance_defaults                 = self::get_appearance_defaults();
			$sanitized['chatbot_title']          = isset( $input['chatbot_title'] ) ? sanitize_text_field( wp_unslash( (string) $input['chatbot_title'] ) ) : '';
			$sanitized['chatbot_subtitle']       = isset( $input['chatbot_subtitle'] ) ? sanitize_text_field( wp_unslash( (string) $input['chatbot_subtitle'] ) ) : (string) $appearance_defaults['chatbot_subtitle'];

			$icon = isset( $input['launcher_icon'] ) ? sanitize_key( (string) $input['launcher_icon'] ) : (string) $appearance_defaults['launcher_icon'];
			$sanitized['launcher_icon']          = array_key_exists( $icon, $this->get_launcher_icons() ) ? $icon : (string) $appearance_defaults['launcher_icon'];
			$sanitized['launcher_color']         = $this->security->sanitize_hex_color_with_default( $input['launcher_color'] ?? '', (string) $appearance_defaults['launcher_color'] );
			$sanitized['window_bg_color']        = $this->security->sanitize_hex_color_with_default( $input['window_bg_color'] ?? '', (string) $appearance_defaults['window_bg_color'] );
			$sanitized['primary_color']          = $this->security->sanitize_hex_color_with_default( $input['primary_color'] ?? '', (string) $appearance_defaults['primary_color'] );
			$sanitized['user_bubble_color']      = $this->security->sanitize_hex_color_with_default( $input['user_bubble_color'] ?? '', (string) $appearance_defaults['user_bubble_color'] );
			$sanitized['assistant_bubble_color'] = $this->security->sanitize_hex_color_with_default( $input['assistant_bubble_color'] ?? '', (string) $appearance_defaults['assistant_bubble_color'] );
			$sanitized['text_color']             = $this->security->sanitize_hex_color_with_default( $input['text_color'] ?? '', (string) $appearance_defaults['text_color'] );
			$sanitized['border_radius']          = $this->security->sanitize_int_range( $input['border_radius'] ?? $appearance_defaults['border_radius'], 0, 32, (int) $appearance_defaults['border_radius'] );
			$sanitized['window_width']           = $this->security->sanitize_int_range( $input['window_width'] ?? $appearance_defaults['window_width'], 300, 520, (int) $appearance_defaults['window_width'] );
			$sanitized['window_height']          = $this->security->sanitize_int_range( $input['window_height'] ?? $appearance_defaults['window_height'], 400, 760, (int) $appearance_defaults['window_height'] );
			$sanitized['launcher_size']          = $this->security->sanitize_int_range( $input['launcher_size'] ?? $appearance_defaults['launcher_size'], 44, 80, (int) $appearance_defaults['launcher_size'] );

			$position = isset( $input['position'] ) ? sanitize_key( (string) $input['position'] ) : 'bottom-right';
			$sanitized['position']      = in_array( $position, array( 'bottom-right', 'bottom-left' ), true ) ? $position : 'bottom-right';

			$avatar_id = isset( $input['avatar_id'] ) ? absint( $input['avatar_id'] ) : 0;
			if ( $avatar_id > 0 && 'attachment' !== get_post_type( $avatar_id ) ) {
				$avatar_id = 0;
			}
			$sanitized['avatar_id']     = $avatar_id;
			$sanitized['show_branding'] = ! empty( $input['show_branding'] );

			// Advanced.
			$sanitized['rate_limit_max']    = $this->security->sanitize_int_range( $input['rate_limit_max'] ?? $defaults['rate_limit_max'], 1, 120, (int) $defaults['rate_limit_max'] );
			$sanitized['rate_limit_window'] = $this->security->sanitize_int_range( $input['rate_limit_window'] ?? $defaults['rate_limit_window'], 10, 3600, (int) $defaults['rate_limit_window'] );
			$sanitized['debug_logging']     = ! empty( $input['debug_logging'] );

			$this->clear_runtime_cache();

			return $sanitized;
		}
	}
}
