<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

/**
 * Post_Views_Counter_Settings_Other class.
 *
 * @class Post_Views_Counter_Settings_Other
 */
class Post_Views_Counter_Settings_Other {

	private $pvc;
	private $settings;

	/**
	 * Class constructor.
	 *
	 * @param Post_Views_Counter_Settings $settings
	 * @return void
	 */
	public function __construct( $settings = null ) {
		$this->pvc = Post_Views_Counter();
		$this->settings = $settings;
	}

	/**
	 * Get sections for other tab.
	 *
	 * @return array
	 */
	public function get_sections() {
		return [
			'post_views_counter_other_status' => [
				'tab'      => 'other',
				'title'    => __( 'License', 'post-views-counter' ),
				'callback' => [ $this, 'section_other_status' ]
			],
			'post_views_counter_other_import' => [
				'tab'      => 'other',
				'title'    => __( 'Data Import', 'post-views-counter' ),
				'callback' => [ $this, 'section_other_import' ]
			],
			'post_views_counter_other_usage' => [
				'tab'      => 'other',
				'title'    => __( 'Usage Data', 'post-views-counter' ),
				'callback' => [ $this, 'section_other_usage' ]
			],
			'post_views_counter_other_management' => [
				'tab'      => 'other',
				'title'    => __( 'Data Removal', 'post-views-counter' ),
				'callback' => [ $this, 'section_other_management' ]
			]
		];
	}

	/**
	 * Get fields for other tab.
	 *
	 * @return array
	 */
	public function get_fields() {
		return [
			'license' => [
				'tab'			=> 'other',
				'title'			=> __( 'License Key', 'post-views-counter' ),
				'section'		=> 'post_views_counter_other_status',
				'disabled'		=> true,
				'value'			=> $this->pvc->options['other']['license'],
				'type'			=> 'input',
				'description'	=> sprintf( __( 'Enter your %s license key (requires Pro version to be installed and active).', 'post-views-counter' ), '<a href="' . esc_url( $this->pvc->get_postviewscounter_url( '/upgrade/', 'link', 'license', 'license-field-pro-link', 'free' ) ) . '" target="_blank">Post Views Counter Pro</a>' ),
				'subclass'		=> 'regular-text',
				'validate'		=> [ $this, 'validate_license' ],
				'append'		=> '<span class="pvc-status-icon"></span>'
			],
			'import_from' => [
				'tab'			=> 'other',
				'title'			=> __( 'Import From', 'post-views-counter' ),
				'section'		=> 'post_views_counter_other_import',
				'type'			=> 'custom',
				'skip_saving'	=> true,
				'callback'		=> [ $this, 'setting_import_from' ]
			],
			'import_strategy' => [
				'tab'			=> 'other',
				'title'			=> __( 'Import Strategy', 'post-views-counter' ),
				'section'		=> 'post_views_counter_other_import',
				'type'			=> 'custom',
				'skip_saving'	=> true,
				'callback'		=> [ $this, 'setting_import_strategy' ]
			],
			'import_actions' => [
				'tab'			=> 'other',
				'title'			=> '',
				'section'		=> 'post_views_counter_other_import',
				'type'			=> 'custom',
				'description'	=> __( 'Click Analyse Views to check how many views are available for import, or Import Views to begin the import process.', 'post-views-counter' ),
				'skip_saving'	=> true,
				'callback'		=> [ $this, 'setting_import_actions' ]
			],
			'usage_tracking' => [
				'tab'			=> 'other',
				'title'			=> __( 'Anonymous Usage Data', 'post-views-counter' ),
				'section'		=> 'post_views_counter_other_usage',
				'type'			=> 'boolean',
				'description'	=> __( 'Includes your configuration, site type (single site or multisite), installed plugins (active and inactive), approximate time since activation, content counts and total Views and Visits. Counting works either way.', 'post-views-counter' ),
				'label'			=> __( 'Share anonymous usage data once a month.', 'post-views-counter' ),
				// anyone who may save it can turn it off
				'disabled'		=> empty( $this->pvc->options['other']['usage_tracking'] ) && ! Post_Views_Counter_Usage_Report::can_turn_on()
			],
			'delete_views' => [
				'tab'			=> 'other',
				'title'			=> __( 'Delete Views', 'post-views-counter' ),
				'section'		=> 'post_views_counter_other_management',
				'type'			=> 'custom',
				'description'	=> __( 'Delete ALL the existing post views data. Note that this is an irreversible process!', 'post-views-counter' ),
				'skip_saving'	=> true,
				'callback'		=> [ $this, 'setting_delete_views' ]
			],
			'deactivation_delete' => [
				'tab'			=> 'other',
				'title'			=> __( 'Delete on Deactivation', 'post-views-counter' ),
				'section'		=> 'post_views_counter_other_management',
				'type'			=> 'boolean',
				'description'	=> __( 'When enabled, deactivating the plugin will delete all plugin data from the database, including all content view counts.', 'post-views-counter' ),
				'label'			=> __( 'Delete all plugin data on deactivation.', 'post-views-counter' )
			]
		];
	}

	/**
	 * Validate license.
	 *
	 * @param array $input
	 * @param array $field
	 * @return array
	 */
	public function validate_license( $input, $field ) {
		// save value from database
		return $field['value'];
	}

	/**
	 * Explain the requirements of unavailable built-in sources.
	 *
	 * @param string $slug Provider slug.
	 * @return string Empty for sources using the generic message.
	 */
	private function import_unavailable_reason( $slug ) {
		if ( $slug === 'wp_postviews' ) {
			/* translators: %s: import source plugin name. */
			return __( 'Activate %s to import its view counts.', 'post-views-counter' );
		}

		if ( $slug === 'statify' ) {
			/* translators: %s: import source plugin name. */
			return __( 'Importing from %s requires the plugin to be active and its database table to be available.', 'post-views-counter' );
		}

		if ( $slug === 'wp_stats_manager' && is_multisite() ) {
			/* translators: %s: import source plugin name. */
			return __( '%s imports are available only on single-site installations.', 'post-views-counter' );
		}

		if ( $slug === 'visitor_traffic' && is_multisite() ) {
			global $wpdb;
			$previous = $wpdb->suppress_errors( true );
			$columns = $wpdb->get_col( 'SHOW COLUMNS FROM `ahc_hits`' );
			$wpdb->suppress_errors( $previous );
			if ( ! empty( $columns ) && ! in_array( 'site_id', $columns, true ) ) {
				/* translators: %s: import source plugin name. */
				return __( "%s's tables were created for a single site and cannot be imported on a multisite network.", 'post-views-counter' );
			}
		}

		if ( in_array( $slug, [ 'page_views_count', 'koko_analytics', 'visitor_traffic', 'wp_stats_manager' ], true ) ) {
			/* translators: %s: import source plugin name. */
			return __( 'One or more database tables required to import from %s are missing or inaccessible.', 'post-views-counter' );
		}

		return '';
	}

	/**
	 * Setting: import from.
	 *
	 * @return string
	 */
	public function setting_import_from() {
		$this->pvc->import->steps()->expire();
		// get all providers (not just available ones)
		$all_providers = $this->pvc->import->get_all_providers();

		// get currently selected provider
		$selected_provider = isset( $this->pvc->options['other']['import_provider_settings']['provider'] ) ? $this->pvc->options['other']['import_provider_settings']['provider'] : 'custom_meta_key';

		// if selected provider is not available, fallback to custom_meta_key
		if ( isset( $all_providers[$selected_provider] ) ) {
			$is_selected_available = isset( $all_providers[$selected_provider]['is_available'] ) && is_callable( $all_providers[$selected_provider]['is_available'] ) && call_user_func( $all_providers[$selected_provider]['is_available'] );
			if ( ! $is_selected_available ) {
				$selected_provider = 'custom_meta_key';
			}
		}

		$html = '<div class="pvc-import-provider-selection">';
		$html .= '<div class="pvc-field-group pvc-radio-group">';
		$unavailable = [];

		foreach ( $all_providers as $slug => $provider ) {
			$is_available = isset( $provider['is_available'] ) && is_callable( $provider['is_available'] ) && call_user_func( $provider['is_available'] );
			$label = isset( $provider['label'] ) && is_string( $provider['label'] ) ? $provider['label'] : $slug;
			$is_checked = ( $selected_provider === $slug );
			$disabled_attr = '';
			$label_attr = '';
			if ( ! $is_available ) {
				$reason = $this->import_unavailable_reason( $slug );
				/* translators: %s: import source plugin name. */
				$tooltip = sprintf( $reason ?: __( '%s is not currently available. Please install and activate the required plugin.', 'post-views-counter' ), $label );
				$label_attr = ' class="pvc-disabled" title="' . esc_attr( $tooltip ) . '"';
				$description_id = 'pvc-import-unavailable-' . $slug;
				$disabled_attr = ' disabled="disabled" aria-describedby="' . esc_attr( $description_id ) . '"';
				/* translators: %s: import source plugin name. */
				$description = $reason ?: __( '%s is not available. Please install and activate the required plugin to use this import source.', 'post-views-counter' );
				$unavailable[ $slug ] = '<p hidden id="' . esc_attr( $description_id ) . '" class="description pvc-provider-unavailable">' . sprintf( esc_html( $description ), '<strong>' . esc_html( $label ) . '</strong>' ) . '</p>';
			}

			$html .= '
			<label' . $label_attr . '>
				<input type="radio" id="pvc-other-import-from-' . esc_attr( $slug ) . '" name="pvc_import_provider" value="' . esc_attr( $slug ) . '" ' . checked( $is_checked, true, false ) . $disabled_attr . ' />
				' . esc_html( $label ) . '
			</label>';
		}

		$html .= '</div>';
		$html .= '<p class="description">' . esc_html__( 'Choose a data source to import existing view counts from.', 'post-views-counter' ) . '</p>';

		$html .= '</div><div class="pvc-import-provider-fields">';

		foreach ( $all_providers as $slug => $provider ) {
			$provider_html = $unavailable[ $slug ] ?? '';
			if ( ! isset( $unavailable[ $slug ] ) && isset( $provider['render'] ) && is_callable( $provider['render'] ) ) {
				$provider_html = call_user_func( $provider['render'] );
			}

			$logic = [ [ 'field' => 'pvc-other-import-from', 'operator' => 'is', 'value' => $slug, 'container' => 'self' ] ];

			$html .= '
			<div class="pvc-provider-content pvc-provider-' . esc_attr( $slug ) . '" data-pvc-logic="' . esc_attr( wp_json_encode( $logic ) ) . '" data-pvc-animation="slide">
				' . $provider_html . '
			</div>';
		}

		$html .= '</div>';

		return $html;
	}

	/**
	 * Setting: import strategy.
	 *
	 * @return string
	 */
	public function setting_import_strategy() {
		// get import strategy
		$import_strategy = isset( $this->pvc->options['other']['import_provider_settings']['strategy'] ) ? $this->pvc->import->normalize_strategy( $this->pvc->options['other']['import_provider_settings']['strategy'] ) : $this->pvc->import->get_default_strategy();
		$strategies = $this->pvc->import->get_import_strategies();

		$html = '<div class="pvc-field-group pvc-radio-group">';

		foreach ( $strategies as $slug => $strategy ) {
			$label = isset( $strategy['label'] ) ? $strategy['label'] : ucwords( str_replace( '_', ' ', $slug ) );
			$description = isset( $strategy['description'] ) ? $strategy['description'] : '';
			$is_enabled = $this->pvc->import->is_strategy_enabled( $slug );
			$input_id = 'pvc-other-import-strategy-' . $slug;
			$is_pro = ! empty( $strategy['pro_only'] );
			$pro_unavailable = $is_pro && ! $is_enabled;

			if ( $slug === $import_strategy ) {
				$current_description = $description;
			}

			$label_classes = [ 'pvc-import-strategy-option' ];
			if ( $pro_unavailable ) {
				$label_classes[] = 'pvc-pro';
				$label_classes[] = 'pvc-disabled';
			} elseif ( ! $is_enabled ) {
				$label_classes[] = 'pvc-disabled';
			}

			$html .= '<label for="' . esc_attr( $input_id ) . '" class="' . esc_attr( implode( ' ', $label_classes ) ) . '" data-description="' . esc_attr( $description ) . '">
				<input type="radio" id="' . esc_attr( $input_id ) . '" name="pvc_import_strategy" value="' . esc_attr( $slug ) . '" ' . checked( $import_strategy, $slug, false ) . ' ' . disabled( ! $is_enabled, true, false ) . ' />
				' . esc_html( $label );

			$html .= '</label>';
		}

		$html .= '</div>';

		$html .= '</div>';

		$html .= '<p class="description">' . esc_html__( 'Choose how to handle existing view counts when importing.', 'post-views-counter' ) . '</p>';

		$html .= '<div class="pvc-provider-fields pvc-import-strategy-details">';

		foreach ( $strategies as $slug => $strategy ) {
			$description = isset( $strategy['description'] ) ? $strategy['description'] : '';
			$is_active = ( $slug === $import_strategy );

			$logic = [ [ 'field' => 'pvc-other-import-strategy', 'operator' => 'is', 'value' => $slug, 'container' => 'self' ] ];
			$html .= '<div class="pvc-strategy-content pvc-strategy-' . esc_attr( $slug ) . '" data-pvc-logic="' . esc_attr( wp_json_encode( $logic ) ) . '" data-pvc-animation="slide">
				<p class="description">' . esc_html( $description ) . '</p>
			</div>';
		} 

		$html .= '</div>';

		return $html;
	}

	/**
	 * Setting: import actions.
	 *
	 * @return string
	 */
	public function setting_import_actions() {
		$html = '<div class="pvc-field-group pvc-buttons-group pvc-import-actions">
			<input type="submit" class="button outline" name="post_views_counter_analyse_views" value="' . esc_attr__( 'Analyse Views', 'post-views-counter' ) . '" />
			<input type="submit" class="button outline" name="post_views_counter_import_views" value="' . esc_attr__( 'Import Views', 'post-views-counter' ) . '" />
		</div>';

		return $html;
	}

	/**
	 * Setting: delete views.
	 *
	 * @return string
	 */
	public function setting_delete_views() {
		$html = '
		<input type="submit" class="button outline" name="post_views_counter_reset_views" value="' . esc_attr__( 'Delete Views', 'post-views-counter' ) . '" />';

		return $html;
	}

	/**
	 * Section description: other - status.
	 *
	 * @return void
	 */
	public function section_other_status() {
		echo '<p class="description">' . esc_html__( 'A license key enables updates and support for Post Views Counter Pro. Counting does not depend on it.', 'post-views-counter' ) . '</p>';

		// render plugin status rows
		$rows = $this->get_plugin_status_rows();

		echo '<table class="form-table pvc-status-table"><tbody>'; 
		foreach ( (array) $rows as $row ) {
			$label = isset( $row['label'] ) ? $row['label'] : '';
			$value = isset( $row['value'] ) ? $row['value'] : '';
			$active = isset( $row['active'] ) ? (bool) $row['active'] : null;
			$tables = isset( $row['tables'] ) ? $row['tables'] : null;
			$actions = isset( $row['actions'] ) && is_array( $row['actions'] ) ? $row['actions'] : [];

			echo '<tr>';
				echo '<th scope="row">' . esc_html( $label ) . '</th>';
				echo '<td>';

			// handle tables structure with individual badges
			if ( is_array( $tables ) && ! empty( $tables ) ) {
				foreach ( $tables as $table ) {
					$table_name = isset( $table['name'] ) ? esc_html( $table['name'] ) : '';
					$table_label = isset( $table['label'] ) ? esc_html( $table['label'] ) : $table_name;
					$table_exists = isset( $table['exists'] ) ? (bool) $table['exists'] : false;

					echo '<p>';
					echo $table_label;
					if ( $table_exists ) {
						echo ' <span class="pvc-status pvc-status-active">&#10003;</span>';
					} else {
						echo ' <span class="pvc-status pvc-status-missing">&#10007;</span>';
					}
					echo '</p>';
				}
			// handle lines array
			} elseif ( isset( $row['lines'] ) && is_array( $row['lines'] ) ) {
				foreach ( $row['lines'] as $line ) {
					echo '<p>' . wp_kses( $line, [ 'span' => [ 'class' => [] ] ] ) . '</p>';
				}
			// handle boolean active status
			} elseif ( $active === true ) {
				 echo '<span class="pvc-status pvc-status-active">&#10003; ' . esc_html__( 'Active', 'post-views-counter' ) . '</span>';
			} elseif ( $active === false ) {
				 echo '<span class="pvc-status pvc-status-missing">&#10007; ' . esc_html__( 'Not Detected', 'post-views-counter' ) . '</span>';
			// handle plain text value
			} else {
				echo wp_kses( $value, [ 'br' => [] ] );
			}

			foreach ( $actions as $action ) {
				if ( ! is_array( $action ) )
					continue;

				$action_label = isset( $action['label'] ) && is_scalar( $action['label'] ) ? trim( (string) $action['label'] ) : '';
				$action_href = isset( $action['href'] ) && is_scalar( $action['href'] ) ? esc_url( (string) $action['href'] ) : '';

				if ( $action_label === '' || $action_href === '' )
					continue;

				$action_classes = isset( $action['class'] ) && is_string( $action['class'] ) ? preg_split( '/\s+/', trim( $action['class'] ) ) : [];
				$action_classes = array_values( array_unique( array_filter( array_map( 'sanitize_html_class', $action_classes ) ) ) );

				echo '<p><a href="' . $action_href . '"' . ( ! empty( $action_classes ) ? ' class="' . esc_attr( implode( ' ', $action_classes ) ) . '"' : '' ) . '>' . esc_html( $action_label ) . '</a></p>';
			}

			echo '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Prepare an array with plugin status rows.
	 *
	 * Rows should be associative arrays with: label, value (string), optional active (bool),
	 * and optional actions (arrays containing label, href, and class) keys.
	 * The returned rows will be filtered by 'pvc_plugin_status_rows' which allows extensions to add/modify rows.
	 * The list starts empty: versions, tables and Visits readiness are on the Status tab.
	 *
	 * @return array
	 */
	protected function get_plugin_status_rows() {
		$rows = [];

		/**
		 * Filter the plugin status rows.
		 *
		 * Allows extensions to add or modify status rows displayed in the settings page.
		 *
		 * @since 1.5.9
		 * @param array $rows Status rows
		 * @param Post_Views_Counter_Settings $this Instance of settings class
		 */
		$rows = apply_filters( 'pvc_plugin_status_rows', $rows, $this->settings );

		return $rows;
	}

	/**
	 * Get database tables for status display.
	 *
	 * Collects table definitions via filter, validates that table names contain 'post_views',
	 * checks actual existence in database, and returns formatted array.
	 *
	 * @return array
	 */
	protected function get_plugin_status_tables( $report_failures = false ) {
		global $wpdb;

		/**
		 * Filter the database tables to check for plugin status.
		 *
		 * @since 1.5.9
		 * @param array $table_definitions Array of table definitions
		 * @param Post_Views_Counter_Settings $this Instance of settings class
		 */
		$table_definitions = apply_filters( 'pvc_plugin_status_tables', [], $this->settings );

		if ( empty( $table_definitions ) || ! is_array( $table_definitions ) ) {
			return [];
		}

		$validated_tables = [];

		foreach ( $table_definitions as $table_def ) {
			// validate structure
			if ( ! is_array( $table_def ) || empty( $table_def['name'] ) ) {
				continue;
			}

			$table_name = sanitize_key( $table_def['name'] );

			// security: only allow tables with 'post_views' in the name
			if ( strpos( $table_name, 'post_views' ) === false ) {
				continue;
			}

			// check if table exists; when failures are reported, a failed
			// check is null, never a missing table
			$full_table_name = $wpdb->prefix . $table_name;
			$sql = $wpdb->prepare( "SHOW TABLES LIKE %s", $full_table_name );

			if ( $report_failures ) {
				$check = Post_Views_Counter_Visits_Query::run_read( $sql );
				$exists = $check['success'] ? ! empty( $check['rows'] ) : null;
			} else
				$exists = (bool) $wpdb->get_var( $sql );

			// use provided label or fallback to table name
			$label = ! empty( $table_def['label'] ) ? $table_def['label'] : $table_name;

			$validated_tables[] = [
				'name' => $table_name,
				'label' => $label,
				'exists' => $exists
			];
		}

		return $validated_tables;
	}

	/**
	 * Get the plugin tables for the Status tab: the result of
	 * get_plugin_status_tables(), whose filter keeps its shape and location,
	 * with a failed existence check as null rather than a missing table.
	 *
	 * @since 1.8.2
	 *
	 * @return array
	 */
	public function get_status_tables() {
		return $this->get_plugin_status_tables( true );
	}

	/**
	 * Section description: other - data import.
	 *
	 * @return void
	 */
	public function section_other_import() {
		echo '<p class="description">' . esc_html__( 'Import view counts when migrating from custom meta key or other analytics plugins.', 'post-views-counter' ) . '</p>';
	}

	/**
	 * Section description: other - usage data.
	 *
	 * @return void
	 */
	public function section_other_usage() {
		echo '<p class="description">' . esc_html__( 'Help us test common setups by sharing how this site uses the plugin.', 'post-views-counter' ) . '</p>';
	}

	/**
	 * Section description: other - admin & cleanup.
	 *
	 * @return void
	 */
	public function section_other_management() {
		echo '<p class="description">' . esc_html__( 'Choose what happens to stored view data on uninstall, and manage other removal-related tools.', 'post-views-counter' ) . '</p>';
	}
}
