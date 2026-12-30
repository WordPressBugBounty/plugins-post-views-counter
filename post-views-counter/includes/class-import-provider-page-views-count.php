<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

class Post_Views_Counter_Import_Provider_Page_Views_Count {
	private $importer;
	private $runtime;
	private $writer;

	public function __construct( $importer, $runtime, $writer ) {
		$this->importer = $importer;
		$this->runtime = $runtime;
		$this->writer = $writer;
	}

	/**
	 * Check if Page Views Count is available.
	 *
	 * @return bool
	 */
	public function is_page_views_count_available() {
		global $wpdb;
		$table_total = $wpdb->prefix . 'pvc_total';
		$table_daily = $wpdb->prefix . 'pvc_daily';
		return $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table_total ) ) === $table_total &&
			$wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table_daily ) ) === $table_daily;
	}

	/**
	 * Render Page Views Count provider fields.
	 *
	 * @return string
	 */
	public function render_provider_page_views_count() {
		// get provider
		$provider = $this->importer->get_provider( 'page_views_count' );

		// generate description
		$description = $this->runtime->generate_provider_description( $provider['supports'], 'page_views_count' );

		$html = '
		<div class="pvc-provider-fields">
			<p class="description">' . $description . '</p>
		</div>';

		return $html;
	}

	/**
	 * Sanitize Page Views Count provider inputs.
	 *
	 * @param array $inputs
	 * @return array
	 */
	public function sanitize_provider_page_views_count( $inputs ) {
		// no inputs needed for Page Views Count
		return [];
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
		return $this->process_page_views_count_provider( 'analyze', 'merge' );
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
		return $this->process_page_views_count_provider( 'import', $strategy );
	}

	/**
	 * Analyze or import normalized Page Views Count streams.
	 *
	 * @param string $mode analyze|import.
	 * @param string $strategy Import strategy.
	 * @return array
	 */
	private function process_page_views_count_provider( $mode, $strategy ) {
		global $wpdb;

		if ( $mode === 'import' ) {
			$this->runtime->start_import_diagnostics( 'page_views_count', 'source' );
		}

		$source = $this->collect_page_views_count_source( $mode );
		if ( $source['status'] === 'error' ) {
			if ( $source['error_code'] === 'page_views_count_time_limit' ) {
				return $this->runtime->source_time_limit_result( 'page_views_count', $mode );
			}
			if ( $mode === 'import' ) {
				return $this->runtime->import_failure_result( 'page_views_count', $source['error_code'] );
			}

			return [
				'count' => 0,
				'message' => __( 'The Page Views Count source could not be analyzed because a database operation failed.', 'post-views-counter' ),
				'type' => 'error',
				'error_code' => $source['error_code']
			];
		}

		if ( empty( $source['posts'] ) ) {
			$message = $mode === 'analyze'
				? sprintf( __( 'No valid views data found for %s.', 'post-views-counter' ), 'Page Views Count' )
				: __( 'No valid post data found to import.', 'post-views-counter' );
			if ( $mode === 'import' ) {
				$this->runtime->log_import_diagnostics();
			}
			return $mode === 'analyze' ? [ 'count' => 0, 'message' => $message ] : [ 'success' => false, 'message' => $message ];
		}

		$period_counts = [ 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0 ];
		$sql_parts = [];
		if ( $mode === 'import' ) {
			foreach ( $source['totals'] as $post_id => $count ) {
				$sql_parts[] = $wpdb->prepare( "(%d, 4, 'total', %d)", $post_id, $count );
			}
		}

		foreach ( $source['periods'] as $post_id => $periods ) {
			foreach ( [ 'daily' => 0, 'weekly' => 1, 'monthly' => 2, 'yearly' => 3 ] as $period_type => $type ) {
				foreach ( $periods[ $period_type ] as $period => $count ) {
					$period_counts[ $period_type ]++;
					if ( $mode === 'import' ) {
						$sql_parts[] = $wpdb->prepare( '(%d, %d, %s, %d)', $post_id, $type, $period, $count );
					}
				}
			}
		}

		if ( $mode === 'import' ) {
			// eligibility must be measured before the destination changes
			$existing_totals = $this->writer->snapshot_existing_total_counts( $source['totals'], $strategy );
			if ( $existing_totals === false ) {
				$this->runtime->import_diagnostics['transaction_state'] = 'not_started';
				return $this->runtime->import_failure_result( 'page_views_count', 'destination_snapshot_failed' );
			}

			$destination_start = microtime( true );
			$write_result = $this->writer->execute_provider_insert_query( $sql_parts, $strategy, 'page_views_count' );
			$sql_parts = null;
			unset( $sql_parts );
			$this->runtime->import_diagnostics['destination_elapsed_ms'] = round( ( microtime( true ) - $destination_start ) * 1000, 3 );
			$this->runtime->import_diagnostics['destination_chunks'] = $write_result['chunks'];
			if ( $write_result['status'] === 'error' ) {
				return $this->runtime->import_failure_result( 'page_views_count', $write_result['error_code'] );
			}

			do_action( 'pvc_import_after_provider', [
				'strategy' => $strategy,
				'source' => 'page_views_count',
				'use_gmt' => false
			] );
			$this->runtime->flush_pvc_caches();
		}

		$period_only_posts = 0;
		foreach ( $source['periods'] as $post_id => $periods_data ) {
			if ( ! isset( $source['totals'][ $post_id ] ) ) {
				$period_only_posts++;
			}
		}

		// the total-views sentence describes posts with valid source totals only;
		// daily-only posts are reported once, as additional posts
		$message_stats = [
			'total_views' => array_sum( $source['totals'] ),
			'posts_processed' => count( $source['totals'] ),
			'source' => $this->runtime->get_provider_label( 'page_views_count' )
		];
		if ( empty( $source['totals'] ) ) {
			$message_stats['period_data_only'] = true;
			$message_stats['posts_processed'] = count( $source['periods'] );
		} elseif ( $period_only_posts > 0 ) {
			$message_stats['period_only_posts'] = $period_only_posts;
		}
		if ( $mode === 'import' ) {
			$message_stats['periods'] = $period_counts;
			$this->writer->apply_skip_statistics( $message_stats, $source['totals'], $strategy, $existing_totals );

			// analysis intentionally keeps its legacy absence of this filter
			$message_stats = apply_filters( 'pvc_import_message_stats', $message_stats, [
				'mode' => $mode,
				'source' => 'page_views_count'
			] );

			$this->runtime->import_diagnostics['destination_rows'] = array_merge( $period_counts, [ 'total' => count( $source['totals'] ) ] );
			$this->runtime->import_diagnostics['phase'] = 'complete';
			$this->runtime->log_import_diagnostics();
			return [ 'success' => true, 'message' => $this->runtime->generate_import_message( $message_stats, 'import', $strategy ) ];
		}

		return [
			'count' => array_sum( $source['totals'] ) + $source['daily_views'],
			'message' => $this->runtime->generate_import_message( $message_stats, 'analyze' )
		];
	}

	/**
	 * Read Page Views Count totals and dailies as independent ID streams.
	 *
	 * @param string $mode analyze|import.
	 * @return array
	 */
	private function collect_page_views_count_source( $mode ) {
		global $wpdb;

		$total_table = esc_sql( $wpdb->prefix . 'pvc_total' );
		$daily_table = esc_sql( $wpdb->prefix . 'pvc_daily' );
		$tracked_post_types = array_map( 'sanitize_key', (array) Post_Views_Counter()->options['general']['post_types_count'] );
		$post_types = [];
		$totals = [];
		$periods = [];
		$posts = [];
		$daily_views = 0;
		$raw_rows = 0;
		$date_min = '';
		$date_max = '';
		$source_start = microtime( true );

		$wpdb->last_error = '';
		$total_snapshot = $wpdb->get_var( "SELECT MAX(id) FROM `{$total_table}`" );
		if ( $wpdb->last_error !== '' ) {
			return [ 'status' => 'error', 'error_code' => 'page_views_total_snapshot_failed' ];
		}
		if ( $this->runtime->source_time_limit_reached() ) {
			return [ 'status' => 'error', 'error_code' => 'page_views_count_time_limit' ];
		}
		$wpdb->last_error = '';
		$daily_snapshot = $wpdb->get_var( "SELECT MAX(id) FROM `{$daily_table}`" );
		if ( $wpdb->last_error !== '' ) {
			return [ 'status' => 'error', 'error_code' => 'page_views_daily_snapshot_failed' ];
		}

		$total_snapshot = $total_snapshot === null ? 0 : (int) $total_snapshot;
		$daily_snapshot = $daily_snapshot === null ? 0 : (int) $daily_snapshot;
		$advanced = function ( $cursor, $next_cursor ) {
			return (int) $next_cursor > (int) $cursor;
		};

		$total_fetch = function ( $cursor, $limit ) use ( $wpdb, $total_table, $total_snapshot ) {
			if ( $total_snapshot === 0 ) {
				return [ 'status' => 'success', 'rows' => [], 'next_cursor' => $cursor, 'done' => true, 'error_code' => '' ];
			}
			$wpdb->last_error = '';
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, postnum, postcount FROM `{$total_table}` WHERE id > %d AND id <= %d ORDER BY id LIMIT %d", $cursor, $total_snapshot, $limit ), ARRAY_A );
			if ( $wpdb->last_error !== '' ) {
				return [ 'status' => 'error', 'rows' => [], 'next_cursor' => $cursor, 'done' => true, 'error_code' => 'page_views_total_batch_failed' ];
			}
			$next_cursor = empty( $rows ) ? $cursor : (int) $rows[ count( $rows ) - 1 ]['id'];
			return [ 'status' => 'success', 'rows' => $rows, 'next_cursor' => $next_cursor, 'done' => count( $rows ) < $limit, 'error_code' => '' ];
		};
		$total_consume = function ( $rows ) use ( &$totals, &$posts, &$post_types, &$raw_rows, $tracked_post_types ) {
			foreach ( $rows as $row ) {
				$raw_rows++;
				$post_id = $this->runtime->parse_positive_integer( $row['postnum'] );
				$count = $this->runtime->parse_positive_integer( $row['postcount'] );
				if ( ! $post_id || ! $count ) {
					continue;
				}
				if ( ! array_key_exists( $post_id, $post_types ) && $this->runtime->source_time_limit_reached() ) {
					return [ 'status' => 'error', 'error_code' => 'page_views_count_time_limit' ];
				}
				if ( ! $this->runtime->is_tracked_source_post( $post_id, $tracked_post_types, $post_types ) ) {
					continue;
				}
				$totals[ $post_id ] = $count;
				$posts[ $post_id ] = true;
			}
		};
		$total_run = $this->runtime->run_source_batches( 0, $total_fetch, $advanced, $total_consume, 'page_views_count' );
		if ( $total_run['status'] === 'error' ) {
			return [ 'status' => 'error', 'error_code' => $total_run['error_code'] ];
		}

		$daily_fetch = function ( $cursor, $limit ) use ( $wpdb, $daily_table, $daily_snapshot ) {
			if ( $daily_snapshot === 0 ) {
				return [ 'status' => 'success', 'rows' => [], 'next_cursor' => $cursor, 'done' => true, 'error_code' => '' ];
			}
			$wpdb->last_error = '';
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, time, postnum, postcount FROM `{$daily_table}` WHERE id > %d AND id <= %d ORDER BY id LIMIT %d", $cursor, $daily_snapshot, $limit ), ARRAY_A );
			if ( $wpdb->last_error !== '' ) {
				return [ 'status' => 'error', 'rows' => [], 'next_cursor' => $cursor, 'done' => true, 'error_code' => 'page_views_daily_batch_failed' ];
			}
			$next_cursor = empty( $rows ) ? $cursor : (int) $rows[ count( $rows ) - 1 ]['id'];
			return [ 'status' => 'success', 'rows' => $rows, 'next_cursor' => $next_cursor, 'done' => count( $rows ) < $limit, 'error_code' => '' ];
		};
		$daily_consume = function ( $rows ) use ( &$periods, &$posts, &$post_types, &$daily_views, &$raw_rows, &$date_min, &$date_max, $tracked_post_types ) {
			foreach ( $rows as $row ) {
				$raw_rows++;
				$post_id = $this->runtime->parse_positive_integer( $row['postnum'] );
				$count = $this->runtime->parse_positive_integer( $row['postcount'] );
				if ( ! $post_id || ! $count || ! $this->runtime->is_valid_source_date( $row['time'] ) ) {
					continue;
				}
				if ( ! array_key_exists( $post_id, $post_types ) && $this->runtime->source_time_limit_reached() ) {
					return [ 'status' => 'error', 'error_code' => 'page_views_count_time_limit' ];
				}
				if ( ! $this->runtime->is_tracked_source_post( $post_id, $tracked_post_types, $post_types ) ) {
					continue;
				}

				$timestamp = strtotime( $row['time'] . ' 00:00:00' );
				$keys = $this->runtime->get_period_keys_from_timestamp( $timestamp, false );
				if ( ! isset( $periods[ $post_id ] ) ) {
					$periods[ $post_id ] = [ 'daily' => [], 'weekly' => [], 'monthly' => [], 'yearly' => [] ];
				}
				foreach ( [ 'day' => 'daily', 'week' => 'weekly', 'month' => 'monthly', 'year' => 'yearly' ] as $key => $period_type ) {
					$period = $keys[ $key ];
					$periods[ $post_id ][ $period_type ][ $period ] = ( isset( $periods[ $post_id ][ $period_type ][ $period ] ) ? $periods[ $post_id ][ $period_type ][ $period ] : 0 ) + $count;
				}
				$daily_views += $count;
				$posts[ $post_id ] = true;
				$date_min = $date_min === '' || $row['time'] < $date_min ? $row['time'] : $date_min;
				$date_max = $date_max === '' || $row['time'] > $date_max ? $row['time'] : $date_max;
			}
		};
		$daily_run = $this->runtime->run_source_batches( 0, $daily_fetch, $advanced, $daily_consume, 'page_views_count' );
		if ( $daily_run['status'] === 'error' ) {
			return [ 'status' => 'error', 'error_code' => $daily_run['error_code'] ];
		}

		ksort( $totals );
		ksort( $periods );
		if ( $mode === 'import' ) {
			$this->runtime->import_diagnostics['snapshot_boundary'] = [ 'total' => $total_snapshot, 'daily' => $daily_snapshot ];
			$this->runtime->import_diagnostics['raw_rows'] = $raw_rows;
			$this->runtime->import_diagnostics['logical_rows'] = count( $totals ) + array_sum( array_map( function ( $item ) { return count( $item['daily'] ); }, $periods ) );
			$this->runtime->import_diagnostics['distinct_posts'] = count( $posts );
			$this->runtime->import_diagnostics['source_date_min'] = $date_min;
			$this->runtime->import_diagnostics['source_date_max'] = $date_max;
			$this->runtime->import_diagnostics['source_batches'] = $total_run['batches'] + $daily_run['batches'];
			$this->runtime->import_diagnostics['source_elapsed_ms'] = round( ( microtime( true ) - $source_start ) * 1000, 3 );
		}

		return [
			'status' => 'success',
			'totals' => $totals,
			'periods' => $periods,
			'posts' => $posts,
			'daily_views' => $daily_views,
			'error_code' => ''
		];
	}
}
