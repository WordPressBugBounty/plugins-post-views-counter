<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

/**
 * Post_Views_Counter_Product_Data class.
 *
 * One non-autoloaded option per site for internal state: setup help, the
 * usage data request and the deactivation survey. It holds no settings;
 * whether monthly sharing is on is the usage_tracking setting alone.
 *
 * Fields are addressed as "group.field". Every write replaces the row only
 * when nobody changed it meanwhile and otherwise starts again from the new
 * row, so independent writers cannot erase each other's fields.
 *
 * @class Post_Views_Counter_Product_Data
 */
class Post_Views_Counter_Product_Data {

	/** Option name. */
	const OPTION_NAME = 'post_views_counter_product_data';

	/** Attempts at one write before it is reported as failed. */
	const MAX_ATTEMPTS = 5;

	/** Options that show the plugin has been set up on this site before. */
	const SETUP_OPTIONS = [
		'post_views_counter_settings_general',
		'post_views_counter_settings_display',
		'post_views_counter_settings_other',
		'post_views_counter_settings_emails',
		'post_views_counter_activation_date',
		'post_views_counter_version',
		self::OPTION_NAME
	];

	/**
	 * Get one field.
	 *
	 * @param string $key Field, as "field" or "group.field".
	 * @param mixed  $default Value of a missing field.
	 * @return mixed
	 */
	public function get( $key, $default = null ) {
		$value = get_option( self::OPTION_NAME, [] );

		foreach ( explode( '.', $key ) as $part ) {
			if ( ! is_array( $value ) || ! array_key_exists( $part, $value ) )
				return $default;

			$value = $value[$part];
		}

		return $value;
	}

	/**
	 * Set fields and keep every other field as it is stored now.
	 *
	 * @param array $changes Values keyed by "field" or "group.field"; null removes a field.
	 * @return bool Whether the fields are stored.
	 */
	public function set( $changes ) {
		return $this->mutate( static function ( $data ) use ( $changes ) {
			foreach ( $changes as $key => $value ) {
				$parts = explode( '.', $key );
				$field = array_pop( $parts );
				$target =& $data;

				foreach ( $parts as $part ) {
					if ( ! isset( $target[$part] ) || ! is_array( $target[$part] ) )
						$target[$part] = [];

					$target =& $target[$part];
				}

				if ( $value === null )
					unset( $target[$field] );
				else
					$target[$field] = $value;

				unset( $target );
			}

			return $data;
		} );
	}

	/**
	 * Change the stored state from what is stored now.
	 *
	 * @param callable $callback Gets the stored state and returns the new one, or false to
	 *                           change nothing. Runs again when another request wrote first.
	 * @return bool Whether the returned state is stored.
	 */
	public function mutate( $callback ) {
		global $wpdb;

		$visits = Post_Views_Counter()->visits;

		for ( $attempt = 0; $attempt < self::MAX_ATTEMPTS; $attempt++ ) {
			$row = $visits->read_option_durable( self::OPTION_NAME );

			if ( $row === false )
				return false;

			$current = is_array( $row['value'] ) ? $row['value'] : [];
			$next = call_user_func( $callback, $current );

			if ( ! is_array( $next ) )
				return false;

			if ( $row['exists'] && $next === $row['value'] )
				return true;

			if ( ! $row['exists'] )
				$written = $visits->insert_option_if_missing( self::OPTION_NAME, $next );
			else {
				$written = $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET `option_value` = %s WHERE `option_name` = %s AND BINARY `option_value` = BINARY %s", maybe_serialize( $next ), self::OPTION_NAME, $row['raw'] ) );

				// whatever happened, the next read sees the row as it is now
				wp_cache_delete( self::OPTION_NAME, 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				wp_cache_delete( 'alloptions', 'options' );
			}

			if ( $written === false )
				return false;

			if ( (int) $written === 1 )
				return true;
		}

		return false;
	}

	/**
	 * Whether nothing shows an earlier setup on this site. Asked before
	 * activation writes anything. A failed read answers no, so a site is
	 * called new only when that is known. A site whose data was removed on
	 * deactivation starts over and is new again.
	 *
	 * @return bool
	 */
	public function is_new_site() {
		global $wpdb;

		$options = Post_Views_Counter_Visits_Query::run_read( $wpdb->prepare( "SELECT 1 FROM `{$wpdb->options}` WHERE `option_name` IN (" . implode( ',', array_fill( 0, count( self::SETUP_OPTIONS ), '%s' ) ) . ') LIMIT 1', self::SETUP_OPTIONS ) );

		if ( ! $options['success'] || ! empty( $options['rows'] ) )
			return false;

		$table = $wpdb->prefix . 'post_views';
		$exists = Post_Views_Counter_Visits_Query::run_read( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

		if ( ! $exists['success'] )
			return false;

		if ( empty( $exists['rows'] ) )
			return true;

		// a first activation that stopped halfway leaves an empty table
		$rows = Post_Views_Counter_Visits_Query::run_read( 'SELECT 1 FROM `' . $table . '` LIMIT 1' );

		return $rows['success'] && empty( $rows['rows'] );
	}

	/**
	 * Record a first setup: when it happened, that the date was observed, and
	 * that the setup help may open by itself.
	 *
	 * @return void
	 */
	public function start_new_site() {
		if ( $this->set( [ 'activation_source' => 'activation', 'onboarding.eligible' => true ] ) )
			add_option( 'post_views_counter_activation_date', time() );
	}

	/**
	 * Approximate time since this plugin's first known activation here.
	 *
	 * @param int|null $now Current time by default.
	 * @return string Age group.
	 */
	public function get_activation_age( $now = null ) {
		// the stored date is then only the start of the review notice
		if ( $this->get( 'activation_source' ) === 'unknown' )
			return 'unknown';

		return self::get_age_group( get_option( 'post_views_counter_activation_date' ), $now );
	}

	/**
	 * The coarse age group of an activation time.
	 *
	 * @param mixed    $activated_at Unix time; anything unusable gives "unknown".
	 * @param int|null $now Current time by default.
	 * @return string under_1d, 1_7d, 8_30d, 31_90d, over_90d or unknown.
	 */
	public static function get_age_group( $activated_at, $now = null ) {
		$now = $now === null ? time() : (int) $now;

		if ( ! is_numeric( $activated_at ) || (int) $activated_at <= 0 || (int) $activated_at > $now )
			return 'unknown';

		$days = (int) floor( ( $now - (int) $activated_at ) / DAY_IN_SECONDS );

		if ( $days < 1 )
			return 'under_1d';

		if ( $days <= 7 )
			return '1_7d';

		if ( $days <= 30 )
			return '8_30d';

		return $days <= 90 ? '31_90d' : 'over_90d';
	}
}
