<?php
// exit if accessed directly
if ( ! defined( 'ABSPATH' ) )
	exit;

/** Keep wpdb from replaying statements during a session-bound operation. */
class Post_Views_Counter_Protected_DB_Operation {
	private $db;
	private $connection_id;

	public function __construct( $db ) {
		$this->db = $db;
	}

	/** Run with reconnect disabled, restoring the caller's setting on exit. */
	public function run( $operation ) {
		$retries = $this->db->reconnect_retries;
		$this->db->reconnect_retries = 0;
		try {
			$this->connection_id = $this->read_connection_id();
			return $operation( $this );
		} finally {
			$this->db->reconnect_retries = $retries;
		}
	}

	// Detection requires fresh identities from the writer session; split-reader replacements are outside this claim.
	/** A missing identity is not proof that the original session survived. */
	public function same_connection() {
		if ( $this->connection_id === null || $this->connection_id === false )
			return false;

		$current = $this->read_connection_id();
		return $current !== null && $current !== false && (string) $current === (string) $this->connection_id;
	}

	private function read_connection_id() {
		if ( $this->db->query( 'SELECT CONNECTION_ID()' ) === false )
			return null;

		return $this->db->get_var();
	}
}
