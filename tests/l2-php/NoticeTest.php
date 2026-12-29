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

	public function testDisplayWithViewBlocksPathTraversalAndEnqueueRegistersHook() {
		$notice = ( new WC_EBANX_Notice() )->with_view( '../../woocommerce-gateway-ebanx' );
		ob_start();
		$notice->display();
		$output = ob_get_clean();
		$this->assertSame( '', $output, 'Traversal view payload must not include arbitrary files' );

		$enqueued = new WC_EBANX_Notice( 'Queued message', 'info' );
		$enqueued->enqueue();
		$this->assertSame( 1, count( EBANX_L2_WP_State::$actions['admin_notices'] ) );
	}
}
