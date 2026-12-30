<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

require_once __DIR__ . '/class-import-site-lock.php';
require_once __DIR__ . '/class-import-steps.php';

/**
 * Post_Views_Counter_Import class.
 *
 * @class Post_Views_Counter_Import
 */
class Post_Views_Counter_Import {
	const SOURCE_BATCH_SIZE = 250;
	const DESTINATION_CHUNK_SIZE = 500;
	const MAX_SOURCE_BATCHES = 100000;

	/**
	 * Import providers registry.
	 *
	 * @var array
	 */
	private $import_providers = [];
	private $runtime;
	private $writer;
	private $steps;
	private $custom_meta_key;
	private $wp_postviews;
	private $statify;
	private $page_views_count;
	private $visitor_traffic;
	private $wp_stats_manager;
	private $koko_analytics;
	private $import_strategies = null;
	private $default_import_strategy = 'merge';

	/**
	 * Whether providers have been initialized.
	 *
	 * @var bool
	 */
	private $import_providers_initialized = false;

	/**
	 * Class constructor.
	 *
	 * @return void
	 */
	public function __construct() {
		$this->initialize_helpers();
		add_action( 'wp_ajax_pvc_import', [ $this, 'ajax_import' ] );
		// register import providers after translations are available
		add_action( 'init', [ $this, 'initialize_import_providers' ], 5 );
	}

	// Rebind helpers to the clone while preserving the original shallow-copy state.
	public function __clone() {
		$runtime = $this->runtime;
		$this->initialize_helpers();
		$this->runtime->import_provider_labels = $runtime->import_provider_labels;
		$this->runtime->statify_post_cache = $runtime->statify_post_cache;
		$this->runtime->import_diagnostics = $runtime->import_diagnostics;
	}

	private function initialize_helpers() {
		$this->runtime = new Post_Views_Counter_Import_Runtime( $this );
		$this->writer = new Post_Views_Counter_Import_Writer( $this, $this->runtime );
		$this->steps = new Post_Views_Counter_Import_Steps( $this );
		$this->custom_meta_key = new Post_Views_Counter_Import_Provider_Custom_Meta_Key( $this, $this->runtime, $this->writer );
		$this->wp_postviews = new Post_Views_Counter_Import_Provider_Wp_Postviews( $this, $this->runtime, $this->writer );
		$this->statify = new Post_Views_Counter_Import_Provider_Statify( $this, $this->runtime, $this->writer );
		$this->page_views_count = new Post_Views_Counter_Import_Provider_Page_Views_Count( $this, $this->runtime, $this->writer );
		$this->visitor_traffic = new Post_Views_Counter_Import_Provider_Visitor_Traffic( $this, $this->runtime, $this->writer );
		$this->wp_stats_manager = new Post_Views_Counter_Import_Provider_Wp_Stats_Manager( $this, $this->runtime, $this->writer );
		$this->koko_analytics = new Post_Views_Counter_Import_Provider_Koko_Analytics( $this, $this->runtime, $this->writer );
	}

	/** Return the import's state and step service. */
	public function steps() {
		return $this->steps;
	}

	/** Guard the import endpoint before reading or changing state. */
	public function ajax_import() {
		if ( ! check_ajax_referer( 'pvc_import', 'nonce', false ) || ! current_user_can( apply_filters( 'pvc_settings_capability', 'manage_options' ) ) )
			return wp_send_json_error( [ 'code' => 'pvc_forbidden' ], 403 );

		wp_send_json_success( $this->build_import_response( wp_unslash( $_POST ) ) );
	}

	/** Dispatch a validated request to the stepped import service. */
	public function build_import_response( $input ) {
		$operation = isset( $input['operation'] ) && is_string( $input['operation'] ) ? $input['operation'] : '';
		if ( ! in_array( $operation, [ 'start', 'step', 'status', 'discard', 'write' ], true ) )
			return $this->import_response( [ 'code' => 'invalid_request' ] );

		$id = isset( $input['import_id'] ) && $input['import_id'] !== '' ? $input['import_id'] : null;
		$revision = isset( $input['revision'] ) && $input['revision'] !== '' ? $input['revision'] : null;
		if ( $operation !== 'status' ) {
			if ( $id !== null && ( ! is_string( $id ) || ! preg_match( '/^[0-9a-f]{32}$/D', $id ) ) )
				return $this->import_response( [ 'code' => 'invalid_import_id' ] );
			if ( ( $id === null ) !== ( $revision === null ) || ( ! in_array( $operation, [ 'start', 'discard' ], true ) && $id === null ) )
				return $this->import_response( [ 'code' => 'invalid_request' ] );
			if ( $revision !== null ) {
				if ( ! is_scalar( $revision ) || ! preg_match( '/^(0|[1-9][0-9]*)$/D', (string) $revision ) || filter_var( (string) $revision, FILTER_VALIDATE_INT ) === false )
					return $this->import_response( [ 'code' => 'invalid_request' ] );
				$revision = (int) $revision;
			}
		}

		switch ( $operation ) {
			case 'start':
				foreach ( [ 'mode', 'provider', 'strategy', 'page_token' ] as $field ) {
					if ( ! isset( $input[ $field ] ) || ! is_string( $input[ $field ] ) )
						return $this->import_response( [ 'code' => 'invalid_request' ] );
				}
				if ( isset( $input['inputs'] ) && ! is_array( $input['inputs'] ) )
					return $this->import_response( [ 'code' => 'invalid_request' ] );
				global $wpdb;
				$blog_id = get_current_blog_id();
				$options_table = $wpdb->options;
				$destination = $wpdb->prefix . 'post_views';
				$route = 'single';
				$provider_slug = sanitize_key( $input['provider'] );
				$provider = $this->get_provider( $provider_slug );
				// These readers do not check their source is available: an unavailable source takes the single route, which refuses it as the form does.
				$available = ! in_array( $provider_slug, [ 'custom_meta_key', 'wp_postviews', 'statify' ], true ) || ( $provider && isset( $provider['is_available'] ) && is_callable( $provider['is_available'] ) && call_user_func( $provider['is_available'] ) );
				// Statify with a mapping callback keeps request-local data, so it stays on one request.
				if ( in_array( $provider_slug, [ 'wp_stats_manager', 'visitor_traffic', 'koko_analytics', 'custom_meta_key', 'wp_postviews', 'page_views_count', 'statify' ], true ) && $available && ( $provider_slug !== 'statify' || ! self::statify_has_mapping_callbacks() ) && has_filter( 'pvc_import_provider_query' ) === false &&
					$this->import_table_is_innodb( $options_table ) && $this->import_table_is_innodb( $destination ) )
					$route = 'stepped';
				if ( get_current_blog_id() !== $blog_id || $wpdb->options !== $options_table || $wpdb->prefix . 'post_views' !== $destination )
					return $this->import_response( [ 'code' => 'site_changed' ] );
				$strategy = sanitize_key( $input['strategy'] );
				if ( get_current_blog_id() !== $blog_id || $wpdb->options !== $options_table || $wpdb->prefix . 'post_views' !== $destination )
					return $this->import_response( [ 'code' => 'site_changed' ] );
				$result = $this->steps->start( $input['mode'], $input['provider'], $strategy, isset( $input['inputs'] ) ? $input['inputs'] : [], $input['page_token'], $id, $revision, $route );
				break;
			case 'step':
				$result = $this->steps->step( $id, $revision );
				break;
			case 'write':
				$result = $this->steps->write( $id, $revision );
				break;
			case 'discard':
				$result = $this->steps->discard( $id, $revision );
				break;
			default:
				$result = $this->steps->status();
		}

		return $this->import_response( $result );
	}

	/** Statify mapping extensions may retain data only for the current request. */
	public static function statify_has_mapping_callbacks() {
		return has_filter( 'pvc_import_map_target_to_content' ) !== false || has_filter( 'pvc_import_handle_non_post_row' ) !== false;
	}

	/** A failed or ambiguous engine probe never admits stepped imports. */
	private function import_table_is_innodb( $table ) {
		global $wpdb;
		$sql = $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) );
		if ( $wpdb->query( $sql ) === false )
			return false;
		$row = isset( $wpdb->last_result[0] ) ? $wpdb->last_result[0] : null;
		return is_object( $row ) && isset( $row->Name, $row->Engine ) && $row->Name === $table && strtolower( $row->Engine ) === 'innodb';
	}

	/** Expose only the progress fields and a safe notice, retaining service codes. */
	private function import_response( $result ) {
		$code = $result['code'];
		$state = isset( $result['state'] ) && is_array( $result['state'] ) ? $result['state'] : null;
		$phase = $state ? $state['phase'] : null;
		if ( $code === 'ok' && $phase === 'failed' && $state['route'] === 'stepped' && isset( $state['result']['error_code'] ) )
			$code = $state['result']['error_code'];
		$notice = '';
		if ( $phase === 'failed' && isset( $state['result']['message'] ) && is_string( $state['result']['message'] ) ) {
			$notice = $state['result']['message'];
		} elseif ( $code === 'single_outcome_unknown' && isset( $result['mode'] ) && $result['mode'] === 'import' ) {
			$notice = __( 'The import outcome is unknown. Views may already have been written. Do not run the import again blindly; check the original site before continuing.', 'post-views-counter' );
		} elseif ( $code === 'strategy_unavailable' ) {
			$notice = __( 'The selected import strategy is not available. Choose an available strategy and start a new import.', 'post-views-counter' );
		} elseif ( $code !== 'ok' ) {
			$notice = in_array( $code, [ 'single_outcome_unknown', 'site_changed', 'transaction_connection_changed', 'transaction_commit_uncertain', 'lock_lost', 'cache_cleanup_failed' ], true )
				? __( 'The import outcome is unknown. Check its status in a new request on the original site before continuing.', 'post-views-counter' )
				: __( 'The import could not continue. Check its status before continuing.', 'post-views-counter' );
		} elseif ( $state && isset( $state['result']['message'] ) && is_string( $state['result']['message'] ) ) {
			$notice = $state['result']['message'];
		} elseif ( $state && $phase === 'reading' && $state['route'] === 'stepped' && $state['provider'] === 'koko_analytics' ) {
			$notice = sprintf( __( 'Dates read: %1$d of %2$d.', 'post-views-counter' ), $state['cursor']['dates_done'], $state['snapshot']['dates'] );
		} elseif ( $state && $phase === 'reading' && $state['route'] === 'stepped' && $state['provider'] === 'visitor_traffic' ) {
			$notice = $state['cursor']['phase'] === 'days'
				? sprintf( __( 'Days read: %1$d of %2$d.', 'post-views-counter' ), $state['cursor']['days_done'], $state['snapshot']['days'] )
				: __( 'Reading title totals.', 'post-views-counter' );
		}

		return [
			'import_id' => $state ? $state['import_id'] : null,
			'revision' => $state ? $state['revision'] : null,
			'phase' => $phase,
			'progress' => $state ? $state['progress'] : null,
			'next' => $code === 'ok' && $phase === 'reading' && ( in_array( $state['provider'], [ 'visitor_traffic', 'koko_analytics', 'page_views_count', 'statify' ], true ) ? $state['cursor']['phase'] !== 'done' : $state['cursor'] < $state['snapshot'] ) ? 'step' : ( $code === 'ok' && $phase === 'ready_to_write' ? 'write' : 'none' ),
			'notice' => esc_html( $notice ),
			'code' => $code
		];
	}

	/** Writer used by the locked step service. */
	public function stepped_writer() {
		return $this->writer;
	}

	/** Reader used only by the locked meta-key step service. */
	public function meta_reader() {
		require_once __DIR__ . '/class-import-meta-reader.php';
		return new Post_Views_Counter_Import_Meta_Reader( $this->runtime );
	}

	/** Reader used only by the locked Statify step service. */
	public function statify_reader() {
		require_once __DIR__ . '/class-import-statify-reader.php';
		return new Post_Views_Counter_Import_Statify_Reader( $this->runtime );
	}

	/** Reader used only by the locked Page Views Count step service. */
	public function page_views_count_reader() {
		require_once __DIR__ . '/class-import-page-views-count-reader.php';
		return new Post_Views_Counter_Import_Page_Views_Count_Reader( $this->runtime );
	}

	/** Reader used only by the locked Koko Analytics step service. */
	public function koko_analytics_reader() {
		require_once __DIR__ . '/class-import-koko-analytics-reader.php';
		return new Post_Views_Counter_Import_Koko_Analytics_Reader( $this->runtime );
	}

	/** Reader used only by the locked Visitor Traffic step service. */
	public function visitor_traffic_reader() {
		require_once __DIR__ . '/class-import-visitor-traffic-reader.php';
		return new Post_Views_Counter_Import_Visitor_Traffic_Reader( $this->runtime );
	}

	/** Reader used by the locked step service. */
	public function wp_stats_manager_reader() {
		require_once __DIR__ . '/class-import-wp-stats-manager-reader.php';
		return new Post_Views_Counter_Import_Wp_Stats_Manager_Reader( $this, $this->runtime, $this->wp_stats_manager );
	}

	/**
	 * Initialize import providers.
	 *
	 * @return void
	 */
	public function initialize_import_providers() {
		if ( $this->import_providers_initialized )
			return;

		$this->register_import_providers();
		$this->import_providers_initialized = true;
	}

	/**
	 * Register import providers.
	 *
	 * @return void
	 */
	private function register_import_providers() {
		// custom meta key provider (always available)
		$this->import_providers['custom_meta_key'] = [
			'slug'			=> 'custom_meta_key',
			'label'			=> __( 'Custom Meta Key', 'post-views-counter' ),
			'supports'		=> [ 'total', 'post_types' ],
			'is_available'	=> '__return_true',
			'render'		=> [ $this, 'render_provider_custom_meta_key' ],
			'sanitize'		=> [ $this, 'sanitize_provider_custom_meta_key' ],
			'analyse'		=> [ $this, 'analyse_provider_custom_meta_key' ],
			'import'		=> [ $this, 'import_provider_custom_meta_key' ]
		];

		// wp-postviews provider (conditional)
		$this->import_providers['wp_postviews'] = [
			'slug'			=> 'wp_postviews',
			'label'			=> 'WP-PostViews',
			'supports'		=> [ 'total', 'post_types' ],
			'is_available'	=> [ $this, 'is_wp_postviews_available' ],
			'render'		=> [ $this, 'render_provider_wp_postviews' ],
			'sanitize'		=> [ $this, 'sanitize_provider_wp_postviews' ],
			'analyse'		=> [ $this, 'analyse_provider_wp_postviews' ],
			'import'		=> [ $this, 'import_provider_wp_postviews' ]
		];

		// statify provider (conditional)
		$this->import_providers['statify'] = [
			'slug'			=> 'statify',
			'label'			=> 'Statify',
			'supports'		=> [ 'total', 'yearly', 'monthly', 'weekly', 'daily', 'post_types' ],
			'is_available'	=> [ $this, 'is_statify_available' ],
			'render'		=> [ $this, 'render_provider_statify' ],
			'sanitize'		=> [ $this, 'sanitize_provider_statify' ],
			'analyse'		=> [ $this, 'analyse_provider_statify' ],
			'import'		=> [ $this, 'import_provider_statify' ]
		];

		// page views count provider (conditional)
		$this->import_providers['page_views_count'] = [
			'slug'			=> 'page_views_count',
			'label'			=> 'Page Views Count',
			'supports'		=> [ 'total', 'yearly', 'monthly', 'weekly', 'daily', 'post_types' ],
			'is_available'	=> [ $this, 'is_page_views_count_available' ],
			'render'		=> [ $this, 'render_provider_page_views_count' ],
			'sanitize'		=> [ $this, 'sanitize_provider_page_views_count' ],
			'analyse'		=> [ $this, 'analyse_provider_page_views_count' ],
			'import'		=> [ $this, 'import_provider_page_views_count' ]
		];

		$this->import_providers['koko_analytics'] = [
			'slug' => 'koko_analytics',
			'label' => 'Koko Analytics',
			'supports' => [ 'total', 'yearly', 'monthly', 'weekly', 'daily', 'post_types' ],
			'is_available' => [ $this, 'is_koko_analytics_available' ],
			'render' => [ $this, 'render_provider_koko_analytics' ],
			'sanitize' => [ $this, 'sanitize_provider_koko_analytics' ],
			'analyse' => [ $this, 'analyse_provider_koko_analytics' ],
			'import' => [ $this, 'import_provider_koko_analytics' ]
		];

		$this->import_providers['visitor_traffic'] = [
			'slug' => 'visitor_traffic',
			'label' => 'Visitor Traffic Real Time Statistics',
			'supports' => [ 'total', 'yearly', 'monthly', 'weekly', 'daily', 'post_types' ],
			'is_available' => [ $this, 'is_visitor_traffic_available' ],
			'render' => [ $this, 'render_provider_visitor_traffic' ],
			'sanitize' => [ $this, 'sanitize_provider_visitor_traffic' ],
			'analyse' => [ $this, 'analyse_provider_visitor_traffic' ],
			'import' => [ $this, 'import_provider_visitor_traffic' ]
		];

		$this->import_providers['wp_stats_manager'] = [
			'slug' => 'wp_stats_manager',
			'label' => 'WP Visitor Statistics (WP Stats Manager)',
			'supports' => [ 'total', 'yearly', 'monthly', 'weekly', 'daily', 'post_types' ],
			'is_available' => [ $this, 'is_wp_stats_manager_available' ],
			'render' => [ $this, 'render_provider_wp_stats_manager' ],
			'sanitize' => [ $this, 'sanitize_provider_wp_stats_manager' ],
			'analyse' => [ $this, 'analyse_provider_wp_stats_manager' ],
			'import' => [ $this, 'import_provider_wp_stats_manager' ]
		];

		// allow extensions to register additional providers without overriding core ones
		$additional_providers = apply_filters( 'pvc_import_providers', [] );

		if ( is_array( $additional_providers ) ) {
			foreach ( $additional_providers as $slug => $provider ) {
				if ( ! is_string( $slug ) || $slug === '' || ! is_array( $provider ) || isset( $this->import_providers[ $slug ] ) ) {
					continue;
				}

				$this->import_providers[ $slug ] = $provider;
			}
		}

		// ensure third-party providers have default supports
		foreach ( $this->import_providers as $slug => $provider ) {
			if ( ! isset( $provider['supports'] ) || ! is_array( $provider['supports'] ) ) {
				$this->import_providers[ $slug ]['supports'] = [ 'total', 'post_types' ];
			}
		}

		foreach ( $this->import_providers as $slug => $provider ) {
			$this->runtime->import_provider_labels[ $slug ] = isset( $provider['label'] ) ? $provider['label'] : $slug;
		}
	}

	/**
	 * Ensure import providers are loaded.
	 *
	 * @return void
	 */
	private function ensure_import_providers_loaded() {
		if ( ! $this->import_providers_initialized && did_action( 'init' ) )
			$this->initialize_import_providers();
	}

	/**
	 * Get all import providers.
	 *
	 * @return array
	 */
	public function get_all_providers() {
		$this->ensure_import_providers_loaded();
		return $this->import_providers;
	}

	/**
	 * Get available import providers.
	 *
	 * @return array
	 */
	public function get_available_providers() {
		$this->ensure_import_providers_loaded();

		$available = [];

		foreach ( $this->import_providers as $slug => $provider ) {
			if ( isset( $provider['is_available'] ) && is_callable( $provider['is_available'] ) && call_user_func( $provider['is_available'] ) ) {
				$available[$slug] = $provider;
			}
		}

		return $available;
	}

	/**
	 * Get a specific provider.
	 *
	 * @param string $slug
	 * @return array|null
	 */
	public function get_provider( $slug ) {
		$this->ensure_import_providers_loaded();
		return isset( $this->import_providers[$slug] ) ? $this->import_providers[$slug] : null;
	}

	/**
	 * Get supports for a specific provider.
	 *
	 * @param string $slug
	 * @return array
	 */
	public function get_provider_supports( $slug ) {
		$provider = $this->get_provider( $slug );
		$supports = $provider && isset( $provider['supports'] ) ? $provider['supports'] : [];
		return apply_filters( 'pvc_import_provider_supports', $supports, $slug );
	}

	/**
	 * Get registered import strategies.
	 *
	 * @return array
	 */
	public function get_import_strategies() {
		if ( $this->import_strategies === null ) {
			$this->import_strategies = [
				'override' => [
					'label' => __( 'Override existing views', 'post-views-counter' ),
					'description' => __( 'Replace stored counts with the imported values.', 'post-views-counter' ),
					'pro_only' => false,
					'enabled' => true
				],
				'merge' => [
					'label' => __( 'Merge with existing views', 'post-views-counter' ),
					'description' => __( 'Add imported counts on top of the existing values.', 'post-views-counter' ),
					'pro_only' => false,
					'enabled' => true
				],
				'skip_existing' => [
					'label' => __( 'Skip Existing', 'post-views-counter' ),
					'description' => __( 'Only import data when the target record does not exist yet.', 'post-views-counter' ),
					'pro_only' => true,
					'enabled' => false
				],
				'keep_higher_count' => [
					'label' => __( 'Keep Higher Count', 'post-views-counter' ),
					'description' => __( 'Keep whichever value is higher when comparing imported and stored counts.', 'post-views-counter' ),
					'pro_only' => true,
					'enabled' => false
				],
				'fill_empty_only' => [
					'label' => __( 'Fill Empty Counts', 'post-views-counter' ),
					'description' => __( 'Only import data for posts or periods that currently store zero views.', 'post-views-counter' ),
					'pro_only' => true,
					'enabled' => false
				]
			];

			/**
			 * Filter the available import strategies.
			 *
			 * @since 1.5.10
			 *
			 * @param array $strategies Strategy definitions.
			 * @param Post_Views_Counter_Import $importer Import handler instance.
			 */
			$this->import_strategies = apply_filters( 'pvc_import_strategies', $this->import_strategies, $this );
		}

		return $this->import_strategies;
	}

	/**
	 * Get default import strategy.
	 *
	 * @return string
	 */
	public function get_default_strategy() {
		return $this->default_import_strategy;
	}

	/**
	 * Normalize import strategy against current availability.
	 *
	 * @param string $strategy
	 * @return string
	 */
	public function normalize_strategy( $strategy ) {
		$strategy = sanitize_key( $strategy );

		if ( $this->is_strategy_enabled( $strategy ) ) {
			return $strategy;
		}

		return $this->get_default_strategy();
	}

	/**
	 * Check if a strategy can be used in the current environment.
	 *
	 * @param string $strategy
	 * @return bool
	 */
	public function is_strategy_enabled( $strategy ) {
		$strategy = sanitize_key( $strategy );
		$definition = $this->get_strategy_definition( $strategy );

		if ( $definition === null ) {
			return false;
		}

		if ( array_key_exists( 'enabled', $definition ) ) {
			return (bool) $definition['enabled'];
		}

		// Preserve the pre-1.7.15 contract for filtered definitions that expose
		// only the legacy premium badge/availability flag.
		if ( ! empty( $definition['pro_only'] ) ) {
			return class_exists( 'Post_Views_Counter_Pro' );
		}

		return true;
	}

	/**
	 * Get strategy definition.
	 *
	 * @param string $strategy
	 * @return array|null
	 */
	private function get_strategy_definition( $strategy ) {
		$strategy = sanitize_key( $strategy );
		$strategies = $this->get_import_strategies();

		return isset( $strategies[ $strategy ] ) ? $strategies[ $strategy ] : null;
	}

	/**
	 * Handle manual import/analyse action.
	 *
	 * @param array $request
	 * @return array
	 */
	public function handle_manual_action( $request ) {
		// get provider selection
		$provider_slug = isset( $request['pvc_import_provider'] ) ? sanitize_key( $request['pvc_import_provider'] ) : 'custom_meta_key';

		// get import strategy and validate
		$strategy = isset( $request['pvc_import_strategy'] ) && is_string( $request['pvc_import_strategy'] ) ? sanitize_key( $request['pvc_import_strategy'] ) : '';
		if ( $strategy === '' || ! $this->is_strategy_enabled( $strategy ) ) {
			return [
				'success' => false,
				'error_code' => 'strategy_unavailable',
				'message' => __( 'The selected import strategy is not available. Choose an available strategy and start a new import.', 'post-views-counter' ),
				'type' => 'error'
			];
		}

		// get provider inputs
		$provider_inputs = isset( $request['pvc_import_provider_inputs'] ) ? $request['pvc_import_provider_inputs'] : [];

		// get available providers
		$providers = $this->get_available_providers();

		// validate provider exists
		if ( ! isset( $providers[$provider_slug] ) ) {
			return [
				'success' => false,
				'message' => __( 'Invalid import provider selected.', 'post-views-counter' ),
				'type' => 'error'
			];
		}

		$provider = $providers[$provider_slug];
		$mode = isset( $request['post_views_counter_analyse_views'] ) ? 'analyze' : ( isset( $request['post_views_counter_import_views'] ) ? 'import' : '' );
		$callback = $mode === 'analyze' ? 'analyse' : $mode;
		if ( ! isset( $provider['sanitize'] ) || ! is_callable( $provider['sanitize'] ) || ( $callback !== '' && ( ! isset( $provider[$callback] ) || ! is_callable( $provider[$callback] ) ) ) ) {
			return [
				'success' => false,
				'message' => __( 'This import source cannot run that action.', 'post-views-counter' ),
				'type' => 'error'
			];
		}

		// sanitize provider inputs
		$sanitized_inputs = [];
		if ( is_callable( $provider['sanitize'] ) ) {
			$sanitized_inputs = call_user_func( $provider['sanitize'], $provider_inputs );
		}

		// get main instance
		$pvc = Post_Views_Counter();

		// preserve existing provider settings, only update current provider
		$existing_settings = isset( $pvc->options['other']['import_provider_settings'] ) ? $pvc->options['other']['import_provider_settings'] : [];

		$provider_settings = array_merge(
			$existing_settings,
			[
				'provider' => $provider_slug,
				'strategy' => $strategy,
				$provider_slug => $sanitized_inputs
			]
		);

		$result = [];

		if ( $mode !== '' && $provider_slug !== 'statify' ) {
			/**
			 * Fires before an import provider operation starts.
			 *
			 * @since 1.7.15
			 *
			 * @param array $context Operation mode, provider slug and normalized strategy.
			 * @param Post_Views_Counter_Import $importer Import handler instance.
			 */
			do_action( 'pvc_import_before_provider', [
				'mode' => $mode,
				'provider' => $provider_slug,
				'strategy' => $strategy
			], $this );
		}

		// handle analyse
		if ( isset( $request['post_views_counter_analyse_views'] ) ) {
			if ( is_callable( $provider['analyse'] ) ) {
				$analyse_result = call_user_func( $provider['analyse'], $sanitized_inputs );

					if ( isset( $analyse_result['message'] ) ) {
						$result = [
							'success' => ! isset( $analyse_result['type'] ) || $analyse_result['type'] !== 'error',
							'message' => $analyse_result['message'],
							'type' => isset( $analyse_result['type'] ) ? $analyse_result['type'] : 'updated',
							'provider_settings' => $provider_settings
						];

						if ( isset( $analyse_result['error_code'] ) ) {
							$result['error_code'] = sanitize_key( $analyse_result['error_code'] );
						}
					}
			}
		// handle import
		} elseif ( isset( $request['post_views_counter_import_views'] ) ) {
			if ( is_callable( $provider['import'] ) ) {
				$import_result = call_user_func( $provider['import'], $sanitized_inputs, $strategy );

					if ( isset( $import_result['success'] ) && $import_result['success'] ) {
						$result = [
							'success' => true,
							'message' => $import_result['message'],
							'type' => isset( $import_result['type'] ) ? $import_result['type'] : 'updated',
							'provider_settings' => $provider_settings
						];
					} else if ( isset( $import_result['message'] ) ) {
						$result = [
							'success' => false,
							'message' => $import_result['message'],
							'type' => isset( $import_result['type'] ) ? $import_result['type'] : ( isset( $import_result['success'] ) && ! $import_result['success'] ? 'updated' : 'error' ),
							'provider_settings' => $provider_settings
						];
					}

					if ( isset( $import_result['error_code'] ) ) {
						$result['error_code'] = sanitize_key( $import_result['error_code'] );
					}
			}
		}

		return $result;
	}

	/**
	 * Prepare provider settings from request.
	 *
	 * @param array $request
	 * @return array
	 */
	public function prepare_provider_settings_from_request( $request ) {
		// get existing provider settings or initialize
		$pvc = Post_Views_Counter();
		$existing_settings = isset( $pvc->options['other']['import_provider_settings'] ) ? $pvc->options['other']['import_provider_settings'] : [];

		// check if provider inputs were submitted
		if ( isset( $request['pvc_import_provider'], $request['pvc_import_provider_inputs'], $request['pvc_import_strategy'] ) ) {
			$provider_slug = sanitize_key( $request['pvc_import_provider'] );
			$provider_inputs = $request['pvc_import_provider_inputs'];
			$strategy = $this->normalize_strategy( $request['pvc_import_strategy'] );

			// get available providers
			$providers = $this->get_available_providers();

			// validate provider exists
			if ( isset( $providers[$provider_slug], $providers[$provider_slug]['sanitize'] ) && is_callable( $providers[$provider_slug]['sanitize'] ) ) {
				$provider = $providers[$provider_slug];

				// sanitize provider inputs
				$sanitized_inputs = [];
				if ( is_callable( $provider['sanitize'] ) ) {
					$sanitized_inputs = call_user_func( $provider['sanitize'], $provider_inputs );
				}

				// update provider settings
				return array_merge(
					$existing_settings,
					[
						'provider' => $provider_slug,
						'strategy' => $strategy,
						$provider_slug => $sanitized_inputs
					]
				);
			}
		}

		// preserve existing settings if not changed
		return $existing_settings;
	}

	/**
	 * Check if WP-PostViews is available.
	 *
	 * @return bool
	 */
	public function is_wp_postviews_available() {
		return $this->wp_postviews->is_wp_postviews_available();
	}

	/**
	 * Render custom meta key provider fields.
	 *
	 * @return string
	 */
	public function render_provider_custom_meta_key() {
		return $this->custom_meta_key->render_provider_custom_meta_key();
	}

	/**
	 * Sanitize custom meta key provider inputs.
	 *
	 * @param array $inputs
	 * @return array
	 */
	public function sanitize_provider_custom_meta_key( $inputs ) {
		return $this->custom_meta_key->sanitize_provider_custom_meta_key( $inputs );
	}

	/**
	 * Analyse custom meta key provider.
	 *
	 * @global object $wpdb
	 *
	 * @param array $inputs
	 * @return array
	 */
	public function analyse_provider_custom_meta_key( $inputs ) {
		return $this->custom_meta_key->analyse_provider_custom_meta_key( $inputs );
	}

	/**
	 * Import custom meta key provider.
	 *
	 * @global object $wpdb
	 *
	 * @param array $inputs
	 * @param string $strategy
	 * @return array
	 */
	public function import_provider_custom_meta_key( $inputs, $strategy ) {
		return $this->custom_meta_key->import_provider_custom_meta_key( $inputs, $strategy );
	}

	/**
	 * Render WP-PostViews provider fields.
	 *
	 * @return string
	 */
	public function render_provider_wp_postviews() {
		return $this->wp_postviews->render_provider_wp_postviews();
	}

	/**
	 * Sanitize WP-PostViews provider inputs.
	 *
	 * @param array $inputs
	 * @return array
	 */
	public function sanitize_provider_wp_postviews( $inputs ) {
		return $this->wp_postviews->sanitize_provider_wp_postviews( $inputs );
	}

	/**
	 * Analyse WP-PostViews provider.
	 *
	 * @global object $wpdb
	 *
	 * @param array $inputs
	 * @return array
	 */
	public function analyse_provider_wp_postviews( $inputs ) {
		return $this->wp_postviews->analyse_provider_wp_postviews( $inputs );
	}

	/**
	 * Import WP-PostViews provider.
	 *
	 * @global object $wpdb
	 *
	 * @param array $inputs
	 * @param string $strategy
	 * @return array
	 */
	public function import_provider_wp_postviews( $inputs, $strategy ) {
		return $this->wp_postviews->import_provider_wp_postviews( $inputs, $strategy );
	}

	/**
	 * Check if Statify is available.
	 *
	 * @return bool
	 */
	public function is_statify_available() {
		return $this->statify->is_statify_available();
	}

	/**
	 * Render Statify provider fields.
	 *
	 * @return string
	 */
	public function render_provider_statify() {
		return $this->statify->render_provider_statify();
	}

	/**
	 * Sanitize Statify provider inputs.
	 *
	 * @param array $inputs
	 * @return array
	 */
	public function sanitize_provider_statify( $inputs ) {
		return $this->statify->sanitize_provider_statify( $inputs );
	}

	/**
	 * Analyse Statify provider.
	 *
	 * @global object $wpdb
	 *
	 * @param array $inputs
	 * @return array
	 */
	public function analyse_provider_statify( $inputs ) {
		return $this->statify->analyse_provider_statify( $inputs );
	}

	/**
	 * Import Statify provider.
	 *
	 * @global object $wpdb
	 *
	 * @param array $inputs
	 * @param string $strategy
	 * @return array
	 */
	public function import_provider_statify( $inputs, $strategy ) {
		return $this->statify->import_provider_statify( $inputs, $strategy );
	}

	/**
	 * Check if Page Views Count is available.
	 *
	 * @return bool
	 */
	public function is_page_views_count_available() {
		return $this->page_views_count->is_page_views_count_available();
	}

	/**
	 * Render Page Views Count provider fields.
	 *
	 * @return string
	 */
	public function render_provider_page_views_count() {
		return $this->page_views_count->render_provider_page_views_count();
	}

	/**
	 * Sanitize Page Views Count provider inputs.
	 *
	 * @param array $inputs
	 * @return array
	 */
	public function sanitize_provider_page_views_count( $inputs ) {
		return $this->page_views_count->sanitize_provider_page_views_count( $inputs );
	}

	/**
	 * Analyse Page Views Count provider.
	 *
	 * @global object $wpdb
	 *
	 * @param array $inputs
	 * @return array
	 */
	public function analyse_provider_page_views_count( $inputs ) {
		return $this->page_views_count->analyse_provider_page_views_count( $inputs );
	}

	/**
	 * Import Page Views Count provider.
	 *
	 * @global object $wpdb
	 *
	 * @param array $inputs
	 * @param string $strategy
	 * @return array
	 */
	public function import_provider_page_views_count( $inputs, $strategy ) {
		return $this->page_views_count->import_provider_page_views_count( $inputs, $strategy );
	}

	/** Visitor Traffic uses literal, shared table names even when inactive. */
	public function is_visitor_traffic_available() {
		return $this->visitor_traffic->is_visitor_traffic_available();
	}

	public function render_provider_visitor_traffic() {
		return $this->visitor_traffic->render_provider_visitor_traffic();
	}

	public function sanitize_provider_visitor_traffic( $inputs ) {
		return $this->visitor_traffic->sanitize_provider_visitor_traffic( $inputs );
	}

	public function analyse_provider_visitor_traffic( $inputs ) {
		return $this->visitor_traffic->analyse_provider_visitor_traffic( $inputs );
	}

	public function import_provider_visitor_traffic( $inputs, $strategy ) {
		return $this->visitor_traffic->import_provider_visitor_traffic( $inputs, $strategy );
	}

	/** WP Stats Manager's page IDs cannot be attributed safely on multisite. */
	public function is_wp_stats_manager_available() {
		return $this->wp_stats_manager->is_wp_stats_manager_available();
	}

	public function render_provider_wp_stats_manager() {
		return $this->wp_stats_manager->render_provider_wp_stats_manager();
	}

	public function sanitize_provider_wp_stats_manager( $inputs ) {
		return $this->wp_stats_manager->sanitize_provider_wp_stats_manager( $inputs );
	}

	public function analyse_provider_wp_stats_manager( $inputs ) {
		return $this->wp_stats_manager->analyse_provider_wp_stats_manager( $inputs );
	}

	public function import_provider_wp_stats_manager( $inputs, $strategy ) {
		return $this->wp_stats_manager->import_provider_wp_stats_manager( $inputs, $strategy );
	}

	/** Check whether Koko's per-page table exists, even when Koko is inactive. */
	public function is_koko_analytics_available() {
		return $this->koko_analytics->is_koko_analytics_available();
	}

	/** Render the source's counting and completeness limitations. */
	public function render_provider_koko_analytics() {
		return $this->koko_analytics->render_provider_koko_analytics();
	}

	/** Koko needs no provider-specific inputs. */
	public function sanitize_provider_koko_analytics( $inputs ) {
		return $this->koko_analytics->sanitize_provider_koko_analytics( $inputs );
	}

	public function analyse_provider_koko_analytics( $inputs ) {
		return $this->koko_analytics->analyse_provider_koko_analytics( $inputs );
	}

	public function import_provider_koko_analytics( $inputs, $strategy ) {
		return $this->koko_analytics->import_provider_koko_analytics( $inputs, $strategy );
	}

}
