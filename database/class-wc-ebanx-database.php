<?php

require_once ABSPATH . 'wp-admin/includes/upgrade.php';

/**
 * Class WC_EBANX_Database
 */
class WC_EBANX_Database {
	/**
	 * Table names.
	 *
	 * @return array
	 */
	public static function tables() {
		global $wpdb;

		return [
			'logs' => $wpdb->prefix . 'ebanx_logs',
		];
	}

	/**
	 * Migrate tables.
	 */
	public static function migrate() {
		self::create_log_table();
		self::update_log_table();
	}

	/**
	 * Creates table used to store logs.
	 */
	private static function create_log_table() {
		global $wpdb;

		$table_name      = self::tables()['logs'];
		$charset_collate = $wpdb->get_charset_collate();

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) ) {
			return;
		}

		$sql = "CREATE TABLE $table_name (
			id int NOT NULL AUTO_INCREMENT,
			time datetime NOT NULL,
			integration_key varchar(150) DEFAULT NULL,
			event varchar(150) NOT NULL,
			log blob NOT NULL,
			UNIQUE KEY id (id)
		) $charset_collate";

		dbDelta( $sql );
	}

	/**
	 * Updates table.
	 */
	private static function update_log_table() {
		global $wpdb;

		$table_name = self::tables()['logs'];
		$row        = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
WHERE table_name = %s AND column_name = 'integration_key'", $table_name
			)
		);

		if ( empty( $row ) ) {
			// @codingStandardsIgnoreLine
			$wpdb->query( "ALTER TABLE `$table_name` ADD integration_key VARCHAR(255) DEFAULT NULL AFTER time" );
		}
	}

	/**
	 * Allowed columns per table for parameterized WHERE clauses.
	 *
	 * @return array
	 */
	private static function allowed_columns() {
		return [
			'logs' => [ 'id', 'time', 'integration_key', 'event' ],
		];
	}

	/**
	 * Resolve a validated table name from the allowlist.
	 *
	 * @param string $table table alias.
	 * @return string|null
	 */
	private static function get_table_name( $table ) {
		$tables = self::tables();
		return isset( $tables[ $table ] ) ? $tables[ $table ] : null;
	}

	/**
	 * Filter a structured WHERE array against the table's column allowlist.
	 *
	 * @param string       $table table alias.
	 * @param array|string $where structured column => value map.
	 * @return array|null Filtered map, empty array for unfiltered, or null if invalid.
	 */
	private static function sanitize_where( $table, $where ) {
		if ( '' === $where || '1=1' === $where || array() === $where ) {
			return array();
		}

		if ( ! is_array( $where ) ) {
			return null;
		}

		$allowed_columns = self::allowed_columns();
		$table_columns   = isset( $allowed_columns[ $table ] ) ? $allowed_columns[ $table ] : array();
		$filtered        = array();

		foreach ( $where as $column => $value ) {
			if ( ! is_string( $column ) || ! in_array( $column, $table_columns, true ) || ! is_scalar( $value ) ) {
				return null;
			}
			$filtered[ $column ] = (string) $value;
		}

		return $filtered;
	}

	/**
	 * Wrapper for `$wpdb` `insert` method, getting table name from `tables` method
	 *
	 * @param string $table table name.
	 * @param array  $data data to be inserted.
	 */
	public static function insert( $table, $data ) {
		global $wpdb;

		$table_name = self::get_table_name( $table );
		if ( null === $table_name ) {
			return false;
		}

		return $wpdb->insert( $table_name, $data );
	}

	/**
	 * Truncate table
	 *
	 * @param string       $table table name.
	 * @param array|string $where structured column => value map, or empty/'1=1' to delete all rows.
	 */
	public static function truncate( $table, $where = array() ) {
		global $wpdb;

		$table_name = self::get_table_name( $table );
		$conditions = self::sanitize_where( $table, $where );
		if ( null === $table_name || null === $conditions ) {
			return false;
		}

		if ( empty( $conditions ) ) {
			// @codingStandardsIgnoreLine
			return $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table_name ) );
		}

		$formats = array_fill( 0, count( $conditions ), '%s' );
		return $wpdb->delete( $table_name, $conditions, $formats );
	}

	/**
	 * Select all columns from $table
	 * Commonly used to get all logs before truncate table
	 *
	 * @param string       $table table name.
	 * @param array|string $where structured column => value map, or empty/'1=1' to select all rows.
	 *
	 * @return array|null|object
	 */
	public static function select( $table, $where = array() ) {
		global $wpdb;

		$table_name = self::get_table_name( $table );
		$conditions = self::sanitize_where( $table, $where );
		if ( null === $table_name || null === $conditions ) {
			return array();
		}

		if ( empty( $conditions ) ) {
			// @codingStandardsIgnoreLine
			return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $table_name ) );
		}

		if ( 1 === count( $conditions ) && isset( $conditions['integration_key'] ) ) {
			return $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE integration_key = %s',
					$table_name,
					$conditions['integration_key']
				)
			);
		}

		if ( 1 === count( $conditions ) && isset( $conditions['event'] ) ) {
			return $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE event = %s',
					$table_name,
					$conditions['event']
				)
			);
		}

		if ( 1 === count( $conditions ) && isset( $conditions['id'] ) ) {
			return $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE id = %d',
					$table_name,
					absint( $conditions['id'] )
				)
			);
		}

		return array();
	}
}
