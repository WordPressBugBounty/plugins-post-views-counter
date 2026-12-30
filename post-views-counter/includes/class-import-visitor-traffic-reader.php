<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

/** Bounded, resumable reads of Visitor Traffic's shared Views tables. */
class Post_Views_Counter_Import_Visitor_Traffic_Reader {
	private $runtime;

	public function __construct( $runtime ) {
		$this->runtime = $runtime;
	}

	public function begin( $settings ) {
		global $wpdb;
		if ( $this->runtime->source_time_limit_reached() )
			return [ 'code' => 'visitor_traffic_time_limit' ];
		$wpdb->last_error = '';
		$columns = $this->runtime->private_provider_query( 'get_col', 'SHOW COLUMNS FROM `ahc_hits`' );
		if ( $wpdb->last_error !== '' || array_diff( [ 'hit_id', 'hit_page_id', 'hit_page_title', 'hit_date', 'hit_time' ], $columns ) || ( is_multisite() && ! in_array( 'site_id', $columns, true ) ) )
			return [ 'code' => 'visitor_traffic_shape_failed' ];
		$site = is_multisite() ? get_current_blog_id() : 1;
		$site_sql = in_array( 'site_id', $columns, true ) ? $wpdb->prepare( ' AND `site_id` = %d', $site ) : '';
		$wpdb->last_error = '';
		$id = $this->runtime->private_provider_query( 'get_var', "SELECT MAX(`hit_id`) FROM `ahc_hits` WHERE 1=1{$site_sql}" );
		if ( $wpdb->last_error !== '' )
			return [ 'code' => 'visitor_traffic_snapshot_failed' ];
		if ( $this->runtime->source_time_limit_reached() )
			return [ 'code' => 'visitor_traffic_time_limit' ];
		$wpdb->last_error = '';
		$range = $this->runtime->private_provider_query( 'get_row', $wpdb->prepare( "SELECT MIN(TIMESTAMP(`hit_date`, `hit_time`)) AS first_hit, MAX(TIMESTAMP(`hit_date`, `hit_time`)) AS last_hit FROM `ahc_hits` WHERE `hit_id` <= %d{$site_sql}", (int) $id ), ARRAY_A );
		if ( $wpdb->last_error !== '' || ! is_array( $range ) )
			return [ 'code' => 'visitor_traffic_range_failed' ];
		$utc = new DateTimeZone( 'UTC' );
		$zone = $settings['count_time'] === 'gmt' ? $utc : new DateTimeZone( $settings['timezone'] );
		$first = $range['first_hit'] ? new DateTimeImmutable( ( new DateTimeImmutable( $range['first_hit'], $utc ) )->setTimezone( $zone )->format( 'Y-m-d' ), $utc ) : null;
		$last = $range['last_hit'] ? new DateTimeImmutable( ( new DateTimeImmutable( $range['last_hit'], $utc ) )->setTimezone( $zone )->format( 'Y-m-d' ), $utc ) : null;
		if ( $first ) {
			$start = ( new DateTimeImmutable( $range['first_hit'], $utc ) )->getTimestamp();
			$end = ( new DateTimeImmutable( $range['last_hit'], $utc ) )->getTimestamp();
			$transitions = $zone->getTransitions( $start, $end + 1 );
			if ( $transitions !== false ) {
				foreach ( $transitions as $transition ) {
					foreach ( [ max( $start, $transition['ts'] - 1 ), $transition['ts'] ] as $timestamp ) {
						$date = new DateTimeImmutable( ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $zone )->format( 'Y-m-d' ), $utc );
						$first = min( $first, $date );
						$last = max( $last, $date );
					}
				}
			}
			if ( $last < $first )
				[ $first, $last ] = [ $last, $first ];
		}
		if ( $this->runtime->source_time_limit_reached() )
			return [ 'code' => 'visitor_traffic_time_limit' ];
		$wpdb->last_error = '';
		$previous = $wpdb->suppress_errors( true );
		$title = $wpdb->get_var( 'SHOW CREATE TABLE `ahc_title_traffic`' );
		$missing = $wpdb->last_error !== '' && $wpdb->dbh instanceof mysqli && mysqli_errno( $wpdb->dbh ) === 1146;
		$wpdb->suppress_errors( $previous );
		if ( ! $missing && ( $wpdb->last_error !== '' || $title !== 'ahc_title_traffic' ) )
			return [ 'code' => 'visitor_traffic_title_probe_failed' ];
		$title_site = false;
		$has_title = false;
		if ( ! $missing ) {
			if ( $this->runtime->source_time_limit_reached() )
				return [ 'code' => 'visitor_traffic_time_limit' ];
			$wpdb->last_error = '';
			$title_columns = $this->runtime->private_provider_query( 'get_col', 'SHOW COLUMNS FROM `ahc_title_traffic`' );
			if ( $wpdb->last_error !== '' )
				return [ 'code' => 'visitor_traffic_title_shape_failed' ];
			$title_site = in_array( 'site_id', $title_columns, true );
			$has_title = ! array_diff( [ 'til_page_id', 'til_hits' ], $title_columns ) && ( ! is_multisite() || $title_site );
		}
		$snapshot = [ 'id' => (int) $id, 'site' => $site, 'hit_site' => in_array( 'site_id', $columns, true ), 'title_site' => $title_site, 'has_title' => $has_title, 'first' => $first ? $first->format( 'Y-m-d' ) : '', 'last' => $last ? $last->format( 'Y-m-d' ) : '', 'days' => $first ? $first->diff( $last )->days + 1 : 0 ];
		return [ 'code' => 'ok', 'snapshot' => $snapshot, 'cursor' => [ 'phase' => $first ? 'days' : 'totals', 'day' => $snapshot['first'], 'last' => null, 'days_done' => 0 ] ];
	}

	/** A local day can map to disjoint UTC spans when clocks roll back across midnight. */
	private function day_spans( $day, $zone, $days = 1 ) {
		$midnight = $day->getTimestamp();
		$start = $midnight - 3 * DAY_IN_SECONDS;
		$end = $midnight + ( $days + 2 ) * DAY_IN_SECONDS;
		$transitions = $zone->getTransitions( $start, $end );
		if ( $transitions === false )
			$transitions = [ [ 'ts' => $start, 'offset' => $zone->getOffset( $day ) ] ];
		$spans = [];
		foreach ( $transitions as $index => $transition ) {
			$from = max( $transition['ts'], $midnight - $transition['offset'] );
			$to = min( isset( $transitions[ $index + 1 ] ) ? $transitions[ $index + 1 ]['ts'] : $end, $midnight + $days * DAY_IN_SECONDS - $transition['offset'] );
			if ( $from >= $to )
				continue;
			$last = count( $spans ) - 1;
			if ( $last >= 0 && $spans[ $last ][1] === $from )
				$spans[ $last ][1] = $to;
			else
				$spans[] = [ $from, $to ];
		}
		return $spans;
	}

	public function read_step( $state, $budget ) {
		global $wpdb;
		if ( ! is_int( $budget ) || $budget < 1 )
			return [ 'code' => 'invalid_budget' ];
		if ( $this->runtime->source_time_limit_reached() )
			return [ 'code' => 'visitor_traffic_time_limit' ];
		$limit = min( $budget, Post_Views_Counter_Import::SOURCE_BATCH_SIZE );
		if ( $this->runtime->source_row_limit( 1668 ) < $limit * 5 )
			return [ 'code' => 'visitor_traffic_work_limit' ];
		$snapshot = $state['snapshot'];
		$cursor = $state['cursor'];
		$daily = $cursor['phase'] === 'days';
		$rows = [];
		$field = $daily ? 'hit_page_id' : 'til_page_id';
		if ( $daily ) {
			$utc = new DateTimeZone( 'UTC' );
			$zone = $state['settings']['count_time'] === 'gmt' ? $utc : new DateTimeZone( $state['settings']['timezone'] );
			$site = $snapshot['hit_site'] ? $wpdb->prepare( ' AND `site_id` = %d', $snapshot['site'] ) : '';
			$started = microtime( true );
			$reads = 0;
			$days = 0;
			$gap_checked = false;
			while ( $cursor['phase'] === 'days' && $days < $limit && count( $rows ) < $limit && $reads < 16 ) {
				if ( $this->runtime->source_time_limit_reached() )
					return [ 'code' => 'visitor_traffic_time_limit' ];
				if ( $days && microtime( true ) - $started >= 0.25 )
					break;
				$day = new DateTimeImmutable( $cursor['day'], $utc );
				$spans = $this->day_spans( $day, $zone );
				$page = [];
				$fresh = $cursor['last'] === null;
				$page_limit = $limit - count( $rows );
				if ( $spans ) {
					$params = [ $snapshot['id'], gmdate( 'Y-m-d', $spans[0][0] ), gmdate( 'Y-m-d', $spans[ count( $spans ) - 1 ][1] ) ];
					$bounds = [];
					foreach ( $spans as $span ) {
						$bounds[] = '(TIMESTAMP(`hit_date`, `hit_time`) >= %s AND TIMESTAMP(`hit_date`, `hit_time`) < %s)';
						$params[] = gmdate( 'Y-m-d H:i:s', $span[0] );
						$params[] = gmdate( 'Y-m-d H:i:s', $span[1] );
					}
					$after = '';
					if ( ! $fresh ) {
						$after = ' AND BINARY `hit_page_id` > BINARY %s';
						$params[] = $cursor['last'];
					}
					$params[] = $page_limit;
					$wpdb->last_error = '';
					$reads++;
					$page = $this->runtime->private_provider_query( 'get_results', $wpdb->prepare( "SELECT BINARY `hit_page_id` AS `hit_page_id`, SUM(CASE WHEN BINARY `hit_page_id` = '1' AND BINARY `hit_page_title` = 'First Visit' THEN 0 ELSE 1 END) AS views FROM `ahc_hits` WHERE `hit_id` <= %d{$site} AND `hit_date` BETWEEN %s AND %s AND (" . implode( ' OR ', $bounds ) . "){$after} GROUP BY BINARY `hit_page_id` ORDER BY BINARY `hit_page_id` LIMIT %d", $params ), ARRAY_A );
					if ( $wpdb->last_error !== '' || ! is_array( $page ) )
						return [ 'code' => 'visitor_traffic_hits_failed' ];
				}
				foreach ( $page as $row ) {
					$row['day'] = $cursor['day'];
					$rows[] = $row;
				}
				if ( count( $page ) === $page_limit ) {
					$cursor['last'] = end( $page )[ $field ];
					break;
				}
				$cursor['days_done']++;
				$days++;
				$cursor['last'] = null;
				if ( $cursor['day'] === $snapshot['last'] ) {
					$cursor['phase'] = 'totals';
					break;
				}
				$cursor['day'] = $day->modify( '+1 day' )->format( 'Y-m-d' );
				// A single existence query can prove the rest of this bounded window empty.
				$remaining = min( $limit - $days, $snapshot['days'] - $cursor['days_done'] );
				if ( $fresh && ! $page && ! $gap_checked && $remaining > 0 && $reads < 16 && microtime( true ) - $started < 0.25 ) {
					if ( $this->runtime->source_time_limit_reached() )
						return [ 'code' => 'visitor_traffic_time_limit' ];
					$gap_checked = true;
					$gap_day = new DateTimeImmutable( $cursor['day'], $utc );
					$spans = $this->day_spans( $gap_day, $zone, $remaining );
					$found = null;
					if ( $spans ) {
						$params = [ $snapshot['id'], gmdate( 'Y-m-d', $spans[0][0] ), gmdate( 'Y-m-d', $spans[ count( $spans ) - 1 ][1] ) ];
						$bounds = [];
						foreach ( $spans as $span ) {
							$bounds[] = '(TIMESTAMP(`hit_date`, `hit_time`) >= %s AND TIMESTAMP(`hit_date`, `hit_time`) < %s)';
							$params[] = gmdate( 'Y-m-d H:i:s', $span[0] );
							$params[] = gmdate( 'Y-m-d H:i:s', $span[1] );
						}
						$wpdb->last_error = '';
						$reads++;
						$found = $this->runtime->private_provider_query( 'get_var', $wpdb->prepare( "SELECT 1 FROM `ahc_hits` WHERE `hit_id` <= %d{$site} AND `hit_date` BETWEEN %s AND %s AND (" . implode( ' OR ', $bounds ) . ') LIMIT 1', $params ) );
						if ( $wpdb->last_error !== '' )
							return [ 'code' => 'visitor_traffic_hits_failed' ];
					}
					if ( $found === null ) {
						$cursor['days_done'] += $remaining;
						$days += $remaining;
						if ( $cursor['days_done'] === $snapshot['days'] )
							$cursor['phase'] = 'totals';
						else
							$cursor['day'] = $gap_day->modify( '+' . $remaining . ' days' )->format( 'Y-m-d' );
					}
				}
			}
		} elseif ( $snapshot['has_title'] ) {
			$site = $snapshot['title_site'] ? $wpdb->prepare( ' AND `site_id` = %d', $snapshot['site'] ) : '';
			$params = [];
			$after = '';
			if ( $cursor['last'] !== null ) {
				$after = ' AND BINARY `til_page_id` > BINARY %s';
				$params[] = $cursor['last'];
			}
			$params[] = $limit;
			$wpdb->last_error = '';
			$rows = $this->runtime->private_provider_query( 'get_results', $wpdb->prepare( "SELECT BINARY `til_page_id` AS `til_page_id`, SUM(`til_hits`) AS views FROM `ahc_title_traffic` WHERE 1=1{$site}{$after} GROUP BY BINARY `til_page_id` ORDER BY BINARY `til_page_id` LIMIT %d", $params ), ARRAY_A );
			if ( $wpdb->last_error !== '' || ! is_array( $rows ) )
				return [ 'code' => 'visitor_traffic_totals_failed' ];
		}
		if ( $this->runtime->source_time_limit_reached() )
			return [ 'code' => 'visitor_traffic_time_limit' ];
		$eligible = array_filter( $rows, function ( $row ) use ( $field ) {
			return preg_match( '/^[1-9][0-9]*$/D', $row[ $field ] ) === 1 && $this->runtime->parse_positive_integer( $row['views'] );
		} );
		$types = [];
		if ( ! $this->runtime->resolve_source_post_types( $eligible, $field, $types ) )
			return [ 'code' => 'visitor_traffic_post_lookup_failed' ];
		$stats = [];
		foreach ( $eligible as $row ) {
			$id = $this->runtime->parse_positive_integer( $row[ $field ] );
			$count = $this->runtime->parse_positive_integer( $row['views'] );
			if ( ! $id || empty( $types[ $id ] ) || ! in_array( $types[ $id ], $state['settings']['post_types_count'], true ) )
				continue;
			if ( $daily ) {
				$keys = $this->runtime->get_period_keys_from_timestamp( strtotime( $row['day'] . ' 00:00:00 UTC' ), true );
				$this->runtime->accumulate_source_count( $stats, $id, $keys, $count );
			} else {
				$stats[ $id ] = [ 'daily' => [], 'weekly' => [], 'monthly' => [], 'yearly' => [], 'total' => $count ];
			}
		}
		$entry_rows = [];
		foreach ( $stats as $id => $periods ) {
			foreach ( [ 'daily' => 0, 'weekly' => 1, 'monthly' => 2, 'yearly' => 3 ] as $key => $type )
				foreach ( $periods[ $key ] as $period => $count )
					$entry_rows[] = [ 'id' => (int) $id, 'type' => $type, 'period' => (string) $period, 'count' => (int) $count ];
			$entry_rows[] = [ 'id' => (int) $id, 'type' => 4, 'period' => 'total', 'count' => (int) $periods['total'] ];
		}
		$summary = [ 'title' => $daily ? 0 : 1, 'date_min' => (int) str_replace( '-', '', $snapshot['first'] ), 'date_max' => (int) str_replace( '-', '', $snapshot['last'] ) ];
		if ( ! $daily ) {
			if ( count( $rows ) === $limit )
				$cursor['last'] = end( $rows )[ $field ];
			else {
				$cursor['phase'] = 'done';
				$cursor['last'] = null;
			}
		}
		if ( $this->runtime->source_time_limit_reached() )
			return [ 'code' => 'visitor_traffic_time_limit' ];
		return [ 'code' => 'ok', 'cursor' => $cursor, 'entry' => [ 'rows' => $entry_rows, 'summary' => $summary ], 'progress' => $snapshot['days'] ? $cursor['days_done'] / $snapshot['days'] : 1 ];
	}

	public function merge_entry( &$stats, &$summary, $entry, $limit ) {
		$types = [ 'daily', 'weekly', 'monthly', 'yearly', 'total' ];
		foreach ( $entry['rows'] as $row ) {
			$id = $row['id'];
			$type = $types[ $row['type'] ];
			if ( ! isset( $stats[ $id ] ) )
				$stats[ $id ] = [ 'daily' => [], 'weekly' => [], 'monthly' => [], 'yearly' => [], 'total' => 0 ];
			if ( $type === 'total' ) {
				if ( ! isset( $summary['total_posts'][ $id ] ) ) {
					$summary['total_posts'][ $id ] = true;
					$summary['retained']++;
				}
				if ( $entry['summary']['title'] ) {
					if ( ! isset( $summary['daily_posts'][ $id ] ) )
						$summary['totals_only_posts']++;
					$stats[ $id ]['total'] = max( $stats[ $id ]['total'], $row['count'] );
				} else {
					$summary['daily_posts'][ $id ] = true;
					$summary['daily_views'] += $row['count'];
					$stats[ $id ]['total'] += $row['count'];
				}
			} else {
				$period = $row['period'];
				if ( ! isset( $stats[ $id ][ $type ][ $period ] ) ) {
					$stats[ $id ][ $type ][ $period ] = 0;
					$summary['retained']++;
				}
				$stats[ $id ][ $type ][ $period ] += $row['count'];
			}
			if ( $summary['retained'] > $limit )
				return false;
		}
		$summary['date_min'] = $entry['summary']['date_min'];
		$summary['date_max'] = $entry['summary']['date_max'];
		return true;
	}

	public function analysis_result( $stats, $summary ) {
		[ $totals, , $period_counts ] = $this->runtime->build_source_tuples( $stats, 'analyze' );
		$message_stats = [ 'total_views' => array_sum( $totals ), 'posts_processed' => count( $totals ), 'periods' => $period_counts, 'source' => $this->runtime->get_provider_label( 'visitor_traffic' ) ];
		$message = $this->runtime->generate_import_message( $message_stats, 'analyze' );
		$format = static function ( $date ) {
			if ( ! $date )
				return '—';
			$date = str_pad( (string) $date, 8, '0', STR_PAD_LEFT );
			return substr( $date, 0, 4 ) . '-' . substr( $date, 4, 2 ) . '-' . substr( $date, 6, 2 );
		};
		$message .= ' ' . sprintf( __( 'Kept days: %1$s to %2$s. Posts known only from totals: %3$s. Views only in totals: %4$s.', 'post-views-counter' ), $format( $summary['date_min'] ), $format( $summary['date_max'] ), number_format_i18n( $summary['totals_only_posts'] ), number_format_i18n( array_sum( $totals ) - $summary['daily_views'] ) );
		return [ 'count' => array_sum( $totals ), 'message' => $message ];
	}
}
