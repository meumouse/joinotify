<?php

namespace MeuMouse\Joinotify\Rest;

use MeuMouse\Joinotify\Api\Webhooks;
use WP_REST_Request;

defined('ABSPATH') || exit;

/**
 * Status and actions of the delivery reports, for the connection card of Settings → General.
 *
 * `GET` describes the site's webhook endpoint, first putting back what drifted
 * on the platform (at most every twelve hours, see Webhooks::reconcile()).
 * Asking with `refresh=true` skips both the pause and the five-minute cache.
 *
 * `POST` takes `action`:
 * - `register`: create the endpoint, or correct and reactivate the one there is;
 * - `test`: have the platform deliver a test event now, answered under `test`;
 * - `reactivate`: turn on an endpoint the platform disabled after failures.
 *
 * Every answer carries the status under `webhook`. It is read here, on demand,
 * and never in the settings bootstrap, so opening the settings does not cost a
 * call to the platform.
 *
 * @since 2.8.1
 */
class Cloud_Webhook_Settings extends Abstract_Route {

    /**
     * Route path.
     *
     * @var string
     */
    protected $route = '/admin/cloud/webhook';

    /**
     * Allowed HTTP methods.
     *
     * @var string
     */
    protected $methods = 'GET, POST';


    /**
     * Handle the request.
     *
     * @since 2.8.1
     * @param WP_REST_Request $request REST request instance.
     * @return \WP_REST_Response
     */
    public function handle( WP_REST_Request $request ) {
        if ( 'GET' === $request->get_method() ) {
            $refresh = 'true' === (string) $request->get_param('refresh');

            Webhooks::reconcile( $refresh );

            return $this->success_response( array(
                'webhook' => Webhooks::status( $refresh ),
            ) );
        }

        $payload = $request->get_json_params();
        $action = is_array( $payload ) && isset( $payload['action'] ) ? sanitize_key( (string) $payload['action'] ) : '';

        switch ( $action ) {
            case 'register':
                $result = Webhooks::register();
                $message = __( 'Delivery reports are on.', 'joinotify' );
                break;

            case 'reactivate':
                $result = Webhooks::reactivate();
                $message = __( 'Delivery reports are back on.', 'joinotify' );
                break;

            case 'test':
                $result = Webhooks::send_test();
                $message = is_array( $result ) && 'delivered' === ( $result['status'] ?? '' )
                    ? __( 'The test event reached this site.', 'joinotify' )
                    : __( 'The test event did not reach this site.', 'joinotify' );
                break;

            default:
                return $this->error_response( __( 'Unknown action.', 'joinotify' ), array(
                    'webhook' => Webhooks::status(),
                ) );
        }

        if ( is_wp_error( $result ) ) {
            return $this->error_response( $result->get_error_message(), array(
                'error_code' => $result->get_error_code(),
                'webhook' => Webhooks::status( true ),
            ) );
        }

        $data = array(
            'message' => $message,
            'webhook' => Webhooks::status( true ),
        );

        if ( 'test' === $action ) {
            $data['test'] = $result;
        }

        return $this->success_response( $data );
    }
}
