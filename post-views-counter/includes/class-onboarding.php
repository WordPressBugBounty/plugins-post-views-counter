<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

/**
 * Post_Views_Counter_Onboarding class.
 *
 * Two panels: the dismissible setup help in the settings sidebar and the
 * one-time request to share usage data
 * above the settings on every tab and on the WordPress Dashboard, after a new
 * site's first week. Neither depends on the other. Showing them
 * writes nothing and contacts nobody; the setup help reuses the facts the
 * Status tab indicator has already collected in the same request.
 *
 * @class Post_Views_Counter_Onboarding
 */
class Post_Views_Counter_Onboarding {

	/** Nonce action shared by both panels. */
	const NONCE = 'pvc_onboarding';

	/** Query argument, with a nonce, that brings the setup help back. */
	const REOPEN_ARG = 'pvc-setup';

	/** The settings page, as a menu of its own or below Settings. */
	const SETTINGS_SCREENS = [ 'toplevel_page_post-views-counter', 'settings_page_post-views-counter' ];

	/** How long someone who has just agreed to share is not asked for a review. */
	const REVIEW_PAUSE = 30 * DAY_IN_SECONDS;

	/** Checks the setup rows already explain. */
	const ROW_CHECKS = [ 'pvc_counted_content', 'pvc_exclusions', 'pvc_counting_activity' ];

	/** Findings listed before the rows. */
	const MAX_STEPS = 3;

	/** @var Post_Views_Counter */
	private $pvc;

	/** @var string Environment type of the site. */
	private $environment;

	/**
	 * Class constructor.
	 *
	 * @return void
	 */
	public function __construct() {
		$this->pvc = Post_Views_Counter();
		$this->environment = wp_get_environment_type();

		add_action( 'admin_init', [ $this, 'reopen_setup' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'pvc_settings_sidebar', [ $this, 'render_setup' ], 10, 4 );
		add_action( 'pvc_settings_panels', [ $this, 'render_request' ] );
		add_action( 'admin_notices', [ $this, 'render_dashboard_request' ] );
		add_action( 'wp_ajax_pvc_setup_dismiss', [ $this, 'ajax_dismiss_setup' ] );
		add_action( 'wp_ajax_pvc_usage_tracking', [ $this, 'ajax_answer_usage_request' ] );
		add_action( 'update_option_post_views_counter_settings_other', [ $this, 'usage_tracking_updated' ], 10, 2 );
	}

	/**
	 * Whether the current user may see and answer the panels.
	 *
	 * @return bool
	 */
	private function can_manage() {
		return current_user_can( apply_filters( 'pvc_settings_capability', 'manage_options' ) );
	}

	/**
	 * Whether the current user may turn sharing on: whoever may save the Other
	 * settings, which WordPress decides separately from opening them, and may
	 * manage plugins, because the report lists them. On a network that is
	 * usually its administrator only.
	 *
	 * @return bool
	 */
	private function can_share() {
		return $this->can_manage() && Post_Views_Counter_Usage_Report::can_turn_on() && current_user_can( apply_filters( 'option_page_capability_post_views_counter_settings_other', 'manage_options' ) );
	}

	/**
	 * Load the panels' script and style where a panel can show.
	 *
	 * @param string $page Current admin page.
	 * @return void
	 */
	public function enqueue_assets( $page ) {
		$settings = in_array( $page, self::SETTINGS_SCREENS, true );

		if ( ! $settings && ! ( $page === 'index.php' && $this->can_share() && $this->is_usage_request_visible() ) )
			return;

		wp_enqueue_script( 'pvc-admin-panels', POST_VIEWS_COUNTER_URL . '/js/admin-panels.js', [], $this->pvc->defaults['version'], true );
		wp_enqueue_style( 'pvc-admin-panels', POST_VIEWS_COUNTER_URL . '/css/admin-panels.css', [], $this->pvc->defaults['version'] );
	}

	/**
	 * Render the setup help in the settings sidebar, but not beside the extension's
	 * reports, which need the width.
	 *
	 * @param string $setting Settings group.
	 * @param string $page_type Page type.
	 * @param string $url_page Page.
	 * @param string $tab_key Current tab.
	 * @return void
	 */
	public function render_setup( $setting, $page_type, $url_page, $tab_key ) {
		if ( $this->can_manage() && $this->is_setup_visible() && ! ( $tab_key === 'reports' && class_exists( 'Post_Views_Counter_Pro' ) ) )
			$this->print_panel( $this->get_setup_html( $tab_key ) );
	}

	/**
	 * Render the usage data request above the settings, on every tab.
	 *
	 * @return void
	 */
	public function render_request() {
		if ( $this->can_share() && $this->is_usage_request_visible() )
			$this->print_panel( $this->get_usage_request_html() );
	}

	/**
	 * Render the usage data request on the WordPress Dashboard.
	 *
	 * @return void
	 */
	public function render_dashboard_request() {
		$screen = get_current_screen();

		if ( $screen && $screen->id === 'dashboard' && $this->can_share() && $this->is_usage_request_visible() )
			$this->print_panel( $this->get_usage_request_html(), 'notice ' );
	}

	/**
	 * Whether this screen shows the usage data request, so that the review
	 * notice leaves it alone.
	 *
	 * @return bool
	 */
	public function is_usage_request_on_screen() {
		$screen = get_current_screen();

		if ( ! $screen || ! $this->can_share() || ! $this->is_usage_request_visible() )
			return false;

		return $screen->id === 'dashboard' || in_array( $screen->id, self::SETTINGS_SCREENS, true );
	}

	/**
	 * Print a panel with what its script needs.
	 *
	 * @param string $html Panel HTML.
	 * @param string $class Class that lets WordPress place it below the page title.
	 * @return void
	 */
	private function print_panel( $html, $class = '' ) {
		if ( $html !== '' )
			echo '<div class="' . esc_attr( $class ) . 'pvc-panels" data-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( self::NONCE ) ) . '" data-error="' . esc_attr__( 'This could not be saved. Please try again.', 'post-views-counter' ) . '">' . $html . '</div>';
	}

	/**
	 * Whether the setup help is visible for this site.
	 *
	 * @return bool
	 */
	public function is_setup_visible() {
		return $this->pvc->product_data->get( 'onboarding.eligible' ) === true;
	}

	/**
	 * Whether the usage data request shows: until answered, while sharing is
	 * off. Only a site known to be in its first seven days waits, so sites set up
	 * before this request existed see it too. Local, development and staging sites
	 * are not asked.
	 *
	 * @return bool
	 */
	public function is_usage_request_visible() {
		if ( $this->environment !== 'production' || ! empty( $this->pvc->options['other']['usage_tracking'] ) || $this->pvc->product_data->get( 'telemetry.prompt_dismissed' ) === true )
			return false;

		return $this->pvc->product_data->get_activation_age() === 'unknown' || time() - (int) get_option( 'post_views_counter_activation_date' ) >= WEEK_IN_SECONDS;
	}

	/**
	 * The setup help.
	 *
	 * @param string $tab_key Current tab.
	 * @return string
	 */
	private function get_setup_html( $tab_key ) {
		$status = $this->pvc->settings->status;
		$facts = $status->get_facts();

		if ( $facts === null )
			return '';

		$steps = $this->get_steps( $status->get_checks(), ! empty( $facts['caching_plugins']['value'] ) );
		$rows = $this->get_rows( $facts );
		$statuses = array_column( $rows, 'status' );

		if ( in_array( true, array_column( $steps, 'problem' ), true ) || array_intersect( [ 'critical', 'warning' ], $statuses ) )
			$summary = __( 'Counting needs your attention. See the problem below.', 'post-views-counter' );
		elseif ( ! empty( $steps ) || array_intersect( [ 'recommended', 'unknown' ], $statuses ) )
			$summary = __( 'Your site is set up to count views. Something below is worth checking.', 'post-views-counter' );
		elseif ( in_array( 'not_tested', $statuses, true ) )
			$summary = __( 'Your site is set up to count views. You can test it with one visit.', 'post-views-counter' );
		else
			$summary = __( 'Your site is set up to count views.', 'post-views-counter' );

		$html = '<p>' . esc_html( $summary ) . '</p>';

		if ( ! empty( $steps ) ) {
			$html .= '<ul class="pvc-setup-steps">';

			foreach ( $steps as $step )
				$html .= '<li>' . esc_html( $step['text'] ) . $this->get_link_html( $step['action'], $tab_key ) . '</li>';

			$html .= '</ul>';
		}

		$html .= '<dl class="pvc-setup-rows">';

		foreach ( $rows as $id => $row )
			$html .= '<div class="pvc-setup-row pvc-setup-row-' . esc_attr( $id ) . '"><dt>' . esc_html( $row['label'] ) . ' ' . $status->get_badge_html( $row['status'] ) . '</dt><dd>' . esc_html( $row['text'] ) . $this->get_link_html( $row['action'], $tab_key ) . '</dd></div>';

		return $this->pvc->functions->get_panel_html( [
			'id'		=> 'pvc-setup',
			'title'		=> __( 'Your counting setup', 'post-views-counter' ),
			'action'	=> '<button type="button" class="button-link pvc-setup-dismiss">' . esc_html__( 'Dismiss', 'post-views-counter' ) . '</button>',
			'body'		=> $html . '</dl>'
		] );
	}

	/**
	 * A link after a sentence. The Status tab does not link to itself.
	 *
	 * @param array|null $action Label and URL, which can be just a section of the Counting tab.
	 * @param string     $tab_key Current tab.
	 * @return string
	 */
	private function get_link_html( $action, $tab_key ) {
		$status = $this->pvc->settings->status;

		if ( $action === null || ( $tab_key === 'status' && $action['url'] === $status->get_tab_url( 'status' ) ) )
			return '';

		// on the Counting tab without a reload
		$url = ( $action['url'][0] === '#' && $tab_key !== 'general' ? $status->get_tab_url( 'general' ) : '' ) . $action['url'];

		return ' <a href="' . esc_url( $url ) . '">' . esc_html( $action['label'] ) . '</a>';
	}

	/**
	 * Findings to deal with first: problems the rows do not explain, the most
	 * severe first, then a license that needs a step and PHP mode beside a
	 * caching plugin. Those two do not stop counting, so they are not problems.
	 *
	 * @param array $checks Status checks.
	 * @param bool  $caching Whether a caching plugin is recognized; without one, the Status
	 *                       tab's advice about PHP mode says too little to come first.
	 * @return array List of text, action and problem.
	 */
	public function get_steps( $checks, $caching = false ) {
		$steps = [ 'critical' => [], 'warning' => [], 'recommended' => [] ];

		foreach ( $checks as $check ) {
			$problem = in_array( $check['severity'], [ 'critical', 'warning' ], true );
			$advice = $check['severity'] === 'recommended' && ( $check['group'] === 'license' || ( $caching && $check['id'] === 'pvc_caching' ) );

			if ( in_array( $check['id'], self::ROW_CHECKS, true ) || ! ( $problem || $advice ) )
				continue;

			$steps[$check['severity']][] = [
				'text'		=> $check['id'] === 'pvc_caching' && ! empty( $check['detail'] ) ? $check['title'] . ' ' . $check['detail'][0] : $check['title'],
				'problem'	=> $problem,
				'action'	=> $check['action'] !== null ? $check['action'] : [ 'label' => __( 'See details', 'post-views-counter' ), 'url' => $this->pvc->settings->status->get_tab_url( 'status' ) ]
			];
		}

		return array_slice( array_merge( ...array_values( $steps ) ), 0, self::MAX_STEPS );
	}

	/**
	 * The four setup rows, from the collected Status facts and the Display
	 * settings. While nothing is counted, whose visits are counted says
	 * nothing true.
	 *
	 * @param array $facts Status facts keyed by id.
	 * @return array Rows keyed by id: label, text, action and status.
	 */
	public function get_rows( $facts ) {
		$rows = [
			'content'	=> $this->get_content_row( $facts ),
			'visits'	=> $this->get_visits_row( $facts ),
			'activity'	=> $this->get_activity_row( $facts ),
			'display'	=> $this->get_display_row( $facts )
		];

		if ( $rows['content']['status'] === 'critical' || $rows['activity']['status'] === 'critical' )
			unset( $rows['visits'] );

		return $rows;
	}

	/**
	 * Build one row.
	 *
	 * @param string     $label Label.
	 * @param string     $text Sentence.
	 * @param array|null $action Label and URL.
	 * @param string     $status Severity. A deliberate choice is good; critical stops
	 *                           counting; no views yet is not tested rather than advice.
	 * @return array
	 */
	private function row( $label, $text, $action = null, $status = 'good' ) {
		return [ 'label' => $label, 'text' => $text, 'action' => $action, 'status' => $status ];
	}

	/**
	 * What is counted.
	 *
	 * @param array $facts Status facts.
	 * @return array
	 */
	private function get_content_row( $facts ) {
		$label = __( 'Content', 'post-views-counter' );
		$names = $this->get_post_type_names( $facts['countable_content']['value']['post_types'] );
		$action = [ 'label' => __( 'Choose what to count', 'post-views-counter' ), 'url' => '#pvc-section-post-views-counter-general-tracking-targets' ];

		if ( empty( $names ) )
			return $this->row( $label, __( 'No post type of this site is selected, so post views are not counted.', 'post-views-counter' ), $action, 'critical' );

		if ( ! array_diff( [ 'users', 'guests' ], $facts['exclusions']['value']['groups'] ) )
			return $this->row( $label, __( 'Every visitor is excluded, logged in or not, so no view is counted.', 'post-views-counter' ), [ 'label' => __( 'Review the exclusions', 'post-views-counter' ), 'url' => '#pvc-section-post-views-counter-general-exclusions' ], 'critical' );

		/* translators: %s: post type names */
		return $this->row( $label, sprintf( __( 'Counted: %s.', 'post-views-counter' ), wp_sprintf( '%l', $names ) ) );
	}

	/**
	 * Whose visits are counted: guests, who are most visitors of most sites, and
	 * the current administrator.
	 *
	 * @param array $facts Status facts.
	 * @return array
	 */
	private function get_visits_row( $facts ) {
		$label = __( 'Visitors', 'post-views-counter' );
		$guests = ! in_array( 'guests', $facts['exclusions']['value']['groups'], true );
		$who = $guests ? __( 'Guests are counted.', 'post-views-counter' ) : __( 'Guests are excluded, so only logged-in users are counted. On most sites that leaves out nearly every visitor.', 'post-views-counter' );
		$review = [ 'label' => __( 'Review the exclusions', 'post-views-counter' ), 'url' => '#pvc-section-post-views-counter-general-exclusions' ];
		$hours = (int) $facts['count_interval']['value'];

		if ( $hours === 0 )
			$interval = __( 'Every repeat view is counted, and new Visits are not recorded while the Count Interval is zero.', 'post-views-counter' );
		else
			/* translators: %s: number of hours */
			$interval = sprintf( _n( 'Repeat views of the same post are ignored for up to %s hour.', 'Repeat views of the same post are ignored for up to %s hours.', $hours, 'post-views-counter' ), number_format_i18n( $hours ) );

		if ( ! $facts['admin_request']['value']['passes'] ) {
			$reasons = [
				'ip'				=> __( 'Your IP address is excluded, so your own views are not counted.', 'post-views-counter' ),
				'logged_in_users'	=> __( 'Logged-in users are excluded, so your own views are not counted while you are logged in.', 'post-views-counter' ),
				'role'				=> __( 'Your user role is excluded, so your own views are not counted while you are logged in.', 'post-views-counter' ),
				'crawler'			=> __( 'This browser is recognized as a crawler, so your own views are not counted.', 'post-views-counter' )
			];
			$excluded_by = $facts['admin_request']['value']['excluded_by'];

			return $this->row( $label, $who . ' ' . ( isset( $reasons[$excluded_by] ) ? $reasons[$excluded_by] : __( 'You are excluded from counting, so your own views are not counted.', 'post-views-counter' ) ) . ' ' . $interval, $review, ! $guests ? 'warning' : ( $hours === 0 || $excluded_by === 'crawler' ? 'recommended' : 'good' ) );
		}

		if ( ! $guests )
			return $this->row( $label, $who . ' ' . $interval, $review, 'warning' );

		$interval = $who . ' ' . __( 'Your own views are counted too.', 'post-views-counter' ) . ' ' . $interval;

		if ( $hours === 0 )
			return $this->row( $label, $interval, [ 'label' => __( 'Change the Count Interval', 'post-views-counter' ), 'url' => '#pvc-section-post-views-counter-general-tracking-behavior' ], 'recommended' );

		return $this->row( $label, $interval );
	}

	/**
	 * What has been stored lately. A quiet site is not a problem, and a failed
	 * read is never a zero.
	 *
	 * @param array $facts Status facts.
	 * @return array
	 */
	private function get_activity_row( $facts ) {
		$label = __( 'Activity', 'post-views-counter' );
		$status = $this->pvc->settings->status;
		$details = [ 'label' => __( 'See details', 'post-views-counter' ), 'url' => $status->get_tab_url( 'status' ) ];

		if ( empty( $facts['write_eligibility']['value'] ) )
			return $this->row( $label, __( 'New views cannot be stored right now.', 'post-views-counter' ), $details, 'critical' );

		$activity = $facts['counting_activity'];
		$action = null;

		if ( ! $activity['available'] )
			return $this->row( $label, __( 'Stored post Views could not be read right now. This does not mean there are none.', 'post-views-counter' ), $details, 'unknown' );

		if ( $activity['value']['last_day'] === null ) {
			$text = __( 'No post views in the last 14 days.', 'post-views-counter' );

			if ( in_array( 'guests', $facts['exclusions']['value']['groups'], true ) )
				$text .= ' ' . __( 'Guests are excluded, so opening a post in a private window does not add one.', 'post-views-counter' );
			// a private window keeps an excluded address
			elseif ( $facts['admin_request']['value']['excluded_by'] !== 'ip' && $this->get_content_row( $facts )['status'] !== 'critical' )
				$text .= ' ' . __( 'To test, open a counted post in a private window, then reload this page.', 'post-views-counter' );
		} else {
			/* translators: 1: number of views, 2: date */
			$text = sprintf( __( 'Post views in the last 14 days: %1$s. Last day with post views: %2$s.', 'post-views-counter' ), number_format_i18n( array_sum( $activity['value']['days'] ) ), $status->format_day( $activity['value']['last_day'] ) );
			$action = $this->get_statistics_link();
		}

		if ( ! empty( $facts['buffering']['value']['in_effect'] ) ) {
			$minutes = max( 1, (int) $facts['buffering']['value']['flush_interval']['number'] );
			/* translators: %s: number of minutes */
			$text .= ' ' . sprintf( _n( 'New views are saved in batches about every %s minute, so they appear with a delay.', 'New views are saved in batches about every %s minutes, so they appear with a delay.', $minutes, 'post-views-counter' ), number_format_i18n( $minutes ) );
		}

		return $this->row( $label, $text, $action, $activity['value']['last_day'] === null ? 'not_tested' : 'good' );
	}

	/**
	 * Where visitors see the counts.
	 *
	 * @param array $facts Status facts.
	 * @return array
	 */
	private function get_display_row( $facts ) {
		$label = __( 'Display', 'post-views-counter' );
		$display = $this->pvc->options['display'];
		$action = [ 'label' => __( 'Change the display', 'post-views-counter' ), 'url' => $this->pvc->settings->status->get_tab_url( 'display' ) ];
		$names = $this->get_post_type_names( $display['post_types_display'] );

		if ( $display['position'] === 'manual' )
			return $this->row( $label, __( 'Automatic display is off. Counts appear where you add the [post-views] shortcode or the Post Views block.', 'post-views-counter' ), $action );

		$hidden_from = isset( $display['restrict_display']['groups'] ) ? (array) $display['restrict_display']['groups'] : [];

		if ( empty( $display['restrict_display']['roles'] ) )
			$hidden_from = array_diff( $hidden_from, [ 'roles' ] );

		// a selected post type shows its counts whatever page types are selected
		if ( ( empty( $names ) && empty( $display['page_types_display'] ) ) || ! array_diff( [ 'users', 'guests' ], $hidden_from ) )
			return $this->row( $label, __( 'With the current display settings, counts are not added to any page automatically.', 'post-views-counter' ), $action, 'recommended' );

		if ( $display['frontend_counter_metrics'] === 'custom' && empty( Post_Views_Counter_Frontend::get_template_text_metrics( $this->pvc->frontend->get_frontend_template() ) ) )
			return $this->row( $label, __( 'The custom format in the Display settings shows no counter.', 'post-views-counter' ), $action, 'recommended' );

		if ( empty( $names ) )
			$text = __( 'Counts appear on the page types selected in the Display settings.', 'post-views-counter' );
		else
			/* translators: %s: post type names */
			$text = sprintf( $display['position'] === 'before' ? __( 'Counts appear above the content of %s.', 'post-views-counter' ) : __( 'Counts appear below the content of %s.', 'post-views-counter' ), wp_sprintf( '%l', $names ) );

		if ( in_array( 'guests', $hidden_from, true ) )
			$text .= ' ' . __( 'Only logged-in users see them.', 'post-views-counter' );
		elseif ( ! empty( $hidden_from ) )
			$text .= ' ' . __( 'Some visitors do not see them.', 'post-views-counter' );

		$caching = $facts['caching_plugins']['available'] ? $facts['caching_plugins']['value'] : [];

		if ( empty( $caching ) )
			$text .= ' ' . __( 'If your site uses page caching, the numbers may update with a delay.', 'post-views-counter' );
		else
			/* translators: %s: caching plugin names */
			$text .= ' ' . sprintf( __( '%s can keep an older number on a page until its cache is refreshed.', 'post-views-counter' ), wp_sprintf( '%l', $caching ) );

		return $this->row( $label, $text );
	}

	/**
	 * Labels of the post types registered on this site.
	 *
	 * @param array $post_types Post type names.
	 * @return array
	 */
	private function get_post_type_names( $post_types ) {
		$names = [];

		foreach ( (array) $post_types as $post_type ) {
			$object = get_post_type_object( $post_type );

			if ( $object !== null )
				$names[] = $object->labels->name;
		}

		return $names;
	}

	/**
	 * Where this user can see the statistics.
	 *
	 * @return array|null Label and URL.
	 */
	private function get_statistics_link() {
		if ( class_exists( 'Post_Views_Counter_Pro' ) )
			return [ 'label' => __( 'View statistics', 'post-views-counter' ), 'url' => $this->pvc->settings->status->get_tab_url( 'reports' ) ];

		if ( apply_filters( 'pvc_user_can_see_stats', current_user_can( 'publish_posts' ) ) )
			return [ 'label' => __( 'View statistics', 'post-views-counter' ), 'url' => admin_url( 'index.php#pvc_dashboard' ) ];

		return null;
	}

	/**
	 * The one-time usage data request.
	 *
	 * @return string
	 */
	private function get_usage_request_html() {
		$html = '<p>' . esc_html__( 'Share anonymous usage data once a month, so we can test the setups people really use. It covers your plugin settings, WordPress and server versions, language, site type (single site or multisite), installed plugins, time since activation, and content and view totals. You can turn it off at any time.', 'post-views-counter' ) . '</p>';
		$html .= '<p class="pvc-panel-actions"><button type="button" class="button button-primary" data-share="1">' . esc_html__( 'Share anonymously', 'post-views-counter' ) . '</button> ';
		$html .= '<span class="pvc-usage-decline"><button type="button" class="button" data-share="0">' . esc_html__( 'No thanks', 'post-views-counter' ) . '</button>';
		$html .= '<span class="spinner" aria-hidden="true"></span></span></p>';

		return $this->pvc->functions->get_panel_html( [
			'id'	=> 'pvc-usage-request',
			'title'	=> __( 'Help improve Post Views Counter', 'post-views-counter' ),
			'body'	=> $html
		] );
	}

	/**
	 * Address of the Status tab that brings the setup help back.
	 *
	 * @return string
	 */
	public function get_reopen_url() {
		return add_query_arg( self::REOPEN_ARG, wp_create_nonce( self::NONCE ), $this->pvc->settings->status->get_tab_url( 'status' ) );
	}

	/**
	 * Bring the setup help back for the whole site, until it is dismissed again.
	 *
	 * @return void
	 */
	public function reopen_setup() {
		if ( ! isset( $_GET[self::REOPEN_ARG] ) || ! $this->can_manage() || ! wp_verify_nonce( $_GET[self::REOPEN_ARG], self::NONCE ) )
			return;

		$this->pvc->product_data->set( [ 'onboarding.eligible' => true ] );

		// without the argument, so that a reload does not bring back a card dismissed since
		wp_safe_redirect( $this->pvc->settings->status->get_tab_url( 'status' ) );
		exit;
	}

	/**
	 * Hide the setup help for the whole site.
	 *
	 * @return bool Whether it is stored.
	 */
	public function dismiss_setup() {
		return $this->pvc->product_data->set( [ 'onboarding.eligible' => null ] );
	}

	/**
	 * Store the answer to the usage data request. Sharing changes only its own
	 * field of the Other settings, read as they are stored now.
	 *
	 * @param bool $share Whether to share.
	 * @return bool Whether the answer is stored.
	 */
	public function answer_usage_request( $share ) {
		if ( $share ) {
			$settings = get_option( 'post_views_counter_settings_other', [] );
			$settings = array_merge( $this->pvc->defaults['other'], is_array( $settings ) ? $settings : [] );
			$settings['usage_tracking'] = true;
			update_option( 'post_views_counter_settings_other', $settings );
			$stored = get_option( 'post_views_counter_settings_other', [] );

			if ( empty( $stored['usage_tracking'] ) )
				return false;

			$this->pvc->options['other']['usage_tracking'] = true;
			$this->pvc->product_data->set( [ 'telemetry.prompt_dismissed' => true ] );

			// sharing is on, whether or not the note about the answer was stored
			return true;
		}

		return $this->pvc->product_data->set( [ 'telemetry.prompt_dismissed' => true ] );
	}

	/**
	 * A choice saved in the Other settings also answers the request. Turning
	 * sharing on, there or in the request, puts off the review notice: one favor
	 * at a time.
	 *
	 * @param mixed $old_value Previous settings.
	 * @param mixed $value Saved settings.
	 * @return void
	 */
	public function usage_tracking_updated( $old_value, $value ) {
		if ( ! empty( $old_value['usage_tracking'] ) === ! empty( $value['usage_tracking'] ) )
			return;

		$changes = [ 'telemetry.prompt_dismissed' => true ];

		// not a counting setting: writing those while this form is saved would run them through its validation
		if ( ! empty( $value['usage_tracking'] ) )
			$changes['review_paused_until'] = time() + self::REVIEW_PAUSE;

		$this->pvc->product_data->set( $changes );
	}

	/**
	 * Handle the setup help's Dismiss button.
	 *
	 * @return void
	 */
	public function ajax_dismiss_setup() {
		$this->authorize( $this->can_manage() );
		$this->respond( $this->dismiss_setup() );
	}

	/**
	 * Handle the usage data request's buttons.
	 *
	 * @return void
	 */
	public function ajax_answer_usage_request() {
		$this->authorize( $this->can_share() );
		$this->respond( $this->answer_usage_request( isset( $_POST['share'] ) && $_POST['share'] === '1' ) );
	}

	/**
	 * Stop a request without a valid nonce or permission.
	 *
	 * @param bool $allowed Whether the current user may do this.
	 * @return void
	 */
	private function authorize( $allowed ) {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) || ! $allowed )
			wp_send_json_error( null, 403 );
	}

	/**
	 * Answer a panel's request.
	 *
	 * @param bool $stored Whether the change is stored.
	 * @return void
	 */
	private function respond( $stored ) {
		if ( $stored )
			wp_send_json_success();

		wp_send_json_error( null, 500 );
	}
}
