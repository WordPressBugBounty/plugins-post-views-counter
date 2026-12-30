<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

/**
 * Read Statify one single-request batch per step, with the single request's own statements.
 *
 * A batch is the next run of distinct targets after the saved one, in the column's collation, and their grouped
 * history. A collation-equal group of spellings is therefore read whole in one step, so a step's skipped-URL count
 * adds up exactly and no spelling has to be kept between steps.
 */
class Post_Views_Counter_Import_Statify_Reader {
	// Tuples per stored entry: about 100 serialized bytes each, well under the entry ceiling.
	const ENTRY_TUPLES = 4000;

	private $runtime;

	public function __construct( $runtime ) {
		$this->runtime = $runtime;
	}

	private function table() {
		global $wpdb;
		return esc_sql( isset( $wpdb->statify ) ? $wpdb->statify : $wpdb->prefix . 'statify' );
	}

	public function begin() {
		global $wpdb;
		if ( $this->runtime->source_time_limit_reached() )
			return [ 'code' => 'statify_time_limit' ];
		$table = $this->table();
		$wpdb->last_error = '';
		$max = $this->runtime->private_provider_query( 'get_var', "SELECT MAX(id) FROM `{$table}`" );
		if ( $wpdb->last_error !== '' )
			return [ 'code' => 'statify_snapshot_failed' ];
		return [ 'code' => 'ok', 'snapshot' => (int) $max, 'cursor' => [ 'phase' => 'reading', 'target' => null ] ];
	}

	public function read_step( $state, $budget ) {
		global $wpdb;
		if ( ! is_int( $budget ) || $budget < 1 )
			return [ 'code' => 'invalid_budget' ];
		if ( $state['step_count'] >= Post_Views_Counter_Import::MAX_SOURCE_BATCHES )
			return [ 'code' => 'source_batch_limit_exceeded' ];
		$cursor = $state['cursor'];
		$done = [ 'phase' => 'done', 'target' => null ];
		$empty = [ 'rows' => [], 'summary' => [ 'skipped_targets' => 0 ] ];
		if ( ! $state['snapshot'] )
			return [ 'code' => 'ok', 'cursor' => $done, 'entries' => [ $empty ], 'progress' => 1 ];
		if ( $this->runtime->source_time_limit_reached() )
			return [ 'code' => 'statify_time_limit' ];
		$table = $this->table();
		$limit = Post_Views_Counter_Import::SOURCE_BATCH_SIZE;

		// The same statements as the single request's batch.
		$target_query = $cursor['target'] === null
			? $wpdb->prepare( "SELECT DISTINCT target FROM `{$table}` WHERE id <= %d ORDER BY target LIMIT %d", $state['snapshot'], $limit )
			: $wpdb->prepare( "SELECT DISTINCT target FROM `{$table}` WHERE id <= %d AND target > %s ORDER BY target LIMIT %d", $state['snapshot'], $cursor['target'], $limit );
		$wpdb->last_error = '';
		$targets = $this->runtime->private_provider_query( 'get_col', $target_query );
		if ( $wpdb->last_error !== '' || ! is_array( $targets ) )
			return [ 'code' => 'statify_target_batch_failed' ];
		if ( ! $targets )
			return [ 'code' => 'ok', 'cursor' => $done, 'entries' => [ $empty ], 'progress' => 1 ];
		$last = end( $targets );
		if ( ! is_string( $last ) || $last === $cursor['target'] )
			return [ 'code' => 'source_cursor_not_advanced' ];
		if ( $this->runtime->source_time_limit_reached() )
			return [ 'code' => 'statify_time_limit' ];
		$placeholders = implode( ',', array_fill( 0, count( $targets ), '%s' ) );
		$aggregate_query = $wpdb->prepare( "SELECT target, created, COUNT(*) AS views FROM `{$table}` WHERE id <= %d AND target IN ({$placeholders}) GROUP BY target, created ORDER BY target, created", array_merge( [ $state['snapshot'] ], $targets ) );
		$wpdb->last_error = '';
		$rows = $this->runtime->private_provider_query( 'get_results', $aggregate_query, ARRAY_A );
		if ( $wpdb->last_error !== '' || ! is_array( $rows ) )
			return [ 'code' => 'statify_aggregate_batch_failed' ];

		// Mapping is per request, as in the single request; a spelling never recurs in a later batch.
		$this->runtime->statify_post_cache = [];
		$use_gmt = $state['settings']['count_time'] === 'gmt';
		$skipped = [];
		$undated = 0;
		$counts = [];
		foreach ( $rows as $row ) {
			if ( Post_Views_Counter_Import::statify_has_mapping_callbacks() )
				return [ 'code' => 'route_changed' ];
			$content = $this->runtime->map_target_to_content( $row['target'], $state['settings']['post_types_count'], 'statify' );
			if ( isset( $content['status'], $content['error_code'] ) && $content['status'] === 'error' )
				return [ 'code' => $content['error_code'] ];
			$id = isset( $content['content_id'] ) ? (int) $content['content_id'] : 0;
			if ( ! $id || ( isset( $content['content_type'] ) && $content['content_type'] !== 'post' ) ) {
				$skipped[ $row['target'] ] = true;
				continue;
			}
			$views = (int) $row['views'];
			$keys = $this->runtime->get_period_keys_from_timestamp( strtotime( $row['created'] ), $use_gmt );
			// Summed within the batch, as the single request sums them; the final write sums the batches.
			// A view without a calendar date counts toward the lifetime total only.
			if ( $this->runtime->has_calendar_periods( $row['created'], $keys ) ) {
				foreach ( [ 'day' => 0, 'week' => 1, 'month' => 2, 'year' => 3 ] as $key => $type ) {
					$period = (string) $keys[ $key ];
					$counts[ $id ][ $type ][ $period ] = ( isset( $counts[ $id ][ $type ][ $period ] ) ? $counts[ $id ][ $type ][ $period ] : 0 ) + $views;
				}
			} else {
				$undated += $views;
			}
			$counts[ $id ][4]['total'] = ( isset( $counts[ $id ][4]['total'] ) ? $counts[ $id ][4]['total'] : 0 ) + $views;
		}
		$tuples = [];
		foreach ( $counts as $id => $types )
			foreach ( $types as $type => $periods )
				foreach ( $periods as $period => $count )
					$tuples[] = [ 'id' => $id, 'type' => $type, 'period' => (string) $period, 'count' => $count ];
		if ( $this->runtime->source_time_limit_reached() )
			return [ 'code' => 'statify_time_limit' ];

		// Split the batch over entries; its skipped and undated counts are stored once, in the first.
		$entries = [];
		foreach ( $tuples ? array_chunk( $tuples, self::ENTRY_TUPLES ) : [ [] ] as $index => $chunk )
			$entries[] = [ 'rows' => $chunk, 'summary' => [ 'skipped_targets' => $index === 0 ? count( $skipped ) : 0, 'undated_views' => $index === 0 ? $undated : 0 ] ];
		$next = count( $targets ) < $limit ? $done : [ 'phase' => 'reading', 'target' => $last ];
		return [ 'code' => 'ok', 'cursor' => $next, 'entries' => $entries, 'progress' => $next['phase'] === 'done' ? 1 : 0 ];
	}

	public function merge_entry( &$stats, &$summary, $entry, $limit ) {
		$summary['skipped_targets'] += $entry['summary']['skipped_targets'];
		// Entries staged without an undated count had none.
		$summary['undated_views'] = ( isset( $summary['undated_views'] ) ? $summary['undated_views'] : 0 ) + ( isset( $entry['summary']['undated_views'] ) ? $entry['summary']['undated_views'] : 0 );
		$types = [ 'daily', 'weekly', 'monthly', 'yearly' ];
		foreach ( $entry['rows'] as $row ) {
			$id = $row['id'];
			if ( ! isset( $stats[ $id ] ) )
				$stats[ $id ] = [ 'daily' => [], 'weekly' => [], 'monthly' => [], 'yearly' => [], 'total' => 0 ];
			if ( $row['type'] === 4 ) {
				if ( ! isset( $summary['total_posts'][ $id ] ) ) {
					$summary['total_posts'][ $id ] = true;
					$summary['retained']++;
				}
				$stats[ $id ]['total'] += $row['count'];
			} else {
				$type = $types[ $row['type'] ];
				if ( ! isset( $stats[ $id ][ $type ][ $row['period'] ] ) ) {
					$stats[ $id ][ $type ][ $row['period'] ] = 0;
					$summary['retained']++;
				}
				$stats[ $id ][ $type ][ $row['period'] ] += $row['count'];
			}
			if ( $summary['retained'] > $limit )
				return false;
		}
		return true;
	}

	public function additional_info( $mode, $summary ) {
		return $this->runtime->statify_additional_info( $mode, $summary['skipped_targets'], isset( $summary['undated_views'] ) ? $summary['undated_views'] : 0 );
	}

	public function analysis_result( $stats, $summary ) {
		if ( ! $stats )
			return [ 'count' => 0, 'message' => sprintf( __( 'No valid views data found for %s.', 'post-views-counter' ), 'Statify' ) ];
		[ $totals, , $periods ] = $this->runtime->build_source_tuples( $stats, 'analyze' );
		$message = [ 'total_views' => array_sum( $totals ), 'posts_processed' => count( $totals ), 'periods' => $periods, 'source' => $this->runtime->get_provider_label( 'statify' ) ];
		$info = $this->additional_info( 'analyze', $summary );
		if ( $info )
			$message['additional_info'] = $info;
		$message = apply_filters( 'pvc_import_message_stats', $message, [ 'mode' => 'analyze', 'source' => 'statify' ] );
		return [ 'count' => array_sum( $totals ), 'message' => $this->runtime->generate_import_message( $message, 'analyze' ) ];
	}
}
