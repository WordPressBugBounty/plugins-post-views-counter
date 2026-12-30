<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

class Post_Views_Counter_Import_Provider_Wp_Stats_Manager {
	private $importer;
	private $runtime;
	private $writer;

	public function __construct( $importer, $runtime, $writer ) {
		$this->importer = $importer;
		$this->runtime = $runtime;
		$this->writer = $writer;
	}

	public function is_wp_stats_manager_available() {
		global $wpdb;
		if ( is_multisite() ) {
			return false;
		}
		foreach ( [ 'wsm_logVisit', 'wsm_url_log' ] as $suffix ) {
			$table = $wpdb->base_prefix . $suffix;
			$column = str_replace( '`', '``', 'Tables_in_' . $wpdb->dbname );
			$query = $wpdb->prepare( "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE' AND `{$column}` = %s", $table );
			$found = $this->runtime->private_provider_query( 'get_var', $query );
			if ( $found !== $table && ( ! is_string( $found ) || strcasecmp( $found, $table ) !== 0 || (int) $this->runtime->private_provider_query( 'get_var', 'SELECT @@lower_case_table_names' ) !== 1 ) ) {
				return false;
			}
		}
		return true;
	}

	public function render_provider_wp_stats_manager() {
		$provider = $this->importer->get_provider( 'wp_stats_manager' );
		$description = $this->runtime->generate_provider_description( $provider['supports'], 'wp_stats_manager' );
		return '<div class="pvc-provider-fields"><p class="description">' . esc_html( $description ) . '</p></div>';
	}

	public function sanitize_provider_wp_stats_manager( $inputs ) {
		return [];
	}

	public function analyse_provider_wp_stats_manager( $inputs ) {
		return $this->process_wp_stats_manager_provider( 'analyze', 'merge' );
	}

	public function import_provider_wp_stats_manager( $inputs, $strategy ) {
		return $this->process_wp_stats_manager_provider( 'import', $strategy );
	}

	/** Aggregate bounded primary-key ranges before writing any Views. */
	private function process_wp_stats_manager_provider( $mode, $strategy ) {
		global $wpdb;
		$start = microtime( true );
		if ( $mode === 'import' ) {
			$this->runtime->start_import_diagnostics( 'wp_stats_manager', 'source' );
		}
		$fail = function ( $code, $limit = false ) use ( $mode ) {
			if ( $limit ) {
				$message = __( 'The WP Stats Manager source is too large for a synchronous import. No data was written.', 'post-views-counter' );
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
		if ( ! $this->is_wp_stats_manager_available() ) {
			return $fail( 'wp_stats_manager_unavailable' );
		}
		if ( $this->runtime->source_time_limit_reached() ) {
			return $this->runtime->source_time_limit_result( 'wp_stats_manager', $mode );
		}
		$hits = esc_sql( $wpdb->base_prefix . 'wsm_logVisit' );
		$urls = esc_sql( $wpdb->base_prefix . 'wsm_url_log' );
		$wpdb->last_error = '';
		$snapshot = $this->runtime->private_provider_query( 'get_var', "SELECT MAX(`id`) FROM `{$hits}`" );
		if ( $wpdb->last_error !== '' ) {
			return $fail( 'wp_stats_manager_snapshot_failed' );
		}
		$snapshot = (int) $snapshot;
		$utc = new DateTimeZone( 'UTC' );
		$local = Post_Views_Counter()->options['general']['count_time'] !== 'gmt';
		$zone = $local ? wp_timezone() : $utc;
		$bucket = $local ? "DATE_FORMAT(lv.`serverTime`, '%%Y-%%m-%%d %%H'), FLOOR(MINUTE(lv.`serverTime`) / 15)" : 'DATE(lv.`serverTime`)';
		$select = $local ? "DATE_FORMAT(lv.`serverTime`, '%%Y-%%m-%%d %%H') AS bucket, FLOOR(MINUTE(lv.`serverTime`) / 15) AS quarter" : 'DATE(lv.`serverTime`) AS bucket';
		$stats = [];
		$post_types = [];
		$tracked = array_map( 'sanitize_key', (array) Post_Views_Counter()->options['general']['post_types_count'] );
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
		for ( $cursor = 0; $cursor < $snapshot; $cursor = $end ) {
			if ( $batches >= Post_Views_Counter_Import::MAX_SOURCE_BATCHES ) {
				return $fail( 'wp_stats_manager_work_limit', true );
			}
			if ( $this->runtime->source_time_limit_reached() ) {
				return $this->runtime->source_time_limit_result( 'wp_stats_manager', $mode );
			}
			$wpdb->last_error = '';
			$end = $this->runtime->private_provider_query( 'get_var', $wpdb->prepare( "SELECT `id` FROM `{$hits}` WHERE `id` > %d AND `id` <= %d ORDER BY `id` LIMIT 1 OFFSET %d", $cursor, $snapshot, Post_Views_Counter_Import::SOURCE_BATCH_SIZE - 1 ) );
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
		}
		[ $totals, $tuples, $period_counts ] = $this->runtime->build_source_tuples( $stats, $mode );
		if ( $mode === 'import' ) {
			$this->runtime->import_diagnostics['snapshot_boundary'] = $snapshot;
			$this->runtime->import_diagnostics['raw_rows'] = $raw_rows;
			$this->runtime->import_diagnostics['logical_rows'] = $groups;
			$this->runtime->import_diagnostics['distinct_posts'] = count( $totals );
			$this->runtime->import_diagnostics['skipped_count'] = $other_rows + $skipped_rows;
			$this->runtime->import_diagnostics['source_date_min'] = $date_min;
			$this->runtime->import_diagnostics['source_date_max'] = $date_max;
			$this->runtime->import_diagnostics['source_batches'] = $batches;
			$this->runtime->import_diagnostics['source_elapsed_ms'] = round( ( microtime( true ) - $start ) * 1000, 3 );
			if ( empty( $totals ) ) {
				$this->runtime->log_import_diagnostics();
				return [ 'success' => false, 'message' => __( 'No valid post data found to import.', 'post-views-counter' ) ];
			}
			return $this->writer->complete_source_import( $totals, $tuples, $period_counts, $strategy, 'wp_stats_manager' );
		}
		$message_stats = [ 'total_views' => array_sum( $totals ), 'posts_processed' => count( $totals ), 'periods' => $period_counts, 'source' => $this->runtime->get_provider_label( 'wp_stats_manager' ) ];
		$message = $this->runtime->generate_import_message( $message_stats, 'analyze' );
		$message .= ' ' . sprintf( __( 'Date range: %1$s to %2$s. Other-page rows skipped: %3$s. Untracked or missing post rows skipped: %4$s.', 'post-views-counter' ), $date_min !== '' ? $date_min : '—', $date_max !== '' ? $date_max : '—', number_format_i18n( $other_rows ), number_format_i18n( $skipped_rows ) );
		return [ 'count' => array_sum( $totals ), 'message' => $message ];
	}
}
