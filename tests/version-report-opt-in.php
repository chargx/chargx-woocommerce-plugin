<?php
/**
 * CLI checks that the daily version report is sent only after the merchant turned it on (no WordPress required).
 *
 * Run: php tests/version-report-opt-in.php
 */
define( 'ABSPATH', true );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );

$chargx_options   = array();
$chargx_scheduled = array();
$chargx_pings     = 0;

class WP_Error {}
class ChargX_Test_Client {
    public function ping() {
        global $chargx_pings;
        $chargx_pings++;
        return array( 'ok' => true );
    }
}
class ChargX_Test_Gateway {
    public function get_api_client() {
        return new ChargX_Test_Client();
    }
}
class ChargX_Test_Gateways {
    public function payment_gateways() {
        return array( 'chargx_card' => new ChargX_Test_Gateway() );
    }
}
class ChargX_Test_WC {
    public function payment_gateways() {
        return new ChargX_Test_Gateways();
    }
}
function WC() {
    return new ChargX_Test_WC();
}
function plugin_dir_path( $file ) {
    return dirname( $file ) . '/';
}
function plugin_dir_url( $file ) {
    return 'https://shop.example.test/wp-content/plugins/chargx/';
}
function add_action() {}
function add_filter() {}
function register_activation_hook() {}
function register_deactivation_hook() {}
function is_wp_error( $thing ) {
    return $thing instanceof WP_Error;
}
function get_option( $name, $default = false ) {
    global $chargx_options;
    return array_key_exists( $name, $chargx_options ) ? $chargx_options[ $name ] : $default;
}
function add_option( $name, $value ) {
    global $chargx_options;
    $chargx_options[ $name ] = $value;
}
function update_option( $name, $value ) {
    global $chargx_options;
    $chargx_options[ $name ] = $value;
}
function delete_option( $name ) {
    global $chargx_options;
    unset( $chargx_options[ $name ] );
}
function get_transient( $name ) {
    return get_option( '_transient_' . $name );
}
function set_transient( $name, $value ) {
    update_option( '_transient_' . $name, $value );
}
function wp_next_scheduled( $hook ) {
    global $chargx_scheduled;
    return isset( $chargx_scheduled[ $hook ] ) ? $chargx_scheduled[ $hook ] : false;
}
function wp_schedule_event( $time, $recurrence, $hook ) {
    global $chargx_scheduled;
    $chargx_scheduled[ $hook ] = $time;
}
function wp_clear_scheduled_hook( $hook ) {
    global $chargx_scheduled;
    unset( $chargx_scheduled[ $hook ] );
}

require dirname( __DIR__ ) . '/chargx-woocommerce-gateway.php';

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

const HOOK     = 'chargx_wc_integration_ping';
const SETTINGS = 'woocommerce_chargx_card_settings';

// Fresh install: activation, then page loads and a stray cron run.
chargx_activate();
chargx_wc_maybe_ping();
chargx_wc_send_ping();
chargx_assert( 0 === $chargx_pings, 'nothing is sent after activation' );
chargx_assert( false === wp_next_scheduled( HOOK ), 'no daily event is scheduled after activation' );
chargx_assert( ! isset( $chargx_options[ SETTINGS ]['report_version'] ), 'activation does not turn the report on' );

// Saved settings without the option, and with it turned off.
update_option( SETTINGS, array( 'enabled' => 'yes', 'publishable_key' => 'pk_test' ) );
chargx_wc_maybe_ping();
update_option( SETTINGS, array( 'enabled' => 'yes', 'report_version' => 'no' ) );
chargx_wc_maybe_ping();
chargx_assert( 0 === $chargx_pings && false === wp_next_scheduled( HOOK ), 'nothing is sent while the setting is off' );

// The merchant turns it on.
update_option( SETTINGS, array( 'enabled' => 'yes', 'report_version' => 'yes' ) );
chargx_wc_maybe_ping();
chargx_assert( 1 === $chargx_pings, 'the version is reported once the setting is on' );
chargx_assert( false !== wp_next_scheduled( HOOK ), 'the daily event is scheduled' );
chargx_assert( CHARGX_WC_VERSION === get_option( 'chargx_wc_pinged_version' ), 'the reported version is remembered' );

chargx_wc_maybe_ping();
chargx_assert( 1 === $chargx_pings, 'later page loads do not report again' );

chargx_wc_send_ping();
chargx_assert( 2 === $chargx_pings, 'the daily event reports' );

// The merchant turns it off again.
update_option( SETTINGS, array( 'enabled' => 'yes', 'report_version' => 'no' ) );
chargx_wc_send_ping();
chargx_assert( 2 === $chargx_pings, 'a daily event that still fires sends nothing' );
chargx_wc_maybe_ping();
chargx_assert( false === wp_next_scheduled( HOOK ), 'the daily event is removed' );

exit( $failed ? 1 : 0 );
