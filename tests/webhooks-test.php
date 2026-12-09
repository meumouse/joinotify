<?php
/**
 * Standalone test harness for the delivery reports webhook (Api\Webhooks).
 *
 * The site keeps one webhook endpoint with the Joinotify platform. Connecting
 * makes sure it exists: an endpoint registered before is reused, corrected when
 * its address or events drifted, reactivated when the platform disabled it, and
 * created again only when the panel removed it. A key restricted to some numbers
 * is refused an unfiltered endpoint, so the request is repeated for the site's
 * business account. The status block reads it on demand, and the platform's test
 * event is recognized so it is not handled as a real inbound message.
 *
 * Cloud_Client, Helpers and Logger are replaced below by fakes: the client
 * records every call and answers from a queue.
 *
 * Run (Windows / Local):
 *   & "C:\path\to\Local\php.exe" tests/webhooks-test.php
 *
 * @since 2.8.1
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 3600 );

	$GLOBALS['options'] = array();
	$GLOBALS['transients'] = array();
	$GLOBALS['site_url'] = 'https://loja.example.com';

	function __( $text, $domain = 'default' ) { return $text; }
	function apply_filters( $hook, $value ) { return $value; }
	function get_option( $name, $default = false ) { return array_key_exists( $name, $GLOBALS['options'] ) ? $GLOBALS['options'][ $name ] : $default; }
	function update_option( $name, $value, $autoload = null ) { $GLOBALS['options'][ $name ] = $value; return true; }
	function delete_option( $name ) { unset( $GLOBALS['options'][ $name ] ); return true; }
	function get_transient( $name ) { return array_key_exists( $name, $GLOBALS['transients'] ) ? $GLOBALS['transients'][ $name ] : false; }
	function set_transient( $name, $value, $ttl = 0 ) { $GLOBALS['transients'][ $name ] = $value; return true; }
	function delete_transient( $name ) { unset( $GLOBALS['transients'][ $name ] ); return true; }
	function rest_url( $path = '' ) { return $GLOBALS['site_url'] . '/wp-json/' . ltrim( $path, '/' ); }
	function home_url( $path = '' ) { return $GLOBALS['site_url'] . $path; }
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
	function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
	function wp_remote_retrieve_response_code( $response ) { return $response['response']['code'] ?? 0; }
	function wp_remote_retrieve_body( $response ) { return $response['body'] ?? ''; }

	class WP_Error {
		private $code;
		private $message;
		private $data;

		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code = $code;
			$this->message = $message;
			$this->data = $data;
		}

		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
}

namespace MeuMouse\Joinotify\Core {
	class Helpers {
		public static $token = 'sk_test_site';
		public static $waba = '';

		public static function cloud_api_ready() { return '' !== self::$token; }
		public static function cloud_api_token() { return self::$token; }
		public static function cloud_waba_id() { return self::$waba; }
	}

	class Logger {
		public static function register_log( $message, $level = 'INFO' ) {}
	}
}

namespace MeuMouse\Joinotify\Api {
	class Cloud_Client {
		public static $calls = array();
		public static $queue = array();

		public static function request( $method, $path, $body = null, $timeout = 30, $headers = array(), $token = '' ) {
			self::$calls[] = array( 'method' => $method, 'path' => $path, 'body' => $body, 'token' => $token );

			$next = array_shift( self::$queue );

			if ( null === $next ) {
				return array( 'response' => array( 'code' => 500 ), 'body' => '{}' );
			}

			return array( 'response' => array( 'code' => $next[0] ), 'body' => json_encode( $next[1] ) );
		}
	}
}

namespace {
	require __DIR__ . '/../admin/src/Api/Webhooks.php';

	use MeuMouse\Joinotify\Api\Cloud_Client;
	use MeuMouse\Joinotify\Api\Webhooks;
	use MeuMouse\Joinotify\Core\Helpers;

	$failures = 0;
	$assertions = 0;

	/**
	 * Assert a condition, tracking pass/fail counts.
	 */
	function check( $label, $condition ) {
		global $failures, $assertions;
		$assertions++;

		if ( $condition ) {
			echo "  PASS  {$label}\n";
		} else {
			$failures++;
			echo "  FAIL  {$label}\n";
		}
	}

	/**
	 * Start a case from a clean site.
	 */
	function reset_site( $url = 'https://loja.example.com' ) {
		$GLOBALS['options'] = array();
		$GLOBALS['transients'] = array();
		$GLOBALS['site_url'] = $url;
		Cloud_Client::$calls = array();
		Cloud_Client::$queue = array();
		Helpers::$token = 'sk_test_site';
		Helpers::$waba = '';
	}

	/**
	 * An endpoint as the platform describes it, matching this site unless told otherwise.
	 */
	function endpoint( $overrides = array() ) {
		return array_merge( array(
			'id' => 'ep_1',
			'url' => rest_url( 'joinotify/v1/cloud/webhook' ),
			'events' => Webhooks::events(),
			'active' => true,
			'failureCount' => 0,
			'disabledAt' => null,
			'lastSuccessAt' => '2026-12-08T10:00:00.000Z',
		), $overrides );
	}

	function registered() {
		update_option( Webhooks::ENDPOINT_OPTION, 'ep_1' );
		update_option( Webhooks::SECRET_OPTION, 'whsec_old' );
	}

	function methods() {
		return array_map( function ( $call ) { return $call['method'] . ' ' . $call['path']; }, Cloud_Client::$calls );
	}

	echo "\n== registering ==\n";

	reset_site();
	Cloud_Client::$queue[] = array( 201, array( 'data' => array_merge( endpoint(), array( 'secret' => 'whsec_new' ) ) ) );
	update_option( Webhooks::LAST_ERROR_OPTION, array( 'code' => 'x', 'message' => 'old' ) );
	$result = Webhooks::register();
	check( 'a site without an endpoint creates one', array( 'POST /webhook-endpoints' ) === methods() );
	check( 'the endpoint id and secret are stored', 'ep_1' === get_option( Webhooks::ENDPOINT_OPTION ) && 'whsec_new' === get_option( Webhooks::SECRET_OPTION ) );
	check( 'the secret is not handed back', is_array( $result ) && ! isset( $result['secret'] ) );
	check( 'the request carries the callback URL and events', rest_url( 'joinotify/v1/cloud/webhook' ) === Cloud_Client::$calls[0]['body']['url'] && Webhooks::events() === Cloud_Client::$calls[0]['body']['events'] );
	check( 'a success clears the last failure', false === get_option( Webhooks::LAST_ERROR_OPTION ) );

	reset_site( 'http://joinotify.local' );
	$result = Webhooks::register();
	check( 'an HTTP site is refused before any request', is_wp_error( $result ) && 'joinotify_webhook_insecure' === $result->get_error_code() && empty( Cloud_Client::$calls ) );
	check( 'the failure is kept for the status block', 'joinotify_webhook_insecure' === ( get_option( Webhooks::LAST_ERROR_OPTION )['code'] ?? '' ) );

	echo "\n== reusing the endpoint ==\n";

	reset_site();
	registered();
	Cloud_Client::$queue[] = array( 200, array( 'data' => array( endpoint() ) ) );
	$result = Webhooks::register();
	check( 'an endpoint that matches is reused without a write', array( 'GET /webhook-endpoints?limit=200' ) === methods() && 'whsec_old' === get_option( Webhooks::SECRET_OPTION ) );

	reset_site( 'https://www.loja.example.com' );
	registered();
	Cloud_Client::$queue[] = array( 200, array( 'data' => array( endpoint( array( 'url' => 'https://loja.example.com/wp-json/joinotify/v1/cloud/webhook' ) ) ) ) );
	Cloud_Client::$queue[] = array( 200, array( 'data' => endpoint() ) );
	Webhooks::register();
	check( 'a new site address is corrected with a PATCH', array( 'GET /webhook-endpoints?limit=200', 'PATCH /webhook-endpoints/ep_1' ) === methods() );
	check( 'the PATCH carries only the new address', array( 'url' => rest_url( 'joinotify/v1/cloud/webhook' ) ) === Cloud_Client::$calls[1]['body'] );

	reset_site();
	registered();
	Cloud_Client::$queue[] = array( 200, array( 'data' => array( endpoint( array( 'events' => array( 'messages' ) ) ) ) ) );
	Cloud_Client::$queue[] = array( 200, array( 'data' => endpoint() ) );
	Webhooks::register();
	check( 'a changed event list is corrected', isset( Cloud_Client::$calls[1]['body']['events'] ) && ! isset( Cloud_Client::$calls[1]['body']['url'] ) );

	reset_site();
	registered();
	Cloud_Client::$queue[] = array( 200, array( 'data' => array( endpoint( array( 'events' => array_reverse( Webhooks::events() ) ) ) ) ) );
	Webhooks::register();
	check( 'the same events in another order are not a change', 1 === count( Cloud_Client::$calls ) );

	reset_site();
	registered();
	Cloud_Client::$queue[] = array( 200, array( 'data' => array( endpoint( array( 'active' => false ) ) ) ) );
	Cloud_Client::$queue[] = array( 200, array( 'data' => endpoint() ) );
	Webhooks::register();
	check( 'connecting reactivates a disabled endpoint', array( 'active' => true ) === ( Cloud_Client::$calls[1]['body'] ?? null ) );

	reset_site();
	registered();
	Cloud_Client::$queue[] = array( 200, array( 'data' => array( endpoint( array( 'active' => false ) ) ) ) );
	Webhooks::register( false );
	check( 'a check without reactivation leaves it disabled', 1 === count( Cloud_Client::$calls ) );

	reset_site();
	registered();
	Cloud_Client::$queue[] = array( 200, array( 'data' => array( endpoint( array( 'id' => 'ep_other' ) ) ) ) );
	Cloud_Client::$queue[] = array( 201, array( 'data' => array_merge( endpoint( array( 'id' => 'ep_2' ) ), array( 'secret' => 'whsec_2' ) ) ) );
	Webhooks::register();
	check( 'an endpoint removed on the panel is created again', array( 'GET /webhook-endpoints?limit=200', 'POST /webhook-endpoints' ) === methods() );
	check( 'the new id and secret replace the old ones', 'ep_2' === get_option( Webhooks::ENDPOINT_OPTION ) && 'whsec_2' === get_option( Webhooks::SECRET_OPTION ) );

	echo "\n== refusals ==\n";

	reset_site();
	Helpers::$waba = 'waba_9';
	Cloud_Client::$queue[] = array( 403, array( 'error' => array( 'type' => 'forbidden', 'message' => 'restricted' ) ) );
	Cloud_Client::$queue[] = array( 201, array( 'data' => array_merge( endpoint(), array( 'secret' => 'whsec_w' ) ) ) );
	$result = Webhooks::register();
	check( 'a restricted key is asked again for the business account', 'waba_9' === ( Cloud_Client::$calls[1]['body']['wabaId'] ?? '' ) && ! is_wp_error( $result ) );

	reset_site();
	Cloud_Client::$queue[] = array( 403, array( 'error' => array( 'type' => 'endpoint_origin_forbidden', 'message' => 'origin' ) ) );
	$result = Webhooks::register();
	check( 'another origin is a readable error', is_wp_error( $result ) && 'endpoint_origin_forbidden' === $result->get_error_code() && false !== strpos( $result->get_error_message(), 'Connect the site again' ) );
	check( 'it is not retried without a business account', 1 === count( Cloud_Client::$calls ) );
	check( 'it is kept for the status block', 'endpoint_origin_forbidden' === ( get_option( Webhooks::LAST_ERROR_OPTION )['code'] ?? '' ) );

	reset_site();
	Cloud_Client::$queue[] = array( 201, array( 'data' => endpoint() ) );
	$result = Webhooks::register();
	check( 'an answer without a secret stores nothing', is_wp_error( $result ) && false === get_option( Webhooks::ENDPOINT_OPTION ) );

	echo "\n== removing ==\n";

	reset_site();
	registered();
	Cloud_Client::$queue[] = array( 200, array( 'data' => endpoint() ) );
	Webhooks::unregister( 'sk_test_previous' );
	check( 'the endpoint is removed with the key given', 'DELETE /webhook-endpoints/ep_1' === methods()[0] && 'sk_test_previous' === Cloud_Client::$calls[0]['token'] );
	check( 'the id and secret are forgotten', false === get_option( Webhooks::ENDPOINT_OPTION ) && false === get_option( Webhooks::SECRET_OPTION ) );

	reset_site();
	Webhooks::unregister();
	check( 'nothing to remove makes no request', empty( Cloud_Client::$calls ) );

	echo "\n== reconciling ==\n";

	reset_site();
	registered();
	Cloud_Client::$queue[] = array( 200, array( 'data' => array( endpoint() ) ) );
	Webhooks::reconcile();
	Webhooks::reconcile();
	check( 'a second check within twelve hours asks nothing', 1 === count( Cloud_Client::$calls ) );
	Cloud_Client::$queue[] = array( 200, array( 'data' => array( endpoint() ) ) );
	Webhooks::reconcile( true );
	check( 'a forced check asks again', 2 === count( Cloud_Client::$calls ) );

	reset_site( 'http://joinotify.local' );
	Webhooks::reconcile();
	check( 'an HTTP site without an endpoint is left alone', empty( Cloud_Client::$calls ) );

	reset_site();
	Helpers::$token = '';
	Webhooks::reconcile();
	check( 'a disconnected site is left alone', empty( Cloud_Client::$calls ) );

	echo "\n== status ==\n";

	reset_site();
	Helpers::$token = '';
	check( 'a disconnected site is not_connected', 'not_connected' === Webhooks::status()['state'] );

	reset_site( 'http://joinotify.local' );
	$status = Webhooks::status();
	check( 'an HTTP site says why it has no endpoint', 'not_registered' === $status['state'] && 'joinotify_webhook_insecure' === $status['reason'] && false === $status['can_register'] );

	reset_site();
	update_option( Webhooks::LAST_ERROR_OPTION, array( 'code' => 'endpoint_origin_forbidden', 'message' => 'Moved.' ) );
	$status = Webhooks::status();
	check( 'a public site shows the last failure', 'endpoint_origin_forbidden' === $status['reason'] && 'Moved.' === $status['message'] && true === $status['can_register'] );

	reset_site();
	registered();
	update_option( Webhooks::LAST_RECEIVED_OPTION, 1796724000 );
	Cloud_Client::$queue[] = array( 200, array( 'data' => array( endpoint() ) ) );
	$status = Webhooks::status();
	check( 'a working endpoint is active', 'active' === $status['state'] && '2026-12-08T10:00:00.000Z' === $status['last_success_at'] );
	check( 'the last local delivery is an ISO date', '2026-12-08T10:00:00+00:00' === $status['last_received_at'] );
	Webhooks::status();
	check( 'the answer is cached', 1 === count( Cloud_Client::$calls ) );

	reset_site();
	registered();
	Cloud_Client::$queue[] = array( 200, array( 'data' => array( endpoint( array( 'active' => false, 'failureCount' => 7, 'disabledAt' => '2026-12-07T09:00:00.000Z' ) ) ) ) );
	$status = Webhooks::status();
	check( 'a disabled endpoint says so with its failures', 'disabled' === $status['state'] && 7 === $status['failure_count'] && '' !== $status['disabled_at'] );

	reset_site();
	registered();
	Cloud_Client::$queue[] = array( 401, array( 'error' => array( 'type' => 'unauthorized', 'message' => 'no' ) ) );
	$status = Webhooks::status();
	check( 'a refused read is unavailable, not cached', 'unavailable' === $status['state'] && false === get_transient( Webhooks::STATUS_TRANSIENT ) );

	echo "\n== test event ==\n";

	reset_site();
	check( 'without an endpoint the test is refused', is_wp_error( Webhooks::send_test() ) );

	registered();
	Cloud_Client::$queue[] = array( 200, array( 'data' => array( 'status' => 'delivered', 'responseStatus' => 200, 'durationMs' => 184 ) ) );
	$test = Webhooks::send_test();
	check( 'a delivered test answers delivered with its time', 'delivered' === $test['status'] && 184 === $test['duration_ms'] && 'POST /webhook-endpoints/ep_1/test' === methods()[0] );

	$test = Webhooks::test_result( array( 'status' => 'failed', 'responseStatus' => 401, 'error' => 'HTTP 401' ) );
	check( 'a failed test keeps the status the site answered', 'failed' === $test['status'] && 401 === $test['response_status'] );

	check( 'the platform test payload is recognized', Webhooks::is_test_event( array( 'joinotify_test' => true, 'messages' => array() ) ) );
	check( 'a real message is not a test', ! Webhooks::is_test_event( array( 'messages' => array( array( 'from' => '5541' ) ) ) ) );

	Webhooks::record_test();
	check( 'the test arrival is recorded', (int) get_option( Webhooks::LAST_TEST_OPTION ) > 0 );

	update_option( Webhooks::LAST_RECEIVED_OPTION, time() - 10 );
	$before = get_option( Webhooks::LAST_RECEIVED_OPTION );
	Webhooks::record_received();
	check( 'a delivery within a minute does not rewrite the option', $before === get_option( Webhooks::LAST_RECEIVED_OPTION ) );

	echo "\n== summary ==\n";
	echo "  {$assertions} assertions, {$failures} failures\n";

	exit( $failures > 0 ? 1 : 0 );
}
