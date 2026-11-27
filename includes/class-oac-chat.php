<?php
/**
 * Public-facing chatbot display, global rendering, display rules, and shortcode handling.
 *
 * @package Omar_AI_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'OAC_Chat' ) ) {

	/**
	 * Handles global chatbot display, display rules, shortcode rendering, and conditional asset loading.
	 */
	class OAC_Chat {

		/**
		 * Shortcode tag name.
		 */
		public const SHORTCODE_TAG = 'omar_ai_chatbot';

		/**
		 * Supported floating widget positions.
		 */
		private const ALLOWED_POSITIONS = array( 'bottom-right', 'bottom-left' );

		/**
		 * Settings manager instance.
		 *
		 * @var OAC_Settings
		 */
		private OAC_Settings $settings;

		/**
		 * Security helper instance.
		 *
		 * @var OAC_Security
		 */
		private OAC_Security $security;

		/**
		 * Counter for rendered chatbot instances on the current page.
		 *
		 * @var int
		 */
		private int $instance_count = 0;

		/**
		 * Whether a shortcode instance has already been rendered on this page.
		 *
		 * @var bool
		 */
		private bool $shortcode_rendered = false;

		/**
		 * Whether frontend assets and shared config have already been enqueued.
		 *
		 * @var bool
		 */
		private bool $assets_enqueued = false;

		/**
		 * Constructor.
		 *
		 * @param OAC_Settings $settings Settings manager instance.
		 * @param OAC_Security $security Security helper instance.
		 */
		public function __construct( OAC_Settings $settings, OAC_Security $security ) {
			$this->settings = $settings;
			$this->security = $security;

			$this->register_hooks();
		}

		/**
		 * Register frontend hooks and shortcode.
		 *
		 * @return void
		 */
		private function register_hooks(): void {
			add_action( 'init', array( $this, 'register_shortcode' ) );
			add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
			add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue_global_assets' ), 20 );
			add_action( 'wp_footer', array( $this, 'render_global_chatbot' ), 50 );
		}

		/**
		 * Register the chatbot shortcode.
		 *
		 * @return void
		 */
		public function register_shortcode(): void {
			add_shortcode( self::SHORTCODE_TAG, array( $this, 'render_shortcode' ) );
		}

		/**
		 * Register frontend CSS and vanilla JS without enqueueing globally.
		 *
		 * @return void
		 */
		public function register_assets(): void {
			wp_register_style(
				'oac-chatbot',
				OAC_PLUGIN_URL . 'public/css/chatbot.css',
				array(),
				OAC_VERSION
			);

			wp_register_script(
				'oac-chatbot',
				OAC_PLUGIN_URL . 'public/js/chatbot.js',
				array(),
				OAC_VERSION,
				true
			);
		}

		/**
		 * Enqueue frontend assets in <head> when global display rules match the current request.
		 *
		 * @return void
		 */
		public function maybe_enqueue_global_assets(): void {
			if ( $this->should_display_globally() ) {
				$this->enqueue_frontend_assets();
			}
		}

		/**
		 * Automatically render the floating chatbot in wp_footer when enabled and rules match.
		 *
		 * Skips rendering if a shortcode already rendered on this page to prevent duplicates.
		 *
		 * @return void
		 */
		public function render_global_chatbot(): void {
			if ( $this->shortcode_rendered ) {
				return;
			}

			if ( ! $this->should_display_globally() ) {
				return;
			}

			$this->enqueue_frontend_assets();

			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output is escaped inside build_chatbot_markup().
			echo $this->build_chatbot_markup();
		}

		/**
		 * Determine whether the global floating chatbot should appear on the current frontend page.
		 *
		 * @return bool
		 */
		public function should_display_globally(): bool {
			if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
				return false;
			}

			$settings = $this->settings->get_all();

			if ( empty( $settings['enabled'] ) || empty( $settings['global_enabled'] ) ) {
				return false;
			}

			$current_id = get_queried_object_id();

			// Exclusions take precedence over inclusion rules.
			if ( is_page() && $current_id > 0 ) {
				$excluded_pages = array_map( 'intval', (array) ( $settings['exclude_pages'] ?? array() ) );
				if ( in_array( $current_id, $excluded_pages, true ) ) {
					return false;
				}
			}

			if ( is_single() && 'post' === get_post_type( $current_id ) && $current_id > 0 ) {
				$excluded_posts = array_map( 'intval', (array) ( $settings['exclude_posts'] ?? array() ) );
				if ( in_array( $current_id, $excluded_posts, true ) ) {
					return false;
				}
			}

			// WooCommerce page rule when WooCommerce is active.
			if ( $this->is_woocommerce_page() && empty( $settings['show_on_woocommerce'] ) ) {
				return false;
			}

			$scope = (string) ( $settings['display_scope'] ?? 'entire_site' );

			switch ( $scope ) {
				case 'homepage':
					return is_front_page() || is_home();

				case 'selected_pages':
					if ( ! is_page() || $current_id <= 0 ) {
						return false;
					}
					$include_pages = array_map( 'intval', (array) ( $settings['include_pages'] ?? array() ) );

					return in_array( $current_id, $include_pages, true );

				case 'selected_posts':
					if ( ! is_single() || 'post' !== get_post_type( $current_id ) || $current_id <= 0 ) {
						return false;
					}
					$include_posts = array_map( 'intval', (array) ( $settings['include_posts'] ?? array() ) );

					return in_array( $current_id, $include_posts, true );

				case 'entire_site':
				default:
					return true;
			}
		}

		/**
		 * Check whether the current request is a WooCommerce page.
		 *
		 * @return bool
		 */
		private function is_woocommerce_page(): bool {
			if ( ! class_exists( 'WooCommerce' ) ) {
				return false;
			}

			if ( function_exists( 'is_woocommerce' ) && is_woocommerce() ) {
				return true;
			}

			if ( function_exists( 'is_cart' ) && is_cart() ) {
				return true;
			}

			if ( function_exists( 'is_checkout' ) && is_checkout() ) {
				return true;
			}

			if ( function_exists( 'is_account_page' ) && is_account_page() ) {
				return true;
			}

			return false;
		}

		/**
		 * Render the chatbot shortcode output and enqueue assets conditionally.
		 *
		 * Supports multiple instances per page without duplicate IDs or JS conflicts.
		 *
		 * @param array<string, mixed>|string $atts Shortcode attributes.
		 * @return string
		 */
		public function render_shortcode( array|string $atts = array() ): string {
			if ( ! (bool) $this->settings->get( 'enabled', false ) ) {
				return '';
			}

			$this->shortcode_rendered = true;
			$this->enqueue_frontend_assets();

			$parsed_atts = shortcode_atts(
				array(
					'position'        => '',
					'welcome_message' => '',
				),
				is_array( $atts ) ? $atts : array(),
				self::SHORTCODE_TAG
			);

			return $this->build_chatbot_markup(
				(string) $parsed_atts['position'],
				(string) $parsed_atts['welcome_message']
			);
		}

		/**
		 * Build the HTML markup for a chatbot instance using public settings and optional overrides.
		 *
		 * @param string $position_override Optional position override.
		 * @param string $welcome_override  Optional welcome message override.
		 * @return string
		 */
		private function build_chatbot_markup( string $position_override = '', string $welcome_override = '' ): string {
			$public = $this->settings->get_public_settings();

			$position = sanitize_key( $position_override );
			if ( ! in_array( $position, self::ALLOWED_POSITIONS, true ) ) {
				$position = (string) $public['position'];
			}
			if ( ! in_array( $position, self::ALLOWED_POSITIONS, true ) ) {
				$position = 'bottom-right';
			}

			$title = '' !== trim( (string) $public['chatbot_title'] )
				? (string) $public['chatbot_title']
				: __( 'AI Support', 'omar-ai-chatbot' );

			$subtitle = '' !== trim( (string) $public['chatbot_subtitle'] )
				? (string) $public['chatbot_subtitle']
				: __( 'Online', 'omar-ai-chatbot' );

			$custom_welcome  = trim( sanitize_text_field( $welcome_override ) );
			$welcome_message = '' !== $custom_welcome
				? $custom_welcome
				: (string) $public['welcome_message'];

			$placeholder = '' !== trim( (string) $public['input_placeholder'] )
				? (string) $public['input_placeholder']
				: __( 'Type your message...', 'omar-ai-chatbot' );

			++$this->instance_count;
			$uid       = 'oac-chatbot-' . $this->instance_count;
			$window_id = $uid . '-window';
			$title_id  = $uid . '-title';
			$input_id  = $uid . '-input';

			$classes = array(
				'oac-chatbot',
				'oac-position-' . $position,
			);
			if ( ! empty( $public['hide_on_mobile'] ) ) {
				$classes[] = 'oac-hide-mobile';
			}
			if ( ! empty( $public['hide_on_desktop'] ) ) {
				$classes[] = 'oac-hide-desktop';
			}

			$inline_vars = sprintf(
				'--oac-launcher-bg:%1$s;--oac-bg:%2$s;--oac-accent:%3$s;--oac-user-bg:%4$s;--oac-assistant-bg:%5$s;--oac-text:%6$s;--oac-radius:%7$dpx;--oac-window-width:%8$dpx;--oac-window-height:%9$dpx;--oac-launcher-size:%10$dpx;',
				esc_attr( (string) $public['launcher_color'] ),
				esc_attr( (string) $public['window_bg_color'] ),
				esc_attr( (string) $public['primary_color'] ),
				esc_attr( (string) $public['user_bubble_color'] ),
				esc_attr( (string) $public['assistant_bubble_color'] ),
				esc_attr( (string) $public['text_color'] ),
				(int) $public['border_radius'],
				(int) $public['window_width'],
				(int) $public['window_height'],
				(int) $public['launcher_size']
			);

			$avatar_url    = (string) $public['avatar_url'];
			$launcher_icon = (string) $public['launcher_icon'];
			$show_branding = ! empty( $public['show_branding'] );

			ob_start();
			?>
			<div
				id="<?php echo esc_attr( $uid ); ?>"
				class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>"
				style="<?php echo esc_attr( $inline_vars ); ?>"
				data-welcome-message="<?php echo esc_attr( $welcome_message ); ?>"
			>
				<button
					type="button"
					class="oac-launcher"
					data-oac-role="launcher"
					aria-expanded="false"
					aria-controls="<?php echo esc_attr( $window_id ); ?>"
					aria-label="<?php esc_attr_e( 'Open chat assistant', 'omar-ai-chatbot' ); ?>"
				>
					<?php echo $this->get_launcher_icon_svg( $launcher_icon ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static trusted SVG. ?>
					<svg class="oac-launcher-icon oac-icon-close" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
						<line x1="18" y1="6" x2="6" y2="18"></line>
						<line x1="6" y1="6" x2="18" y2="18"></line>
					</svg>
				</button>

				<section
					id="<?php echo esc_attr( $window_id ); ?>"
					class="oac-window"
					data-oac-role="window"
					role="dialog"
					aria-modal="false"
					aria-labelledby="<?php echo esc_attr( $title_id ); ?>"
					hidden
				>
					<header class="oac-header">
						<div class="oac-header-brand">
							<?php if ( '' !== $avatar_url ) : ?>
								<img
									src="<?php echo esc_url( $avatar_url ); ?>"
									alt="<?php echo esc_attr( $title ); ?>"
									class="oac-header-avatar"
									width="36"
									height="36"
								/>
							<?php endif; ?>
							<div class="oac-header-info">
								<h2 id="<?php echo esc_attr( $title_id ); ?>" class="oac-header-title"><?php echo esc_html( $title ); ?></h2>
								<p class="oac-header-status">
									<span class="oac-status-dot" aria-hidden="true"></span>
									<span><?php echo esc_html( $subtitle ); ?></span>
								</p>
							</div>
						</div>
						<button
							type="button"
							class="oac-close-btn"
							data-oac-role="close"
							aria-label="<?php esc_attr_e( 'Close chat', 'omar-ai-chatbot' ); ?>"
						>
							<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
								<line x1="18" y1="6" x2="6" y2="18"></line>
								<line x1="6" y1="6" x2="18" y2="18"></line>
							</svg>
						</button>
					</header>

					<div
						class="oac-messages"
						data-oac-role="messages"
						role="log"
						aria-live="polite"
						aria-relevant="additions"
					></div>

					<div
						class="oac-typing"
						data-oac-role="typing"
						aria-live="polite"
						aria-label="<?php esc_attr_e( 'Assistant is typing', 'omar-ai-chatbot' ); ?>"
						hidden
					>
						<span class="oac-typing-bubble">
							<span class="oac-typing-dot"></span>
							<span class="oac-typing-dot"></span>
							<span class="oac-typing-dot"></span>
						</span>
					</div>

					<div class="oac-error" data-oac-role="error" role="alert" hidden></div>

					<form class="oac-input-area" data-oac-role="form" novalidate>
						<label for="<?php echo esc_attr( $input_id ); ?>" class="oac-sr-only">
							<?php esc_html_e( 'Message', 'omar-ai-chatbot' ); ?>
						</label>
						<textarea
							id="<?php echo esc_attr( $input_id ); ?>"
							class="oac-input"
							data-oac-role="input"
							rows="1"
							maxlength="<?php echo esc_attr( (string) OAC_Security::MAX_MESSAGE_LENGTH ); ?>"
							placeholder="<?php echo esc_attr( $placeholder ); ?>"
							aria-label="<?php esc_attr_e( 'Type your message', 'omar-ai-chatbot' ); ?>"
						></textarea>
						<button
							type="submit"
							class="oac-send-btn"
							data-oac-role="send"
							aria-label="<?php esc_attr_e( 'Send message', 'omar-ai-chatbot' ); ?>"
						>
							<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
								<line x1="22" y1="2" x2="11" y2="13"></line>
								<polygon points="22 2 15 22 11 13 2 9 22 2"></polygon>
							</svg>
						</button>
					</form>

					<?php if ( $show_branding ) : ?>
						<div class="oac-branding">
							<span><?php esc_html_e( 'Powered by Omar AI Chatbot', 'omar-ai-chatbot' ); ?></span>
						</div>
					<?php endif; ?>
				</section>
			</div>
			<?php

			return (string) ob_get_clean();
		}

		/**
		 * Return a static, trusted SVG icon for the launcher button.
		 *
		 * @param string $icon Icon identifier.
		 * @return string
		 */
		private function get_launcher_icon_svg( string $icon ): string {
			return match ( $icon ) {
				'message'  => '<svg class="oac-launcher-icon oac-icon-chat" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"></path></svg>',
				'sparkles' => '<svg class="oac-launcher-icon oac-icon-chat" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l1.912 5.813a2 2 0 0 0 1.275 1.275L21 12l-5.813 1.912a2 2 0 0 0-1.275 1.275L12 21l-1.912-5.813a2 2 0 0 0-1.275-1.275L3 12l5.813-1.912a2 2 0 0 0 1.275-1.275L12 3z"></path></svg>',
				'help'     => '<svg class="oac-launcher-icon oac-icon-chat" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>',
				default    => '<svg class="oac-launcher-icon oac-icon-chat" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>',
			};
		}

		/**
		 * Enqueue frontend stylesheet, script, and shared non-sensitive configuration once per request.
		 *
		 * @return void
		 */
		private function enqueue_frontend_assets(): void {
			if ( $this->assets_enqueued ) {
				return;
			}
			$this->assets_enqueued = true;

			if ( ! wp_style_is( 'oac-chatbot', 'registered' ) || ! wp_script_is( 'oac-chatbot', 'registered' ) ) {
				$this->register_assets();
			}

			wp_enqueue_style( 'oac-chatbot' );
			wp_enqueue_script( 'oac-chatbot' );

			$config = array(
				'restUrl'         => esc_url_raw( rest_url( OAC_API::REST_NAMESPACE . '/chat' ) ),
				'nonce'           => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
				'maxHistoryItems' => OAC_Security::MAX_HISTORY_ITEMS,
				'i18n'            => array(
					'openLabel'    => __( 'Open chat assistant', 'omar-ai-chatbot' ),
					'closeLabel'   => __( 'Close chat assistant', 'omar-ai-chatbot' ),
					'emptyError'   => __( 'Please enter a message before sending.', 'omar-ai-chatbot' ),
					'networkError' => __( 'Network error. Please check your connection and try again.', 'omar-ai-chatbot' ),
					'genericError' => __( 'Something went wrong. Please try again.', 'omar-ai-chatbot' ),
				),
			);

			wp_localize_script( 'oac-chatbot', 'oacChatbotConfig', $config );
		}
	}
}
