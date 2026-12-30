<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

class Post_Views_Counter_Import_Provider_Custom_Meta_Key {
	private $importer;
	private $runtime;
	private $writer;

	public function __construct( $importer, $runtime, $writer ) {
		$this->importer = $importer;
		$this->runtime = $runtime;
		$this->writer = $writer;
	}

	/**
	 * Render custom meta key provider fields.
	 *
	 * @return string
	 */
	public function render_provider_custom_meta_key() {
		// get main instance
		$pvc = Post_Views_Counter();

		// get saved meta key or default
		$meta_key = isset( $pvc->options['other']['import_provider_settings']['custom_meta_key']['meta_key'] ) ? $pvc->options['other']['import_provider_settings']['custom_meta_key']['meta_key'] : 'views';

		// get provider
		$provider = $this->importer->get_provider( 'custom_meta_key' );

		// generate description
		$description = $this->runtime->generate_provider_description( $provider['supports'], 'custom_meta_key' ) . ' ' . esc_html__( 'Enter the meta key from which the views data is to be retrieved during import.', 'post-views-counter' );

		$html = '
		<div class="pvc-provider-fields">
			<input type="text" id="pvc_import_meta_key" class="regular-text" name="pvc_import_provider_inputs[meta_key]" value="' . esc_attr( $meta_key ) . '" />
			<p class="description">' . $description . '</p>
		</div>';

		return $html;
	}

	/**
	 * Sanitize custom meta key provider inputs.
	 *
	 * @param array $inputs
	 * @return array
	 */
	public function sanitize_provider_custom_meta_key( $inputs ) {
		$sanitized = [];

		if ( isset( $inputs['meta_key'] ) ) {
			$sanitized['meta_key'] = sanitize_key( $inputs['meta_key'] );
		}

		return $sanitized;
	}

	/**
	 * Analyse custom meta key provider.
	 *
	 * @global object $wpdb
	 *
	 * @param array $inputs
	 * @return array
	 */
	public function analyse_provider_custom_meta_key( $inputs ) {
		$meta_key = isset( $inputs['meta_key'] ) ? sanitize_key( $inputs['meta_key'] ) : 'views';
		$source = $this->runtime->collect_meta_source( $meta_key, 'custom_meta_key' );

		if ( $source['status'] === 'error' ) {
			if ( $source['error_code'] === 'custom_meta_key_time_limit' ) {
				return $this->runtime->source_time_limit_result( 'custom_meta_key', 'analyze' );
			}
			return [
				'count' => 0,
				'message' => __( 'The source data could not be analyzed because a database operation failed.', 'post-views-counter' ),
				'type' => 'error',
				'error_code' => $source['error_code']
			];
		}

		if ( empty( $source['rows'] ) ) {
			return [
				'count' => 0,
				'message' => sprintf( __( 'No valid views data found for %s.', 'post-views-counter' ), sprintf( __( 'meta key: %s', 'post-views-counter' ), esc_html( $meta_key ) ) )
			];
		}

		$stats = [
			'total_views' => $source['total_views'],
			'posts_processed' => count( $source['totals_map'] ),
			'source' => $this->runtime->get_provider_label( 'custom_meta_key' ),
			'additional_info' => sprintf( __( 'Meta key "%s".', 'post-views-counter' ), esc_html( $meta_key ) )
		];

		return [
			'count' => count( $source['rows'] ),
			'message' => $this->runtime->generate_import_message( $stats, 'analyze' )
		];
	}

	/**
	 * Import custom meta key provider.
	 *
	 * @global object $wpdb
	 *
	 * @param array $inputs
	 * @param string $strategy
	 * @return array
	 */
	public function import_provider_custom_meta_key( $inputs, $strategy ) {
		global $wpdb;

		$meta_key = isset( $inputs['meta_key'] ) ? sanitize_key( $inputs['meta_key'] ) : 'views';
		$this->runtime->start_import_diagnostics( 'custom_meta_key', 'source' );
		$source = $this->runtime->collect_meta_source( $meta_key, 'custom_meta_key' );

		if ( $source['status'] === 'error' ) {
			return $this->runtime->import_failure_result( 'custom_meta_key', $source['error_code'] );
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
			return $this->runtime->import_failure_result( 'custom_meta_key', 'destination_snapshot_failed' );
		}

		$destination_start = microtime( true );
		$write_result = $this->writer->execute_provider_insert_query( $sql, $strategy, 'custom_meta_key' );
		$sql = null;
		unset( $sql );
		$this->runtime->import_diagnostics['destination_elapsed_ms'] = round( ( microtime( true ) - $destination_start ) * 1000, 3 );
		$this->runtime->import_diagnostics['destination_chunks'] = $write_result['chunks'];
		if ( $write_result['status'] === 'error' ) {
			return $this->runtime->import_failure_result( 'custom_meta_key', $write_result['error_code'] );
		}

		$stats = [
			'total_views' => $source['total_views'],
			'posts_processed' => count( $source['totals_map'] ),
			'source' => $this->runtime->get_provider_label( 'custom_meta_key' ),
			'additional_info' => sprintf( __( 'Meta key "%s".', 'post-views-counter' ), esc_html( $meta_key ) )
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
