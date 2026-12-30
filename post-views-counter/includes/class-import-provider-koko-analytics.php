<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

class Post_Views_Counter_Import_Provider_Koko_Analytics {
	private $importer;
	private $runtime;
	private $writer;

	public function __construct( $importer, $runtime, $writer ) {
		$this->importer = $importer;
		$this->runtime = $runtime;
		$this->writer = $writer;
	}

	public function is_koko_analytics_available() {
		global $wpdb;
		$table = $wpdb->prefix . 'koko_analytics_post_stats';
		return $this->runtime->private_provider_query( 'get_var', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}

	/** Select the source metric according to the normalized Count Interval. */
	private function koko_analytics_column() {
		$pvc = Post_Views_Counter();
		$interval = $pvc->normalize_time_between_counts( isset( $pvc->options['general']['time_between_counts'] ) ? $pvc->options['general']['time_between_counts'] : null );
		return $interval['number'] > 0 ? 'visitors' : 'pageviews';
	}

	public function render_provider_koko_analytics() {
		$provider = $this->importer->get_provider( 'koko_analytics' );
		$description = $this->runtime->generate_provider_description( $provider['supports'], 'koko_analytics' );
		return '<div class="pvc-provider-fields"><p class="description">' . esc_html( $description ) . '</p></div>';
	}

	public function sanitize_provider_koko_analytics( $inputs ) {
		return [];
	}

	public function analyse_provider_koko_analytics( $inputs ) {
		return $this->process_koko_analytics_provider( 'analyze', 'merge' );
	}

	public function import_provider_koko_analytics( $inputs, $strategy ) {
		return $this->process_koko_analytics_provider( 'import', $strategy );
	}

	/** Read bounded date/post aggregates, then write Views through the shared provider writer. */
	private function process_koko_analytics_provider( $mode, $strategy ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'koko_analytics_post_stats' );
		$column = $this->koko_analytics_column();
		$start = microtime( true );
		if ( $mode === 'import' ) {
			$this->runtime->start_import_diagnostics( 'koko_analytics', 'source' );
		}

		$wpdb->last_error = '';
		$columns = $this->runtime->private_provider_query( 'get_col', "SHOW COLUMNS FROM `{$table}`" );
		if ( $wpdb->last_error !== '' ) {
			return $this->koko_analytics_error( $mode, 'koko_shape_query_failed' );
		}
		if ( array_diff( [ 'date', 'post_id', $column ], $columns ) ) {
			$message = __( 'Update Koko Analytics and let it finish its database update before importing.', 'post-views-counter' );
			return $mode === 'import' ? [ 'success' => false, 'type' => 'error', 'message' => $message ] : [ 'count' => 0, 'type' => 'error', 'message' => $message ];
		}

		if ( $this->runtime->source_time_limit_reached() ) {
			return $this->runtime->source_time_limit_result( 'koko_analytics', $mode );
		}
		$wpdb->last_error = '';
		$snapshot = $this->runtime->private_provider_query( 'get_var', "SELECT MAX(`date`) FROM `{$table}`" );
		if ( $wpdb->last_error !== '' ) {
			return $this->koko_analytics_error( $mode, 'koko_snapshot_failed' );
		}
		$other_rows = 0;
		$unmigrated_rows = 0;
		if ( $snapshot !== null ) {
			if ( $this->runtime->source_time_limit_reached() ) {
				return $this->runtime->source_time_limit_result( 'koko_analytics', $mode );
			}
			$wpdb->last_error = '';
			$summary = $this->runtime->private_provider_query( 'get_row', $wpdb->prepare( "SELECT SUM(`post_id` = 0) AS other_rows FROM `{$table}` WHERE `date` <= %s", $snapshot ), ARRAY_A );
			if ( $wpdb->last_error !== '' || ! is_array( $summary ) ) {
				return $this->koko_analytics_error( $mode, 'koko_summary_failed' );
			}
			$other_rows = (int) $summary['other_rows'];
		}

		$stats = [];
		$post_types = [];
		$skipped_rows = 0;
		$raw_rows = 0;
		$date_min = '';
		$date_max = '';
		$tracked = array_map( 'sanitize_key', (array) Post_Views_Counter()->options['general']['post_types_count'] );
		$retained_rows = 0;
		$row_limit = $this->runtime->source_row_limit( 1658 );
		if ( $row_limit < 1 ) {
			return $this->koko_analytics_error( $mode, 'koko_work_limit' );
		}
		$unmigrated_sql = in_array( 'path_id', $columns, true ) ? "SUM(`path_id` IS NULL AND `{$column}` > 0)" : '0';
		$fetch = function ( $cursor, $limit ) use ( $wpdb, $table, $column, $snapshot, $unmigrated_sql, &$post_types ) {
			if ( $snapshot === null ) {
				return [ 'status' => 'success', 'rows' => [], 'done' => true ];
			}
			$where = $cursor === null
				? $wpdb->prepare( '`date` <= %s', $snapshot )
				: $wpdb->prepare( '`date` <= %s AND (`date` > %s OR (`date` = %s AND `post_id` > %d))', $snapshot, $cursor['date'], $cursor['date'], $cursor['post_id'] );
			$wpdb->last_error = '';
			$rows = $this->runtime->private_provider_query( 'get_results', $wpdb->prepare( "SELECT `date`, `post_id`, SUM(`{$column}`) AS views, COUNT(*) AS source_rows, {$unmigrated_sql} AS unmigrated_rows FROM `{$table}` WHERE `post_id` > 0 AND {$where} GROUP BY `date`, `post_id` ORDER BY `date`, `post_id` LIMIT %d", $limit ), ARRAY_A );
			if ( $wpdb->last_error !== '' || ! is_array( $rows ) ) {
				return [ 'status' => 'error', 'error_code' => 'koko_aggregate_batch_failed' ];
			}
			$unseen = [];
			foreach ( $rows as $row ) {
				$post_id = $this->runtime->parse_positive_integer( $row['post_id'] );
				if ( $post_id && ! array_key_exists( $post_id, $post_types ) ) {
					$unseen[ $post_id ] = true;
				}
			}
			// Skipped IDs also occupy the request-long eligibility memo.
			if ( count( $post_types ) + count( $unseen ) > 10000 ) {
				return [ 'status' => 'error', 'error_code' => 'koko_work_limit' ];
			}
			if ( $this->runtime->source_time_limit_reached() ) {
				return [ 'status' => 'error', 'error_code' => 'koko_analytics_time_limit' ];
			}
			if ( ! $this->runtime->resolve_source_post_types( $rows, 'post_id', $post_types ) ) {
				return [ 'status' => 'error', 'error_code' => 'koko_post_lookup_failed' ];
			}
			$last = end( $rows );
			return [ 'status' => 'success', 'rows' => $rows, 'next_cursor' => $last ? [ 'date' => $last['date'], 'post_id' => (int) $last['post_id'] ] : null, 'done' => count( $rows ) < $limit ];
		};
		$consume = function ( $rows ) use ( &$stats, &$post_types, &$skipped_rows, &$raw_rows, &$date_min, &$date_max, &$unmigrated_rows, &$retained_rows, $row_limit, $tracked ) {
			foreach ( $rows as $row ) {
				$raw_rows += (int) $row['source_rows'];
				$post_id = $this->runtime->parse_positive_integer( $row['post_id'] );
				$count = $this->runtime->parse_positive_integer( $row['views'] );
				if ( ! $post_id || empty( $post_types[ $post_id ] ) || ! in_array( $post_types[ $post_id ], $tracked, true ) ) {
					$skipped_rows += (int) $row['source_rows'];
					continue;
				}
				if ( ! $count || ! $this->runtime->is_valid_source_date( $row['date'] ) ) {
					continue;
				}
				$unmigrated_rows += (int) $row['unmigrated_rows'];
				$keys = $this->runtime->get_period_keys_from_timestamp( strtotime( $row['date'] . ' 00:00:00' ), false );
				$retained_rows += $this->runtime->accumulate_source_count( $stats, $post_id, $keys, $count );
				if ( $retained_rows > $row_limit ) {
					return [ 'status' => 'error', 'error_code' => 'koko_work_limit' ];
				}
				$date_min = $date_min === '' || $row['date'] < $date_min ? $row['date'] : $date_min;
				$date_max = $date_max === '' || $row['date'] > $date_max ? $row['date'] : $date_max;
			}
		};
		$run = $this->runtime->run_source_batches( null, $fetch, function ( $cursor, $next ) {
			return is_array( $next ) && ( $cursor === null || $next['date'] > $cursor['date'] || ( $next['date'] === $cursor['date'] && $next['post_id'] > $cursor['post_id'] ) );
		}, $consume, 'koko_analytics' );
		if ( $run['status'] === 'error' ) {
			if ( $run['error_code'] === 'koko_analytics_time_limit' ) {
				return $this->runtime->source_time_limit_result( 'koko_analytics', $mode );
			}
			return $this->koko_analytics_error( $mode, $run['error_code'] );
		}
		if ( $mode === 'import' ) {
			$this->runtime->import_diagnostics['snapshot_boundary'] = $snapshot;
			$this->runtime->import_diagnostics['raw_rows'] = $raw_rows + $other_rows;
			$this->runtime->import_diagnostics['logical_rows'] = $run['rows'];
			$this->runtime->import_diagnostics['distinct_posts'] = count( $stats );
			$this->runtime->import_diagnostics['skipped_count'] = $other_rows + $skipped_rows;
			$this->runtime->import_diagnostics['source_date_min'] = $date_min;
			$this->runtime->import_diagnostics['source_date_max'] = $date_max;
			$this->runtime->import_diagnostics['source_batches'] = $run['batches'];
			$this->runtime->import_diagnostics['source_elapsed_ms'] = round( ( microtime( true ) - $start ) * 1000, 3 );
		}
		[ $totals, $tuples, $period_counts ] = $this->runtime->build_source_tuples( $stats, $mode );
		if ( $mode === 'import' && empty( $totals ) ) {
			$this->runtime->log_import_diagnostics();
			return [ 'success' => false, 'message' => __( 'No valid post data found to import.', 'post-views-counter' ) ];
		}
		if ( $mode === 'import' ) {
			return $this->writer->complete_source_import( $totals, $tuples, $period_counts, $strategy, 'koko_analytics' );
		}
		$message_stats = [ 'total_views' => array_sum( $totals ), 'posts_processed' => count( $totals ), 'periods' => $period_counts, 'source' => $this->runtime->get_provider_label( 'koko_analytics' ) ];
		$message = $this->runtime->generate_import_message( $message_stats, 'analyze' );
		$message .= ' ' . sprintf( __( 'Column: %1$s. Date range: %2$s to %3$s. Other-page rows skipped: %4$s. Untracked or missing post rows skipped: %5$s.', 'post-views-counter' ), $column, $date_min !== '' ? $date_min : '—', $date_max !== '' ? $date_max : '—', number_format_i18n( $other_rows ), number_format_i18n( $skipped_rows ) );
		if ( $unmigrated_rows > 0 ) {
			$message .= ' ' . sprintf( __( 'Rows not yet migrated by Koko (included): %s.', 'post-views-counter' ), number_format_i18n( $unmigrated_rows ) );
		}
		return [ 'count' => array_sum( $totals ), 'message' => $message ];
	}

	/** Return a source database error in the provider's normal result shape. */
	private function koko_analytics_error( $mode, $code ) {
		if ( $code === 'koko_work_limit' ) {
			$message = __( 'The Koko Analytics source is too large for a synchronous import. No data was written.', 'post-views-counter' );
			if ( $mode === 'import' ) {
				$this->runtime->import_diagnostics['failure_code'] = $code;
				$this->runtime->log_import_diagnostics();
			}
			return $mode === 'import' ? [ 'success' => false, 'type' => 'error', 'error_code' => $code, 'message' => $message ] : [ 'count' => 0, 'type' => 'error', 'error_code' => $code, 'message' => $message ];
		}
		if ( $mode === 'import' ) {
			return $this->runtime->import_failure_result( 'koko_analytics', $code );
		}
		return [ 'count' => 0, 'type' => 'error', 'error_code' => $code, 'message' => __( 'The Koko Analytics source could not be analyzed because a database operation failed.', 'post-views-counter' ) ];
	}
}
