<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WC_EBANX_Wallet_Nequi_Gateway
 */
class WC_EBANX_Wallet_Nequi_Gateway extends WC_EBANX_Wallet_Gateway {

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id           = 'ebanx-wallet-nequi';
		$this->method_title = __( 'EBANX - Wallet Nequi', 'woocommerce-gateway-ebanx' );
		$this->api_name     = 'nequi';
		$this->title        = 'Nequi';
		$this->description  = 'Você será redirecionado para o ambiente da Nequi.';

		parent::__construct();

		$this->ebanx_gateway = $this->ebanx->walletNequi();

		$this->enabled = is_array( $this->configs->settings['colombia_payment_methods'] )
						 && in_array( $this->id, $this->configs->settings['colombia_payment_methods'] )
			? 'yes'
			: false;
	}

	/**
	 * The page of order received, we call them as "Thank you pages"
	 *
	 * @param WC_Order $order The order created.
	 *
	 * @return void
	 */
	public static function thankyou_page( $order ) {
		$data = [
			'data'         => [
				'wallet_name'   => \EBANX\Plugin\Services\WC_EBANX_Helper::get_order_meta( $order, '_ebanx_wallet_nequi', true ),
				'customer_name' => $order->get_billing_first_name(),
			],
			'order_status' => $order->get_status(),
			'method'       => 'nequi',
		];

		parent::thankyou_page( $data );
	}
}
