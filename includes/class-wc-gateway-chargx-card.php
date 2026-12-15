<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * ChargX Card gateway.
 */
class ChargX_WC_Gateway_Card extends ChargX_WC_Gateway_Base {

    /**
     * Prevents rendering the confirmation popup more than once per request.
     *
     * @var bool
     */
    private static $popup_rendered = false;

    /**
     * Events this plugin must receive on the store webhook.
     *
     * @var string[]
     */
    const WEBHOOK_EVENTS = array( 'payment.succeeded', 'payment.failed' );

    public function __construct() {
        $this->id                 = 'chargx_card';
        $this->method_title       = __( 'ChargX – Credit Card', 'chargx-payment-gateway-for-woocommerce' );
        $this->method_description = __( 'Pay securely with credit/debit cards via ChargX.', 'chargx-payment-gateway-for-woocommerce' );
        $this->has_fields         = true;
        parent::__construct();

        add_action('woocommerce_api_wc_gateway_chargx_card_success_url', [$this, 'handle_return']);
        add_action('woocommerce_api_wc_gateway_chargx_card_success_url_webhook', [$this, 'handle_webhook']);
        add_action('woocommerce_api_chargx_order_status', [$this, 'ajax_order_status']);

        add_action( 'woocommerce_before_thankyou', array( $this, 'show_order_received_popup' ), 10, 1 );

        add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options'] );
    }

    public function process_admin_options() {
        $this->log( 'process_admin_options', 'info' );

        parent::process_admin_options();
        $this->load_settings();

        $this->ensure_webhook( false, true );
    }

    /**
     * Register the ChargX webhook and persist the one-time signing secret.
     *
     * The stored endpoint is reused while the webhook URL, the Secret API key, and
     * the events match. Otherwise the endpoint is looked up in the store that owns
     * the current Secret API key and created there when missing. A disabled endpoint
     * is enabled again whenever it is looked up.
     *
     * @param bool $force  Re-register even when the stored endpoint matches.
     * @param bool $verify Look the endpoint up even when the stored one matches, so a
     *                     settings save repairs an endpoint ChargX disabled or deleted.
     *                     Storefront requests skip this to avoid an API call per page.
     * @return bool
     */
    public function ensure_webhook( $force = false, $verify = false ) {
        $mode       = ( 'yes' === $this->testmode ) ? 'test' : 'live';
        $secret_key = $this->get_secret_key();
        if ( '' === $secret_key ) {
            $this->log( 'ensure_webhook skipped: no Secret API key for ' . $mode . ' mode', 'info' );
            return false;
        }

        $webhook_url     = ChargX_Webhook::webhook_url();
        $key_fingerprint = ChargX_Webhook::key_fingerprint( $secret_key );
        $stored          = ChargX_Webhook::get_for_mode( $mode );
        $reason          = $force
            ? 'forced'
            : ChargX_Webhook::reregister_reason( $mode, $webhook_url, $key_fingerprint, self::WEBHOOK_EVENTS );

        if ( '' === $reason ) {
            if ( ! $verify ) {
                ChargX_Webhook::clear_setup_error();
                return true;
            }
            $reason = 'settings saved';
        }

        $this->log( 'ensure_webhook mode=' . $mode . ' reason=' . $reason, 'info' );

        $api      = $this->get_api_client();
        $existing = $api->get_webhooks();
        if ( is_wp_error( $existing ) ) {
            $this->log( 'ensure_webhook get_webhooks error: ' . $existing->get_error_message(), 'error' );
            return $this->webhook_setup_failed( $mode, $existing );
        }

        $endpoints = isset( $existing['webhook_endpoints'] ) && is_array( $existing['webhook_endpoints'] )
            ? $existing['webhook_endpoints']
            : array();

        $match = null;
        foreach ( $endpoints as $endpoint ) {
            $ep_url = isset( $endpoint['url'] ) ? $endpoint['url'] : '';
            if ( $ep_url === $webhook_url ) {
                $match = $endpoint;
                break;
            }
        }

        if ( $match && ! empty( $match['id'] ) ) {
            $updated = $this->ensure_remote_webhook_state( $api, $match );
            if ( is_wp_error( $updated ) ) {
                return $this->webhook_setup_failed( $mode, $updated );
            }

            // Endpoint ids are unique, so finding the stored id with the current key
            // means the key belongs to the same store and the stored secret still applies.
            $stored_id = isset( $stored['id'] ) ? (string) $stored['id'] : '';
            if ( ! $force && ! empty( $stored['secret'] ) && $stored_id === (string) $match['id'] ) {
                ChargX_Webhook::save_for_mode( $mode, $match['id'], $stored['secret'], $webhook_url, self::WEBHOOK_EVENTS, $key_fingerprint );
                ChargX_Webhook::clear_setup_error();
                $this->log( 'ensure_webhook kept endpoint ' . $match['id'] . ' and its secret', 'info' );
                return true;
            }

            // The signing secret is returned only on create or rotate, so an existing
            // endpoint this site has no secret for needs a new one.
            $rotated = $api->rotate_webhook_secret( $match['id'] );
            if ( is_wp_error( $rotated ) || empty( $rotated['secret'] ) ) {
                $message = is_wp_error( $rotated ) ? $rotated->get_error_message() : 'missing secret';
                $this->log( 'ensure_webhook rotate error: ' . $message, 'error' );
                return $this->webhook_setup_failed( $mode, is_wp_error( $rotated ) ? $rotated : $message );
            }
            ChargX_Webhook::save_for_mode( $mode, $match['id'], $rotated['secret'], $webhook_url, self::WEBHOOK_EVENTS, $key_fingerprint );
            ChargX_Webhook::clear_setup_error();
            $this->log( 'ensure_webhook rotated secret for endpoint ' . $match['id'], 'info' );
            return true;
        }

        $result = $api->create_webhook(
            $webhook_url,
            'WOO',
            self::WEBHOOK_EVENTS,
            true
        );
        if ( is_wp_error( $result ) ) {
            $this->log( 'ensure_webhook create error: ' . $result->get_error_message(), 'error' );
            return $this->webhook_setup_failed( $mode, $result );
        }

        $endpoint_id = isset( $result['webhook_endpoint']['id'] ) ? $result['webhook_endpoint']['id'] : '';
        $secret      = isset( $result['secret'] ) ? $result['secret'] : '';
        if ( ! $endpoint_id || ! $secret ) {
            $this->log( 'ensure_webhook create response missing id or secret', 'error' );
            return $this->webhook_setup_failed( $mode, 'missing id or secret' );
        }

        ChargX_Webhook::save_for_mode( $mode, $endpoint_id, $secret, $webhook_url, self::WEBHOOK_EVENTS, $key_fingerprint );
        ChargX_Webhook::clear_setup_error();
        $this->log( 'ensure_webhook created endpoint ' . $endpoint_id . ' for ' . $webhook_url, 'info' );
        return true;
    }

    /**
     * Save the registration error for the admin notice.
     *
     * @param string          $mode
     * @param WP_Error|string $error
     * @return false
     */
    protected function webhook_setup_failed( $mode, $error ) {
        if ( is_wp_error( $error ) ) {
            $data   = $error->get_error_data();
            $status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
            ChargX_Webhook::save_setup_error( $mode, $error->get_error_message(), $status );
        } else {
            ChargX_Webhook::save_setup_error( $mode, (string) $error );
        }
        return false;
    }

    /**
     * Subscribe an existing ChargX endpoint to the required events without dropping
     * other events, and enable it again if ChargX disabled it after failed deliveries.
     *
     * @param ChargX_API_Client $api
     * @param array             $endpoint
     * @return true|WP_Error
     */
    protected function ensure_remote_webhook_state( $api, $endpoint ) {
        $fields = array();

        $current = isset( $endpoint['events'] ) && is_array( $endpoint['events'] ) ? $endpoint['events'] : array();
        if ( array_diff( self::WEBHOOK_EVENTS, $current ) ) {
            $fields['events'] = array_values( array_unique( array_merge( $current, self::WEBHOOK_EVENTS ) ) );
        }
        // ChargX disables an endpoint after 8 failed attempts or 24 hours and never enables it again.
        if ( isset( $endpoint['enabled'] ) && false === $endpoint['enabled'] ) {
            $fields['enabled'] = true;
        }
        if ( empty( $fields ) ) {
            return true;
        }

        $updated = $api->update_webhook( $endpoint['id'], $fields );
        if ( is_wp_error( $updated ) ) {
            $this->log( 'ensure_webhook update endpoint error: ' . $updated->get_error_message(), 'error' );
            return $updated;
        }

        if ( isset( $fields['events'] ) ) {
            $this->log( 'ensure_webhook subscribed events: ' . implode( ',', $fields['events'] ), 'info' );
        }
        if ( isset( $fields['enabled'] ) ) {
            $this->log( 'ensure_webhook enabled endpoint ' . $endpoint['id'], 'info' );
        }
        return true;
    }

    /**
     * Payment fields on checkout page.
     * NOTE: card inputs deliberately do NOT have name attributes, so card data is never posted to your server.
     */
    public function payment_fields() {
        if ( $this->description ) {
            echo '<p>' . wp_kses_post( $this->description ) . '</p>';
        }

        if ( 'yes' !== $this->payment_redirection_flow ) {
            ?>
        <fieldset id="wc-<?php echo esc_attr( $this->id ); ?>-cc-form" class="wc-chargx-card-form wc-payment-form">
            <div class="chargx-card-row">
                <label for="chargx-card-number"><?php esc_html_e( 'Card Number', 'chargx-payment-gateway-for-woocommerce' ); ?> <span class="required">*</span></label>
                <div class="chargx-card-number-wrapper">
                    <input id="chargx-card-number"
                           class="input-text chargx-card-number"
                           type="tel"
                           inputmode="numeric"
                           autocomplete="cc-number"
                           data-chargx-card-number="1"
                           placeholder="•••• •••• •••• ••••" />
                    <span class="chargx-card-brand"></span>
                </div>
            </div>

            <div class="chargx-card-row chargx-card-row--exp-cvc">
                <div class="chargx-card-expiry">
                    <label for="chargx-card-expiry"><?php esc_html_e( 'Expiry (MM/YY)', 'chargx-payment-gateway-for-woocommerce' ); ?> <span class="required">*</span></label>
                    <input id="chargx-card-expiry"
                           class="input-text chargx-card-expiry"
                           type="tel"
                           inputmode="numeric"
                           autocomplete="cc-exp"
                           data-chargx-card-expiry="1"
                           placeholder="<?php esc_attr_e( 'MM/YY', 'chargx-payment-gateway-for-woocommerce' ); ?>" />
                </div>

                <div class="chargx-card-cvc">
                    <label for="chargx-card-cvc"><?php esc_html_e( 'CVC', 'chargx-payment-gateway-for-woocommerce' ); ?> <span class="required">*</span></label>
                    <input id="chargx-card-cvc"
                           class="input-text chargx-card-cvc"
                           type="tel"
                           inputmode="numeric"
                           autocomplete="cc-csc"
                           data-chargx-card-cvc="1"
                           placeholder="•••" />
                </div>
            </div>

            <input type="hidden" id="chargx-opaque-data" name="chargx_opaque_data" value="" />
            <input type="hidden" id="chargx-3ds-data" name="chargx_3ds_data" value="" />
        </fieldset>
        <?php
        }
    }


    /**
     * Process the payment: uses previously generated opaqueData from JS.
     *
     * @param int $order_id
     * @return array|void
     */
    public function process_payment( $order_id ) {
        $order = wc_get_order( $order_id );

        if ( ! $order ) {
            wc_add_notice( __( 'Order not found.', 'chargx-payment-gateway-for-woocommerce' ), 'error' );
            return;
        }

        // Payment redirection flow: create payment request and redirect to external checkout
        //
        if ( 'yes' === $this->payment_redirection_flow ) {
            // 
            $api = $this->get_api_client();
            $payment_redirect_success_url = ChargX_Webhook::success_url( $order );
            $this->log( 'payment_redirect_success_url: ' . $payment_redirect_success_url, 'info' );
            $amount   = $order->get_total();
            $currency = $order->get_currency();
            $response = $api->create_payment_request( $amount, $currency, "card", $payment_redirect_success_url );
            if ( is_wp_error( $response ) ) {
                wc_add_notice( __( 'Payment has been failed..', 'chargx-payment-gateway-for-woocommerce' ), 'error' );
                return;
            }
            $this->store_payment_expectation( $order, $amount, $currency );
            $order->save();
            $payment_request = $response['payment_request'];
            $checkout_url = $payment_request['checkout_url'] . '?success_url=' . urlencode($payment_redirect_success_url);

            // Pass billing params to payment form (from checkout form / order).
            $billing_params = array_filter(array(
                'first-name'     => $order->get_billing_first_name(),
                'last-name'      => $order->get_billing_last_name(),
                'email'          => $order->get_billing_email(),
                'phone-number'   => $order->get_billing_phone(),
                'street-address' => $order->get_billing_address_1(),
                'unit-address'   => $order->get_billing_address_2(),
                'city'           => $order->get_billing_city(),
                'state'          => $order->get_billing_state(),
                'zip-code'       => $order->get_billing_postcode(),
                'country'        => $order->get_billing_country(),
            ));
            if ( ! empty( $billing_params ) ) {
                $checkout_url = add_query_arg( $billing_params, $checkout_url );
            }

            // add external order id to the checkout url
            $checkout_url = add_query_arg( array('external_order_id' => $order->get_id()), $checkout_url );

            // by default order status is "pending" (Pending payment) 
            // so no need to do anything additional here
            // $order->get_status();

            return array(
                'result'   => 'success',
                'redirect' => $checkout_url,
            );
        }

        // tokenized card
        $opaque_raw = isset( $_POST['chargx_opaque_data'] ) ? sanitize_text_field( wp_unslash( $_POST['chargx_opaque_data'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce.
        if ( empty( $opaque_raw ) ) {
            wc_add_notice( __( 'There was a problem tokenizing your card. Please try again.', 'chargx-payment-gateway-for-woocommerce' ), 'error' );
            return;
        }
        $opaque_data = json_decode( $opaque_raw, true );
        if ( empty( $opaque_data ) || ! is_array( $opaque_data ) ) {
            wc_add_notice( __( 'Invalid card token received. Please try again.', 'chargx-payment-gateway-for-woocommerce' ), 'error' );
            return;
        }

        // 3ds data
        $three_ds_raw = isset( $_POST['chargx_3ds_data'] ) ? sanitize_text_field( wp_unslash( $_POST['chargx_3ds_data'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce.
        $three_ds_data = null;
        if (!empty( $three_ds_raw ) ) {
          $decoded = json_decode( $three_ds_raw, true );
          if ( !empty( $decoded ) && is_array( $decoded ) ) {
              $three_ds_data = $decoded;
          }
        }
       

        // Build payload.
        $amount   = $order->get_total();
        $currency = $order->get_currency();

        $payload = array(
            'currency'       => $currency,
            'amount'         => (string) $amount,
            'type'           => 'fiat',
            'opaqueData'     => $opaque_data,
            'customer'       => $this->build_customer_from_order( $order ),
            'billingAddress' => $this->build_billing_address_from_order( $order ),
            'orderId'        => (string) $order->get_id(),
        );

        // Conditionally add 3DS block
        if (!empty($three_ds_data)) {
            $payload['threeDS'] = $three_ds_data;
        }

        $api = $this->get_api_client();

        $this->log( 'Processing card payment for order ' . $order->get_id() . ' with payload: ' . ChargX_Logger::encode( $payload ) );

        $response = $api->transact( $payload );

        if ( is_wp_error( $response ) ) {
            $order->update_status('failed', __('Payment has been failed.', 'chargx-payment-gateway-for-woocommerce'));
            $error_message = $response->get_error_message();
            $error_data    = $response->get_error_data();
            $status        = is_array( $error_data ) && isset( $error_data['status'] ) ? $error_data['status'] : '';
            $this->log( 'Payment failed: ' . $status . ' ' . $error_message, 'error' );
            wc_add_notice($error_message, 'error' );
            return;
        }

        $this->log( 'ChargX response: ' . ChargX_Logger::encode( $response ) );

        $result_data = isset( $response['result'] ) ? $response['result'] : array();
        $chargx_order_id = isset( $result_data['orderId'] ) ? $result_data['orderId'] : '';
        $order_display_id = isset( $result_data['orderDisplayId'] ) ? $result_data['orderDisplayId'] : '';

        if ( ! $chargx_order_id ) {
            $this->log( 'Missing ChargX orderId in response.', 'error' );
            wc_add_notice( __( 'Payment failed: missing transaction id.', 'chargx-payment-gateway-for-woocommerce' ), 'error' );
            return;
        }

        $this->store_payment_expectation( $order, $amount, $currency );
        $order->update_meta_data( '_chargx_order_id', $chargx_order_id );
        $order->update_meta_data( '_chargx_order_display_id', $order_display_id );
        $order->save();

        if ( 'authorize' === $this->capture_type ) {
            $order->update_status( 'on-hold', __( 'ChargX payment authorized. Capture later via ChargX or gateway.', 'chargx-payment-gateway-for-woocommerce' ) );
        } else {
            $order->payment_complete( $chargx_order_id );
        }

        WC()->cart->empty_cart();

        return array(
            'result'   => 'success',
            'redirect' => $this->get_return_url( $order ),
        );
    }

    /**
     * Mark a WooCommerce order paid only after the webhook matches the stored payment.
     *
     * @param int         $order_id
     * @param string|null $chargx_order_id
     * @param string|null $chargx_order_display_id
     * @param string      $environment      test|live from the signed event
     * @param mixed       $amount
     * @param mixed       $currency
     * @return WC_Order|null
     */
    protected function complete_order( $order_id, $chargx_order_id = null, $chargx_order_display_id = null, $environment = '', $amount = null, $currency = null ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return null;
        }

        $allowed_methods = array( 'chargx_card', 'chargx_bank' );
        if ( ! in_array( $order->get_payment_method(), $allowed_methods, true ) ) {
            return null;
        }

        if ( empty( $chargx_order_id ) ) {
            return null;
        }

        $reason = $this->payment_completion_block_reason( $order, $chargx_order_id, $environment, $amount, $currency );
        if ( '' !== $reason ) {
            $this->log( 'payment completion blocked for order ' . $order->get_id() . ': ' . $reason, 'error' );
            if ( ! $order->is_paid() ) {
                $order->add_order_note(
                    sprintf(
                        /* translators: %s: why the ChargX payment was not applied */
                        __( 'ChargX payment was not completed: %s', 'chargx-payment-gateway-for-woocommerce' ),
                        $reason
                    )
                );
                $order->save();
            }
            return null;
        }

        if ( $order->is_paid() ) {
            if ( '' === (string) $order->get_meta( '_chargx_order_id' ) ) {
                $order->update_meta_data( '_chargx_order_id', $chargx_order_id );
                $order->save();
            }
            return $order;
        }

        $order->update_meta_data( '_chargx_order_id', $chargx_order_id );
        if ( ! empty( $chargx_order_display_id ) ) {
            $order->update_meta_data( '_chargx_order_display_id', $chargx_order_display_id );
        }
        $order->payment_complete( $chargx_order_id );
        $order->save();
        return $order;
    }

    /**
     * Empty string when the event may complete this order.
     *
     * @param WC_Order $order
     * @param string   $chargx_order_id
     * @param string   $environment
     * @param mixed    $amount
     * @param mixed    $currency
     * @return string
     */
    protected function payment_completion_block_reason( $order, $chargx_order_id, $environment, $amount, $currency ) {
        $expected_environment = (string) $order->get_meta( '_chargx_environment' );
        if ( ! in_array( $expected_environment, array( 'test', 'live' ), true ) ) {
            return __( 'order has no ChargX environment', 'chargx-payment-gateway-for-woocommerce' );
        }
        if ( $expected_environment !== (string) $environment ) {
            return __( 'event environment does not match the order', 'chargx-payment-gateway-for-woocommerce' );
        }

        $expected_amount   = $order->get_meta( '_chargx_amount' );
        $expected_currency = $order->get_meta( '_chargx_currency' );
        if ( '' === (string) $expected_amount || '' === (string) $expected_currency ) {
            return __( 'order has no stored amount or currency', 'chargx-payment-gateway-for-woocommerce' );
        }
        if ( ! ChargX_Webhook::amounts_match( $expected_amount, $amount ) ) {
            return __( 'payment amount does not match the order', 'chargx-payment-gateway-for-woocommerce' );
        }
        if ( ! ChargX_Webhook::currencies_match( $expected_currency, $currency ) ) {
            return __( 'payment currency does not match the order', 'chargx-payment-gateway-for-woocommerce' );
        }

        $stored_id = (string) $order->get_meta( '_chargx_order_id' );
        // A failed attempt stores its own ChargX id. A later successful attempt
        // for the same Woo order has a new id and may replace it. A paid order
        // keeps the id that completed it.
        if ( '' !== $stored_id && $stored_id !== (string) $chargx_order_id && 'failed' !== $order->get_status() ) {
            return __( 'transaction does not match the one stored on this order', 'chargx-payment-gateway-for-woocommerce' );
        }
        if ( $this->transaction_is_used_on_another_order( $chargx_order_id, $order->get_id() ) ) {
            return __( 'transaction was already used for another order', 'chargx-payment-gateway-for-woocommerce' );
        }

        return '';
    }

    /**
     * @param string $chargx_order_id
     * @param int    $order_id
     * @return bool
     */
    protected function transaction_is_used_on_another_order( $chargx_order_id, $order_id ) {
        if ( ! function_exists( 'wc_get_orders' ) ) {
            return false;
        }

        $found = wc_get_orders(
            array(
                'limit'        => 2,
                'return'       => 'ids',
                'meta_key'     => '_chargx_order_id',
                'meta_value'   => (string) $chargx_order_id,
                'meta_compare' => '=',
            )
        );
        if ( ! is_array( $found ) ) {
            return false;
        }
        foreach ( $found as $found_id ) {
            if ( (int) $found_id !== (int) $order_id ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Mark a WooCommerce order failed after a verified payment.failed webhook.
     *
     * @param int         $order_id
     * @param string|null $chargx_order_id
     * @param string|null $chargx_order_display_id
     * @param string      $failure_message
     * @param string      $environment test|live from the signed event
     * @return WC_Order|null
     */
    protected function fail_order( $order_id, $chargx_order_id = null, $chargx_order_display_id = null, $failure_message = '', $environment = '' ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return null;
        }

        $allowed_methods = array( 'chargx_card', 'chargx_bank' );
        if ( ! in_array( $order->get_payment_method(), $allowed_methods, true ) ) {
            return null;
        }

        if ( $order->is_paid() ) {
            return $order;
        }

        $expected_environment = (string) $order->get_meta( '_chargx_environment' );
        if ( in_array( $expected_environment, array( 'test', 'live' ), true ) && $expected_environment !== (string) $environment ) {
            return null;
        }

        $stored_id = (string) $order->get_meta( '_chargx_order_id' );
        if ( '' !== $stored_id && ! empty( $chargx_order_id ) && $stored_id !== (string) $chargx_order_id ) {
            return null;
        }

        $status = $order->get_status();
        if ( in_array( $status, array( 'failed', 'cancelled', 'refunded' ), true ) ) {
            return $order;
        }

        if ( ! empty( $chargx_order_id ) ) {
            $order->update_meta_data( '_chargx_order_id', $chargx_order_id );
        }
        if ( ! empty( $chargx_order_display_id ) ) {
            $order->update_meta_data( '_chargx_order_display_id', $chargx_order_display_id );
        }
        $order->delete_meta_data( '_chargx_pending_confirm' );

        $note = __( 'ChargX payment failed.', 'chargx-payment-gateway-for-woocommerce' );
        if ( is_string( $failure_message ) && '' !== $failure_message ) {
            $note = sprintf(
                /* translators: %s: processor failure message */
                __( 'ChargX payment failed: %s', 'chargx-payment-gateway-for-woocommerce' ),
                $failure_message
            );
        }

        $order->update_status( 'failed', $note );
        return $order;
    }

    /**
     * Browser return from the ChargX Payment Form.
     * Redirects to the thank-you page only — never marks the order as paid.
     */
    public function handle_return() {
        // The customer returns from an external site, so there is no nonce. The order key authorizes the request.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $order_id = absint( isset( $_GET['order_id'] ) ? $_GET['order_id'] : 0 );
        $key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
        // phpcs:enable

        $this->log( 'handle_return: order_id: ' . $order_id, 'info' );

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_die( 'Invalid order', '', array( 'response' => 400 ) );
        }
        if ( ! $this->order_key_matches( $order, $key ) ) {
            wp_die( 'Invalid order', '', array( 'response' => 400 ) );
        }

        $thankyou = add_query_arg( 'chargx_confirm', '1', $this->get_return_url( $order ) );

        set_transient( 'chargx_return_poll_' . $order_id, 1, 5 * MINUTE_IN_SECONDS );
        $order->update_meta_data( '_chargx_pending_confirm', 'yes' );
        $order->save();

        wp_safe_redirect( $thankyou );
        exit;
    }

    /**
     * @param WC_Order $order
     * @param string   $key
     * @return bool
     */
    protected function order_key_matches( $order, $key ) {
        $order_key = (string) $order->get_order_key();
        return '' !== $order_key && '' !== $key && hash_equals( $order_key, $key );
    }

    /**
     * Shows the confirmation popup on the order received page after payment redirect.
     *
     * @param int $order_id WooCommerce order ID.
     */
    public function show_order_received_popup( $order_id ) {
        if ( self::$popup_rendered ) {
            return;
        }

        $order = wc_get_order( $order_id );
        if ( ! $order || $order->get_payment_method() !== $this->id ) {
            return;
        }

        $should_show = 'yes' === $order->get_meta( '_chargx_pending_confirm' )
            || ( isset( $_GET['chargx_confirm'] ) && '1' === $_GET['chargx_confirm'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display flag only.

        if ( ! $should_show ) {
            return;
        }

        // The poll window is over: the status endpoint would never report completion.
        if ( ! get_transient( 'chargx_return_poll_' . $order_id ) ) {
            if ( 'yes' === $order->get_meta( '_chargx_pending_confirm' ) ) {
                $order->delete_meta_data( '_chargx_pending_confirm' );
                $order->save();
            }
            return;
        }

        self::$popup_rendered = true;
        $this->log( 'show_order_received_popup for order ' . $order_id, 'info' );
        $this->render_confirmation_popup( $order );
    }

    /**
     * Renders the confirmation popup with optional auto-confirm countdown, then polls order status.
     *
     * @param WC_Order $order WooCommerce order.
     */
    protected function render_confirmation_popup( $order ) {
        $order_id = $order->get_id();
        $this->log( 'render_confirmation_popup. order_id: ' . $order_id, 'info' );

        $status_url = add_query_arg(
            array(
                'wc-api'     => 'chargx_order_status',
                'order_id'   => absint( $order_id ),
                'key'        => $order->get_order_key(),
                'from_popup' => '1',
            ),
            home_url( '/' )
        );

        wp_enqueue_style(
            'chargx-checkout-css',
            CHARGX_WC_PLUGIN_URL . 'assets/css/chargx-checkout.css',
            array(),
            CHARGX_WC_VERSION
        );
        wp_enqueue_script(
            'chargx-confirm-js',
            CHARGX_WC_PLUGIN_URL . 'assets/js/chargx-confirm.js',
            array(),
            CHARGX_WC_VERSION,
            true
        );
        wp_localize_script(
            'chargx-confirm-js',
            'chargx_confirm_params',
            array(
                'status_url'      => $status_url,
                'countdown_label' => __( 'Automatic confirmation in', 'chargx-payment-gateway-for-woocommerce' ),
            )
        );
        ?>
        <div id="chargx-confirm-overlay" class="chargx-overlay" role="dialog" aria-modal="true" aria-labelledby="chargx-confirm-title">
            <div class="chargx-overlay-backdrop" aria-hidden="true"></div>
            <div class="chargx-page">
                <div class="chargx-card chargx-confirm" id="chargx-confirm">
                    <h2 class="chargx-title" id="chargx-confirm-title"><?php esc_html_e( 'Confirm transaction', 'chargx-payment-gateway-for-woocommerce' ); ?></h2>
                    <p class="chargx-subtitle"><?php esc_html_e( 'Confirm the transaction by clicking the button below', 'chargx-payment-gateway-for-woocommerce' ); ?></p>

                    <div class="chargx-countdown-block">
                        <div class="chargx-countdown-bar" aria-hidden="true">
                            <div class="chargx-countdown-bar-fill" id="chargx-countdown-bar"></div>
                        </div>
                        <p class="chargx-countdown-label" id="chargx-countdown" aria-live="polite"></p>
                    </div>

                    <button type="button" class="chargx-confirm-btn" id="chargx-confirm-btn">
                        <?php esc_html_e( 'Confirm', 'chargx-payment-gateway-for-woocommerce' ); ?>
                    </button>
                </div>

                <div class="chargx-card chargx-finalizing" id="chargx-finalizing">
                    <div class="chargx-loader" aria-hidden="true"></div>
                    <p class="chargx-finalizing-text"><?php esc_html_e( 'Finalizing your order and updating inventory...', 'chargx-payment-gateway-for-woocommerce' ); ?></p>
                </div>

                <div class="chargx-card chargx-timeout" id="chargx-timeout">
                    <p class="chargx-finalizing-text"><?php esc_html_e( 'We are still confirming your payment. You will receive an email as soon as your order is confirmed.', 'chargx-payment-gateway-for-woocommerce' ); ?></p>
                    <button type="button" class="chargx-confirm-btn" id="chargx-timeout-close">
                        <?php esc_html_e( 'Close', 'chargx-payment-gateway-for-woocommerce' ); ?>
                    </button>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * AJAX handler: returns order status for the confirmation popup poll.
     */
    public function ajax_order_status() {
        nocache_headers();
        // The order key authorizes the request: a nonce in a cached page could be expired.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $order_id   = absint( $_GET['order_id'] ?? 0 );
        $key        = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
        $from_popup = isset( $_GET['from_popup'] ) && '1' === $_GET['from_popup'];
        // phpcs:enable
        if ( ! $order_id ) {
            wp_send_json( array( 'completed' => false, 'status' => '' ) );
        }
        if ( ! get_transient( 'chargx_return_poll_' . $order_id ) ) {
            wp_send_json( array( 'completed' => false, 'status' => '' ) );
        }
        $order = wc_get_order( $order_id );
        if ( ! $order || ! $this->order_key_matches( $order, $key ) ) {
            wp_send_json( array( 'completed' => false, 'status' => '' ) );
        }
        $status = $order->get_status();
        $this->log('ajax_order_status. status: ' . $status, 'info');
        $completed = in_array( $status, array( 'processing', 'completed' ), true );
        $failed    = in_array( $status, array( 'failed', 'cancelled' ), true );
        if ( ( $completed || $failed ) && $from_popup ) {
            delete_transient( 'chargx_return_poll_' . $order_id );
            $order->delete_meta_data( '_chargx_pending_confirm' );
            $order->save();
        }
        wp_send_json( array( 'completed' => $completed, 'failed' => $failed, 'status' => $status ) );
    }

    /**
     * Server-to-server payment.succeeded / payment.failed.
     * Updates the WooCommerce order only after HMAC verification.
     */
    public function handle_webhook() {
        $this->log( 'handle_webhook', 'info' );

        $raw_body = file_get_contents( 'php://input' );
        if ( false === $raw_body ) {
            $raw_body = '';
        }

        if ( empty( ChargX_Webhook::secrets() ) ) {
            $this->log( 'handle_webhook rejected: signing secret not stored', 'error' );
            status_header( 503 );
            wp_die( 'Webhook secret not configured', '', array( 'response' => 503 ) );
        }

        $matched_modes = ChargX_Webhook::matching_request_modes( $raw_body );
        if ( empty( $matched_modes ) ) {
            $this->log( 'handle_webhook rejected: invalid signature', 'error' );
            status_header( 401 );
            wp_die( 'Invalid signature', '', array( 'response' => 401 ) );
        }

        $payload = json_decode( $raw_body, true );
        if ( ! is_array( $payload ) ) {
            status_header( 400 );
            wp_die( 'Invalid payload', '', array( 'response' => 400 ) );
        }

        $this->log( 'handle_webhook payload: ' . ChargX_Logger::encode( $payload ), 'info' );

        $environment = isset( $payload['environment'] ) ? (string) $payload['environment'] : '';
        if ( ! ChargX_Webhook::environment_is_authorized( $matched_modes, $environment ) ) {
            $this->log( 'handle_webhook rejected: environment ' . $environment . ' is not signed by ' . implode( ',', $matched_modes ), 'error' );
            wp_send_json( array( 'received' => true, 'ignored' => true ) );
        }

        $type                    = isset( $payload['type'] ) ? $payload['type'] : '';
        $object                  = isset( $payload['data']['object'] ) && is_array( $payload['data']['object'] ) ? $payload['data']['object'] : array();
        $order_id                = absint( isset( $object['external_order_id'] ) ? $object['external_order_id'] : 0 );
        $chargx_order_id         = isset( $object['order_id'] ) ? $object['order_id'] : null;
        $chargx_order_display_id = isset( $object['order_display_id'] ) ? $object['order_display_id'] : null;
        $requested               = ChargX_Webhook::requested_amount( $object );
        $amount                  = $requested['amount'];
        $currency                = $requested['currency'];

        $this->log( 'handle_webhook type=' . $type . ' order_id=' . $order_id, 'info' );

        if ( 'payment.succeeded' === $type ) {
            if ( ! $order_id || empty( $chargx_order_id ) ) {
                wp_send_json( array( 'received' => true, 'ignored' => true ) );
            }

            $order = $this->complete_order( $order_id, $chargx_order_id, $chargx_order_display_id, $environment, $amount, $currency );
            if ( ! $order ) {
                $this->log( 'handle_webhook: order not completable ' . $order_id, 'error' );
                wp_send_json( array( 'received' => true, 'ignored' => true ) );
            }

            wp_send_json( array( 'received' => true, 'order_id' => $order->get_id() ) );
        }

        if ( 'payment.failed' === $type ) {
            if ( ! $order_id ) {
                wp_send_json( array( 'received' => true, 'ignored' => true ) );
            }

            $failure_message = isset( $object['failure_message'] ) ? sanitize_text_field( $object['failure_message'] ) : '';
            $order           = $this->fail_order( $order_id, $chargx_order_id, $chargx_order_display_id, $failure_message, $environment );
            if ( ! $order ) {
                $this->log( 'handle_webhook: order not failable ' . $order_id, 'error' );
                wp_send_json( array( 'received' => true, 'ignored' => true ) );
            }

            wp_send_json( array( 'received' => true, 'order_id' => $order->get_id(), 'status' => $order->get_status() ) );
        }

        wp_send_json( array( 'received' => true, 'ignored' => true ) );
    }
}
