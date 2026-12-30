<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

class Post_Views_Counter_Import_Runtime {
	// The ceiling is the largest demonstrated dense stepped workload, not an extrapolation.
	const STEPPED_TERMINAL_CEILING = 20000;
	const STEPPED_TERMINAL_ROW_BYTES = 840;
	const STEPPED_TERMINAL_RESERVE_BYTES = 12582912;
	const STEPPED_TERMINAL_TIME_RESERVE = 7;

	private $importer;
	public $import_provider_labels = [];
	public $statify_post_cache = [];
	public $import_diagnostics = [];

	public function __construct( $importer ) {
		$this->importer = $importer;
	}

	/** Accumulate a source count into the destination periods. */
	public function accumulate_source_count( &$stats, $post_id, $keys, $count ) {
		$created = 0;
		if ( ! isset( $stats[ $post_id ] ) ) {
			$stats[ $post_id ] = [ 'daily' => [], 'weekly' => [], 'monthly' => [], 'yearly' => [], 'total' => 0 ];
			$created++;
		}
		foreach ( [ 'day' => 'daily', 'week' => 'weekly', 'month' => 'monthly', 'year' => 'yearly' ] as $key => $type ) {
			$period = $keys[ $key ];
			if ( ! isset( $stats[ $post_id ][ $type ][ $period ] ) ) {
				$created++;
			}
			$stats[ $post_id ][ $type ][ $period ] = ( isset( $stats[ $post_id ][ $type ][ $period ] ) ? $stats[ $post_id ][ $type ][ $period ] : 0 ) + $count;
		}
		$stats[ $post_id ]['total'] += $count;
		return $created;
	}

	/** Prepare total-first destination tuples only for imports. */
	public function build_source_tuples( $stats, $mode ) {
		global $wpdb;
		$totals = [];
		$tuples = [];
		$period_counts = [ 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0 ];
		foreach ( $stats as $post_id => $periods ) {
			$totals[ $post_id ] = $periods['total'];
			if ( $mode === 'import' ) {
				$tuples[] = $wpdb->prepare( "(%d, 4, 'total', %d)", $post_id, $periods['total'] );
			}
			foreach ( [ 'daily' => 0, 'weekly' => 1, 'monthly' => 2, 'yearly' => 3 ] as $type => $number ) {
				foreach ( $periods[ $type ] as $period => $count ) {
					$period_counts[ $type ]++;
					if ( $mode === 'import' ) {
						$tuples[] = $wpdb->prepare( '(%d, %d, %s, %d)', $post_id, $number, $period, $count );
					}
				}
			}
		}
		return [ $totals, $tuples, $period_counts ];
	}

	/** Reserve memory for retained source data and the destination writer. */
	public function source_memory_limit( $limit ) {
		$memory_limit = ini_get( 'memory_limit' );
		if ( $memory_limit !== false && $memory_limit !== '-1' ) {
			$available = wp_convert_hr_to_bytes( $memory_limit ) - memory_get_usage( true ) - 8 * MB_IN_BYTES;
			$limit = min( $limit, max( 0, (int) floor( $available / 8192 ) ) );
		}
		return $limit;
	}

	/** Check the request age against the finite PHP limit, reserving time for the writer. */
	public function source_time_limit_reached() {
		$limit = (int) ini_get( 'max_execution_time' );
		if ( $limit <= 0 || ! isset( $_SERVER['REQUEST_TIME_FLOAT'] ) || ! is_numeric( $_SERVER['REQUEST_TIME_FLOAT'] ) ) {
			return false;
		}

		// Twice the largest observed write tail (0.7135432 s at 20,000 rows), rounded up.
		return microtime( true ) - (float) $_SERVER['REQUEST_TIME_FLOAT'] >= $limit - 2;
	}

	/** Sample once at the start of a stepped terminal merge. */
	public static function stepped_terminal_limit() {
		$baseline = memory_get_usage( true );
		$memory_limit = ini_get( 'memory_limit' );
		if ( $memory_limit === false || $memory_limit === '-1' )
			return self::STEPPED_TERMINAL_CEILING;
		$available = wp_convert_hr_to_bytes( $memory_limit ) - $baseline - self::STEPPED_TERMINAL_RESERVE_BYTES;
		return min( self::STEPPED_TERMINAL_CEILING, max( 0, (int) floor( $available / self::STEPPED_TERMINAL_ROW_BYTES ) ) );
	}

	/** Reserve the stepped tail independently of the single-request guard. */
	public static function stepped_time_limit_reached( $reserve ) {
		$limit = (int) ini_get( 'max_execution_time' );
		if ( $limit <= 0 || ! isset( $_SERVER['REQUEST_TIME_FLOAT'] ) || ! is_numeric( $_SERVER['REQUEST_TIME_FLOAT'] ) )
			return false;
		return microtime( true ) - (float) $_SERVER['REQUEST_TIME_FLOAT'] >= $limit - $reserve;
	}

	/** Return a refusal before Core writes any destination rows. */
	public function source_time_limit_result( $provider, $mode ) {
		$code = $provider . '_time_limit';
		$message = sprintf( __( 'The %s source is too large for a single request. No data was written.', 'post-views-counter' ), $this->get_provider_label( $provider ) );
		if ( $mode === 'import' ) {
			$this->import_diagnostics['failure_code'] = $code;
			$this->log_import_diagnostics();
			return [ 'success' => false, 'type' => 'error', 'error_code' => $code, 'message' => $message ];
		}
		return [ 'count' => 0, 'type' => 'error', 'error_code' => $code, 'message' => $message ];
	}

	/** The cost is twice the largest measured incremental peak per destination row. */
	public function source_row_limit( $cost, $available = null, $allowance = 0 ) {
		if ( $available === null ) {
			$memory_limit = ini_get( 'memory_limit' );
			if ( $memory_limit === false || $memory_limit === '-1' ) {
				return PHP_INT_MAX;
			}
			$available = wp_convert_hr_to_bytes( $memory_limit ) - memory_get_usage( true ) - 8 * MB_IN_BYTES;
		}
		return max( 0, (int) floor( ( $available - $allowance ) / $cost ) );
	}

	/**
	 * Generate a description for a provider based on its supports.
	 *
	 * @param array  $supports Provider capabilities.
	 * @param string $provider Provider slug.
	 * @return string
	 */
	public function generate_provider_description( $supports, $provider ) {
		$parts = [];

		// Date periods
		$dates = [];
		if ( in_array( 'total', $supports, true ) ) {
			$dates[] = _x( 'total', 'view_counts', 'post-views-counter' );
		}
		if ( in_array( 'yearly', $supports, true ) ) {
			$dates[] = _x( 'yearly', 'view_counts', 'post-views-counter' );
		}
		if ( in_array( 'monthly', $supports, true ) ) {
			$dates[] = _x( 'monthly', 'view_counts', 'post-views-counter' );
		}
		if ( in_array( 'weekly', $supports, true ) ) {
			$dates[] = _x( 'weekly', 'view_counts', 'post-views-counter' );
		}
		if ( in_array( 'daily', $supports, true ) ) {
			$dates[] = _x( 'daily', 'view_counts', 'post-views-counter' );
		}

		// Content types
		$content_labels = [
			'post_types' => _x( 'post types', 'view_counts', 'post-views-counter' )
		];

		$content = [];
		$content_keys = [ 'post_types' ];

		foreach ( $content_keys as $key ) {
			if ( in_array( $key, $supports, true ) && isset( $content_labels[ $key ] ) ) {
				$content[] = $content_labels[ $key ];
			}
		}

		if ( ! empty( $dates ) && ! empty( $content ) ) {
			$parts[] = sprintf( __( 'Imports %s view counts for %s', 'post-views-counter' ), $this->format_list( $dates ), $this->format_list( $content ) );
		} elseif ( ! empty( $dates ) ) {
			$parts[] = sprintf( __( 'Imports %s view counts', 'post-views-counter' ), $this->format_list( $dates ) );
		}

		/**
		 * Filter import provider description parts.
		 *
		 * Runs when a provider's settings fields are rendered.
		 *
		 * @since 1.7.15
		 *
		 * @param array $parts Description sentences without trailing periods.
		 * @param array $context Provider slug and declared supports.
		 * @param Post_Views_Counter_Import $importer Import handler instance.
		 */
		$parts = apply_filters( 'pvc_import_provider_description_parts', $parts, [
			'provider' => sanitize_key( $provider ),
			'supports' => array_values( array_filter( array_map( 'sanitize_key', (array) $supports ) ) )
		], $this->importer );
		$parts = is_array( $parts ) ? array_filter( array_map( 'sanitize_text_field', $parts ) ) : [];

		if ( empty( $parts ) ) {
			return '';
		}

		return implode( '. ', $parts ) . '.';
	}

	/**
	 * Format a list of items into a human-readable string.
	 *
	 * @param array $items
	 * @return string
	 */
	private function format_list( $items ) {
		if ( count( $items ) === 1 ) {
			return $items[0];
		}

		$last = array_pop( $items );
		return implode( ', ', $items ) . ' ' . _x( 'and', 'view_counts', 'post-views-counter' ) . ' ' . $last;
	}

	/** Count the rows matched by the stepped metadata source read. */
	public function count_meta_source( $meta_key ) {
		global $wpdb;
		$wpdb->last_error = '';
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value > 0", $meta_key ) );
		if ( $wpdb->last_error !== '' )
			return [ 'status' => 'error', 'error_code' => 'meta_source_query_failed' ];
		return [ 'status' => 'success', 'count' => (int) $count ];
	}

	/**
	 * Collect one indexed metadata source using shared batch mechanics.
	 *
	 * The retained single read avoids forcing a meta_id sort without a matching
	 * composite meta_key/meta_id index.
	 *
	 * @param string $meta_key Metadata key.
	 * @param string $provider Provider slug.
	 * @return array
	 */
	public function collect_meta_source( $meta_key, $provider ) {
		global $wpdb;

		$collected = [];
		$start = microtime( true );
		$fetch = function ( $cursor, $limit ) use ( $wpdb, $meta_key ) {
			$wpdb->last_error = '';
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value > 0", $meta_key ), ARRAY_A );

			if ( $wpdb->last_error !== '' ) {
				return [ 'status' => 'error', 'rows' => [], 'next_cursor' => null, 'done' => true, 'error_code' => 'meta_source_query_failed' ];
			}

			return [ 'status' => 'success', 'rows' => is_array( $rows ) ? $rows : [], 'next_cursor' => null, 'done' => true, 'error_code' => '' ];
		};
		$consume = function ( $rows ) use ( &$collected ) {
			$collected = $rows;
		};
		$run = $this->run_source_batches( null, $fetch, '__return_false', $consume, $provider );

		if ( $run['status'] === 'error' ) {
			return [ 'status' => 'error', 'rows' => [], 'totals_map' => [], 'compare_map' => [], 'total_views' => 0, 'error_code' => $run['error_code'] ];
		}

		$totals_map = [];
		$compare_map = [];
		$total_views = 0;
		foreach ( $collected as $row ) {
			$post_id = (int) $row['post_id'];
			$count = (int) $row['meta_value'];
			$total_views += $count;
			$totals_map[ $post_id ] = ( isset( $totals_map[ $post_id ] ) ? $totals_map[ $post_id ] : 0 ) + $count;
			$compare_map[ $post_id ] = isset( $compare_map[ $post_id ] ) ? max( $compare_map[ $post_id ], $count ) : $count;
		}

		if ( ! empty( $this->import_diagnostics ) && isset( $this->import_diagnostics['provider'] ) && $this->import_diagnostics['provider'] === $provider ) {
			$this->import_diagnostics['raw_rows'] = count( $collected );
			$this->import_diagnostics['logical_rows'] = count( $collected );
			$this->import_diagnostics['distinct_posts'] = count( $totals_map );
			$this->import_diagnostics['source_batches'] = $run['batches'];
			$this->import_diagnostics['source_elapsed_ms'] = round( ( microtime( true ) - $start ) * 1000, 3 );
		}

		return [
			'status' => 'success',
			'rows' => $collected,
			'totals_map' => $totals_map,
			'compare_map' => $compare_map,
			'total_views' => $total_views,
			'error_code' => ''
		];
	}

	/** Execute a provider database operation without exposing its statement in error logs. */
	public function private_provider_query( $method, ...$args ) {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			$result = $wpdb->$method( ...$args );
			if ( $wpdb->last_error !== '' ) {
				error_log( 'PVC import database error: provider_query_failed' );
			}
			return $result;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/** Resolve source IDs once per operation, without loading complete posts. */
	public function resolve_source_post_types( $rows, $field, &$post_types ) {
		global $wpdb;
		$unseen = [];
		foreach ( $rows as $row ) {
			$id = $this->parse_positive_integer( $row[ $field ] );
			if ( $id && ! array_key_exists( $id, $post_types ) ) {
				$unseen[ $id ] = false;
			}
		}
		if ( ! $unseen ) {
			return true;
		}
		$ids = array_keys( $unseen );
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$posts = esc_sql( $wpdb->posts );
		$wpdb->last_error = '';
		$types = $this->private_provider_query( 'get_results', $wpdb->prepare( "SELECT `ID`, `post_type` FROM `{$posts}` WHERE `ID` IN ({$placeholders})", $ids ), ARRAY_A );
		if ( $wpdb->last_error !== '' || ! is_array( $types ) ) {
			return false;
		}
		foreach ( $types as $type ) {
			$unseen[ (int) $type['ID'] ] = $type['post_type'];
		}
		$post_types += $unseen;
		return true;
	}

	/**
	 * Parse a positive decimal integer without accepting partial strings.
	 *
	 * @param mixed $value Source value.
	 * @return int
	 */
	public function parse_positive_integer( $value ) {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( $value === '' || preg_match( '/^\d+$/', $value ) !== 1 ) {
			return 0;
		}

		$value = (int) $value;
		return $value > 0 ? $value : 0;
	}

	/**
	 * Validate a source date exactly.
	 *
	 * Rejects malformed values, zero dates, year zero and impossible calendar
	 * dates. This strict policy applies to Page Views Count source rows, to
	 * the reported source date range and to Statify calendar-period
	 * eligibility (see has_calendar_periods()). Statify rows still reach the
	 * mapping and non-post callbacks with their legacy inputs.
	 *
	 * @param mixed $value Source date.
	 * @return bool
	 */
	public function is_valid_source_date( $value ) {
		if ( ! is_string( $value ) || preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts ) !== 1 ) {
			return false;
		}

		$year = (int) $parts[1];

		// a four-digit format still allows year zero, which is not a real date
		if ( $year < 1 || ! checkdate( (int) $parts[2], (int) $parts[3], $year ) ) {
			return false;
		}

		$date = DateTime::createFromFormat( '!Y-m-d', $value );
		return $date instanceof DateTime && $date->format( 'Y-m-d' ) === $value;
	}

	/**
	 * Check whether a source date yields calendar period keys.
	 *
	 * The original date string decides: PHP silently normalizes impossible
	 * dates (2024-02-30 becomes 1 March) and turns a zero date into
	 * negative-year keys, so neither may reach a day, week, month or year row.
	 * Keys that do not have the stored period widths are refused as well.
	 * Views from a date that fails are eligible for lifetime totals only.
	 *
	 * @param mixed $value Source date.
	 * @param array $period_keys Keys built from the date's timestamp.
	 * @return bool
	 */
	public function has_calendar_periods( $value, $period_keys ) {
		if ( ! $this->is_valid_source_date( $value ) ) {
			return false;
		}

		foreach ( [ 'day' => 8, 'week' => 6, 'month' => 6, 'year' => 4 ] as $key => $length ) {
			if ( ! isset( $period_keys[ $key ] ) || ! is_string( $period_keys[ $key ] ) || preg_match( '/^[0-9]{' . $length . '}$/D', $period_keys[ $key ] ) !== 1 ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Build the Statify notice details: skipped URLs and undated views.
	 *
	 * The undated figure is a source count: those views are eligible for
	 * lifetime totals only, whatever the import strategy then keeps.
	 *
	 * @param string $mode analyze|import.
	 * @param int $skipped_targets Skipped source URLs.
	 * @param int $undated_views Source post views without usable calendar periods.
	 * @return string
	 */
	public function statify_additional_info( $mode, $skipped_targets, $undated_views ) {
		$info = [];

		if ( $skipped_targets ) {
			$info[] = sprintf( $mode === 'analyze' ? __( 'Would skip %s non-post URLs.', 'post-views-counter' ) : __( 'Skipped %s non-post URLs.', 'post-views-counter' ), number_format_i18n( $skipped_targets ) );
		}

		if ( $undated_views ) {
			if ( $mode === 'analyze' ) {
				$sentence = _n( '%s source post view has a date that cannot be used for calendar periods and would be eligible for lifetime totals only.', '%s source post views have dates that cannot be used for calendar periods and would be eligible for lifetime totals only.', $undated_views, 'post-views-counter' );
			} else {
				$sentence = _n( '%s source post view had a date that could not be used for calendar periods and was eligible for lifetime totals only.', '%s source post views had dates that could not be used for calendar periods and were eligible for lifetime totals only.', $undated_views, 'post-views-counter' );
			}

			$info[] = sprintf( $sentence, number_format_i18n( $undated_views ) );
		}

		return implode( ' ', $info );
	}

	/**
	 * Resolve and cache whether a source post is tracked.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $tracked_post_types Tracked types.
	 * @param array $cache Request-local type cache.
	 * @return bool
	 */
	public function is_tracked_source_post( $post_id, $tracked_post_types, &$cache ) {
		if ( ! array_key_exists( $post_id, $cache ) ) {
			$cache[ $post_id ] = get_post_type( $post_id );
		}

		return $cache[ $post_id ] && in_array( $cache[ $post_id ], $tracked_post_types, true );
	}

	/**
	 * Execute provider-owned source batches with cursor safety checks.
	 *
	 * @param mixed    $cursor Initial opaque cursor.
	 * @param callable $fetch Provider batch fetcher.
	 * @param callable $advanced Provider cursor comparison.
	 * @param callable $consume Batch consumer.
	 * @param string   $provider Built-in provider slug.
	 * @return array
	 */
	public function run_source_batches( $cursor, $fetch, $advanced, $consume, $provider = '' ) {
		$source_rows = 0;
		$batches = 0;

		while ( $batches < Post_Views_Counter_Import::MAX_SOURCE_BATCHES ) {
			if ( $provider !== '' && $this->source_time_limit_reached() ) {
				return [ 'status' => 'error', 'rows' => $source_rows, 'batches' => $batches, 'error_code' => $provider . '_time_limit' ];
			}
			$batch = call_user_func( $fetch, $cursor, Post_Views_Counter_Import::SOURCE_BATCH_SIZE );
			$batches++;

			if ( ! is_array( $batch ) || ! isset( $batch['status'] ) || $batch['status'] !== 'success' ) {
				return [
					'status' => 'error',
					'rows' => $source_rows,
					'batches' => $batches,
					'error_code' => isset( $batch['error_code'] ) ? $batch['error_code'] : 'source_batch_failed'
				];
			}

			$rows = isset( $batch['rows'] ) && is_array( $batch['rows'] ) ? $batch['rows'] : [];
			$source_rows += count( $rows );
			$consumed = call_user_func( $consume, $rows );
			if ( is_array( $consumed ) && isset( $consumed['status'] ) && $consumed['status'] === 'error' ) {
				return [ 'status' => 'error', 'rows' => $source_rows, 'batches' => $batches, 'error_code' => $consumed['error_code'] ];
			}

			if ( ! empty( $batch['done'] ) ) {
				return [
					'status' => 'success',
					'rows' => $source_rows,
					'batches' => $batches,
					'error_code' => ''
				];
			}

			$next_cursor = isset( $batch['next_cursor'] ) ? $batch['next_cursor'] : null;
			if ( ! call_user_func( $advanced, $cursor, $next_cursor ) ) {
				return [
					'status' => 'error',
					'rows' => $source_rows,
					'batches' => $batches,
					'error_code' => 'source_cursor_not_advanced'
				];
			}

			$cursor = $next_cursor;
			unset( $rows, $batch );
		}

		return [
			'status' => 'error',
			'rows' => $source_rows,
			'batches' => $batches,
			'error_code' => 'source_batch_limit_exceeded'
		];
	}

	/**
	 * Initialize safe diagnostics for one operation.
	 *
	 * @param string $provider Provider slug.
	 * @param string $phase Initial phase.
	 * @return void
	 */
	public function start_import_diagnostics( $provider, $phase ) {
		$this->import_diagnostics = [
			'provider' => sanitize_key( $provider ),
			'phase' => sanitize_key( $phase ),
			'snapshot_boundary' => null,
			'raw_rows' => 0,
			'logical_rows' => 0,
			'distinct_targets' => 0,
			'distinct_posts' => 0,
			'skipped_count' => 0,
			'handled_non_post_rows' => 0,
			'source_date_min' => '',
			'source_date_max' => '',
			'destination_rows' => [],
			'source_batches' => 0,
			'destination_chunks' => 0,
			'source_elapsed_ms' => 0,
			'mapping_elapsed_ms' => 0,
			'destination_elapsed_ms' => 0,
			'destination_tuple_count' => 0,
			'destination_query_bytes' => 0,
			'destination_affected_rows' => 0,
			'destination_affected_rows_known' => false,
			'transaction_state' => 'not_applicable',
			'peak_memory' => memory_get_peak_usage( true ),
			'failure_code' => '',
			'failure_cause' => ''
		];
	}

	/**
	 * Emit one safe debug record for an import.
	 *
	 * @return void
	 */
	public function log_import_diagnostics() {
		$this->import_diagnostics['peak_memory'] = memory_get_peak_usage( true );

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'PVC import diagnostics: ' . wp_json_encode( $this->import_diagnostics ) );
		}
	}

	/**
	 * Build a safe built-in provider failure result.
	 *
	 * The stable code is surfaced as a support reference. It never contains SQL,
	 * table prefixes, URLs or database error text.
	 *
	 * @param string $provider Provider slug.
	 * @param string $error_code Safe internal code.
	 * @return array
	 */
	public function import_failure_result( $provider, $error_code ) {
		$error_code = sanitize_key( $error_code );
		if ( $error_code === $provider . '_time_limit' ) {
			return $this->source_time_limit_result( $provider, 'import' );
		}

		if ( empty( $this->import_diagnostics['provider'] ) ) {
			$this->start_import_diagnostics( $provider, 'source' );
		}

		$this->import_diagnostics['failure_code'] = $error_code;

		if ( empty( $this->import_diagnostics['failure_cause'] ) ) {
			$this->import_diagnostics['failure_cause'] = $error_code;
		}

		$message = __( 'The import stopped after a database error. Verify destination totals and restore a database backup before retrying or correcting the import.', 'post-views-counter' );

		if ( isset( $this->import_diagnostics['transaction_state'] ) && $this->import_diagnostics['transaction_state'] === 'uncertain' ) {
			$message .= ' ' . __( 'The database transaction outcome could not be confirmed, so part of this import may have been stored.', 'post-views-counter' );
		}

		$message .= ' ' . sprintf( __( 'Support reference: %s.', 'post-views-counter' ), $error_code );

		// part of the import may have committed before it stopped, so nothing
		// cached before it may answer for the stored counts
		$this->flush_pvc_caches();

		$this->log_import_diagnostics();

		return [
			'success' => false,
			'message' => $message,
			'type' => 'error',
			'error_code' => $error_code
		];
	}

	/**
	 * Generate import/analyze message with statistics.
	 *
	 * @param array $stats Import statistics
	 * @param string $mode Mode: 'import' or 'analyze'
	 * @param string $strategy Selected import strategy.
	 * @return string
	 */
	public function generate_import_message( $stats, $mode = 'import', $strategy = '' ) {
		$message_parts = [];

		$source_label = '';

		if ( ! empty( $stats['source'] ) ) {
			$source_label = $stats['source'];
		}

		if ( $source_label !== '' ) {
			if ( $mode === 'analyze' ) {
				$message_parts[] = sprintf( __( 'Analysis of %s:', 'post-views-counter' ), $source_label );
			} else {
				$message_parts[] = sprintf( __( 'Import from %s:', 'post-views-counter' ), $source_label );
			}
		}

		// main success message
		if ( ! empty( $stats['no_post_rows_handled'] ) ) {
			if ( $mode === 'analyze' ) {
				$message_parts[] = __( 'No post view data was found. The valid source rows map to other content types.', 'post-views-counter' );
			} else {
				$message_parts[] = __( 'No post view data was imported. The valid source rows map to other content types.', 'post-views-counter' );
			}
		} elseif ( ! empty( $stats['period_data_only'] ) && isset( $stats['posts_processed'] ) ) {
			if ( $mode === 'analyze' ) {
				$message_parts[] = sprintf(
					__( 'Found period view data for %s posts, but no valid source total rows.', 'post-views-counter' ),
					number_format_i18n( $stats['posts_processed'] )
				);
			} else {
				$message_parts[] = sprintf(
					__( 'Imported period view data for %s posts; no valid source total rows were available.', 'post-views-counter' ),
					number_format_i18n( $stats['posts_processed'] )
				);
			}
		} elseif ( isset( $stats['total_views'] ) && isset( $stats['posts_processed'] ) ) {
			if ( $mode === 'analyze' ) {
				$message_parts[] = sprintf(
					__( 'Found %s total views for %s posts.', 'post-views-counter' ),
					number_format_i18n( $stats['total_views'] ),
					number_format_i18n( $stats['posts_processed'] )
				);
			} else {
				$message_parts[] = sprintf(
					__( 'Successfully imported %s total views for %s posts.', 'post-views-counter' ),
					number_format_i18n( $stats['total_views'] ),
					number_format_i18n( $stats['posts_processed'] )
				);
			}
		}

		// posts that contributed only period data
		if ( ! empty( $stats['period_only_posts'] ) ) {
			if ( $mode === 'analyze' ) {
				$message_parts[] = sprintf(
					__( 'Also found period view data for %s additional posts without source totals.', 'post-views-counter' ),
					number_format_i18n( $stats['period_only_posts'] )
				);
			} else {
				$message_parts[] = sprintf(
					__( 'Also imported period view data for %s additional posts without source totals.', 'post-views-counter' ),
					number_format_i18n( $stats['period_only_posts'] )
				);
			}
		}

		// additional info (like skipped URLs)
		if ( ! empty( $stats['additional_info'] ) ) {
			$message_parts[] = $stats['additional_info'];
		}

		if ( isset( $stats['skipped']['views'], $stats['skipped']['posts'] ) ) {
			$message_parts[] = sprintf(
				__( 'Skipped %1$s total views for %2$s posts.', 'post-views-counter' ),
				number_format_i18n( $stats['skipped']['views'] ),
				number_format_i18n( $stats['skipped']['posts'] )
			);
		}

		if ( $mode === 'import' && in_array( sanitize_key( $strategy ), [ 'skip_existing', 'keep_higher_count', 'fill_empty_only' ], true ) ) {
			$message_parts[] = __( 'Imported and skipped figures compare each post\'s lifetime total with the total stored before import; missing period rows are still filled according to the per-row strategy.', 'post-views-counter' );
		}

		return implode( ' ', $message_parts );
	}

	/**
	 * Map provider target URL to content data.
	 *
	 * @param string $target
	 * @param array $tracked_post_types
	 * @param string $provider
	 * @return array
	 */
	public function map_target_to_content( $target, $tracked_post_types, $provider ) {
		if ( $provider === 'statify' && array_key_exists( $target, $this->statify_post_cache ) ) {
			$post_id = $this->statify_post_cache[ $target ];
		} else {
			$post_id = $this->map_target_to_post_id( $target, $tracked_post_types, $provider === 'statify' );
			if ( $post_id === null ) {
				return [ 'status' => 'error', 'error_code' => 'statify_time_limit' ];
			}
			if ( $provider === 'statify' ) {
				$this->statify_post_cache[ $target ] = $post_id;
			}
		}

		$content = [
			'content_type' => 'post',
			'content_id' => $post_id
		];

		/**
		 * Filter provider content mapping so it's possible to process non-post URLs.
		 *
		 * @since 1.5.10
		 *
		 * @param array $content {
		 *     @type string $content_type Resolved content type.
		 *     @type int    $content_id   Target identifier.
		 * }
		 * @param string $target Target path recorded by the provider.
		 * @param string $provider Current import provider slug.
		 * @param array  $tracked_post_types Allowed post types for PVC.
		 * @param Post_Views_Counter_Import $importer Import handler instance.
		 */
		return apply_filters( 'pvc_import_map_target_to_content', $content, $target, $provider, $tracked_post_types, $this->importer );
	}

	/**
	 * Map Statify target URL to post ID.
	 *
	 * @param string $target
	 * @param array $tracked_post_types
	 * @param bool $check_time Whether to enforce the source time limit.
	 * @return int|null Post ID, or null when the time limit is reached.
	 */
	private function map_target_to_post_id( $target, $tracked_post_types, $check_time ) {
		// handle empty tracked post types
		if ( empty( $tracked_post_types ) ) {
			return 0;
		}

		// handle homepage
		if ( $target === '/' ) {
			if ( $check_time && $this->source_time_limit_reached() ) {
				return null;
			}
			$post_id = get_option( 'page_on_front' );
			if ( $post_id && $check_time && $this->source_time_limit_reached() ) {
				return null;
			}
			if ( $post_id && in_array( get_post_type( $post_id ), $tracked_post_types, true ) ) {
				return (int) $post_id;
			}
		}

		// build full URL from relative target path
		if ( $check_time && $this->source_time_limit_reached() ) {
			return null;
		}
		$url = home_url( $target );
		if ( $check_time && $this->source_time_limit_reached() ) {
			return null;
		}
		$post_id = url_to_postid( $url );

		// verify post exists and is a tracked type
		if ( $post_id ) {
			if ( $check_time && $this->source_time_limit_reached() ) {
				return null;
			}
			$post_type = get_post_type( $post_id );
			if ( $post_type && in_array( $post_type, $tracked_post_types, true ) ) {
				return (int) $post_id;
			}
		}

		return 0;
	}

	/**
	 * Flush caches specific to Post Views Counter.
	 *
	 * @return void
	 */
	public function flush_pvc_caches() {
		if ( ! Post_Views_Counter_Views_Cache::invalidate() )
			error_log( 'Post Views Counter: Views read caches could not be retired after an import.' );

		// Imported Views change what the Visits-keyed reads pair with them,
		// such as the Views-per-visit numerator, so the Visits generation that
		// keys those caches advances too, with any persistent cache.
		if ( class_exists( 'Post_Views_Counter_Visits_Query' ) ) {
			Post_Views_Counter_Visits_Query::invalidate_read_cache( false );
		}
	}

	/**
	 * Retrieve the human readable label for a provider.
	 *
	 * @param string $slug
	 * @return string
	 */
	public function get_provider_label( $slug ) {
		if ( isset( $this->import_provider_labels[ $slug ] ) ) {
			return $this->import_provider_labels[ $slug ];
		}

		return ucwords( str_replace( '_', ' ', $slug ) );
	}

	/**
	 * Build period keys for a timestamp.
	 *
	 * @param int $timestamp
	 * @param bool $use_gmt
	 * @return array
	 */
	public function get_period_keys_from_timestamp( $timestamp, $use_gmt ) {
		$date = $use_gmt ? gmdate( 'W-d-m-Y-o', $timestamp ) : date( 'W-d-m-Y-o', $timestamp );
		$parts = explode( '-', $date );

		return [
			'day' => $parts[3] . $parts[2] . $parts[1],
			'week' => $parts[4] . $parts[0],
			'month' => $parts[3] . $parts[2],
			'year' => $parts[3]
		];
	}
}
