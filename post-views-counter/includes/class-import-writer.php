<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

require_once __DIR__ . '/class-protected-db-operation.php';

class Post_Views_Counter_Import_Writer {
	private $importer;
	private $runtime;

	public function __construct( $importer, $runtime ) {
		$this->importer = $importer;
		$this->runtime = $runtime;
	}

	/** Finish an import after the provider has recorded its source diagnostics. */
	public function complete_source_import( $totals, $tuples, $period_counts, $strategy, $source ) {
		$existing_totals = $this->snapshot_existing_total_counts( $totals, $strategy, true );
		if ( $existing_totals === false ) {
			$this->runtime->import_diagnostics['transaction_state'] = 'not_started';
			return $this->runtime->import_failure_result( $source, 'destination_snapshot_failed' );
		}
		$destination_start = microtime( true );
		$write = $this->execute_provider_insert_query( $tuples, $strategy, $source );
		$this->runtime->import_diagnostics['destination_elapsed_ms'] = round( ( microtime( true ) - $destination_start ) * 1000, 3 );
		$this->runtime->import_diagnostics['destination_chunks'] = $write['chunks'];
		if ( $write['status'] === 'error' ) {
			return $this->runtime->import_failure_result( $source, $write['error_code'] );
		}
		do_action( 'pvc_import_after_provider', [ 'strategy' => $strategy, 'source' => $source, 'use_gmt' => false ] );
		$this->runtime->flush_pvc_caches();
		$message_stats = [ 'total_views' => array_sum( $totals ), 'posts_processed' => count( $totals ), 'periods' => $period_counts, 'source' => $this->runtime->get_provider_label( $source ) ];
		$this->apply_skip_statistics( $message_stats, $totals, $strategy, $existing_totals );
		$message_stats = apply_filters( 'pvc_import_message_stats', $message_stats, [ 'mode' => 'import', 'source' => $source ] );
		$this->runtime->import_diagnostics['destination_rows'] = array_merge( $period_counts, [ 'total' => count( $totals ) ] );
		$this->runtime->import_diagnostics['phase'] = 'complete';
		$this->runtime->log_import_diagnostics();
		return [ 'success' => true, 'message' => $this->runtime->generate_import_message( $message_stats, 'import', $strategy ) ];
	}

	/** Prepare the recoverable result before the first destination mutation. */
	public function stepped_statistics( $stats, $strategy, $source, $additional_info = '' ) {
		[ $totals, , $periods ] = $this->runtime->build_source_tuples( $stats, 'analyze' );
		$existing = $this->snapshot_existing_total_counts( $totals, $strategy, true );
		if ( $existing === false )
			return false;
		$result = [ 'total_views' => array_sum( $totals ), 'posts_processed' => count( $totals ), 'periods' => $periods, 'source' => $this->runtime->get_provider_label( $source ) ];
		// Set before the skip statistics, in the single request's key order.
		if ( $additional_info !== '' )
			$result['additional_info'] = $additional_info;
		$this->apply_skip_statistics( $result, $totals, $strategy, $existing );
		return $result;
	}

	/** Meta notices sum rows but compare each post's highest source row. */
	public function stepped_meta_statistics( $totals, $compare, $state ) {
		$existing = $this->snapshot_existing_total_counts( $totals, $state['strategy'], true );
		if ( $existing === false )
			return false;
		$result = [ 'total_views' => array_sum( $totals ), 'posts_processed' => count( $totals ), 'periods' => [], 'source' => $this->runtime->get_provider_label( $state['provider'] ) ];
		if ( $state['provider'] === 'custom_meta_key' ) {
			$key = isset( $state['inputs']['meta_key'] ) ? sanitize_key( $state['inputs']['meta_key'] ) : 'views';
			$result['additional_info'] = sprintf( __( 'Meta key "%s".', 'post-views-counter' ), esc_html( $key ) );
		}
		$this->apply_skip_statistics( $result, $totals, $state['strategy'], $existing, $compare );
		return $result;
	}

	/** The lock's original writer owns this transaction; the marker is its first mutation. */
	public function write_stepped( $lock, $state, $stats, $result, $destination, $time_reserve ) {
		global $wpdb;
		if ( ! $lock->same_site() || ! $lock->owns_lock() || $wpdb->prefix . 'post_views' !== $destination )
			return [ 'code' => 'lock_lost' ];
		$clause = $this->get_strategy_on_duplicate_clause( $state['strategy'], $state['provider'] );
		if ( ! $lock->same_site() || ! $lock->owns_lock() || $wpdb->prefix . 'post_views' !== $destination )
			return [ 'code' => 'lock_lost' ];
		foreach ( [ $lock->options_table(), $destination ] as $table ) {
			$sql = $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) );
			if ( $wpdb->query( $sql ) !== 1 )
				return [ 'code' => 'route_changed' ];
			$row = isset( $wpdb->last_result[0] ) ? $wpdb->last_result[0] : null;
			if ( ! is_object( $row ) || ! isset( $row->Name, $row->Engine ) || $row->Name !== $table || strtolower( $row->Engine ) !== 'innodb' )
				return [ 'code' => 'route_changed' ];
		}
		if ( has_filter( 'pvc_import_provider_query' ) !== false || ( $state['provider'] === 'statify' && Post_Views_Counter_Import::statify_has_mapping_callbacks() ) )
			return [ 'code' => 'route_changed' ];
		if ( Post_Views_Counter_Import_Runtime::stepped_time_limit_reached( $time_reserve ) )
			return [ 'code' => $state['provider'] . '_time_limit' ];
		return $this->write_stepped_transaction( $lock, $state, $stats, $result, $destination, $clause, $time_reserve );
	}

	private function write_stepped_transaction( $lock, $state, $stats, $result, $destination, $clause, $time_reserve ) {
		global $wpdb;
		if ( ! $lock->same_site() || ! $lock->owns_lock() || $wpdb->prefix . 'post_views' !== $destination )
			return [ 'code' => 'lock_lost' ];
		if ( $wpdb->query( 'START TRANSACTION' ) === false )
			return [ 'code' => 'transaction_start_failed' ];
		$open = true;
		try {
			if ( ! $lock->same_site() || ! $lock->owns_lock() || $wpdb->prefix . 'post_views' !== $destination )
				return [ 'code' => 'lock_lost' ];
			if ( Post_Views_Counter_Import_Runtime::stepped_time_limit_reached( $time_reserve ) )
				return [ 'code' => $state['provider'] . '_time_limit' ];
			$table = $lock->options_table();
			$name = 'pvc_import_done_' . $state['import_id'];
			$insert = $this->runtime->private_provider_query( 'query', $wpdb->prepare( "INSERT INTO `{$table}` (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, maybe_serialize( $result ) ) );
			if ( $insert !== 1 ) {
				// Check existence on the same writer; another SQL error is not a duplicate.
				if ( ! $lock->same_site() || ! $lock->owns_lock() )
					return [ 'code' => 'lock_lost' ];
				$found = $wpdb->query( $wpdb->prepare( "SELECT option_name FROM `{$table}` WHERE option_name = %s", $name ) );
				return [ 'code' => $found === 1 ? 'already_written' : 'sql_failure' ];
			}
			$chunk = [];
			$flush = function () use ( &$chunk, $wpdb, $lock, $destination, $clause ) {
				if ( ! $chunk )
					return true;
				if ( ! $lock->same_site() || ! $lock->owns_lock() || $wpdb->prefix . 'post_views' !== $destination )
					return false;
				$sql = "INSERT INTO `{$destination}` (id, type, period, count) VALUES " . implode( ',', $chunk ) . " ON DUPLICATE KEY UPDATE {$clause}";
				$chunk = [];
				return $this->runtime->private_provider_query( 'query', $sql ) !== false;
			};
			if ( in_array( $state['provider'], [ 'custom_meta_key', 'wp_postviews' ], true ) ) {
				foreach ( $stats as $row ) {
					$chunk[] = $wpdb->prepare( "(%d, 4, 'total', %d)", $row['id'], $row['count'] );
					if ( count( $chunk ) === Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE && ! $flush() )
						return [ 'code' => 'destination_chunk_failed' ];
				}
			} else foreach ( $stats as $id => $periods ) {
				if ( $state['provider'] !== 'page_views_count' || $periods['total'] !== null ) {
					$chunk[] = $wpdb->prepare( "(%d, 4, 'total', %d)", $id, $periods['total'] );
					if ( count( $chunk ) === Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE && ! $flush() )
						return [ 'code' => 'destination_chunk_failed' ];
				}
				foreach ( [ 'daily' => 0, 'weekly' => 1, 'monthly' => 2, 'yearly' => 3 ] as $key => $type ) {
					foreach ( $periods[ $key ] as $period => $count ) {
						$chunk[] = $wpdb->prepare( '(%d, %d, %s, %d)', $id, $type, (string) $period, $count );
						if ( count( $chunk ) === Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE && ! $flush() )
							return [ 'code' => 'destination_chunk_failed' ];
					}
				}
			}
			if ( ! $flush() )
				return [ 'code' => 'destination_chunk_failed' ];
			if ( ! $lock->same_site() || ! $lock->owns_lock() || $wpdb->prefix . 'post_views' !== $destination )
				return [ 'code' => 'lock_lost' ];
			if ( $wpdb->query( 'COMMIT' ) === false )
				return [ 'code' => 'transaction_commit_uncertain' ];
			$open = false;
			return [ 'code' => 'ok' ];
		} finally {
			if ( $open ) {
				try {
					if ( $lock->same_connection() )
						$wpdb->query( 'ROLLBACK' );
				} catch ( Throwable $error ) {
					// Do not address a replacement writer or mask the original result.
				}
			}
		}
	}

	/** Return the established no-write time-limit notice. */
	public function stepped_time_limit_result( $source ) {
		return $this->runtime->source_time_limit_result( $source, 'import' );
	}

	/** Construct notices in the same order as the synchronous provider. */
	public function stepped_notice( $lock, $state, $stats, $recovered = false ) {
		if ( ! $recovered && ! in_array( $state['provider'], [ 'custom_meta_key', 'wp_postviews' ], true ) ) {
			do_action( 'pvc_import_after_provider', [ 'strategy' => $state['strategy'], 'source' => $state['provider'], 'use_gmt' => $state['provider'] === 'statify' && $state['settings']['count_time'] === 'gmt' ] );
			if ( ! $lock->same_site() || ! $lock->owns_lock() )
				return [ 'code' => 'lock_lost' ];
			$stats = apply_filters( 'pvc_import_message_stats', $stats, [ 'mode' => 'import', 'source' => $state['provider'] ] );
			if ( ! $lock->same_site() || ! $lock->owns_lock() )
				return [ 'code' => 'lock_lost' ];
		}
		$message = $this->runtime->generate_import_message( $stats, 'import', $state['strategy'] );
		if ( $recovered )
			$message .= ' ' . __( 'The import was stored, but its response was lost.', 'post-views-counter' );
		return [ 'code' => 'ok', 'result' => [ 'success' => true, 'message' => $message ] ];
	}

	/**
	 * Get SQL clause for the provided strategy.
	 *
	 * @param string $strategy
	 * @param string $provider
	 * @return string
	 */
	private function get_strategy_on_duplicate_clause( $strategy, $provider ) {
		$strategy_key = sanitize_key( $strategy );

		$clauses = [
			'override' => 'count = VALUES(count)',
			'merge' => 'count = count + VALUES(count)'
		];

		$clause = isset( $clauses[ $strategy_key ] ) ? $clauses[ $strategy_key ] : $clauses['merge'];

		/**
		 * Filter the SQL ON DUPLICATE KEY UPDATE clause used during import.
		 *
		 * @since 1.5.10
		 *
		 * @param string $clause SQL clause for the duplicate key handler.
		 * @param array  $context {
		 *     @type string $strategy Selected strategy key.
		 *     @type string $provider Provider slug.
		 * }
		 * @param Post_Views_Counter_Import $importer Import handler instance.
		 */
		return apply_filters( 'pvc_import_strategy_clause', $clause, [
			'strategy' => $strategy_key,
			'provider' => $provider
		], $this->importer );
	}

	/**
	 * Execute a provider insert query.
	 *
	 * @param array $sql_parts Prepared SQL value tuples.
	 * @param string $strategy Selected strategy.
	 * @param string $provider Provider slug.
	 * @return array Structured result with status, affected_rows, chunks and error_code.
	 */
	public function execute_provider_insert_query( $sql_parts, $strategy, $provider ) {
		global $wpdb;

		$timed = in_array( $provider, [ 'custom_meta_key', 'wp_postviews', 'statify', 'page_views_count', 'visitor_traffic', 'wp_stats_manager', 'koko_analytics' ], true );
		if ( $timed && $this->runtime->source_time_limit_reached() ) {
			return $this->destination_error_result( $provider . '_time_limit', 0, 'not_started', $provider . '_time_limit' );
		}
		if ( empty( $sql_parts ) ) {
			return $this->destination_success_result( 0, 0, 'not_applicable' );
		}

		$private = in_array( $provider, [ 'koko_analytics', 'visitor_traffic', 'wp_stats_manager' ], true );
		$query_db = function ( $sql ) use ( $wpdb, $private ) {
			return $private ? $this->runtime->private_provider_query( 'query', $sql ) : $wpdb->query( $sql );
		};
		$on_duplicate = $this->get_strategy_on_duplicate_clause( $strategy, $provider );
		$table = $wpdb->prefix . 'post_views';
		$query_prefix = "INSERT INTO {$table} (id, type, period, count) VALUES ";
		$query_suffix = " ON DUPLICATE KEY UPDATE {$on_duplicate}";
		$has_query_filter = has_filter( 'pvc_import_provider_query' ) !== false;

		// derive the equivalent legacy query size without joining every tuple
		$query_bytes = strlen( $query_prefix ) + strlen( $query_suffix ) + count( $sql_parts ) - 1;
		foreach ( $sql_parts as $tuple ) {
			$query_bytes += strlen( $tuple );
		}

		$this->runtime->import_diagnostics['destination_tuple_count'] = count( $sql_parts );
		$this->runtime->import_diagnostics['destination_query_bytes'] = $query_bytes;

		if ( $has_query_filter ) {
			if ( $timed && $this->runtime->source_time_limit_reached() ) {
				return $this->destination_error_result( $provider . '_time_limit', 0, 'not_started', $provider . '_time_limit' );
			}
			$query = $query_prefix . implode( ',', $sql_parts ) . $query_suffix;

			/**
			 * Filter the SQL query used when inserting provider data.
			 *
			 * Returning false skips the default query. The legacy full query and
			 * complete context are passed exactly once when callbacks are attached.
			 *
			 * @since 1.5.10
			 *
			 * @param string|false $query SQL query string or false to skip execution.
			 * @param array        $context Provider, strategy, tuples and clause.
			 * @param Post_Views_Counter_Import $importer Import handler instance.
			 */
			$query = apply_filters( 'pvc_import_provider_query', $query, [
				'strategy' => sanitize_key( $strategy ),
				'provider' => $provider,
				'sql_parts' => $sql_parts,
				'on_duplicate' => $on_duplicate
			], $this->importer );

			if ( $query === false ) {
				return [
					'status' => 'handled',
					'affected_rows' => 0,
					'affected_rows_known' => true,
					'chunks' => 0,
					'transaction_state' => 'not_applicable',
					'error_code' => ''
				];
			}

			if ( $timed && $this->runtime->source_time_limit_reached() ) {
				return $this->destination_error_result( $provider . '_time_limit', 0, 'not_started', $provider . '_time_limit' );
			}
			if ( ! is_string( $query ) || $query_db( $query ) === false ) {
				return $this->destination_error_result( 'destination_write_failed', 1, 'not_applicable', 'destination_write_failed' );
			}

			return $this->destination_success_result( (int) $wpdb->rows_affected, 1, 'not_applicable' );
		}

		$engine = $this->get_destination_engine( $table, $private );
		if ( $engine === '' ) {
			return $this->destination_error_result( 'destination_engine_probe_failed', 0, 'not_started', 'destination_engine_probe_failed' );
		}
		if ( $engine !== 'innodb' ) {
			$query = $query_prefix . implode( ',', $sql_parts ) . $query_suffix;
			if ( $timed && $this->runtime->source_time_limit_reached() ) {
				return $this->destination_error_result( $provider . '_time_limit', 0, 'not_started', $provider . '_time_limit' );
			}
			$result = $query_db( $query );
			if ( $result === false ) {
				return $this->destination_error_result( 'destination_write_failed', 1, 'not_applicable', 'destination_write_failed' );
			}

			return $this->destination_success_result( (int) $result, 1, 'not_applicable' );
		}

		$guard = new Post_Views_Counter_Protected_DB_Operation( $wpdb );
		return $guard->run( function ( $guard ) use ( $query_db, $sql_parts, $query_prefix, $query_suffix, $provider, $timed ) {
			if ( ! $guard->same_connection() ) {
				return $this->destination_error_result( 'transaction_connection_changed', 0, 'uncertain', 'transaction_connection_changed' );
			}
			$owns_transaction = false;
			$rollback = false;
			$timed_out = false;
			$affected_rows = 0;
			$chunks = 0;
			try {
				if ( $query_db( 'START TRANSACTION' ) === false ) {
					if ( ! $guard->same_connection() ) {
						return $this->destination_error_result( 'transaction_connection_changed', 0, 'uncertain', 'transaction_connection_changed' );
					}
					return $this->destination_error_result( 'transaction_start_failed', 0, 'not_started', 'transaction_start_failed' );
				}
				// Bind cleanup only after START is acknowledged on the anchored writer.
				if ( ! $guard->same_connection() ) {
					return $this->destination_error_result( 'transaction_connection_changed', 0, 'uncertain', 'transaction_connection_changed' );
				}
				$owns_transaction = true;

				foreach ( array_chunk( $sql_parts, Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE ) as $chunk ) {
					if ( ! $guard->same_connection() ) {
						return $this->destination_error_result( 'transaction_connection_changed', $chunks, 'uncertain', 'transaction_connection_changed' );
					}
					$chunk_query = $query_prefix . implode( ',', $chunk ) . $query_suffix;
					if ( $chunks === 0 && $timed && $this->runtime->source_time_limit_reached() ) {
						$timed_out = true;
						$result = false;
						break;
					}
					$result = $query_db( $chunk_query );
					if ( $result === false ) {
						if ( ! $guard->same_connection() ) {
							return $this->destination_error_result( 'transaction_connection_changed', $chunks, 'uncertain', 'transaction_connection_changed' );
						}
						break;
					}
					$affected_rows += (int) $result;
					$chunks++;
				}

				if ( $result !== false ) {
					if ( ! $guard->same_connection() ) {
						return $this->destination_error_result( 'transaction_connection_changed', $chunks, 'uncertain', 'transaction_connection_changed' );
					}
					$commit = $query_db( 'COMMIT' );
					if ( $commit === false ) {
						if ( ! $guard->same_connection() ) {
							return $this->destination_error_result( 'transaction_connection_changed', $chunks, 'uncertain', 'transaction_connection_changed' );
						}
						return $this->destination_error_result( 'transaction_commit_state_uncertain', $chunks, 'uncertain', 'transaction_commit_failed' );
					}
					$owns_transaction = false;
					if ( ! $guard->same_connection() ) {
						return $this->destination_error_result( 'transaction_connection_changed', $chunks, 'uncertain', 'transaction_connection_changed' );
					}
					return $this->destination_success_result( $affected_rows, $chunks, 'committed' );
				}
			} finally {
				if ( $owns_transaction ) {
					try {
						// Only a fresh writer-bound identity can authorize cleanup; COMMIT may already have succeeded.
						if ( $guard->same_connection() )
							$rollback = $query_db( 'ROLLBACK' );
					} catch ( Throwable $error ) {
						$rollback = false;
					}
				}
			}

			if ( ! $guard->same_connection() ) {
				return $this->destination_error_result( 'transaction_connection_changed', $chunks, 'uncertain', 'transaction_connection_changed' );
			}
			if ( $rollback === false ) {
				return $this->destination_error_result( 'transaction_rollback_failed', $chunks, 'uncertain', $timed_out ? $provider . '_time_limit' : 'destination_chunk_failed' );
			}
			if ( $timed_out ) {
				return $this->destination_error_result( $provider . '_time_limit', 0, 'rolled_back', $provider . '_time_limit' );
			}
			return $this->destination_error_result( 'destination_chunk_failed', $chunks, 'rolled_back', 'destination_chunk_failed' );
		} );
	}

	/**
	 * Build a destination success result with a known transaction outcome.
	 *
	 * @param int    $affected_rows Destination affected rows.
	 * @param int    $chunks Executed chunk count.
	 * @param string $transaction_state Resolved transaction state.
	 * @return array
	 */
	private function destination_success_result( $affected_rows, $chunks, $transaction_state ) {
		$this->runtime->import_diagnostics['destination_affected_rows'] = (int) $affected_rows;
		$this->runtime->import_diagnostics['destination_affected_rows_known'] = true;
		$this->runtime->import_diagnostics['transaction_state'] = $transaction_state;

		return [
			'status' => 'success',
			'affected_rows' => (int) $affected_rows,
			'affected_rows_known' => true,
			'chunks' => (int) $chunks,
			'transaction_state' => $transaction_state,
			'error_code' => ''
		];
	}

	/**
	 * Build a stable destination failure result.
	 *
	 * Affected rows are never presented as authoritative once the transaction
	 * outcome is uncertain, and the original cause is preserved without any
	 * database text.
	 *
	 * @param string $error_code Safe internal error code.
	 * @param int    $chunks Successful chunk count.
	 * @param string $transaction_state not_started|rolled_back|uncertain|not_applicable.
	 * @param string $failure_cause Safe original cause code.
	 * @return array
	 */
	private function destination_error_result( $error_code, $chunks, $transaction_state, $failure_cause ) {
		$known = $transaction_state !== 'uncertain';

		$this->runtime->import_diagnostics['failure_code'] = $error_code;
		$this->runtime->import_diagnostics['failure_cause'] = $failure_cause;
		$this->runtime->import_diagnostics['phase'] = 'destination';
		$this->runtime->import_diagnostics['transaction_state'] = $transaction_state;
		$this->runtime->import_diagnostics['destination_affected_rows'] = 0;
		$this->runtime->import_diagnostics['destination_affected_rows_known'] = $known;

		return [
			'status' => 'error',
			'affected_rows' => 0,
			'affected_rows_known' => $known,
			'chunks' => (int) $chunks,
			'transaction_state' => $transaction_state,
			'error_code' => $error_code
		];
	}

	/**
	 * Detect the actual destination engine conservatively.
	 *
	 * @param string $table Destination table.
	 * @return string Lowercase engine name or an empty string.
	 */
	private function get_destination_engine( $table, $private = false ) {
		global $wpdb;

		$wpdb->last_error = '';
		$sql = $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) );
		$result = $private ? $this->runtime->private_provider_query( 'query', $sql ) : $wpdb->query( $sql );
		if ( $result === false || $result === 0 || $wpdb->last_error !== '' ) {
			return '';
		}
		$status = isset( $wpdb->last_result[0] ) ? $wpdb->last_result[0] : null;
		if ( ! is_object( $status ) || empty( $status->Engine ) ) {
			return '';
		}

		return strtolower( (string) $status->Engine );
	}

	/**
	 * Snapshot the destination totals an advanced strategy will compare against.
	 *
	 * Must be called before the destination write so eligibility is never
	 * derived from already-modified state.
	 *
	 * @param array  $totals_map Array of post_id => source total.
	 * @param string $strategy Selected strategy.
	 * @return array|false|null Pre-write totals, false on failure, or null when none are needed.
	 */
	public function snapshot_existing_total_counts( $totals_map, $strategy, $private = false ) {
		if ( empty( $totals_map ) || ! $this->is_advanced_strategy( $strategy ) ) {
			return null;
		}

		return $this->get_existing_total_counts( array_keys( $totals_map ), $private );
	}

	/**
	 * Check whether a strategy compares against stored destination counts.
	 *
	 * @param string $strategy Selected strategy.
	 * @return bool
	 */
	private function is_advanced_strategy( $strategy ) {
		return in_array( sanitize_key( $strategy ), [ 'skip_existing', 'keep_higher_count', 'fill_empty_only' ], true );
	}

	/**
	 * Adjust import statistics to include skipped totals information.
	 *
	 * @param array      $stats Message statistics.
	 * @param array      $totals_map Array of post_id => accepted source total.
	 * @param string     $strategy Selected strategy.
	 * @param array|null $existing Pre-write destination totals.
	 * @param array|null $compare_map Optional per-post comparison values.
	 * @return void
	 */
	public function apply_skip_statistics( &$stats, $totals_map, $strategy, $existing, $compare_map = null ) {
		if ( empty( $stats ) || empty( $totals_map ) || ! is_array( $existing ) ) {
			return;
		}

		$skip_stats = $this->calculate_total_skip_stats( $totals_map, $strategy, $existing, $compare_map );

		if ( empty( $skip_stats ) ) {
			return;
		}

		$stats['skipped'] = $skip_stats;

		if ( isset( $stats['total_views'] ) ) {
			$stats['total_views'] = max( 0, (int) $stats['total_views'] - $skip_stats['views'] );
		}

		if ( isset( $stats['posts_processed'] ) ) {
			$stats['posts_processed'] = max( 0, (int) $stats['posts_processed'] - $skip_stats['posts'] );
		}
	}

	/**
	 * Calculate how many source totals the given strategy leaves unapplied.
	 *
	 * Statistics describe accepted versus skipped source totals measured against
	 * the pre-write destination snapshot. They are not exact destination deltas:
	 * ordered duplicate source tuples are summed for view accounting while the
	 * comparison value follows the strategy's documented clause.
	 *
	 * @param array      $totals_map Array of post_id => accepted source total.
	 * @param string     $strategy Selected strategy.
	 * @param array      $existing Pre-write destination totals.
	 * @param array|null $compare_map Optional per-post comparison values.
	 * @return array
	 */
	private function calculate_total_skip_stats( $totals_map, $strategy, $existing, $compare_map = null ) {
		$strategy = sanitize_key( $strategy );

		if ( empty( $totals_map ) || ! $this->is_advanced_strategy( $strategy ) ) {
			return [];
		}

		$skipped_views = 0;
		$skipped_posts = 0;

		foreach ( $totals_map as $post_id => $value ) {
			$current = isset( $existing[ $post_id ] ) ? (int) $existing[ $post_id ] : null;

			// keep_higher_count resolves per tuple, so the highest source tuple
			// is the value the destination can reach for this post
			$candidate = is_array( $compare_map ) && isset( $compare_map[ $post_id ] ) ? (int) $compare_map[ $post_id ] : (int) $value;
			$skip = false;

			if ( $strategy === 'skip_existing' && $current !== null ) {
				$skip = true;
			} elseif ( $strategy === 'keep_higher_count' && $current !== null && $current >= $candidate ) {
				$skip = true;
			} elseif ( $strategy === 'fill_empty_only' && $current !== null && $current > 0 ) {
				$skip = true;
			}

			if ( $skip ) {
				$skipped_views += (int) $value;
				$skipped_posts++;
			}
		}

		if ( $skipped_posts === 0 ) {
			return [];
		}

		return [
			'views' => $skipped_views,
			'posts' => $skipped_posts
		];
	}

	/**
	 * Get existing total counts for selected posts.
	 *
	 * @param array $post_ids
	 * @return array|false
	 */
	private function get_existing_total_counts( $post_ids, $private = false ) {
		global $wpdb;

		$post_ids = array_filter( array_map( 'intval', (array) $post_ids ) );
		$post_ids = array_values( array_unique( $post_ids ) );

		if ( empty( $post_ids ) ) {
			return [];
		}

		$existing = [];
		$visits = isset( Post_Views_Counter()->visits ) ? Post_Views_Counter()->visits : null;
		$previous = $private ? $wpdb->suppress_errors( true ) : null;
		try {
			$has_content = $visits && method_exists( $visits, 'run_passive' )
				? $visits->run_passive( function () { return pvc_post_views_has_content_column(); } )
				: pvc_post_views_has_content_column();
		} finally {
			if ( $private )
				$wpdb->suppress_errors( $previous );
		}
		$content_sql = $has_content ? ' AND content = 0' : '';

		foreach ( array_chunk( $post_ids, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$sql = $wpdb->prepare(
				"SELECT id, count FROM {$wpdb->prefix}post_views WHERE type = 4 AND period = 'total' AND id IN ({$placeholders}){$content_sql}",
				$chunk
			);
			$wpdb->last_error = '';
			$result = $private ? $this->runtime->private_provider_query( 'query', $sql ) : $wpdb->query( $sql );
			if ( $result === false || $wpdb->last_error !== '' ) {
				return false;
			}
			if ( $result === 0 ) {
				continue;
			}
			if ( ! is_array( $wpdb->last_result ) ) {
				return false;
			}

			foreach ( $wpdb->last_result as $row ) {
				$existing[ (int) $row->id ] = (int) $row->count;
			}
		}

		return $existing;
	}
}
