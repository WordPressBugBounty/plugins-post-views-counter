<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

/** Persist bounded import steps on the admitted site writer. */
class Post_Views_Counter_Import_Steps {
	const STATE = 'pvc_import_state';
	const MAX_ENTRY_BYTES = 524288;
	private $importer;

	public function __construct( $importer ) {
		$this->importer = $importer;
	}

	/** Read only through the site writer, never through the options cache. */
	private function read_state( $db, $lock ) {
		if ( ! $lock->same_site() )
			return [ 'code' => 'site_changed' ];
		$table = $lock->options_table();
		$sql = $db->prepare( "SELECT option_value FROM `{$table}` WHERE option_name = %s", self::STATE );
		if ( $db->query( $sql ) === false )
			return [ 'code' => 'sql_failure' ];
		if ( ! $lock->same_site() )
			return [ 'code' => 'site_changed' ];
		if ( ! $db->num_rows )
			return [ 'code' => 'ok', 'state' => null ];
		$state = maybe_unserialize( $db->get_var() );
		if ( ! $lock->same_site() )
			return [ 'code' => 'site_changed' ];
		return is_array( $state ) ? [ 'code' => 'ok', 'state' => $state ] : [ 'code' => 'invalid_state' ];
	}

	private function clear_cache( $names, $lock ) {
		global $_wp_switched_stack;
		$switched = false;
		$stack = is_array( $_wp_switched_stack ) ? $_wp_switched_stack : [];
		$opened_stack = array_merge( $stack, [ get_current_blog_id() ] );
		if ( ! $lock->same_site() ) {
			switch_to_blog( $lock->blog_id() );
			$switched = true;
		}
		try {
			foreach ( array_merge( $names, [ 'notoptions', 'alloptions' ] ) as $name ) {
				if ( ! $lock->same_site() || ( $switched && $_wp_switched_stack !== $opened_stack ) )
					return false;
				wp_cache_delete( $name, 'options' );
			}
			return $lock->same_site() && ( ! $switched || $_wp_switched_stack === $opened_stack );
		} finally {
			// Do not unwind a switch made by a callback or the caller.
			if ( $switched && get_current_blog_id() === $lock->blog_id() && $_wp_switched_stack === $opened_stack )
				restore_current_blog();
		}
	}

	/** Retry retirement recorded by a published replacement. */
	private function retire_previous_entries( $db, $lock, $state ) {
		if ( ! empty( $state['retire_orphan_markers'] ) ) {
			$table = $lock->options_table();
			if ( ! $lock->same_site() || ! $lock->owns_lock() )
				return [ 'code' => 'lock_lost' ];
			$sql = $db->prepare( "SELECT option_name FROM `{$table}` WHERE option_name LIKE %s", $db->esc_like( 'pvc_import_done_' ) . '%' );
			if ( $db->query( $sql ) === false )
				return [ 'code' => 'sql_failure' ];
			$names = $db->get_col();
			foreach ( $names as $name ) {
				if ( ! preg_match( '/^pvc_import_done_[0-9a-f]{32}$/D', $name ) || $name === 'pvc_import_done_' . $state['import_id'] )
					continue;
				if ( ! $lock->same_site() || ! $lock->owns_lock() )
					return [ 'code' => 'lock_lost' ];
				if ( $db->query( $db->prepare( "DELETE FROM `{$table}` WHERE option_name = %s", $name ) ) === false )
					return [ 'code' => 'sql_failure' ];
				if ( ! $this->clear_cache( [ $name ], $lock ) )
					return [ 'code' => 'cache_cleanup_failed' ];
			}
			unset( $state['retire_orphan_markers'] );
			if ( ! $lock->same_site() || ! $lock->owns_lock() )
				return [ 'code' => 'lock_lost' ];
			$updated = $db->query( $db->prepare( "UPDATE `{$table}` SET option_value = %s WHERE option_name = %s", maybe_serialize( $state ), self::STATE ) );
			if ( $updated !== 1 )
				return [ 'code' => $updated === false ? 'sql_failure' : 'stale' ];
			if ( ! $this->clear_cache( [ self::STATE ], $lock ) )
				return [ 'code' => 'cache_cleanup_failed' ];
		}
		if ( ! isset( $state['retired_entries'] ) )
			return [ 'code' => 'ok', 'state' => $state ];
		$retired = $state['retired_entries'];
		if ( ! is_array( $retired ) || ! isset( $retired['import_id'], $retired['step_count'] ) || ! is_string( $retired['import_id'] ) || ! preg_match( '/^[0-9a-f]{32}$/D', $retired['import_id'] ) || ! is_int( $retired['step_count'] ) || $retired['step_count'] < 0 )
			return [ 'code' => 'invalid_state' ];
		$table = $lock->options_table();
		$touched = [];
		$code = 'ok';
		for ( $i = 0; $i < $retired['step_count']; $i += Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE ) {
			if ( ! $lock->owns_lock() ) {
				$code = 'lock_lost';
				break;
			}
			if ( ! $lock->same_site() ) {
				$code = 'site_changed';
				break;
			}
			$chunk = [];
			for ( $j = $i; $j < min( $retired['step_count'], $i + Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE ); $j++ )
				$chunk[] = 'pvc_import_entry_' . $retired['import_id'] . '_' . $j;
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
			if ( $db->query( $db->prepare( "DELETE FROM `{$table}` WHERE option_name IN ({$placeholders})", $chunk ) ) === false ) {
				$code = 'sql_failure';
				break;
			}
			$touched = array_merge( $touched, $chunk );
		}
		if ( $code === 'ok' ) {
			$name = 'pvc_import_done_' . $retired['import_id'];
			if ( ! $lock->owns_lock() )
				$code = 'lock_lost';
			elseif ( ! $lock->same_site() )
				$code = 'site_changed';
			elseif ( $db->query( $db->prepare( "DELETE FROM `{$table}` WHERE option_name = %s", $name ) ) === false )
				$code = 'sql_failure';
			else
				$touched[] = $name;
		}
		if ( $code === 'ok' ) {
			unset( $state['retired_entries'] );
			$serialized = maybe_serialize( $state );
			if ( ! $lock->owns_lock() )
				$code = 'lock_lost';
			elseif ( ! $lock->same_site() )
				$code = 'site_changed';
			else {
				$written = $db->query( $db->prepare( "UPDATE `{$table}` SET option_value = %s WHERE option_name = %s", $serialized, self::STATE ) );
				$code = $written === false ? 'sql_failure' : ( $written === 0 ? 'stale' : 'ok' );
				if ( $written > 0 )
					$touched[] = self::STATE;
			}
		}
		if ( $touched && ! $this->clear_cache( $touched, $lock ) )
			return [ 'code' => 'cache_cleanup_failed' ];
		return $code === 'ok' ? [ 'code' => 'ok', 'state' => $state ] : [ 'code' => $code ];
	}

	/** The options table must support atomic entry/state commits. */
	private function transactional_options( $db, $table ) {
		$sql = $db->prepare( 'SHOW TABLE STATUS LIKE %s', $db->esc_like( $table ) );
		if ( $db->query( $sql ) === false )
			return false;
		$row = isset( $db->last_result[0] ) ? $db->last_result[0] : null;
		return is_object( $row ) && isset( $row->Name, $row->Engine ) && $row->Name === $table && strtolower( $row->Engine ) === 'innodb';
	}

	/** One cleanup owner, inside the lock and bound to its original writer. */
	private function transaction( $db, $lock, $operation ) {
		if ( ! $lock->same_site() )
			return [ 'code' => 'site_changed' ];
		$transactional = $this->transactional_options( $db, $lock->options_table() );
		if ( ! $lock->same_site() )
			return [ 'code' => 'site_changed' ];
		if ( ! $transactional )
			return [ 'code' => 'transaction_unavailable' ];
		if ( ! $lock->owns_lock() )
			return [ 'code' => 'lock_lost' ];
		if ( ! $lock->same_site() )
			return [ 'code' => 'site_changed' ];
		if ( $db->query( 'START TRANSACTION' ) === false )
			return [ 'code' => 'transaction_start_failed' ];
		$open = true;
		try {
			if ( ! $lock->owns_lock() )
				return [ 'code' => 'transaction_connection_changed' ];
			if ( ! $lock->same_site() )
				return [ 'code' => 'site_changed' ];
			$result = $operation();
			if ( ! $lock->same_site() )
				return [ 'code' => 'site_changed' ];
			if ( $result['code'] !== 'ok' )
				return $result;
			if ( ! $lock->owns_lock() )
				return [ 'code' => 'transaction_connection_changed' ];
			if ( ! $lock->same_site() )
				return [ 'code' => 'site_changed' ];
			if ( $db->query( 'COMMIT' ) === false )
				return [ 'code' => 'transaction_commit_uncertain' ];
			$open = false;
			if ( ! $this->clear_cache( $result['touched'], $lock ) )
				return [ 'code' => 'cache_cleanup_failed' ];
			if ( ! $lock->owns_lock() )
				return [ 'code' => 'transaction_connection_changed' ];
			unset( $result['touched'] );
			return $result;
		} finally {
			if ( $open ) {
				try {
					if ( $lock->same_connection() )
						$db->query( 'ROLLBACK' );
				} catch ( Throwable $error ) {
					// Never mask the primary outcome or address a replacement writer.
				}
			}
		}
	}

	/** Replay or replace the state observed by this page. */
	public function start( $mode, $provider_slug, $strategy, $inputs, $page_token, $observed_id = null, $observed_revision = null, $route = null ) {
		global $wpdb;
		$lock = new Post_Views_Counter_Import_Site_Lock( $wpdb );
		if ( ! is_string( $page_token ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,128}$/D', $page_token ) )
			return [ 'code' => 'invalid_request' ];
		$legacy_called = false;
		$result = $lock->run( function ( $lock ) use ( $wpdb, $mode, $provider_slug, $strategy, $inputs, $page_token, $observed_id, $observed_revision, $route, &$legacy_called ) {
			$current = $this->read_state( $wpdb, $lock );
			if ( $current['code'] !== 'ok' )
				return $current;
			$old = $current['state'];
			$replay = $old && isset( $old['page_token'] ) && $old['page_token'] === $page_token;
			if ( ! $replay && ( $old ? $old['import_id'] !== $observed_id || $old['revision'] !== $observed_revision : $observed_id !== null || $observed_revision !== null ) )
				return [ 'code' => 'stale', 'state' => $old ];
			// A pending write must be recovered before its marker or entries can be retired.
			if ( $old && $old['phase'] === 'writing' && ! $replay )
				return [ 'code' => 'write_pending', 'state' => $old ];
			if ( $old ) {
				$cleanup = $this->retire_previous_entries( $wpdb, $lock, $old );
				if ( $cleanup['code'] !== 'ok' )
					return $cleanup;
				$old = $cleanup['state'];
			}
			if ( $old && $old['phase'] === 'failed' && ! empty( $old['release_entries'] ) ) {
				// A replacement deletes these entries again; an unfinished release never blocks Start.
				$released = $this->release_failed_entries_locked( $wpdb, $lock, $old );
				if ( $released['code'] === 'ok' )
					$old = $released['state'];
			}
			if ( $replay )
				return [ 'code' => 'ok', 'state' => $old ];
			$provider_slug = sanitize_key( $provider_slug );
			if ( ! $lock->same_site() )
				return [ 'code' => 'site_changed' ];
			$strategy = sanitize_key( $strategy );
			if ( ! $lock->same_site() )
				return [ 'code' => 'site_changed' ];
			$provider = $this->importer->get_provider( $provider_slug );
			if ( ! $lock->same_site() )
				return [ 'code' => 'site_changed' ];
			if ( ! $provider || ! isset( $provider['sanitize'] ) || ! is_callable( $provider['sanitize'] ) || ! in_array( $mode, [ 'analyze', 'import' ], true ) )
				return [ 'code' => 'invalid_request' ];
			$enabled = $this->importer->is_strategy_enabled( $strategy );
			if ( ! $lock->same_site() )
				return [ 'code' => 'site_changed' ];
			if ( ! $enabled )
				return [ 'code' => 'strategy_unavailable' ];
			$raw_inputs = (array) $inputs;
			$inputs = call_user_func( $provider['sanitize'], $raw_inputs );
			if ( ! $lock->same_site() )
				return [ 'code' => 'site_changed' ];
			$plugin = Post_Views_Counter();
			if ( ! $lock->same_site() )
				return [ 'code' => 'site_changed' ];
			$general = $plugin->options['general'];
			$id = str_replace( '-', '', wp_generate_uuid4() );
			if ( ! $lock->same_site() )
				return [ 'code' => 'site_changed' ];
			$post_types = [];
			foreach ( (array) $general['post_types_count'] as $post_type ) {
				$post_types[] = sanitize_key( $post_type );
				if ( ! $lock->same_site() )
					return [ 'code' => 'site_changed' ];
			}
			try {
				$timezone = wp_timezone();
			} catch ( Exception $error ) {
				if ( $route !== 'single' )
					return [ 'code' => 'invalid_timezone' ];
				$timezone = new DateTimeZone( 'UTC' );
			}
			if ( ! $lock->same_site() )
				return [ 'code' => 'site_changed' ];
			$timezone = $timezone->getName();
			$interval = $plugin->normalize_time_between_counts( isset( $general['time_between_counts'] ) ? $general['time_between_counts'] : null );
			if ( ! $lock->same_site() )
				return [ 'code' => 'site_changed' ];
			$snapshot = null;
			$cursor = null;
			if ( $route !== 'single' && in_array( $provider_slug, [ 'custom_meta_key', 'wp_postviews' ], true ) ) {
				$snapshot = 1;
				$cursor = 0;
			}
			if ( $route !== 'single' && $provider_slug === 'wp_stats_manager' ) {
				$begin = $this->importer->wp_stats_manager_reader()->begin();
				if ( ! $lock->same_site() )
					return [ 'code' => 'site_changed' ];
				if ( $begin['code'] !== 'ok' )
					return $begin;
				$snapshot = $begin['snapshot'];
				$cursor = 0;
			} elseif ( $route !== 'single' && $provider_slug === 'visitor_traffic' ) {
				$begin = $this->importer->visitor_traffic_reader()->begin( [ 'count_time' => $general['count_time'], 'timezone' => $timezone ] );
				if ( ! $lock->same_site() )
					return [ 'code' => 'site_changed' ];
				if ( $begin['code'] !== 'ok' )
					return $begin;
				$snapshot = $begin['snapshot'];
				$cursor = $begin['cursor'];
			}
			if ( $route !== 'single' && $provider_slug === 'statify' ) {
				$begin = $this->importer->statify_reader()->begin();
				if ( ! $lock->same_site() )
					return [ 'code' => 'site_changed' ];
				if ( $begin['code'] !== 'ok' )
					return $begin;
				$snapshot = $begin['snapshot'];
				$cursor = $begin['cursor'];
			}
			if ( $route !== 'single' && $provider_slug === 'page_views_count' ) {
				$begin = $this->importer->page_views_count_reader()->begin();
				if ( ! $lock->same_site() )
					return [ 'code' => 'site_changed' ];
				if ( $begin['code'] !== 'ok' )
					return $begin;
				$snapshot = $begin['snapshot'];
				$cursor = $begin['cursor'];
			}
			if ( $route !== 'single' && $provider_slug === 'koko_analytics' ) {
				$begin = $this->importer->koko_analytics_reader()->begin( $interval );
				if ( ! $lock->same_site() )
					return [ 'code' => 'site_changed' ];
				if ( $begin['code'] !== 'ok' )
					return $begin;
				$snapshot = $begin['snapshot'];
				$cursor = $begin['cursor'];
			}
			$now = time();
			$state = [
				'import_id' => $id, 'page_token' => $page_token, 'revision' => 0, 'phase' => 'reading',
				'mode' => $mode, 'provider' => $provider_slug, 'strategy' => $strategy, 'inputs' => $inputs,
				'route' => $route === 'single' ? 'single' : 'stepped', 'settings' => [
					'post_types_count' => $post_types,
					'count_time' => $general['count_time'], 'timezone' => $timezone,
					'time_between_counts' => $interval
				],
				'snapshot' => $snapshot, 'cursor' => $cursor, 'step_count' => 0, 'progress' => 0, 'result' => null,
				'created_at' => $now, 'updated_at' => $now
			];
			if ( $route !== null ) {
				$request = [
					'pvc_import_provider' => $provider_slug,
					'pvc_import_strategy' => $strategy,
					'pvc_import_provider_inputs' => $raw_inputs,
					$mode === 'analyze' ? 'post_views_counter_analyse_views' : 'post_views_counter_import_views' => '1'
				];
				if ( $route === 'single' ) {
					if ( ! $lock->owns_lock() )
						return [ 'code' => 'lock_lost' ];
					if ( ! $lock->same_site() )
						return [ 'code' => 'site_changed' ];
					$result = $this->importer->handle_manual_action( $request );
					$legacy_called = true;
					if ( ! $lock->same_site() )
						return [ 'code' => 'site_changed' ];
					if ( ! $lock->owns_lock() )
						return [ 'code' => 'lock_lost' ];
					$state['result'] = $result;
					$state['phase'] = ! empty( $result['success'] ) ? 'complete' : 'failed';
					$state['progress'] = 1;
				} else {
					// Statify's Analyse reports the merge strategy, as its single request does.
					$hook_strategy = $provider_slug === 'statify' && $mode === 'analyze' ? 'merge' : $strategy;
					do_action( 'pvc_import_before_provider', [ 'mode' => $mode, 'provider' => $provider_slug, 'strategy' => $hook_strategy ], $this->importer );
					if ( ! $lock->owns_lock() )
						return [ 'code' => 'lock_lost' ];
					if ( ! $lock->same_site() )
						return [ 'code' => 'site_changed' ];
				}
				$other = $plugin->options['other'];
				$other['import_provider_settings'] = $this->importer->prepare_provider_settings_from_request( $request );

				// sharing can be turned off while an import runs
				$stored_other = $plugin->visits->read_option_durable( 'post_views_counter_settings_other' );
				$other['usage_tracking'] = $stored_other !== false && is_array( $stored_other['value'] ) && ! empty( $stored_other['value']['usage_tracking'] );
				if ( ! $lock->same_site() )
					return [ 'code' => 'site_changed' ];
				if ( ! $lock->owns_lock() )
					return [ 'code' => 'lock_lost' ];
				update_option( 'post_views_counter_settings_other', $other );
				if ( ! $lock->same_site() )
					return [ 'code' => 'site_changed' ];
				$plugin->options['other'] = $other;
			}
			if ( ! $old )
				$state['retire_orphan_markers'] = true;
			if ( $route === 'single' && $old )
				$state['retired_entries'] = [ 'import_id' => $old['import_id'], 'step_count' => $old['step_count'] ];
			$write = function () use ( $wpdb, $lock, $state, $old, $route ) {
				$table = $lock->options_table();
				$touched = [];
				if ( ! $lock->owns_lock() )
					return [ 'code' => 'lock_lost' ];
				if ( ! $lock->same_site() )
					return [ 'code' => 'site_changed' ];
				$serialized = maybe_serialize( $state );
				if ( ! $lock->same_site() )
					return [ 'code' => 'site_changed' ];
				if ( ! $lock->owns_lock() )
					return [ 'code' => 'lock_lost' ];
				$sql = $old
					? $wpdb->prepare( "UPDATE `{$table}` SET option_value = %s WHERE option_name = %s", $serialized, self::STATE )
					: $wpdb->prepare( "INSERT INTO `{$table}` (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::STATE, $serialized );
				$written = $wpdb->query( $sql );
				if ( $written === false )
					return [ 'code' => 'sql_failure' ];
				if ( $written === 0 )
					return [ 'code' => 'stale', 'state' => $old ];
				$touched[] = self::STATE;
				if ( $old && $route !== 'single' ) {
					$name = 'pvc_import_done_' . $old['import_id'];
					if ( ! $lock->owns_lock() || ! $lock->same_site() )
						return [ 'code' => 'lock_lost' ];
					if ( $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE option_name = %s", $name ) ) === false )
						return [ 'code' => 'sql_failure' ];
					$touched[] = $name;
					for ( $i = 0; $i < $old['step_count']; $i += Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE ) {
						$chunk = [];
						for ( $j = $i; $j < min( $old['step_count'], $i + Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE ); $j++ )
							$chunk[] = 'pvc_import_entry_' . $old['import_id'] . '_' . $j;
						if ( ! $lock->owns_lock() )
							return [ 'code' => 'lock_lost' ];
						if ( ! $lock->same_site() )
							return [ 'code' => 'site_changed' ];
						$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
						if ( $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE option_name IN ({$placeholders})", $chunk ) ) === false )
							return [ 'code' => 'sql_failure' ];
						$touched = array_merge( $touched, $chunk );
					}
				}
				return [ 'code' => 'ok', 'state' => $state, 'touched' => $touched ];
			};
			if ( $route !== 'single' ) {
				$result = $this->transaction( $wpdb, $lock, $write );
				return $result['code'] === 'ok' ? $this->retire_previous_entries( $wpdb, $lock, $result['state'] ) : $result;
			}
			$result = $write();
			if ( $result['code'] === 'ok' ) {
				if ( ! $this->clear_cache( $result['touched'], $lock ) )
					$result = [ 'code' => 'cache_cleanup_failed' ];
				elseif ( ! $lock->owns_lock() )
					$result = [ 'code' => 'lock_lost' ];
				else
					$result = $this->retire_previous_entries( $wpdb, $lock, $result['state'] );
			}
			return $result['code'] === 'ok' ? $result : [ 'code' => 'single_outcome_unknown', 'mode' => $mode ];
		} );
		if ( $legacy_called && in_array( $result['code'], [ 'site_changed', 'lock_lost' ], true ) )
			return [ 'code' => 'single_outcome_unknown', 'mode' => $mode ];
		return $result;
	}

	/** Finish reading: retain Import entries, or merge and clean up Analyse entries. */
	public function status() {
		global $wpdb;
		$lock = new Post_Views_Counter_Import_Site_Lock( $wpdb );
		return $lock->run( function ( $lock ) use ( $wpdb ) {
			$current = $this->read_state( $wpdb, $lock );
			if ( $current['code'] !== 'ok' || ! $current['state'] )
				return $current;
			$state = $current['state'];
			if ( $state['phase'] === 'writing' )
				return $this->recover_locked( $wpdb, $lock, $state );
			if ( $state['phase'] === 'failed' && ! empty( $state['release_entries'] ) ) {
				$released = $this->release_failed_entries_locked( $wpdb, $lock, $state );
				// The saved failure is the answer either way; an unfinished release waits for a later request.
				return $released['code'] === 'ok' ? $released : $current;
			}
			if ( ! in_array( $state['provider'], [ 'wp_stats_manager', 'visitor_traffic', 'koko_analytics', 'custom_meta_key', 'wp_postviews', 'page_views_count', 'statify' ], true ) || $state['route'] !== 'stepped' || $state['phase'] !== 'reading' || ! $this->read_complete( $state ) )
				return $current;
			if ( $state['mode'] === 'import' ) {
				$state['phase'] = 'ready_to_write';
				$state['revision']++;
				$state['updated_at'] = time();
				return $this->transaction( $wpdb, $lock, function () use ( $wpdb, $lock, $state ) {
					$table = $lock->options_table();
					$serialized = maybe_serialize( $state );
					if ( ! $lock->owns_lock() )
						return [ 'code' => 'lock_lost' ];
					if ( ! $lock->same_site() )
						return [ 'code' => 'site_changed' ];
					$updated = $wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET option_value = %s WHERE option_name = %s", $serialized, self::STATE ) );
					if ( $updated !== 1 )
						return [ 'code' => $updated === false ? 'sql_failure' : 'stale' ];
					return [ 'code' => 'ok', 'state' => $state, 'touched' => [ self::STATE ] ];
				} );
			}
			if ( $state['mode'] !== 'analyze' )
				return $current;
			$reader = $this->reader_for( $state['provider'] );
			$meta = in_array( $state['provider'], [ 'custom_meta_key', 'wp_postviews' ], true );
			$limit = Post_Views_Counter_Import_Runtime::stepped_terminal_limit();
			$meta_totals = [];
			$meta_compare = [];
			$stats = [];
			$summary = [ 'retained' => 0, 'total_posts' => [], 'other_rows' => 0, 'skipped_rows' => 0, 'skipped_targets' => 0, 'date_min' => 0, 'date_max' => 0, 'daily_posts' => [], 'daily_views' => 0, 'totals_only_posts' => 0 ];
			$table = $lock->options_table();
			$names = [];
			for ( $i = 0; $i < $state['step_count']; $i++ ) {
				if ( Post_Views_Counter_Import_Runtime::stepped_time_limit_reached( Post_Views_Counter_Import_Runtime::STEPPED_TERMINAL_TIME_RESERVE ) )
					return $this->terminal_refusal( $wpdb, $lock, $state, 'time_limit' );
				$name = 'pvc_import_entry_' . $state['import_id'] . '_' . $i;
				$sql = $wpdb->prepare( "SELECT option_value FROM `{$table}` WHERE option_name = %s", $name );
				if ( $wpdb->query( $sql ) === false )
					return [ 'code' => 'sql_failure' ];
				if ( ! $lock->same_site() )
					return [ 'code' => 'site_changed' ];
				if ( $wpdb->num_rows !== 1 )
					return [ 'code' => 'invalid_entry' ];
				$entry = maybe_unserialize( $wpdb->get_var() );
				$valid = $this->validate_entry( $entry, $state['cursor'], $state['progress'], 'reading', $lock, in_array( $state['provider'], [ 'visitor_traffic', 'koko_analytics', 'page_views_count', 'statify' ], true ), $meta );
				if ( $valid['code'] !== 'ok' )
					return $valid;
				if ( $meta ) {
					if ( ! $this->merge_meta_entry( $stats, $meta_totals, $meta_compare, $entry, $limit ) )
						return $this->terminal_refusal( $wpdb, $lock, $state, 'too_large' );
					$names[] = $name;
					continue;
				}
				$keys = $state['provider'] === 'statify' ? [ 'skipped_targets' ] : ( $state['provider'] === 'page_views_count' ? [] : ( $state['provider'] === 'visitor_traffic' ? [ 'title', 'date_min', 'date_max' ] : [ 'other_rows', 'skipped_rows', 'date_min', 'date_max' ] ) );
				if ( $state['provider'] === 'koko_analytics' )
					$keys = array_merge( $keys, [ 'unmigrated_rows', 'pageviews' ] );
				foreach ( $keys as $key ) {
					if ( ! isset( $entry['summary'][ $key ] ) )
						return [ 'code' => 'invalid_entry' ];
				}
				if ( ! $reader->merge_entry( $stats, $summary, $entry, $limit ) )
					return $this->terminal_refusal( $wpdb, $lock, $state, 'too_large' );
				$names[] = $name;
			}
			if ( Post_Views_Counter_Import_Runtime::stepped_time_limit_reached( Post_Views_Counter_Import_Runtime::STEPPED_TERMINAL_TIME_RESERVE ) )
				return $this->terminal_refusal( $wpdb, $lock, $state, 'time_limit' );
			$state['result'] = $meta ? $reader->analysis_result( $stats, $meta_totals, $state ) : $reader->analysis_result( $stats, $summary );
			if ( Post_Views_Counter_Import_Runtime::stepped_time_limit_reached( Post_Views_Counter_Import_Runtime::STEPPED_TERMINAL_TIME_RESERVE ) )
				return $this->terminal_refusal( $wpdb, $lock, $state, 'time_limit' );
			// The Statify cursor holds a site path; it goes as soon as reading ends.
			if ( $state['provider'] === 'statify' )
				$state['cursor'] = null;
			$state['phase'] = 'summarized';
			$state['revision']++;
			$state['updated_at'] = time();
			return $this->transaction( $wpdb, $lock, function () use ( $wpdb, $lock, $table, $state, $names ) {
				foreach ( array_chunk( $names, Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE ) as $chunk ) {
					if ( ! $lock->owns_lock() )
						return [ 'code' => 'lock_lost' ];
					if ( ! $lock->same_site() )
						return [ 'code' => 'site_changed' ];
					$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
					if ( $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE option_name IN ({$placeholders})", $chunk ) ) !== count( $chunk ) )
						return [ 'code' => 'sql_failure' ];
				}
				$serialized = maybe_serialize( $state );
				if ( ! $lock->owns_lock() )
					return [ 'code' => 'lock_lost' ];
				if ( ! $lock->same_site() )
					return [ 'code' => 'site_changed' ];
				$updated = $wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET option_value = %s WHERE option_name = %s", $serialized, self::STATE ) );
				if ( $updated !== 1 )
					return [ 'code' => $updated === false ? 'sql_failure' : 'stale' ];
				return [ 'code' => 'ok', 'state' => $state, 'touched' => array_merge( [ self::STATE ], $names ) ];
			} );
		} );
	}

	/** Refuse before the marker or destination write, without retaining a private cursor. */
	private function terminal_refusal( $db, $lock, $state, $reason ) {
		$provider = $this->importer->get_provider( $state['provider'] );
		$label = isset( $provider['label'] ) ? $provider['label'] : $state['provider'];
		$state['phase'] = 'failed';
		if ( $state['provider'] === 'statify' )
			$state['cursor'] = null;
		$state['result'] = [ 'success' => false, 'error_code' => $state['provider'] . '_' . $reason, 'message' => sprintf( __( 'The %s source is too large for this request. No data was written.', 'post-views-counter' ), $label ) ];
		return $this->save_failure_locked( $db, $lock, $state );
	}

	/**
	 * Stop an import whose source read produced data that cannot be stored. The failure keeps the import's
	 * revision moving, drops a private cursor and releases staged entries, so a new import can start.
	 */
	private function invalid_entry_failure( $db, $lock, $state ) {
		$provider = $this->importer->get_provider( $state['provider'] );
		$label = isset( $provider['label'] ) ? $provider['label'] : $state['provider'];
		$state['phase'] = 'failed';
		if ( $state['provider'] === 'statify' )
			$state['cursor'] = null;
		/* translators: %s: import source name */
		$message = sprintf( __( 'The import stopped because the %s source returned data that cannot be imported. No data was written.', 'post-views-counter' ), $label );
		$state['result'] = [ 'success' => false, 'error_code' => 'invalid_entry', 'message' => $message ];
		return $this->save_failure_locked( $db, $lock, $state );
	}

	/**
	 * Persist a permanent failure, then release its staged entries. The saved state marks the release as
	 * pending, so a request interrupted after the save leaves it for Status, Start or Delete Views to finish.
	 */
	private function save_failure_locked( $db, $lock, $state, $transactional = true ) {
		if ( isset( $state['step_count'] ) && is_int( $state['step_count'] ) && $state['step_count'] > 0 )
			$state['release_entries'] = true;
		$saved = $this->save_state_locked( $db, $lock, $state, $transactional );
		if ( $saved['code'] !== 'ok' || empty( $saved['state']['release_entries'] ) )
			return $saved;
		$released = $this->release_failed_entries_locked( $db, $lock, $saved['state'] );
		// The failure stands once saved; an unfinished release stays marked for a later request.
		return $released['code'] === 'ok' ? $released : $saved;
	}

	/**
	 * Delete a failed import's staged entries by exact name in bounded batches, then clear the pending mark
	 * without a new revision. It never names a completion marker: a failed import cannot have written one.
	 */
	private function release_failed_entries_locked( $db, $lock, $state ) {
		if ( ! isset( $state['import_id'], $state['step_count'] ) || ! is_string( $state['import_id'] ) || ! preg_match( '/^[0-9a-f]{32}$/D', $state['import_id'] ) || ! is_int( $state['step_count'] ) || $state['step_count'] < 0 )
			return [ 'code' => 'invalid_state' ];
		$table = $lock->options_table();
		for ( $start = 0; $start < $state['step_count']; $start += Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE ) {
			$names = [];
			$end = min( $start + Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE, $state['step_count'] );
			for ( $i = $start; $i < $end; $i++ )
				$names[] = 'pvc_import_entry_' . $state['import_id'] . '_' . $i;
			if ( ! $lock->same_site() || ! $lock->owns_lock() )
				return [ 'code' => 'lock_lost' ];
			$placeholders = implode( ', ', array_fill( 0, count( $names ), '%s' ) );
			// Rows removed by an earlier, interrupted attempt simply match nothing.
			if ( $db->query( $db->prepare( "DELETE FROM `{$table}` WHERE option_name IN ({$placeholders})", $names ) ) === false )
				return [ 'code' => 'sql_failure' ];
			if ( ! $this->clear_cache( $names, $lock ) )
				return [ 'code' => 'cache_cleanup_failed' ];
		}
		if ( ! isset( $state['release_entries'] ) )
			return [ 'code' => 'ok', 'state' => $state ];
		unset( $state['release_entries'] );
		if ( ! $lock->same_site() || ! $lock->owns_lock() )
			return [ 'code' => 'lock_lost' ];
		$updated = $db->query( $db->prepare( "UPDATE `{$table}` SET option_value = %s WHERE option_name = %s", maybe_serialize( $state ), self::STATE ) );
		if ( $updated !== 1 )
			return [ 'code' => $updated === false ? 'sql_failure' : 'stale' ];
		if ( ! $this->clear_cache( [ self::STATE ], $lock ) )
			return [ 'code' => 'cache_cleanup_failed' ];
		return [ 'code' => 'ok', 'state' => $state ];
	}

	/** Persist a state transition while retaining the admitted writer and lock. */
	private function save_state_locked( $db, $lock, $state, $transactional = true ) {
		$state['revision']++;
		$state['updated_at'] = time();
		$save = function () use ( $db, $lock, $state ) {
			if ( ! $lock->same_site() || ! $lock->owns_lock() )
				return [ 'code' => 'lock_lost' ];
			$table = $lock->options_table();
			$updated = $db->query( $db->prepare( "UPDATE `{$table}` SET option_value = %s WHERE option_name = %s", maybe_serialize( $state ), self::STATE ) );
			if ( $updated !== 1 )
				return [ 'code' => $updated === false ? 'sql_failure' : 'stale' ];
			return [ 'code' => 'ok', 'state' => $state, 'touched' => [ self::STATE ] ];
		};
		if ( $transactional )
			return $this->transaction( $db, $lock, $save );
		$result = $save();
		if ( $result['code'] === 'ok' ) {
			if ( ! $this->clear_cache( $result['touched'], $lock ) )
				return [ 'code' => 'cache_cleanup_failed' ];
			unset( $result['touched'] );
		}
		return $result;
	}

	/** Finish retryable post-commit cleanup before publishing completion. */
	private function finish_write_locked( $db, $lock, $state, $result ) {
		$table = $lock->options_table();
		for ( $start = 0; $start < $state['step_count']; $start += Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE ) {
			$names = [];
			$end = min( $start + Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE, $state['step_count'] );
			for ( $i = $start; $i < $end; $i++ )
				$names[] = 'pvc_import_entry_' . $state['import_id'] . '_' . $i;
			if ( ! $lock->same_site() || ! $lock->owns_lock() )
				return [ 'code' => 'lock_lost' ];
			$placeholders = implode( ', ', array_fill( 0, count( $names ), '%s' ) );
			if ( $db->query( $db->prepare( "DELETE FROM `{$table}` WHERE option_name IN ({$placeholders})", $names ) ) === false )
				return [ 'code' => 'sql_failure' ];
			if ( ! $this->clear_cache( $names, $lock ) )
				return [ 'code' => 'cache_cleanup_failed' ];
		}
		if ( ! $lock->same_site() || ! $lock->owns_lock() )
			return [ 'code' => 'lock_lost' ];
		if ( ! Post_Views_Counter_Views_Cache::invalidate() )
			return [ 'code' => 'cache_cleanup_failed' ];
		if ( ! $lock->same_site() || ! $lock->owns_lock() )
			return [ 'code' => 'lock_lost' ];
		if ( class_exists( 'Post_Views_Counter_Visits_Query' ) ) {
			Post_Views_Counter_Visits_Query::invalidate_read_cache( false );
			if ( method_exists( 'Post_Views_Counter_Visits_Query', 'was_last_invalidation_successful' ) && ! Post_Views_Counter_Visits_Query::was_last_invalidation_successful() )
				return [ 'code' => 'cache_cleanup_failed' ];
		}
		if ( ! $lock->same_site() || ! $lock->owns_lock() )
			return [ 'code' => 'lock_lost' ];
		$state['phase'] = 'complete';
		if ( $state['provider'] === 'statify' )
			$state['cursor'] = null;
		$state['result'] = $result;
		$state['progress'] = 1;
		return $this->save_state_locked( $db, $lock, $state );
	}

	/** A marker is read directly from the admitted writer, never an options cache. */
	private function recover_locked( $db, $lock, $state ) {
		if ( ! $lock->same_site() || ! $lock->owns_lock() )
			return [ 'code' => 'lock_lost' ];
		$table = $lock->options_table();
		$name = 'pvc_import_done_' . $state['import_id'];
		$read = $db->query( $db->prepare( "SELECT option_value FROM `{$table}` WHERE option_name = %s", $name ) );
		if ( $read === false )
			return [ 'code' => 'sql_failure' ];
		$stats = $read === 1 ? maybe_unserialize( $db->get_var() ) : null;
		if ( ! $lock->same_site() || ! $lock->owns_lock() )
			return [ 'code' => 'lock_lost' ];
		if ( $read === 0 ) {
			$state['phase'] = 'ready_to_write';
			return $this->save_state_locked( $db, $lock, $state );
		}
		if ( ! is_array( $stats ) || ! isset( $stats['total_views'], $stats['posts_processed'], $stats['periods'], $stats['source'] ) )
			return [ 'code' => 'invalid_marker' ];
		if ( ! $lock->same_site() || ! $lock->owns_lock() )
			return [ 'code' => 'lock_lost' ];
		$notice = $this->importer->stepped_writer()->stepped_notice( $lock, $state, $stats, true );
		if ( $notice['code'] !== 'ok' )
			return $notice;
		if ( ! $lock->same_site() || ! $lock->owns_lock() )
			return [ 'code' => 'lock_lost' ];
		return $this->finish_write_locked( $db, $lock, $state, $notice['result'] );
	}

	/** Write a finished stepped import once, or recover an interrupted attempt. */
	public function write( $import_id, $revision ) {
		global $wpdb;
		$lock = new Post_Views_Counter_Import_Site_Lock( $wpdb );
		return $lock->run( function ( $lock ) use ( $wpdb, $import_id, $revision ) {
			$current = $this->read_state( $wpdb, $lock );
			if ( $current['code'] !== 'ok' )
				return $current;
			$state = $current['state'];
			if ( ! $state || $state['import_id'] !== $import_id || $state['revision'] !== $revision )
				return [ 'code' => 'stale', 'state' => $state ];
			if ( $state['phase'] === 'writing' )
				return $this->recover_locked( $wpdb, $lock, $state );
			if ( $state['phase'] !== 'ready_to_write' || $state['mode'] !== 'import' || $state['route'] !== 'stepped' || ! in_array( $state['provider'], [ 'wp_stats_manager', 'visitor_traffic', 'koko_analytics', 'custom_meta_key', 'wp_postviews', 'page_views_count', 'statify' ], true ) )
				return [ 'code' => 'stale', 'state' => $state ];
			if ( ! isset( $state['step_count'] ) || ! is_int( $state['step_count'] ) || $state['step_count'] < 0 )
				return [ 'code' => 'invalid_state' ];
			$destination = $wpdb->prefix . 'post_views';
			$route_ok = has_filter( 'pvc_import_provider_query' ) === false &&
				( $state['provider'] !== 'statify' || ! Post_Views_Counter_Import::statify_has_mapping_callbacks() ) &&
				$this->transactional_options( $wpdb, $lock->options_table() ) &&
				$this->transactional_options( $wpdb, $destination );
			if ( ! $lock->same_site() || ! $lock->owns_lock() || $wpdb->prefix . 'post_views' !== $destination )
				return [ 'code' => 'lock_lost' ];
			if ( ! $route_ok ) {
				$state['phase'] = 'failed';
				$state['result'] = [ 'success' => false, 'error_code' => 'route_changed', 'message' => __( 'The import route changed. Start a new import.', 'post-views-counter' ) ];
				return $this->save_failure_locked( $wpdb, $lock, $state, false );
			}
			$enabled = $this->importer->is_strategy_enabled( $state['strategy'] );
			if ( ! $lock->same_site() || ! $lock->owns_lock() || $wpdb->prefix . 'post_views' !== $destination )
				return [ 'code' => 'lock_lost' ];
			if ( ! $enabled ) {
				$state['phase'] = 'failed';
				$state['result'] = [ 'success' => false, 'error_code' => 'strategy_unavailable', 'message' => __( 'The selected import strategy is not available. Choose an available strategy and start a new import.', 'post-views-counter' ) ];
				return $this->save_failure_locked( $wpdb, $lock, $state, false );
			}
			$state['phase'] = 'writing';
			$saved = $this->save_state_locked( $wpdb, $lock, $state );
			if ( $saved['code'] !== 'ok' )
				return $saved;
			$state = $saved['state'];
			$reader = $this->reader_for( $state['provider'] );
			$meta = in_array( $state['provider'], [ 'custom_meta_key', 'wp_postviews' ], true );
			$limit = Post_Views_Counter_Import_Runtime::stepped_terminal_limit();
			$meta_totals = [];
			$meta_compare = [];
			$stats = [];
			$summary = [ 'retained' => 0, 'total_posts' => [], 'other_rows' => 0, 'skipped_rows' => 0, 'skipped_targets' => 0, 'date_min' => 0, 'date_max' => 0, 'daily_posts' => [], 'daily_views' => 0, 'totals_only_posts' => 0 ];
			$table = $lock->options_table();
			for ( $i = 0; $i < $state['step_count']; $i++ ) {
				if ( Post_Views_Counter_Import_Runtime::stepped_time_limit_reached( Post_Views_Counter_Import_Runtime::STEPPED_TERMINAL_TIME_RESERVE ) )
					return $this->terminal_refusal( $wpdb, $lock, $state, 'time_limit' );
				$name = 'pvc_import_entry_' . $state['import_id'] . '_' . $i;
				$read = $wpdb->query( $wpdb->prepare( "SELECT option_value FROM `{$table}` WHERE option_name = %s", $name ) );
				if ( $read !== 1 )
					return [ 'code' => $read === false ? 'sql_failure' : 'invalid_entry' ];
				$entry = maybe_unserialize( $wpdb->get_var() );
				$valid = $this->validate_entry( $entry, $state['cursor'], $state['progress'], 'reading', $lock, in_array( $state['provider'], [ 'visitor_traffic', 'koko_analytics', 'page_views_count', 'statify' ], true ), $meta );
				if ( $valid['code'] !== 'ok' )
					return $valid;
				if ( $meta ) {
					if ( ! $this->merge_meta_entry( $stats, $meta_totals, $meta_compare, $entry, $limit ) )
						return $this->terminal_refusal( $wpdb, $lock, $state, 'too_large' );
					continue;
				}
				$keys = $state['provider'] === 'statify' ? [ 'skipped_targets' ] : ( $state['provider'] === 'page_views_count' ? [] : ( $state['provider'] === 'visitor_traffic' ? [ 'title', 'date_min', 'date_max' ] : [ 'other_rows', 'skipped_rows', 'date_min', 'date_max' ] ) );
				if ( $state['provider'] === 'koko_analytics' )
					$keys = array_merge( $keys, [ 'unmigrated_rows', 'pageviews' ] );
				foreach ( $keys as $key ) {
					if ( ! isset( $entry['summary'][ $key ] ) )
						return [ 'code' => 'invalid_entry' ];
				}
				if ( ! $reader->merge_entry( $stats, $summary, $entry, $limit ) )
					return $this->terminal_refusal( $wpdb, $lock, $state, 'too_large' );
			}
			if ( Post_Views_Counter_Import_Runtime::stepped_time_limit_reached( Post_Views_Counter_Import_Runtime::STEPPED_TERMINAL_TIME_RESERVE ) )
				return $this->terminal_refusal( $wpdb, $lock, $state, 'time_limit' );
			if ( ! $stats ) {
				$state['phase'] = 'complete';
				if ( $state['provider'] === 'statify' )
					$state['cursor'] = null;
				$message = __( 'No valid post data found to import.', 'post-views-counter' );
				if ( $state['provider'] === 'statify' && empty( $state['settings']['post_types_count'] ) )
					$message .= ' ' . __( 'No post types are selected for tracking in settings.', 'post-views-counter' );
				$state['result'] = [ 'success' => false, 'message' => $message ];
				$state['revision']++;
				$state['updated_at'] = time();
				return $this->transaction( $wpdb, $lock, function () use ( $wpdb, $lock, $state, $table ) {
					$names = [];
					for ( $start = 0; $start < $state['step_count']; $start += Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE ) {
						$chunk = [];
						$end = min( $start + Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE, $state['step_count'] );
						for ( $i = $start; $i < $end; $i++ )
							$chunk[] = 'pvc_import_entry_' . $state['import_id'] . '_' . $i;
						if ( ! $lock->same_site() || ! $lock->owns_lock() )
							return [ 'code' => 'lock_lost' ];
						$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
						if ( $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE option_name IN ({$placeholders})", $chunk ) ) === false )
							return [ 'code' => 'sql_failure' ];
						$names = array_merge( $names, $chunk );
					}
					if ( ! $lock->same_site() || ! $lock->owns_lock() )
						return [ 'code' => 'lock_lost' ];
					if ( $wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET option_value = %s WHERE option_name = %s", maybe_serialize( $state ), self::STATE ) ) !== 1 )
						return [ 'code' => 'sql_failure' ];
					return [ 'code' => 'ok', 'state' => $state, 'touched' => array_merge( [ self::STATE ], $names ) ];
				} );
			}
			if ( ! $meta && $state['provider'] !== 'page_views_count' && count( $summary['total_posts'] ) !== count( $stats ) )
				return [ 'code' => 'invalid_entry' ];
			$writer = $this->importer->stepped_writer();
			if ( $state['provider'] === 'page_views_count' ) {
				[ $message_stats, $totals ] = $reader->message_stats( $stats, $summary );
				$existing = $writer->snapshot_existing_total_counts( $totals, $state['strategy'], true );
				if ( $existing === false )
					return [ 'code' => 'destination_snapshot_failed' ];
				$writer->apply_skip_statistics( $message_stats, $totals, $state['strategy'], $existing );
			} else {
				$message_stats = $meta ? $writer->stepped_meta_statistics( $meta_totals, $meta_compare, $state ) : $writer->stepped_statistics( $stats, $state['strategy'], $state['provider'], $state['provider'] === 'statify' ? $reader->additional_info( 'import', $summary ) : '' );
			}
			if ( ! $lock->same_site() || ! $lock->owns_lock() || $wpdb->prefix . 'post_views' !== $destination )
				return [ 'code' => 'lock_lost' ];
			if ( $message_stats === false )
				return [ 'code' => 'destination_snapshot_failed' ];
			$written = $writer->write_stepped( $lock, $state, $stats, $message_stats, $destination, Post_Views_Counter_Import_Runtime::STEPPED_TERMINAL_TIME_RESERVE );
			if ( $written['code'] === 'route_changed' ) {
				if ( ! $lock->same_site() || ! $lock->owns_lock() || $wpdb->prefix . 'post_views' !== $destination )
					return [ 'code' => 'lock_lost' ];
				$state['phase'] = 'failed';
				$state['result'] = [ 'success' => false, 'error_code' => 'route_changed', 'message' => __( 'The import route changed. Start a new import.', 'post-views-counter' ) ];
				return $this->save_failure_locked( $wpdb, $lock, $state, false );
			}
			if ( $written['code'] === $state['provider'] . '_time_limit' ) {
				if ( ! $lock->same_site() || ! $lock->owns_lock() )
					return [ 'code' => 'lock_lost' ];
				return $this->terminal_refusal( $wpdb, $lock, $state, 'time_limit' );
			}
			if ( $written['code'] !== 'ok' )
				return $written;
			if ( ! $lock->same_site() || ! $lock->owns_lock() )
				return [ 'code' => 'lock_lost' ];
			$notice = $writer->stepped_notice( $lock, $state, $message_stats );
			if ( $notice['code'] !== 'ok' )
				return $notice;
			if ( ! $lock->same_site() || ! $lock->owns_lock() )
				return [ 'code' => 'lock_lost' ];
			return $this->finish_write_locked( $wpdb, $lock, $state, $notice['result'] );
		} );
	}

	/** Expire only an unfinished state whose last update is at least a day old. */
	public function expire() {
		global $wpdb;
		$lock = new Post_Views_Counter_Import_Site_Lock( $wpdb );
		return $lock->run( function ( $lock ) use ( $wpdb ) {
			$current = $this->read_state( $wpdb, $lock );
			if ( $current['code'] !== 'ok' || ! $current['state'] )
				return $current;
			$state = $current['state'];
			if ( ! in_array( $state['phase'], [ 'reading', 'ready_to_write' ], true ) || ! isset( $state['updated_at'] ) || $state['updated_at'] > time() - DAY_IN_SECONDS )
				return $current;
			return $this->discard_locked( $wpdb, $lock, $state );
		} );
	}

	/** Delete Views holds this same lock before discarding an unfinished import. */
	public function discard_for_reset_locked( $lock ) {
		global $wpdb;
		if ( ! $lock->same_site() || ! $lock->owns_lock() )
			return [ 'code' => 'lock_lost' ];
		$current = $this->read_state( $wpdb, $lock );
		if ( $current['code'] === 'invalid_state' )
			return $this->discard_unreadable_locked( $wpdb, $lock );
		if ( $current['code'] !== 'ok' || ! $current['state'] )
			return $current;
		$state = $current['state'];
		if ( $state['phase'] === 'failed' ) {
			// The reset also clears a failed import's staged entries; its saved explanation stays.
			$released = $this->release_failed_entries_locked( $wpdb, $lock, $state );
			return $released['code'] === 'invalid_state' ? [ 'code' => 'ok', 'state' => $state ] : $released;
		}
		if ( in_array( $state['phase'], [ 'complete', 'summarized' ], true ) )
			return [ 'code' => 'ok', 'state' => $state ];
		// Reset discards the state but leaves any markers for the next Start.
		unset( $state['retire_orphan_markers'] );
		return $this->discard_locked( $wpdb, $lock, $state );
	}

	/** Discard exactly the state observed by the caller and its entries. */
	public function discard( $import_id, $revision ) {
		global $wpdb;
		$lock = new Post_Views_Counter_Import_Site_Lock( $wpdb );
		return $lock->run( function ( $lock ) use ( $wpdb, $import_id, $revision ) {
			$current = $this->read_state( $wpdb, $lock );
			if ( $current['code'] === 'invalid_state' )
				return $this->discard_unreadable_locked( $wpdb, $lock );
			if ( $current['code'] !== 'ok' )
				return $current;
			$state = $current['state'];
			if ( ! $state || $state['import_id'] !== $import_id || $state['revision'] !== $revision )
				return [ 'code' => 'stale', 'state' => $state ];
			if ( $state['phase'] === 'writing' || ( $state['phase'] === 'complete' && $state['route'] === 'stepped' ) )
				return [ 'code' => 'write_pending', 'state' => $state ];
			if ( $state['phase'] === 'failed' && ! empty( $state['release_entries'] ) ) {
				// Finish the release first: removing the state needs a transactional options table, the release does not.
				$released = $this->release_failed_entries_locked( $wpdb, $lock, $state );
				if ( $released['code'] === 'ok' )
					$state = $released['state'];
			}
			return $this->discard_locked( $wpdb, $lock, $state );
		} );
	}

	/** An unreadable state cannot identify its completion markers; leave them alone. */
	private function discard_unreadable_locked( $db, $lock ) {
		if ( ! $lock->same_site() || ! $lock->owns_lock() )
			return [ 'code' => 'lock_lost' ];
		$table = $lock->options_table();
		$sql = $db->prepare( "SELECT option_name FROM `{$table}` WHERE option_name LIKE %s", $db->esc_like( 'pvc_import_entry_' ) . '%' );
		if ( $db->query( $sql ) === false )
			return [ 'code' => 'sql_failure' ];
		$names = array_filter( $db->get_col(), static function ( $name ) {
			return preg_match( '/^pvc_import_entry_[0-9a-f]{32}_(0|[1-9][0-9]*)$/D', $name );
		} );
		foreach ( array_chunk( $names, Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE ) as $chunk ) {
			if ( ! $lock->same_site() || ! $lock->owns_lock() )
				return [ 'code' => 'lock_lost' ];
			if ( ! $this->clear_cache( $chunk, $lock ) )
				return [ 'code' => 'cache_cleanup_failed' ];
			if ( ! $lock->same_site() || ! $lock->owns_lock() )
				return [ 'code' => 'lock_lost' ];
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
			if ( $db->query( $db->prepare( "DELETE FROM `{$table}` WHERE option_name IN ({$placeholders})", $chunk ) ) === false )
				return [ 'code' => 'sql_failure' ];
		}
		if ( ! $lock->same_site() || ! $lock->owns_lock() )
			return [ 'code' => 'lock_lost' ];
		$deleted = $db->query( $db->prepare( "DELETE FROM `{$table}` WHERE option_name = %s", self::STATE ) );
		if ( $deleted === false )
			return [ 'code' => 'sql_failure' ];
		if ( ! $deleted )
			return [ 'code' => 'stale', 'state' => null ];
		if ( ! $this->clear_cache( [ self::STATE ], $lock ) )
			return [ 'code' => 'cache_cleanup_failed' ];
		return [ 'code' => 'ok', 'state' => null ];
	}

	private function discard_locked( $wpdb, $lock, $state ) {
		$cleanup = $this->retire_previous_entries( $wpdb, $lock, $state );
		if ( $cleanup['code'] !== 'ok' )
			return $cleanup;
		$state = $cleanup['state'];
		$delete = function () use ( $wpdb, $lock, $state ) {
				$table = $lock->options_table();
				$touched = [];
				for ( $i = 0; $i < $state['step_count']; $i += Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE ) {
					$chunk = [];
					for ( $j = $i; $j < min( $state['step_count'], $i + Post_Views_Counter_Import::DESTINATION_CHUNK_SIZE ); $j++ )
						$chunk[] = 'pvc_import_entry_' . $state['import_id'] . '_' . $j;
					if ( ! $lock->owns_lock() )
						return [ 'code' => 'lock_lost' ];
					if ( ! $lock->same_site() )
						return [ 'code' => 'site_changed' ];
					$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
					if ( $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE option_name IN ({$placeholders})", $chunk ) ) === false )
						return [ 'code' => 'sql_failure' ];
					$touched = array_merge( $touched, $chunk );
				}
				if ( ! $lock->owns_lock() )
					return [ 'code' => 'lock_lost' ];
				if ( ! $lock->same_site() )
					return [ 'code' => 'site_changed' ];
				$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE option_name = %s", self::STATE ) );
				if ( $deleted === false )
					return [ 'code' => 'sql_failure' ];
				if ( $deleted === 0 )
					return [ 'code' => 'stale', 'state' => null ];
				$touched[] = self::STATE;
				return [ 'code' => 'ok', 'state' => null, 'touched' => $touched ];
		};
		if ( $state['route'] !== 'single' )
			return $this->transaction( $wpdb, $lock, $delete );
		$result = $delete();
		if ( $result['code'] !== 'ok' )
			return $result;
		if ( ! $this->clear_cache( $result['touched'], $lock ) )
			return [ 'code' => 'cache_cleanup_failed' ];
		if ( ! $lock->owns_lock() )
			return [ 'code' => 'lock_lost' ];
		unset( $result['touched'] );
		return $result;
	}

	/** Keep tuple order while combining per-entry statistics. */
	private function merge_meta_entry( &$rows, &$totals, &$compare, $entry, $limit ) {
		foreach ( $entry['rows'] as $row ) {
			if ( count( $rows ) >= $limit )
				return false;
			$rows[] = $row;
		}
		foreach ( $entry['totals_map'] as $id => $count )
			$totals[ $id ] = ( isset( $totals[ $id ] ) ? $totals[ $id ] : 0 ) + $count;
		foreach ( $entry['compare_map'] as $id => $count )
			$compare[ $id ] = isset( $compare[ $id ] ) ? max( $compare[ $id ], $count ) : $count;
		return true;
	}

	private function reader_for( $provider ) {
		if ( in_array( $provider, [ 'custom_meta_key', 'wp_postviews' ], true ) )
			return $this->importer->meta_reader();
		if ( $provider === 'page_views_count' )
			return $this->importer->page_views_count_reader();
		if ( $provider === 'statify' )
			return $this->importer->statify_reader();
		if ( $provider === 'visitor_traffic' )
			return $this->importer->visitor_traffic_reader();
		if ( $provider === 'koko_analytics' )
			return $this->importer->koko_analytics_reader();
		return $this->importer->wp_stats_manager_reader();
	}

	private function read_complete( $state ) {
		return in_array( $state['provider'], [ 'visitor_traffic', 'koko_analytics', 'page_views_count', 'statify' ], true ) ? $state['cursor']['phase'] === 'done' : $state['cursor'] >= $state['snapshot'];
	}

	/** Validate the entry before it can enter the state transaction. */
	private function validate_entry( $entry, $cursor, $progress, $phase, $lock, $typed_cursor = false, $meta = false ) {
		if ( ! is_array( $entry ) || ! isset( $entry['rows'] ) || ! is_array( $entry['rows'] ) || ! isset( $entry['summary'] ) || ! is_array( $entry['summary'] ) )
			return [ 'code' => 'invalid_entry' ];
		foreach ( $entry['rows'] as $row ) {
			if ( ! is_array( $row ) || array_keys( $row ) !== [ 'id', 'type', 'period', 'count' ] || ! is_int( $row['id'] ) || ( $meta ? $row['id'] < 0 : $row['id'] <= 0 ) || ! is_int( $row['type'] ) || $row['type'] < 0 || $row['type'] > 4 || ! is_string( $row['period'] ) || ! is_int( $row['count'] ) || $row['count'] < 0 )
				return [ 'code' => 'invalid_entry' ];
			$patterns = [ '/^[0-9]{8}$/D', '/^[0-9]{6}$/D', '/^[0-9]{6}$/D', '/^[0-9]{4}$/D', '/^total$/D' ];
			if ( ! preg_match( $patterns[ $row['type'] ], $row['period'] ) )
				return [ 'code' => 'invalid_entry' ];
		}
		foreach ( $entry['summary'] as $key => $value ) {
			if ( ! is_string( $key ) || ! is_int( $value ) || $value < 0 )
				return [ 'code' => 'invalid_entry' ];
			$sanitized = sanitize_key( $key );
			if ( ! $lock->same_site() )
				return [ 'code' => 'site_changed' ];
			if ( $sanitized !== $key )
				return [ 'code' => 'invalid_entry' ];
		}
		if ( $meta ) {
			$totals = [];
			$compare = [];
			foreach ( $entry['rows'] as $row ) {
				if ( $row['type'] !== 4 )
					return [ 'code' => 'invalid_entry' ];
				$id = $row['id'];
				$totals[ $id ] = ( isset( $totals[ $id ] ) ? $totals[ $id ] : 0 ) + $row['count'];
				$compare[ $id ] = isset( $compare[ $id ] ) ? max( $compare[ $id ], $row['count'] ) : $row['count'];
			}
			if ( ! isset( $entry['totals_map'], $entry['compare_map'] ) || $entry['totals_map'] !== $totals || $entry['compare_map'] !== $compare )
				return [ 'code' => 'invalid_entry' ];
		}
		if ( array_keys( $entry ) !== ( $meta ? [ 'rows', 'summary', 'totals_map', 'compare_map' ] : [ 'rows', 'summary' ] ) || strlen( maybe_serialize( $entry ) ) > self::MAX_ENTRY_BYTES || ! in_array( $phase, [ 'reading', 'summarized', 'ready_to_write', 'failed' ], true ) || ! is_numeric( $progress ) || ! ( is_int( $cursor ) || $cursor === null || ( $typed_cursor && is_array( $cursor ) && ( ( array_keys( $cursor ) === [ 'phase', 'target' ] && in_array( $cursor['phase'], [ 'reading', 'done' ], true ) && ( $cursor['target'] === null || is_string( $cursor['target'] ) ) ) || ( array_keys( $cursor ) === [ 'phase', 'id' ] && in_array( $cursor['phase'], [ 'total', 'daily', 'done' ], true ) && is_int( $cursor['id'] ) && $cursor['id'] >= 0 ) || ( array_keys( $cursor ) === [ 'phase', 'day', 'last', 'days_done' ] && in_array( $cursor['phase'], [ 'days', 'totals', 'done' ], true ) && is_string( $cursor['day'] ) && ( $cursor['last'] === null || is_string( $cursor['last'] ) ) && is_int( $cursor['days_done'] ) && $cursor['days_done'] >= 0 ) || ( array_keys( $cursor ) === [ 'phase', 'date', 'post_id', 'dates_done' ] && in_array( $cursor['phase'], [ 'reading', 'done' ], true ) && is_string( $cursor['date'] ) && is_int( $cursor['post_id'] ) && $cursor['post_id'] >= 0 && is_int( $cursor['dates_done'] ) && $cursor['dates_done'] >= 0 ) ) ) ) )
			return [ 'code' => 'invalid_entry' ];
		return [ 'code' => 'ok' ];
	}

	/** Read and commit a bounded batch, or commit a supplied entry for other readers. */
	public function step( $import_id, $revision, $entry = null, $cursor = null, $progress = null, $phase = 'reading', $budget = Post_Views_Counter_Import::SOURCE_BATCH_SIZE ) {
		global $wpdb;
		$lock = new Post_Views_Counter_Import_Site_Lock( $wpdb );
		if ( $entry !== null ) {
			$valid = $this->validate_entry( $entry, $cursor, $progress, $phase, $lock );
			if ( $valid['code'] !== 'ok' )
				return $valid;
		} elseif ( ! in_array( $phase, [ 'reading', 'summarized', 'ready_to_write', 'failed' ], true ) ) {
			// A source read takes only its phase from the caller; a bad one is refused before anything is read or saved.
			return [ 'code' => 'invalid_entry' ];
		}
		return $lock->run( function ( $lock ) use ( $wpdb, $import_id, $revision, $entry, $cursor, $progress, $phase, $budget ) {
			$current = $this->read_state( $wpdb, $lock );
			if ( $current['code'] !== 'ok' )
				return $current;
			$state = $current['state'];
			if ( ! $state || $state['import_id'] !== $import_id || $state['revision'] !== $revision || $state['phase'] !== 'reading' )
				return [ 'code' => 'stale', 'state' => $state ];
			if ( $entry === null ) {
				if ( ! in_array( $state['provider'], [ 'wp_stats_manager', 'visitor_traffic', 'koko_analytics', 'custom_meta_key', 'wp_postviews', 'page_views_count', 'statify' ], true ) || $state['route'] !== 'stepped' )
					return [ 'code' => 'invalid_request' ];
				if ( $state['step_count'] && $this->read_complete( $state ) )
					return [ 'code' => 'stale', 'state' => $state ];
				if ( $state['provider'] === 'statify' ) {
					// A mapping callback or engine change after Start stops the import rather than switching route.
					$destination = $wpdb->prefix . 'post_views';
					$route_ok = ! Post_Views_Counter_Import::statify_has_mapping_callbacks() && has_filter( 'pvc_import_provider_query' ) === false &&
						$this->transactional_options( $wpdb, $lock->options_table() ) && $this->transactional_options( $wpdb, $destination );
					if ( ! $lock->same_site() || ! $lock->owns_lock() || $wpdb->prefix . 'post_views' !== $destination )
						return [ 'code' => 'lock_lost' ];
					if ( ! $route_ok ) {
						$state['phase'] = 'failed';
						$state['cursor'] = null;
						$state['result'] = [ 'success' => false, 'error_code' => 'route_changed', 'message' => __( 'The import route changed. Start a new import.', 'post-views-counter' ) ];
						return $this->save_failure_locked( $wpdb, $lock, $state, false );
					}
				}
				$meta = in_array( $state['provider'], [ 'custom_meta_key', 'wp_postviews' ], true );
				$read = $meta ? $this->reader_for( $state['provider'] )->read_step( $state ) : $this->reader_for( $state['provider'] )->read_step( $state, $budget );
				if ( ! $lock->same_site() )
					return [ 'code' => 'site_changed' ];
				if ( $read['code'] === 'route_changed' ) {
					// A failed state never expires: it must not keep the Statify cursor's site path.
					$state['phase'] = 'failed';
					$state['cursor'] = null;
					$state['result'] = [ 'success' => false, 'error_code' => 'route_changed', 'message' => __( 'The import route changed. Start a new import.', 'post-views-counter' ) ];
					return $this->save_failure_locked( $wpdb, $lock, $state, false );
				}
				if ( $meta && $read['code'] === 'too_large' )
					return $this->terminal_refusal( $wpdb, $lock, $state, 'too_large' );
				if ( $read['code'] !== 'ok' )
					return $read;
				$entries = isset( $read['entries'] ) ? $read['entries'] : [ $read['entry'] ];
				$cursor = $meta ? 1 : $read['cursor'];
				$progress = in_array( $state['provider'], [ 'visitor_traffic', 'koko_analytics', 'page_views_count', 'statify' ], true ) ? $read['progress'] : ( $state['snapshot'] ? min( 1, $cursor / $state['snapshot'] ) : 1 );
				foreach ( $entries as $item ) {
					$valid = $this->validate_entry( $item, $cursor, $progress, $phase, $lock, in_array( $state['provider'], [ 'visitor_traffic', 'koko_analytics', 'page_views_count', 'statify' ], true ), $meta );
					// The reader built this entry from the source, so repeating the read would fail the same way.
					if ( $valid['code'] === 'invalid_entry' )
						return $this->invalid_entry_failure( $wpdb, $lock, $state );
					if ( $valid['code'] !== 'ok' )
						return $valid;
				}
			} else {
				$entries = [ $entry ];
			}
			$first_entry = $state['step_count'];
			$state['revision']++;
			$state['step_count'] += count( $entries );
			$state['cursor'] = $cursor;
			$state['progress'] = $progress;
			$state['phase'] = $phase;
			$state['updated_at'] = time();
			return $this->transaction( $wpdb, $lock, function () use ( $wpdb, $lock, $entries, $first_entry, $state ) {
				$table = $lock->options_table();
				$names = [];
				foreach ( $entries as $index => $item ) {
					if ( ! $lock->owns_lock() )
						return [ 'code' => 'lock_lost' ];
					if ( ! $lock->same_site() )
						return [ 'code' => 'site_changed' ];
					$name = 'pvc_import_entry_' . $state['import_id'] . '_' . ( $first_entry + $index );
					$sql = $wpdb->prepare( "INSERT INTO `{$table}` (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, maybe_serialize( $item ) );
					if ( $wpdb->query( $sql ) !== 1 )
						return [ 'code' => 'sql_failure' ];
					$names[] = $name;
				}
				$serialized = maybe_serialize( $state );
				if ( ! $lock->owns_lock() )
					return [ 'code' => 'lock_lost' ];
				if ( ! $lock->same_site() )
					return [ 'code' => 'site_changed' ];
				$sql = $wpdb->prepare( "UPDATE `{$table}` SET option_value = %s WHERE option_name = %s", $serialized, self::STATE );
				$updated = $wpdb->query( $sql );
				if ( $updated === false )
					return [ 'code' => 'sql_failure' ];
				if ( $updated === 0 ) {
					$current = $this->read_state( $wpdb, $lock );
					return $current['code'] === 'ok' ? [ 'code' => 'stale', 'state' => $current['state'] ] : $current;
				}
				return [ 'code' => 'ok', 'state' => $state, 'touched' => array_merge( [ self::STATE ], $names ) ];
			} );
		} );
	}
}
