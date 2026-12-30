<?php
/*
Plugin Name: Post Views Counter
Description: Count and display post views, track site-wide visits, and see what content works – inside WordPress. Fast, easy to use and privacy-first.
Version: 1.9.0
Author: dFactory
Author URI: https://dfactory.co/
Plugin URI: https://postviewscounter.com/
License: MIT License
License URI: https://opensource.org/licenses/MIT
Text Domain: post-views-counter
Domain Path: /languages
Requires at least: 6.4
Requires PHP: 7.4

Post Views Counter
Copyright (C) 2014-2026, Digital Factory - info@digitalfactory.pl

Permission is hereby granted, free of charge, to any person obtaining a copy of this software and associated documentation files (the "Software"), to deal in the Software without restriction, including without limitation the rights to use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies of the Software, and to permit persons to whom the Software is furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.
*/

// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

if ( ! class_exists( 'Post_Views_Counter' ) ) {
	/**
	 * Post Views Counter final class.
	 *
	 * @class Post_Views_Counter
	 * @version	1.9.0
	 */
	final class Post_Views_Counter {

		private static $instance;
		private $notices;
		public $options;
		public $defaults = [
			'general'	=> [
				'post_types_count'		=> [ 'post' ],
				'taxonomies_count'		=> false,
				'users_count'			=> false,
				'other_count'			=> false,
				'technology_count'		=> false,
				'data_storage'			=> 'cookies',
				'amp_support'			=> false,
				'counter_mode'			=> 'php',
				'time_between_counts'	=> [
					'number'	=> 24,
					'type'		=> 'hours'
				],
				'count_time'			=> 'gmt',
				'reset_counts'			=> [
					'number'	=> 0,
					'type'		=> 'days'
				],
				'caching_compatibility'	=> false,
				'object_cache'			=> false,
				'flush_interval'		=> [
					'number'	=> 5,
					'type'		=> 'minutes'
				],
				'exclude'				=> [
					'groups' => [],
					'roles'	 => []
				],
				'exclude_groups'		=> [],
				'exclude_roles'			=> [],
				'exclude_ips'			=> [],
				'strict_counts'			=> false,
				'cron_run'				=> true,
				'cron_update'			=> true,
				'update_version'		=> 1,
				'update_notice'			=> true,
				'update_delay_date'		=> 0
			],
			'display'	=> [
				'label'					=> 'Views:',
				'frontend_counter_metrics'	=> 'views',
				'frontend_template'		=> '%%icon%% Views: %%views%%',
				'display_period'		=> 'total',
				'taxonomies'			=> false,
				'taxonomies_display'	=> [],
				'user_display'			=> false,
				'post_types_display'	=> [ 'post' ],
				'page_types_display'	=> [ 'singular' ],
				'restrict_display'		=> [
					'groups' => [],
					'roles'	 => []
				],
				'restrict_display_groups'	=> [],
				'restrict_display_roles'	=> [],
				'position'				=> 'after',
				'post_views_column'		=> true,
				'restrict_edit_views'	=> false,
				'dynamic_loading'		=> false,
				'use_format'			=> true,
				'display_style'			=> [
					'icon'	 => true,
					'text'	 => true
				],
				'icon_class'			=> 'dashicons-chart-bar',
				'toolbar_statistics'	=> true,
				'menu_position'			=> 'top'
			],
			'other'		=> [
				'import_meta_key'		=> 'views',
				'deactivation_delete'	=> false,
				'usage_tracking'		=> false,
				'license'				=> ''
			],
			'integrations' => [
				'integrations'			=> []
			],
			'emails' => [
				'enabled'					=> true,
				'recipient'				=> '',
				'test_recipient'		=> '',
				'min_views_threshold'	=> 25,
				'include_post_types'	=> [],
				'max_top_items'			=> 5,
				'include_period_trend'	=> true,
				'include_traffic_signals' => true,
				'send_empty_reports'	=> false,
				'include_top_gainers_decliners' => false,
				'include_author_summary' => false,
				'include_source_summary' => false,
				'enabled_frequencies'	=> [ 'weekly' ],
				'email_subject_template'	=> '',
				'email_body_template'	=> '',
				'last_sent_at'			=> null,
				'last_period_start'		=> null,
				'last_period_end'		=> null,
				'last_error'			=> null,
				'latest_status'			=> [
					'last_attempt_at'	=> null,
					'last_success_at'	=> null,
					'last_error'		=> null,
					'recipient'		=> '',
					'source'		=> '',
					'is_test'		=> false,
					'period_start'	=> null,
					'period_end'		=> null
				],
				'schedule_version'		=> 1
			],
			'version'	=> '1.9.0'
		];

		// instances
		public $columns;
		public $counter;
		public $crawler;
		public $cron;
		public $dashboard;
		public $emails_scheduler;
		public $frontend;
		public $functions;
		public $settings;
		public $settings_api;
		public $import;
		public $product_data;
		public $onboarding;
		public $visits;

		/**
		 * Disable object cloning.
		 *
		 * @return void
		 */
		public function __clone() {}

		/**
		 * Disable unserializing of the class.
		 *
		 * @return void
		 */
		public function __wakeup() {}

		/**
		 * Main plugin instance, insures that only one instance of the class exists in memory at one time.
		 *
		 * @return object
		 */
		public static function instance() {
			if ( ! isset( self::$instance ) && ! ( self::$instance instanceof Post_Views_Counter ) ) {
				self::$instance = new Post_Views_Counter();

				// short init?
				if ( defined( 'SHORTINIT' ) && SHORTINIT ) {
					include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-visits-query.php' );
					include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-visits.php' );
					include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-counter.php' );
					include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-crawler-detect.php' );
					include_once( POST_VIEWS_COUNTER_PATH . 'includes/functions.php' );

					self::$instance->visits = new Post_Views_Counter_Visits();
					self::$instance->counter = new Post_Views_Counter_Counter();
					self::$instance->crawler = new Post_Views_Counter_Crawler_Detect();

					// we need to initialize crawler here since it is not called in SHORTINIT mode
					self::$instance->crawler->init();
				// regular setup
				} else {
					self::$instance->includes();

					// create settings API
					self::$instance->settings_api = new Post_Views_Counter_Settings_API(
						[
							'object'		=> self::$instance,
							'prefix'		=> 'pvc',
							'slug'			=> 'post-views-counter',
							'domain'		=> 'post-views-counter',
							'plugin'		=> 'Post Views Counter',
							'plugin_url'	=> POST_VIEWS_COUNTER_URL
						]
					);

					// initialize other classes
					self::$instance->functions = new Post_Views_Counter_Functions();
					self::$instance->visits = new Post_Views_Counter_Visits();
					self::$instance->product_data = new Post_Views_Counter_Product_Data();

					new Post_Views_Counter_Update();

					self::$instance->settings = new Post_Views_Counter_Settings();
					self::$instance->emails_scheduler = new Post_Views_Counter_Emails_Scheduler();
					self::$instance->import = new Post_Views_Counter_Import();

					new Post_Views_Counter_Usage_Report();
					self::$instance->onboarding = new Post_Views_Counter_Onboarding();
					new Post_Views_Counter_Deactivation_Feedback();
					new Post_Views_Counter_Admin();
					new Post_Views_Counter_Query();

					self::$instance->cron = new Post_Views_Counter_Cron();
					self::$instance->counter = new Post_Views_Counter_Counter();

					self::$instance->columns = new Post_Views_Counter_Columns();
					new Post_Views_Counter_Columns_Modal();
					new Post_Views_Counter_Traffic_Signals();
					new Post_Views_Counter_Toolbar();

					self::$instance->crawler = new Post_Views_Counter_Crawler_Detect();
					self::$instance->frontend = new Post_Views_Counter_Frontend();
					self::$instance->dashboard = new Post_Views_Counter_Dashboard();

					new Post_Views_Counter_Widgets();
				}
			}

			return self::$instance;
		}

		/**
		 * Setup plugin constants.
		 *
		 * @return void
		 */
		private function define_constants() {
			// fix plugin_basename empty $wp_plugin_paths var
			if ( ! ( defined( 'SHORTINIT' ) && SHORTINIT ) ) {
				define( 'POST_VIEWS_COUNTER_URL', plugins_url( '', __FILE__ ) );
				define( 'POST_VIEWS_COUNTER_BASENAME', plugin_basename( __FILE__ ) );
				define( 'POST_VIEWS_COUNTER_REL_PATH', dirname( POST_VIEWS_COUNTER_BASENAME ) );
			}

			define( 'POST_VIEWS_COUNTER_PATH', plugin_dir_path( __FILE__ ) );
		}

		/**
		 * Include required files.
		 *
		 * @return void
		 */
		private function includes() {
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-visits-query.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-functions.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-visits.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-product-data.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-update.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-settings-api.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-settings.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-settings-general.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-settings-display.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-settings-reports.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-integrations.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-settings-integrations.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-emails-template.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-settings-emails.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-emails-period.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-emails-query.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-emails.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-emails-mailer.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-emails-scheduler.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-settings-other.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-status-facts.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-status-report.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-status-delivery.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-settings-status.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-usage-report.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-onboarding.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-deactivation-feedback.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-import-runtime.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-import-writer.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-import-provider-custom-meta-key.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-import-provider-wp-postviews.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-import-provider-statify.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-import-provider-page-views-count.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-import-provider-koko-analytics.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-import-provider-visitor-traffic.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-import-provider-wp-stats-manager.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-import.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-admin.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-columns.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-columns-modal.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-toolbar.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-query.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-cron.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-counter.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-crawler-detect.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-frontend.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-dashboard.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-dashboard-comparison.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-widgets.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-entrances-eligibility.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-traffic-signals.php' );
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-integration-gutenberg.php' );
		}

		/**
		 * Initialize email template defaults from the template service.
		 *
		 * @return void
		 */
		private function initialize_email_template_defaults() {
			if ( ! class_exists( 'Post_Views_Counter_Emails_Template' ) )
				include_once( POST_VIEWS_COUNTER_PATH . 'includes/class-emails-template.php' );

			$this->defaults['emails']['email_subject_template'] = Post_Views_Counter_Emails_Template::get_default_subject_template();
			$this->defaults['emails']['email_body_template'] = Post_Views_Counter_Emails_Template::get_default_body_template();
		}

		/**
		 * Normalize stored email settings with current defaults.
		 *
		 * @param mixed $stored_emails
		 * @param bool $persist
		 * @return array
		 */
		private function normalize_email_settings( $stored_emails, $persist = false ) {
			$defaults = $this->get_default_emails_settings();
			$stored_emails = is_array( $stored_emails ) ? $stored_emails : [];
			$normalized = array_merge( $defaults, $stored_emails );
			$normalized['latest_status'] = array_merge(
				isset( $defaults['latest_status'] ) && is_array( $defaults['latest_status'] ) ? $defaults['latest_status'] : [],
				isset( $stored_emails['latest_status'] ) && is_array( $stored_emails['latest_status'] ) ? $stored_emails['latest_status'] : []
			);
			$did_update_templates = false;

			foreach ( [ 'email_subject_template', 'email_body_template' ] as $template_key ) {
				if ( ! isset( $stored_emails[$template_key] ) || $stored_emails[$template_key] === '' ) {
					$normalized[$template_key] = $defaults[$template_key];
					$did_update_templates = true;
				}
			}

			if ( $persist && $did_update_templates )
				update_option( 'post_views_counter_settings_emails', $normalized );

			return $normalized;
		}

		/**
		 * Class constructor.
		 *
		 * @return void
		 */
		private function __construct() {
			// define plugin constants
			$this->define_constants();
			$this->initialize_email_template_defaults();

			$stored_emails = get_option( 'post_views_counter_settings_emails', false );
			$emails = $this->normalize_email_settings( $stored_emails, $stored_emails !== false );

			// short init?
			if ( defined( 'SHORTINIT' ) && SHORTINIT ) {
				$this->options = [
					'general'	 => array_merge( $this->defaults['general'], get_option( 'post_views_counter_settings_general', $this->defaults['general'] ) ),
					'display'	 => array_merge( $this->defaults['display'], get_option( 'post_views_counter_settings_display', $this->defaults['display'] ) ),
					'other'		=> array_merge( $this->defaults['other'], get_option( 'post_views_counter_settings_other', $this->defaults['other'] ) ),
					'emails'	=> $emails
				];

				$this->options['general']['time_between_counts'] = $this->normalize_time_between_counts( isset( $this->options['general']['time_between_counts'] ) ? $this->options['general']['time_between_counts'] : null );

				// migrate exclude to new fields
				if ( isset( $this->options['general']['exclude'] ) && is_array( $this->options['general']['exclude'] ) ) {
					if ( ! isset( $this->options['general']['exclude_groups'] ) )
						$this->options['general']['exclude_groups'] = $this->options['general']['exclude']['groups'] ?? [];

					if ( ! isset( $this->options['general']['exclude_roles'] ) )
						$this->options['general']['exclude_roles'] = $this->options['general']['exclude']['roles'] ?? [];
				}

				return;
			}

			// activation hooks
			register_activation_hook( __FILE__, [ $this, 'activation' ] );
			register_deactivation_hook( __FILE__, [ $this, 'deactivation' ] );

			// settings
			$this->options = [
				'general'		=> array_merge( $this->defaults['general'], get_option( 'post_views_counter_settings_general', $this->defaults['general'] ) ),
				'display'		=> array_merge( $this->defaults['display'], get_option( 'post_views_counter_settings_display', $this->defaults['display'] ) ),
				'other'			=> array_merge( $this->defaults['other'], get_option( 'post_views_counter_settings_other', $this->defaults['other'] ) ),
				'integrations'	=> array_merge( $this->defaults['integrations'], get_option( 'post_views_counter_settings_integrations', $this->defaults['integrations'] ) ),
				'emails'		=> $emails
			];

			$this->options['general']['time_between_counts'] = $this->normalize_time_between_counts( isset( $this->options['general']['time_between_counts'] ) ? $this->options['general']['time_between_counts'] : null );

			// 1.5.3+
			if ( ! isset( $this->options['general']['post_views_column'] ) )
				$this->options['general']['post_views_column'] = $this->options['display']['post_views_column'];

			if ( ! isset( $this->options['general']['restrict_edit_views'] ) )
				$this->options['general']['restrict_edit_views'] = $this->options['display']['restrict_edit_views'];

			// migrate exclude to new fields
			if ( isset( $this->options['general']['exclude'] ) && is_array( $this->options['general']['exclude'] ) ) {
				if ( ! isset( $this->options['general']['exclude_groups'] ) )
					$this->options['general']['exclude_groups'] = $this->options['general']['exclude']['groups'] ?? [];

				if ( ! isset( $this->options['general']['exclude_roles'] ) )
					$this->options['general']['exclude_roles'] = $this->options['general']['exclude']['roles'] ?? [];
			}

			// actions
			add_action( 'plugins_loaded', [ $this, 'extend_caching_plugins' ], -1 );
			add_action( 'admin_enqueue_scripts', [ $this, 'admin_enqueue_scripts' ] );
			add_action( 'admin_print_styles', [ $this, 'admin_print_styles' ] );
			add_action( 'wp_loaded', [ $this, 'load_pluggable_functions' ] );
			add_action( 'init', [ $this, 'load_textdomain' ] );
			add_action( 'init', [ $this, 'register_blocks' ] );
			add_action( 'admin_init', [ $this, 'update_notice' ] );
			add_action( 'wp_initialize_site', [ $this, 'init_new_network_site' ] );
			add_action( 'wp_ajax_pvc_dismiss_notice', [ $this, 'dismiss_notice' ] );

			// filters
			add_filter( 'plugin_action_links_' . POST_VIEWS_COUNTER_BASENAME, [ $this, 'plugin_settings_link' ] );
		}

		/**
		 * Extend list of caching plugins.
		 *
		 * @return void
		 */
		public function extend_caching_plugins() {
			// add new caching plugins
			add_filter( 'pvc_active_caching_plugins', [ $this->settings, 'extend_active_caching_plugins' ] );
			add_filter( 'pvc_is_plugin_active', [ $this->settings, 'extend_is_plugin_active' ], 10, 2 );
		}

		/**
		 * Register blocks.
		 *
		 * @return void
		 */
		public function register_blocks() {
			// actions
			add_action( 'enqueue_block_editor_assets', [ $this, 'block_editor_enqueue_scripts' ] );

			// filters
			add_filter( 'block_categories_all', [ $this, 'add_block_category' ] );

			add_filter( 'register_block_type_args', [ $this, 'update_block_args' ], 10, 2 );

			register_block_type( __DIR__ . '/blocks/most-viewed-posts' );
			register_block_type( __DIR__ . '/blocks/post-views' );

			// register placeholder blocks when the related blocks are unavailable
			if ( ! class_exists( 'Post_Views_Counter_Pro' ) ) {
				/*
				 * Shared editor canvas stylesheet for every placeholder block.
				 *
				 * Registering a single handle here and referencing it as "editorStyle"
				 * from each placeholder block.json makes WordPress load the stylesheet
				 * into the iframed editor canvas exactly once, instead of relying on
				 * "enqueue_block_editor_assets" which only reaches the parent document.
				 */
				wp_register_style( 'pvc-block-editor-canvas', POST_VIEWS_COUNTER_URL . '/css/block-editor-canvas.css', [], $this->defaults['version'] );

				$pro_placeholders = [
					'most-viewed-terms',
					'most-viewed-users',
					'term-views',
					'user-views',
					'site-views'
				];

				foreach ( $pro_placeholders as $block_slug ) {
					register_block_type( __DIR__ . '/blocks/pro-placeholder/' . $block_slug );
				}
			}
		}

		/**
		 * Enqueue block scripts.
		 *
		 * @return void
		 */
		public function block_editor_enqueue_scripts() {
			// register inline-only script handle
			wp_register_script( 'post-views-counter-block-editor-script', false, [], false, true );
			wp_enqueue_script( 'post-views-counter-block-editor-script' );

			// enqueue block editor styles
			wp_enqueue_style( 'pvc-block-editor', POST_VIEWS_COUNTER_URL . '/css/block-editor.css', [], $this->defaults['version'] );

			$block_image_sizes = [];

			// image sizes
			$image_sizes = array_merge( [ 'full' ], get_intermediate_image_sizes() );

			// sort image sizes by name, ascending
			sort( $image_sizes, SORT_STRING );

			foreach ( $image_sizes as $image_size ) {
				$block_image_sizes[] = [
					'label'	=> $image_size,
					'value'	=> $image_size
				];
			}

			$post_types = Post_Views_Counter()->functions->get_post_types();

			// prepare script data
			$script_data = [
				'postTypesKeys'	=> array_combine( array_keys( $post_types ), array_fill( 0, count( $post_types ), false ) ),
				'postTypes'		=> $post_types,
				'imageSizes'	=> $block_image_sizes,
				'upgradeUrl'	=> $this->get_postviewscounter_url( '/upgrade/', 'link', 'upgrade-to-pro', 'block-editor-pro-placeholder-link', 'free' ),
				'isProActive'	=> class_exists( 'Post_Views_Counter_Pro' )
			];

			// force post as enabled
			$script_data['postTypesKeys']['post'] = true;

			// prepare script data
			$script_data['periods'] = [	[
				'label'		=> __( 'Total Views', 'post-views-counter' ),
				'value'		=> 'total'
			] ];

			$script_data = apply_filters( 'pvc_block_editor_data', $script_data );

			wp_add_inline_script( 'post-views-counter-block-editor-script', 'var pvcBlockEditorData = ' . wp_json_encode( $script_data ) . ";\n", 'before' );
		}

		/**
		 * Add deterministic UTM parameters to postviewscounter.com URLs.
		 *
		 * @param string $url
		 * @param string $medium
		 * @param string $campaign
		 * @param string $content
		 * @param string $context
		 *
		 * @return string
		 */
		public function add_postviewscounter_utm_args( $url, $medium = 'link', $campaign = 'general', $content = 'general', $context = 'free' ) {
			$url = esc_url_raw( $url );

			if ( $url === '' )
				return '';

			$host = wp_parse_url( $url, PHP_URL_HOST );

			if ( ! is_string( $host ) )
				return $url;

			$host = strtolower( rtrim( $host, '.' ) );

			if ( ! preg_match( '/(^|\.)postviewscounter\.com$/', $host ) )
				return $url;

			$allowed_mediums = [ 'button', 'link', 'email' ];
			$allowed_contexts = [ 'free', 'pro-expired', 'pro-active' ];

			$medium = sanitize_key( $medium );
			$campaign = sanitize_key( $campaign );
			$content = sanitize_key( $content );
			$context = sanitize_key( $context );

			if ( ! in_array( $medium, $allowed_mediums, true ) )
				$medium = 'link';

			if ( $campaign === '' )
				$campaign = 'general';

			if ( $content === '' )
				$content = 'general';

			if ( ! in_array( $context, $allowed_contexts, true ) )
				$context = 'free';

			if ( $context === 'free' ) {
				$source = 'post-views-counter-lite';
				$version = ! empty( $this->defaults['version'] ) ? (string) $this->defaults['version'] : (string) get_option( 'post_views_counter_version', '' );
			} else {
				$source = 'post-views-counter-pro';
				$version = (string) get_option( 'post_views_counter_pro_version', '' );
			}

			$query_args = [
				'utm_source' => $source,
				'utm_medium' => $medium,
				'utm_campaign' => $campaign,
				'utm_content' => $content,
				'utm_context' => $context
			];

			if ( $version !== '' )
				$query_args['utm_version'] = sanitize_text_field( $version );

			return add_query_arg( $query_args, $url );
		}

		/**
		 * Get a postviewscounter.com URL with deterministic UTM parameters.
		 *
		 * @param string $path
		 * @param string $medium
		 * @param string $campaign
		 * @param string $content
		 * @param string $context
		 *
		 * @return string
		 */
		public function get_postviewscounter_url( $path = '/', $medium = 'link', $campaign = 'general', $content = 'general', $context = 'free' ) {
			if ( ! is_string( $path ) || $path === '' )
				$path = '/';
			elseif ( preg_match( '#^https?://#i', $path ) ) {
				$parsed_path = wp_parse_url( $path, PHP_URL_PATH );
				$parsed_query = wp_parse_url( $path, PHP_URL_QUERY );
				$parsed_fragment = wp_parse_url( $path, PHP_URL_FRAGMENT );

				$path = is_string( $parsed_path ) && $parsed_path !== '' ? $parsed_path : '/';

				if ( is_string( $parsed_query ) && $parsed_query !== '' )
					$path .= '?' . $parsed_query;

				if ( is_string( $parsed_fragment ) && $parsed_fragment !== '' )
					$path .= '#' . $parsed_fragment;
			}

			if ( $path === '/' )
				$url = 'https://postviewscounter.com/';
			else
				$url = 'https://postviewscounter.com/' . ltrim( $path, '/' );

			return $this->add_postviewscounter_utm_args( $url, $medium, $campaign, $content, $context );
		}

		/**
		 * Update block arguments.
		 *
		 * @param array $args
		 * @param string $block_type
		 *
		 * @return array
		 */
		public function update_block_args( $args, $block_type ) {
			// most viewed posts block
			if ( $block_type === 'post-views-counter/most-viewed-posts' )
				$args['render_callback'] = [ $this, 'most_viewed_posts_render_callback' ];
			// post views block
			elseif ( $block_type === 'post-views-counter/post-views' )
				$args['render_callback'] = [ $this, 'post_views_render_callback' ];

			return $args;
		}

		/**
		 * Server side block renderer for most viewed posts.
		 *
		 * @param array $attributes
		 * @param string $content
		 *
		 * @return array
		 */
		public function most_viewed_posts_render_callback( $attributes, $content ) {
			$post_types = [];

			foreach ( $attributes['postTypes'] as $post_type => $enabled ) {
				if ( $enabled === true || $enabled === 'true' )
					$post_types[] = $post_type;
			}

			// map block attributes
			$args = [
				'number_of_posts'		=> max( 1, (int) $attributes['numberOfPosts'] ),
				'post_type'				=> $post_types,
				'period'				=> $attributes['period'],
				'order'					=> $attributes['order'],
				'thumbnail_size'		=> $attributes['thumbnailSize'],
				'list_type'				=> $attributes['listType'],
				'show_post_views'		=> (bool) $attributes['displayPostViews'],
				'show_post_thumbnail'	=> (bool) $attributes['displayPostThumbnail'],
				'show_post_author'		=> (bool) $attributes['displayPostAuthor'],
				'show_post_excerpt'		=> (bool) $attributes['displayPostExcerpt'],
				'no_posts_message'		=> $attributes['noPostsMessage']
			];

			$title = trim( $attributes['title'] );

			$html = '<div ' . get_block_wrapper_attributes() . '>';

			if ( $title !== '' )
				$html .= '<h2 class="block-title">' . esc_html( $title ) . '</h2>';

			$html .= pvc_most_viewed_posts( $args, false );
			$html .= '</div>';

			return $html;
		}

		/**
		 * Server side block renderer for post views.
		 *
		 * @param array $attributes
		 * @param string $content
		 *
		 * @return array
		 */
		public function post_views_render_callback( $attributes, $content ) {
			$html = '<div ' . get_block_wrapper_attributes() . '>';
			$html .= pvc_post_views( (int) $attributes['postID'], false, $attributes['period'] );
			$html .= '</div>';

			return $html;
		}

		/**
		 * Add new blocks category.
		 *
		 * @param array $categories
		 *
		 * @return array
		 */
		public function add_block_category( $categories ) {
			$categories[] = [
				'slug'	=> 'post-views-counter',
				'title'	=> 'Post Views Counter'
			];

			return $categories;
		}

		/**
		 * Update notice.
		 *
		 * @return void
		 */
		public function update_notice() {
			if ( ! current_user_can( 'install_plugins' ) )
				return;

			$current_update = 2;

			// get current time
			$current_time = time();
			$first_visit = false;

			if ( $this->options['general']['update_version'] < $current_update ) {
				// check version, if update version is lower than plugin version, set update notice to true
				$this->options['general'] = array_merge(
					$this->options['general'],
					[
						'update_version'	=> $current_update,
						'update_notice'		=> true
					]
				);

				update_option( 'post_views_counter_settings_general', $this->options['general'] );

				// set activation date
				$activation_date = get_option( 'post_views_counter_activation_date' );

				if ( $activation_date === false ) {
					// this date only starts the review notice; when the plugin was activated is not known
					$this->product_data->set( [ 'activation_source' => 'unknown' ] );
					update_option( 'post_views_counter_activation_date', $current_time );
				}

				// a date recorded at activation must not bring the notice forward: its two
				// weeks start at the first visit by someone who can see it
				$first_visit = $this->product_data->get( 'activation_source' ) === 'activation';
			}

			// display current version notice
			if ( $this->options['general']['update_notice'] === true ) {
				// include notice js, only if needed
				add_action( 'admin_print_scripts', [ $this, 'admin_inline_js' ], 999 );

				// get activation date
				$activation_date = get_option( 'post_views_counter_activation_date' );

				if ( (int) $this->options['general']['update_delay_date'] === 0 ) {
					$notice_start = $first_visit ? $current_time : $activation_date;

					if ( $notice_start + 2 * WEEK_IN_SECONDS > $current_time )
						$this->options['general']['update_delay_date'] = $notice_start + 2 * WEEK_IN_SECONDS;
					else
						$this->options['general']['update_delay_date'] = $current_time;

					update_option( 'post_views_counter_settings_general', $this->options['general'] );
				}

				if ( ( ! empty( $this->options['general']['update_delay_date'] ) ? (int) $this->options['general']['update_delay_date'] : $current_time ) <= $current_time ) {
					add_action( 'admin_notices', [ $this, 'render_review_notice' ] );
				}
			}
		}

		/**
		 * Print the review request, except where the usage data request shows and
		 * for a while after agreeing to it: one favor at a time.
		 *
		 * @return void
		 */
		public function render_review_notice() {
			if ( (int) $this->product_data->get( 'review_paused_until', 0 ) > time() || $this->onboarding->is_usage_request_on_screen() )
				return;

			// the stored date can then be much later than the first use
			if ( $this->product_data->get_activation_age() === 'unknown' )
				/* translators: %s: plugin name */
				$text = sprintf( esc_html__( 'You\'ve been using %s for some time. If you find it useful, could you leave a short review on WordPress.org? It helps other site owners find it and keeps us motivated.', 'post-views-counter' ), '<strong>Post Views Counter</strong>' );
			else
				/* translators: 1: plugin name, 2: how long the plugin has been used, for example "3 weeks" */
				$text = sprintf( esc_html__( 'You\'ve been using %1$s for about %2$s. If you find it useful, could you leave a short review on WordPress.org? It helps other site owners find it and keeps us motivated.', 'post-views-counter' ), '<strong>Post Views Counter</strong>', esc_html( human_time_diff( (int) get_option( 'post_views_counter_activation_date' ), time() ) ) );
			/* translators: 1: name, 2: plugin name */
			$signature = sprintf( esc_html__( 'Thank you! ~ %1$s, founder of %2$s', 'post-views-counter' ), '<strong>Bartosz Arendt</strong>', 'Post Views Counter' );

			echo '
			<div class="notice notice-info is-dismissible pvc-notice pvc-review-notice">
				<p>' . $text . '<br />' . $signature . '</p>
				<p>
					<a href="https://wordpress.org/support/plugin/post-views-counter/reviews/#new-post" class="button button-primary pvc-dismissible-notice" target="_blank" rel="noopener">' . esc_html__( 'Leave a review', 'post-views-counter' ) . '</a>
					<button type="button" class="button-link pvc-dismissible-notice pvc-delay-notice" style="margin-inline: 12px;">' . esc_html__( 'Maybe later', 'post-views-counter' ) . '</button>
					<button type="button" class="button-link pvc-dismissible-notice">' . esc_html__( 'Don\'t ask again', 'post-views-counter' ) . '</button>
				</p>
			</div>';
		}

		/**
		 * Add admin notices.
		 *
		 * @param string $html Notice HTML
		 * @param string $status Notice status
		 * @param bool $paragraph Whether to use paragraph
		 * @param bool $network
		 *
		 * @return void
		 */
		public function add_notice( $html = '', $status = 'error', $paragraph = true, $network = false ) {
			$this->notices[] = [
				'html' 		=> $html,
				'status'	=> $status,
				'paragraph'	=> $paragraph
			];

			add_action( 'admin_notices', [ $this, 'display_notice' ] );

			if ( $network )
				add_action( 'network_admin_notices', [ $this, 'display_notice' ] );
		}

		/**
		 * Print admin notices.
		 *
		 * @return void
		 */
		public function display_notice() {
			$allowed_html = array_merge(
				wp_kses_allowed_html( 'post' ),
				[
					'input'	=> [
						'type'	=> true,
						'name'	=> true,
						'class'	=> true,
						'value'	=> true
					],
					'form'	=> [
						'action'	=> true,
						'method'	=> true
					]
				]
			);

			foreach ( $this->notices as $notice ) {
				echo '
				<div class="' . esc_attr( $notice['status'] ) . '">
					' . ( $notice['paragraph'] ? '<p>' : '' ) . '
					' . wp_kses( $notice['html'], $allowed_html ) . '
					' . ( $notice['paragraph'] ? '</p>' : '' ) . '
				</div>';
			}
		}

		/**
		 * Print admin scripts.
		 *
		 * @return void
		 */
		public function admin_inline_js() {
			if ( ! current_user_can( 'install_plugins' ) )
				return;

			// register and enqueue styles
			wp_register_script( 'pvc-notices', false );
			wp_enqueue_script( 'pvc-notices' );

			// add styles
			wp_add_inline_script( 'pvc-notices', "
				( function( $ ) {
					// ready event
					$( function() {
						// save dismiss state
						$( '.pvc-notice.is-dismissible' ).on( 'click', '.notice-dismiss, .pvc-dismissible-notice', function( e ) {
							if ( e.currentTarget.target !== '_blank' )
								e.preventDefault();

							var notice_action = 'hide';

							if ( e.currentTarget.classList.contains( 'pvc-delay-notice' ) )
								notice_action = 'delay';

							$.post( ajaxurl, {
								action: 'pvc_dismiss_notice',
								notice_action: notice_action,
								url: '" . esc_url_raw( admin_url( 'admin-ajax.php' ) ) . "',
								nonce: '" . esc_attr( wp_create_nonce( 'pvc_dismiss_notice' ) ) . "'
							} );

							$( e.delegateTarget ).slideUp( 'fast' );
						} );
					} );
				} )( jQuery );
			", 'after' );
		}

		/**
		 * Dismiss notice.
		 *
		 * @return void
		 */
		public function dismiss_notice() {
			if ( ! current_user_can( 'install_plugins' ) )
				return;

			if ( isset( $_REQUEST['nonce'] ) && wp_verify_nonce( $_REQUEST['nonce'], 'pvc_dismiss_notice' ) ) {
				$notice_action = empty( $_REQUEST['notice_action'] ) || $_REQUEST['notice_action'] === 'hide' ? 'hide' : sanitize_text_field( $_REQUEST['notice_action'] );

				switch ( $notice_action ) {
					// delay notice
					case 'delay':
						// set delay period to 1 week from now
						$this->options['general'] = array_merge(
							$this->options['general'],
							[
								'update_delay_date'	=> time() + 2 * WEEK_IN_SECONDS
							]
						);
						update_option( 'post_views_counter_settings_general', $this->options['general'] );
						break;

					// hide notice
					default:
						$this->options['general'] = array_merge(
							$this->options['general'],
							[
								'update_notice' => false
							]
						);
						$this->options['general'] = array_merge(
							$this->options['general'],
							[
								'update_delay_date' => 0
							]
						);

						update_option( 'post_views_counter_settings_general', $this->options['general'] );
				}
			}

			exit;
		}

		/**
		 * Plugin activation.
		 *
		 * @global object $wpdb
		 *
		 * @param bool $network
		 *
		 * @return void
		 */
		public function activation( $network ) {
			$activation_failed = false;
			$failure_reason = '';

			// network activation?
			if ( is_multisite() && $network ) {
				global $wpdb;

				if ( $this->visits instanceof Post_Views_Counter_Visits )
					$this->visits->reset_network_schema_migration();

				// get the sites of this network
				$blogs_ids = $this->get_current_network_site_ids();

				foreach ( $blogs_ids as $blog_id ) {
					// change to another site
					switch_to_blog( (int) $blog_id );

					try {
						// Keep network activation on its existing work profile. The bounded
						// network cursor adds and verifies Visits after activation returns.
							$activation_failed = ! $this->activate_site_internal( false, true, $failure_reason );
						} finally {
							restore_current_blog();
						}

						if ( $activation_failed )
							break;
					}

				if ( ! $activation_failed && $this->visits instanceof Post_Views_Counter_Visits )
					$this->visits->schedule_schema_sweep();

			} else
				$activation_failed = ! $this->activate_site_internal( true, true, $failure_reason );

			if ( $activation_failed ) {
				wp_die( esc_html( $this->get_activation_failure_message( $failure_reason ) ) );
			}
		}

		/**
		 * Log bounded recovery diagnostics while the failing site is still current.
		 *
		 * @param string $reason Privacy-safe failure code.
		 * @param bool   $explicit Whether plugin activation was explicitly requested.
		 * @return void
		 */
		private function log_site_activation_failure( $reason, $explicit ) {
			$state = $this->visits instanceof Post_Views_Counter_Visits ? $this->visits->get_state() : [];
			$schema_status = isset( $state['schema']['last_status'] ) ? $state['schema']['last_status'] : 'unknown';

			if ( ! in_array( $schema_status, [ 'not_checked', 'checking', 'ready', 'table_missing', 'column_missing', 'column_add_failed', 'column_incompatible', 'schema_probe_failed' ], true ) )
				$schema_status = 'unknown';

			error_log( sprintf( 'Post Views Counter: %s (reason=%s; schema=%s; site=%d).', $explicit ? 'activation blocked' : 'site initialization incomplete', sanitize_key( $reason ), $schema_status, get_current_blog_id() ) );
		}

		/**
		 * Explain blocked activation without exposing database errors or saved state.
		 *
		 * @param string $reason Privacy-safe failure code.
		 * @return string
		 */
		private function get_activation_failure_message( $reason ) {
			switch ( $reason ) {
				case 'schema_lock_unavailable':
					return __( 'Post Views Counter could not obtain its database migration lock. Wait for other plugin operations to finish and check the server error log before activating again.', 'post-views-counter' );
				case 'state_format_unsupported':
					return __( 'Post Views Counter could not recognize its saved recovery state. Leave the statistics table and plugin options unchanged and contact support.', 'post-views-counter' );
				case 'state_read_failed':
					return __( 'Post Views Counter could not read its saved recovery state. Check database access and the server error log before activating again.', 'post-views-counter' );
				case 'existing_statistics_protected':
					return __( 'Post Views Counter found existing statistics alongside a previous data-deletion marker and stopped activation to protect them. Leave the statistics table and plugin options unchanged and contact support.', 'post-views-counter' );
				case 'schema_migration_failed':
					return __( 'Post Views Counter could not prepare its Visits database column. Check the table structure, database permissions and server error log before activating again.', 'post-views-counter' );
				case 'table_creation_failed':
					return __( 'Post Views Counter could not create its statistics table. Check database permissions and the server error log before activating again.', 'post-views-counter' );
				case 'recovery_table_incompatible':
					return __( 'Post Views Counter found a statistics table whose structure it does not recognize alongside a previous data-deletion marker and stopped activation. Leave the statistics table and plugin options unchanged and contact support.', 'post-views-counter' );
				case 'recovery_table_verification_failed':
					return __( 'Post Views Counter could not verify an empty statistics table for recovery. Leave the statistics table and plugin options unchanged and check the server error log.', 'post-views-counter' );
				default:
					return __( 'Post Views Counter could not safely complete its saved-state recovery. Leave the statistics table and plugin options unchanged and check the server error log.', 'post-views-counter' );
			}
		}

		/**
		 * Single site activation.
		 *
		 * @global object $wpdb
		 *
		 * @return void
		 */
		public function activate_site() {
			$this->activate_site_internal( true, false );
		}

		/**
		 * Activate one site with internal migration control.
		 *
		 * @global object $wpdb
		 *
		 * @param bool   $migrate_visits Whether to add and verify the Visits schema now.
		 * @param bool   $explicit Whether explicit activation may clear a tombstone.
		 * @param string $failure_reason Receives a privacy-safe failure code.
		 * @return bool
		 */
		private function activate_site_internal( $migrate_visits, $explicit = false, &$failure_reason = null ) {
			global $wpdb;
			$charset_collate = $wpdb->get_charset_collate();
			$failure_reason = '';
			$activation_state = false;

			// the evidence of an earlier setup, before anything below writes its own
			$new_site = $this->product_data->is_new_site();

			try {
				$activation_state = $this->visits instanceof Post_Views_Counter_Visits ? $this->visits->prepare_site_activation( $explicit, $failure_reason ) : 'normal';

				if ( $activation_state === false )
					return false;

				// Only create missing tables here; additive migration owns existing columns.
				// Recovery from a deletion marker never drops a table either: rows stored
				// after any emptiness check must survive.
				$created = $wpdb->query( '
				CREATE TABLE IF NOT EXISTS ' . $wpdb->prefix . 'post_views (
					`id` bigint unsigned NOT NULL,
					`type` tinyint(1) unsigned NOT NULL,
					`period` varchar(8) NOT NULL,
					`count` bigint unsigned NOT NULL,
					' . ( $migrate_visits ? '`visits` bigint unsigned NOT NULL DEFAULT 0,' : '' ) . '
					PRIMARY KEY  (type, period, id),
					UNIQUE INDEX id_type_period_count (id, type, period, count) USING BTREE,
					INDEX type_period_count (type, period, count) USING BTREE
				) ' . $charset_collate . ';'
				);

				if ( $created === false ) {
					$failure_reason = 'table_creation_failed';
					return false;
				}

				if ( $activation_state === 'tombstone' ) {
					$wpdb->last_error = '';
					$row_count = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'post_views' );

					if ( $wpdb->last_error !== '' || $row_count === null ) {
						$failure_reason = 'recovery_table_verification_failed';
						return false;
					}

					if ( (int) $row_count !== 0 ) {
						$failure_reason = 'existing_statistics_protected';
						return false;
					}

					if ( ! $this->visits->is_recoverable_table_shape( $wpdb->prefix . 'post_views' ) ) {
						$failure_reason = 'recovery_table_incompatible';
						return false;
					}

					if ( ! $this->visits->complete_site_activation() ) {
						$failure_reason = 'state_recovery_failed';
						return false;
					}
				}

				// Verify the additive Visits schema for single-site activation and
				// newly initialized sites. Network activation defers this work.
				$visits_ready = ! $migrate_visits || ( $this->visits instanceof Post_Views_Counter_Visits && $this->visits->migrate_schema( true ) );

				if ( ! $visits_ready ) {
					$failure_reason = 'schema_migration_failed';

					if ( $explicit )
						return false;
				}

				// add default options
				add_option( 'post_views_counter_settings_general', $this->defaults['general'], null, false );
				add_option( 'post_views_counter_settings_display', $this->defaults['display'], null, false );
				add_option( 'post_views_counter_settings_other', $this->defaults['other'], null, false );
				add_option( 'post_views_counter_settings_emails', $this->get_default_emails_settings(), null, false );
				add_option( 'post_views_counter_version', $this->defaults['version'], null, false );

				if ( $new_site && $visits_ready )
					$this->product_data->start_new_site();

				if ( $migrate_visits && $visits_ready && $this->visits instanceof Post_Views_Counter_Visits )
					$this->visits->refresh_availability( true );

				if ( $this->emails_scheduler instanceof Post_Views_Counter_Emails_Scheduler )
					$this->emails_scheduler->maybe_schedule( get_option( 'post_views_counter_settings_emails', $this->get_default_emails_settings() ) );

				if ( $this->visits instanceof Post_Views_Counter_Visits )
					$this->visits->schedule_schema_sweep();

				return $visits_ready;
			} finally {
				if ( $failure_reason !== '' )
					$this->log_site_activation_failure( $failure_reason, $explicit );

				// Only successful preparation transfers a lease to this caller.
				if ( $activation_state !== false && $this->visits instanceof Post_Views_Counter_Visits )
					$this->visits->finish_site_activation();
			}
		}

		/**
		 * Get emails defaults for new option creation.
		 *
		 * @return array
		 */
		public function get_default_emails_settings() {
			$defaults = $this->defaults['emails'];
			$admin_email = get_option( 'admin_email' );

			if ( is_email( $admin_email ) )
				$defaults['recipient'] = $admin_email;

			return $defaults;
		}

		/**
		 * Get the IDs of the sites in the current network.
		 *
		 * Network activation and deactivation act on the network being operated
		 * on only; another network sharing the sites table is never touched.
		 *
		 * @global object $wpdb
		 *
		 * @return array
		 */
		private function get_current_network_site_ids() {
			global $wpdb;

			return $wpdb->get_col( $wpdb->prepare( 'SELECT blog_id FROM ' . $wpdb->blogs . ' WHERE site_id = %d', get_current_network_id() ) );
		}

		/**
		 * Plugin deactivation.
		 *
		 * @global object $wpdb
		 *
		 * @param bool $network
		 *
		 * @return void
		 */
		public function deactivation( $network ) {
			// network deactivation?
			if ( is_multisite() && $network ) {
				global $wpdb;
				$blocked_deactivation = false;

				// get the sites of this network
				$blogs_ids = $this->get_current_network_site_ids();

				foreach ( $blogs_ids as $blog_id ) {
					$switched = (int) get_current_blog_id() !== (int) $blog_id;

					// Avoid an unnecessary callback-capable switch for the origin site.
					if ( $switched )
						switch_to_blog( (int) $blog_id );

					try {
						// run current site deactivation process
						$deactivation = $this->deactivate_site_internal( true );
						$blocked_deactivation = in_array( $deactivation, [ 'measurement_fence_unlock_failed', 'schema_lease_retry_blocked' ], true );
					} finally {
						// A failed UNLOCK TABLES leaves this connection restricted to the
						// current site's locked tables. restore_current_blog() can dispatch
						// callbacks, so preserve the switched context for request recovery.
						if ( ! $blocked_deactivation && $switched )
							restore_current_blog();
					}

					if ( $blocked_deactivation )
						break;
				}

				if ( ! $blocked_deactivation && $this->visits instanceof Post_Views_Counter_Visits )
					$this->visits->delete_network_state();
			} else
				$this->deactivate_site();
		}

		/**
		 * Single site deactivation.
		 *
		 * @global object $wpdb
		 *
		 * @param bool $multi
		 *
		 * @return void
		 */
		public function deactivate_site( $multi = false ) {
			$this->deactivate_site_internal( $multi );
		}

		/**
		 * Deactivate one site and return an internal failed-unlock signal only to
		 * the network coordinator. The public deactivate_site() API stays void.
		 *
		 * @param bool $multi
		 * @return bool|string
		 */
		private function deactivate_site_internal( $multi = false ) {
			if ( $multi === true ) {
				$options = get_option( 'post_views_counter_settings_other', [] );
				$check = is_array( $options ) && ! empty( $options['deactivation_delete'] );
			} else
				$check = $this->options['other']['deactivation_delete'];

			if ( $check && $this->visits instanceof Post_Views_Counter_Visits ) {
				$deletion = $this->visits->delete_site_state();

				if ( $deletion === 'measurement_fence_unlock_failed' ) {
					// Deactivation is a one-shot lifecycle event. The failed unlock keeps
					// Core's FIFO, tombstone, and schema lease as durable retry obligations;
					// do not move the derived boundary, clear schedules, or publish any acknowledgement.
					error_log( 'Post Views Counter: destructive deactivation stopped because its protected table fence could not be released; retry deactivation after recovery.' );
					return 'measurement_fence_unlock_failed';
				}

				if ( $deletion === 'schema_lease_retry_blocked' ) {
					// A fresh retry cannot safely continue while the failed request's
					// durable schema lease remains unexpired. Keep all lifecycle cleanup
					// and acknowledgement work for the later takeover-capable retry.
					error_log( 'Post Views Counter: destructive deactivation remains blocked by its retained schema lease; retry after lease expiry or takeover.' );
					return 'schema_lease_retry_blocked';
				}

				if ( ! $deletion ) {
					$check = false;
					error_log( 'Post Views Counter: destructive deactivation was skipped because Visit cache state could not be retired safely.' );
				}
			}

			if ( $check ) {
				global $wpdb;
				$table = $wpdb->prefix . 'post_views';
				$wpdb->last_error = '';
				$dropped = $wpdb->query( 'DROP TABLE IF EXISTS ' . $table );
				$remaining = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

				if ( $dropped === false || $wpdb->last_error !== '' || $remaining !== null ) {
					$check = false;
					error_log( 'Post Views Counter: destructive deactivation table cleanup failed; the queue-generation tombstone was retained.' );
				}

				if ( $this->visits instanceof Post_Views_Counter_Visits )
					$this->visits->finish_site_state_deletion();
			}

			if ( ! $check && $this->visits instanceof Post_Views_Counter_Visits )
				$this->visits->suspend_live_visit_writes( 'core_deactivated' );

			if ( $this->emails_scheduler instanceof Post_Views_Counter_Emails_Scheduler )
				$this->emails_scheduler->clear();
			else
				wp_clear_scheduled_hook( 'pvc_weekly_content_summary_send' );

			// delete options if needed
			if ( $check ) {
				// Give a compatible extension client one non-blocking opportunity to
				// release the remote license before Free removes shared settings.
				if ( function_exists( 'Post_Views_Counter_Pro' ) ) {
					$pvcp = Post_Views_Counter_Pro();

					if ( isset( $pvcp->settings ) && method_exists( $pvcp->settings, 'delete_license_state_on_deactivation' ) )
						$pvcp->settings->delete_license_state_on_deactivation();
				}

				// delete options
				delete_option( 'post_views_counter_settings_general' );
				delete_option( 'post_views_counter_settings_display' );
				delete_option( 'post_views_counter_settings_other' );
				delete_option( 'post_views_counter_settings_emails' );
				delete_option( 'post_views_counter_activation_date' );
				delete_option( 'post_views_counter_version' );
				delete_option( Post_Views_Counter_Product_Data::OPTION_NAME );

				// delete transients
				delete_transient( 'post_views_counter_ip_cache' );

			}

			// remove schedule
			wp_clear_scheduled_hook( 'pvc_reset_counts' );
			wp_clear_scheduled_hook( Post_Views_Counter_Usage_Report::HOOK );

			if ( $this->visits instanceof Post_Views_Counter_Visits )
				$this->visits->clear_schema_sweep();

			remove_action( 'pvc_reset_counts', [ $this->cron, 'reset_counts' ] );

			return true;
		}

		/**
		 * Initialize new network site.
		 *
		 * @param object $site
		 *
		 * @return void
		 */
		public function init_new_network_site( $site ) {
			if ( is_multisite() ) {
				// change to another site
				switch_to_blog( $site->blog_id );

				try {
					// run current site activation process
					$this->activate_site_internal( true, false );
				} finally {
					restore_current_blog();
				}
			}
		}

		/**
		 * Load text domain.
		 *
		 * @return void
		 */
		public function load_textdomain() {
			load_plugin_textdomain( 'post-views-counter', false, POST_VIEWS_COUNTER_REL_PATH . '/languages/' );
		}

		/**
		 * Load pluggable template functions.
		 *
		 * @return void
		 */
		public function load_pluggable_functions() {
			include_once( POST_VIEWS_COUNTER_PATH . 'includes/functions.php' );
		}

		/**
		 * Refresh rebuilt settings assets during development, even between version bumps.
		 */
		private function get_settings_asset_version( $path ) {
			if ( ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) || ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
				$file = POST_VIEWS_COUNTER_PATH . $path;
				$modified = is_readable( $file ) ? filemtime( $file ) : false;

				if ( $modified !== false )
					return (string) $modified;
			}

			return $this->defaults['version'];
		}

		/**
		 * Enqueue admin scripts and styles.
		 *
		 * @global string $post_type
		 * @global string $wp_version
		 *
		 * @param string $page
		 *
		 * @return void
		 */
		public function admin_enqueue_scripts( $page ) {
			global $post_type;
			global $wp_version;

			// register styles
			wp_register_style( 'pvc-admin', POST_VIEWS_COUNTER_URL . '/css/admin-settings.css', [], $this->get_settings_asset_version( 'css/admin-settings.css' ) );
			wp_register_style( 'pvc-admin-post-style', POST_VIEWS_COUNTER_URL . '/css/admin-post.css', [], $this->defaults['version'] );

			// register scripts
			wp_register_script( 'pvc-admin-settings', POST_VIEWS_COUNTER_URL . '/js/admin-settings.js', [ 'jquery' ], $this->get_settings_asset_version( 'js/admin-settings.js' ) );
			wp_register_script( 'pvc-admin-post', POST_VIEWS_COUNTER_URL . '/js/admin-post.js', [ 'jquery' ], $this->defaults['version'] );
			wp_register_script( 'pvc-admin-quick-edit', POST_VIEWS_COUNTER_URL . '/js/admin-quick-edit.js', [ 'jquery' ], $this->defaults['version'] );

			// load on pvc settings page
			if ( in_array( $page, [ 'toplevel_page_post-views-counter', 'settings_page_post-views-counter' ], true ) ) {
				wp_enqueue_script( 'pvc-admin-settings' );

				// prepare script data
				$script_data = [
					'statusIconLabels' => [
						'warning' => __( 'Warning', 'post-views-counter' ),
						'error' => __( 'Critical', 'post-views-counter' )
					],
					'resetToDefaults'	=> esc_html__( 'Are you sure you want to reset these settings to defaults?', 'post-views-counter' ),
					'resetViews'		=> esc_html__( 'Are you sure you want to delete all existing data?', 'post-views-counter' ),
					'importViews'		=> esc_html__( 'Are you sure you want to import views now?', 'post-views-counter' ),
					'importSteps' => [
						'action' => 'pvc_import',
						'url' => admin_url( 'admin-ajax.php' ),
						'nonce' => wp_create_nonce( 'pvc_import' ),
						'pollInterval' => 1000,
						'confirm' => __( 'Are you sure you want to import views now?', 'post-views-counter' ),
						'reading' => __( 'Reading:', 'post-views-counter' ),
						'writing' => __( 'Writing…', 'post-views-counter' ),
						'resume' => __( 'Resume', 'post-views-counter' ),
						'discard' => __( 'Discard', 'post-views-counter' ),
						'reference' => __( 'Support reference:', 'post-views-counter' ),
						'error' => __( 'The import could not continue. Check its status before continuing.', 'post-views-counter' ),
						'interrupted' => __( 'The request was interrupted. Check the status before continuing.', 'post-views-counter' ),
						'mayHaveFinished' => __( 'The import may have finished; check the result below before trying again.', 'post-views-counter' )
					],
					'testEmail'			=> [
						'invalidResponse' => esc_html__( 'The test email request did not return a valid response.', 'post-views-counter' ),
						'unexpectedError' => esc_html__( 'The test email request could not be completed. Please try again.', 'post-views-counter' )
					]
				];

				wp_add_inline_script( 'pvc-admin-settings', 'var pvcArgsSettings = ' . wp_json_encode( $script_data ) . ";\n", 'before' );

				wp_enqueue_style( 'pvc-admin' );
			// load on single post page
			} elseif ( $page === 'post.php' || $page === 'post-new.php' ) {
				$post_types = Post_Views_Counter()->options['general']['post_types_count'];

				if ( ! in_array( $post_type, (array) $post_types ) )
					return;

				wp_enqueue_style( 'pvc-admin-post-style' );

			// only enqueue post script in classic editor (not block editor)
			// block editor doesn't have the #post-views metabox that this script targets
			if ( ! function_exists( 'use_block_editor_for_post' ) ) {
				// WP < 5.0, always use classic editor
				wp_enqueue_script( 'pvc-admin-post' );
			} else {
				// get post ID from request
				$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : ( isset( $_POST['post_ID'] ) ? absint( $_POST['post_ID'] ) : 0 );
				
				// check if classic editor is being used
				if ( $post_id && ! use_block_editor_for_post( $post_id ) ) {
					wp_enqueue_script( 'pvc-admin-post' );
				} elseif ( ! $post_id && $page === 'post-new.php' && ! use_block_editor_for_post_type( $post_type ) ) {
					// new post - check if block editor is default for this post type
					wp_enqueue_script( 'pvc-admin-post' );
				}
			}
			// edit post
			} elseif ( $page === 'edit.php' ) {
				$post_types = Post_Views_Counter()->options['general']['post_types_count'];

				if ( ! in_array( $post_type, (array) $post_types ) )
					return;

				wp_enqueue_style( 'pvc-admin-post-style' );

				wp_enqueue_script( 'pvc-admin-quick-edit' );

				// prepare script data
				// Bulk Edit counter writes happen server-side on the native
				// bulk_edit_posts completion hook. No shipped script calls the
				// retained save_bulk_post_views compatibility endpoint, so its
				// nonce is no longer printed.
				$script_data = [
					'wpVersion59'	=> version_compare( $wp_version, '5.9', '>=' )
				];

				wp_add_inline_script( 'pvc-admin-quick-edit', 'var pvcArgsQuickEdit = ' . wp_json_encode( $script_data ) . ";\n", 'before' );
			// widgets
			} elseif ( $page === 'widgets.php' )
				wp_enqueue_script( 'pvc-admin-widgets', POST_VIEWS_COUNTER_URL . '/js/admin-widgets.js', [ 'jquery' ], $this->defaults['version'] );
			// media
			elseif ( $page === 'upload.php' )
				wp_enqueue_style( 'pvc-admin-post-style' );
		}

		/**
		 * Load admin menu icon and badge styles inline.
		 *
		 * @return void
		 */
		public function admin_print_styles() {
			echo '
			<style>
				#adminmenu #toplevel_page_post-views-counter .wp-menu-image {
					background-size: 18px;
				}
				.toplevel_page_post-views-counter .pvc-admin-menu-new,
				.settings_page_post-views-counter .pvc-admin-menu-new {
					font-size: 10px;
					vertical-align: super;
					color: #ffc107;
				}
			</style>
			';
		}

		/**
		 * Normalize the Count Interval option to canonical hours.
		 *
		 * @param mixed $time_between_counts
		 * @param array $default_interval
		 *
		 * @return array
		 */
		public function normalize_time_between_counts( $time_between_counts, $default_interval = [] ) {
			$default_number = isset( $default_interval['number'] ) ? (int) $default_interval['number'] : (int) $this->defaults['general']['time_between_counts']['number'];
			$default_interval = [
				'number'	=> $default_number,
				'type'		=> 'hours'
			];

			if ( ! is_array( $time_between_counts ) )
				return $default_interval;

			if ( ! isset( $time_between_counts['number'], $time_between_counts['type'] ) || ! is_scalar( $time_between_counts['number'] ) || ! is_scalar( $time_between_counts['type'] ) )
				return $default_interval;

			$number = (int) $time_between_counts['number'];
			$type = sanitize_key( (string) $time_between_counts['type'] );

			switch ( $type ) {
				case 'minutes':
					$hours = (int) ( $number / 60 );
					break;
				case 'hours':
					$hours = $number;
					break;
				case 'days':
					$hours = $number * 24;
					break;
				case 'weeks':
					$hours = $number * 168;
					break;
				case 'months':
					$hours = $number * 720;
					break;
				case 'years':
					$hours = $number * 24 * 365;
					break;
				default:
					return $default_interval;
			}

			return [
				'number'	=> max( 0, min( 720, (int) $hours ) ),
				'type'		=> 'hours'
			];
		}

		/**
		 * Get the preferred admin menu position.
		 *
		 * @return string
		 */
		public function get_menu_position() {
			$position = isset( $this->options['display']['menu_position'] ) ? $this->options['display']['menu_position'] : '';

			if ( in_array( $position, [ 'top', 'sub' ], true ) )
				return $position;

			if ( isset( $this->options['other']['menu_position'] ) && in_array( $this->options['other']['menu_position'], [ 'top', 'sub' ], true ) )
				return $this->options['other']['menu_position'];

			return 'top';
		}

		/**
		 * Add link to Settings page.
		 *
		 * @param array $links
		 *
		 * @return array
		 */
		public function plugin_settings_link( $links ) {
			if ( ! current_user_can( 'manage_options' ) )
				return $links;

			// submenu?
			if ( $this->get_menu_position() === 'sub' )
				$url = admin_url( 'options-general.php?page=post-views-counter' );
			// topmenu?
			else
				$url = admin_url( 'admin.php?page=post-views-counter' );

			array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url_raw( $url ), esc_html__( 'Settings', 'post-views-counter' ) ) );

			return $links;
		}
	}
}

/**
 * Initialize Post Views Counter.
 *
 * @return object
 */
function Post_Views_Counter() {
	static $instance;

	// first call to instance() initializes the plugin
	if ( $instance === null || ! ( $instance instanceof Post_Views_Counter ) )
		$instance = Post_Views_Counter::instance();

	return $instance;
}

Post_Views_Counter();
