<?php

namespace MeuMouse\Joinotify\Api;

use MeuMouse\Joinotify\Core\Helpers;
use MeuMouse\Joinotify\Core\Logger;
use MeuMouse\Joinotify\Core\Message_History;
use MeuMouse\Joinotify\Core\Notification_Queue;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * Client for the official WhatsApp Cloud API exposed by Joinotify.
 *
 * This is the migration target that replaces the Evolution/slots-manager relay
 * in the retired relay. Authentication is a single account-level bearer token
 * (`sk_live_...`), the origin number is a `phone_number_id`, and every business
 * initiated message outside the 24h session window requires an approved
 * template (see send_template()).
 *
 * The send methods keep the same signatures and return contract as their
 * Controller counterparts (int response code, or the normalized details array
 * when $return_details is true) so Api\Transport can route to either transport
 * transparently. Shared history/retry plumbing comes from Message_Dispatch.
 *
 * @since 1.4.8
 * @package MeuMouse\Joinotify\Api
 * @author MeuMouse.com
 */
class Cloud_Client {

    use Message_Dispatch;

    /**
     * Single simplified send route.
     *
     * Text and template share one path: what tells them apart is the `type` in
     * the body, not the URL. The per-type routes this client used to call
     * (`/messages/send/text`, `/messages/send/template`) no longer exist.
     *
     * @since 2.3.0
     * @var string
     */
    const SEND_PATH = '/messages';

    /**
     * Base URL for the Cloud API.
     *
     * @since 1.4.8
     * @return string
     */
    public static function base_url() {
        $base = defined('JOINOTIFY_CLOUD_API_BASE_URL') ? JOINOTIFY_CLOUD_API_BASE_URL : 'https://api.joinotify.com';

        /**
         * Filter the Cloud API base URL.
         *
         * @since 1.4.8
         * @param string $base
         */
        return untrailingslashit( (string) apply_filters( 'Joinotify/Cloud_Api/Base_Url', $base ) );
    }


    /**
     * Whether verbose dev logging is on.
     *
     * @since 1.4.8
     * @return bool
     */
    protected static function dev_mode() {
        return defined('JOINOTIFY_DEV_MODE') && JOINOTIFY_DEV_MODE;
    }


    /**
     * Resolve the origin `phone_number_id` for a sender.
     *
     * Prefers the per-number id stored by the sender sync, which is what makes
     * multi-number accounts work. Falls back to the account-level default when
     * the sender carries no mapping yet.
     *
     * @since 1.4.8
     * @version 2.3.0
     * @param string $sender | Sender phone number (digits).
     * @return string
     */
    public static function resolve_phone_number_id( $sender ) {
        $sender = preg_replace( '/\D/', '', (string) $sender );

        if ( class_exists( '\MeuMouse\Joinotify\Core\Phone_Manager' ) && method_exists( '\MeuMouse\Joinotify\Core\Phone_Manager', 'get_phone_number_id' ) ) {
            $mapped = \MeuMouse\Joinotify\Core\Phone_Manager::get_phone_number_id( $sender );

            if ( is_string( $mapped ) && '' !== $mapped ) {
                return $mapped;
            }
        }

        return Helpers::cloud_phone_number_id();
    }


    /**
     * Perform an authenticated request against the Cloud API.
     *
     * @since 1.4.8
     * @version 2.8.1
     * @param string $method | HTTP method.
     * @param string $path | Path beginning with a slash (e.g. '/messages').
     * @param array|null $body | JSON body for write requests.
     * @param int $timeout | Request timeout in seconds.
     * @param array<string,string> $headers | Extra headers (e.g. an `Idempotency-Key`). They never
     *     replace the credential or the content type.
     * @param string $token | Key to use instead of the stored one, e.g. the previous key while a
     *     new one replaces it, to clean up what the old key created.
     * @return array|\WP_Error | Raw wp_remote_* response or WP_Error.
     */
    public static function request( $method, $path, $body = null, $timeout = 30, $headers = array(), $token = '' ) {
        $token = '' !== (string) $token ? (string) $token : Helpers::cloud_api_token();

        if ( '' === $token ) {
            return new \WP_Error( 'joinotify_cloud_no_token', __( 'No WhatsApp Cloud API token is configured.', 'joinotify' ) );
        }

        $args = array(
            'method' => strtoupper( $method ),
            'headers' => array_merge( is_array( $headers ) ? $headers : array(), array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ) ),
            'timeout' => $timeout,
        );

        if ( null !== $body ) {
            $args['body'] = wp_json_encode( $body );
        }

        return wp_remote_request( self::base_url() . $path, $args );
    }


    /**
     * Parse a send response into a normalized shape across both the simplified
     * endpoints (Joinotify envelope, 201 + data.messages[].id) and the Meta
     * mirror (Meta's raw body, 200 + messages[].id).
     *
     * @since 1.4.8
     * @version 2.4.2
     * @param array|\WP_Error $response | wp_remote_* response.
     * @return array{code:int,wamid:string,error_type:string,meta_code:int,retry_after:int,error_detail:string}
     */
    protected static function parse_send_response( $response ) {
        if ( is_wp_error( $response ) ) {
            return array( 'code' => 0, 'wamid' => '', 'error_type' => $response->get_error_message(), 'meta_code' => 0, 'retry_after' => 0, 'error_detail' => '' );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        $body = is_array( $body ) ? $body : array();

        // WAMID lives in data.messages[0].id (simplified) or messages[0].id (mirror).
        $messages = $body['data']['messages'] ?? ( $body['messages'] ?? array() );
        $wamid = ( is_array( $messages ) && isset( $messages[0]['id'] ) ) ? (string) $messages[0]['id'] : '';

        // Error type / Meta business-rule code, if any.
        $error_type = isset( $body['error']['type'] ) ? (string) $body['error']['type'] : '';
        $meta_code = 0;

        if ( isset( $body['error']['meta']['error']['code'] ) ) {
            $meta_code = (int) $body['error']['meta']['error']['code'];
        } elseif ( isset( $body['error']['code'] ) ) {
            // Meta mirror surfaces the raw Meta error directly.
            $meta_code = (int) $body['error']['code'];
        }

        $retry_after = (int) wp_remote_retrieve_header( $response, 'retry-after' );

        return array(
            'code' => $code,
            'wamid' => $wamid,
            'error_type' => $error_type,
            'meta_code' => $meta_code,
            'retry_after' => $retry_after,
            'error_detail' => self::extract_error_detail( $body ),
        );
    }


    /**
     * Read the explanation WhatsApp gave for a refused send.
     *
     * The failure code only says which family an error belongs to. What went
     * wrong — a template parameter with a line break, a variable Meta could not
     * match, an account without a payment method — lives in Meta's own message
     * and its `error_data.details`, which the simplified endpoints nest under
     * `error.meta.error` and the Meta mirror returns as `error` itself.
     *
     * @since 2.4.2
     * @param array $body | Decoded response body.
     * @return string Empty when the response carries no explanation.
     */
    protected static function extract_error_detail( $body ) {
        $error = isset( $body['error'] ) && is_array( $body['error'] ) ? $body['error'] : array();
        $meta_error = isset( $error['meta']['error'] ) && is_array( $error['meta']['error'] ) ? $error['meta']['error'] : $error;

        $message = isset( $meta_error['message'] ) && is_scalar( $meta_error['message'] ) ? trim( (string) $meta_error['message'] ) : '';
        $details = isset( $meta_error['error_data']['details'] ) && is_scalar( $meta_error['error_data']['details'] ) ? trim( (string) $meta_error['error_data']['details'] ) : '';

        // Joinotify's envelope message is the fallback when Meta said nothing.
        if ( '' === $message && '' === $details && isset( $error['message'] ) && is_scalar( $error['message'] ) ) {
            $message = trim( (string) $error['message'] );
        }

        if ( '' !== $message && '' !== $details && false === strpos( $message, $details ) ) {
            $detail = $message . ': ' . $details;
        } else {
            $detail = '' !== $message ? $message : $details;
        }

        return substr( sanitize_text_field( $detail ), 0, 300 );
    }


    /**
     * Cloud-specific retry policy.
     *
     * Only transient failures are worth repeating: 429 (rate limit) and 5xx.
     * Authentication, permission, not-found, missing-number and validation
     * errors (401/403/404/409/422) never resolve on retry — the caller must
     * fix configuration or switch to a template.
     *
     * @since 1.4.8
     * @param int $response_code | HTTP response code.
     * @return bool
     */
    protected static function should_retry_response_code( $response_code ) {
        $response_code = (int) $response_code;

        if ( 0 === $response_code ) {
            return true; // transport failure (could not reach the API)
        }

        if ( 429 === $response_code ) {
            return true;
        }

        return $response_code >= 500;
    }


    /**
     * Human-readable, actionable error label for a failed send.
     *
     * @since 1.4.8
     * @param array $parsed | Result of parse_send_response().
     * @return string
     */
    protected static function describe_error( $parsed ) {
        // 24h window closed — a free-form message will never be delivered; a
        // template is required. This is the single most common production error.
        if ( Send_Error::WINDOW_CLOSED_META_CODE === (int) $parsed['meta_code'] ) {
            return Send_Error::WINDOW_CLOSED;
        }

        if ( in_array( (int) $parsed['meta_code'], array( 132000, 132001, 132005, 132007, 132012, 132015, 132016 ), true ) ) {
            return 'template_error_' . $parsed['meta_code'];
        }

        if ( '' !== $parsed['error_type'] ) {
            return $parsed['error_type'];
        }

        return 'http_' . (int) $parsed['code'];
    }


    /**
     * Send a plain text message (only deliverable inside the 24h window).
     *
     * @since 1.4.8
     * @param string $sender | Origin phone number.
     * @param string $receiver | Recipient phone number.
     * @param string $message | Message body.
     * @param int $timestamp_delay | Ignored on the Cloud API (kept for signature parity).
     * @param bool $queue_on_failure | Enqueue retry item on failure.
     * @param bool $return_details | Return normalized details instead of response code.
     * @return int|array
     */
    public static function send_message_text( $sender, $receiver, $message, $timestamp_delay = 0, $queue_on_failure = true, $return_details = false ) {
        $sender = preg_replace( '/\D/', '', (string) $sender );
        $receiver = joinotify_prepare_receiver( $receiver );
        $message = joinotify_convert_html_to_whatsapp( $message );

        $fields = array(
            'message_type' => 'text',
            'sender' => $sender,
            'receiver' => $receiver,
            'content' => $message,
        );

        $guard = self::guard_send( $sender, $return_details, $fields, $queue_on_failure, 'text', array(
            'sender' => $sender,
            'receiver' => $receiver,
            'message' => $message,
            'delay' => $timestamp_delay,
        ));

        if ( null !== $guard ) {
            return $guard;
        }

        $body = array(
            'type' => 'text',
            'to' => $receiver,
            'body' => $message,
            'previewUrl' => (bool) apply_filters( 'Joinotify/API/Send_Message_Text/Link_Preview', true ),
        );

        $from = self::resolve_phone_number_id( $sender );

        if ( '' !== $from ) {
            $body['from'] = $from;
        }

        $response = self::request( 'POST', self::SEND_PATH, $body );

        return self::finish_send( $response, $fields, $return_details, $queue_on_failure, 'text', array(
            'sender' => $sender,
            'receiver' => $receiver,
            'message' => $message,
            'delay' => $timestamp_delay,
        ));
    }


    /**
     * Send a media message (image, video, document) through the Meta mirror.
     *
     * Audio is routed to send_whatsapp_audio() to match Controller semantics.
     *
     * Only a link is kept as the history's media URL: a local attachment comes
     * in as base64, and those bytes are neither a URL nor anything a resend
     * from the history could send again.
     *
     * @since 1.4.8
     * @version 2.7.0
     * @param string $sender | Origin phone number.
     * @param string $receiver | Recipient phone number.
     * @param string $media_type | image|video|document|audio.
     * @param string $media | Public media URL.
     * @param string $caption | Optional caption.
     * @param int $timestamp_delay | Ignored on the Cloud API.
     * @param bool $queue_on_failure | Enqueue retry item on failure.
     * @param bool $return_details | Return normalized details instead of response code.
     * @param string $file_name | Optional document file name.
     * @return int|array
     */
    public static function send_message_media( $sender, $receiver, $media_type, $media, $caption = '', $timestamp_delay = 0, $queue_on_failure = true, $return_details = false, $file_name = '' ) {
        $sender = preg_replace( '/\D/', '', (string) $sender );
        $receiver = joinotify_prepare_receiver( $receiver );
        $caption = joinotify_convert_html_to_whatsapp( $caption );

        if ( 'audio' === $media_type ) {
            return self::send_whatsapp_audio( $sender, $receiver, $media, $timestamp_delay, $queue_on_failure, $return_details );
        }

        $fields = array(
            'message_type' => 'media',
            'sender' => $sender,
            'receiver' => $receiver,
            'media_type' => $media_type,
            'media_url' => preg_match( '#^https?://#i', (string) $media ) ? $media : '',
            'content' => $caption,
        );

        $queue_payload = array(
            'sender' => $sender,
            'receiver' => $receiver,
            'media_type' => $media_type,
            'media' => $media,
            'caption' => $caption,
            'delay' => $timestamp_delay,
            'file_name' => $file_name,
        );

        $guard = self::guard_send( $sender, $return_details, $fields, $queue_on_failure, 'media', $queue_payload );

        if ( null !== $guard ) {
            return $guard;
        }

        // The Meta mirror requires the phone_number_id in the path.
        $phone_number_id = self::resolve_phone_number_id( $sender );

        if ( '' === $phone_number_id ) {
            $details = self::build_response_details( 0, false, false, 'missing_phone_number_id' );
            return self::record_and_return( $fields, $details, $return_details );
        }

        // The Cloud API only accepts a public URL or a pre-uploaded mediaId — never
        // raw bytes. A workflow attachment for a local file arrives here base64
        // encoded (see Workflow_Processor::send_whatsapp_attachments), so it must
        // be uploaded first to obtain a mediaId.
        if ( preg_match( '#^https?://#i', (string) $media ) ) {
            $media_object = array( 'link' => $media );
        } else {
            $bytes = base64_decode( (string) $media, true );

            if ( false === $bytes || '' === $bytes ) {
                $details = self::build_response_details( 0, false, false, 'invalid_media' );
                return self::record_and_return( $fields, $details, $return_details );
            }

            $upload = self::upload_media( $phone_number_id, $bytes, self::guess_mime( $file_name, $media_type ), '' !== $file_name ? $file_name : 'file' );

            if ( is_wp_error( $upload ) ) {
                $queued = $queue_on_failure ? Notification_Queue::enqueue( 'media', $queue_payload, $upload->get_error_message() ) : false;
                $details = self::build_response_details( 0, false, true, $upload->get_error_message(), $queued );
                return self::record_and_return( $fields, $details, $return_details );
            }

            $media_object = array( 'id' => $upload );
        }

        if ( in_array( $media_type, array( 'image', 'video', 'document' ), true ) && '' !== $caption ) {
            $media_object['caption'] = $caption;
        }

        if ( 'document' === $media_type && '' !== $file_name ) {
            $media_object['filename'] = $file_name;
        }

        $body = array(
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $receiver,
            'type' => $media_type,
            $media_type => $media_object,
        );

        $response = self::request( 'POST', '/v1/' . rawurlencode( $phone_number_id ) . '/messages', $body, 60 );

        return self::finish_send( $response, $fields, $return_details, $queue_on_failure, 'media', $queue_payload );
    }


    /**
     * Send an audio message (voice note when OGG/OPUS) through the Meta mirror.
     *
     * @since 1.4.8
     * @param string $sender | Origin phone number.
     * @param string $receiver | Recipient phone number.
     * @param string $audio | Public audio URL.
     * @param int $timestamp_delay | Ignored on the Cloud API.
     * @param bool $queue_on_failure | Enqueue retry item on failure.
     * @param bool $return_details | Return normalized details instead of response code.
     * @return int|array
     */
    public static function send_whatsapp_audio( $sender, $receiver, $audio, $timestamp_delay = 0, $queue_on_failure = true, $return_details = false ) {
        $sender = preg_replace( '/\D/', '', (string) $sender );
        $receiver = joinotify_prepare_receiver( $receiver );

        $fields = array(
            'message_type' => 'audio',
            'sender' => $sender,
            'receiver' => $receiver,
            'media_type' => 'audio',
            'media_url' => $audio,
        );

        $queue_payload = array(
            'sender' => $sender,
            'receiver' => $receiver,
            'audio' => $audio,
            'delay' => $timestamp_delay,
        );

        $guard = self::guard_send( $sender, $return_details, $fields, $queue_on_failure, 'audio', $queue_payload );

        if ( null !== $guard ) {
            return $guard;
        }

        $phone_number_id = self::resolve_phone_number_id( $sender );

        if ( '' === $phone_number_id ) {
            $details = self::build_response_details( 0, false, false, 'missing_phone_number_id' );
            return self::record_and_return( $fields, $details, $return_details );
        }

        $body = array(
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $receiver,
            'type' => 'audio',
            'audio' => array( 'link' => $audio ),
        );

        $response = self::request( 'POST', '/v1/' . rawurlencode( $phone_number_id ) . '/messages', $body );

        return self::finish_send( $response, $fields, $return_details, $queue_on_failure, 'audio', $queue_payload );
    }


    /**
     * Send an approved template message. This is the only way to reach a
     * recipient outside the 24h session window.
     *
     * The history row carries the message as the recipient read it — the
     * template text with the parameter values in place — and its `meta` keeps
     * the template name, language and each parameter, on every return path.
     *
     * Every text parameter is held to Meta's one-line rule before anything
     * else, whoever built the components.
     *
     * @since 1.4.8
     * @version 2.4.2
     * @param string $sender | Origin phone number.
     * @param string $receiver | Recipient phone number.
     * @param string $template_name | Approved template name.
     * @param string $language | Template language code (e.g. pt_BR).
     * @param array $components | Meta components array (parameters already resolved).
     * @param int $timestamp_delay | Ignored on the Cloud API.
     * @param bool $queue_on_failure | Enqueue retry item on failure.
     * @param bool $return_details | Return normalized details instead of response code.
     * @return int|array
     */
    public static function send_message_template( $sender, $receiver, $template_name, $language = 'pt_BR', $components = array(), $timestamp_delay = 0, $queue_on_failure = true, $return_details = false ) {
        $sender = preg_replace( '/\D/', '', (string) $sender );
        $receiver = joinotify_prepare_receiver( $receiver );
        $template_name = sanitize_text_field( (string) $template_name );
        $language = '' !== trim( (string) $language ) ? trim( (string) $language ) : 'pt_BR';

        // Meta refuses a parameter with a line break, a tab or more than four
        // spaces in a row (132018). Workflow values arrive flat already; this
        // covers every other caller, and the retry queue and the history below
        // both keep the flattened values that actually go out.
        $components = Template_Repository::flatten_components( $components );

        // Described before any early return, so a refused or queued send is
        // recorded with the same detail as a delivered one.
        $fields = array_merge( array(
            'message_type' => 'template',
            'sender' => $sender,
            'receiver' => $receiver,
        ), self::describe_template( $template_name, $language, $components ) );

        $queue_payload = array(
            'sender' => $sender,
            'receiver' => $receiver,
            'template_name' => $template_name,
            'language' => $language,
            'components' => $components,
            'delay' => $timestamp_delay,
        );

        if ( '' === $template_name ) {
            $details = self::build_response_details( 0, false, false, 'missing_template_name' );
            return self::record_and_return( $fields, $details, $return_details );
        }

        $guard = self::guard_send( $sender, $return_details, $fields, $queue_on_failure, 'template', $queue_payload );

        if ( null !== $guard ) {
            return $guard;
        }

        $body = array(
            'type' => 'template',
            'to' => $receiver,
            'name' => $template_name,
            'language' => $language,
        );

        if ( is_array( $components ) && ! empty( $components ) ) {
            $body['components'] = $components;
        }

        $from = self::resolve_phone_number_id( $sender );

        if ( '' !== $from ) {
            $body['from'] = $from;
        }

        $response = self::request( 'POST', self::SEND_PATH, $body );

        return self::finish_send( $response, $fields, $return_details, $queue_on_failure, 'template', $queue_payload );
    }


    /**
     * Build the history and debug-log fields of a template send.
     *
     * Login codes are masked: a send tagged with the `otp` source, or any
     * AUTHENTICATION template, never has its values written down.
     *
     * @since 2.4.1
     * @param string $template_name | Template name.
     * @param string $language | Template language code.
     * @param array  $components | Meta components payload being sent.
     * @return array{content:string,meta:array}
     */
    protected static function describe_template( $template_name, $language, $components ) {
        $context = Message_History::get_context();
        $is_otp = 'otp' === ( $context['source'] ?? '' );
        $rendered = Template_Repository::render( $template_name, $language, is_array( $components ) ? $components : array(), $is_otp );

        $template = array(
            'name' => $template_name,
            'language' => $language,
            'text' => $rendered['text'],
            'rendered_from' => $rendered['rendered_from'],
            'masked' => $rendered['masked'],
            'parameters' => $rendered['parameters'],
            'components' => $rendered['components'],
        );

        /**
         * Filter the template details kept in the message history and the debug log.
         *
         * Runs once per send, before anything is written, so redacting a value
         * here removes it from both stores. The payload sent to WhatsApp is not
         * affected.
         *
         * @since 2.4.1
         * @param array $template {
         *     @type string $name          Template name.
         *     @type string $language      Template language code.
         *     @type string $text          Message as the recipient reads it.
         *     @type string $rendered_from 'snapshot' or 'fallback'.
         *     @type bool   $masked        Whether the values were masked.
         *     @type array  $parameters    One entry per value: component, index, key, value.
         *     @type array  $components    Components payload as sent (masked when $masked).
         * }
         * @param array $context Dispatch context (source, workflow_id, ...).
         */
        $template = apply_filters( 'Joinotify/Api/Template_Dispatch_Log', $template, $context );
        $template = is_array( $template ) ? $template : array();

        $text = (string) ( $template['text'] ?? '' );
        unset( $template['text'] );

        return array(
            'content' => '' !== $text ? $text : $template_name,
            'meta' => array( 'template' => $template ),
        );
    }


    /**
     * Send any Meta message payload through the mirror.
     *
     * The simplified shortcuts for interactive, location, contact, reaction and
     * sticker messages are still announced as planned by the API, so every one
     * of these types goes out through `/v1/{phone_number_id}/messages` in Meta's
     * own dialect. History and retry behave exactly like the other send paths.
     *
     * The history row keeps the Meta object as JSON in its `meta` (`raw`), so
     * a resend from the history screen sends the same message, not its preview.
     *
     * @since 2.3.0
     * @version 2.7.0
     * @param string $sender | Origin phone number.
     * @param string $receiver | Recipient phone number.
     * @param string $type | Meta message type (interactive, location, contacts, reaction, sticker).
     * @param array $content | Type-specific object, e.g. the `interactive` body.
     * @param string $preview | Short text stored in the message history.
     * @param bool $queue_on_failure | Enqueue retry item on failure.
     * @param bool $return_details | Return normalized details instead of response code.
     * @return int|array
     */
    public static function send_raw_message( $sender, $receiver, $type, $content, $preview = '', $queue_on_failure = true, $return_details = false ) {
        $sender = preg_replace( '/\D/', '', (string) $sender );
        $receiver = joinotify_prepare_receiver( $receiver );
        $type = sanitize_key( $type );

        $fields = array(
            // The history only knows four kinds; these all read as text there.
            'message_type' => 'text',
            'sender' => $sender,
            'receiver' => $receiver,
            'content' => '' !== $preview ? $preview : $type,
            // Encoded as one string: the object nests deeper than the `meta`
            // column keeps, and its keys must reach WhatsApp untouched. One
            // past the column's length cap no longer decodes, and is simply
            // not offered for a resend.
            'meta' => array(
                'raw' => array(
                    'type' => $type,
                    'content' => (string) wp_json_encode( $content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
                ),
            ),
        );

        $queue_payload = array(
            'sender' => $sender,
            'receiver' => $receiver,
            'raw_type' => $type,
            'raw_content' => $content,
            'preview' => $preview,
            'delay' => 0,
        );

        $guard = self::guard_send( $sender, $return_details, $fields, $queue_on_failure, 'raw', $queue_payload );

        if ( null !== $guard ) {
            return $guard;
        }

        $phone_number_id = self::resolve_phone_number_id( $sender );

        if ( '' === $phone_number_id ) {
            $details = self::build_response_details( 0, false, false, 'missing_phone_number_id' );
            return self::record_and_return( $fields, $details, $return_details );
        }

        $body = array(
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $receiver,
            'type' => $type,
            $type => $content,
        );

        $response = self::request( 'POST', '/v1/' . rawurlencode( $phone_number_id ) . '/messages', $body );

        return self::finish_send( $response, $fields, $return_details, $queue_on_failure, 'raw', $queue_payload );
    }


    /**
     * Send up to three reply buttons under a message.
     *
     * @since 2.3.0
     * @param string $sender | Origin phone number.
     * @param string $receiver | Recipient phone number.
     * @param string $body_text | Message body.
     * @param array $buttons | List of ['id' => string, 'title' => string].
     * @param string $header | Optional text header.
     * @param string $footer | Optional footer.
     * @param bool $queue_on_failure | Enqueue retry item on failure.
     * @param bool $return_details | Return normalized details instead of response code.
     * @return int|array
     */
    public static function send_interactive_buttons( $sender, $receiver, $body_text, $buttons, $header = '', $footer = '', $queue_on_failure = true, $return_details = false ) {
        $rows = array();

        // Meta caps reply buttons at three and the title at 20 characters.
        foreach ( array_slice( (array) $buttons, 0, 3 ) as $index => $button ) {
            $title = trim( (string) ( $button['title'] ?? '' ) );

            if ( '' === $title ) {
                continue;
            }

            $rows[] = array(
                'type' => 'reply',
                'reply' => array(
                    'id' => (string) ( $button['id'] ?? 'btn_' . ( (int) $index + 1 ) ),
                    'title' => mb_substr( $title, 0, 20 ),
                ),
            );
        }

        $content = self::interactive_shell( 'button', $body_text, $header, $footer );
        $content['action'] = array( 'buttons' => $rows );

        return self::send_raw_message( $sender, $receiver, 'interactive', $content, $body_text, $queue_on_failure, $return_details );
    }


    /**
     * Send a selectable list of options.
     *
     * @since 2.3.0
     * @param string $sender | Origin phone number.
     * @param string $receiver | Recipient phone number.
     * @param string $body_text | Message body.
     * @param string $button_label | Label of the button that opens the list.
     * @param array $sections | List of ['title' => string, 'rows' => [['id','title','description']]].
     * @param string $header | Optional text header.
     * @param string $footer | Optional footer.
     * @param bool $queue_on_failure | Enqueue retry item on failure.
     * @param bool $return_details | Return normalized details instead of response code.
     * @return int|array
     */
    public static function send_interactive_list( $sender, $receiver, $body_text, $button_label, $sections, $header = '', $footer = '', $queue_on_failure = true, $return_details = false ) {
        $clean_sections = array();

        foreach ( (array) $sections as $section ) {
            $rows = array();

            foreach ( (array) ( $section['rows'] ?? array() ) as $index => $row ) {
                $title = trim( (string) ( $row['title'] ?? '' ) );

                if ( '' === $title ) {
                    continue;
                }

                $entry = array(
                    'id' => (string) ( $row['id'] ?? 'row_' . ( (int) $index + 1 ) ),
                    'title' => mb_substr( $title, 0, 24 ),
                );

                if ( ! empty( $row['description'] ) ) {
                    $entry['description'] = mb_substr( (string) $row['description'], 0, 72 );
                }

                $rows[] = $entry;
            }

            if ( empty( $rows ) ) {
                continue;
            }

            $clean_sections[] = array(
                'title' => mb_substr( (string) ( $section['title'] ?? '' ), 0, 24 ),
                'rows' => $rows,
            );
        }

        $content = self::interactive_shell( 'list', $body_text, $header, $footer );
        $content['action'] = array(
            'button' => mb_substr( (string) $button_label, 0, 20 ),
            'sections' => $clean_sections,
        );

        return self::send_raw_message( $sender, $receiver, 'interactive', $content, $body_text, $queue_on_failure, $return_details );
    }


    /**
     * Send a message with a single call-to-action link button.
     *
     * @since 2.3.0
     * @param string $sender | Origin phone number.
     * @param string $receiver | Recipient phone number.
     * @param string $body_text | Message body.
     * @param string $display_text | Button label.
     * @param string $url | Destination URL.
     * @param string $header | Optional text header.
     * @param string $footer | Optional footer.
     * @param bool $queue_on_failure | Enqueue retry item on failure.
     * @param bool $return_details | Return normalized details instead of response code.
     * @return int|array
     */
    public static function send_interactive_cta( $sender, $receiver, $body_text, $display_text, $url, $header = '', $footer = '', $queue_on_failure = true, $return_details = false ) {
        $content = self::interactive_shell( 'cta_url', $body_text, $header, $footer );
        $content['action'] = array(
            'name' => 'cta_url',
            'parameters' => array(
                'display_text' => mb_substr( (string) $display_text, 0, 20 ),
                'url' => esc_url_raw( $url ),
            ),
        );

        return self::send_raw_message( $sender, $receiver, 'interactive', $content, $body_text, $queue_on_failure, $return_details );
    }


    /**
     * Send a point on the map.
     *
     * @since 2.3.0
     * @param string $sender | Origin phone number.
     * @param string $receiver | Recipient phone number.
     * @param string $latitude | Latitude in decimal degrees.
     * @param string $longitude | Longitude in decimal degrees.
     * @param string $name | Optional place name.
     * @param string $address | Optional street address.
     * @param bool $queue_on_failure | Enqueue retry item on failure.
     * @param bool $return_details | Return normalized details instead of response code.
     * @return int|array
     */
    public static function send_location( $sender, $receiver, $latitude, $longitude, $name = '', $address = '', $queue_on_failure = true, $return_details = false ) {
        $content = array(
            'latitude' => (float) $latitude,
            'longitude' => (float) $longitude,
        );

        if ( '' !== $name ) {
            $content['name'] = (string) $name;
        }

        if ( '' !== $address ) {
            $content['address'] = (string) $address;
        }

        $preview = '' !== $name ? $name : $latitude . ',' . $longitude;

        return self::send_raw_message( $sender, $receiver, 'location', $content, $preview, $queue_on_failure, $return_details );
    }


    /**
     * Send a contact card.
     *
     * @since 2.3.0
     * @param string $sender | Origin phone number.
     * @param string $receiver | Recipient phone number.
     * @param string $name | Contact display name.
     * @param string $phone | Contact phone number.
     * @param array $extra | Optional extra fields merged into the contact object.
     * @param bool $queue_on_failure | Enqueue retry item on failure.
     * @param bool $return_details | Return normalized details instead of response code.
     * @return int|array
     */
    public static function send_contact( $sender, $receiver, $name, $phone, $extra = array(), $queue_on_failure = true, $return_details = false ) {
        $digits = preg_replace( '/\D/', '', (string) $phone );

        $contact = array_merge( array(
            'name' => array(
                'formatted_name' => (string) $name,
                'first_name' => (string) $name,
            ),
            'phones' => array(
                array(
                    'phone' => (string) $phone,
                    'wa_id' => $digits,
                    'type' => 'WORK',
                ),
            ),
        ), is_array( $extra ) ? $extra : array() );

        // The contacts payload is a list, even for a single card.
        return self::send_raw_message( $sender, $receiver, 'contacts', array( $contact ), $name, $queue_on_failure, $return_details );
    }


    /**
     * React to a message the contact sent.
     *
     * @since 2.3.0
     * @param string $sender | Origin phone number.
     * @param string $receiver | Recipient phone number.
     * @param string $message_id | WAMID of the message being reacted to.
     * @param string $emoji | Reaction emoji. An empty string removes the reaction.
     * @param bool $queue_on_failure | Enqueue retry item on failure.
     * @param bool $return_details | Return normalized details instead of response code.
     * @return int|array
     */
    public static function send_reaction( $sender, $receiver, $message_id, $emoji, $queue_on_failure = true, $return_details = false ) {
        $content = array(
            'message_id' => (string) $message_id,
            'emoji' => (string) $emoji,
        );

        return self::send_raw_message( $sender, $receiver, 'reaction', $content, $emoji, $queue_on_failure, $return_details );
    }


    /**
     * Send a sticker by public URL.
     *
     * @since 2.3.0
     * @param string $sender | Origin phone number.
     * @param string $receiver | Recipient phone number.
     * @param string $sticker | Public URL of a WebP file.
     * @param bool $queue_on_failure | Enqueue retry item on failure.
     * @param bool $return_details | Return normalized details instead of response code.
     * @return int|array
     */
    public static function send_sticker( $sender, $receiver, $sticker, $queue_on_failure = true, $return_details = false ) {
        return self::send_raw_message( $sender, $receiver, 'sticker', array( 'link' => esc_url_raw( $sticker ) ), $sticker, $queue_on_failure, $return_details );
    }


    /**
     * Build the shared shell of an interactive message.
     *
     * @since 2.3.0
     * @param string $type | Interactive type (button, list, cta_url).
     * @param string $body_text | Message body.
     * @param string $header | Optional text header.
     * @param string $footer | Optional footer.
     * @return array
     */
    protected static function interactive_shell( $type, $body_text, $header = '', $footer = '' ) {
        $content = array(
            'type' => $type,
            'body' => array( 'text' => (string) $body_text ),
        );

        if ( '' !== trim( (string) $header ) ) {
            $content['header'] = array(
                'type' => 'text',
                'text' => (string) $header,
            );
        }

        if ( '' !== trim( (string) $footer ) ) {
            $content['footer'] = array( 'text' => (string) $footer );
        }

        return $content;
    }


    /**
     * Shared pre-flight guard: sender allowed, license valid, token present.
     *
     * Returns null when the send may proceed, or the recorded return value
     * (details array or response code) when it must stop.
     *
     * @since 1.4.8
     * @param string $sender | Sender phone.
     * @param bool $return_details | Whether to return details.
     * @param array $fields | History fields.
     * @param bool $queue_on_failure | Enqueue on failure.
     * @param string $queue_type | Queue type for retry.
     * @param array $queue_payload | Queue payload for retry.
     * @return int|array|null
     */
    protected static function guard_send( $sender, $return_details, $fields, $queue_on_failure, $queue_type, $queue_payload ) {
        if ( ! Helpers::allowed_sender( $sender ) ) {
            $details = self::build_response_details( 0, false, false, 'invalid_sender' );
            return self::record_and_return( $fields, $details, $return_details );
        }

        if ( '' === Helpers::cloud_api_token() ) {
            $queued = $queue_on_failure ? Notification_Queue::enqueue( $queue_type, $queue_payload, 'cloud_no_token' ) : false;
            $details = self::build_response_details( 0, false, true, 'cloud_no_token', $queued );
            return self::record_and_return( $fields, $details, $return_details );
        }

        return null;
    }


    /**
     * Shared post-flight: parse the response, decide retry/queue, record it.
     *
     * A refused send also carries `error_detail`, WhatsApp's explanation of
     * the refusal, when the response had one, and every answer from the API
     * carries `meta_code` (Meta's error code, 0 when none) and `retry_after`
     * (the seconds a 429 asks to wait, 0 when absent).
     *
     * @since 1.4.8
     * @version 2.6.0
     * @param array|\WP_Error $response | wp_remote_* response.
     * @param array $fields | History fields.
     * @param bool $return_details | Whether to return details.
     * @param bool $queue_on_failure | Enqueue on failure.
     * @param string $queue_type | Queue type for retry.
     * @param array $queue_payload | Queue payload for retry.
     * @return int|array
     */
    protected static function finish_send( $response, $fields, $return_details, $queue_on_failure, $queue_type, $queue_payload ) {
        if ( is_wp_error( $response ) ) {
            Logger::register_log( $response, 'ERROR' );

            $queued = $queue_on_failure ? Notification_Queue::enqueue( $queue_type, $queue_payload, $response->get_error_message() ) : false;
            $details = self::build_response_details( 0, false, true, $response->get_error_message(), $queued );

            return self::record_and_return( $fields, $details, $return_details );
        }

        $parsed = self::parse_send_response( $response );

        if ( self::dev_mode() ) {
            Logger::register_log( 'Cloud_Client send response: ' . wp_remote_retrieve_body( $response ) );
        }

        $success = ( '' !== $parsed['wamid'] );
        $retryable = ( ! $success && self::should_retry_response_code( $parsed['code'] ) );
        $error = $success ? '' : self::describe_error( $parsed );
        $queued = false;

        if ( ! $success && $queue_on_failure && $retryable ) {
            // A 429 answer says exactly how long to wait; insisting earlier only
            // burns quota, so it wins over the queue's own backoff.
            $queued = Notification_Queue::enqueue(
                $queue_type,
                $queue_payload,
                'api_unavailable_' . $parsed['code'],
                (int) $parsed['retry_after']
            );
        }

        // Preserve the historical 201 "sent" contract for callers that compare
        // the response code strictly: report 201 on any successful WAMID.
        $response_code = $success ? 201 : (int) $parsed['code'];

        $details = self::build_response_details( $response_code, $success, $retryable, $error, $queued );

        // Keep the WhatsApp message id on the record so the delivery webhook can
        // find the row it belongs to later.
        $fields['wamid'] = $parsed['wamid'];
        $details['wamid'] = $parsed['wamid'];

        // Whether the contact's 24-hour window was open when WhatsApp answered,
        // so a send outside it can be told apart in the history — and followed
        // there until the webhook says it was delivered.
        $fields['meta'] = array_merge( (array) ( $fields['meta'] ?? array() ), array(
            'session_window' => self::session_window_state( (string) ( $fields['receiver'] ?? '' ), $parsed ),
        ) );

        // What a caller needs to decide its next move on a refusal: Meta's own
        // code, and how long a rate-limited answer asked to wait.
        $details['meta_code'] = (int) $parsed['meta_code'];
        $details['retry_after'] = (int) $parsed['retry_after'];

        // The code alone rarely says what to fix; WhatsApp's own words do.
        if ( ! $success && '' !== $parsed['error_detail'] ) {
            $details['error_detail'] = $parsed['error_detail'];
        }

        return self::record_and_return( $fields, $details, $return_details );
    }


    /**
     * State of a contact's 24-hour session window at send time.
     *
     * Only inbound messages, which arrive by webhook, open the window, so
     * without a registered endpoint the plugin cannot tell and says `unknown`
     * rather than claim a closed window. A 131047 refusal settles it either way.
     *
     * @since 2.6.0
     * @param string $receiver | Recipient phone number.
     * @param array $parsed | Result of parse_send_response().
     * @return string `open`, `closed` or `unknown`.
     */
    protected static function session_window_state( $receiver, $parsed ) {
        if ( Send_Error::WINDOW_CLOSED_META_CODE === (int) ( $parsed['meta_code'] ?? 0 ) ) {
            return 'closed';
        }

        if ( ! Webhooks::is_registered() ) {
            return 'unknown';
        }

        return Webhook_Handler::window_is_open( $receiver ) ? 'open' : 'closed';
    }


    /**
     * Upload media bytes to the account and return the Meta media id.
     *
     * Used when a workflow attachment references a local file (delivered here as
     * base64) and therefore cannot travel as a public link.
     *
     * @since 1.4.8
     * @param string $phone_number_id | Origin phone_number_id.
     * @param string $bytes | Raw file contents.
     * @param string $mime | File MIME type.
     * @param string $filename | File name.
     * @return string|\WP_Error | Media id or error.
     */
    public static function upload_media( $phone_number_id, $bytes, $mime, $filename ) {
        $token = Helpers::cloud_api_token();

        if ( '' === $token || '' === $phone_number_id ) {
            return new \WP_Error( 'joinotify_cloud_upload_config', __( 'Missing Cloud API token or phone number id for media upload.', 'joinotify' ) );
        }

        $boundary = 'joinotify' . md5( $filename . strlen( $bytes ) );
        $eol = "\r\n";

        $payload  = '--' . $boundary . $eol;
        $payload .= 'Content-Disposition: form-data; name="messaging_product"' . $eol . $eol . 'whatsapp' . $eol;
        $payload .= '--' . $boundary . $eol;
        $payload .= 'Content-Disposition: form-data; name="type"' . $eol . $eol . $mime . $eol;
        $payload .= '--' . $boundary . $eol;
        $payload .= 'Content-Disposition: form-data; name="file"; filename="' . $filename . '"' . $eol;
        $payload .= 'Content-Type: ' . $mime . $eol . $eol;
        $payload .= $bytes . $eol;
        $payload .= '--' . $boundary . '--' . $eol;

        $response = wp_remote_post( self::base_url() . '/v1/' . rawurlencode( $phone_number_id ) . '/media', array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
            ),
            'body' => $payload,
            'timeout' => 60,
        ));

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        $id = is_array( $data ) && isset( $data['id'] ) ? (string) $data['id'] : '';

        if ( '' === $id ) {
            return new \WP_Error( 'joinotify_cloud_upload_failed', __( 'Media upload did not return an id.', 'joinotify' ) );
        }

        return $id;
    }


    /**
     * Best-effort MIME resolution from a file name, falling back to the media type.
     *
     * @since 1.4.8
     * @param string $file_name | File name (may be empty).
     * @param string $media_type | image|video|document|audio.
     * @return string
     */
    protected static function guess_mime( $file_name, $media_type ) {
        if ( '' !== (string) $file_name ) {
            $checked = wp_check_filetype( $file_name );

            if ( ! empty( $checked['type'] ) ) {
                return $checked['type'];
            }
        }

        $fallback = array(
            'image' => 'image/jpeg',
            'video' => 'video/mp4',
            'audio' => 'audio/ogg',
            'document' => 'application/octet-stream',
        );

        return $fallback[ $media_type ] ?? 'application/octet-stream';
    }


    /**
     * List the WhatsApp Business Account templates (mirror-backed).
     *
     * @since 1.4.8
     * @param array $args | Optional query args (status, refresh).
     * @return array|\WP_Error
     */
    public static function list_templates( $args = array() ) {
        $query = array();

        if ( isset( $args['status'] ) && '' !== $args['status'] ) {
            $query['status'] = sanitize_text_field( $args['status'] );
        }

        // Accounts can hold more than one business account; without wabaId the
        // API answers for the most recent one.
        if ( isset( $args['waba_id'] ) && '' !== $args['waba_id'] ) {
            $query['wabaId'] = sanitize_text_field( $args['waba_id'] );
        }

        if ( isset( $args['limit'] ) && (int) $args['limit'] > 0 ) {
            $query['limit'] = min( 250, (int) $args['limit'] );
        }

        // Serve the maintained mirror instantly for listing screens.
        $query['refresh'] = ! empty( $args['refresh'] ) ? 'true' : 'false';

        $path = '/templates' . ( ! empty( $query ) ? '?' . http_build_query( $query ) : '' );
        $response = self::request( 'GET', $path );

        if ( is_wp_error( $response ) ) {
            Logger::register_log( $response, 'ERROR' );
            return $response;
        }

        return json_decode( wp_remote_retrieve_body( $response ), true );
    }


    /**
     * Force a template mirror synchronization.
     *
     * @since 1.4.8
     * @return array|\WP_Error
     */
    public static function sync_templates() {
        $response = self::request( 'POST', '/templates/sync', array( 'all' => true ) );

        if ( is_wp_error( $response ) ) {
            Logger::register_log( $response, 'ERROR' );
            return $response;
        }

        return json_decode( wp_remote_retrieve_body( $response ), true );
    }


    /**
     * List the phone numbers connected to a business account.
     *
     * Uses the Meta mirror (`GET /v1/{waba_id}/phone_numbers`) since the
     * simplified `/numbers` endpoint is not yet generally available.
     *
     * @since 1.4.8
     * @version 2.3.0
     * @param string $waba_id | Business account to query. Defaults to the configured one.
     * @return array|\WP_Error
     */
    public static function list_numbers( $waba_id = '' ) {
        $waba_id = '' !== (string) $waba_id ? (string) $waba_id : Helpers::cloud_waba_id();

        if ( '' === $waba_id ) {
            return new \WP_Error( 'joinotify_cloud_no_waba', __( 'No WhatsApp Business Account id is configured.', 'joinotify' ) );
        }

        $response = self::request( 'GET', '/v1/' . rawurlencode( $waba_id ) . '/phone_numbers' );

        if ( is_wp_error( $response ) ) {
            Logger::register_log( $response, 'ERROR' );
            return $response;
        }

        return json_decode( wp_remote_retrieve_body( $response ), true );
    }


    /**
     * Fetch the account behind the token, with its business accounts and numbers.
     *
     * The route is `/account/me`, not `/me`: the bare path never existed and every
     * call to it fell through to the fallback below in silence, which is why the
     * sync used to reach Meta for data the API already had.
     *
     * @since 2.3.0
     * @version 2.3.1
     * @return array|\WP_Error
     */
    public static function get_account() {
        $response = self::request( 'GET', '/account/me' );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code( $response );

        if ( $code < 200 || $code >= 300 ) {
            return new \WP_Error( 'joinotify_cloud_account_unavailable', __( 'Could not read the Joinotify account data.', 'joinotify' ), array( 'status' => $code ) );
        }

        return json_decode( wp_remote_retrieve_body( $response ), true );
    }


    /**
     * Resolve every business account id reachable with the current token.
     *
     * Prefers `GET /me`; while that endpoint is unavailable, it falls back to the
     * configured id plus whatever the stored senders already know about.
     *
     * @since 2.3.0
     * @return string[]
     */
    /**
     * Fetch every number the account can send from, ready to install.
     *
     * One call, answered from Joinotify's own mirror. The alternative — walking the
     * business accounts and asking Meta for the numbers of each — costs one Graph
     * round trip per account and spends the customer's query budget to read data the
     * panel already stores and keeps fresh through webhooks.
     *
     * Each entry carries `phoneNumberId` (the send origin), `wabaId` (where the
     * templates live), the display number, the approved name, the quality rating and
     * the connection mode.
     *
     * @since 2.3.1
     * @return array|\WP_Error
     */
    public static function list_senders() {
        $response = self::request( 'GET', '/account/senders' );

        if ( is_wp_error( $response ) ) {
            Logger::register_log( $response, 'ERROR' );
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( $code < 200 || $code >= 300 ) {
            $message = $body['error']['message'] ?? __( 'Could not list the connected numbers.', 'joinotify' );
            return new \WP_Error( 'joinotify_cloud_senders_failed', $message, array( 'status' => $code ) );
        }

        return isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : array();
    }


    public static function list_wabas() {
        $waba_ids = array();
        $account = self::get_account();

        if ( ! is_wp_error( $account ) && isset( $account['data']['wabas'] ) && is_array( $account['data']['wabas'] ) ) {
            foreach ( $account['data']['wabas'] as $waba ) {
                if ( is_array( $waba ) && ! empty( $waba['wabaId'] ) ) {
                    $waba_ids[] = (string) $waba['wabaId'];
                }
            }
        }

        $configured = Helpers::cloud_waba_id();

        if ( '' !== $configured ) {
            $waba_ids[] = $configured;
        }

        if ( class_exists( '\MeuMouse\Joinotify\Core\Phone_Manager' ) ) {
            $waba_ids = array_merge( $waba_ids, \MeuMouse\Joinotify\Core\Phone_Manager::get_known_waba_ids() );
        }

        return array_values( array_unique( array_filter( $waba_ids ) ) );
    }


    /**
     * Fetch the last known delivery status of a message by WAMID.
     *
     * @since 1.4.8
     * @param string $wamid | Message WAMID.
     * @return array|\WP_Error
     */
    public static function get_message_status( $wamid ) {
        $wamid = trim( (string) $wamid );

        if ( '' === $wamid ) {
            return new \WP_Error( 'joinotify_cloud_no_wamid', __( 'A message id is required.', 'joinotify' ) );
        }

        $response = self::request( 'GET', '/messages/status/' . rawurlencode( $wamid ) );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        return json_decode( wp_remote_retrieve_body( $response ), true );
    }
}
