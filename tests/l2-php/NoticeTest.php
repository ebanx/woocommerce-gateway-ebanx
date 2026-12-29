<?php

use EBANX\Plugin\Services\WC_EBANX_Notice;

class NoticeTest extends EBANX_L2_TestCase {
	public function setUp() {
		EBANX_L2_WP_State::reset();
	}

	public function testAllowsValidNoticeTypesAndRejectsUnknownType() {
		foreach ( array( 'error', 'warning', 'success', 'info' ) as $type ) {
			$notice = new WC_EBANX_Notice();
			$this->assertSame( $notice, $notice->with_type( $type ) );
		}

		$this->assertThrows(
			'InvalidArgumentException',
			function () {
				$notice = new WC_EBANX_Notice();
				$notice->with_type( 'critical' );
			}
		);
	}

	public function testDisplayEscapesAttributesAndSanitizesScriptTags() {
		$notice = new WC_EBANX_Notice( '<strong>Hello</strong><script>alert(1)</script>', 'warning', true );
		ob_start();
		$notice->display();
		$output = ob_get_clean();

		$this->assertStringContains( 'class="notice notice-warning is-dismissible"', $output );
		$this->assertStringContains( '<strong>Hello</strong>', $output );
		$this->assertStringNotContains( '<script>', $output );
		$this->assertStringNotContains( 'alert(1)', $output );
	}

	public function testDisplayPersistentOmitsDismissibleClassAndRequiresMessage() {
		$notice = ( new WC_EBANX_Notice() )->with_message( 'Saved' )->with_type( 'success' )->persistent();
		ob_start();
		$notice->display();
		$output = ob_get_clean();

		$this->assertSame( '<div class="notice notice-success"><p>Saved</p></div>', $output );

		$this->assertThrows(
			'Exception',
			function () {
				$empty = new WC_EBANX_Notice();
				$empty->display();
			}
		);
	}

	public function testDisplayWithViewRendersBenignTemplateAndBlocksRealTraversalCanary() {
		// Positive control: existing benign template inside views/ renders cleanly.
		$benign = ( new WC_EBANX_Notice() )->with_view( 'benign' );
		ob_start();
		$benign->display();
		$benign_output = ob_get_clean();
		$this->assertSame( '<div class="benign-view">OK</div>', $benign_output );

		// Negative control: without sanitize_file_name(), views/html-notice-dir/../../canary.php
		// resolves to an existing PHP file outside views/ and outputs TRAVERSAL_CANARY_EXECUTED.
		$traversal = ( new WC_EBANX_Notice() )->with_view( 'dir/../../canary' );
		ob_start();
		$traversal->display();
		$traversal_output = ob_get_clean();
		$this->assertSame( '', $traversal_output, 'Traversal payload must not execute canary outside views/' );
		$this->assertStringNotContains( 'TRAVERSAL_CANARY_EXECUTED', $traversal_output );
	}

	public function testEnqueueRegistersAndExecutesSafeAdminNoticesCallbacks() {
		$enqueued_msg = new WC_EBANX_Notice( 'Queued<script>xss()</script>', 'info', false );
		$enqueued_msg->enqueue();
		$this->assertSame( 1, count( EBANX_L2_WP_State::$actions['admin_notices'] ) );

		ob_start();
		call_user_func( EBANX_L2_WP_State::$actions['admin_notices'][0] );
		$msg_output = ob_get_clean();
		$this->assertSame( '<div class="notice notice-info"><p>Queued</p></div>', $msg_output );

		$enqueued_view = ( new WC_EBANX_Notice() )->with_view( 'benign' );
		$enqueued_view->enqueue();
		$this->assertSame( 2, count( EBANX_L2_WP_State::$actions['admin_notices'] ) );

		ob_start();
		call_user_func( EBANX_L2_WP_State::$actions['admin_notices'][1] );
		$view_output = ob_get_clean();
		$this->assertSame( '<div class="benign-view">OK</div>', $view_output );
	}
}
