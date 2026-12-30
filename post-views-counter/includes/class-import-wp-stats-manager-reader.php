<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

class Post_Views_Counter_Import_Wp_Stats_Manager_Reader {
	private $importer;
	private $runtime;
	private $provider;

	public function __construct( $importer, $runtime, $provider ) {
		$this->importer = $importer;
		$this->runtime = $runtime;
		$this->provider = $provider;
	}

	/** Check the source shape and capture the upper primary-key boundary. */
	public function begin() {
		global $wpdb;
		if ( ! $this->provider->is_wp_stats_manager_available() ) {
			return [ 'code' => 'wp_stats_manager_unavailable' ];
		}
		if ( $this->runtime->source_time_limit_reached() ) {
			return [ 'code' => 'wp_stats_manager_time_limit' ];
		}
		$hits = esc_sql( $wpdb->base_prefix . 'wsm_logVisit' );
		$wpdb->last_error = '';
		$snapshot = $this->runtime->private_provider_query( 'get_var', "SELECT MAX(`id`) FROM `{$hits}`" );
		if ( $wpdb->last_error !== '' ) {
			return [ 'code' => 'wp_stats_manager_snapshot_failed' ];
		}
		return [ 'code' => 'ok', 'snapshot' => (int) $snapshot ];
	}

	/** Read one bounded batch using the settings and boundary saved at Start. */
	public function read_step( $state, $budget ) {
		if ( ! is_int( $budget ) || $budget < 1 ) {
			return [ 'code' => 'invalid_budget' ];
		}
		$result = $this->process_wp_stats_manager_provider( $state['mode'], $state, $budget );
		if ( ! isset( $result['code'] ) && isset( $result['error_code'] ) ) {
			$result['code'] = $result['error_code'];
		}
		return $result;
	}

	/** Merge a step into the retained destination periods, bounded by the current request. */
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
		foreach ( [ 'other_rows', 'skipped_rows' ] as $key )
			$summary[ $key ] += $entry['summary'][ $key ];
		foreach ( [ 'date_min', 'date_max' ] as $key ) {
			$value = $entry['summary'][ $key ];
			if ( $value && ( ! $summary[ $key ] || ( $key === 'date_min' ? $value < $summary[ $key ] : $value > $summary[ $key ] ) ) )
				$summary[ $key ] = $value;
		}
		return true;
	}

	/** Build the same Analyse result as the single-request path. */
	public function analysis_result( $stats, $summary ) {
		[ $totals, , $period_counts ] = $this->runtime->build_source_tuples( $stats, 'analyze' );
		$message_stats = [ 'total_views' => array_sum( $totals ), 'posts_processed' => count( $totals ), 'periods' => $period_counts, 'source' => $this->runtime->get_provider_label( 'wp_stats_manager' ) ];
		$message = $this->runtime->generate_import_message( $message_stats, 'analyze' );
		$format_date = static function ( $date ) { return $date ? self::format_summary_date( $date ) : '—'; };
		$message .= ' ' . sprintf( __( 'Date range: %1$s to %2$s. Other-page rows skipped: %3$s. Untracked or missing post rows skipped: %4$s.', 'post-views-counter' ), $format_date( $summary['date_min'] ), $format_date( $summary['date_max'] ), number_format_i18n( $summary['other_rows'] ), number_format_i18n( $summary['skipped_rows'] ) );
		return [ 'count' => array_sum( $totals ), 'message' => $message ];
	}

	private static function format_summary_date( $date ) {
		$date = str_pad( (string) $date, 8, '0', STR_PAD_LEFT );
		return substr( $date, 0, 4 ) . '-' . substr( $date, 4, 2 ) . '-' . substr( $date, 6, 2 );
	}

	/** Aggregate bounded primary-key ranges before writing any Views. */
	private function process_wp_stats_manager_provider( $mode, $state, $budget ) {
		global $wpdb;
		$fail = function ( $code, $limit = false ) use ( $mode ) {
			if ( $limit ) {
				$message = __( 'The WP Stats Manager source is too large to process in this step. No data was written.', 'post-views-counter' );
				if ( $mode === 'import' ) {
					$this->runtime->import_diagnostics['failure_code'] = $code;
					$this->runtime->log_import_diagnostics();
				}
				return $mode === 'import' ? [ 'success' => false, 'type' => 'error', 'error_code' => $code, 'message' => $message ] : [ 'count' => 0, 'type' => 'error', 'error_code' => $code, 'message' => $message ];
			}
			return $mode === 'import' ? $this->runtime->import_failure_result( 'wp_stats_manager', $code ) : [ 'count' => 0, 'type' => 'error', 'error_code' => $code, 'message' => __( 'The WP Stats Manager source could not be analyzed because a database operation failed.', 'post-views-counter' ) ];
		};
		if ( is_multisite() ) {
			$code = 'wp_stats_manager_unavailable';
			$message = __( 'WP Stats Manager imports are available only on single-site installations. No data was written.', 'post-views-counter' );
			if ( $mode === 'import' ) {
				$this->runtime->import_diagnostics['failure_code'] = $code;
				$this->runtime->log_import_diagnostics();
				return [ 'success' => false, 'type' => 'error', 'error_code' => $code, 'message' => $message ];
			}
			return [ 'count' => 0, 'type' => 'error', 'error_code' => $code, 'message' => $message ];
		}
		$snapshot = $state['snapshot'];
		$hits = esc_sql( $wpdb->base_prefix . 'wsm_logVisit' );
		$urls = esc_sql( $wpdb->base_prefix . 'wsm_url_log' );
		$utc = new DateTimeZone( 'UTC' );
		$local = $state['settings']['count_time'] !== 'gmt';
		$zone = $local ? new DateTimeZone( $state['settings']['timezone'] ) : $utc;
		$bucket = $local ? "DATE_FORMAT(lv.`serverTime`, '%%Y-%%m-%%d %%H'), FLOOR(MINUTE(lv.`serverTime`) / 15)" : 'DATE(lv.`serverTime`)';
		$select = $local ? "DATE_FORMAT(lv.`serverTime`, '%%Y-%%m-%%d %%H') AS bucket, FLOOR(MINUTE(lv.`serverTime`) / 15) AS quarter" : 'DATE(lv.`serverTime`) AS bucket';
		$stats = [];
		$post_types = [];
		$tracked = $state['settings']['post_types_count'];
		$date_min = '';
		$date_max = '';
		$other_rows = 0;
		$skipped_rows = 0;
		$raw_rows = 0;
		$groups = 0;
		$retained_rows = 0;
		$batches = 0;
		$row_limit = $this->runtime->source_row_limit( 1658 );
		if ( $row_limit < 1 ) {
			return $fail( 'wp_stats_manager_work_limit', true );
		}
		$batch_size = min( Post_Views_Counter_Import::SOURCE_BATCH_SIZE, $budget );
		for ( $cursor = $state['cursor']; $cursor < $snapshot; $cursor = $end ) {
			if ( $batches >= Post_Views_Counter_Import::MAX_SOURCE_BATCHES ) {
				return $fail( 'wp_stats_manager_work_limit', true );
			}
			if ( $this->runtime->source_time_limit_reached() ) {
				return $this->runtime->source_time_limit_result( 'wp_stats_manager', $mode );
			}
			$wpdb->last_error = '';
			$end = $this->runtime->private_provider_query( 'get_var', $wpdb->prepare( "SELECT `id` FROM `{$hits}` WHERE `id` > %d AND `id` <= %d ORDER BY `id` LIMIT 1 OFFSET %d", $cursor, $snapshot, $batch_size - 1 ) );
			if ( $wpdb->last_error !== '' ) {
				return $fail( 'wp_stats_manager_boundary_failed' );
			}
			$end = $end === null ? $snapshot : (int) $end;
			if ( $this->runtime->source_time_limit_reached() ) {
				return $this->runtime->source_time_limit_result( 'wp_stats_manager', $mode );
			}
			$wpdb->last_error = '';
			$rows = $this->runtime->private_provider_query( 'get_results', $wpdb->prepare( "SELECT {$select}, ul.`pageId` AS post_id, COUNT(*) AS views FROM `{$hits}` lv JOIN `{$urls}` ul ON ul.`id` = lv.`URLId` WHERE lv.`id` > %d AND lv.`id` <= %d AND ul.`pageId` > 0 GROUP BY {$bucket}, ul.`pageId`", $cursor, $end ), ARRAY_A );
			if ( $wpdb->last_error !== '' ) {
				return $fail( 'wp_stats_manager_batch_failed' );
			}
			if ( count( $rows ) > Post_Views_Counter_Import::SOURCE_BATCH_SIZE ) {
				return $fail( 'wp_stats_manager_work_limit', true );
			}
			if ( $this->runtime->source_time_limit_reached() ) {
				return $this->runtime->source_time_limit_result( 'wp_stats_manager', $mode );
			}
			$wpdb->last_error = '';
			$other = $this->runtime->private_provider_query( 'get_var', $wpdb->prepare( "SELECT COUNT(*) FROM `{$hits}` lv JOIN `{$urls}` ul ON ul.`id` = lv.`URLId` WHERE lv.`id` > %d AND lv.`id` <= %d AND (ul.`pageId` IS NULL OR ul.`pageId` <= 0)", $cursor, $end ) );
			if ( $wpdb->last_error !== '' ) {
				return $fail( 'wp_stats_manager_skipped_failed' );
			}
			$other_rows += (int) $other;
			$raw_rows += (int) $other;
			if ( $local ) {
				// A local date is monotonic between offset transitions; check both sides of each one.
				$expanded = [];
				$refined = [];
				foreach ( $rows as $row ) {
					$instant = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $row['bucket'] . ':' . sprintf( '%02d', (int) $row['quarter'] * 15 ), $utc );
					if ( ! $instant ) {
						$expanded[] = $row;
						continue;
					}
					$begin = $instant->getTimestamp();
					$last = $begin + 899;
					$day = $instant->setTimezone( $zone )->format( 'Y-m-d' );
					$ambiguous = $instant->modify( '+899 seconds' )->setTimezone( $zone )->format( 'Y-m-d' ) !== $day;
					$transitions = $zone->getTransitions( $begin, $last + 1 );
					if ( is_array( $transitions ) ) {
						foreach ( array_slice( $transitions, 1 ) as $transition ) {
							$at = (int) $transition['ts'];
							if ( ( new DateTimeImmutable( '@' . ( $at - 1 ) ) )->setTimezone( $zone )->format( 'Y-m-d' ) !== $day || ( new DateTimeImmutable( '@' . $at ) )->setTimezone( $zone )->format( 'Y-m-d' ) !== $day ) {
								$ambiguous = true;
								break;
							}
						}
					}
					if ( ! $ambiguous ) {
						$expanded[] = $row;
						continue;
					}
					$refined[ $begin ] = [ $instant->format( 'Y-m-d H:i:s' ), $instant->modify( '+15 minutes' )->format( 'Y-m-d H:i:s' ) ];
				}
				if ( $refined ) {
					// One indexed batch read resolves all ambiguous quarters, even across many days.
					$intervals = [];
					$args = [ $cursor, $end ];
					foreach ( $refined as $bounds ) {
						$intervals[] = '(lv.`serverTime` >= %s AND lv.`serverTime` < %s)';
						$args[] = $bounds[0];
						$args[] = $bounds[1];
					}
					if ( $this->runtime->source_time_limit_reached() ) {
						return $this->runtime->source_time_limit_result( 'wp_stats_manager', $mode );
					}
					$wpdb->last_error = '';
					$exact = $this->runtime->private_provider_query( 'get_results', $wpdb->prepare( "SELECT lv.`serverTime` AS bucket, ul.`pageId` AS post_id, COUNT(*) AS views FROM `{$hits}` lv JOIN `{$urls}` ul ON ul.`id` = lv.`URLId` WHERE lv.`id` > %d AND lv.`id` <= %d AND (" . implode( ' OR ', $intervals ) . ") AND ul.`pageId` > 0 GROUP BY lv.`serverTime`, ul.`pageId`", $args ), ARRAY_A );
					if ( $wpdb->last_error !== '' ) {
						return $fail( 'wp_stats_manager_batch_failed' );
					}
					if ( count( $exact ) > Post_Views_Counter_Import::SOURCE_BATCH_SIZE ) {
						return $fail( 'wp_stats_manager_work_limit', true );
					}
					foreach ( $exact as $exact_row ) {
						$exact_row['exact'] = true;
						$expanded[] = $exact_row;
					}
				}
				$rows = $expanded;
			}
			if ( count( $rows ) > Post_Views_Counter_Import::SOURCE_BATCH_SIZE ) {
				return $fail( 'wp_stats_manager_work_limit', true );
			}
			$groups += count( $rows );
			$batches++;
			$unseen = [];
			foreach ( $rows as $row ) {
				$post_id = $this->runtime->parse_positive_integer( $row['post_id'] );
				if ( $post_id && ! array_key_exists( $post_id, $post_types ) ) {
					$unseen[ $post_id ] = false;
				}
			}
			// Bound the request-long eligibility memo before querying this batch.
			if ( count( $post_types ) + count( $unseen ) > 10000 ) {
				return $fail( 'wp_stats_manager_work_limit', true );
			}
			if ( $unseen ) {
				if ( $this->runtime->source_time_limit_reached() ) {
					return $this->runtime->source_time_limit_result( 'wp_stats_manager', $mode );
				}
				$ids = array_keys( $unseen );
				$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
				$posts = esc_sql( $wpdb->posts );
				$wpdb->last_error = '';
				$suppressed = $wpdb->suppress_errors( true );
				$types = $wpdb->get_results( $wpdb->prepare( "SELECT `ID`, `post_type` FROM `{$posts}` WHERE `ID` IN ({$placeholders})", $ids ), ARRAY_A );
				$wpdb->suppress_errors( $suppressed );
				if ( $wpdb->last_error !== '' || ! is_array( $types ) ) {
					return $fail( 'wp_stats_manager_post_lookup_failed' );
				}
				foreach ( $types as $type ) {
					$unseen[ (int) $type['ID'] ] = $type['post_type'];
				}
				$post_types += $unseen;
			}
			foreach ( $rows as $row ) {
				$count = (int) $row['views'];
				$raw_rows += $count;
				$post_id = $this->runtime->parse_positive_integer( $row['post_id'] );
				if ( ! $post_id || ! $post_types[ $post_id ] || ! in_array( $post_types[ $post_id ], $tracked, true ) ) {
					$skipped_rows += $count;
					continue;
				}
				$date = $row['bucket'];
				if ( $local ) {
					$instant = isset( $row['exact'] )
						? DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $date, $utc )
						: DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $date . ':' . sprintf( '%02d', (int) $row['quarter'] * 15 ), $utc );
					$date = $instant ? $instant->setTimezone( $zone )->format( 'Y-m-d' ) : '';
				}
				if ( ! $this->runtime->is_valid_source_date( $date ) ) {
					continue;
				}
				$keys = $this->runtime->get_period_keys_from_timestamp( strtotime( $date . ' 00:00:00 UTC' ), true );
				$retained_rows += $this->runtime->accumulate_source_count( $stats, $post_id, $keys, $count );
				if ( $retained_rows > $row_limit ) {
					return $fail( 'wp_stats_manager_work_limit', true );
				}
				$date_min = $date_min === '' || $date < $date_min ? $date : $date_min;
				$date_max = $date_max === '' || $date > $date_max ? $date : $date_max;
			}
			$cursor = $end;
			break;
		}
			$rows = [];
			foreach ( $stats as $post_id => $periods ) {
				foreach ( [ 'daily' => 0, 'weekly' => 1, 'monthly' => 2, 'yearly' => 3 ] as $key => $type ) {
					foreach ( $periods[ $key ] as $period => $count ) {
						$rows[] = [ 'id' => (int) $post_id, 'type' => $type, 'period' => (string) $period, 'count' => (int) $count ];
					}
				}
				$rows[] = [ 'id' => (int) $post_id, 'type' => 4, 'period' => 'total', 'count' => (int) $periods['total'] ];
			}
			return [
				'code' => 'ok', 'snapshot' => $snapshot, 'cursor' => $cursor,
				'entry' => [ 'rows' => $rows, 'summary' => [
					'raw_rows' => $raw_rows, 'groups' => $groups, 'batches' => $batches,
					'other_rows' => $other_rows, 'skipped_rows' => $skipped_rows,
					'date_min' => $date_min === '' ? 0 : (int) str_replace( '-', '', $date_min ),
					'date_max' => $date_max === '' ? 0 : (int) str_replace( '-', '', $date_max )
				] ]
			];
	}
}
