<?php
/**
 * CLI checks for the x-chargx-client header sent with every ChargX API call (no WordPress required).
 *
 * Run: php tests/client-header.php
 */
define( 'ABSPATH', true );
define( 'CHARGX_WC_VERSION', '9.8.7' );

$chargx_requests = array();

class WP_Error {
    public $code;
    public function __construct( $code = '', $message = '', $data = array() ) {
        $this->code = $code;
    }
}
class ChargX_Logger {
    public static function log( $message, $level = 'info' ) {}
    public static function encode( $data ) {
        return json_encode( $data );
    }
    public static function redact_string( $value ) {
        return $value;
    }
}
function __( $text, $domain = '' ) {
    return $text;
}
function untrailingslashit( $value ) {
    return rtrim( $value, '/' );
}
function trailingslashit( $value ) {
    return rtrim( $value, '/' ) . '/';
}
function add_query_arg( $args, $url ) {
    return $url;
}
function wp_json_encode( $data ) {
    return json_encode( $data );
}
function is_wp_error( $thing ) {
    return $thing instanceof WP_Error;
}
function chargx_record( $method, $url, $args ) {
    global $chargx_requests;
    $chargx_requests[] = array( 'method' => $method, 'url' => $url, 'headers' => $args['headers'] );
    return array( 'code' => 200, 'body' => '{}' );
}
function wp_remote_get( $url, $args ) {
    return chargx_record( 'GET', $url, $args );
}
function wp_remote_post( $url, $args ) {
    return chargx_record( 'POST', $url, $args );
}
function wp_remote_request( $url, $args ) {
    return chargx_record( $args['method'], $url, $args );
}
function wp_remote_retrieve_response_code( $response ) {
    return $response['code'];
}
function wp_remote_retrieve_body( $response ) {
    return $response['body'];
}

require dirname( __DIR__ ) . '/includes/class-chargx-api-client.php';

$failed = 0;

function chargx_assert( $ok, $label ) {
    global $failed;
    if ( $ok ) {
        echo "ok  $label\n";
        return;
    }
    $failed++;
    echo "FAIL  $label\n";
}

chargx_assert( 'woocommerce/9.8.7' === ChargX_API_Client::client_header(), 'header uses the plugin version constant' );

$client = new ChargX_API_Client( 'https://api.example.test', 'pk_test', 'sk_test' );
$client->pretransact();                              // get
$client->capture( 'order_1' );                       // post
$client->get_webhooks();                             // admin_get
$client->rotate_webhook_secret( 'wh_1' );            // admin_post
$client->update_webhook( 'wh_1', array( 'enabled' => true ) ); // admin_patch
$client->ping();

chargx_assert( 6 === count( $chargx_requests ), 'all six calls were sent' );
foreach ( $chargx_requests as $request ) {
    $label = $request['method'] . ' ' . $request['url'];
    chargx_assert(
        isset( $request['headers']['x-chargx-client'] ) && 'woocommerce/9.8.7' === $request['headers']['x-chargx-client'],
        'x-chargx-client on ' . $label
    );
}

$ping = end( $chargx_requests );
chargx_assert( 'POST' === $ping['method'] && 'https://api.example.test/v1/integration/ping' === $ping['url'], 'ping posts to /v1/integration/ping' );
chargx_assert( 'pk_test' === $ping['headers']['x-publishable-api-key'], 'ping is authenticated with the publishable key' );

$before   = count( $chargx_requests );
$no_key   = new ChargX_API_Client( 'https://api.example.test', '' );
$no_key_r = $no_key->ping();
chargx_assert( is_wp_error( $no_key_r ) && count( $chargx_requests ) === $before, 'no ping without a publishable key' );

exit( $failed ? 1 : 0 );
