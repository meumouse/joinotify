<?php

namespace MeuMouse\Joinotify\Api;

use MeuMouse\Joinotify\Core\Helpers;
use MeuMouse\Joinotify\Core\Logger;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * Register this site as a webhook endpoint of the Joinotify account.
 *
 * A `201` at send time only says the API accepted the message. Whether it
 * reached the device, was opened or was rejected — and whether a contact wrote
 * first, which is what opens the 24-hour window — only arrives by webhook.
 *
 * The site keeps one endpoint. Connecting makes sure it exists; reading its
 * status (Settings → General) checks it against the platform and puts back
 * what drifted — a new site address, a new event list, an endpoint removed on
 * the panel — at most every twelve hours. What the platform disabled after
 * repeated failures stays disabled until someone reactivates it, so a site
 * that keeps failing does not keep switching itself back on.
 *
 * @since 2.3.0
 * @version 2.8.1
 * @package MeuMouse\Joinotify\Api
 * @author MeuMouse.com
 */
class Webhooks {

    /**
     * Option holding the registered endpoint id.
     *
     * @var string
     */
    const ENDPOINT_OPTION = 'joinotify_webhook_endpoint_id';

    /**
     * Option holding the signing secret. Shown by the API only once, on creation.
     *
     * @var string
     */
    const SECRET_OPTION = 'joinotify_webhook_secret';

    /**
     * Option holding when the last verified delivery arrived (Unix time).
     *
     * @since 2.8.1
     * @var string
     */
    const LAST_RECEIVED_OPTION = 'joinotify_webhook_last_received';

    /**
     * Option holding when the last test event of the platform arrived (Unix time).
     *
     * @since 2.8.1
     * @var string
     */
    const LAST_TEST_OPTION = 'joinotify_webhook_last_test';

    /**
     * Option holding why the last registration failed: `code` and `message`.
     *
     * @since 2.8.1
     * @var string
     */
    const LAST_ERROR_OPTION = 'joinotify_webhook_last_error';

    /**
     * Transient caching the endpoint as the platform last described it.
     *
     * @since 2.8.1
     * @var string
     */
    const STATUS_TRANSIENT = 'joinotify_webhook_status';

    /**
     * Transient marking that the endpoint was checked against the platform recently.
     *
     * @since 2.8.1
     * @var string
     */
    const RECONCILE_TRANSIENT = 'joinotify_webhook_reconciled';

    /**
     * Events this site subscribes to.
     *
     * @var string[]
     */
    const EVENTS = array(
        'messages',
        'message_template_status_update',
        'message_template_quality_update',
        'template_category_update',
        'phone_number_quality_update',
    );


    /**
     * Events this site subscribes to, with what enabled features add.
     *
     * @since 2.5.0
     * @return string[]
     */
    public static function events() {
        /**
         * Filter the events the site's endpoint subscribes to — where the Joinotify Cloud sync adds
         * the consent changes it mirrors on the site's users.
         *
         * @since 2.5.0
         * @param string[] $events
         */
        $events = (array) apply_filters( 'Joinotify/Cloud_Api/Webhook_Events', self::EVENTS );

        return array_values( array_unique( array_map( 'strval', $events ) ) );
    }


    /**
     * Public URL the API delivers to.
     *
     * @since 2.3.0
     * @return string
     */
    public static function callback_url() {
        return rest_url( 'joinotify/v1/cloud/webhook' );
    }


    /**
     * Whether an endpoint is already registered for this site.
     *
     * @since 2.3.0
     * @return bool
     */
    public static function is_registered() {
        return '' !== self::endpoint_id() && '' !== self::get_secret();
    }


    /**
     * Id of the registered endpoint, empty when there is none.
     *
     * @since 2.8.1
     * @return string
     */
    public static function endpoint_id() {
        return (string) get_option( self::ENDPOINT_OPTION, '' );
    }


    /**
     * Signing secret stored at registration time.
     *
     * @since 2.3.0
     * @return string
     */
    public static function get_secret() {
        return (string) get_option( self::SECRET_OPTION, '' );
    }


    /**
     * Reject the URLs the API refuses before spending a request on them.
     *
     * Production endpoints must be public HTTPS: `http://` and private hosts are
     * declined, which is exactly the case on a local development site.
     *
     * @since 2.3.0
     * @param string $url | Callback URL.
     * @return true|\WP_Error
     */
    public static function validate_url( $url ) {
        $host = (string) wp_parse_url( $url, PHP_URL_HOST );
        $scheme = (string) wp_parse_url( $url, PHP_URL_SCHEME );

        if ( 'https' !== $scheme ) {
            return new \WP_Error( 'joinotify_webhook_insecure', __( 'Delivery reports need a public HTTPS address. This site is served over HTTP, so the webhook cannot be registered.', 'joinotify' ) );
        }

        $private = array( 'localhost', '127.0.0.1', '::1' );

        $is_private = in_array( strtolower( $host ), $private, true )
            || preg_match( '/^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.)/', $host )
            || preg_match( '/\.(local|internal|test)$/i', $host );

        if ( $is_private ) {
            return new \WP_Error( 'joinotify_webhook_private_host', __( 'Delivery reports need a publicly reachable address. Local and private hosts cannot receive them.', 'joinotify' ) );
        }

        return true;
    }


    /**
     * Make sure this site has a working endpoint with the account.
     *
     * An endpoint registered before is reused: it is created again only when
     * the platform no longer has it, and its address and events are corrected
     * when they drifted. Connecting is a deliberate act, so it also reactivates
     * an endpoint the platform disabled after failures. A failure is kept for
     * the status block of the connection card.
     *
     * @since 2.3.0
     * @version 2.8.1
     * @param bool $reactivate | Turn a disabled endpoint back on.
     * @return array|\WP_Error The endpoint as the platform describes it.
     */
    public static function register( $reactivate = true ) {
        $result = self::ensure( $reactivate );

        self::flush_status();

        if ( is_wp_error( $result ) ) {
            Logger::register_log( $result, 'ERROR' );

            update_option( self::LAST_ERROR_OPTION, array(
                'code' => $result->get_error_code(),
                'message' => $result->get_error_message(),
                'time' => time(),
            ), false );

            return $result;
        }

        delete_option( self::LAST_ERROR_OPTION );
        set_transient( self::RECONCILE_TRANSIENT, time(), 12 * HOUR_IN_SECONDS );

        return $result;
    }


    /**
     * Reuse, correct or create the endpoint; see register().
     *
     * @since 2.8.1
     * @param bool $reactivate | Turn a disabled endpoint back on.
     * @return array|\WP_Error
     */
    protected static function ensure( $reactivate ) {
        $url = self::callback_url();
        $valid = self::validate_url( $url );

        if ( is_wp_error( $valid ) ) {
            return $valid;
        }

        if ( self::is_registered() ) {
            $endpoint = self::fetch_endpoint( self::endpoint_id() );

            if ( is_wp_error( $endpoint ) ) {
                return $endpoint;
            }

            if ( null !== $endpoint ) {
                $changes = self::drift( $endpoint, $reactivate );

                return empty( $changes ) ? $endpoint : self::update_endpoint( self::endpoint_id(), $changes );
            }

            // Removed on the panel: the stored id and secret no longer mean anything.
            self::forget();
        }

        return self::create_endpoint( $url );
    }


    /**
     * What has to change on an endpoint for it to match this site.
     *
     * @since 2.8.1
     * @param array $endpoint | Endpoint as the platform describes it.
     * @param bool $reactivate | Whether a disabled endpoint is turned back on.
     * @return array Fields for a PATCH, empty when nothing drifted.
     */
    public static function drift( array $endpoint, $reactivate = false ) {
        $changes = array();

        if ( (string) ( $endpoint['url'] ?? '' ) !== self::callback_url() ) {
            $changes['url'] = self::callback_url();
        }

        $current = array_map( 'strval', (array) ( $endpoint['events'] ?? array() ) );
        $wanted = self::events();

        sort( $current );
        sort( $wanted );

        if ( $current !== $wanted ) {
            $changes['events'] = self::events();
        }

        if ( $reactivate && empty( $endpoint['active'] ) ) {
            $changes['active'] = true;
        }

        return $changes;
    }


    /**
     * Create the endpoint and store its id and secret.
     *
     * A key restricted to some numbers may only create an endpoint filtered to
     * one of them; when the unfiltered request is refused for that, it is made
     * again for the business account of the site's main number.
     *
     * @since 2.8.1
     * @param string $url | Callback URL.
     * @return array|\WP_Error
     */
    protected static function create_endpoint( $url ) {
        $payload = array(
            'name' => wp_parse_url( home_url(), PHP_URL_HOST ) . ' (Joinotify plugin)',
            'url' => $url,
            'events' => self::events(),
        );

        $result = self::call( 'POST', '/webhook-endpoints', $payload );

        $waba_id = (string) Helpers::cloud_waba_id();

        if ( is_wp_error( $result ) && 'forbidden' === $result->get_error_code() && '' !== $waba_id ) {
            $payload['wabaId'] = $waba_id;
            $result = self::call( 'POST', '/webhook-endpoints', $payload );
        }

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        $secret = (string) ( $result['secret'] ?? '' );

        if ( '' === $secret ) {
            return new \WP_Error( 'joinotify_webhook_no_secret', __( 'The API did not return a signing secret for this endpoint.', 'joinotify' ) );
        }

        update_option( self::ENDPOINT_OPTION, (string) ( $result['id'] ?? '' ) );
        update_option( self::SECRET_OPTION, $secret );

        unset( $result['secret'] );

        return $result;
    }


    /**
     * Read the registered endpoint from the platform.
     *
     * A site key only lists the endpoints it created, so one listing is enough.
     *
     * @since 2.8.1
     * @param string $id | Endpoint id.
     * @return array|null|\WP_Error The endpoint, null when the platform no longer has it.
     */
    public static function fetch_endpoint( $id ) {
        $result = self::call( 'GET', '/webhook-endpoints?limit=200' );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        foreach ( (array) $result as $endpoint ) {
            if ( is_array( $endpoint ) && (string) ( $endpoint['id'] ?? '' ) === (string) $id ) {
                return $endpoint;
            }
        }

        return null;
    }


    /**
     * Change the registered endpoint.
     *
     * @since 2.8.1
     * @param string $id | Endpoint id.
     * @param array $changes | Fields to change: url, events, active.
     * @return array|\WP_Error The endpoint after the change.
     */
    protected static function update_endpoint( $id, array $changes ) {
        return self::call( 'PATCH', '/webhook-endpoints/' . rawurlencode( $id ), $changes );
    }


    /**
     * Remove the registered endpoint and forget its secret.
     *
     * Removing it on the platform stops deliveries to a site that would only
     * answer them with a 401. A key that already lost access cannot remove it;
     * the platform then disables it after its failures.
     *
     * @since 2.3.0
     * @version 2.8.1
     * @param string $token | Key to remove it with, when it is not the stored one (the previous
     *     key while a new one replaces it).
     * @return bool
     */
    public static function unregister( $token = '' ) {
        $id = self::endpoint_id();

        if ( '' !== $id ) {
            Cloud_Client::request( 'DELETE', '/webhook-endpoints/' . rawurlencode( $id ), null, 15, array(), $token );
        }

        self::forget();

        return true;
    }


    /**
     * Forget the endpoint locally, leaving the platform alone.
     *
     * @since 2.8.1
     * @return void
     */
    protected static function forget() {
        delete_option( self::ENDPOINT_OPTION );
        delete_option( self::SECRET_OPTION );
        self::flush_status();
    }


    /**
     * Ask the platform to deliver a test event to this site right now.
     *
     * The platform answers with how the delivery went: the HTTP status this
     * site answered, the error and the time it took. The event itself is
     * recognized here and goes nowhere (see Webhook_Handler).
     *
     * @since 2.8.1
     * @return array|\WP_Error `status`, `response_status`, `error`, `duration_ms`.
     */
    public static function send_test() {
        if ( ! self::is_registered() ) {
            return new \WP_Error( 'joinotify_webhook_not_registered', __( 'Turn delivery reports on before testing them.', 'joinotify' ) );
        }

        $result = self::call( 'POST', '/webhook-endpoints/' . rawurlencode( self::endpoint_id() ) . '/test', array(), 30 );

        self::flush_status();

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        return self::test_result( $result );
    }


    /**
     * Turn the delivery of a test event into what the screen shows.
     *
     * @since 2.8.1
     * @param array $delivery | Delivery as the platform returns it.
     * @return array
     */
    public static function test_result( array $delivery ) {
        $status = (string) ( $delivery['status'] ?? '' );

        return array(
            'status' => 'delivered' === $status ? 'delivered' : 'failed',
            'response_status' => (int) ( $delivery['responseStatus'] ?? 0 ),
            'error' => (string) ( $delivery['error'] ?? '' ),
            'duration_ms' => (int) ( $delivery['durationMs'] ?? 0 ),
        );
    }


    /**
     * Turn an endpoint the platform disabled after failures back on.
     *
     * The platform also clears its failure count, so a single later failure
     * does not disable it again at once.
     *
     * @since 2.8.1
     * @return array|\WP_Error
     */
    public static function reactivate() {
        if ( ! self::is_registered() ) {
            return self::register();
        }

        $result = self::update_endpoint( self::endpoint_id(), array( 'active' => true ) );

        self::flush_status();

        return $result;
    }


    /**
     * Check the endpoint against the platform and put back what drifted.
     *
     * Registers it when it is missing and the address can receive deliveries,
     * corrects its address and events, and creates it again when the panel
     * removed it. A disabled endpoint is left disabled. Runs at most every
     * twelve hours unless forced, so opening the settings does not cost a call
     * to the platform each time.
     *
     * @since 2.8.1
     * @param bool $force | Skip the twelve-hour pause.
     * @return void
     */
    public static function reconcile( $force = false ) {
        if ( ! Helpers::cloud_api_ready() ) {
            return;
        }

        if ( ! $force && false !== get_transient( self::RECONCILE_TRANSIENT ) ) {
            return;
        }

        set_transient( self::RECONCILE_TRANSIENT, time(), 12 * HOUR_IN_SECONDS );

        if ( ! self::is_registered() && is_wp_error( self::validate_url( self::callback_url() ) ) ) {
            return;
        }

        self::register( false );
    }


    /**
     * Describe the delivery reports of this site for the connection card.
     *
     * `state` is one of:
     * - `active`: the platform delivers here;
     * - `disabled`: the platform stopped after repeated failures;
     * - `not_registered`: there is no endpoint, with `reason` and `message`;
     * - `unavailable`: the platform could not be asked;
     * - `not_connected`: the site has no Joinotify key.
     *
     * The platform's answer is kept for five minutes.
     *
     * @since 2.8.1
     * @param bool $force | Ask the platform again.
     * @return array
     */
    public static function status( $force = false ) {
        $base = array(
            'state' => 'not_connected',
            'reason' => '',
            'message' => '',
            'url' => self::callback_url(),
            'can_register' => ! is_wp_error( self::validate_url( self::callback_url() ) ),
            'failure_count' => 0,
            'disabled_at' => '',
            'last_success_at' => '',
            'last_received_at' => self::time_option( self::LAST_RECEIVED_OPTION ),
            'last_test_at' => self::time_option( self::LAST_TEST_OPTION ),
        );

        if ( ! Helpers::cloud_api_ready() ) {
            return $base;
        }

        if ( ! self::is_registered() ) {
            return array_merge( $base, self::not_registered_reason() );
        }

        $cached = $force ? false : get_transient( self::STATUS_TRANSIENT );

        if ( is_array( $cached ) ) {
            return array_merge( $base, $cached );
        }

        $endpoint = self::fetch_endpoint( self::endpoint_id() );

        if ( is_wp_error( $endpoint ) ) {
            return array_merge( $base, array(
                'state' => 'unavailable',
                'reason' => $endpoint->get_error_code(),
                'message' => $endpoint->get_error_message(),
            ) );
        }

        $state = self::endpoint_state( $endpoint );

        set_transient( self::STATUS_TRANSIENT, $state, 5 * MINUTE_IN_SECONDS );

        return array_merge( $base, $state );
    }


    /**
     * The status fields an endpoint answer stands for.
     *
     * @since 2.8.1
     * @param array|null $endpoint | Endpoint as the platform describes it, null when it is gone.
     * @return array
     */
    public static function endpoint_state( $endpoint ) {
        if ( ! is_array( $endpoint ) ) {
            return array(
                'state' => 'not_registered',
                'reason' => 'removed',
                'message' => __( 'The endpoint of this site was removed on the Joinotify panel.', 'joinotify' ),
            );
        }

        return array(
            'state' => empty( $endpoint['active'] ) ? 'disabled' : 'active',
            'reason' => '',
            'message' => '',
            'failure_count' => (int) ( $endpoint['failureCount'] ?? 0 ),
            'disabled_at' => (string) ( $endpoint['disabledAt'] ?? '' ),
            'last_success_at' => (string) ( $endpoint['lastSuccessAt'] ?? '' ),
        );
    }


    /**
     * Why the site has no endpoint: its address, or the last registration failure.
     *
     * @since 2.8.1
     * @return array `state`, `reason` and `message`.
     */
    protected static function not_registered_reason() {
        $valid = self::validate_url( self::callback_url() );

        if ( is_wp_error( $valid ) ) {
            return array(
                'state' => 'not_registered',
                'reason' => $valid->get_error_code(),
                'message' => $valid->get_error_message(),
            );
        }

        $error = get_option( self::LAST_ERROR_OPTION, array() );

        return array(
            'state' => 'not_registered',
            'reason' => is_array( $error ) ? (string) ( $error['code'] ?? '' ) : '',
            'message' => is_array( $error ) ? (string) ( $error['message'] ?? '' ) : '',
        );
    }


    /**
     * Verify a delivery signature.
     *
     * The timestamp is inside the HMAC on purpose: without it, a captured
     * delivery could be replayed forever. Anything older than the tolerance is
     * refused even when the signature itself matches.
     *
     * @since 2.3.0
     * @param string $body | Raw request body, before any parsing.
     * @param string $signature | `X-Joinotify-Signature-256` header.
     * @param string $timestamp | `X-Joinotify-Timestamp` header.
     * @return bool
     */
    public static function verify_signature( $body, $signature, $timestamp ) {
        $secret = self::get_secret();

        if ( '' === $secret || '' === $signature || '' === $timestamp ) {
            return false;
        }

        $tolerance = (int) apply_filters( 'Joinotify/Cloud_Api/Webhook_Tolerance', 300 );

        if ( abs( time() - (int) $timestamp ) > $tolerance ) {
            return false;
        }

        $expected = 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );

        return hash_equals( $expected, $signature );
    }


    /**
     * Note that a verified delivery arrived.
     *
     * Written at most once a minute, so a burst of statuses does not rewrite
     * the option for each one.
     *
     * @since 2.8.1
     * @return void
     */
    public static function record_received() {
        $now = time();

        if ( $now - (int) get_option( self::LAST_RECEIVED_OPTION, 0 ) >= MINUTE_IN_SECONDS ) {
            update_option( self::LAST_RECEIVED_OPTION, $now, false );
        }
    }


    /**
     * Note that the test event of the platform arrived.
     *
     * @since 2.8.1
     * @return void
     */
    public static function record_test() {
        update_option( self::LAST_TEST_OPTION, time(), false );
    }


    /**
     * Whether a delivered event is the platform's test event.
     *
     * @since 2.8.1
     * @param array $value | Event payload.
     * @return bool
     */
    public static function is_test_event( $value ) {
        return is_array( $value ) && ! empty( $value['joinotify_test'] );
    }


    /**
     * Drop the cached platform answer.
     *
     * @since 2.8.1
     * @return void
     */
    public static function flush_status() {
        delete_transient( self::STATUS_TRANSIENT );
    }


    /**
     * A stored Unix time as an ISO 8601 date, empty when there is none.
     *
     * @since 2.8.1
     * @param string $option | Option name.
     * @return string
     */
    protected static function time_option( $option ) {
        $time = (int) get_option( $option, 0 );

        return $time > 0 ? gmdate( 'c', $time ) : '';
    }


    /**
     * Call the webhook API and unwrap its `data`.
     *
     * A refusal becomes a WP_Error whose code is the platform's error type
     * (`forbidden`, `endpoint_origin_forbidden`, `not_found`...), with a
     * sentence the connection card can show for the ones a site can fix.
     *
     * @since 2.8.1
     * @param string $method | HTTP method.
     * @param string $path | API path.
     * @param array|null $body | JSON body.
     * @param int $timeout | Timeout in seconds.
     * @return array|\WP_Error
     */
    protected static function call( $method, $path, $body = null, $timeout = 15 ) {
        $response = Cloud_Client::request( $method, $path, $body, $timeout );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        $decoded = is_array( $decoded ) ? $decoded : array();

        if ( $code >= 200 && $code < 300 ) {
            return isset( $decoded['data'] ) && is_array( $decoded['data'] ) ? $decoded['data'] : array();
        }

        return self::api_error( $code, $decoded );
    }


    /**
     * Turn a refused webhook API call into a WP_Error.
     *
     * @since 2.8.1
     * @param int $code | HTTP status.
     * @param array $body | Decoded response body.
     * @return \WP_Error
     */
    public static function api_error( $code, array $body ) {
        $type = (string) ( $body['error']['type'] ?? '' );
        $message = (string) ( $body['error']['message'] ?? '' );

        if ( 'endpoint_origin_forbidden' === $type ) {
            $message = __( 'The address of this site is not the one connected on the Joinotify panel, so the platform will not deliver here. Connect the site again from its current address.', 'joinotify' );
        } elseif ( 401 === $code ) {
            $message = __( 'The Joinotify API refused the key of this site.', 'joinotify' );
        } elseif ( '' === $message ) {
            $message = __( 'The webhook endpoint could not be registered.', 'joinotify' );
        }

        return new \WP_Error( '' !== $type ? $type : 'joinotify_webhook_http_' . $code, $message, array( 'status' => $code ) );
    }
}
