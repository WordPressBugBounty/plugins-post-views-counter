<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

/** Hold the import lock on an admitted, non-replaying writer session. */
class Post_Views_Counter_Import_Site_Lock {
	private static $running = false;
	private $db;
	private $guard;
	private $name;
	private $blog_id;
	private $options_table;

	public function __construct( $db ) {
		$this->db = $db;
		$this->blog_id = get_current_blog_id();
		$this->options_table = isset( $db->options ) ? $db->options : null;
		$this->name = 'pvc_import_' . md5( DB_NAME . ':' . $this->blog_id );
	}

	public function options_table() {
		return $this->options_table;
	}

	public function blog_id() {
		return $this->blog_id;
	}

	public function same_site() {
		return get_current_blog_id() === $this->blog_id && $this->db->options === $this->options_table;
	}

	/**
	 * Run an operation while the site lock is held. Callers must check ownership
	 * immediately before each mutation and own any transaction cleanup.
	 *
	 * @param callable $operation Operation receiving this lock.
	 * @return mixed Operation result, or an array with a refusal code.
	 */
	public function run( $operation ) {
		// A router or replacement can replay or switch writers even with retries disabled.
		if ( get_class( $this->db ) !== 'wpdb' || ( defined( 'WP_CONTENT_DIR' ) && file_exists( WP_CONTENT_DIR . '/db.php' ) ) )
			return [ 'code' => 'writer_unavailable' ];

		// Other instances must not acquire another named lock in this span either.
		if ( self::$running )
			return [ 'code' => 'lock_nested' ];

		self::$running = true;
		try {
			$guard = new Post_Views_Counter_Protected_DB_Operation( $this->db );
			$result = $guard->run( function ( $guard ) use ( $operation ) {
				$this->guard = $guard;
				$acquired = false;
				try {
					if ( ! $guard->same_connection() )
						return [ 'code' => 'connection_unavailable' ];

					$sql = $this->db->prepare( 'SELECT GET_LOCK( %s, 2 )', $this->name );
					if ( $this->db->query( $sql ) === false )
						return [ 'code' => 'lock_failed' ];
					$result = $this->db->get_var();
					if ( (string) $result === '0' )
						return [ 'code' => 'busy' ];
					if ( (string) $result !== '1' )
						return [ 'code' => 'lock_failed' ];

					$acquired = true;
					if ( ! $this->owns_lock() )
						return [ 'code' => 'lock_lost' ];
					if ( ! $this->same_site() )
						return [ 'code' => 'site_changed' ];

					$result = call_user_func( $operation, $this );
					if ( ! $this->owns_lock() )
						return [ 'code' => 'lock_lost' ];

					return $result;
				} finally {
					if ( $acquired ) {
						try {
							// Never release a lock through a replacement or unaddressable writer.
							if ( $this->same_connection() )
								$this->db->query( $this->db->prepare( 'SELECT RELEASE_LOCK( %s )', $this->name ) );
						} catch ( Throwable $error ) {
							// Cleanup must not mask the operation's original outcome.
						}
					}
					$this->guard = null;
				}
			} );
		} finally {
			self::$running = false;
		}
		return $this->same_site() ? $result : [ 'code' => 'site_changed' ];
	}

	/** Confirm the saved writer is still addressable, including during cleanup. */
	public function same_connection() {
		return $this->guard !== null && $this->guard->same_connection();
	}

	/** Confirm that this same writer session still owns the named lock. */
	public function owns_lock() {
		if ( ! $this->same_connection() )
			return false;

		$sql = $this->db->prepare( 'SELECT IS_USED_LOCK( %s ) = CONNECTION_ID()', $this->name );
		if ( $this->db->query( $sql ) === false )
			return false;

		$owned = (string) $this->db->get_var() === '1';
		return $owned && $this->guard->same_connection();
	}
}
