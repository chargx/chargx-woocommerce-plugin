<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Base gateway containing common settings & helpers.
 */
abstract class ChargX_WC_Gateway_Base extends WC_Payment_Gateway {

    /**
     * Debug.
     *
     * @var bool
     */
    public $debug;

    /**
     * Publishable key (live).
     *
     * @var string
     */
    public $publishable_key;

    /**
     * Publishable key (test).
     *
     * @var string
     */
    public $test_publishable_key;

    /**
     * Secret key (live, Admin API).
     *
     * @var string
     */
    public $secret_key;

    /**
     * Secret key (test, Admin API).
     *
     * @var string
     */
    public $test_secret_key;

    /**
     * Test mode.
     *
     * @var string yes|no
     */
    public $testmode;


    /**
     * Double-redirect flow
     *
     * @var string yes|no
     */
    public $payment_redirection_flow;
    /**
     * Capture type: capture or authorize.
     *
     * @var string
     */
    public $capture_type;

    /**
     * API client instance (per request).
     *
     * @var ChargX_API_Client|null
     */
    protected $api_client;

    /**
     * ChargX api endpoint.
     *
     * @var ChargX_API_Client|null
     */
    protected $api_endpoint;

    public function __construct() {
        $this->supports = array(
            'products',
            'refunds'
        );

        $this->init_form_fields();
        $this->init_settings();
        $this->load_settings();

        add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
    }

    /**
     * Copy saved settings into properties.
     * WC_Settings_API::process_admin_options() only updates $this->settings,
     * so this runs again after a save to pick up the new keys and mode.
     */
    protected function load_settings() {
        $this->title                = $this->get_option( 'title' );
        $this->description          = $this->get_option( 'description' );
        $this->enabled              = $this->get_option( 'enabled', 'no' );
        $this->testmode             = $this->get_option( 'testmode', 'no' );
        $this->payment_redirection_flow = "yes";
        $this->publishable_key      = $this->get_option( 'publishable_key' );
        $this->test_publishable_key = $this->get_option( 'test_publishable_key' );
        $this->secret_key           = $this->get_option( 'secret_key' );
        $this->test_secret_key      = $this->get_option( 'test_secret_key' );
        $this->capture_type         = 'capture';
        $this->api_endpoint         = $this->get_option( 'api_endpoint', 'https://api.chargx.io' );
        $this->debug                = 'yes' === $this->get_option( 'debug', 'no' );
    }

    /**
     * Secret API key for the current mode.
     *
     * @return string
     */
    public function get_secret_key() {
        $use_test = ( 'yes' === $this->testmode );
        return trim( (string) ( $use_test ? $this->test_secret_key : $this->secret_key ) );
    }

    /**
     * Default settings.
     */
    public function init_form_fields() {
        $this->form_fields = array(
            'enabled' => array(
                'title'   => __( 'Enable/Disable', 'chargx-payment-gateway-for-woocommerce' ),
                'type'    => 'checkbox',
                'label'   => __( 'Enable this payment method', 'chargx-payment-gateway-for-woocommerce' ),
                'default' => 'no',
            ),
            'title'   => array(
                'title'       => __( 'Title', 'chargx-payment-gateway-for-woocommerce' ),
                'type'        => 'text',
                'description' => __( 'Title seen by customers at checkout.', 'chargx-payment-gateway-for-woocommerce' ),
                'default'     => __( 'Credit Card', 'chargx-payment-gateway-for-woocommerce' ),
                'desc_tip'    => true,
            ),
            'description' => array(
                'title'       => __( 'Description', 'chargx-payment-gateway-for-woocommerce' ),
                'type'        => 'textarea',
                'description' => __( 'Description seen by customers at checkout.', 'chargx-payment-gateway-for-woocommerce' ),
                'default'     => __( 'For card payments and your security, click the “Place Order” button below to seamlessly complete your order through a private, encrypted verified card payment processor.', 'chargx-payment-gateway-for-woocommerce' ),
                'desc_tip'    => true,
            ),
            'testmode' => array(
                'title'       => __( 'Sandbox / Test Mode', 'chargx-payment-gateway-for-woocommerce' ),
                'type'        => 'checkbox',
                'label'       => __( 'Enable Test Mode (use test keys & sandbox store)', 'chargx-payment-gateway-for-woocommerce' ),
                'default'     => 'no',
                'description' => __( 'Use your ChargX sandbox store & test card numbers while this is enabled.', 'chargx-payment-gateway-for-woocommerce' ),
            ),
            'publishable_key' => array(
                'title'       => __( 'Live Publishable API Key', 'chargx-payment-gateway-for-woocommerce' ),
                'type'        => 'text',
                'description' => __( 'Your ChargX live publishable API key (pk_...).', 'chargx-payment-gateway-for-woocommerce' ),
                'default'     => '',
            ),
            'secret_key' => array(
                'title'       => __( 'Live Secret API Key (Admin API)', 'chargx-payment-gateway-for-woocommerce' ),
                'type'        => 'password',
                'description' => __( 'Your ChargX live Secret API key (sk_...). Used for admin / payouts.', 'chargx-payment-gateway-for-woocommerce' ),
                'default'     => '',
            ),
            'test_publishable_key' => array(
                'title'       => __( 'Test Publishable API Key', 'chargx-payment-gateway-for-woocommerce' ),
                'type'        => 'text',
                'description' => __( 'Your ChargX test publishable API key for sandbox.', 'chargx-payment-gateway-for-woocommerce' ),
                'default'     => '',
            ),
            'test_secret_key' => array(
                'title'       => __( 'Test Secret API Key (Admin API)', 'chargx-payment-gateway-for-woocommerce' ),
                'type'        => 'password',
                'description' => __( 'Your ChargX test Secret API key for sandbox Admin API.', 'chargx-payment-gateway-for-woocommerce' ),
                'default'     => '',
            ),
            'developers_section' => array(
                'title'       => __( 'Developers Settings', 'chargx-payment-gateway-for-woocommerce' ),
                'type'        => 'title',
                'description' => __( 'Developers related settings', 'chargx-payment-gateway-for-woocommerce' ),
            ),
            'api_endpoint' => array(
                'title'       => __( 'API Endpoint', 'chargx-payment-gateway-for-woocommerce' ),
                'type'        => 'text',
                'description' => __( 'Your ChargX API endpoint.', 'chargx-payment-gateway-for-woocommerce' ),
                'default'     => 'https://api.chargx.io',
            ),
            'debug' => array(
                'title'       => __( 'Debug Log', 'chargx-payment-gateway-for-woocommerce' ),
                'type'        => 'checkbox',
                'label'       => __( 'Enable logging (logs to WooCommerce > Status > Logs)', 'chargx-payment-gateway-for-woocommerce' ),
                'default'     => 'no',
            ),
            'report_version' => array(
                'title'       => __( 'Plugin version report', 'chargx-payment-gateway-for-woocommerce' ),
                'type'        => 'checkbox',
                'label'       => __( 'Report the plugin version to ChargX once a day', 'chargx-payment-gateway-for-woocommerce' ),
                'default'     => 'no',
                'description' => __( 'Optional. When enabled, the plugin sends your publishable API key and the plugin version to ChargX once a day, so ChargX can email you when an update is available even if your store had no ChargX payments. Nothing else is sent.', 'chargx-payment-gateway-for-woocommerce' ),
            ),
        );
    }

    /**
     * Get API client.
     *
     * @return ChargX_API_Client
     */
    public function get_api_client() {
        $use_test = ( 'yes' === $this->testmode );
        $pub_key  = $use_test ? $this->test_publishable_key : $this->publishable_key;
        $sec_key  = $use_test ? $this->test_secret_key : $this->secret_key;
        $endpoint = untrailingslashit( $this->api_endpoint );

        if ( $this->api_client instanceof ChargX_API_Client ) {
            $this->api_client->set_testmode( $use_test );
            $this->api_client->set_publishable_key( $pub_key );
            $this->api_client->set_secret_key( $sec_key );
            $this->api_client->set_endpoint( $endpoint );
            $this->api_client->set_admin_api_endpoint( trailingslashit( $endpoint ) . 'admin' );
            return $this->api_client;
        }

        $this->api_client = new ChargX_API_Client( $endpoint, $pub_key, $sec_key, $use_test );

        return $this->api_client;
    }

    /**
     * Return current publishable key (used in JS).
     *
     * @return string
     */
    public function get_publishable_key() {
        $use_test = ( 'yes' === $this->testmode );
        return $use_test ? $this->test_publishable_key : $this->publishable_key;
    }

    /**
     * Helper: log.
     */
    protected function log( $message, $level = 'info' ) {
        if ( ! $this->debug ) {
            return;
        }
        ChargX_Logger::log( '[' . $this->id . '] ' . $message, $level );
    }

    /**
     * Utility to build customer object from order.
     *
     * @param WC_Order $order
     * @return array
     */
    protected function build_customer_from_order( $order ) {
        return array(
            'name'  => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
            'email' => $order->get_billing_email(),
            'phone' => $order->get_billing_phone(),
        );
    }

    /**
     * Build billing address object from order.
     *
     * @param WC_Order $order
     * @return array
     */
    protected function build_billing_address_from_order( $order ) {
        return array(
            'street'      => $order->get_billing_address_1(),
            'unit'        => $order->get_billing_address_2(),
            'city'        => $order->get_billing_city(),
            'state'       => $order->get_billing_state(),
            'zipCode'     => $order->get_billing_postcode(),
            'countryCode' => $order->get_billing_country(),
            'phone'       => $order->get_billing_phone(),
        );
    }

    /**
     * Remember the amount, currency, and environment sent to ChargX.
     * The payment webhook must match this snapshot.
     *
     * @param WC_Order   $order
     * @param float      $amount
     * @param string     $currency
     */
    protected function store_payment_expectation( $order, $amount, $currency ) {
        $mode = ( 'yes' === $this->testmode ) ? 'test' : 'live';
        $order->update_meta_data( '_chargx_amount', (string) (float) $amount );
        $order->update_meta_data( '_chargx_currency', strtolower( (string) $currency ) );
        $order->update_meta_data( '_chargx_environment', $mode );
    }

    /**
     * Common refund handler.
     *
     * @param int    $order_id
     * @param float  $amount
     * @param string $reason
     *
     * @return bool|WP_Error
     */
    public function process_refund( $order_id, $amount = null, $reason = '' ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return new WP_Error( 'chargx_no_order', __( 'Order not found.', 'chargx-payment-gateway-for-woocommerce' ) );
        }

        $chargx_order_id = $order->get_meta( '_chargx_order_id' );
        if ( ! $chargx_order_id ) {
            return new WP_Error( 'chargx_no_remote_order', __( 'ChargX transaction not found for this order.', 'chargx-payment-gateway-for-woocommerce' ) );
        }

        $this->log( "Refund requested for order {$order->get_id()}, ChargX orderId {$chargx_order_id}, amount {$amount}" );

        $api      = $this->get_api_client();
        $response = $api->refund( $chargx_order_id, $amount );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        /* translators: %s: refund reason entered by the merchant */
        $order->add_order_note( sprintf( __( 'ChargX refund processed. Reason: %s', 'chargx-payment-gateway-for-woocommerce' ), $reason ) );

        return true;
    }
}

