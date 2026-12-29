<?php

class DatabaseTest extends EBANX_L2_TestCase {
	private $wpdb;

	public function setUp() {
		global $wpdb;
		$this->wpdb = new EBANX_L2_Mock_WPDB();
		$wpdb       = $this->wpdb;
	}

	public function testTablesResolvesPrefix() {
		$this->wpdb->prefix = 'custom_';
		$tables             = WC_EBANX_Database::tables();
		$this->assertSame( array( 'logs' => 'custom_ebanx_logs' ), $tables );
	}

	public function testInsertAcceptsAllowlistedTableAndRejectsUnknownTable() {
		$ok = WC_EBANX_Database::insert( 'logs', array( 'event' => 'payment' ) );
		$this->assertSame( 1, $ok );
		$this->assertSame( 1, count( $this->wpdb->calls ) );
		$this->assertSame( 'insert', $this->wpdb->calls[0]['method'] );
		$this->assertSame( 'wp_ebanx_logs', $this->wpdb->calls[0]['table'] );

		$this->wpdb->calls = array();
		$bad               = WC_EBANX_Database::insert( 'users', array( 'event' => 'x' ) );
		$this->assertFalse( $bad );
		$this->assertSame( 0, count( $this->wpdb->calls ), 'Rejected table must perform zero DB calls' );
	}

	public function testSelectUnfilteredAndParameterizedQueries() {
		$this->wpdb->next_results = array( (object) array( 'id' => 1 ) );

		$all = WC_EBANX_Database::select( 'logs', array() );
		$this->assertSame( 1, count( $all ) );
		$this->assertSame( 'SELECT * FROM `wp_ebanx_logs`', $this->wpdb->calls[0]['sql'] );

		$this->wpdb->calls = array();
		WC_EBANX_Database::select(
			'logs',
			array(
				'integration_key' => "key' OR '1'='1",
				'event'           => 'notification',
			)
		);

		$this->assertSame( 2, count( $this->wpdb->calls ) );
		$this->assertSame( 'prepare', $this->wpdb->calls[0]['method'] );
		$this->assertSame(
			'SELECT * FROM `wp_ebanx_logs` WHERE `integration_key` = %s AND `event` = %s',
			$this->wpdb->calls[0]['query']
		);
		$this->assertStringNotContains( '%i', $this->wpdb->calls[0]['query'], 'Must remain compatible with WP < 6.2' );
		$this->assertSame(
			array( "key' OR '1'='1", 'notification' ),
			$this->wpdb->calls[0]['args']
		);
	}

	public function testSelectRejectsRawSqlUnknownTableAndDisallowedColumnsWithZeroDbCalls() {
		$this->assertSame( array(), WC_EBANX_Database::select( 'logs', '1=1 OR 1=1' ) );
		$this->assertSame( array(), WC_EBANX_Database::select( 'unknown_table', array( 'id' => 1 ) ) );
		$this->assertSame( array(), WC_EBANX_Database::select( 'logs', array( 'log' => 'disallowed_column' ) ) );
		$this->assertSame( array(), WC_EBANX_Database::select( 'logs', array( 'id' => array( 'non-scalar' ) ) ) );
		$this->assertSame( 0, count( $this->wpdb->calls ), 'Rejected select inputs must perform zero DB calls' );
	}

	public function testTruncateUnfilteredParameterizedAndRejectedPaths() {
		$this->assertSame( 1, WC_EBANX_Database::truncate( 'logs', '1=1' ) );
		$this->assertSame( 'DELETE FROM `wp_ebanx_logs`', $this->wpdb->calls[0]['sql'] );

		$this->wpdb->calls = array();
		$this->assertSame( 1, WC_EBANX_Database::truncate( 'logs', array( 'integration_key' => 'sandbox_key' ) ) );
		$this->assertSame( 'delete', $this->wpdb->calls[0]['method'] );
		$this->assertSame( 'wp_ebanx_logs', $this->wpdb->calls[0]['table'] );
		$this->assertSame( array( 'integration_key' => 'sandbox_key' ), $this->wpdb->calls[0]['where'] );
		$this->assertSame( array( '%s' ), $this->wpdb->calls[0]['format'] );

		$this->wpdb->calls = array();
		$this->assertFalse( WC_EBANX_Database::truncate( 'logs', 'id = 1 OR 1=1' ) );
		$this->assertFalse( WC_EBANX_Database::truncate( 'other', array( 'id' => 1 ) ) );
		$this->assertFalse( WC_EBANX_Database::truncate( 'logs', array( 'password' => 'x' ) ) );
		$this->assertSame( 0, count( $this->wpdb->calls ), 'Rejected truncate inputs must perform zero DB calls' );
	}
}
