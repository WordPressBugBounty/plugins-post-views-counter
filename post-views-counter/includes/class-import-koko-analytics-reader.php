<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

/** Bounded, resumable reads of Koko Analytics date/post aggregates. */
class Post_Views_Counter_Import_Koko_Analytics_Reader {
	private $runtime;

	public function __construct( $runtime ) {
		$this->runtime = $runtime;
	}

	public function begin( $interval ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'koko_analytics_post_stats' );
		$column = $interval['number'] > 0 ? 'visitors' : 'pageviews';
		if ( $this->runtime->source_time_limit_reached() )
			return [ 'code' => 'koko_analytics_time_limit' ];
		$wpdb->last_error = '';
		$columns = $this->runtime->private_provider_query( 'get_col', "SHOW COLUMNS FROM `{$table}`" );
		if ( $wpdb->last_error !== '' || ! is_array( $columns ) )
			return [ 'code' => 'koko_shape_query_failed' ];
		if ( array_diff( [ 'date', 'post_id', $column ], $columns ) )
			return [ 'code' => 'koko_shape_failed' ];
		$wpdb->last_error = '';
		$max = $this->runtime->private_provider_query( 'get_var', "SELECT MAX(`date`) FROM `{$table}`" );
		if ( $wpdb->last_error !== '' )
			return [ 'code' => 'koko_snapshot_failed' ];
		$other = 0;
		$dates = 0;
		if ( $max !== null ) {
			if ( $this->runtime->source_time_limit_reached() )
				return [ 'code' => 'koko_analytics_time_limit' ];
			$wpdb->last_error = '';
			$summary = $this->runtime->private_provider_query( 'get_row', $wpdb->prepare( "SELECT SUM(`post_id` = 0) AS other_rows, COUNT(DISTINCT `date`) AS dates FROM `{$table}` WHERE `date` <= %s", $max ), ARRAY_A );
			if ( $wpdb->last_error !== '' || ! is_array( $summary ) )
				return [ 'code' => 'koko_summary_failed' ];
			$other = (int) $summary['other_rows'];
			$dates = (int) $summary['dates'];
		}
		return [ 'code' => 'ok', 'snapshot' => [ 'max' => $max, 'column' => $column, 'path' => in_array( 'path_id', $columns, true ), 'other_rows' => $other, 'dates' => $dates ], 'cursor' => [ 'phase' => 'reading', 'date' => '', 'post_id' => 0, 'dates_done' => 0 ] ];
	}

	public function read_step( $state, $budget ) {
		global $wpdb;
		if ( ! is_int( $budget ) || $budget < 1 )
			return [ 'code' => 'invalid_budget' ];
		if ( $this->runtime->source_time_limit_reached() )
			return [ 'code' => 'koko_analytics_time_limit' ];
		$limit = min( $budget, Post_Views_Counter_Import::SOURCE_BATCH_SIZE );
		if ( $this->runtime->source_row_limit( 1658 ) < $limit * 5 )
			return [ 'code' => 'koko_work_limit' ];
		$snapshot = $state['snapshot'];
		$cursor = $state['cursor'];
		$rows = [];
		if ( $snapshot['max'] !== null ) {
			$table = esc_sql( $wpdb->prefix . 'koko_analytics_post_stats' );
			$column = $snapshot['column'];
			$unmigrated = $snapshot['path'] ? "SUM(`path_id` IS NULL AND `{$column}` > 0)" : '0';
			$where = $wpdb->prepare( '`date` <= %s', $snapshot['max'] );
			if ( $cursor['date'] !== '' )
				$where .= $wpdb->prepare( ' AND (`date` > %s OR (`date` = %s AND `post_id` > %d))', $cursor['date'], $cursor['date'], $cursor['post_id'] );
			$wpdb->last_error = '';
			$rows = $this->runtime->private_provider_query( 'get_results', $wpdb->prepare( "SELECT `date`, `post_id`, SUM(`{$column}`) AS views, COUNT(*) AS source_rows, {$unmigrated} AS unmigrated_rows FROM `{$table}` WHERE `post_id` > 0 AND {$where} GROUP BY `date`, `post_id` ORDER BY `date`, `post_id` LIMIT %d", $limit ), ARRAY_A );
			if ( $wpdb->last_error !== '' || ! is_array( $rows ) )
				return [ 'code' => 'koko_aggregate_batch_failed' ];
		}
		if ( $this->runtime->source_time_limit_reached() )
			return [ 'code' => 'koko_analytics_time_limit' ];
		$types = [];
		if ( ! $this->runtime->resolve_source_post_types( $rows, 'post_id', $types ) )
			return [ 'code' => 'koko_post_lookup_failed' ];
		$stats = [];
		$summary = [ 'other_rows' => $state['step_count'] === 0 ? $snapshot['other_rows'] : 0, 'skipped_rows' => 0, 'unmigrated_rows' => 0, 'date_min' => 0, 'date_max' => 0, 'pageviews' => $snapshot['column'] === 'pageviews' ? 1 : 0 ];
		foreach ( $rows as $row ) {
			$cursor['date'] = $row['date'];
			$cursor['post_id'] = (int) $row['post_id'];
			$id = $this->runtime->parse_positive_integer( $row['post_id'] );
			$count = $this->runtime->parse_positive_integer( $row['views'] );
			if ( ! $id || empty( $types[ $id ] ) || ! in_array( $types[ $id ], $state['settings']['post_types_count'], true ) ) {
				$summary['skipped_rows'] += (int) $row['source_rows'];
				continue;
			}
			if ( ! $count || ! $this->runtime->is_valid_source_date( $row['date'] ) )
				continue;
			$summary['unmigrated_rows'] += (int) $row['unmigrated_rows'];
			$keys = $this->runtime->get_period_keys_from_timestamp( strtotime( $row['date'] . ' 00:00:00' ), false );
			$this->runtime->accumulate_source_count( $stats, $id, $keys, $count );
			$date = (int) str_replace( '-', '', $row['date'] );
			$summary['date_min'] = $summary['date_min'] ? min( $summary['date_min'], $date ) : $date;
			$summary['date_max'] = max( $summary['date_max'], $date );
		}
		$entry_rows = [];
		foreach ( $stats as $id => $periods ) {
			foreach ( [ 'daily' => 0, 'weekly' => 1, 'monthly' => 2, 'yearly' => 3 ] as $key => $type )
				foreach ( $periods[ $key ] as $period => $count )
					$entry_rows[] = [ 'id' => (int) $id, 'type' => $type, 'period' => (string) $period, 'count' => (int) $count ];
			$entry_rows[] = [ 'id' => (int) $id, 'type' => 4, 'period' => 'total', 'count' => (int) $periods['total'] ];
		}
		if ( count( $rows ) < $limit ) {
			$cursor['phase'] = 'done';
			$cursor['dates_done'] = $snapshot['dates'];
		} elseif ( $cursor['date'] !== $state['cursor']['date'] ) {
			if ( $this->runtime->source_time_limit_reached() )
				return [ 'code' => 'koko_analytics_time_limit' ];
			$wpdb->last_error = '';
			$done = $this->runtime->private_provider_query( 'get_var', $wpdb->prepare( "SELECT COUNT(DISTINCT `date`) FROM `{$table}` WHERE `date` < %s", $cursor['date'] ) );
			if ( $wpdb->last_error !== '' )
				return [ 'code' => 'koko_summary_failed' ];
			// A consumed date still counts if it was pruned before this step.
			$previous = $state['cursor']['dates_done'] + ( $state['cursor']['date'] !== '' ? 1 : 0 );
			$cursor['dates_done'] = min( $snapshot['dates'], max( $previous, (int) $done ) );
		}
		return [ 'code' => 'ok', 'cursor' => $cursor, 'entry' => [ 'rows' => $entry_rows, 'summary' => $summary ], 'progress' => $snapshot['dates'] ? min( 1, $cursor['dates_done'] / $snapshot['dates'] ) : 1 ];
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
				$stats[ $id ]['total'] += $row['count'];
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
		foreach ( [ 'other_rows', 'skipped_rows', 'unmigrated_rows' ] as $key )
			$summary[ $key ] = ( isset( $summary[ $key ] ) ? $summary[ $key ] : 0 ) + $entry['summary'][ $key ];
		$date = $entry['summary']['date_min'];
		if ( $date && ( ! $summary['date_min'] || $date < $summary['date_min'] ) )
			$summary['date_min'] = $date;
		$summary['date_max'] = max( $summary['date_max'], $entry['summary']['date_max'] );
		$summary['pageviews'] = $entry['summary']['pageviews'];
		return true;
	}

	public function analysis_result( $stats, $summary ) {
		[ $totals, , $period_counts ] = $this->runtime->build_source_tuples( $stats, 'analyze' );
		$message_stats = [ 'total_views' => array_sum( $totals ), 'posts_processed' => count( $totals ), 'periods' => $period_counts, 'source' => $this->runtime->get_provider_label( 'koko_analytics' ) ];
		$message = $this->runtime->generate_import_message( $message_stats, 'analyze' );
		$format = static function ( $date ) {
			if ( ! $date ) return '—';
			$date = str_pad( (string) $date, 8, '0', STR_PAD_LEFT );
			return substr( $date, 0, 4 ) . '-' . substr( $date, 4, 2 ) . '-' . substr( $date, 6, 2 );
		};
		$message .= ' ' . sprintf( __( 'Column: %1$s. Date range: %2$s to %3$s. Other-page rows skipped: %4$s. Untracked or missing post rows skipped: %5$s.', 'post-views-counter' ), $summary['pageviews'] ? 'pageviews' : 'visitors', $format( $summary['date_min'] ), $format( $summary['date_max'] ), number_format_i18n( $summary['other_rows'] ), number_format_i18n( $summary['skipped_rows'] ) );
		if ( $summary['unmigrated_rows'] > 0 )
			$message .= ' ' . sprintf( __( 'Rows not yet migrated by Koko (included): %s.', 'post-views-counter' ), number_format_i18n( $summary['unmigrated_rows'] ) );
		return [ 'count' => array_sum( $totals ), 'message' => $message ];
	}
}
