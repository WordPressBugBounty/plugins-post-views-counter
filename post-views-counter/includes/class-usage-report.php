<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

/**
 * Post_Views_Counter_Usage_Report class.
 *
 * Sends the anonymous usage report once a month while an administrator shares
 * usage data, and the answer to the deactivation question. Nothing is sent
 * before someone agrees. A report holds no site address, and the request does
 * not carry the one WordPress adds by itself.
 *
 * The usage_tracking setting alone decides whether sharing is on. The time of
 * agreeing leaves three notes beside it: what was agreed to, which address the
 * site had, so that a copy of the site does not report in its name, and a
 * random number that shows which reports come from the same site. The number
 * says nothing about the site, is only in the monthly report and is new after
 * every agreement.
 *
 * @class Post_Views_Counter_Usage_Report
 */
class Post_Views_Counter_Usage_Report {

	/** Daily event; it sends at most one report a month. */
	const HOOK = 'pvc_usage_report';

	/** Where reports and answers go. */
	const URL = 'https://postviewscounter.com/wp-json/df/v1/';

	/** Version of the fields. */
	const SCHEMA = 1;

	/** Version of what the request to share says. Data it does not cover needs a new one and a new answer. */
	const DISCLOSURE = 1;

	/** Most plugins in a report. A longer list is left out, not cut. */
	const MAX_PLUGINS = 500;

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

		add_action( self::HOOK, [ $this, 'send_due_report' ] );
		add_action( 'admin_init', [ $this, 'maybe_schedule' ] );
		add_action( 'update_option_post_views_counter_settings_other', [ $this, 'sharing_updated' ], 10, 2 );
		add_filter( 'pre_update_option_post_views_counter_settings_other', [ $this, 'keep_sharing_off' ], 10, 2 );
	}

	/**
	 * Whether the current user may turn sharing on: someone who manages the
	 * plugins the report lists. On a network that is its administrator.
	 *
	 * @return bool
	 */
	public static function can_turn_on() {
		return current_user_can( is_multisite() ? 'manage_network_plugins' : 'activate_plugins' );
	}

	/**
	 * Keep sharing off when someone who may not turn it on saves the settings.
	 *
	 * @param mixed $value New settings.
	 * @param mixed $old_value Stored settings.
	 * @return mixed
	 */
	public function keep_sharing_off( $value, $old_value ) {
		if ( is_array( $value ) && ! empty( $value['usage_tracking'] ) && empty( $old_value['usage_tracking'] ) && ! self::can_turn_on() )
			$value['usage_tracking'] = false;

		return $value;
	}

	/**
	 * Note what was agreed to when sharing is turned on, and forget it when it
	 * is turned off. The month already reported stays, so turning sharing off
	 * and on does not send it again.
	 *
	 * @param mixed $old_value Previous settings.
	 * @param mixed $value Saved settings.
	 * @return void
	 */
	public function sharing_updated( $old_value, $value ) {
		$shares = ! empty( $value['usage_tracking'] );

		if ( $shares === ! empty( $old_value['usage_tracking'] ) )
			return;

		$this->pvc->product_data->set( [
			'telemetry.consent_version'	=> $shares ? self::DISCLOSURE : null,
			'telemetry.site_hash'		=> $shares ? $this->get_site_hash() : null,
			'telemetry.site_id'			=> $shares ? bin2hex( random_bytes( 16 ) ) : null
		] );

		wp_clear_scheduled_hook( self::HOOK );

		if ( $shares )
			$this->schedule();
	}

	/**
	 * Bring the daily event back, for example after the plugin was deactivated.
	 *
	 * @return void
	 */
	public function maybe_schedule() {
		if ( ! empty( $this->pvc->options['other']['usage_tracking'] ) && ! wp_next_scheduled( self::HOOK ) )
			$this->schedule();
	}

	/**
	 * Schedule the daily event. The hour before the first run leaves time to
	 * change one's mind.
	 *
	 * @return void
	 */
	private function schedule() {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
	}

	/**
	 * Send the report of the last completed month, once.
	 *
	 * @return bool Whether a report was sent.
	 */
	public function send_due_report() {
		// as it is stored now: a cached copy could still say yes
		$settings = $this->pvc->visits->read_option_durable( 'post_views_counter_settings_other' );

		if ( $settings === false )
			return false;

		if ( ! is_array( $settings['value'] ) || empty( $settings['value']['usage_tracking'] ) ) {
			wp_clear_scheduled_hook( self::HOOK );
			return false;
		}

		$data = $this->pvc->product_data;

		if ( $this->environment !== 'production' )
			return false;

		// a moved or copied site, or an answer to an older request: ask again
		if ( $data->get( 'telemetry.consent_version' ) !== self::DISCLOSURE || $data->get( 'telemetry.site_hash' ) !== $this->get_site_hash() || ! $data->get( 'telemetry.site_id' ) ) {
			update_option( 'post_views_counter_settings_other', array_merge( $settings['value'], [ 'usage_tracking' => false ] ) );
			$data->set( [ 'telemetry.prompt_dismissed' => null ] );
			return false;
		}

		$month = $this->get_last_month();

		if ( (int) $data->get( 'telemetry.last_attempted_month', 0 ) >= (int) $month->format( 'Ym' ) )
			return false;

		$report = $this->get_report( $month );

		// marked first: a lost answer leaves a gap, never a second report
		$claimed = $data->mutate( static function ( $stored ) use ( $month, $report ) {
			$telemetry = isset( $stored['telemetry'] ) && is_array( $stored['telemetry'] ) ? $stored['telemetry'] : [];
			$last = isset( $telemetry['last_attempted_month'] ) ? (int) $telemetry['last_attempted_month'] : 0;

			// another process was faster, or sharing was turned off meanwhile, which removes the number
			if ( $last >= (int) $month->format( 'Ym' ) || ! isset( $telemetry['site_id'] ) || $telemetry['site_id'] !== $report['site_id'] )
				return false;

			$stored['telemetry'] = array_merge( $telemetry, [ 'last_attempted_month' => (int) $month->format( 'Ym' ) ] );

			return $stored;
		} );

		return $claimed && self::post( 'telemetry', $report, 5 );
	}

	/**
	 * Send the answer to the deactivation question.
	 *
	 * @param array $submission Product, product_version, activation_age, reason and comment.
	 * @return bool Whether it arrived.
	 */
	public static function send_feedback( $submission ) {
		// another extension can have the dialog, but its answers are not ours
		if ( ! in_array( $submission['product'], [ 'core', 'pro' ], true ) )
			return false;

		return self::post( 'feedback', [
			'schema'			=> self::SCHEMA,
			'product'			=> $submission['product'],
			'version'			=> $submission['product_version'],
			'activation_age'	=> $submission['activation_age'],
			'reason'			=> $submission['reason'],
			'comment'			=> $submission['comment']
		], 3 );
	}

	/**
	 * Send fields once. The user agent replaces WordPress' own, which holds the
	 * site address.
	 *
	 * @param string $route Route: telemetry or feedback.
	 * @param array  $fields Fields.
	 * @param int    $timeout Seconds.
	 * @return bool Whether they were stored.
	 */
	private static function post( $route, $fields, $timeout ) {
		$response = wp_remote_post( self::URL . $route, [
			'timeout'		=> $timeout,
			'redirection'	=> 0,
			'user-agent'	=> 'Post Views Counter',
			'headers'		=> [ 'Content-Type' => 'application/json' ],
			'body'			=> wp_json_encode( $fields )
		] );

		return (int) wp_remote_retrieve_response_code( $response ) === 201;
	}

	/**
	 * The first moment of the last completed month, by the counting clock.
	 *
	 * @return DateTimeImmutable
	 */
	private function get_last_month() {
		return ( new DateTimeImmutable( 'now', Post_Views_Counter_Visits_Query::get_timezone() ) )->modify( 'first day of last month' )->setTime( 0, 0 );
	}

	/**
	 * A one-way value of the site address, compared on this site only. The
	 * protocol and www do not make another site.
	 *
	 * @return string
	 */
	private function get_site_hash() {
		return hash( 'sha256', preg_replace( '#^https?://(www\.)?#', '', strtolower( untrailingslashit( home_url() ) ) ) );
	}

	/**
	 * The report of a month.
	 *
	 * @param DateTimeImmutable $month First moment of the month.
	 * @return array Null marks what is not known.
	 */
	public function get_report( $month ) {
		$pro = class_exists( 'Post_Views_Counter_Pro' );

		return [
			'schema'			=> self::SCHEMA,
			'disclosure'		=> self::DISCLOSURE,
			'site_id'			=> $this->pvc->product_data->get( 'telemetry.site_id' ),
			'month'				=> $month->format( 'Y-m' ),
			'core'				=> (string) $this->pvc->defaults['version'],
			'pro'				=> $pro ? $this->get_version( Post_Views_Counter_Pro()->defaults['version'] ) : null,
			'activation_age'	=> $this->pvc->product_data->get_activation_age(),
			'wp'				=> $this->get_version( get_bloginfo( 'version' ) ),
			'php'				=> PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
			'db'				=> $this->get_database(),
			'locale'			=> preg_match( '/^[a-z]{2,3}(_[A-Za-z0-9]{2,10}){0,2}$/D', get_locale() ) ? get_locale() : null,
			'multisite'			=> is_multisite(),
			'content'			=> $this->get_content_total()
		] + $this->get_totals( $month, $pro ) + [
			'settings'			=> $this->get_settings( $pro ),
			'plugins'			=> $this->get_plugins()
		];
	}

	/**
	 * A version without anything a host adds to it.
	 *
	 * @param mixed $version Version.
	 * @return string|null
	 */
	private function get_version( $version ) {
		return preg_match( '/^\d{1,3}(\.\d{1,5}){1,3}(-(alpha|beta|RC)\d*)?/', (string) $version, $match ) ? $match[0] : null;
	}

	/**
	 * Database type and version, such as "mariadb 10.11.6".
	 *
	 * @return string|null
	 */
	private function get_database() {
		global $wpdb;

		$info = method_exists( $wpdb, 'db_server_info' ) ? (string) $wpdb->db_server_info() : '';

		// MariaDB can put a MySQL compatibility prefix before its own version
		if ( preg_match( '/(\d{1,3}(?:\.\d{1,3}){1,2})-MariaDB/i', $info, $match ) )
			return 'mariadb ' . $match[1];

		return preg_match( '/^\d{1,3}(?:\.\d{1,3}){1,2}/', $info, $match ) ? 'mysql ' . $match[0] : null;
	}

	/**
	 * Published items of the counted post types.
	 *
	 * @return int|null
	 */
	private function get_content_total() {
		global $wpdb;

		$post_types = array_filter( (array) $this->pvc->options['general']['post_types_count'], 'post_type_exists' );

		if ( empty( $post_types ) )
			return 0;

		return $this->read_total( $wpdb->prepare( "SELECT COUNT(*) AS total FROM `{$wpdb->posts}` WHERE post_status = 'publish' AND post_type IN (" . implode( ', ', array_fill( 0, count( $post_types ), '%s' ) ) . ')', $post_types ) );
	}

	/**
	 * Views and Visits of everything that is counted. The stored month rows are
	 * used, because only daily rows are ever cleaned up.
	 *
	 * @param DateTimeImmutable $month First moment of the month.
	 * @param bool              $pro Whether the extension is active. Without it only posts are counted, but its older rows stay.
	 * @return array Null marks a total that could not be read or a month that was not counted whole.
	 */
	private function get_totals( $month, $pro ) {
		global $wpdb;

		$totals = [ 'views_total' => null, 'views_month' => null, 'visits_month' => null ];
		$snapshot = $this->pvc->visits->get_status_snapshot();

		if ( ! $snapshot['access']['allowed'] )
			return $totals;

		$from = 'FROM `' . $wpdb->prefix . 'post_views` WHERE ' . ( ! $pro && pvc_post_views_has_content_column() ? '`content` = 0 AND ' : '' );
		$month_rows = $wpdb->prepare( '`type` = 2 AND `period` = %s', $month->format( 'Ym' ) );
		$activated_at = (int) get_option( 'post_views_counter_activation_date' );
		$totals['views_total'] = $this->read_total( 'SELECT SUM(`count`) AS total ' . $from . '`type` = 4' );

		// the first month is only a part of one and would make the site look smaller than it is
		if ( $activated_at > 0 && $activated_at <= $month->getTimestamp() )
			$totals['views_month'] = $this->read_total( 'SELECT SUM(`count`) AS total ' . $from . $month_rows );

		$visits = $this->pvc->visits->get_passive_visits_availability( [ 'start' => $month->getTimestamp(), 'end' => $month->modify( '+1 month' )->getTimestamp() - 1 ] );

		if ( $snapshot['read_ok'] && $visits['readable'] && $visits['derived_available'] )
			$totals['visits_month'] = $this->read_total( 'SELECT SUM(`visits`) AS total ' . $from . $month_rows );

		return $totals;
	}

	/**
	 * Read one total.
	 *
	 * @param string $sql Prepared query with the column "total".
	 * @return int|null Null when the read failed; no rows are zero.
	 */
	private function read_total( $sql ) {
		$read = Post_Views_Counter_Visits_Query::run_read( $sql );

		return $read['success'] && isset( $read['rows'][0] ) ? (int) $read['rows'][0]['total'] : null;
	}

	/**
	 * The settings, as fixed choices. Nothing that somebody typed is included,
	 * and what only the extension can do is off without it.
	 *
	 * @param bool $pro Whether the extension is active.
	 * @return array
	 */
	private function get_settings( $pro ) {
		$general = $this->pvc->options['general'];
		$display = $this->pvc->options['display'];
		$interval = $this->pvc->normalize_time_between_counts( $general['time_between_counts'], $this->pvc->defaults['general']['time_between_counts'] );
		$groups = isset( $general['exclude']['groups'] ) ? (array) $general['exclude']['groups'] : [];
		$excludes = array_values( array_intersect( $pro ? [ 'robots', 'ai_bots', 'users', 'guests', 'roles' ] : [ 'robots', 'users', 'guests', 'roles' ], $groups ) );

		if ( ! empty( $general['exclude_ips'] ) )
			$excludes[] = 'ips';

		return [
			'mode'				=> $this->get_choice( $general['counter_mode'], [ 'php', 'js', 'rest_api', 'ajax' ] ),
			'storage'			=> $pro ? $this->get_choice( $general['data_storage'], [ 'cookies', 'cookieless' ] ) : 'cookies',
			'clock'				=> $this->get_choice( $general['count_time'], [ 'gmt', 'local' ] ),
			'interval_hours'	=> (int) $interval['number'],
			'position'			=> $this->get_choice( $display['position'], [ 'before', 'after', 'manual' ] ),
			'format'			=> $this->get_choice( $display['frontend_counter_metrics'], [ 'views', 'custom' ] ),
			'excludes'			=> $excludes,
			'buffering'			=> $pro && $this->pvc->counter->using_object_cache(),
			'strict_counts'		=> $pro && ! empty( $general['strict_counts'] ),
			'caching'			=> $pro && ! empty( $general['caching_compatibility'] ),
			'dynamic_loading'	=> $pro && ! empty( $display['dynamic_loading'] ),
			'amp'				=> $pro && ! empty( $general['amp_support'] ),
			'taxonomies'		=> $pro && ! empty( $general['taxonomies_count'] ),
			'authors'			=> $pro && ! empty( $general['users_count'] ),
			'other_pages'		=> $pro && ! empty( $general['other_count'] ),
			'traffic_sources'	=> $pro && ! empty( $general['technology_count'] ),
			'emails'			=> ! empty( $this->pvc->options['emails']['enabled'] )
		];
	}

	/**
	 * A value from a fixed list.
	 *
	 * @param mixed $value Value.
	 * @param array $choices List.
	 * @return string|null
	 */
	private function get_choice( $value, $choices ) {
		return in_array( $value, $choices, true ) ? $value : null;
	}

	/**
	 * The folder name of every installed plugin and whether it is active here.
	 * A plugin made for one site can carry that site's name; such a name is left
	 * out, unless WordPress.org lists the plugin.
	 *
	 * @return object|null Null when the list is too long.
	 */
	private function get_plugins() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$updates = get_site_transient( 'update_plugins' );
		$listed = array_merge( isset( $updates->no_update ) ? (array) $updates->no_update : [], isset( $updates->response ) ? (array) $updates->response : [] );
		$plugins = [];

		foreach ( array_keys( get_plugins() ) as $file ) {
			$slug = strtolower( dirname( $file ) === '.' ? basename( $file, '.php' ) : dirname( $file ) );
			$is_listed = isset( $listed[$file]->id ) && $listed[$file]->id === 'w.org/plugins/' . $slug;

			if ( $file === POST_VIEWS_COUNTER_BASENAME || ! preg_match( '/^[a-z0-9][a-z0-9._-]{0,99}$/D', $slug ) || ( ! $is_listed && $this->names_this_site( $slug ) ) )
				continue;

			if ( ! isset( $plugins[$slug] ) || $plugins[$slug] !== 'active' )
				$plugins[$slug] = is_plugin_active( $file ) ? 'active' : 'inactive';
		}

		return count( $plugins ) > self::MAX_PLUGINS ? null : (object) $plugins;
	}

	/**
	 * Whether a plugin's folder name contains a part of this site's domain name.
	 *
	 * @param string $slug Folder name.
	 * @return bool
	 */
	private function names_this_site( $slug ) {
		$parts = explode( '.', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );

		// the last part is the top-level domain
		array_pop( $parts );

		foreach ( $parts as $part ) {
			$part = str_replace( '-', '', $part );

			if ( strlen( $part ) >= 4 && strpos( str_replace( [ '-', '_', '.' ], '', $slug ), $part ) !== false )
				return true;
		}

		return false;
	}
}
