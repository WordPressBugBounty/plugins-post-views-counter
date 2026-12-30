<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

/** Read meta rows once, preserving the database's returned order. */
class Post_Views_Counter_Import_Meta_Reader {
	private $runtime;

	public function __construct( $runtime ) {
		$this->runtime = $runtime;
	}

	public function read_step( $state ) {
		$key = $state['provider'] === 'wp_postviews' ? 'views' : ( isset( $state['inputs']['meta_key'] ) ? sanitize_key( $state['inputs']['meta_key'] ) : 'views' );
		$count = $this->runtime->count_meta_source( $key );
		if ( $count['status'] === 'error' )
			return [ 'code' => $count['error_code'] ];
		if ( $count['count'] > Post_Views_Counter_Import_Runtime::stepped_terminal_limit() )
			return [ 'code' => 'too_large' ];
		$source = $this->runtime->collect_meta_source( $key, $state['provider'] );
		if ( $source['status'] === 'error' )
			return [ 'code' => $source['error_code'] ];
		$entries = [];
		$entry = [ 'rows' => [], 'summary' => [], 'totals_map' => [], 'compare_map' => [] ];
		foreach ( $source['rows'] as $row ) {
			$id = (int) $row['post_id'];
			$count = (int) $row['meta_value'];
			$entry['rows'][] = [ 'id' => $id, 'type' => 4, 'period' => 'total', 'count' => $count ];
			$entry['totals_map'][ $id ] = ( isset( $entry['totals_map'][ $id ] ) ? $entry['totals_map'][ $id ] : 0 ) + $count;
			$entry['compare_map'][ $id ] = isset( $entry['compare_map'][ $id ] ) ? max( $entry['compare_map'][ $id ], $count ) : $count;
			// Bound each option independently, including its per-entry statistics.
			if ( count( $entry['rows'] ) === 1000 ) {
				$entries[] = $entry;
				$entry = [ 'rows' => [], 'summary' => [], 'totals_map' => [], 'compare_map' => [] ];
			}
		}
		if ( $entry['rows'] || ! $entries )
			$entries[] = $entry;
		return [ 'code' => 'ok', 'entries' => $entries ];
	}

	public function analysis_result( $rows, $totals, $state ) {
		$key = isset( $state['inputs']['meta_key'] ) ? sanitize_key( $state['inputs']['meta_key'] ) : 'views';
		if ( ! $rows ) {
			$label = $state['provider'] === 'wp_postviews' ? 'WP-PostViews' : sprintf( __( 'meta key: %s', 'post-views-counter' ), esc_html( $key ) );
			return [ 'count' => 0, 'message' => sprintf( __( 'No valid views data found for %s.', 'post-views-counter' ), $label ) ];
		}
		$stats = [ 'total_views' => array_sum( $totals ), 'posts_processed' => count( $totals ), 'source' => $this->runtime->get_provider_label( $state['provider'] ) ];
		if ( $state['provider'] === 'custom_meta_key' )
			$stats['additional_info'] = sprintf( __( 'Meta key "%s".', 'post-views-counter' ), esc_html( $key ) );
		return [ 'count' => count( $rows ), 'message' => $this->runtime->generate_import_message( $stats, 'analyze' ) ];
	}
}
