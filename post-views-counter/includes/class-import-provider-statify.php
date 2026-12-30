<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

class Post_Views_Counter_Import_Provider_Statify {
	private $importer;
	private $runtime;
	private $writer;

	public function __construct( $importer, $runtime, $writer ) {
		$this->importer = $importer;
		$this->runtime = $runtime;
		$this->writer = $writer;
	}

	/**
	 * Check if Statify is available.
	 *
	 * @return bool
	 */
	public function is_statify_available() {
		global $wpdb;
		$table = esc_sql( isset( $wpdb->statify ) ? $wpdb->statify : $wpdb->prefix . 'statify' );
		return class_exists( 'Statify' ) && $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) === $table;
	}

	/**
	 * Render Statify provider fields.
	 *
	 * @return string
	 */
	public function render_provider_statify() {
		// get provider
		$provider = $this->importer->get_provider( 'statify' );

		// generate description
		$description = $this->runtime->generate_provider_description( $provider['supports'], 'statify' );

		$html = '
		<div class="pvc-provider-fields">
			<p class="description">' . $description . '</p>
		</div>';

		return $html;
	}

	/**
	 * Sanitize Statify provider inputs.
	 *
	 * @param array $inputs
	 * @return array
	 */
	public function sanitize_provider_statify( $inputs ) {
		// no inputs needed for Statify
		return [];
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
		return $this->process_statify_provider( 'analyze', 'merge' );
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
		return $this->process_statify_provider( 'import', $strategy );
	}

	/**
	 * Analyze or import Statify through target-keyset source batches.
	 *
	 * @param string $mode analyze|import.
	 * @param string $strategy Import strategy.
	 * @return array
	 */
	private function process_statify_provider( $mode, $strategy ) {
		global $wpdb;

		/**
		 * Fires before a Statify provider operation starts.
		 *
		 * This provider-level boundary also covers direct calls to the public
		 * Statify analyze and import methods.
		 *
		 * @since 1.7.15
		 *
		 * @param array $context Operation mode, provider slug and normalized strategy.
		 * @param Post_Views_Counter_Import $importer Import handler instance.
		 */
		do_action( 'pvc_import_before_provider', [
			'mode' => $mode,
			'provider' => 'statify',
			'strategy' => $strategy
		], $this->importer );

		if ( $mode === 'import' ) {
			$this->runtime->start_import_diagnostics( 'statify', 'source' );
		}

		$source = $this->collect_statify_source( $mode, $strategy );
		if ( $source['status'] === 'error' ) {
			if ( $source['error_code'] === 'statify_time_limit' ) {
				return $this->runtime->source_time_limit_result( 'statify', $mode );
			}
			if ( $mode === 'import' ) {
				return $this->runtime->import_failure_result( 'statify', $source['error_code'] );
			}

			return [
				'count' => 0,
				'message' => __( 'The Statify source could not be analyzed because a database operation failed.', 'post-views-counter' ),
				'type' => 'error',
				'error_code' => $source['error_code']
			];
		}

		// rows accepted through pvc_import_handle_non_post_row are valid provider
		// work even when no core post tuples remain, so the operation must still
		// reach its completion boundary and message filter
		$handled_rows = isset( $source['handled_rows'] ) ? (int) $source['handled_rows'] : 0;

		if ( empty( $source['stats'] ) && $handled_rows === 0 ) {
			if ( $mode === 'analyze' ) {
				return [
					'count' => 0,
					'message' => sprintf( __( 'No valid views data found for %s.', 'post-views-counter' ), 'Statify' )
				];
			}

			$message = __( 'No valid post data found to import.', 'post-views-counter' );

			// safe configuration hint; never a sample of skipped source URLs
			if ( empty( $source['tracked_post_types'] ) ) {
				$message .= ' ' . __( 'No post types are selected for tracking in settings.', 'post-views-counter' );
			}

			$this->runtime->log_import_diagnostics();

			return [ 'success' => false, 'message' => $message ];
		}

		$period_counts = [ 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0 ];
		$sql_parts = [];
		$totals_map = [];
		foreach ( $source['stats'] as $post_id => $periods ) {
			foreach ( [ 'daily' => 0, 'weekly' => 1, 'monthly' => 2, 'yearly' => 3 ] as $period_type => $type ) {
				foreach ( $periods[ $period_type ] as $period => $count ) {
					$period_counts[ $period_type ]++;
					if ( $mode === 'import' ) {
						$sql_parts[] = $wpdb->prepare( '(%d, %d, %s, %d)', $post_id, $type, $period, $count );
					}
				}
			}

			$totals_map[ $post_id ] = $periods['total'];
			if ( $mode === 'import' ) {
				$sql_parts[] = $wpdb->prepare( "(%d, 4, 'total', %d)", $post_id, $periods['total'] );
			}
		}

		// the normalized period structure is redundant once tuples exist
		$source['stats'] = null;
		unset( $source['stats'] );

		if ( $mode === 'import' ) {
			// eligibility must be measured before the destination changes
			$existing_totals = $this->writer->snapshot_existing_total_counts( $totals_map, $strategy );
			if ( $existing_totals === false ) {
				$this->runtime->import_diagnostics['transaction_state'] = 'not_started';
				return $this->runtime->import_failure_result( 'statify', 'destination_snapshot_failed' );
			}

			$destination_start = microtime( true );
			$write_result = $this->writer->execute_provider_insert_query( $sql_parts, $strategy, 'statify' );
			$sql_parts = null;
			unset( $sql_parts );
			$this->runtime->import_diagnostics['destination_elapsed_ms'] = round( ( microtime( true ) - $destination_start ) * 1000, 3 );
			$this->runtime->import_diagnostics['destination_chunks'] = $write_result['chunks'];
			if ( $write_result['status'] === 'error' ) {
				return $this->runtime->import_failure_result( 'statify', $write_result['error_code'] );
			}

			do_action( 'pvc_import_after_provider', [
				'strategy' => $strategy,
				'source' => 'statify',
				'use_gmt' => $source['use_gmt']
			] );

			$this->runtime->flush_pvc_caches();
		}

		$message_stats = [
			'total_views' => array_sum( $totals_map ),
			'posts_processed' => count( $totals_map ),
			'periods' => $period_counts,
			'source' => $this->runtime->get_provider_label( 'statify' )
		];

		if ( empty( $totals_map ) ) {
			$message_stats['no_post_rows_handled'] = true;
		}

		$additional_info = $this->runtime->statify_additional_info( $mode, count( $source['skipped_targets'] ), $source['undated_views'] );
		if ( $additional_info !== '' ) {
			$message_stats['additional_info'] = $additional_info;
		}

		if ( $mode === 'import' ) {
			$this->writer->apply_skip_statistics( $message_stats, $totals_map, $strategy, $existing_totals );
		}

		$message_stats = apply_filters( 'pvc_import_message_stats', $message_stats, [
			'mode' => $mode,
			'source' => 'statify'
		] );

		if ( $mode === 'import' ) {
			$this->runtime->import_diagnostics['destination_rows'] = array_merge( $period_counts, [ 'total' => count( $totals_map ) ] );
			$this->runtime->import_diagnostics['phase'] = 'complete';
			$this->runtime->log_import_diagnostics();
			return [ 'success' => true, 'message' => $this->runtime->generate_import_message( $message_stats, 'import', $strategy ) ];
		}

		return [ 'count' => array_sum( $totals_map ), 'message' => $this->runtime->generate_import_message( $message_stats, 'analyze' ) ];
	}

	/**
	 * Collect normalized Statify counts from target-keyset batches.
	 *
	 * @param string $mode analyze|import.
	 * @param string $strategy Import strategy.
	 * @return array
	 */
	private function collect_statify_source( $mode, $strategy ) {
		global $wpdb;

		$table = esc_sql( isset( $wpdb->statify ) ? $wpdb->statify : $wpdb->prefix . 'statify' );
		$settings = Post_Views_Counter()->options['general'];
		$use_gmt = $settings['count_time'] === 'gmt';
		$tracked_post_types = array_map( 'sanitize_key', (array) $settings['post_types_count'] );
		$this->runtime->statify_post_cache = [];

		$wpdb->last_error = '';
		$snapshot = $wpdb->get_var( "SELECT MAX(id) FROM `{$table}`" );
		if ( $wpdb->last_error !== '' ) {
			return [ 'status' => 'error', 'error_code' => 'statify_snapshot_failed' ];
		}

		if ( $snapshot === null ) {
			return [
				'status' => 'success',
				'stats' => [],
				'skipped_targets' => [],
				'undated_views' => 0,
				'handled_rows' => 0,
				'tracked_post_types' => $tracked_post_types,
				'use_gmt' => $use_gmt,
				'error_code' => ''
			];
		}

		$snapshot = (int) $snapshot;
		$stats = [];
		$skipped_targets = [];
		$undated_views = 0;
		$handled_rows = 0;
		$raw_rows = 0;
		$logical_rows = 0;
		$date_min = '';
		$date_max = '';
		$mapping_elapsed = 0;
		$source_start = microtime( true );

		$fetch = function ( $cursor, $limit ) use ( $wpdb, $table, $snapshot ) {
			$wpdb->last_error = '';
			if ( $cursor === null ) {
				$target_query = $wpdb->prepare( "SELECT DISTINCT target FROM `{$table}` WHERE id <= %d ORDER BY target LIMIT %d", $snapshot, $limit );
			} else {
				$target_query = $wpdb->prepare( "SELECT DISTINCT target FROM `{$table}` WHERE id <= %d AND target > %s ORDER BY target LIMIT %d", $snapshot, $cursor, $limit );
			}
			$targets = $wpdb->get_col( $target_query );
			if ( $wpdb->last_error !== '' ) {
				return [ 'status' => 'error', 'rows' => [], 'next_cursor' => $cursor, 'done' => true, 'error_code' => 'statify_target_batch_failed' ];
			}

			if ( empty( $targets ) ) {
				return [ 'status' => 'success', 'rows' => [], 'next_cursor' => $cursor, 'done' => true, 'error_code' => '' ];
			}

			if ( $this->runtime->source_time_limit_reached() ) {
				return [ 'status' => 'error', 'error_code' => 'statify_time_limit' ];
			}
			$placeholders = implode( ',', array_fill( 0, count( $targets ), '%s' ) );
			$query_args = array_merge( [ $snapshot ], $targets );
			$aggregate_query = $wpdb->prepare( "SELECT target, created, COUNT(*) AS views FROM `{$table}` WHERE id <= %d AND target IN ({$placeholders}) GROUP BY target, created ORDER BY target, created", $query_args );
			$wpdb->last_error = '';
			$rows = $wpdb->get_results( $aggregate_query, ARRAY_A );
			if ( $wpdb->last_error !== '' ) {
				return [ 'status' => 'error', 'rows' => [], 'next_cursor' => end( $targets ), 'done' => true, 'error_code' => 'statify_aggregate_batch_failed' ];
			}

			return [
				'status' => 'success',
				'rows' => is_array( $rows ) ? $rows : [],
				'next_cursor' => end( $targets ),
				'done' => count( $targets ) < $limit,
				'error_code' => ''
			];
		};

		// the SQL predicate target > last_target is authoritative; MySQL orders by
		// the column collation, so a PHP byte comparison would reject legitimate
		// mixed-case and non-ASCII progress. Only identity is checked here, with
		// MAX_SOURCE_BATCHES remaining the runaway-loop guard.
		$advanced = function ( $cursor, $next_cursor ) {
			return is_string( $next_cursor ) && $next_cursor !== $cursor;
		};

		$consume = function ( $rows ) use ( &$stats, &$skipped_targets, &$undated_views, &$handled_rows, &$raw_rows, &$logical_rows, &$date_min, &$date_max, &$mapping_elapsed, $tracked_post_types, $mode, $strategy, $use_gmt ) {
			foreach ( $rows as $row ) {
				$views = (int) $row['views'];
				$raw_rows += $views;
				$logical_rows++;

				$mapping_start = microtime( true );
				$content = $this->runtime->map_target_to_content( $row['target'], $tracked_post_types, 'statify' );
				if ( isset( $content['status'], $content['error_code'] ) && $content['status'] === 'error' && $content['error_code'] === 'statify_time_limit' ) {
					return $content;
				}
				$mapping_elapsed += microtime( true ) - $mapping_start;
				$post_id = isset( $content['content_id'] ) ? (int) $content['content_id'] : 0;
				if ( ! $post_id ) {
					$skipped_targets[ $row['target'] ] = true;
					continue;
				}

				$timestamp = strtotime( $row['created'] );
				$period_keys = $this->runtime->get_period_keys_from_timestamp( $timestamp, $use_gmt );
				if ( isset( $content['content_type'] ) && $content['content_type'] !== 'post' ) {
					$non_post_context = [
						'mode' => $mode,
						'source' => 'statify',
						'row' => $row,
						'content' => $content,
						'period_keys' => $period_keys,
						'timestamp' => $timestamp,
						'use_gmt' => $use_gmt
					];
					if ( $mode === 'import' ) {
						$non_post_context['strategy'] = $strategy;
					}
					$handled = apply_filters( 'pvc_import_handle_non_post_row', false, $non_post_context, $this->importer );
					if ( $handled ) {
						$handled_rows++;
						continue;
					}
					$skipped_targets[ $row['target'] ] = true;
					continue;
				}

				if ( $this->runtime->is_valid_source_date( $row['created'] ) ) {
					$date_min = $date_min === '' || $row['created'] < $date_min ? $row['created'] : $date_min;
					$date_max = $date_max === '' || $row['created'] > $date_max ? $row['created'] : $date_max;
				}

				if ( ! isset( $stats[ $post_id ] ) ) {
					$stats[ $post_id ] = [ 'daily' => [], 'weekly' => [], 'monthly' => [], 'yearly' => [], 'total' => 0 ];
				}

				// a view without a calendar date still counts toward the lifetime total
				if ( $this->runtime->has_calendar_periods( $row['created'], $period_keys ) ) {
					foreach ( [ 'day' => 'daily', 'week' => 'weekly', 'month' => 'monthly', 'year' => 'yearly' ] as $key => $period_type ) {
						$period = $period_keys[ $key ];
						$stats[ $post_id ][ $period_type ][ $period ] = ( isset( $stats[ $post_id ][ $period_type ][ $period ] ) ? $stats[ $post_id ][ $period_type ][ $period ] : 0 ) + $views;
					}
				} else {
					$undated_views += $views;
				}
				$stats[ $post_id ]['total'] += $views;
			}
		};

		$run = $this->runtime->run_source_batches( null, $fetch, $advanced, $consume, 'statify' );
		if ( $run['status'] === 'error' ) {
			return [ 'status' => 'error', 'error_code' => $run['error_code'] ];
		}

		if ( $mode === 'import' ) {
			$this->runtime->import_diagnostics['snapshot_boundary'] = $snapshot;
			$this->runtime->import_diagnostics['raw_rows'] = $raw_rows;
			$this->runtime->import_diagnostics['logical_rows'] = $logical_rows;
			$this->runtime->import_diagnostics['distinct_targets'] = count( $this->runtime->statify_post_cache );
			$this->runtime->import_diagnostics['distinct_posts'] = count( $stats );
			$this->runtime->import_diagnostics['skipped_count'] = count( $skipped_targets );
			$this->runtime->import_diagnostics['handled_non_post_rows'] = $handled_rows;
			$this->runtime->import_diagnostics['source_date_min'] = $date_min;
			$this->runtime->import_diagnostics['source_date_max'] = $date_max;
			$this->runtime->import_diagnostics['source_batches'] = $run['batches'];
			$this->runtime->import_diagnostics['source_elapsed_ms'] = round( max( 0, ( microtime( true ) - $source_start ) - $mapping_elapsed ) * 1000, 3 );
			$this->runtime->import_diagnostics['mapping_elapsed_ms'] = round( $mapping_elapsed * 1000, 3 );
		}

		return [
			'status' => 'success',
			'stats' => $stats,
			'skipped_targets' => $skipped_targets,
			'undated_views' => $undated_views,
			'handled_rows' => $handled_rows,
			'tracked_post_types' => $tracked_post_types,
			'use_gmt' => $use_gmt,
			'error_code' => ''
		];
	}
}
