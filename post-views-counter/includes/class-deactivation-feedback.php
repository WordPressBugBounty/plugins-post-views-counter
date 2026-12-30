<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

/**
 * Post_Views_Counter_Deactivation_Feedback class.
 *
 * An optional question when a single plugin is deactivated on the Plugins
 * screen, or a warning instead when deactivating deletes data. It only
 * enhances a Deactivate link WordPress already offers and always continues
 * to that link's own address. Without the script, in bulk actions, in the
 * network admin and in WP-CLI, deactivation is unchanged.
 *
 * @class Post_Views_Counter_Deactivation_Feedback
 */
class Post_Views_Counter_Deactivation_Feedback {

	/** Nonce and AJAX action. */
	const ACTION = 'pvc_deactivation_feedback';

	/** Answer codes, in display order. */
	const REASONS = [ 'temporary', 'setup', 'numbers', 'missing', 'technical', 'switch', 'unneeded', 'other' ];

	/** Longest optional comment, in characters. */
	const COMMENT_LENGTH = 300;

	/** Time without the question after an answer, for the whole site. */
	const COOLDOWN = 30 * DAY_IN_SECONDS;

	/** @var Post_Views_Counter */
	private $pvc;

	/**
	 * Class constructor.
	 *
	 * @return void
	 */
	public function __construct() {
		$this->pvc = Post_Views_Counter();

		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'ajax_submit' ] );
	}

	/**
	 * Load the dialog on the site's Plugins screen.
	 *
	 * @param string $page Screen hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $page ) {
		if ( $page !== 'plugins.php' || is_network_admin() )
			return;

		$deletes_data = $this->deletes_data();

		// a warning about deleted data is never held back
		if ( ! $deletes_data && $this->is_quiet() )
			return;

		$plugins = [];

		foreach ( $this->get_plugins() as $plugin ) {
			if ( current_user_can( 'deactivate_plugin', $plugin['plugin'] ) )
				$plugins[$plugin['plugin']] = [ 'name' => $plugin['name'], 'removes' => $plugin['removes'], 'keeps' => $plugin['keeps'] ];
		}

		if ( empty( $plugins ) )
			return;

		wp_enqueue_script( 'pvc-micromodal', POST_VIEWS_COUNTER_URL . '/assets/micromodal/micromodal.min.js', [], '0.4.10', true );
		wp_enqueue_script( 'pvc-admin-plugins', POST_VIEWS_COUNTER_URL . '/js/admin-plugins.js', [ 'pvc-micromodal' ], $this->pvc->defaults['version'], true );
		wp_enqueue_style( 'pvc-admin-plugins', POST_VIEWS_COUNTER_URL . '/css/admin-plugins.css', [], $this->pvc->defaults['version'] );
		wp_add_inline_script( 'pvc-admin-plugins', 'var pvcArgsPlugins = ' . wp_json_encode( [
			'url'			=> admin_url( 'admin-ajax.php' ),
			'action'		=> self::ACTION,
			'nonce'			=> wp_create_nonce( self::ACTION ),
			'plugins'		=> $plugins
		] ) . ";\n", 'before' );

		add_action( 'admin_footer', [ $this, $deletes_data ? 'render_warning' : 'render_survey' ] );
	}

	/**
	 * Whether deactivation deletes data on this site.
	 *
	 * @return bool
	 */
	private function deletes_data() {
		$settings = get_option( 'post_views_counter_settings_other', [] );

		return is_array( $settings ) && ! empty( $settings['deactivation_delete'] );
	}

	/**
	 * Whether a recent answer keeps the question away.
	 *
	 * @return bool
	 */
	private function is_quiet() {
		return (int) $this->pvc->product_data->get( 'feedback.dismissed_until', 0 ) > time();
	}

	/**
	 * The plugins the dialog can describe: this one, then those of loaded
	 * extensions.
	 *
	 * @return array List of plugin, product, name, version, activation_age, removes and keeps.
	 */
	public function get_plugins() {
		$plugins = [ [
			'plugin'			=> POST_VIEWS_COUNTER_BASENAME,
			'product'			=> 'core',
			'name'				=> 'Post Views Counter',
			'version'			=> $this->pvc->defaults['version'],
			'activation_age'	=> $this->pvc->product_data->get_activation_age(),
			'removes'			=> [
				__( 'All stored view and visit counts', 'post-views-counter' ),
				__( 'Your counting, display, email and other settings', 'post-views-counter' )
			],
			'keeps'				=> ''
		] ];

		/**
		 * Filter the extensions whose Deactivate link opens the deactivation dialog.
		 *
		 * An extension describes only itself. This plugin keeps control of the
		 * link, permissions, wording of the question and what an answer holds.
		 * An entry that does not say what its deactivation deletes is ignored,
		 * and that extension's link stays as WordPress renders it.
		 *
		 * Each entry is an array with these fields:
		 * - plugin (string, required): plugin basename.
		 * - product (string, required): short product key.
		 * - name (string, required): plugin name.
		 * - version (string, required): plugin version.
		 * - activated_at (int or null): Unix time of its first activation here.
		 * - removes (list of strings, required): what deactivation deletes while
		 *   Delete on Deactivation is on.
		 * - keeps (string): what stays then.
		 *
		 * @since 1.9.0
		 *
		 * @param array $extensions Entries, initially empty.
		 */
		$extensions = apply_filters( 'pvc_deactivation_feedback_plugins', [] );

		foreach ( is_array( $extensions ) ? $extensions : [] as $extension ) {
			$extension = $this->validate_extension( $extension );

			if ( $extension !== null && ! in_array( $extension['plugin'], array_column( $plugins, 'plugin' ), true ) )
				$plugins[] = $extension;
		}

		return $plugins;
	}

	/**
	 * Validate an extension's entry into a fresh array.
	 *
	 * @param mixed $extension Entry.
	 * @return array|null
	 */
	private function validate_extension( $extension ) {
		if ( ! is_array( $extension ) )
			return null;

		foreach ( [ 'plugin', 'product', 'name', 'version' ] as $field ) {
			if ( ! isset( $extension[$field] ) || ! is_string( $extension[$field] ) || $extension[$field] === '' )
				return null;
		}

		$removes = isset( $extension['removes'] ) && is_array( $extension['removes'] ) ? array_values( array_filter( $extension['removes'], 'is_string' ) ) : [];
		$product = sanitize_key( $extension['product'] );

		if ( empty( $removes ) || in_array( $product, [ '', 'core' ], true ) )
			return null;

		return [
			'plugin'			=> $extension['plugin'],
			'product'			=> $product,
			'name'				=> $extension['name'],
			'version'			=> $extension['version'],
			'activation_age'	=> Post_Views_Counter_Product_Data::get_age_group( isset( $extension['activated_at'] ) ? $extension['activated_at'] : null ),
			'removes'			=> $removes,
			'keeps'				=> isset( $extension['keeps'] ) && is_string( $extension['keeps'] ) ? $extension['keeps'] : ''
		];
	}

	/**
	 * The answers with their labels and the optional comment's label.
	 *
	 * @return array Label and comment label keyed by code.
	 */
	private function get_reasons() {
		$comment = __( 'Anything you would like to add?', 'post-views-counter' );

		return [
			'temporary'	=> [ __( 'I’m troubleshooting temporarily', 'post-views-counter' ), $comment ],
			'setup'		=> [ __( 'I couldn’t get views to count', 'post-views-counter' ), __( 'What did you try?', 'post-views-counter' ) ],
			'numbers'	=> [ __( 'The numbers didn’t look right', 'post-views-counter' ), __( 'What did you compare the numbers with?', 'post-views-counter' ) ],
			'missing'	=> [ __( 'A feature I needed was missing', 'post-views-counter' ), __( 'What were you trying to do?', 'post-views-counter' ) ],
			'technical'	=> [ __( 'My site slowed down or something broke', 'post-views-counter' ), $comment ],
			'switch'	=> [ __( 'I’m switching plugins', 'post-views-counter' ), __( 'What are you switching to, and why?', 'post-views-counter' ) ],
			'unneeded'	=> [ __( 'I no longer need it', 'post-views-counter' ), $comment ],
			'other'		=> [ __( 'Other', 'post-views-counter' ), $comment ]
		];
	}

	/**
	 * Print the question. The script fills in the plugin's name.
	 *
	 * @return void
	 */
	public function render_survey() {
		/* translators: %s: plugin name */
		$title = __( 'Why are you deactivating %s?', 'post-views-counter' );
		?>
		<div id="pvc-deactivation" class="pvc-deactivation" aria-hidden="true">
			<div class="pvc-deactivation-overlay">
				<form class="pvc-deactivation-dialog" data-error="<?php esc_attr_e( 'Choose a reason first, or use Skip & deactivate.', 'post-views-counter' ); ?>" role="dialog" aria-modal="true" aria-labelledby="pvc-deactivation-title" aria-describedby="pvc-deactivation-lead" tabindex="-1">
					<fieldset aria-describedby="pvc-deactivation-lead">
						<legend id="pvc-deactivation-title" data-title="<?php echo esc_attr( $title ); ?>"></legend>
						<p id="pvc-deactivation-lead" class="pvc-deactivation-lead"><?php esc_html_e( 'If you have a moment, choose the main reason. It helps us improve the plugin.', 'post-views-counter' ); ?></p>
						<?php foreach ( $this->get_reasons() as $code => $labels ) : ?>
							<label><input type="radio" name="reason" value="<?php echo esc_attr( $code ); ?>" data-comment="<?php echo esc_attr( $labels[1] ); ?>" /> <?php echo esc_html( $labels[0] ); ?></label>
						<?php endforeach; ?>
					</fieldset>
					<div class="pvc-deactivation-comment" hidden>
						<label for="pvc-deactivation-comment"></label>
						<textarea id="pvc-deactivation-comment" rows="2" maxlength="<?php echo (int) self::COMMENT_LENGTH; ?>" aria-describedby="pvc-deactivation-comment-help"></textarea>
						<p id="pvc-deactivation-comment-help" class="description"><?php esc_html_e( 'Optional. A few words help us understand what went wrong and what to improve first.', 'post-views-counter' ); ?></p>
					</div>
					<p class="pvc-deactivation-error" role="alert"></p>
					<p class="pvc-deactivation-actions">
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Send & deactivate', 'post-views-counter' ); ?></button>
						<button type="button" class="button" data-deactivate><?php esc_html_e( 'Skip & deactivate', 'post-views-counter' ); ?></button>
						<button type="button" class="button-link" data-micromodal-close><?php esc_html_e( 'Cancel', 'post-views-counter' ); ?></button>
					</p>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Print the warning shown while deactivation deletes data. The script
	 * fills in what the chosen plugin deletes.
	 *
	 * @return void
	 */
	public function render_warning() {
		/* translators: %s: plugin name */
		$title = __( 'Deactivating %s will delete data', 'post-views-counter' );
		?>
		<div id="pvc-deactivation" class="pvc-deactivation" aria-hidden="true">
			<div class="pvc-deactivation-overlay">
				<div class="pvc-deactivation-dialog" role="alertdialog" aria-modal="true" aria-labelledby="pvc-deactivation-title" aria-describedby="pvc-deactivation-text">
					<h2 id="pvc-deactivation-title" data-title="<?php echo esc_attr( $title ); ?>"></h2>
					<div id="pvc-deactivation-text">
						<p><?php esc_html_e( 'Delete on Deactivation is on. If you continue, this is permanently deleted from this site:', 'post-views-counter' ); ?></p>
						<ul class="pvc-deactivation-removes"></ul>
						<p class="pvc-deactivation-keeps" hidden></p>
					</div>
					<p><a href="<?php echo esc_url( $this->pvc->settings->status->get_tab_url( 'other' ) . '#pvc-section-post-views-counter-other-management' ); ?>"><?php esc_html_e( 'Change this setting', 'post-views-counter' ); ?></a></p>
					<p class="pvc-deactivation-actions">
						<button type="button" class="button button-primary" data-micromodal-close><?php esc_html_e( 'Cancel', 'post-views-counter' ); ?></button>
						<button type="button" class="button pvc-deactivation-delete" data-deactivate><?php esc_html_e( 'Delete data & deactivate', 'post-views-counter' ); ?></button>
					</p>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Check an answer and build what it may hold: nothing else about the site
	 * is included.
	 *
	 * @param array $input Unslashed request fields: plugin, reason and comment.
	 * @return array|null Null when the answer is not accepted.
	 */
	public function get_submission( $input ) {
		$basename = isset( $input['plugin'] ) && is_string( $input['plugin'] ) ? $input['plugin'] : '';
		$reason = isset( $input['reason'] ) && is_string( $input['reason'] ) ? $input['reason'] : '';
		$comment = isset( $input['comment'] ) && is_string( $input['comment'] ) ? $input['comment'] : '';

		if ( ! in_array( $reason, self::REASONS, true ) || $this->deletes_data() )
			return null;

		foreach ( $this->get_plugins() as $plugin ) {
			if ( $plugin['plugin'] !== $basename || ! current_user_can( 'deactivate_plugin', $basename ) )
				continue;

			return [
				'product'			=> $plugin['product'],
				'product_version'	=> $plugin['version'],
				'activation_age'	=> $plugin['activation_age'],
				'reason'			=> $reason,
				'comment'			=> mb_substr( sanitize_textarea_field( $comment ), 0, self::COMMENT_LENGTH )
			];
		}

		return null;
	}

	/**
	 * Accept an answer, keep the question away for a while and send the answer
	 * once. Deactivation goes on whether or not it arrives.
	 *
	 * @param array $input Unslashed request fields.
	 * @return bool Whether the answer was accepted.
	 */
	public function submit( $input ) {
		$submission = $this->get_submission( $input );

		if ( $submission === null )
			return false;

		$this->pvc->product_data->set( [ 'feedback.dismissed_until' => time() + self::COOLDOWN ] );
		Post_Views_Counter_Usage_Report::send_feedback( $submission );

		return true;
	}

	/**
	 * Handle Send. The page continues to the original link whatever this
	 * answers, unless deletion was turned on after it was opened: it then
	 * reloads, so that the warning can show.
	 *
	 * @return void
	 */
	public function ajax_submit() {
		if ( ! check_ajax_referer( self::ACTION, 'nonce', false ) )
			wp_send_json_error( null, 403 );

		if ( $this->deletes_data() )
			wp_send_json_error( null, 409 );

		if ( ! $this->submit( wp_unslash( $_POST ) ) )
			wp_send_json_error( null, 400 );

		wp_send_json_success();
	}
}
