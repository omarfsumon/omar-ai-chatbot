<?php
/**
 * Admin area functionality, tabbed dashboard, live preview, and publish controls.
 *
 * @package Omar_AI_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'OAC_Admin' ) ) {

	/**
	 * Handles WordPress admin menus, tabbed settings UI, media picker, and publish/disable actions.
	 */
	class OAC_Admin {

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
		 * FAQ knowledge base instance.
		 *
		 * @var OAC_FAQ
		 */
		private OAC_FAQ $faq;

		/**
		 * Provider manager instance.
		 *
		 * @var OAC_Provider_Manager
		 */
		private OAC_Provider_Manager $provider_manager;

		/**
		 * Admin page hook suffix returned by add_options_page().
		 *
		 * @var string
		 */
		private string $page_hook_suffix = '';

		/**
		 * Constructor.
		 *
		 * @param OAC_Settings         $settings         Settings manager instance.
		 * @param OAC_Security         $security         Security helper instance.
		 * @param OAC_FAQ              $faq              FAQ knowledge base instance.
		 * @param OAC_Provider_Manager $provider_manager Provider manager instance.
		 */
		public function __construct(
			OAC_Settings $settings,
			OAC_Security $security,
			OAC_FAQ $faq,
			OAC_Provider_Manager $provider_manager
		) {
			$this->settings         = $settings;
			$this->security         = $security;
			$this->faq              = $faq;
			$this->provider_manager = $provider_manager;

			$this->register_hooks();
		}

		/**
		 * Register admin-specific WordPress hooks.
		 *
		 * @return void
		 */
		private function register_hooks(): void {
			if ( ! is_admin() ) {
				return;
			}

			add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
			add_action( 'admin_post_oac_publish_chatbot', array( $this, 'handle_publish_chatbot' ) );
			add_action( 'admin_post_oac_disable_chatbot', array( $this, 'handle_disable_chatbot' ) );
			add_action( 'wp_ajax_oac_test_connection', array( $this, 'handle_ajax_test_connection' ) );
		}

		/**
		 * Register the plugin settings page under Settings -> Omar AI Chatbot.
		 *
		 * @return void
		 */
		public function register_admin_menu(): void {
			$hook_suffix = add_options_page(
				__( 'Omar AI Chatbot Settings', 'omar-ai-chatbot' ),
				__( 'Omar AI Chatbot', 'omar-ai-chatbot' ),
				'manage_options',
				OAC_Settings::PAGE_SLUG,
				array( $this, 'render_settings_page' )
			);

			if ( is_string( $hook_suffix ) ) {
				$this->page_hook_suffix = $hook_suffix;
			}
		}

		/**
		 * Enqueue admin CSS, vanilla JS, and WordPress Media Library only on the plugin settings screen.
		 *
		 * @param string $hook_suffix Current admin page hook suffix.
		 * @return void
		 */
		public function enqueue_assets( string $hook_suffix ): void {
			if ( '' === $this->page_hook_suffix || $hook_suffix !== $this->page_hook_suffix ) {
				return;
			}

			wp_enqueue_media();

			wp_enqueue_style(
				'oac-admin',
				OAC_PLUGIN_URL . 'admin/css/admin.css',
				array(),
				OAC_VERSION
			);

			wp_enqueue_script(
				'oac-admin',
				OAC_PLUGIN_URL . 'admin/js/admin.js',
				array(),
				OAC_VERSION,
				true
			);

			wp_localize_script(
				'oac-admin',
				'oacAdminConfig',
				array(
					'ajaxUrl'            => admin_url( 'admin-ajax.php' ),
					'testNonce'          => wp_create_nonce( 'oac_test_connection' ),
					'appearanceDefaults' => OAC_Settings::get_appearance_defaults(),
					'i18n'               => array(
						'mediaTitle'   => __( 'Select Chatbot Avatar / Logo', 'omar-ai-chatbot' ),
						'mediaButton'  => __( 'Use This Image', 'omar-ai-chatbot' ),
						'defaultTitle' => __( 'AI Support', 'omar-ai-chatbot' ),
						'testing'      => __( 'Testing connection...', 'omar-ai-chatbot' ),
						'testSuccess'  => __( 'Connection successful!', 'omar-ai-chatbot' ),
						'testError'    => __( 'Connection failed.', 'omar-ai-chatbot' ),
					),
				)
			);
		}

		/**
		 * Handle AJAX connection test for OpenAI or Google Gemini.
		 *
		 * @return void
		 */
		public function handle_ajax_test_connection(): void {
			if ( ! $this->security->current_user_can_manage() ) {
				wp_send_json_error(
					array( 'message' => __( 'Unauthorized.', 'omar-ai-chatbot' ) ),
					403
				);
			}

			if ( false === check_ajax_referer( 'oac_test_connection', 'nonce', false ) ) {
				wp_send_json_error(
					array( 'message' => __( 'Security verification failed. Please refresh the page.', 'omar-ai-chatbot' ) ),
					403
				);
			}

			$provider_slug = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( (string) $_POST['provider'] ) ) : '';
			$result        = $this->provider_manager->test_connection( $provider_slug );

			if ( is_wp_error( $result ) ) {
				$err_data    = is_array( $result->get_error_data() ) ? $result->get_error_data() : array();
				$http_status = (int) ( $err_data['http_status'] ?? ( $err_data['status'] ?? 400 ) );
				$model       = sanitize_text_field( (string) ( $err_data['model'] ?? '' ) );

				wp_send_json_error(
					array(
						'code'        => $result->get_error_code(),
						'http_status' => $http_status,
						'model'       => $model,
						'message'     => $result->get_error_message(),
					),
					400
				);
			}

			wp_send_json_success(
				array(
					'provider'    => (string) ( $result['provider'] ?? $provider_slug ),
					'model'       => (string) ( $result['model'] ?? '' ),
					'http_status' => (int) ( $result['http_status'] ?? 200 ),
					'reply'       => (string) ( $result['reply'] ?? '' ),
					'message'     => (string) ( $result['message'] ?? __( 'Connection verified successfully.', 'omar-ai-chatbot' ) ),
				)
			);
		}

		/**
		 * Handle the Publish / Enable Chatbot action with capability, nonce, and config validation.
		 *
		 * @return void
		 */
		public function handle_publish_chatbot(): void {
			if ( ! $this->security->verify_admin_action( 'oac_publish_chatbot' ) ) {
				wp_die(
					esc_html__( 'Security check failed.', 'omar-ai-chatbot' ),
					esc_html__( 'Unauthorized', 'omar-ai-chatbot' ),
					array( 'response' => 403 )
				);
			}

			$ready = $this->settings->is_ready_to_publish();
			if ( is_wp_error( $ready ) ) {
				$this->redirect_with_notice( 'error', $ready->get_error_message(), 'api' );
			}

			$this->settings->update_partial(
				array(
					'enabled'        => true,
					'global_enabled' => true,
				)
			);

			$this->redirect_with_notice(
				'success',
				__( 'Chatbot is now live and published globally on your site.', 'omar-ai-chatbot' ),
				'overview'
			);
		}

		/**
		 * Handle the Disable Chatbot action with capability and nonce verification.
		 *
		 * @return void
		 */
		public function handle_disable_chatbot(): void {
			if ( ! $this->security->verify_admin_action( 'oac_disable_chatbot' ) ) {
				wp_die(
					esc_html__( 'Security check failed.', 'omar-ai-chatbot' ),
					esc_html__( 'Unauthorized', 'omar-ai-chatbot' ),
					array( 'response' => 403 )
				);
			}

			$this->settings->update_partial(
				array(
					'enabled'        => false,
					'global_enabled' => false,
				)
			);

			$this->redirect_with_notice(
				'success',
				__( 'Chatbot has been disabled. Frontend markup and assets are no longer loaded.', 'omar-ai-chatbot' ),
				'overview'
			);
		}

		/**
		 * Redirect back to the settings page with a status notice.
		 *
		 * @param string $type    Notice type ('success' or 'error').
		 * @param string $message Notice message.
		 * @param string $tab     Target tab slug.
		 * @return void
		 */
		private function redirect_with_notice( string $type, string $message, string $tab = 'overview' ): void {
			set_transient(
				'oac_admin_notice_' . get_current_user_id(),
				array(
					'type'    => $type,
					'message' => $message,
				),
				30
			);

			$url = add_query_arg(
				array(
					'page' => OAC_Settings::PAGE_SLUG,
					'tab'  => $tab,
				),
				admin_url( 'options-general.php' )
			);

			wp_safe_redirect( $url );
			exit;
		}

		/**
		 * Render the Omar AI Chatbot tabbed admin dashboard.
		 *
		 * @return void
		 */
		public function render_settings_page(): void {
			if ( ! $this->security->current_user_can_manage() ) {
				wp_die(
					esc_html__( 'You do not have sufficient permissions to access this page.', 'omar-ai-chatbot' ),
					esc_html__( 'Unauthorized', 'omar-ai-chatbot' ),
					array( 'response' => 403 )
				);
			}

			$settings   = $this->settings->get_all();
			$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'overview';
			$tabs       = $this->get_tabs();
			if ( ! array_key_exists( $active_tab, $tabs ) ) {
				$active_tab = 'overview';
			}

			$is_enabled     = ! empty( $settings['enabled'] );
			$is_global      = ! empty( $settings['global_enabled'] );
			$is_live        = $is_enabled && $is_global;
			$active_prov    = (string) $settings['provider'];
			$active_key_raw = 'gemini' === $active_prov ? (string) ( $settings['gemini_api_key'] ?? '' ) : (string) $settings['api_key'];
			$has_api_key    = '' !== trim( $active_key_raw );
			$masked_key     = $this->security->mask_api_key( $active_key_raw );
			$published_faqs = $this->faq->get_published_faqs();
			$faq_count      = count( $published_faqs );

			$notice_key = 'oac_admin_notice_' . get_current_user_id();
			$notice     = get_transient( $notice_key );
			if ( is_array( $notice ) ) {
				delete_transient( $notice_key );
			} else {
				$notice = null;
			}
			?>
			<div class="wrap oac-admin-wrap" data-oac-initial-tab="<?php echo esc_attr( $active_tab ); ?>">
				<div class="oac-admin-header">
					<div>
						<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
						<p class="oac-admin-subtitle">
							<?php esc_html_e( 'Configure, customize, preview, and publish your global AI customer support chatbot.', 'omar-ai-chatbot' ); ?>
						</p>
					</div>
					<div class="oac-live-controls">
						<span class="oac-status-pill <?php echo $is_live ? 'is-live' : 'is-off'; ?>">
							<?php
							if ( $is_live ) {
								esc_html_e( 'Live Globally', 'omar-ai-chatbot' );
							} elseif ( $is_enabled ) {
								esc_html_e( 'Shortcode Only', 'omar-ai-chatbot' );
							} else {
								esc_html_e( 'Disabled', 'omar-ai-chatbot' );
							}
							?>
						</span>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="oac-inline-form">
							<input type="hidden" name="action" value="oac_publish_chatbot" />
							<?php wp_nonce_field( 'oac_publish_chatbot' ); ?>
							<button type="submit" class="button button-primary">
								<?php esc_html_e( 'Publish / Enable Chatbot', 'omar-ai-chatbot' ); ?>
							</button>
						</form>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="oac-inline-form">
							<input type="hidden" name="action" value="oac_disable_chatbot" />
							<?php wp_nonce_field( 'oac_disable_chatbot' ); ?>
							<button type="submit" class="button" <?php disabled( ! $is_enabled && ! $is_global ); ?>>
								<?php esc_html_e( 'Disable Chatbot', 'omar-ai-chatbot' ); ?>
							</button>
						</form>

						<button type="button" class="button" data-oac-jump-tab="appearance">
							<?php esc_html_e( 'Preview Chatbot', 'omar-ai-chatbot' ); ?>
						</button>
					</div>
				</div>

				<?php if ( null !== $notice ) : ?>
					<div class="notice notice-<?php echo 'error' === $notice['type'] ? 'error' : 'success'; ?> is-dismissible">
						<p><?php echo esc_html( (string) $notice['message'] ); ?></p>
					</div>
				<?php endif; ?>

				<nav class="nav-tab-wrapper oac-nav-tabs" aria-label="<?php esc_attr_e( 'Chatbot Settings Tabs', 'omar-ai-chatbot' ); ?>">
					<?php foreach ( $tabs as $slug => $label ) : ?>
						<a
							href="#<?php echo esc_attr( $slug ); ?>"
							class="nav-tab <?php echo $active_tab === $slug ? 'nav-tab-active' : ''; ?>"
							data-oac-tab="<?php echo esc_attr( $slug ); ?>"
						>
							<?php echo esc_html( $label ); ?>
						</a>
					<?php endforeach; ?>
				</nav>

				<form method="post" action="options.php" id="oac-settings-form" novalidate="novalidate">
					<?php settings_fields( OAC_Settings::SETTINGS_GROUP ); ?>

					<?php $this->render_overview_tab( $settings, $is_live, $is_enabled, $has_api_key, $masked_key, $faq_count, $active_tab ); ?>
					<?php $this->render_general_tab( $settings, $active_tab ); ?>
					<?php $this->render_api_tab( $settings, $masked_key, $active_tab ); ?>
					<?php $this->render_business_tab( $settings, $active_tab ); ?>
					<?php $this->render_faq_tab( $faq_count, $active_tab ); ?>
					<?php $this->render_appearance_tab( $settings, $is_live, $active_tab ); ?>
					<?php $this->render_display_rules_tab( $settings, $active_tab ); ?>
					<?php $this->render_advanced_tab( $settings, $active_tab ); ?>

					<div class="oac-save-bar">
						<?php submit_button( __( 'Save Settings', 'omar-ai-chatbot' ), 'primary large', 'submit', false ); ?>
					</div>
				</form>
			</div>
			<?php
		}

		/**
		 * Get dashboard tab definitions.
		 *
		 * @return array<string, string>
		 */
		private function get_tabs(): array {
			return array(
				'overview'   => __( 'Overview', 'omar-ai-chatbot' ),
				'general'    => __( 'General', 'omar-ai-chatbot' ),
				'api'        => __( 'AI & API', 'omar-ai-chatbot' ),
				'business'   => __( 'Business Information', 'omar-ai-chatbot' ),
				'faq'        => __( 'FAQ Knowledge Base', 'omar-ai-chatbot' ),
				'appearance' => __( 'Appearance', 'omar-ai-chatbot' ),
				'display'    => __( 'Display Rules', 'omar-ai-chatbot' ),
				'advanced'   => __( 'Advanced Settings', 'omar-ai-chatbot' ),
			);
		}

		/**
		 * Render Overview tab.
		 *
		 * @param array<string, mixed> $settings    Current settings.
		 * @param bool                 $is_live     Whether global chatbot is live.
		 * @param bool                 $is_enabled  Whether master chatbot is enabled.
		 * @param bool                 $has_api_key Whether API key is configured.
		 * @param string               $masked_key  Masked API key.
		 * @param int                  $faq_count   Published FAQ count.
		 * @param string               $active_tab  Active tab slug.
		 * @return void
		 */
		private function render_overview_tab( array $settings, bool $is_live, bool $is_enabled, bool $has_api_key, string $masked_key, int $faq_count, string $active_tab ): void {
			$scopes      = $this->settings->get_display_scopes();
			$scope_label = $scopes[ (string) $settings['display_scope'] ] ?? __( 'Entire website', 'omar-ai-chatbot' );
			?>
			<section class="oac-tab-panel <?php echo 'overview' === $active_tab ? 'is-active' : ''; ?>" data-oac-panel="overview">
				<div class="oac-overview-grid">
					<div class="oac-card">
						<h3><?php esc_html_e( 'Chatbot Status', 'omar-ai-chatbot' ); ?></h3>
						<p class="oac-card-value">
							<?php
							if ( $is_live ) {
								esc_html_e( 'Active (Global Floating Widget)', 'omar-ai-chatbot' );
							} elseif ( $is_enabled ) {
								esc_html_e( 'Enabled (Shortcode Only)', 'omar-ai-chatbot' );
							} else {
								esc_html_e( 'Disabled', 'omar-ai-chatbot' );
							}
							?>
						</p>
						<p class="description">
							<?php esc_html_e( 'Use Publish / Enable Chatbot above to go live globally without a shortcode.', 'omar-ai-chatbot' ); ?>
						</p>
					</div>

					<div class="oac-card">
						<h3><?php esc_html_e( 'API Configuration', 'omar-ai-chatbot' ); ?></h3>
						<p class="oac-card-value">
							<?php
							$providers      = $this->settings->get_supported_providers();
							$provider_label = $providers[ (string) $settings['provider'] ] ?? 'OpenAI';
							echo esc_html( $provider_label ) . ' — ';
							echo $has_api_key ? esc_html__( 'Configured', 'omar-ai-chatbot' ) : esc_html__( 'Missing API Key', 'omar-ai-chatbot' );
							?>
						</p>
						<p class="description">
							<?php
							if ( $has_api_key ) {
								/* translators: %s: Masked API key. */
								printf( esc_html__( 'Active Key: %s', 'omar-ai-chatbot' ), '<code>' . esc_html( $masked_key ) . '</code>' );
							} else {
								esc_html_e( 'Add an API key for the active provider in the AI & API tab before publishing.', 'omar-ai-chatbot' );
							}
							?>
						</p>
					</div>

					<div class="oac-card">
						<h3><?php esc_html_e( 'Selected AI Model', 'omar-ai-chatbot' ); ?></h3>
						<?php
						$active_model = 'gemini' === (string) $settings['provider']
							? (string) ( $settings['gemini_model'] ?? 'gemini-3.5-flash-lite' )
							: (string) $settings['model'];
						?>
						<p class="oac-card-value"><code><?php echo esc_html( $active_model ); ?></code></p>
						<p class="description">
							<?php
							printf(
								/* translators: 1: Temperature, 2: Max tokens. */
								esc_html__( 'Temperature: %1$s | Max Tokens: %2$d', 'omar-ai-chatbot' ),
								esc_html( (string) $settings['temperature'] ),
								(int) $settings['max_tokens']
							);
							?>
						</p>
					</div>

					<div class="oac-card">
						<h3><?php esc_html_e( 'Published FAQs', 'omar-ai-chatbot' ); ?></h3>
						<p class="oac-card-value"><?php echo esc_html( (string) $faq_count ); ?></p>
						<p class="description">
							<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . OAC_FAQ::POST_TYPE ) ); ?>">
								<?php esc_html_e( 'Manage FAQ Knowledge Base', 'omar-ai-chatbot' ); ?>
							</a>
						</p>
					</div>

					<div class="oac-card">
						<h3><?php esc_html_e( 'Display Scope', 'omar-ai-chatbot' ); ?></h3>
						<p class="oac-card-value"><?php echo esc_html( $scope_label ); ?></p>
						<p class="description">
							<?php
							printf(
								/* translators: %s: Position slug. */
								esc_html__( 'Position: %s', 'omar-ai-chatbot' ),
								esc_html( (string) $settings['position'] )
							);
							?>
						</p>
					</div>

					<div class="oac-card">
						<h3><?php esc_html_e( 'Shortcode Reference (Optional)', 'omar-ai-chatbot' ); ?></h3>
						<p class="oac-card-value"><code>[omar_ai_chatbot]</code></p>
						<p class="description">
							<?php esc_html_e( 'Optional when Global Display is enabled. Prevents duplicates automatically.', 'omar-ai-chatbot' ); ?>
						</p>
					</div>
				</div>
			</section>
			<?php
		}

		/**
		 * Render General tab.
		 *
		 * @param array<string, mixed> $settings   Current settings.
		 * @param string               $active_tab Active tab slug.
		 * @return void
		 */
		private function render_general_tab( array $settings, string $active_tab ): void {
			$name = OAC_Settings::OPTION_NAME;
			?>
			<section class="oac-tab-panel <?php echo 'general' === $active_tab ? 'is-active' : ''; ?>" data-oac-panel="general">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="oac_enabled"><?php esc_html_e( 'Chatbot Status', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<label for="oac_enabled">
								<input type="checkbox" id="oac_enabled" name="<?php echo esc_attr( $name . '[enabled]' ); ?>" value="1" <?php checked( ! empty( $settings['enabled'] ) ); ?> />
								<?php esc_html_e( 'Enable Omar AI Chatbot', 'omar-ai-chatbot' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Master switch. When disabled, no frontend markup, REST responses, or assets are served.', 'omar-ai-chatbot' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="oac_global_enabled"><?php esc_html_e( 'Global Chatbot Display', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<label for="oac_global_enabled">
								<input type="checkbox" id="oac_global_enabled" name="<?php echo esc_attr( $name . '[global_enabled]' ); ?>" value="1" <?php checked( ! empty( $settings['global_enabled'] ) ); ?> />
								<?php esc_html_e( 'Automatically display floating chatbot across the site (no shortcode required)', 'omar-ai-chatbot' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="oac_welcome_message"><?php esc_html_e( 'Welcome Message', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<input type="text" id="oac_welcome_message" name="<?php echo esc_attr( $name . '[welcome_message]' ); ?>" value="<?php echo esc_attr( (string) $settings['welcome_message'] ); ?>" class="regular-text" data-oac-preview="welcome" />
							<p class="description"><?php esc_html_e( 'Initial greeting shown when the chat window opens.', 'omar-ai-chatbot' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="oac_input_placeholder"><?php esc_html_e( 'Input Placeholder', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<input type="text" id="oac_input_placeholder" name="<?php echo esc_attr( $name . '[input_placeholder]' ); ?>" value="<?php echo esc_attr( (string) $settings['input_placeholder'] ); ?>" class="regular-text" data-oac-preview="placeholder" />
						</td>
					</tr>
				</table>
			</section>
			<?php
		}

		/**
		 * Render AI & API tab with OpenAI and Google Gemini configuration and connection tests.
		 *
		 * @param array<string, mixed> $settings   Current settings.
		 * @param string               $masked_key Masked active API key.
		 * @param string               $active_tab Active tab slug.
		 * @return void
		 */
		private function render_api_tab( array $settings, string $masked_key, string $active_tab ): void {
			$name          = OAC_Settings::OPTION_NAME;
			$providers     = $this->settings->get_supported_providers();
			$openai_models = $this->settings->get_supported_models();
			$gemini_models = $this->settings->get_supported_gemini_models();
			$openai_masked = $this->security->mask_api_key( (string) $settings['api_key'] );
			$gemini_masked = $this->security->mask_api_key( (string) ( $settings['gemini_api_key'] ?? '' ) );
			?>
			<section class="oac-tab-panel <?php echo 'api' === $active_tab ? 'is-active' : ''; ?>" data-oac-panel="api">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="oac_provider"><?php esc_html_e( 'Active AI Provider', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<select id="oac_provider" name="<?php echo esc_attr( $name . '[provider]' ); ?>">
								<?php foreach ( $providers as $val => $label ) : ?>
									<option value="<?php echo esc_attr( $val ); ?>" <?php selected( (string) $settings['provider'], $val ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Only the selected provider is active on the frontend. Both API keys are preserved independently.', 'omar-ai-chatbot' ); ?></p>
						</td>
					</tr>
				</table>

				<div class="oac-provider-grid">
					<div class="oac-card">
						<h3><?php esc_html_e( 'OpenAI Configuration', 'omar-ai-chatbot' ); ?></h3>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><label for="oac_api_key"><?php esc_html_e( 'OpenAI API Key', 'omar-ai-chatbot' ); ?></label></th>
								<td>
									<input type="password" id="oac_api_key" name="<?php echo esc_attr( $name . '[api_key]' ); ?>" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== $openai_masked ? __( 'Enter new key to replace saved key', 'omar-ai-chatbot' ) : 'sk-...' ); ?>" />
									<?php if ( '' !== $openai_masked ) : ?>
										<p class="description">
											<?php printf( esc_html__( 'Saved key: %s (leave blank to keep).', 'omar-ai-chatbot' ), '<code>' . esc_html( $openai_masked ) . '</code>' ); ?>
										</p>
										<label class="oac-clear-key-label">
											<input type="checkbox" name="<?php echo esc_attr( $name . '[clear_api_key]' ); ?>" value="1" />
											<?php esc_html_e( 'Remove saved OpenAI key', 'omar-ai-chatbot' ); ?>
										</label>
									<?php endif; ?>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="oac_model"><?php esc_html_e( 'OpenAI Model', 'omar-ai-chatbot' ); ?></label></th>
								<td>
									<select id="oac_model" name="<?php echo esc_attr( $name . '[model]' ); ?>">
										<?php foreach ( $openai_models as $val => $label ) : ?>
											<option value="<?php echo esc_attr( $val ); ?>" <?php selected( (string) $settings['model'], $val ); ?>><?php echo esc_html( $label ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>
						</table>
						<div class="oac-test-row">
							<button type="button" class="button oac-test-connection-btn" data-oac-test-provider="openai">
								<?php esc_html_e( 'Test OpenAI Connection', 'omar-ai-chatbot' ); ?>
							</button>
							<span class="oac-test-result" data-oac-test-result="openai"></span>
						</div>
					</div>

					<div class="oac-card">
						<h3><?php esc_html_e( 'Google Gemini Configuration', 'omar-ai-chatbot' ); ?></h3>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><label for="oac_gemini_api_key"><?php esc_html_e( 'Gemini API Key', 'omar-ai-chatbot' ); ?></label></th>
								<td>
									<input type="password" id="oac_gemini_api_key" name="<?php echo esc_attr( $name . '[gemini_api_key]' ); ?>" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== $gemini_masked ? __( 'Enter new key to replace saved key', 'omar-ai-chatbot' ) : 'AIza...' ); ?>" />
									<?php if ( '' !== $gemini_masked ) : ?>
										<p class="description">
											<?php printf( esc_html__( 'Saved key: %s (leave blank to keep).', 'omar-ai-chatbot' ), '<code>' . esc_html( $gemini_masked ) . '</code>' ); ?>
										</p>
										<label class="oac-clear-key-label">
											<input type="checkbox" name="<?php echo esc_attr( $name . '[clear_gemini_api_key]' ); ?>" value="1" />
											<?php esc_html_e( 'Remove saved Gemini key', 'omar-ai-chatbot' ); ?>
										</label>
									<?php endif; ?>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="oac_gemini_model"><?php esc_html_e( 'Gemini Model', 'omar-ai-chatbot' ); ?></label></th>
								<td>
									<select id="oac_gemini_model" name="<?php echo esc_attr( $name . '[gemini_model]' ); ?>">
										<?php foreach ( $gemini_models as $val => $label ) : ?>
											<option value="<?php echo esc_attr( $val ); ?>" <?php selected( (string) ( $settings['gemini_model'] ?? 'gemini-3.5-flash-lite' ), $val ); ?>><?php echo esc_html( $label ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>
						</table>
						<div class="oac-test-row">
							<button type="button" class="button oac-test-connection-btn" data-oac-test-provider="gemini">
								<?php esc_html_e( 'Test Gemini Connection', 'omar-ai-chatbot' ); ?>
							</button>
							<span class="oac-test-result" data-oac-test-result="gemini"></span>
						</div>
					</div>
				</div>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="oac_temperature"><?php esc_html_e( 'Temperature', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<input type="number" id="oac_temperature" name="<?php echo esc_attr( $name . '[temperature]' ); ?>" value="<?php echo esc_attr( (string) $settings['temperature'] ); ?>" min="0" max="2" step="0.1" class="small-text" />
							<p class="description"><?php esc_html_e( '0.0 (focused) to 2.0 (creative). Applied to the active provider.', 'omar-ai-chatbot' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="oac_max_tokens"><?php esc_html_e( 'Maximum Output Tokens', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<input type="number" id="oac_max_tokens" name="<?php echo esc_attr( $name . '[max_tokens]' ); ?>" value="<?php echo esc_attr( (string) $settings['max_tokens'] ); ?>" min="1" max="16384" step="1" class="small-text" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="oac_system_prompt"><?php esc_html_e( 'System Prompt', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<textarea id="oac_system_prompt" name="<?php echo esc_attr( $name . '[system_prompt]' ); ?>" rows="5" class="large-text"><?php echo esc_textarea( (string) $settings['system_prompt'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Shared across OpenAI and Google Gemini. Core grounding, accuracy, and prompt-injection safeguards are enforced automatically.', 'omar-ai-chatbot' ); ?></p>
						</td>
					</tr>
				</table>
			</section>
			<?php
		}

		/**
		 * Render Business Information tab.
		 *
		 * @param array<string, mixed> $settings   Current settings.
		 * @param string               $active_tab Active tab slug.
		 * @return void
		 */
		private function render_business_tab( array $settings, string $active_tab ): void {
			$name = OAC_Settings::OPTION_NAME;
			?>
			<section class="oac-tab-panel <?php echo 'business' === $active_tab ? 'is-active' : ''; ?>" data-oac-panel="business">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="oac_business_name"><?php esc_html_e( 'Business Name', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<input type="text" id="oac_business_name" name="<?php echo esc_attr( $name . '[business_name]' ); ?>" value="<?php echo esc_attr( (string) $settings['business_name'] ); ?>" class="regular-text" data-oac-preview="business-name" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="oac_business_description"><?php esc_html_e( 'Business Description', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<textarea id="oac_business_description" name="<?php echo esc_attr( $name . '[business_description]' ); ?>" rows="4" class="large-text"><?php echo esc_textarea( (string) $settings['business_description'] ); ?></textarea>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="oac_contact_info"><?php esc_html_e( 'Contact Information', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<textarea id="oac_contact_info" name="<?php echo esc_attr( $name . '[contact_info]' ); ?>" rows="3" class="large-text"><?php echo esc_textarea( (string) $settings['contact_info'] ); ?></textarea>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="oac_website_url"><?php esc_html_e( 'Website URL', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<input type="url" id="oac_website_url" name="<?php echo esc_attr( $name . '[website_url]' ); ?>" value="<?php echo esc_attr( (string) $settings['website_url'] ); ?>" placeholder="https://example.com" class="regular-text code" />
						</td>
					</tr>
				</table>
			</section>
			<?php
		}

		/**
		 * Render FAQ Knowledge Base tab.
		 *
		 * @param int    $faq_count  Published FAQ count.
		 * @param string $active_tab Active tab slug.
		 * @return void
		 */
		private function render_faq_tab( int $faq_count, string $active_tab ): void {
			?>
			<section class="oac-tab-panel <?php echo 'faq' === $active_tab ? 'is-active' : ''; ?>" data-oac-panel="faq">
				<div class="oac-card">
					<h3><?php esc_html_e( 'Business FAQ Knowledge Base', 'omar-ai-chatbot' ); ?></h3>
					<p>
						<?php
						printf(
							/* translators: %d: Number of published FAQs. */
							esc_html__( 'You currently have %d published FAQ(s) available to the AI assistant.', 'omar-ai-chatbot' ),
							$faq_count
						);
						?>
					</p>
					<p class="oac-btn-row">
						<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . OAC_FAQ::POST_TYPE ) ); ?>" class="button button-primary">
							<?php esc_html_e( 'Manage All FAQs', 'omar-ai-chatbot' ); ?>
						</a>
						<a href="<?php echo esc_url( admin_url( 'post-new.php?post_type=' . OAC_FAQ::POST_TYPE ) ); ?>" class="button">
							<?php esc_html_e( 'Add New FAQ', 'omar-ai-chatbot' ); ?>
						</a>
						<a href="<?php echo esc_url( admin_url( 'edit-tags.php?taxonomy=' . OAC_FAQ::TAXONOMY . '&post_type=' . OAC_FAQ::POST_TYPE ) ); ?>" class="button">
							<?php esc_html_e( 'FAQ Categories', 'omar-ai-chatbot' ); ?>
						</a>
					</p>
				</div>
			</section>
			<?php
		}

		/**
		 * Render Appearance tab with real-time Desktop/Mobile Live Preview.
		 *
		 * @param array<string, mixed> $settings   Current settings.
		 * @param bool                 $is_live    Whether chatbot is currently live.
		 * @param string               $active_tab Active tab slug.
		 * @return void
		 */
		private function render_appearance_tab( array $settings, bool $is_live, string $active_tab ): void {
			$name       = OAC_Settings::OPTION_NAME;
			$icons      = $this->settings->get_launcher_icons();
			$avatar_id  = (int) $settings['avatar_id'];
			$avatar_url = $avatar_id > 0 ? (string) wp_get_attachment_image_url( $avatar_id, 'thumbnail' ) : '';
			$title_val  = '' !== trim( (string) $settings['chatbot_title'] )
				? (string) $settings['chatbot_title']
				: ( '' !== trim( (string) $settings['business_name'] ) ? (string) $settings['business_name'] : __( 'AI Support', 'omar-ai-chatbot' ) );
			?>
			<section class="oac-tab-panel <?php echo 'appearance' === $active_tab ? 'is-active' : ''; ?>" data-oac-panel="appearance">
				<div class="oac-appearance-layout">
					<div class="oac-appearance-controls">
						<div class="oac-appearance-toolbar">
							<h3><?php esc_html_e( 'Customize Appearance', 'omar-ai-chatbot' ); ?></h3>
							<button type="button" id="oac-restore-appearance" class="button">
								<?php esc_html_e( 'Restore Default Appearance', 'omar-ai-chatbot' ); ?>
							</button>
						</div>

						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><label for="oac_chatbot_title"><?php esc_html_e( 'Chatbot Title', 'omar-ai-chatbot' ); ?></label></th>
								<td><input type="text" id="oac_chatbot_title" name="<?php echo esc_attr( $name . '[chatbot_title]' ); ?>" value="<?php echo esc_attr( (string) $settings['chatbot_title'] ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'Defaults to Business Name', 'omar-ai-chatbot' ); ?>" data-oac-preview="title" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="oac_chatbot_subtitle"><?php esc_html_e( 'Subtitle / Status Text', 'omar-ai-chatbot' ); ?></label></th>
								<td><input type="text" id="oac_chatbot_subtitle" name="<?php echo esc_attr( $name . '[chatbot_subtitle]' ); ?>" value="<?php echo esc_attr( (string) $settings['chatbot_subtitle'] ); ?>" class="regular-text" data-oac-preview="subtitle" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="oac_position"><?php esc_html_e( 'Position', 'omar-ai-chatbot' ); ?></label></th>
								<td>
									<select id="oac_position" name="<?php echo esc_attr( $name . '[position]' ); ?>" data-oac-preview="position">
										<option value="bottom-right" <?php selected( (string) $settings['position'], 'bottom-right' ); ?>><?php esc_html_e( 'Bottom Right', 'omar-ai-chatbot' ); ?></option>
										<option value="bottom-left" <?php selected( (string) $settings['position'], 'bottom-left' ); ?>><?php esc_html_e( 'Bottom Left', 'omar-ai-chatbot' ); ?></option>
									</select>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="oac_launcher_icon"><?php esc_html_e( 'Launcher Icon', 'omar-ai-chatbot' ); ?></label></th>
								<td>
									<select id="oac_launcher_icon" name="<?php echo esc_attr( $name . '[launcher_icon]' ); ?>" data-oac-preview="launcher-icon">
										<?php foreach ( $icons as $val => $label ) : ?>
											<option value="<?php echo esc_attr( $val ); ?>" <?php selected( (string) $settings['launcher_icon'], $val ); ?>><?php echo esc_html( $label ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Avatar / Logo', 'omar-ai-chatbot' ); ?></th>
								<td>
									<input type="hidden" id="oac_avatar_id" name="<?php echo esc_attr( $name . '[avatar_id]' ); ?>" value="<?php echo esc_attr( (string) $avatar_id ); ?>" />
									<div class="oac-media-picker">
										<img id="oac_avatar_preview" src="<?php echo esc_url( $avatar_url ); ?>" alt="" class="oac-media-thumb" <?php echo '' === $avatar_url ? 'hidden' : ''; ?> />
										<button type="button" id="oac_select_avatar" class="button"><?php esc_html_e( 'Select Image', 'omar-ai-chatbot' ); ?></button>
										<button type="button" id="oac_remove_avatar" class="button" <?php echo '' === $avatar_url ? 'hidden' : ''; ?>><?php esc_html_e( 'Remove', 'omar-ai-chatbot' ); ?></button>
									</div>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="oac_primary_color"><?php esc_html_e( 'Primary Color', 'omar-ai-chatbot' ); ?></label></th>
								<td><input type="color" id="oac_primary_color" name="<?php echo esc_attr( $name . '[primary_color]' ); ?>" value="<?php echo esc_attr( (string) $settings['primary_color'] ); ?>" data-oac-preview="primary-color" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="oac_launcher_color"><?php esc_html_e( 'Launcher Button Color', 'omar-ai-chatbot' ); ?></label></th>
								<td><input type="color" id="oac_launcher_color" name="<?php echo esc_attr( $name . '[launcher_color]' ); ?>" value="<?php echo esc_attr( (string) $settings['launcher_color'] ); ?>" data-oac-preview="launcher-color" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="oac_window_bg_color"><?php esc_html_e( 'Chat Window Background', 'omar-ai-chatbot' ); ?></label></th>
								<td><input type="color" id="oac_window_bg_color" name="<?php echo esc_attr( $name . '[window_bg_color]' ); ?>" value="<?php echo esc_attr( (string) $settings['window_bg_color'] ); ?>" data-oac-preview="window-bg" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="oac_user_bubble_color"><?php esc_html_e( 'User Message Bubble', 'omar-ai-chatbot' ); ?></label></th>
								<td><input type="color" id="oac_user_bubble_color" name="<?php echo esc_attr( $name . '[user_bubble_color]' ); ?>" value="<?php echo esc_attr( (string) $settings['user_bubble_color'] ); ?>" data-oac-preview="user-bubble" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="oac_assistant_bubble_color"><?php esc_html_e( 'Assistant Message Bubble', 'omar-ai-chatbot' ); ?></label></th>
								<td><input type="color" id="oac_assistant_bubble_color" name="<?php echo esc_attr( $name . '[assistant_bubble_color]' ); ?>" value="<?php echo esc_attr( (string) $settings['assistant_bubble_color'] ); ?>" data-oac-preview="assistant-bubble" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="oac_text_color"><?php esc_html_e( 'Text Color', 'omar-ai-chatbot' ); ?></label></th>
								<td><input type="color" id="oac_text_color" name="<?php echo esc_attr( $name . '[text_color]' ); ?>" value="<?php echo esc_attr( (string) $settings['text_color'] ); ?>" data-oac-preview="text-color" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="oac_border_radius"><?php esc_html_e( 'Border Radius (px)', 'omar-ai-chatbot' ); ?></label></th>
								<td><input type="number" id="oac_border_radius" name="<?php echo esc_attr( $name . '[border_radius]' ); ?>" value="<?php echo esc_attr( (string) $settings['border_radius'] ); ?>" min="0" max="32" class="small-text" data-oac-preview="border-radius" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="oac_window_width"><?php esc_html_e( 'Window Width (px)', 'omar-ai-chatbot' ); ?></label></th>
								<td><input type="number" id="oac_window_width" name="<?php echo esc_attr( $name . '[window_width]' ); ?>" value="<?php echo esc_attr( (string) $settings['window_width'] ); ?>" min="300" max="520" class="small-text" data-oac-preview="window-width" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="oac_window_height"><?php esc_html_e( 'Window Height (px)', 'omar-ai-chatbot' ); ?></label></th>
								<td><input type="number" id="oac_window_height" name="<?php echo esc_attr( $name . '[window_height]' ); ?>" value="<?php echo esc_attr( (string) $settings['window_height'] ); ?>" min="400" max="760" class="small-text" data-oac-preview="window-height" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="oac_launcher_size"><?php esc_html_e( 'Launcher Size (px)', 'omar-ai-chatbot' ); ?></label></th>
								<td><input type="number" id="oac_launcher_size" name="<?php echo esc_attr( $name . '[launcher_size]' ); ?>" value="<?php echo esc_attr( (string) $settings['launcher_size'] ); ?>" min="44" max="80" class="small-text" data-oac-preview="launcher-size" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="oac_show_branding"><?php esc_html_e( 'Show Branding', 'omar-ai-chatbot' ); ?></label></th>
								<td>
									<label for="oac_show_branding">
										<input type="checkbox" id="oac_show_branding" name="<?php echo esc_attr( $name . '[show_branding]' ); ?>" value="1" <?php checked( ! empty( $settings['show_branding'] ) ); ?> data-oac-preview="show-branding" />
										<?php esc_html_e( 'Display "Powered by Omar AI Chatbot" footer', 'omar-ai-chatbot' ); ?>
									</label>
								</td>
							</tr>
						</table>
					</div>

					<aside class="oac-preview-panel" aria-label="<?php esc_attr_e( 'Live Chatbot Preview', 'omar-ai-chatbot' ); ?>">
						<div class="oac-preview-topbar">
							<div>
								<strong><?php esc_html_e( 'Live Preview', 'omar-ai-chatbot' ); ?></strong>
								<span class="oac-preview-badge"><?php esc_html_e( 'Unsaved Draft', 'omar-ai-chatbot' ); ?></span>
								<span class="oac-preview-published-note">
									<?php echo $is_live ? esc_html__( 'Frontend: Live', 'omar-ai-chatbot' ) : esc_html__( 'Frontend: Disabled', 'omar-ai-chatbot' ); ?>
								</span>
							</div>
							<div class="oac-preview-modes" role="group" aria-label="<?php esc_attr_e( 'Preview Viewport', 'omar-ai-chatbot' ); ?>">
								<button type="button" class="button button-small is-active" data-oac-viewport="desktop"><?php esc_html_e( 'Desktop', 'omar-ai-chatbot' ); ?></button>
								<button type="button" class="button button-small" data-oac-viewport="mobile"><?php esc_html_e( 'Mobile', 'omar-ai-chatbot' ); ?></button>
							</div>
						</div>

						<div id="oac-live-preview-stage" class="oac-preview-stage is-desktop">
							<div id="oac-preview-widget" class="oac-preview-widget oac-pos-<?php echo esc_attr( (string) $settings['position'] ); ?>">
								<div id="oac-preview-window" class="oac-preview-window">
									<div class="oac-preview-header">
										<div class="oac-preview-brand">
											<img id="oac-preview-avatar" src="<?php echo esc_url( $avatar_url ); ?>" alt="" class="oac-preview-avatar" <?php echo '' === $avatar_url ? 'hidden' : ''; ?> />
											<div>
												<div id="oac-preview-title" class="oac-preview-title"><?php echo esc_html( $title_val ); ?></div>
												<div class="oac-preview-status">
													<span class="oac-preview-dot"></span>
													<span id="oac-preview-subtitle"><?php echo esc_html( (string) $settings['chatbot_subtitle'] ); ?></span>
												</div>
											</div>
										</div>
										<span class="oac-preview-close">&times;</span>
									</div>
									<div class="oac-preview-messages">
										<div id="oac-preview-welcome" class="oac-preview-bubble is-assistant"><?php echo esc_html( (string) $settings['welcome_message'] ); ?></div>
										<div class="oac-preview-bubble is-user"><?php esc_html_e( 'What are your business hours?', 'omar-ai-chatbot' ); ?></div>
									</div>
									<div class="oac-preview-input-row">
										<input id="oac-preview-input" type="text" readonly value="" placeholder="<?php echo esc_attr( (string) $settings['input_placeholder'] ); ?>" />
										<button type="button" id="oac-preview-send" class="oac-preview-send" tabindex="-1">&#10148;</button>
									</div>
									<div id="oac-preview-branding" class="oac-preview-branding" <?php echo empty( $settings['show_branding'] ) ? 'hidden' : ''; ?>>
										<?php esc_html_e( 'Powered by Omar AI Chatbot', 'omar-ai-chatbot' ); ?>
									</div>
								</div>
								<div id="oac-preview-launcher" class="oac-preview-launcher" aria-hidden="true"></div>
							</div>
						</div>
					</aside>
				</div>
			</section>
			<?php
		}

		/**
		 * Render Display Rules tab.
		 *
		 * @param array<string, mixed> $settings   Current settings.
		 * @param string               $active_tab Active tab slug.
		 * @return void
		 */
		private function render_display_rules_tab( array $settings, string $active_tab ): void {
			$name   = OAC_Settings::OPTION_NAME;
			$scopes = $this->settings->get_display_scopes();
			$pages  = get_pages( array( 'post_status' => 'publish' ) );
			$posts  = get_posts(
				array(
					'post_type'      => 'post',
					'post_status'    => 'publish',
					'posts_per_page' => 200,
					'orderby'        => 'title',
					'order'          => 'ASC',
				)
			);

			$include_pages = array_map( 'intval', (array) $settings['include_pages'] );
			$include_posts = array_map( 'intval', (array) $settings['include_posts'] );
			$exclude_pages = array_map( 'intval', (array) $settings['exclude_pages'] );
			$exclude_posts = array_map( 'intval', (array) $settings['exclude_posts'] );
			$woo_active    = class_exists( 'WooCommerce' );
			?>
			<section class="oac-tab-panel <?php echo 'display' === $active_tab ? 'is-active' : ''; ?>" data-oac-panel="display">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="oac_display_scope"><?php esc_html_e( 'Display Scope', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<select id="oac_display_scope" name="<?php echo esc_attr( $name . '[display_scope]' ); ?>">
								<?php foreach ( $scopes as $val => $label ) : ?>
									<option value="<?php echo esc_attr( $val ); ?>" <?php selected( (string) $settings['display_scope'], $val ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr class="oac-scope-row" data-oac-scope="selected_pages">
						<th scope="row"><label for="oac_include_pages"><?php esc_html_e( 'Selected Pages', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<select id="oac_include_pages" name="<?php echo esc_attr( $name . '[include_pages][]' ); ?>" multiple="multiple" size="6" class="oac-multiselect">
								<?php foreach ( $pages as $page ) : ?>
									<option value="<?php echo esc_attr( (string) $page->ID ); ?>" <?php selected( in_array( (int) $page->ID, $include_pages, true ) ); ?>>
										<?php echo esc_html( $page->post_title ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Hold Ctrl/Cmd to select multiple pages.', 'omar-ai-chatbot' ); ?></p>
						</td>
					</tr>
					<tr class="oac-scope-row" data-oac-scope="selected_posts">
						<th scope="row"><label for="oac_include_posts"><?php esc_html_e( 'Selected Posts', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<select id="oac_include_posts" name="<?php echo esc_attr( $name . '[include_posts][]' ); ?>" multiple="multiple" size="6" class="oac-multiselect">
								<?php foreach ( $posts as $post_item ) : ?>
									<option value="<?php echo esc_attr( (string) $post_item->ID ); ?>" <?php selected( in_array( (int) $post_item->ID, $include_posts, true ) ); ?>>
										<?php echo esc_html( $post_item->post_title ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Hold Ctrl/Cmd to select multiple posts.', 'omar-ai-chatbot' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="oac_exclude_pages"><?php esc_html_e( 'Exclude Selected Pages', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<select id="oac_exclude_pages" name="<?php echo esc_attr( $name . '[exclude_pages][]' ); ?>" multiple="multiple" size="6" class="oac-multiselect">
								<?php foreach ( $pages as $page ) : ?>
									<option value="<?php echo esc_attr( (string) $page->ID ); ?>" <?php selected( in_array( (int) $page->ID, $exclude_pages, true ) ); ?>>
										<?php echo esc_html( $page->post_title ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Pages selected here will never display the global chatbot.', 'omar-ai-chatbot' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="oac_exclude_posts"><?php esc_html_e( 'Exclude Selected Posts', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<select id="oac_exclude_posts" name="<?php echo esc_attr( $name . '[exclude_posts][]' ); ?>" multiple="multiple" size="6" class="oac-multiselect">
								<?php foreach ( $posts as $post_item ) : ?>
									<option value="<?php echo esc_attr( (string) $post_item->ID ); ?>" <?php selected( in_array( (int) $post_item->ID, $exclude_posts, true ) ); ?>>
										<?php echo esc_html( $post_item->post_title ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Device Visibility', 'omar-ai-chatbot' ); ?></th>
						<td>
							<label for="oac_hide_on_mobile">
								<input type="checkbox" id="oac_hide_on_mobile" name="<?php echo esc_attr( $name . '[hide_on_mobile]' ); ?>" value="1" <?php checked( ! empty( $settings['hide_on_mobile'] ) ); ?> />
								<?php esc_html_e( 'Hide on mobile devices (< 768px)', 'omar-ai-chatbot' ); ?>
							</label>
							<br />
							<label for="oac_hide_on_desktop">
								<input type="checkbox" id="oac_hide_on_desktop" name="<?php echo esc_attr( $name . '[hide_on_desktop]' ); ?>" value="1" <?php checked( ! empty( $settings['hide_on_desktop'] ) ); ?> />
								<?php esc_html_e( 'Hide on desktop devices (>= 768px)', 'omar-ai-chatbot' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="oac_show_on_woocommerce"><?php esc_html_e( 'WooCommerce Pages', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<label for="oac_show_on_woocommerce">
								<input type="checkbox" id="oac_show_on_woocommerce" name="<?php echo esc_attr( $name . '[show_on_woocommerce]' ); ?>" value="1" <?php checked( ! empty( $settings['show_on_woocommerce'] ) ); ?> />
								<?php esc_html_e( 'Display on WooCommerce shop, product, cart, and checkout pages', 'omar-ai-chatbot' ); ?>
							</label>
							<p class="description">
								<?php
								echo $woo_active
									? esc_html__( 'WooCommerce is active.', 'omar-ai-chatbot' )
									: esc_html__( 'WooCommerce is not currently active; this rule applies automatically if WooCommerce is installed.', 'omar-ai-chatbot' );
								?>
							</p>
						</td>
					</tr>
				</table>
			</section>
			<?php
		}

		/**
		 * Render Advanced Settings tab.
		 *
		 * @param array<string, mixed> $settings   Current settings.
		 * @param string               $active_tab Active tab slug.
		 * @return void
		 */
		private function render_advanced_tab( array $settings, string $active_tab ): void {
			$name = OAC_Settings::OPTION_NAME;
			?>
			<section class="oac-tab-panel <?php echo 'advanced' === $active_tab ? 'is-active' : ''; ?>" data-oac-panel="advanced">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="oac_rate_limit_max"><?php esc_html_e( 'Rate Limit (Max Requests)', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<input type="number" id="oac_rate_limit_max" name="<?php echo esc_attr( $name . '[rate_limit_max]' ); ?>" value="<?php echo esc_attr( (string) $settings['rate_limit_max'] ); ?>" min="1" max="120" class="small-text" />
							<p class="description"><?php esc_html_e( 'Maximum messages allowed per visitor IP within the rate-limit window.', 'omar-ai-chatbot' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="oac_rate_limit_window"><?php esc_html_e( 'Rate Limit Window (Seconds)', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<input type="number" id="oac_rate_limit_window" name="<?php echo esc_attr( $name . '[rate_limit_window]' ); ?>" value="<?php echo esc_attr( (string) $settings['rate_limit_window'] ); ?>" min="10" max="3600" class="small-text" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="oac_debug_logging"><?php esc_html_e( 'Safe Debug Mode', 'omar-ai-chatbot' ); ?></label></th>
						<td>
							<label for="oac_debug_logging">
								<input type="checkbox" id="oac_debug_logging" name="<?php echo esc_attr( $name . '[debug_logging]' ); ?>" value="1" <?php checked( ! empty( $settings['debug_logging'] ) ); ?> />
								<?php esc_html_e( 'Log non-sensitive OpenAI HTTP status & error codes to PHP error log, and show safe error codes to logged-in administrators only (never logs API keys or prompts)', 'omar-ai-chatbot' ); ?>
							</label>
						</td>
					</tr>
				</table>
			</section>
			<?php
		}
	}
}
