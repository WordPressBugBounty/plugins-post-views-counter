<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

/** Read the two Page Views Count streams against their Start boundaries. */
class Post_Views_Counter_Import_Page_Views_Count_Reader {
	private $runtime;

	public function __construct( $runtime ) {
		$this->runtime = $runtime;
	}

	public function begin() {
		global $wpdb;
		$snapshot = [];
		foreach ( [ 'total', 'daily' ] as $phase ) {
			if ( $this->runtime->source_time_limit_reached() )
				return [ 'code' => 'page_views_count_time_limit' ];
			$table = esc_sql( $wpdb->prefix . 'pvc_' . $phase );
			$wpdb->last_error = '';
			$max = $this->runtime->private_provider_query( 'get_var', "SELECT MAX(id) FROM `{$table}`" );
			if ( $wpdb->last_error !== '' )
				return [ 'code' => 'page_views_' . $phase . '_snapshot_failed' ];
			$snapshot[ $phase ] = (int) $max;
		}
		return [ 'code' => 'ok', 'snapshot' => $snapshot, 'cursor' => [ 'phase' => 'total', 'id' => 0 ] ];
	}

	public function read_step( $state, $budget ) {
		global $wpdb;
		if ( ! is_int( $budget ) || $budget < 1 )
			return [ 'code' => 'invalid_budget' ];
		if ( $this->runtime->source_time_limit_reached() )
			return [ 'code' => 'page_views_count_time_limit' ];
		$limit = min( $budget, Post_Views_Counter_Import::SOURCE_BATCH_SIZE );
		if ( $this->runtime->source_row_limit( 1668 ) < $limit * 5 )
			return [ 'code' => 'page_views_count_work_limit' ];
		$cursor = $state['cursor'];
		$phase = $cursor['phase'];
		$table = esc_sql( $wpdb->prefix . 'pvc_' . $phase );
		$fields = $phase === 'daily' ? 'id, time, postnum, postcount' : 'id, postnum, postcount';
		$wpdb->last_error = '';
		$rows = $this->runtime->private_provider_query( 'get_results', $wpdb->prepare( "SELECT {$fields} FROM `{$table}` WHERE id > %d AND id <= %d ORDER BY id LIMIT %d", $cursor['id'], $state['snapshot'][ $phase ], $limit ), ARRAY_A );
		if ( $wpdb->last_error !== '' || ! is_array( $rows ) )
			return [ 'code' => 'page_views_' . $phase . '_batch_failed' ];
		if ( $this->runtime->source_time_limit_reached() )
			return [ 'code' => 'page_views_count_time_limit' ];
		$types = [];
		if ( ! $this->runtime->resolve_source_post_types( $rows, 'postnum', $types ) )
			return [ 'code' => 'page_views_count_post_lookup_failed' ];
		$entry_rows = [];
		foreach ( $rows as $row ) {
			$next_id = (int) $row['id'];
			if ( $next_id <= $cursor['id'] || $next_id > $state['snapshot'][ $phase ] )
				return [ 'code' => 'page_views_count_cursor_not_advanced' ];
			$cursor['id'] = $next_id;
			$id = $this->runtime->parse_positive_integer( $row['postnum'] );
			$count = $this->runtime->parse_positive_integer( $row['postcount'] );
			if ( ! $id || ! $count || empty( $types[ $id ] ) || ! in_array( $types[ $id ], $state['settings']['post_types_count'], true ) )
				continue;
			if ( $phase === 'total' ) {
				$entry_rows[] = [ 'id' => $id, 'type' => 4, 'period' => 'total', 'count' => $count ];
				continue;
			}
			if ( ! $this->runtime->is_valid_source_date( $row['time'] ) )
				continue;
			$keys = $this->runtime->get_period_keys_from_timestamp( strtotime( $row['time'] . ' 00:00:00' ), false );
			foreach ( [ 'day' => 0, 'week' => 1, 'month' => 2, 'year' => 3 ] as $key => $type )
				$entry_rows[] = [ 'id' => $id, 'type' => $type, 'period' => (string) $keys[ $key ], 'count' => $count ];
		}
		if ( $this->runtime->source_time_limit_reached() )
			return [ 'code' => 'page_views_count_time_limit' ];
		if ( count( $rows ) < $limit || $cursor['id'] >= $state['snapshot'][ $phase ] )
			$cursor = [ 'phase' => $phase === 'total' ? 'daily' : 'done', 'id' => 0 ];
		$progress = $cursor['phase'] === 'done' ? 1 : ( $cursor['phase'] === 'total' ? 0.5 * ( $state['snapshot']['total'] ? $cursor['id'] / $state['snapshot']['total'] : 1 ) : 0.5 + 0.5 * ( $state['snapshot']['daily'] ? $cursor['id'] / $state['snapshot']['daily'] : 0 ) );
		return [ 'code' => 'ok', 'cursor' => $cursor, 'entry' => [ 'rows' => $entry_rows, 'summary' => [] ], 'progress' => min( 1, $progress ) ];
	}

	public function merge_entry( &$stats, &$summary, $entry, $limit ) {
		$types = [ 'daily', 'weekly', 'monthly', 'yearly' ];
		foreach ( $entry['rows'] as $row ) {
			$id = $row['id'];
			if ( ! isset( $stats[ $id ] ) )
				$stats[ $id ] = [ 'daily' => [], 'weekly' => [], 'monthly' => [], 'yearly' => [], 'total' => null ];
			if ( $row['type'] === 4 ) {
				if ( $stats[ $id ]['total'] === null )
					$summary['retained']++;
				$stats[ $id ]['total'] = $row['count'];
				$summary['total_posts'][ $id ] = true;
			} else {
				$type = $types[ $row['type'] ];
				$period = $row['period'];
				if ( ! isset( $stats[ $id ][ $type ][ $period ] ) ) {
					$stats[ $id ][ $type ][ $period ] = 0;
					$summary['retained']++;
				}
				$stats[ $id ][ $type ][ $period ] += $row['count'];
				if ( $row['type'] === 0 ) {
					$summary['daily_views'] += $row['count'];
					$summary['daily_posts'][ $id ] = true;
				}
			}
			if ( $summary['retained'] > $limit )
				return false;
		}
		return true;
	}

	public function message_stats( $stats, $summary ) {
		$totals = [];
		foreach ( $stats as $id => $periods )
			if ( $periods['total'] !== null )
				$totals[ $id ] = $periods['total'];
		[ , , $periods ] = $this->runtime->build_source_tuples( $stats, 'analyze' );
		$result = [ 'total_views' => array_sum( $totals ), 'posts_processed' => count( $totals ), 'periods' => $periods, 'source' => $this->runtime->get_provider_label( 'page_views_count' ) ];
		if ( ! $totals ) {
			$result['period_data_only'] = true;
			$result['posts_processed'] = count( $summary['daily_posts'] );
		} else {
			$only = count( array_diff_key( $summary['daily_posts'], $totals ) );
			if ( $only )
				$result['period_only_posts'] = $only;
		}
		return [ $result, $totals ];
	}

	public function analysis_result( $stats, $summary ) {
		if ( ! $stats )
			return [ 'count' => 0, 'message' => sprintf( __( 'No valid views data found for %s.', 'post-views-counter' ), 'Page Views Count' ) ];
		[ $message, $totals ] = $this->message_stats( $stats, $summary );
		unset( $message['periods'] );
		return [ 'count' => array_sum( $totals ) + $summary['daily_views'], 'message' => $this->runtime->generate_import_message( $message, 'analyze' ) ];
	}
}
