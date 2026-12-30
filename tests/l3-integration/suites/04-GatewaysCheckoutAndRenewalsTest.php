<?php
/**
 * L3 Suite 04: All 26 concrete registered gateways (5 cards, 7 cash vouchers,
 * 9 instant/redirect/bank-transfer, 5 wallets) + Subscription Renewals.
 *
 * Every payment flows through the unmodified plugin and unmodified ebanx/benjamin
 * SDK over real ext-curl to the deterministic 127.0.0.1 loopback stub.
 */

class GatewaysCheckoutAndRenewalsTest extends EBANX_L3_Test_Case {
	protected function setUp() {
		$this->resetStubLog();
		$this->clearStubScenario();
		$_POST    = array();
		$_REQUEST = array();

		// Ensure WC session & cart exist in CLI so gateway process_payment() can empty cart cleanly.
		if ( function_exists( 'WC' ) ) {
			if ( null === WC()->session && class_exists( 'WC_Session_Handler' ) ) {
				WC()->session = new WC_Session_Handler();
				if ( method_exists( WC()->session, 'init' ) ) {
					WC()->session->init();
				}
			}
			if ( null === WC()->cart && class_exists( 'WC_Cart' ) ) {
				WC()->cart = new WC_Cart();
			}
			if ( null === WC()->customer && class_exists( 'WC_Customer' ) ) {
				WC()->customer = new WC_Customer( 0, true );
			}
		}
		if ( function_exists( 'wc_clear_notices' ) ) {
			wc_clear_notices();
		}
	}

	protected function tearDown() {
		$this->clearStubScenario();
		update_option( 'woocommerce_currency', 'BRL' );
		$_POST    = array();
		$_REQUEST = array();
		wp_set_current_user( 0 );
		if ( function_exists( 'wc_clear_notices' ) ) {
			wc_clear_notices();
		}
	}

	private function createCountryOrder( $country, $currency, $payment_method, $customer_id = 0, $amount = '120.00' ) {
		$order = wc_create_order();
		if ( $customer_id > 0 ) {
			$order->set_customer_id( $customer_id );
		}
		$order->set_currency( $currency );
		$order->set_payment_method( $payment_method );
		$order->set_total( $amount );
		$order->set_billing_first_name( 'L3' );
		$order->set_billing_last_name( 'Tester' );
		$order->set_billing_email( 'l3.buyer@ebanx-test.local' );
		$order->set_billing_country( $country );
		$order->set_billing_address_1( 'Av Sete de Setembro, 1000' );
		$order->set_billing_city( 'Curitiba' );
		$order->set_billing_state( 'PR' );
		$order->set_billing_postcode( '80010-010' );
		$order->set_billing_phone( '41999997777' );
		$order->save();
		return $order;
	}

	private function seedCommonPost( $country, array $extra = array() ) {
		$base = array(
			'billing_first_name'                   => 'L3',
			'billing_last_name'                    => 'Tester',
			'billing_email'                        => 'l3.buyer@ebanx-test.local',
			'billing_country'                      => $country,
			'billing_address_1'                    => 'Av Sete de Setembro, 1000',
			'billing_city'                         => 'Curitiba',
			'billing_state'                        => 'PR',
			'billing_postcode'                     => '80010-010',
			'billing_phone'                        => '41999997777',
			'ebanx_billing_brazil_person_type'     => 'personal',
			'ebanx_billing_brazil_document'        => '12345678909',
			'ebanx_billing_colombia_document'      => '1234567890',
			'ebanx_billing_colombia_document_type' => 'CC',
			'ebanx_billing_argentina_document'     => '20123456789',
			'ebanx_billing_argentina_document_type' => 'ARG_CUIT',
			'ebanx_billing_chile_document'         => '12345678-9',
			'ebanx_billing_peru_document'          => '12345678',
			'ebanx_billing_peru_document_type'     => 'DNI',
			'ebanx_billing_ecuador_document'       => '1234567890',
			'ebanx_billing_bolivia_document'       => '12345678',
		);
		$_POST    = array_merge( $base, $extra );
		$_REQUEST = $_POST;
	}

	/**
	 * Asserts the full /ws/direct business contract for a gateway checkout:
	 * HTTP method, payment_type_code, currency_code, amount_total, card token (if applicable),
	 * persisted _ebanx_payment_hash, resulting order status, and redirect URL.
	 */
	private function assertDirectCheckoutContract( array $spec, WC_Order $order, $result ) {
		$label = $spec['class'];
		$this->assertSame( 'success', isset( $result['result'] ) ? $result['result'] : null, "{$label} checkout must succeed" );
		$this->assertTrue( ! empty( $result['redirect'] ), "{$label} must return a non-empty redirect URL" );
		if ( ! empty( $spec['redirect_contains'] ) ) {
			$this->assertContains( $spec['redirect_contains'], (string) $result['redirect'], "{$label} redirect URL must match expected destination" );
		}

		$direct = array_values(
			array_filter(
				$this->getStubRequests(),
				function ( $r ) {
					return '/ws/direct' === $r['path'];
				}
			)
		);
		$this->assertCount( 1, $direct, "{$label} must POST once to /ws/direct" );
		$req     = $direct[0];
		$payment = isset( $req['body']['payment'] ) && is_array( $req['body']['payment'] ) ? $req['body']['payment'] : array();

		$this->assertSame( 'POST', $req['method'], "{$label} /ws/direct must use POST" );
		$this->assertSame( $spec['method_code'], isset( $payment['payment_type_code'] ) ? $payment['payment_type_code'] : null, "{$label} must send expected payment_type_code" );
		$this->assertSame( $spec['currency'], isset( $payment['currency_code'] ) ? $payment['currency_code'] : null, "{$label} must send expected currency_code" );
		$this->assertSame( (float) $spec['amount'], isset( $payment['amount_total'] ) ? (float) $payment['amount_total'] : null, "{$label} must send expected amount_total" );

		if ( isset( $spec['token'] ) ) {
			$sent_token = isset( $payment['creditcard']['token'] ) ? $payment['creditcard']['token'] : ( isset( $payment['debitcard']['token'] ) ? $payment['debitcard']['token'] : null );
			$this->assertSame( $spec['token'], $sent_token, "{$label} must send expected card token" );
		}

		wp_cache_flush();
		$reloaded = wc_get_order( $order->get_id() );
		$this->assertTrue(
			in_array( $reloaded->get_status(), $spec['statuses'], true ),
			"{$label} expected status in [" . implode( ',', $spec['statuses'] ) . '], got: ' . $reloaded->get_status()
		);
		$saved_hash = \EBANX\Plugin\Services\WC_EBANX_Helper::get_order_meta( $order->get_id(), '_ebanx_payment_hash', true );
		$this->assertContains( 'l3_', (string) $saved_hash, "{$label} must persist _ebanx_payment_hash" );
	}

	public function testCreditAndDebitCardGatewaysCheckoutAndDeclineHandling() {
		$customer = get_user_by( 'login', 'customer' );
		wp_set_current_user( $customer->ID );

		$card_gateways = array(
			array( 'class' => 'WC_EBANX_Credit_Card_BR_Gateway', 'country' => 'BR', 'currency' => 'BRL', 'amount' => '120.00', 'method_code' => 'mastercard', 'token_field' => 'ebanx_token', 'token' => 'tok_l3_mc2_223357_br', 'statuses' => array( 'processing', 'completed' ), 'redirect_contains' => 'order-received' ),
			array( 'class' => 'WC_EBANX_Credit_Card_MX_Gateway', 'country' => 'MX', 'currency' => 'MXN', 'amount' => '125.00', 'method_code' => 'mastercard', 'token_field' => 'ebanx_token', 'token' => 'tok_l3_mc2_223357_mx', 'statuses' => array( 'processing', 'completed' ), 'redirect_contains' => 'order-received' ),
			array( 'class' => 'WC_EBANX_Credit_Card_CO_Gateway', 'country' => 'CO', 'currency' => 'COP', 'amount' => '130.00', 'method_code' => 'mastercard', 'token_field' => 'ebanx_token', 'token' => 'tok_l3_mc2_223357_co', 'statuses' => array( 'processing', 'completed' ), 'redirect_contains' => 'order-received' ),
			array( 'class' => 'WC_EBANX_Credit_Card_AR_Gateway', 'country' => 'AR', 'currency' => 'ARS', 'amount' => '135.00', 'method_code' => 'mastercard', 'token_field' => 'ebanx_token', 'token' => 'tok_l3_mc2_223357_ar', 'statuses' => array( 'processing', 'completed' ), 'redirect_contains' => 'order-received' ),
			array( 'class' => 'WC_EBANX_Debit_Card_Gateway', 'country' => 'MX', 'currency' => 'MXN', 'amount' => '140.00', 'method_code' => 'debitcard', 'token_field' => 'ebanx_debit_token', 'token' => 'tok_l3_debit_mx', 'statuses' => array( 'processing', 'completed' ), 'redirect_contains' => 'order-received' ),
		);

		foreach ( $card_gateways as $spec ) {
			$this->resetStubLog();
			update_option( 'woocommerce_currency', $spec['currency'] );
			$gateway = new $spec['class']();
			$order   = $this->createCountryOrder( $spec['country'], $spec['currency'], $gateway->id, $customer->ID, $spec['amount'] );

			$this->seedCommonPost(
				$spec['country'],
				array(
					$spec['token_field']            => $spec['token'],
					'ebanx_masked_card_number'      => '223357xxxxxx1234',
					'ebanx_brand'                   => 'mastercard',
					'ebanx_billing_cvv'             => '123',
					'ebanx_billing_instalments'     => '1',
					'ebanx_device_fingerprint'      => 'l3_device_fp_001',
					'ebanx_billing_cardholder_name' => 'L3 TESTER',
					'ebanx_billing_card_number'     => '223357xxxxxx1234',
				)
			);

			$result = $gateway->process_payment( $order->get_id() );
			$this->assertDirectCheckoutContract( $spec, $order, $result );

			$order->delete( true );
		}

		// Negative path: declined credit card response leaves order unpaid.
		update_option( 'woocommerce_currency', 'BRL' );
		$this->resetStubLog();
		$this->setStubScenario(
			array(
				'/ws/direct' => array(
					'status'         => 'ERROR',
					'status_code'    => 'BP-DR-51',
					'status_message' => 'Card declined by issuer',
				),
			)
		);
		$br_gw          = new WC_EBANX_Credit_Card_BR_Gateway();
		$declined_order = $this->createCountryOrder( 'BR', 'BRL', $br_gw->id, $customer->ID, '120.00' );
		$this->seedCommonPost(
			'BR',
			array(
				'ebanx_token'              => 'tok_l3_declined',
				'ebanx_masked_card_number' => '223357xxxxxx9999',
				'ebanx_brand'              => 'mastercard',
				'ebanx_billing_cvv'        => '123',
				'ebanx_device_fingerprint' => 'l3_device_fp_001',
			)
		);
		$declined_res = $br_gw->process_payment( $declined_order->get_id() );
		$this->assertTrue( ! isset( $declined_res['result'] ) || 'success' !== $declined_res['result'], 'Declined card must not return success' );
		$reloaded = wc_get_order( $declined_order->get_id() );
		$this->assertFalse( $reloaded->is_paid(), 'Declined card order must not be marked paid' );
		$declined_order->delete( true );
	}

	public function testAllSevenCashVoucherGatewaysCheckout() {
		$vouchers = array(
			array( 'class' => 'WC_EBANX_Banking_Ticket_Gateway', 'country' => 'BR', 'currency' => 'BRL', 'amount' => '101.00', 'method_code' => 'boleto', 'statuses' => array( 'on-hold' ), 'redirect_contains' => 'order-received' ),
			array( 'class' => 'WC_EBANX_Oxxo_Gateway', 'country' => 'MX', 'currency' => 'MXN', 'amount' => '102.00', 'method_code' => 'oxxo', 'statuses' => array( 'on-hold' ), 'redirect_contains' => 'order-received' ),
			array( 'class' => 'WC_EBANX_Spei_Gateway', 'country' => 'MX', 'currency' => 'MXN', 'amount' => '103.00', 'method_code' => 'spei', 'statuses' => array( 'on-hold' ), 'redirect_contains' => 'order-received' ),
			array( 'class' => 'WC_EBANX_Baloto_Gateway', 'country' => 'CO', 'currency' => 'COP', 'amount' => '104.00', 'method_code' => 'baloto', 'statuses' => array( 'on-hold' ), 'redirect_contains' => 'order-received' ),
			array( 'class' => 'WC_EBANX_Pagoefectivo_Gateway', 'country' => 'PE', 'currency' => 'PEN', 'amount' => '105.00', 'method_code' => 'pagoefectivo', 'statuses' => array( 'on-hold' ), 'redirect_contains' => 'order-received' ),
			array( 'class' => 'WC_EBANX_Pagosnet_Gateway', 'country' => 'BO', 'currency' => 'BOB', 'amount' => '106.00', 'method_code' => 'pagosnet', 'statuses' => array( 'on-hold' ), 'redirect_contains' => 'order-received' ),
			array( 'class' => 'WC_EBANX_Efectivo_Gateway', 'country' => 'AR', 'currency' => 'ARS', 'amount' => '107.00', 'method_code' => 'rapipago', 'statuses' => array( 'on-hold' ), 'redirect_contains' => 'order-received', 'extra' => array( 'efectivo' => 'rapipago' ) ),
		);

		foreach ( $vouchers as $spec ) {
			$this->resetStubLog();
			update_option( 'woocommerce_currency', $spec['currency'] );
			$gateway = new $spec['class']();
			$order   = $this->createCountryOrder( $spec['country'], $spec['currency'], $gateway->id, 0, $spec['amount'] );
			$this->seedCommonPost( $spec['country'], isset( $spec['extra'] ) ? $spec['extra'] : array() );

			$result = $gateway->process_payment( $order->get_id() );
			$this->assertDirectCheckoutContract( $spec, $order, $result );

			$order->delete( true );
		}
	}

	public function testAllNineInstantRedirectAndBankTransferGatewaysCheckout() {
		$gateways = array(
			array( 'class' => 'WC_EBANX_Pix_Gateway', 'country' => 'BR', 'currency' => 'BRL', 'amount' => '201.00', 'method_code' => 'pix', 'statuses' => array( 'on-hold' ), 'redirect_contains' => 'order-received' ),
			array( 'class' => 'WC_EBANX_Tef_Gateway', 'country' => 'BR', 'currency' => 'BRL', 'amount' => '202.00', 'method_code' => 'itau', 'statuses' => array( 'on-hold' ), 'redirect_contains' => '/print/?hash=', 'extra' => array( 'tef' => 'itau' ) ),
			array( 'class' => 'WC_EBANX_Bank_Transfer_Gateway', 'country' => 'BR', 'currency' => 'BRL', 'amount' => '203.00', 'method_code' => 'banktransfer', 'statuses' => array( 'on-hold' ), 'redirect_contains' => 'order-received' ),
			array( 'class' => 'WC_EBANX_Eft_Gateway', 'country' => 'CO', 'currency' => 'COP', 'amount' => '204.00', 'method_code' => 'eft', 'statuses' => array( 'on-hold' ), 'redirect_contains' => '/print/?hash=', 'extra' => array( 'eft' => 'bancolombia' ) ),
			array( 'class' => 'WC_EBANX_Safetypay_Gateway', 'country' => 'PE', 'currency' => 'PEN', 'amount' => '205.00', 'method_code' => 'safetyPay-Cash', 'statuses' => array( 'on-hold' ), 'redirect_contains' => '/print/?hash=', 'extra' => array( 'safetypay' => 'cash' ) ),
			array( 'class' => 'WC_EBANX_Sencillito_Gateway', 'country' => 'CL', 'currency' => 'CLP', 'amount' => '206.00', 'method_code' => 'sencillito', 'statuses' => array( 'on-hold' ), 'redirect_contains' => '/print/?hash=' ),
			array( 'class' => 'WC_EBANX_Servipag_Gateway', 'country' => 'CL', 'currency' => 'CLP', 'amount' => '207.00', 'method_code' => 'servipag', 'statuses' => array( 'on-hold' ), 'redirect_contains' => '/print/?hash=' ),
			array( 'class' => 'WC_EBANX_Webpay_Gateway', 'country' => 'CL', 'currency' => 'CLP', 'amount' => '208.00', 'method_code' => 'webpay', 'statuses' => array( 'on-hold' ), 'redirect_contains' => '/print/?hash=' ),
			array( 'class' => 'WC_EBANX_Multicaja_Gateway', 'country' => 'CL', 'currency' => 'CLP', 'amount' => '209.00', 'method_code' => 'multicaja', 'statuses' => array( 'on-hold' ), 'redirect_contains' => '/print/?hash=' ),
		);

		foreach ( $gateways as $spec ) {
			$this->resetStubLog();
			update_option( 'woocommerce_currency', $spec['currency'] );
			$gateway = new $spec['class']();
			$order   = $this->createCountryOrder( $spec['country'], $spec['currency'], $gateway->id, 0, $spec['amount'] );
			$this->seedCommonPost( $spec['country'], isset( $spec['extra'] ) ? $spec['extra'] : array() );

			$result = $gateway->process_payment( $order->get_id() );
			$this->assertDirectCheckoutContract( $spec, $order, $result );

			$order->delete( true );
		}
	}

	public function testAllFiveWalletGatewaysCheckout() {
		$wallets = array(
			array( 'class' => 'WC_EBANX_Wallet_MACHPay_Gateway', 'country' => 'CL', 'currency' => 'CLP', 'amount' => '301.00', 'method_code' => 'machpay', 'statuses' => array( 'on-hold' ), 'redirect_contains' => '/print/?hash=' ),
			array( 'class' => 'WC_EBANX_Wallet_MercadoPago_Gateway', 'country' => 'BR', 'currency' => 'BRL', 'amount' => '302.00', 'method_code' => 'mercadopago', 'statuses' => array( 'on-hold' ), 'redirect_contains' => '/print/?hash=' ),
			array( 'class' => 'WC_EBANX_Wallet_Nequi_Gateway', 'country' => 'CO', 'currency' => 'COP', 'amount' => '303.00', 'method_code' => 'nequi', 'statuses' => array( 'on-hold' ), 'redirect_contains' => '/print/?hash=' ),
			array( 'class' => 'WC_EBANX_Wallet_Paypal_Gateway', 'country' => 'BR', 'currency' => 'BRL', 'amount' => '304.00', 'method_code' => 'paypal', 'statuses' => array( 'on-hold' ), 'redirect_contains' => '/print/?hash=' ),
			array( 'class' => 'WC_EBANX_Wallet_Picpay_Gateway', 'country' => 'BR', 'currency' => 'BRL', 'amount' => '305.00', 'method_code' => 'picpay', 'statuses' => array( 'on-hold' ), 'redirect_contains' => '/print/?hash=' ),
		);

		foreach ( $wallets as $spec ) {
			$this->resetStubLog();
			update_option( 'woocommerce_currency', $spec['currency'] );
			$gateway = new $spec['class']();
			$order   = $this->createCountryOrder( $spec['country'], $spec['currency'], $gateway->id, 0, $spec['amount'] );
			$this->seedCommonPost( $spec['country'] );

			$result = $gateway->process_payment( $order->get_id() );
			$this->assertDirectCheckoutContract( $spec, $order, $result );

			$order->delete( true );
		}
	}

	public function testScheduledSubscriptionRenewalSuccessAndFailure() {
		// Minimal WooCommerce Subscriptions shim when WCS plugin is not installed.
		if ( ! function_exists( 'wcs_get_subscription' ) ) {
			eval( 'function wcs_get_subscription( $id ) { return wc_get_order( $id ); }' );
		}
		if ( ! class_exists( 'WC_Subscriptions_Manager' ) ) {
			eval(
				'class WC_Subscriptions_Manager {
					public static $activated = array();
					public static $expired = array();
					public static function activate_subscriptions_for_order( $order ) { self::$activated[] = $order->get_id(); }
					public static function expire_subscriptions_for_order( $order ) { self::$expired[] = $order->get_id(); }
				}'
			);
		}

		$customer = get_user_by( 'login', 'customer' );
		$card_obj = (object) array(
			'token'         => 'tok_l3_saved_sub_card',
			'brand'         => 'mastercard',
			'masked_number' => '223357xxxxxx4321',
		);
		update_user_meta( $customer->ID, '_ebanx_credit_card_token', array( $card_obj ) );
		update_user_meta( $customer->ID, '_ebanx_billing_brazil_document', '12345678909' );

		$gateway = new WC_EBANX_Credit_Card_BR_Gateway();

		// 1. Successful CO renewal charges saved token, activates subscription, and marks order paid.
		$GLOBALS['counter']                  = 0;
		WC_Subscriptions_Manager::$activated = array();
		$order                               = $this->createCountryOrder( 'BR', 'BRL', $gateway->id, $customer->ID, '120.00' );
		$this->seedCommonPost( 'BR' );

		$ok = $gateway->scheduled_subscription_payment( $order->get_id() );
		$this->assertTrue( $ok, 'Successful CO subscription renewal must return true' );
		$this->assertContains( $order->get_id(), WC_Subscriptions_Manager::$activated );
		$ok_direct = array_values(
			array_filter(
				$this->getStubRequests(),
				function ( $r ) {
					return '/ws/direct' === $r['path'];
				}
			)
		);
		$this->assertCount( 1, $ok_direct, 'Renewal must POST once to /ws/direct' );
		$this->assertSame( 'tok_l3_saved_sub_card', isset( $ok_direct[0]['body']['payment']['creditcard']['token'] ) ? $ok_direct[0]['body']['payment']['creditcard']['token'] : null, 'Renewal must charge saved customer token' );
		$reloaded = wc_get_order( $order->get_id() );
		$this->assertTrue( $reloaded->is_paid(), 'Renewed subscription order must be marked paid' );
		$order->delete( true );

		// 2. Gateway error charges saved token, marks renewal failed, does NOT activate subscription, and does NOT fire woocommerce_payment_complete.
		$this->resetStubLog();
		$this->setStubScenario(
			array(
				'/ws/direct' => array(
					'status'         => 'ERROR',
					'status_code'    => 'BP-DR-51',
					'status_message' => 'Renewal declined',
				),
			)
		);
		$GLOBALS['counter']                  = 0;
		WC_Subscriptions_Manager::$activated = array();
		$paid_hook_before                    = did_action( 'woocommerce_payment_complete' );
		$fail_order                          = $this->createCountryOrder( 'BR', 'BRL', $gateway->id, $customer->ID, '120.00' );
		$fail_res                            = $gateway->scheduled_subscription_payment( $fail_order->get_id() );

		$this->assertFalse( $fail_res, 'Errored subscription renewal must return false' );
		$this->assertSame( $paid_hook_before, did_action( 'woocommerce_payment_complete' ), 'Declined renewal must NOT fire woocommerce_payment_complete' );
		$this->assertCount( 0, WC_Subscriptions_Manager::$activated, 'Declined renewal must NOT activate subscriptions' );
		$fail_direct = array_values(
			array_filter(
				$this->getStubRequests(),
				function ( $r ) {
					return '/ws/direct' === $r['path'];
				}
			)
		);
		$this->assertCount( 1, $fail_direct, 'Declined renewal must POST once to /ws/direct' );
		$this->assertSame( 'tok_l3_saved_sub_card', isset( $fail_direct[0]['body']['payment']['creditcard']['token'] ) ? $fail_direct[0]['body']['payment']['creditcard']['token'] : null, 'Declined renewal must have attempted the saved token' );
		$reloaded_fail = wc_get_order( $fail_order->get_id() );
		$this->assertSame( 'failed', $reloaded_fail->get_status(), 'Errored subscription renewal must mark order failed' );
		$this->assertFalse( $reloaded_fail->is_paid(), 'Errored subscription renewal must not be marked paid' );
		$fail_order->delete( true );
	}
}
