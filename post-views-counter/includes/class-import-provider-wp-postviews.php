<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

class Post_Views_Counter_Import_Provider_Wp_Postviews {
	private $importer;
	private $runtime;
	private $writer;

	public function __construct( $importer, $runtime, $writer ) {
		$this->importer = $importer;
		$this->runtime = $runtime;
		$this->writer = $writer;
	}

	/**
	 * Check if WP-PostViews is available.
	 *
	 * @return bool
	 */
	public function is_wp_postviews_available() {
		return function_exists( 'the_views' );
	}

	/**
	 * Render WP-PostViews provider fields.
	 *
	 * @return string
	 */
	public function render_provider_wp_postviews() {
		// get provider
		$provider = $this->importer->get_provider( 'wp_postviews' );

		// generate description
		$description = $this->runtime->generate_provider_description( $provider['supports'], 'wp_postviews' );

		$html = '
		<div class="pvc-provider-fields">
			<p class="description">' . $description . '</p>
		</div>';

		return $html;
	}

	/**
	 * Sanitize WP-PostViews provider inputs.
	 *
	 * @param array $inputs
	 * @return array
	 */
	public function sanitize_provider_wp_postviews( $inputs ) {
		// no inputs needed for WP-PostViews
		return [];
	}

	/**
	 * Analyse WP-PostViews provider.
	 *
	 * @global object $wpdb
	 *
	 * @param array $inputs
	 * @return array
	 */
	public function analyse_provider_wp_postviews( $inputs ) {
		$source = $this->runtime->collect_meta_source( 'views', 'wp_postviews' );

		if ( $source['status'] === 'error' ) {
			if ( $source['error_code'] === 'wp_postviews_time_limit' ) {
				return $this->runtime->source_time_limit_result( 'wp_postviews', 'analyze' );
			}
			return [
				'count' => 0,
				'message' => __( 'The source data could not be analyzed because a database operation failed.', 'post-views-counter' ),
				'type' => 'error',
				'error_code' => $source['error_code']
			];
		}

		if ( empty( $source['rows'] ) ) {
			// diagnostics are only initialized for imports; analysis must not
			// emit another provider's stale record
			return [
				'count' => 0,
				'message' => sprintf( __( 'No valid views data found for %s.', 'post-views-counter' ), 'WP-PostViews' )
			];
		}

		$stats = [
			'total_views' => $source['total_views'],
			'posts_processed' => count( $source['totals_map'] ),
			'source' => $this->runtime->get_provider_label( 'wp_postviews' )
		];

		return [
			'count' => count( $source['rows'] ),
			'message' => $this->runtime->generate_import_message( $stats, 'analyze' )
		];
	}

	/**
	 * Import WP-PostViews provider.
	 *
	 * @global object $wpdb
	 *
	 * @param array $inputs
	 * @param string $strategy
	 * @return array
	 */
	public function import_provider_wp_postviews( $inputs, $strategy ) {
		global $wpdb;
		$this->runtime->start_import_diagnostics( 'wp_postviews', 'source' );
		$source = $this->runtime->collect_meta_source( 'views', 'wp_postviews' );

		if ( $source['status'] === 'error' ) {
			return $this->runtime->import_failure_result( 'wp_postviews', $source['error_code'] );
		}

		if ( empty( $source['rows'] ) ) {
			$this->runtime->log_import_diagnostics();
			return [
				'success' => false,
				'message' => __( 'No valid post data found to import.', 'post-views-counter' )
			];
		}

		$sql = [];
		foreach ( $source['rows'] as $view ) {
			$post_id = (int) $view['post_id'];
			$count = (int) $view['meta_value'];

			$sql[] = $wpdb->prepare( "(%d, 4, 'total', %d)", $post_id, $count );
		}

		// the raw source rows are no longer needed once tuples are prepared
		$source['rows'] = null;
		unset( $source['rows'] );

		$tuple_count = count( $sql );
		$existing_totals = $this->writer->snapshot_existing_total_counts( $source['totals_map'], $strategy );
		if ( $existing_totals === false ) {
			$this->runtime->import_diagnostics['transaction_state'] = 'not_started';
			return $this->runtime->import_failure_result( 'wp_postviews', 'destination_snapshot_failed' );
		}

		$destination_start = microtime( true );
		$write_result = $this->writer->execute_provider_insert_query( $sql, $strategy, 'wp_postviews' );
		$sql = null;
		unset( $sql );
		$this->runtime->import_diagnostics['destination_elapsed_ms'] = round( ( microtime( true ) - $destination_start ) * 1000, 3 );
		$this->runtime->import_diagnostics['destination_chunks'] = $write_result['chunks'];
		if ( $write_result['status'] === 'error' ) {
			return $this->runtime->import_failure_result( 'wp_postviews', $write_result['error_code'] );
		}

		$stats = [
			'total_views' => $source['total_views'],
			'posts_processed' => count( $source['totals_map'] ),
			'source' => $this->runtime->get_provider_label( 'wp_postviews' )
		];

		$this->writer->apply_skip_statistics( $stats, $source['totals_map'], $strategy, $existing_totals, $source['compare_map'] );

		// this provider keeps its legacy absence of pvc_import_after_provider,
		// but stored counts changed, so PVC's own caches must be invalidated
		$this->runtime->flush_pvc_caches();

		$this->runtime->import_diagnostics['destination_rows'] = [ 'total' => $tuple_count ];
		$this->runtime->import_diagnostics['phase'] = 'complete';
		$this->runtime->log_import_diagnostics();

		return [
			'success' => true,
			'message' => $this->runtime->generate_import_message( $stats, 'import', $strategy )
		];
	}
}
