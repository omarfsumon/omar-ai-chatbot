<?php
/**
 * Business FAQ knowledge base Custom Post Type and optimized retrieval.
 *
 * @package Omar_AI_Chatbot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'OAC_FAQ' ) ) {

	/**
	 * Manages the oac_faq Custom Post Type, admin filtering, and server-side FAQ retrieval.
	 */
	class OAC_FAQ {

		/**
		 * Custom Post Type slug.
		 */
		public const POST_TYPE = 'oac_faq';

		/**
		 * FAQ category taxonomy slug.
		 */
		public const TAXONOMY = 'oac_faq_category';

		/**
		 * Transient cache key for published FAQs.
		 */
		private const CACHE_KEY = 'oac_published_faqs';

		/**
		 * Maximum number of FAQs fetched from the database for matching.
		 */
		private const MAX_STORED_FAQS = 100;

		/**
		 * Maximum number of FAQs included in a single AI request context.
		 */
		public const MAX_CONTEXT_FAQS = 8;

		/**
		 * Maximum total characters of FAQ content sent to the AI API.
		 */
		public const MAX_CONTEXT_CHARS = 3500;

		/**
		 * Constructor.
		 */
		public function __construct() {
			$this->register_hooks();
		}

		/**
		 * Register WordPress hooks for CPT, taxonomy, admin filters, and cache invalidation.
		 *
		 * @return void
		 */
		private function register_hooks(): void {
			add_action( 'init', array( $this, 'register_post_type' ) );
			add_action( 'init', array( $this, 'register_taxonomy' ) );

			if ( is_admin() ) {
				add_filter( 'enter_title_here', array( $this, 'filter_title_placeholder' ), 10, 2 );
				add_action( 'restrict_manage_posts', array( $this, 'render_admin_category_filter' ) );
				add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( $this, 'customize_admin_columns' ) );
				add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( $this, 'render_admin_column' ), 10, 2 );
			}

			// Invalidate cached published FAQs whenever an FAQ changes.
			add_action( 'save_post_' . self::POST_TYPE, array( $this, 'flush_cache' ) );
			add_action( 'deleted_post', array( $this, 'maybe_flush_cache_on_post_event' ) );
			add_action( 'trashed_post', array( $this, 'maybe_flush_cache_on_post_event' ) );
			add_action( 'untrashed_post', array( $this, 'maybe_flush_cache_on_post_event' ) );
		}

		/**
		 * Register the oac_faq Custom Post Type.
		 *
		 * @return void
		 */
		public function register_post_type(): void {
			$labels = array(
				'name'               => __( 'Chatbot FAQs', 'omar-ai-chatbot' ),
				'singular_name'      => __( 'FAQ', 'omar-ai-chatbot' ),
				'menu_name'          => __( 'Chatbot FAQs', 'omar-ai-chatbot' ),
				'add_new'            => __( 'Add New FAQ', 'omar-ai-chatbot' ),
				'add_new_item'       => __( 'Add New FAQ', 'omar-ai-chatbot' ),
				'edit_item'          => __( 'Edit FAQ', 'omar-ai-chatbot' ),
				'new_item'           => __( 'New FAQ', 'omar-ai-chatbot' ),
				'view_item'          => __( 'View FAQ', 'omar-ai-chatbot' ),
				'search_items'       => __( 'Search FAQs', 'omar-ai-chatbot' ),
				'not_found'          => __( 'No FAQs found.', 'omar-ai-chatbot' ),
				'not_found_in_trash' => __( 'No FAQs found in Trash.', 'omar-ai-chatbot' ),
			);

			$args = array(
				'labels'              => $labels,
				'public'              => false,
				'exclude_from_search' => true,
				'publicly_queryable'  => false,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'menu_position'       => 81,
				'menu_icon'           => 'dashicons-format-chat',
				'supports'            => array( 'title', 'editor' ),
				'show_in_rest'        => true,
				'has_archive'         => false,
				'rewrite'             => false,
				'map_meta_cap'        => false,
				'capabilities'        => array(
					'edit_post'          => 'manage_options',
					'read_post'          => 'manage_options',
					'delete_post'        => 'manage_options',
					'edit_posts'         => 'manage_options',
					'edit_others_posts'  => 'manage_options',
					'publish_posts'      => 'manage_options',
					'read_private_posts' => 'manage_options',
					'delete_posts'       => 'manage_options',
					'create_posts'       => 'manage_options',
				),
			);

			register_post_type( self::POST_TYPE, $args );
		}

		/**
		 * Register the FAQ category taxonomy for admin filtering.
		 *
		 * @return void
		 */
		public function register_taxonomy(): void {
			$labels = array(
				'name'          => __( 'FAQ Categories', 'omar-ai-chatbot' ),
				'singular_name' => __( 'FAQ Category', 'omar-ai-chatbot' ),
				'search_items'  => __( 'Search Categories', 'omar-ai-chatbot' ),
				'all_items'     => __( 'All Categories', 'omar-ai-chatbot' ),
				'edit_item'     => __( 'Edit Category', 'omar-ai-chatbot' ),
				'add_new_item'  => __( 'Add New Category', 'omar-ai-chatbot' ),
			);

			register_taxonomy(
				self::TAXONOMY,
				array( self::POST_TYPE ),
				array(
					'labels'            => $labels,
					'hierarchical'      => true,
					'public'            => false,
					'show_ui'           => true,
					'show_admin_column' => true,
					'show_in_rest'      => true,
					'capabilities'      => array(
						'manage_terms' => 'manage_options',
						'edit_terms'   => 'manage_options',
						'delete_terms' => 'manage_options',
						'assign_terms' => 'manage_options',
					),
				)
			);
		}

		/**
		 * Customize the title placeholder to prompt for an FAQ question.
		 *
		 * @param string  $placeholder Default placeholder text.
		 * @param WP_Post $post        Current post object.
		 * @return string
		 */
		public function filter_title_placeholder( string $placeholder, WP_Post $post ): string {
			if ( self::POST_TYPE === $post->post_type ) {
				return __( 'Enter the FAQ question...', 'omar-ai-chatbot' );
			}

			return $placeholder;
		}

		/**
		 * Render a category dropdown filter on the FAQ admin list table.
		 *
		 * @param string $post_type Current post type.
		 * @return void
		 */
		public function render_admin_category_filter( string $post_type ): void {
			if ( self::POST_TYPE !== $post_type ) {
				return;
			}

			$selected = isset( $_GET[ self::TAXONOMY ] ) ? sanitize_key( wp_unslash( (string) $_GET[ self::TAXONOMY ] ) ) : '';

			wp_dropdown_categories(
				array(
					'show_option_all' => __( 'All FAQ Categories', 'omar-ai-chatbot' ),
					'taxonomy'        => self::TAXONOMY,
					'name'            => self::TAXONOMY,
					'orderby'         => 'name',
					'selected'        => $selected,
					'value_field'     => 'slug',
					'hierarchical'    => true,
					'hide_empty'      => false,
				)
			);
		}

		/**
		 * Customize columns in the FAQ admin list table.
		 *
		 * @param array<string, string> $columns Existing columns.
		 * @return array<string, string>
		 */
		public function customize_admin_columns( array $columns ): array {
			$updated = array();

			foreach ( $columns as $key => $label ) {
				if ( 'title' === $key ) {
					$updated['title']      = __( 'Question', 'omar-ai-chatbot' );
					$updated['oac_answer'] = __( 'Answer', 'omar-ai-chatbot' );
					continue;
				}
				$updated[ $key ] = $label;
			}

			return $updated;
		}

		/**
		 * Render custom column content in the FAQ admin list table.
		 *
		 * @param string $column  Column key.
		 * @param int    $post_id Post ID.
		 * @return void
		 */
		public function render_admin_column( string $column, int $post_id ): void {
			if ( 'oac_answer' !== $column ) {
				return;
			}

			$content = (string) get_post_field( 'post_content', $post_id );
			$plain   = trim( wp_strip_all_tags( strip_shortcodes( $content ) ) );

			echo esc_html( wp_trim_words( $plain, 20, '...' ) );
		}

		/**
		 * Flush cached published FAQs.
		 *
		 * @return void
		 */
		public function flush_cache(): void {
			delete_transient( self::CACHE_KEY );
		}

		/**
		 * Flush cache when an FAQ post is deleted or trashed.
		 *
		 * @param int $post_id Post ID.
		 * @return void
		 */
		public function maybe_flush_cache_on_post_event( int $post_id ): void {
			if ( self::POST_TYPE === get_post_type( $post_id ) ) {
				$this->flush_cache();
			}
		}

		/**
		 * Retrieve all published FAQs from cache or database.
		 *
		 * Strictly queries only post_status = 'publish' so private/draft/trashed FAQs are never exposed.
		 *
		 * @return array<int, array{question: string, answer: string}>
		 */
		public function get_published_faqs(): array {
			$cached = get_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				return $cached;
			}

			$query = new WP_Query(
				array(
					'post_type'              => self::POST_TYPE,
					'post_status'            => 'publish',
					'posts_per_page'         => self::MAX_STORED_FAQS,
					'orderby'                => 'date',
					'order'                  => 'DESC',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);

			$faqs = array();

			foreach ( $query->posts as $post ) {
				if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
					continue;
				}

				$question = trim( wp_strip_all_tags( $post->post_title ) );
				$answer   = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( strip_shortcodes( $post->post_content ) ) ) ?? '' );

				if ( '' === $question || '' === $answer ) {
					continue;
				}

				$faqs[] = array(
					'question' => $question,
					'answer'   => $answer,
				);
			}

			set_transient( self::CACHE_KEY, $faqs, HOUR_IN_SECONDS );

			return $faqs;
		}

		/**
		 * Select the most relevant published FAQs for a user query within strict size limits.
		 *
		 * Uses lightweight keyword matching without external vector/embedding dependencies.
		 *
		 * @param string $user_message Latest user message.
		 * @return array<int, array{question: string, answer: string}>
		 */
		public function get_relevant_faqs( string $user_message ): array {
			$faqs = $this->get_published_faqs();
			if ( empty( $faqs ) ) {
				return array();
			}

			$keywords = $this->extract_keywords( $user_message );

			if ( ! empty( $keywords ) ) {
				$scored = array();
				foreach ( $faqs as $index => $faq ) {
					$q_lower = strtolower( $faq['question'] );
					$a_lower = strtolower( $faq['answer'] );
					$score   = 0;

					foreach ( $keywords as $keyword ) {
						if ( str_contains( $q_lower, $keyword ) ) {
							$score += 3;
						}
						if ( str_contains( $a_lower, $keyword ) ) {
							$score += 1;
						}
					}

					$scored[] = array(
						'score' => $score,
						'index' => $index,
						'faq'   => $faq,
					);
				}

				usort(
					$scored,
					static function ( array $a, array $b ): int {
						if ( $a['score'] !== $b['score'] ) {
							return $b['score'] <=> $a['score'];
						}

						return $a['index'] <=> $b['index'];
					}
				);

				$faqs = array_column( $scored, 'faq' );
			}

			$selected    = array();
			$total_chars = 0;

			foreach ( $faqs as $faq ) {
				if ( count( $selected ) >= self::MAX_CONTEXT_FAQS ) {
					break;
				}

				$entry_length = strlen( $faq['question'] ) + strlen( $faq['answer'] ) + 10;
				if ( $total_chars + $entry_length > self::MAX_CONTEXT_CHARS ) {
					continue;
				}

				$selected[]   = $faq;
				$total_chars += $entry_length;
			}

			return $selected;
		}

		/**
		 * Extract normalized search keywords from a user message.
		 *
		 * @param string $text User message text.
		 * @return array<int, string>
		 */
		private function extract_keywords( string $text ): array {
			$clean = strtolower( preg_replace( '/[^\p{L}\p{N}\s]/u', ' ', $text ) ?? '' );
			$words = preg_split( '/\s+/', $clean, -1, PREG_SPLIT_NO_EMPTY );

			if ( ! is_array( $words ) ) {
				return array();
			}

			$stopwords = array(
				'the', 'and', 'for', 'are', 'but', 'not', 'you', 'all', 'can', 'her',
				'was', 'one', 'our', 'out', 'has', 'had', 'how', 'who', 'what', 'when',
				'where', 'why', 'with', 'this', 'that', 'from', 'they', 'have', 'your',
				'about', 'does', 'will', 'would', 'there', 'their', 'could', 'please',
			);

			$keywords = array();
			foreach ( $words as $word ) {
				if ( strlen( $word ) < 3 || in_array( $word, $stopwords, true ) ) {
					continue;
				}
				$keywords[] = $word;
			}

			return array_values( array_unique( $keywords ) );
		}
	}
}
