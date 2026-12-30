<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

class Post_Views_Counter_Import_Provider_Visitor_Traffic {
	private $importer;
	private $runtime;
	private $writer;

	public function __construct( $importer, $runtime, $writer ) {
		$this->importer = $importer;
		$this->runtime = $runtime;
		$this->writer = $writer;
	}

	public function is_visitor_traffic_available() {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM `ahc_hits`' );
		$wpdb->suppress_errors( $previous );
		return ! empty( $columns ) && ( ! is_multisite() || in_array( 'site_id', $columns, true ) );
	}

	public function render_provider_visitor_traffic() {
		$provider = $this->importer->get_provider( 'visitor_traffic' );
		$description = $this->runtime->generate_provider_description( $provider['supports'], 'visitor_traffic' );
		return '<div class="pvc-provider-fields"><p class="description">' . esc_html( $description ) . '</p></div>';
	}

	public function sanitize_provider_visitor_traffic( $inputs ) {
		return [];
	}

	public function analyse_provider_visitor_traffic( $inputs ) {
		return $this->process_visitor_traffic_provider( 'analyze', 'merge' );
	}

	public function import_provider_visitor_traffic( $inputs, $strategy ) {
		return $this->process_visitor_traffic_provider( 'import', $strategy );
	}

	/** Read bounded aggregate results before making any destination write. */
	private function process_visitor_traffic_provider( $mode, $strategy ) {
		global $wpdb;
		$start = microtime( true );
		if ( $mode === 'import' ) {
			$this->runtime->start_import_diagnostics( 'visitor_traffic', 'source' );
		}
		$fail = function ( $code, $limit = false ) use ( $mode ) {
			if ( $limit ) {
				$message = __( 'The Visitor Traffic source is too large for a synchronous import. No data was written.', 'post-views-counter' );
				if ( $mode === 'import' ) {
					$this->runtime->import_diagnostics['failure_code'] = $code;
					$this->runtime->log_import_diagnostics();
				}
				return $mode === 'import' ? [ 'success' => false, 'type' => 'error', 'error_code' => $code, 'message' => $message ] : [ 'count' => 0, 'type' => 'error', 'error_code' => $code, 'message' => $message ];
			}
			return $mode === 'import' ? $this->runtime->import_failure_result( 'visitor_traffic', $code ) : [ 'count' => 0, 'type' => 'error', 'error_code' => $code, 'message' => __( 'The Visitor Traffic source could not be analyzed because a database operation failed.', 'post-views-counter' ) ];
		};
		$wpdb->last_error = '';
		$columns = $this->runtime->private_provider_query( 'get_col', 'SHOW COLUMNS FROM `ahc_hits`' );
		if ( $wpdb->last_error !== '' || array_diff( [ 'hit_id', 'hit_page_id', 'hit_page_title', 'hit_date', 'hit_time' ], $columns ) || ( is_multisite() && ! in_array( 'site_id', $columns, true ) ) ) {
			return $fail( 'visitor_traffic_shape_failed' );
		}
		if ( $this->runtime->source_time_limit_reached() ) {
			return $this->runtime->source_time_limit_result( 'visitor_traffic', $mode );
		}
		$site = is_multisite() ? get_current_blog_id() : 1;
		$site_sql = in_array( 'site_id', $columns, true ) ? $wpdb->prepare( ' AND `site_id` = %d', $site ) : '';
		$wpdb->last_error = '';
		$snapshot = $this->runtime->private_provider_query( 'get_var', "SELECT MAX(`hit_id`) FROM `ahc_hits` WHERE 1=1{$site_sql}" );
		if ( $wpdb->last_error !== '' ) {
			return $fail( 'visitor_traffic_snapshot_failed' );
		}
		$snapshot = (int) $snapshot;
		if ( $this->runtime->source_time_limit_reached() ) {
			return $this->runtime->source_time_limit_result( 'visitor_traffic', $mode );
		}
		$wpdb->last_error = '';
		$range = $this->runtime->private_provider_query( 'get_row', $wpdb->prepare( "SELECT MIN(TIMESTAMP(`hit_date`, `hit_time`)) AS first_hit, MAX(TIMESTAMP(`hit_date`, `hit_time`)) AS last_hit FROM `ahc_hits` WHERE `hit_id` <= %d{$site_sql}", $snapshot ), ARRAY_A );
		if ( $wpdb->last_error !== '' || ! is_array( $range ) ) {
			return $fail( 'visitor_traffic_range_failed' );
		}
		$utc = new DateTimeZone( 'UTC' );
		$zone = Post_Views_Counter()->options['general']['count_time'] === 'gmt' ? $utc : wp_timezone();
		$first = $range['first_hit'] ? new DateTimeImmutable( ( new DateTimeImmutable( $range['first_hit'], $utc ) )->setTimezone( $zone )->format( 'Y-m-d' ), $utc ) : null;
		$last = $range['last_hit'] ? new DateTimeImmutable( ( new DateTimeImmutable( $range['last_hit'], $utc ) )->setTimezone( $zone )->format( 'Y-m-d' ), $utc ) : null;
		if ( $first ) {
			$range_start = ( new DateTimeImmutable( $range['first_hit'], $utc ) )->getTimestamp();
			$range_end = ( new DateTimeImmutable( $range['last_hit'], $utc ) )->getTimestamp();
			$transitions = $zone->getTransitions( $range_start, $range_end + 1 );
			if ( $transitions !== false ) {
				foreach ( $transitions as $transition ) {
					foreach ( [ max( $range_start, $transition['ts'] - 1 ), $transition['ts'] ] as $timestamp ) {
						$label = ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $zone )->format( 'Y-m-d' );
						$date = new DateTimeImmutable( $label, $utc );
						$first = min( $first, $date );
						$last = max( $last, $date );
					}
				}
			}
			if ( $last < $first ) {
				[ $first, $last ] = [ $last, $first ];
			}
		}
		// A rollback across midnight can split a calendar day into disjoint UTC spans.
		$day_spans = static function ( $day ) use ( $zone ) {
			$midnight = $day->getTimestamp();
			$start = $midnight - 3 * DAY_IN_SECONDS;
			$end = $midnight + 3 * DAY_IN_SECONDS;
			$transitions = $zone->getTransitions( $start, $end );
			if ( $transitions === false ) {
				$transitions = [ [ 'ts' => $start, 'offset' => $zone->getOffset( $day ) ] ];
			}
			$spans = [];
			foreach ( $transitions as $index => $transition ) {
				$from = max( $transition['ts'], $midnight - $transition['offset'] );
				$to = min( isset( $transitions[ $index + 1 ] ) ? $transitions[ $index + 1 ]['ts'] : $end, $midnight + DAY_IN_SECONDS - $transition['offset'] );
				if ( $from >= $to ) {
					continue;
				}
				$last_span = count( $spans ) - 1;
				if ( $last_span >= 0 && $spans[ $last_span ][1] === $from ) {
					$spans[ $last_span ][1] = $to;
				} else {
					$spans[] = [ $from, $to ];
				}
			}
			return $spans;
		};
		// Each day needs one query. Leave room for the snapshot, range and totals reads.
		if ( $first && $first->diff( $last )->days + 4 > Post_Views_Counter_Import::MAX_SOURCE_BATCHES ) {
			return $fail( 'visitor_traffic_work_limit', true );
		}
		$stats = [];
		$post_types = [];
		$tracked = array_map( 'sanitize_key', (array) Post_Views_Counter()->options['general']['post_types_count'] );
		$date_min = '';
		$date_max = '';
		$daily_views = 0;
		$groups = 0;
		$batches = 0;
		// Reserve the measured full-read and lookup envelope in addition to the shared reserve.
		$row_limit = $this->runtime->source_row_limit( 1668, null, 6 * MB_IN_BYTES );
		if ( $row_limit < 1 ) {
			return $fail( 'visitor_traffic_work_limit', true );
		}
		$retained_rows = 0;
		$memo_fits = function ( $rows, $field ) use ( &$post_types ) {
			$unseen = [];
			foreach ( $rows as $row ) {
				$id = $this->runtime->parse_positive_integer( $row[ $field ] );
				if ( $id && ! array_key_exists( $id, $post_types ) ) {
					$unseen[ $id ] = true;
				}
			}
			return count( $post_types ) + count( $unseen ) <= 10000;
		};
		for ( $day = $first; $day && $day <= $last; $day = $day->modify( '+1 day' ) ) {
			$spans = $day_spans( $day );
			if ( ! $spans ) {
				continue;
			}
			$bounds = [];
			$params = [ $snapshot, gmdate( 'Y-m-d', $spans[0][0] ), gmdate( 'Y-m-d', $spans[ count( $spans ) - 1 ][1] ) ];
			foreach ( $spans as $span ) {
				$bounds[] = '(TIMESTAMP(`hit_date`, `hit_time`) >= %s AND TIMESTAMP(`hit_date`, `hit_time`) < %s)';
				$params[] = gmdate( 'Y-m-d H:i:s', $span[0] );
				$params[] = gmdate( 'Y-m-d H:i:s', $span[1] );
			}
			$params[] = 10001;
			$trim = implode( ' OR ', $bounds );
			if ( $this->runtime->source_time_limit_reached() ) {
				return $this->runtime->source_time_limit_result( 'visitor_traffic', $mode );
			}
			$wpdb->last_error = '';
			$rows = $this->runtime->private_provider_query( 'get_results', $wpdb->prepare( "SELECT BINARY `hit_page_id` AS `hit_page_id`, SUM(CASE WHEN BINARY `hit_page_id` = '1' AND BINARY `hit_page_title` = 'First Visit' THEN 0 ELSE 1 END) AS views FROM `ahc_hits` WHERE `hit_id` <= %d{$site_sql} AND `hit_date` BETWEEN %s AND %s AND ({$trim}) GROUP BY BINARY `hit_page_id` LIMIT %d", $params ), ARRAY_A );
			$batches++;
			if ( $wpdb->last_error !== '' ) {
				return $fail( 'visitor_traffic_hits_failed' );
			}
			$groups += count( $rows );
			if ( count( $rows ) > 10000 ) {
				return $fail( 'visitor_traffic_work_limit', true );
			}
			$eligible_rows = array_filter( $rows, static function ( $row ) {
				return preg_match( '/^[1-9][0-9]*$/D', $row['hit_page_id'] ) === 1 && (int) $row['views'] > 0;
			} );
			if ( $this->runtime->source_time_limit_reached() ) {
				return $this->runtime->source_time_limit_result( 'visitor_traffic', $mode );
			}
			if ( ! $memo_fits( $eligible_rows, 'hit_page_id' ) ) {
				return $fail( 'visitor_traffic_work_limit', true );
			}
			if ( ! $this->runtime->resolve_source_post_types( $eligible_rows, 'hit_page_id', $post_types ) ) {
				return $fail( 'visitor_traffic_post_lookup_failed' );
			}
			foreach ( $rows as $row ) {
				if ( preg_match( '/^[1-9][0-9]*$/D', $row['hit_page_id'] ) !== 1 ) {
					continue;
				}
				$post_id = $this->runtime->parse_positive_integer( $row['hit_page_id'] );
				$count = (int) $row['views'];
				if ( ! $post_id || ! $count || empty( $post_types[ $post_id ] ) || ! in_array( $post_types[ $post_id ], $tracked, true ) ) {
					continue;
				}
				$date = $day->format( 'Y-m-d' );
				$keys = $this->runtime->get_period_keys_from_timestamp( strtotime( $date . ' 00:00:00 UTC' ), true );
				$retained_rows += $this->runtime->accumulate_source_count( $stats, $post_id, $keys, $count );
				if ( $retained_rows > $row_limit ) {
					return $fail( 'visitor_traffic_work_limit', true );
				}
				$daily_views += $count;
				$date_min = $date_min === '' || $date < $date_min ? $date : $date_min;
				$date_max = $date_max === '' || $date > $date_max ? $date : $date_max;
			}
		}
		$totals_only_posts = 0;
		if ( $this->runtime->source_time_limit_reached() ) {
			return $this->runtime->source_time_limit_result( 'visitor_traffic', $mode );
		}
		$wpdb->last_error = '';
		$previous = $wpdb->suppress_errors( true );
		$title = $wpdb->get_var( 'SHOW CREATE TABLE `ahc_title_traffic`' );
		// Only MySQL's no-such-table error permits the daily-only fallback.
		$missing_title = $wpdb->last_error !== '' && $wpdb->dbh instanceof mysqli && mysqli_errno( $wpdb->dbh ) === 1146;
		$wpdb->suppress_errors( $previous );
		if ( ! $missing_title && ( $wpdb->last_error !== '' || $title !== 'ahc_title_traffic' ) ) {
			return $fail( 'visitor_traffic_title_probe_failed' );
		}
		if ( ! $missing_title ) {
			if ( $this->runtime->source_time_limit_reached() ) {
				return $this->runtime->source_time_limit_result( 'visitor_traffic', $mode );
			}
			$wpdb->last_error = '';
			$title_columns = $this->runtime->private_provider_query( 'get_col', 'SHOW COLUMNS FROM `ahc_title_traffic`' );
			if ( $wpdb->last_error !== '' ) {
				return $fail( 'visitor_traffic_title_shape_failed' );
			}
			if ( ! array_diff( [ 'til_page_id', 'til_hits' ], $title_columns ) && ( ! is_multisite() || in_array( 'site_id', $title_columns, true ) ) ) {
				$title_site = in_array( 'site_id', $title_columns, true ) ? $wpdb->prepare( ' WHERE `site_id` = %d', $site ) : '';
				if ( $this->runtime->source_time_limit_reached() ) {
					return $this->runtime->source_time_limit_result( 'visitor_traffic', $mode );
				}
				$wpdb->last_error = '';
				$rows = $this->runtime->private_provider_query( 'get_results', $wpdb->prepare( "SELECT BINARY `til_page_id` AS `til_page_id`, SUM(`til_hits`) AS views FROM `ahc_title_traffic`{$title_site} GROUP BY BINARY `til_page_id` LIMIT %d", 10001 ), ARRAY_A );
				$batches++;
				if ( $wpdb->last_error !== '' ) {
					return $fail( 'visitor_traffic_totals_failed' );
				}
				$groups += count( $rows );
				if ( count( $rows ) > 10000 ) {
					return $fail( 'visitor_traffic_work_limit', true );
				}
				$eligible_rows = array_filter( $rows, function ( $row ) {
					return preg_match( '/^[1-9][0-9]*$/D', $row['til_page_id'] ) === 1 && $this->runtime->parse_positive_integer( $row['views'] );
				} );
				if ( $this->runtime->source_time_limit_reached() ) {
					return $this->runtime->source_time_limit_result( 'visitor_traffic', $mode );
				}
				if ( ! $memo_fits( $eligible_rows, 'til_page_id' ) ) {
					return $fail( 'visitor_traffic_work_limit', true );
				}
				if ( ! $this->runtime->resolve_source_post_types( $eligible_rows, 'til_page_id', $post_types ) ) {
					return $fail( 'visitor_traffic_post_lookup_failed' );
				}
				foreach ( $rows as $row ) {
					if ( preg_match( '/^[1-9][0-9]*$/D', $row['til_page_id'] ) !== 1 ) {
						continue;
					}
					$post_id = $this->runtime->parse_positive_integer( $row['til_page_id'] );
					$count = $this->runtime->parse_positive_integer( $row['views'] );
					if ( ! $post_id || ! $count || empty( $post_types[ $post_id ] ) || ! in_array( $post_types[ $post_id ], $tracked, true ) ) {
						continue;
					}
					if ( ! isset( $stats[ $post_id ] ) ) {
						if ( ++$retained_rows > $row_limit ) {
							return $fail( 'visitor_traffic_work_limit', true );
						}
						$stats[ $post_id ] = [ 'daily' => [], 'weekly' => [], 'monthly' => [], 'yearly' => [], 'total' => 0 ];
						$totals_only_posts++;
					}
					$stats[ $post_id ]['total'] = max( $stats[ $post_id ]['total'], $count );
				}
			}
		}
		[ $totals, $tuples, $period_counts ] = $this->runtime->build_source_tuples( $stats, $mode );
		if ( $mode === 'import' ) {
			$this->runtime->import_diagnostics['snapshot_boundary'] = $snapshot;
			$this->runtime->import_diagnostics['logical_rows'] = $groups;
			$this->runtime->import_diagnostics['distinct_posts'] = count( $totals );
			$this->runtime->import_diagnostics['source_date_min'] = $date_min;
			$this->runtime->import_diagnostics['source_date_max'] = $date_max;
			$this->runtime->import_diagnostics['source_batches'] = $batches;
			$this->runtime->import_diagnostics['source_elapsed_ms'] = round( ( microtime( true ) - $start ) * 1000, 3 );
			if ( empty( $totals ) ) {
				$this->runtime->log_import_diagnostics();
				return [ 'success' => false, 'message' => __( 'No valid post data found to import.', 'post-views-counter' ) ];
			}
			return $this->writer->complete_source_import( $totals, $tuples, $period_counts, $strategy, 'visitor_traffic' );
		}
		$message_stats = [ 'total_views' => array_sum( $totals ), 'posts_processed' => count( $totals ), 'periods' => $period_counts, 'source' => $this->runtime->get_provider_label( 'visitor_traffic' ) ];
		$message = $this->runtime->generate_import_message( $message_stats, 'analyze' );
		$message .= ' ' . sprintf( __( 'Kept days: %1$s to %2$s. Posts known only from totals: %3$s. Views only in totals: %4$s.', 'post-views-counter' ), $first ? $first->format( 'Y-m-d' ) : '—', $last ? $last->format( 'Y-m-d' ) : '—', number_format_i18n( $totals_only_posts ), number_format_i18n( array_sum( $totals ) - $daily_views ) );
		return [ 'count' => array_sum( $totals ), 'message' => $message ];
	}
}
