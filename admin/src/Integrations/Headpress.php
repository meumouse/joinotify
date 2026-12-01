<?php

namespace MeuMouse\Joinotify\Integrations;

use MeuMouse\Joinotify\Core\Workflow_Processor;

// Exit if accessed directly.
defined('ABSPATH') || exit;

/**
 * Integration with Headpress: the store events Headpress emits (split payments, payment links,
 * saved cards, account security, abandoned carts, wishlists and review requests) become workflow
 * triggers, with `{{ headpress_* }}` placeholders that carry the values already formatted.
 *
 * Headpress emits each event through `Headpress/Events/{name}` with an array payload. This class
 * listens to those actions, so nothing in Headpress has to know about Joinotify:
 *
 * - `order.created` (split orders only), `order.partially_paid`, `payment.remaining_due` and
 *   `payment.link_shared` (WhatsApp channel only) are about an order the customer placed;
 * - `payment_method.expiring` and the `account.*` events are about the customer's own account;
 * - `cart.abandoned`, `wishlist.product_on_sale`, `wishlist.back_in_stock` and `review.requested`
 *   are marketing messages, so they only fire for contacts with the marketing opt-in Headpress
 *   records (its Joinotify module), and never after an opt-out. Without that module they do not
 *   fire at all.
 *
 * @since 2.8.0
 * @version 2.8.0
 * @package MeuMouse\Joinotify\Integrations
 * @author MeuMouse.com
 */
class Headpress extends Integrations_Base {

	/**
	 * Integration (trigger context) slug.
	 *
	 * @since 2.8.0
	 * @var string
	 */
	const CONTEXT = 'headpress';

	/**
	 * Option that turns the integration on.
	 *
	 * @since 2.8.0
	 * @var string
	 */
	const SETTING_KEY = 'enable_headpress_integration';

	/**
	 * Headpress event => trigger slug.
	 *
	 * @since 2.8.0
	 * @var array<string,string>
	 */
	const EVENTS = array(
		'order.created'              => 'headpress_split_order_created',
		'order.partially_paid'       => 'headpress_order_partially_paid',
		'payment.remaining_due'      => 'headpress_payment_remaining_due',
		'payment.link_shared'        => 'headpress_payment_link_shared',
		'payment_method.expiring'    => 'headpress_payment_method_expiring',
		'account.password_changed'   => 'headpress_account_password_changed',
		'account.email_changed'      => 'headpress_account_email_changed',
		'account.login_method_added' => 'headpress_account_login_method_added',
		'cart.abandoned'             => 'headpress_cart_abandoned',
		'wishlist.product_on_sale'   => 'headpress_wishlist_on_sale',
		'wishlist.back_in_stock'     => 'headpress_wishlist_back_in_stock',
		'review.requested'           => 'headpress_review_requested',
	);

	/**
	 * Triggers whose payload carries an order.
	 *
	 * @since 2.8.0
	 * @var string[]
	 */
	const ORDER_TRIGGERS = array(
		'headpress_split_order_created',
		'headpress_order_partially_paid',
		'headpress_payment_remaining_due',
		'headpress_payment_link_shared',
		'headpress_review_requested',
	);

	/**
	 * Triggers about the order balance and its payment link.
	 *
	 * @since 2.8.0
	 * @var string[]
	 */
	const PAYMENT_TRIGGERS = array(
		'headpress_split_order_created',
		'headpress_order_partially_paid',
		'headpress_payment_remaining_due',
		'headpress_payment_link_shared',
	);

	/**
	 * Triggers about the customer's account.
	 *
	 * @since 2.8.0
	 * @var string[]
	 */
	const ACCOUNT_TRIGGERS = array(
		'headpress_account_password_changed',
		'headpress_account_email_changed',
		'headpress_account_login_method_added',
	);

	/**
	 * Wishlist triggers.
	 *
	 * @since 2.8.0
	 * @var string[]
	 */
	const WISHLIST_TRIGGERS = array(
		'headpress_wishlist_on_sale',
		'headpress_wishlist_back_in_stock',
	);

	/**
	 * Values already resolved in this request, by kind and id.
	 *
	 * @since 2.8.0
	 * @var array<string,mixed>
	 */
	private static $cache = array();


	/**
	 * Construct function
	 *
	 * @since 2.8.0
	 * @version 2.8.0
	 * @return void
	 */
	public function __construct() {
		$this->register_settings_tab( 35 );

		if ( ! self::is_headpress_active() ) {
			return;
		}

		$this->register_builder_hooks( 35, 2 );

		if ( ! self::is_setting_enabled( self::SETTING_KEY ) ) {
			return;
		}

		foreach ( array_keys( self::EVENTS ) as $event ) {
			add_action( "Headpress/Events/{$event}", array( $this, 'on_event' ), 20, 2 );
		}
	}


	/**
	 * Whether Headpress is active.
	 *
	 * @since 2.8.0
	 * @return bool
	 */
	public static function is_headpress_active() {
		return function_exists('headpress') && null !== headpress();
	}


	/**
	 * Add the integration card on settings.
	 *
	 * @since 2.8.0
	 * @param array $integrations | Current integrations
	 * @return array
	 */
	public function add_integration_item( $integrations ) {
		$integrations[ self::CONTEXT ] = array(
			'title' => __( 'Headpress', 'joinotify' ),
			'description' => __( 'Send WhatsApp messages for Headpress events: split payments, payment links, saved cards, account security, abandoned carts, wishlists and review requests.', 'joinotify' ),
			'category' => 'ecommerce',
			'icon' => self::icon(),
			'setting_key' => self::SETTING_KEY,
			'action_hook' => 'Joinotify/Settings/Tabs/Integrations/Headpress',
			'is_plugin' => true,
			'plugin_active' => array(
				'headpress/headpress.php',
			),
		);

		return $integrations;
	}


	/**
	 * Add the Headpress triggers.
	 *
	 * @since 2.8.0
	 * @param array $triggers | Current triggers
	 * @return array
	 */
	public function add_triggers( $triggers ) {
		$definitions = array(
			'headpress_split_order_created' => array(
				__( 'Order placed with split payment', 'joinotify' ),
				__( 'Fires when an order is placed to be paid in parts (split payments).', 'joinotify' ),
			),
			'headpress_order_partially_paid' => array(
				__( 'Order partially paid', 'joinotify' ),
				__( 'Fires when a part of an order is paid and a balance is still due.', 'joinotify' ),
			),
			'headpress_payment_remaining_due' => array(
				__( 'Balance reminder', 'joinotify' ),
				__( 'Fires when Headpress reminds the customer of the balance still due on an order.', 'joinotify' ),
			),
			'headpress_payment_link_shared' => array(
				__( 'Payment link sent by WhatsApp', 'joinotify' ),
				__( 'Fires when the store sends a payment link through the WhatsApp channel.', 'joinotify' ),
			),
			'headpress_payment_method_expiring' => array(
				__( 'Saved card about to expire', 'joinotify' ),
				__( 'Fires once per saved card, when it expires within 30 days.', 'joinotify' ),
			),
			'headpress_account_password_changed' => array(
				__( 'Account password changed', 'joinotify' ),
				__( 'Fires when a customer changes or resets the account password.', 'joinotify' ),
			),
			'headpress_account_email_changed' => array(
				__( 'Account email changed', 'joinotify' ),
				__( 'Fires when a customer changes the account email.', 'joinotify' ),
			),
			'headpress_account_login_method_added' => array(
				__( 'Sign-in method added', 'joinotify' ),
				__( 'Fires when a WhatsApp number or a Google account is linked to sign in.', 'joinotify' ),
			),
			'headpress_cart_abandoned' => array(
				__( 'Cart abandoned (marketing)', 'joinotify' ),
				__( 'Fires for a captured cart that was not bought, only when the shopper accepted marketing messages and did not opt out since.', 'joinotify' ),
			),
			'headpress_wishlist_on_sale' => array(
				__( 'Wishlist product on sale (marketing)', 'joinotify' ),
				__( 'Fires once per customer who saved the product and accepted marketing messages.', 'joinotify' ),
			),
			'headpress_wishlist_back_in_stock' => array(
				__( 'Wishlist product back in stock (marketing)', 'joinotify' ),
				__( 'Fires once per customer who saved the product and accepted marketing messages.', 'joinotify' ),
			),
			'headpress_review_requested' => array(
				__( 'Review requested (marketing)', 'joinotify' ),
				__( 'Fires when Headpress asks for the review of a completed order, only with a marketing opt-in.', 'joinotify' ),
			),
		);

		$triggers[ self::CONTEXT ] = array();

		foreach ( $definitions as $slug => $texts ) {
			$triggers[ self::CONTEXT ][] = array(
				'data_trigger' => $slug,
				'title' => $texts[0],
				'description' => $texts[1],
				'require_settings' => false,
			);
		}

		return $triggers;
	}


	/**
	 * Add the Headpress tab on the triggers sidebar.
	 *
	 * @since 2.8.0
	 * @return void
	 */
	public function add_triggers_tab() {
		$this->render_integration_trigger_tab( self::CONTEXT, __( 'Headpress', 'joinotify' ), self::icon( 'joinotify-tab-icon' ) );
	}


	/**
	 * Add the Headpress triggers content.
	 *
	 * @since 2.8.0
	 * @return void
	 */
	public function add_triggers_content() {
		$this->render_integration_trigger_content( self::CONTEXT );
	}


	/**
	 * Turn a Headpress event into workflows. Marketing events only go on with the opt-in.
	 *
	 * @since 2.8.0
	 * @version 2.8.0
	 * @param array  $payload | Headpress event payload
	 * @param string $name | Headpress event name
	 * @return void
	 */
	public function on_event( $payload = array(), $name = '' ) {
		$payload = (array) $payload;
		$name = (string) $name;

		if ( ! isset( self::EVENTS[ $name ] ) ) {
			return;
		}

		foreach ( self::build_payloads( $name, $payload ) as $data ) {
			self::dispatch( self::EVENTS[ $name ], $data );
		}
	}


	/**
	 * The trigger payloads of one Headpress event (none when it must not fire, one per customer
	 * for the wishlist events).
	 *
	 * @since 2.8.0
	 * @version 2.8.0
	 * @param string $name | Headpress event name
	 * @param array  $payload | Headpress event payload
	 * @return array[]
	 */
	public static function build_payloads( $name, array $payload ) {
		switch ( $name ) {
			case 'order.created':
				$order = self::order( (int) ( $payload['id'] ?? $payload['order_id'] ?? 0 ) );

				return $order && self::is_split_order( $order ) ? array( array( 'order_id' => $order->get_id() ) ) : array();

			case 'order.partially_paid':
				$order_id = (int) ( $payload['order_id'] ?? 0 );

				return $order_id > 0 ? array( array( 'order_id' => $order_id ) ) : array();

			case 'payment.remaining_due':
			case 'payment.link_shared':
				$order_id = (int) ( $payload['order_id'] ?? 0 );

				// A link shared by email goes out as an email, not by WhatsApp
				if ( $order_id <= 0 || ( 'payment.link_shared' === $name && 'whatsapp' !== ( $payload['channel'] ?? 'whatsapp' ) ) ) {
					return array();
				}

				return array( array_filter( array(
					'order_id' => $order_id,
					'link_id' => (int) ( $payload['link_id'] ?? 0 ),
				) ) );

			case 'payment_method.expiring':
				$user_id = (int) ( $payload['user_id'] ?? 0 );

				if ( $user_id <= 0 || empty( $payload['id'] ) ) {
					return array();
				}

				return array( array(
					'user_id' => $user_id,
					'payment_method_id' => (string) $payload['id'],
					'expires' => (string) ( $payload['expires'] ?? '' ),
				) );

			case 'account.password_changed':
			case 'account.email_changed':
			case 'account.login_method_added':
				$user_id = (int) ( $payload['user_id'] ?? 0 );

				if ( $user_id <= 0 ) {
					return array();
				}

				return array( array_filter( array(
					'user_id' => $user_id,
					'method' => (string) ( $payload['method'] ?? '' ),
					'changed_at' => (int) ( $payload['at'] ?? time() ),
				) ) );

			case 'cart.abandoned':
				$capture_id = (int) ( $payload['capture_id'] ?? 0 );

				return $capture_id > 0 && self::capture_consents( $capture_id ) ? array( array( 'capture_id' => $capture_id ) ) : array();

			case 'wishlist.product_on_sale':
			case 'wishlist.back_in_stock':
				$product_id = (int) ( $payload['product_id'] ?? 0 );
				$payloads = array();

				foreach ( self::wishlist_users( $product_id ) as $user_id ) {
					if ( self::user_consents( (int) $user_id ) ) {
						$payloads[] = array( 'product_id' => $product_id, 'user_id' => (int) $user_id );
					}
				}

				return $payloads;

			case 'review.requested':
				$order = self::order( (int) ( $payload['order_id'] ?? 0 ) );

				return $order && self::order_consents( $order ) ? array( array( 'order_id' => $order->get_id() ) ) : array();
		}

		return array();
	}


	/**
	 * Run the workflows of a trigger.
	 *
	 * @since 2.8.0
	 * @param string $trigger | Trigger slug
	 * @param array  $data | Trigger data (ids)
	 * @return void
	 */
	protected static function dispatch( $trigger, array $data ) {
		/**
		 * Filter the payload of a Headpress trigger before the workflows run.
		 *
		 * @since 2.8.0
		 * @param array  $payload | Payload to be processed
		 * @param string $trigger | Trigger slug
		 */
		$payload = apply_filters( 'Joinotify/Process_Workflows/Headpress', array_merge( $data, array(
			'type' => 'trigger',
			'hook' => $trigger,
			'integration' => self::CONTEXT,
		) ), $trigger );

		Workflow_Processor::process_workflows( $payload );
	}


	/**
	 * Add the Headpress placeholders.
	 *
	 * @since 2.8.0
	 * @version 2.8.0
	 * @param array $placeholders | Current placeholders
	 * @param array $payload | Payload data
	 * @return array
	 */
	public function add_placeholders( $placeholders, $payload = array() ) {
		$placeholders = (array) $placeholders;
		$all = array_values( self::EVENTS );
		$definitions = array(
			// customer (every trigger)
			'headpress_first_name' => array( $all, __( 'Customer first name.', 'joinotify' ), __( 'John', 'joinotify' ) ),
			'headpress_full_name' => array( $all, __( 'Customer full name.', 'joinotify' ), __( 'John Smith', 'joinotify' ) ),
			'headpress_phone' => array( $all, __( 'Customer WhatsApp number in international format (digits only), to use as the recipient.', 'joinotify' ), '5541912345678' ),
			'headpress_email' => array( $all, __( 'Customer email.', 'joinotify' ), 'johndoe@email.com' ),

			// order
			'headpress_order_number' => array( self::ORDER_TRIGGERS, __( 'Order number.', 'joinotify' ), '1001' ),
			'headpress_order_total' => array( self::ORDER_TRIGGERS, __( 'Order total.', 'joinotify' ), self::sample_price( 2200 ) ),
			'headpress_order_paid' => array( self::PAYMENT_TRIGGERS, __( 'Amount already paid on the order.', 'joinotify' ), self::sample_price( 1200 ) ),
			'headpress_order_remaining' => array( self::PAYMENT_TRIGGERS, __( 'Balance still due on the order.', 'joinotify' ), self::sample_price( 1000 ) ),
			'headpress_payment_url' => array( self::PAYMENT_TRIGGERS, __( 'Storefront link to pay the balance (the active payment link). For a template URL button, remove the base: {{ headpress_payment_url | remove:"https://example.com/pay/" }}.', 'joinotify' ), 'https://example.com/pay/AbC123xYz' ),
			'headpress_last_payment_amount' => array( array( 'headpress_order_partially_paid' ), __( 'Amount of the last part paid.', 'joinotify' ), self::sample_price( 1200 ) ),
			'headpress_last_payment_method' => array( array( 'headpress_order_partially_paid' ), __( 'Payment method of the last part paid.', 'joinotify' ), __( 'Pix', 'joinotify' ) ),
			'headpress_split_parts_count' => array( array( 'headpress_split_order_created' ), __( 'How many parts the order is split into.', 'joinotify' ), '3' ),
			'headpress_split_parts_summary' => array( array( 'headpress_split_order_created' ), __( 'Parts of the order in one line: method, amount and status.', 'joinotify' ), __( 'Pix of $1,000.00 (paid), card of $700.00 and bank slip of $500.00', 'joinotify' ) ),
			'headpress_link_amount' => array( array( 'headpress_payment_link_shared' ), __( 'Amount of the payment link (the whole balance when the link has no fixed amount).', 'joinotify' ), self::sample_price( 1000 ) ),
			'headpress_link_expires_at' => array( array( 'headpress_payment_link_shared' ), __( 'Date and time the payment link expires.', 'joinotify' ), '11/15/2026 11:59 pm' ),

			// saved card
			'headpress_card' => array( array( 'headpress_payment_method_expiring' ), __( 'Saved card brand and last digits.', 'joinotify' ), __( 'Visa ending in 4242', 'joinotify' ) ),
			'headpress_card_expires' => array( array( 'headpress_payment_method_expiring' ), __( 'Saved card expiry (MM/YYYY).', 'joinotify' ), '12/2026' ),

			// account
			'headpress_account_change' => array( self::ACCOUNT_TRIGGERS, __( 'What changed in the account, as a short sentence.', 'joinotify' ), __( 'the password was changed', 'joinotify' ) ),
			'headpress_account_changed_at' => array( self::ACCOUNT_TRIGGERS, __( 'Date and time of the change.', 'joinotify' ), '11/13/2026 2:30 pm' ),

			// cart
			'headpress_cart_items' => array( array( 'headpress_cart_abandoned' ), __( 'Names of the products in the cart.', 'joinotify' ), __( 'Gold ring and Silver necklace', 'joinotify' ) ),
			'headpress_cart_first_item' => array( array( 'headpress_cart_abandoned' ), __( 'Name of the first product in the cart.', 'joinotify' ), __( 'Gold ring', 'joinotify' ) ),
			'headpress_cart_total' => array( array( 'headpress_cart_abandoned' ), __( 'Cart total.', 'joinotify' ), self::sample_price( 204.90 ) ),
			'headpress_cart_recovery_url' => array( array( 'headpress_cart_abandoned' ), __( 'Storefront link that restores the cart.', 'joinotify' ), 'https://example.com/cart?recover=AbC123xYz' ),

			// wishlist
			'headpress_product_name' => array( self::WISHLIST_TRIGGERS, __( 'Name of the saved product.', 'joinotify' ), __( 'Gold ring', 'joinotify' ) ),
			'headpress_product_url' => array( self::WISHLIST_TRIGGERS, __( 'Storefront link of the saved product.', 'joinotify' ), 'https://example.com/products/gold-ring' ),
			'headpress_product_price' => array( self::WISHLIST_TRIGGERS, __( 'Current price of the saved product.', 'joinotify' ), self::sample_price( 159.90 ) ),
			'headpress_product_regular_price' => array( self::WISHLIST_TRIGGERS, __( 'Regular price of the saved product (before the sale).', 'joinotify' ), self::sample_price( 189.90 ) ),

			// review request
			'headpress_review_product_name' => array( array( 'headpress_review_requested' ), __( 'Name of the first product still to review.', 'joinotify' ), __( 'Gold ring', 'joinotify' ) ),
			'headpress_review_url' => array( array( 'headpress_review_requested' ), __( 'Storefront link to review the first product still to review.', 'joinotify' ), 'https://example.com/products/gold-ring/review' ),
		);

		$list = isset( $placeholders[ self::CONTEXT ] ) && is_array( $placeholders[ self::CONTEXT ] ) ? $placeholders[ self::CONTEXT ] : array();

		foreach ( $definitions as $key => $definition ) {
			$list[ '{{ ' . $key . ' }}' ] = array(
				'triggers' => $definition[0],
				'description' => $definition[1],
				'replacement' => array(
					'production' => static function( $payload ) use ( $key ) {
						return self::resolve( $key, (array) $payload );
					},
					'sandbox' => $definition[2],
				),
			);
		}

		$placeholders[ self::CONTEXT ] = $list;

		return $placeholders;
	}


	/**
	 * Value of a placeholder at send time.
	 *
	 * @since 2.8.0
	 * @version 2.8.0
	 * @param string $key | Placeholder key, without braces
	 * @param array  $payload | Trigger payload
	 * @return string
	 */
	public static function resolve( $key, array $payload ) {
		$trigger = (string) ( $payload['hook'] ?? $payload['trigger'] ?? '' );
		$order = isset( $payload['order_id'] ) ? self::order( (int) $payload['order_id'] ) : null;

		switch ( $key ) {
			case 'headpress_first_name':
			case 'headpress_full_name':
			case 'headpress_phone':
			case 'headpress_email':
				$contact = self::contact( $payload, $order );
				$field = substr( $key, strlen( 'headpress_' ) );

				if ( 'full_name' === $field ) {
					return trim( $contact['first_name'] . ' ' . $contact['last_name'] );
				}

				return (string) $contact[ $field ];

			case 'headpress_order_number':
				return $order ? (string) $order->get_order_number() : '';

			case 'headpress_order_total':
				return $order ? self::price( (float) $order->get_total(), $order->get_currency() ) : '';

			case 'headpress_order_paid':
			case 'headpress_order_remaining':
				$state = $order ? self::split_state( $order ) : null;

				if ( null === $state ) {
					return '';
				}

				$amount = 'headpress_order_paid' === $key ? (int) $state['paid'] : max( 0, (int) $state['total'] - (int) $state['paid'] );

				return self::price( self::from_minor( $amount ), $order->get_currency() );

			case 'headpress_payment_url':
				$link = $order ? self::payment_link( $order->get_id(), (int) ( $payload['link_id'] ?? 0 ) ) : null;

				return $link ? self::link_url( $link ) : '';

			case 'headpress_last_payment_amount':
			case 'headpress_last_payment_method':
				$payment = $order ? self::last_paid_part( $order->get_id() ) : null;

				if ( null === $payment ) {
					return '';
				}

				return 'headpress_last_payment_amount' === $key
					? self::price( self::from_minor( (int) ( $payment['amount'] ?? 0 ) ), $order->get_currency() )
					: (string) ( $payment['title'] ?? '' );

			case 'headpress_split_parts_count':
				return $order ? (string) count( self::parts( $order->get_id() ) ) : '';

			case 'headpress_split_parts_summary':
				return $order ? self::parts_summary( $order ) : '';

			case 'headpress_link_amount':
				$link = $order ? self::payment_link( $order->get_id(), (int) ( $payload['link_id'] ?? 0 ) ) : null;

				if ( null === $link ) {
					return '';
				}

				$amount = isset( $link['amount'] ) && null !== $link['amount'] ? (int) $link['amount'] : self::due( $order );

				return self::price( self::from_minor( $amount ), $order->get_currency() );

			case 'headpress_link_expires_at':
				$link = $order ? self::payment_link( $order->get_id(), (int) ( $payload['link_id'] ?? 0 ) ) : null;

				return $link && ! empty( $link['expires_at'] ) ? self::datetime( (int) strtotime( $link['expires_at'] . ' UTC' ) ) : '';

			case 'headpress_card':
				$method = self::saved_method( $payload );

				if ( null === $method ) {
					return '';
				}

				/* translators: 1: card brand, 2: last four digits */
				return sprintf( __( '%1$s ending in %2$s', 'joinotify' ), ucfirst( (string) ( $method['brand'] ?? '' ) ), (string) ( $method['last4'] ?? '' ) );

			case 'headpress_card_expires':
				$method = self::saved_method( $payload );

				if ( null !== $method && ! empty( $method['exp_month'] ) ) {
					return sprintf( '%02d/%04d', (int) $method['exp_month'], (int) $method['exp_year'] );
				}

				// payload `expires` is YYYY-MM
				$expires = (string) ( $payload['expires'] ?? '' );

				return 1 === preg_match( '/^(\d{4})-(\d{2})$/', $expires, $parts ) ? $parts[2] . '/' . $parts[1] : '';

			case 'headpress_account_change':
				return self::account_change( $trigger, $payload );

			case 'headpress_account_changed_at':
				return self::datetime( (int) ( $payload['changed_at'] ?? time() ) );

			case 'headpress_cart_items':
			case 'headpress_cart_first_item':
			case 'headpress_cart_total':
			case 'headpress_cart_recovery_url':
				return self::cart_value( $key, (int) ( $payload['capture_id'] ?? 0 ) );

			case 'headpress_product_name':
			case 'headpress_product_url':
			case 'headpress_product_price':
			case 'headpress_product_regular_price':
				return self::product_value( $key, (int) ( $payload['product_id'] ?? 0 ) );

			case 'headpress_review_product_name':
			case 'headpress_review_url':
				$product = $order ? self::first_reviewable( $order ) : null;

				if ( null === $product ) {
					return '';
				}

				return 'headpress_review_product_name' === $key ? (string) $product['name'] : (string) $product['review_url'];
		}

		return '';
	}


	/**
	 * Add the Headpress conditions: the order total on the triggers that carry an order, the
	 * customer's metadata on those that carry an account.
	 *
	 * @since 2.8.0
	 * @param array $conditions | Current conditions
	 * @return array
	 */
	public function add_conditions( $conditions ) {
		foreach ( self::ORDER_TRIGGERS as $trigger ) {
			$conditions[ $trigger ] = array(
				'order_total' => array(
					'title' => __( 'Order total', 'joinotify' ),
					'description' => __( 'Allows checking the order total.', 'joinotify' ),
				),
			);
		}

		foreach ( array_merge( self::ACCOUNT_TRIGGERS, self::WISHLIST_TRIGGERS, array( 'headpress_payment_method_expiring' ) ) as $trigger ) {
			$conditions[ $trigger ] = array(
				'user_meta' => array(
					'title' => __( 'User metadata', 'joinotify' ),
					'description' => __( 'Allows checking specific metadata of the customer.', 'joinotify' ),
				),
			);
		}

		return $conditions;
	}


	/**
	 * Contact of a trigger: the order's billing data, else the account, else the cart capture.
	 *
	 * @since 2.8.0
	 * @param array          $payload | Trigger payload
	 * @param \WC_Order|null $order | Order of the payload
	 * @return array{first_name:string,last_name:string,phone:string,email:string}
	 */
	public static function contact( array $payload, $order = null ) {
		$contact = array( 'first_name' => '', 'last_name' => '', 'phone' => '', 'email' => '' );

		if ( $order ) {
			return array(
				'first_name' => (string) $order->get_billing_first_name(),
				'last_name' => (string) $order->get_billing_last_name(),
				'phone' => self::e164( (string) $order->get_billing_phone(), (string) $order->get_billing_country() ),
				'email' => (string) $order->get_billing_email(),
			);
		}

		if ( ! empty( $payload['user_id'] ) ) {
			$user = get_userdata( (int) $payload['user_id'] );

			if ( ! $user ) {
				return $contact;
			}

			$service = self::service('joinotify');
			$block = $service && method_exists( $service, 'contact_from_user' ) ? (array) $service->contact_from_user( $user ) : array();
			$first = (string) get_user_meta( $user->ID, 'billing_first_name', true );
			$last = (string) get_user_meta( $user->ID, 'billing_last_name', true );

			return array(
				'first_name' => (string) ( $block['first_name'] ?? ( '' !== $first ? $first : $user->first_name ) ),
				'last_name' => (string) ( $block['last_name'] ?? ( '' !== $last ? $last : $user->last_name ) ),
				'phone' => ! empty( $block['phone'] )
					? preg_replace( '/\D+/', '', (string) $block['phone'] )
					: self::e164( (string) get_user_meta( $user->ID, 'billing_phone', true ), (string) get_user_meta( $user->ID, 'billing_country', true ) ),
				'email' => (string) $user->user_email,
			);
		}

		if ( ! empty( $payload['capture_id'] ) ) {
			$capture = self::capture( (int) $payload['capture_id'] );

			if ( null !== $capture ) {
				return array(
					'first_name' => (string) ( $capture['first_name'] ?? '' ),
					'last_name' => (string) ( $capture['last_name'] ?? '' ),
					'phone' => self::e164( (string) ( $capture['phone'] ?? '' ), '' ),
					'email' => (string) ( $capture['email'] ?? '' ),
				);
			}
		}

		return $contact;
	}


	/**
	 * Short sentence about an account change.
	 *
	 * @since 2.8.0
	 * @param string $trigger | Trigger slug
	 * @param array  $payload | Trigger payload
	 * @return string
	 */
	public static function account_change( $trigger, array $payload ) {
		switch ( $trigger ) {
			case 'headpress_account_password_changed':
				return __( 'the password was changed', 'joinotify' );

			case 'headpress_account_email_changed':
				$user = get_userdata( (int) ( $payload['user_id'] ?? 0 ) );

				/* translators: %s: new account email, masked */
				return $user ? sprintf( __( 'the account email is now %s', 'joinotify' ), self::mask_email( (string) $user->user_email ) ) : __( 'the account email was changed', 'joinotify' );

			case 'headpress_account_login_method_added':
				return 'google' === ( $payload['method'] ?? '' )
					? __( 'a Google account was linked to sign in', 'joinotify' )
					: __( 'a WhatsApp number was linked to sign in', 'joinotify' );
		}

		return '';
	}


	/**
	 * Mask an email: first letter, asterisks and the domain (`j***@gmail.com`).
	 *
	 * @since 2.8.0
	 * @param string $email | Email
	 * @return string
	 */
	public static function mask_email( $email ) {
		$at = strpos( $email, '@' );

		if ( false === $at || $at < 1 ) {
			return $email;
		}

		return substr( $email, 0, 1 ) . '***' . substr( $email, $at );
	}


	/**
	 * Parts of a split order in one line: "Pix of $1,000.00 (paid), card of $700.00 and …".
	 *
	 * @since 2.8.0
	 * @param \WC_Order $order | Order
	 * @return string
	 */
	public static function parts_summary( $order ) {
		$items = array();

		foreach ( self::parts( $order->get_id() ) as $part ) {
			$amount = self::price( self::from_minor( (int) ( $part['amount'] ?? 0 ) ), $order->get_currency() );
			$title = (string) ( $part['title'] ?? '' );

			/* translators: 1: payment method, 2: amount */
			$item = '' !== $title ? sprintf( __( '%1$s of %2$s', 'joinotify' ), $title, $amount ) : $amount;

			if ( 'paid' === ( $part['status'] ?? '' ) ) {
				/* translators: %s: payment part, e.g. "Pix of $10.00" */
				$item = sprintf( __( '%s (paid)', 'joinotify' ), $item );
			}

			$items[] = $item;
		}

		return self::sentence_list( $items );
	}


	/**
	 * Join a list as a sentence: "a, b and c".
	 *
	 * @since 2.8.0
	 * @param string[] $items | Items
	 * @return string
	 */
	public static function sentence_list( array $items ) {
		$items = array_values( array_filter( array_map( 'strval', $items ), 'strlen' ) );

		if ( count( $items ) < 2 ) {
			return implode( '', $items );
		}

		$last = array_pop( $items );

		/* translators: 1: comma-separated items, 2: last item */
		return sprintf( __( '%1$s and %2$s', 'joinotify' ), implode( ', ', $items ), $last );
	}


	/**
	 * Cart placeholder value.
	 *
	 * @since 2.8.0
	 * @param string $key | Placeholder key
	 * @param int    $capture_id | Capture id
	 * @return string
	 */
	protected static function cart_value( $key, $capture_id ) {
		$capture = self::capture( $capture_id );

		if ( null === $capture ) {
			return '';
		}

		$items = array_values( (array) ( $capture['cart']['items'] ?? array() ) );
		$names = array_map( static fn( $item ) => (string) ( $item['name'] ?? '' ), $items );

		switch ( $key ) {
			case 'headpress_cart_items':
				return self::sentence_list( $names );

			case 'headpress_cart_first_item':
				return (string) ( $names[0] ?? '' );

			case 'headpress_cart_total':
				return self::price( self::from_minor( (int) ( $capture['cart']['total'] ?? 0 ) ), (string) ( $capture['cart']['currency'] ?? '' ) );

			case 'headpress_cart_recovery_url':
				$routes = self::service('storefront.routes');
				$urls = self::service('storefront.urls');
				$url = $routes && $urls ? (string) $urls->absolute( (string) $routes->pattern('cart') ) : '';
				$token = (string) ( $capture['recovery_token'] ?? '' );

				return '' === $url || '' === $token ? $url : add_query_arg( 'recover', rawurlencode( $token ), $url );
		}

		return '';
	}


	/**
	 * Wishlist product placeholder value.
	 *
	 * @since 2.8.0
	 * @param string $key | Placeholder key
	 * @param int    $product_id | Product id
	 * @return string
	 */
	protected static function product_value( $key, $product_id ) {
		$product = $product_id > 0 && function_exists('wc_get_product') ? wc_get_product( $product_id ) : null;

		if ( ! $product ) {
			return '';
		}

		switch ( $key ) {
			case 'headpress_product_name':
				return (string) $product->get_name();

			case 'headpress_product_url':
				$post = get_post( $product->get_parent_id() ?: $product->get_id() );
				$urls = self::service('storefront.urls');
				$url = $post && $urls && method_exists( $urls, 'for_object' ) ? (string) $urls->for_object( $post ) : '';

				return '' !== $url ? $url : (string) $product->get_permalink();

			case 'headpress_product_price':
				return self::price( (float) $product->get_price() );

			case 'headpress_product_regular_price':
				return self::price( (float) ( $product->get_regular_price() ?: $product->get_price() ) );
		}

		return '';
	}


	/**
	 * The first product of an order the customer did not review yet, with its review link.
	 *
	 * @since 2.8.0
	 * @param \WC_Order $order | Order
	 * @return array{name:string,review_url:string}|null
	 */
	protected static function first_reviewable( $order ) {
		$reviews = self::service('reviews.customer');

		if ( ! $reviews ) {
			return null;
		}

		foreach ( (array) $reviews->reviewable_products( $order, (int) $order->get_customer_id() ) as $product ) {
			$summary = (array) $reviews->product_summary( $product );
			$url = (string) ( $summary['url'] ?? '' );
			$routes = self::service('storefront.routes');
			$urls = self::service('storefront.urls');
			$pattern = $routes ? (string) $routes->pattern('product_review') : '';
			$review = '' !== $pattern && $urls && class_exists('\MeuMouse\Headpress\Storefront\Route_Map')
				? (string) $urls->absolute( \MeuMouse\Headpress\Storefront\Route_Map::expand( $pattern, array( 'slug' => $product->get_slug() ) ) )
				: '';

			return array(
				'name' => (string) ( $summary['name'] ?? $product->get_name() ),
				'review_url' => '' !== $review ? $review : ( '' !== $url ? $url . '#reviews' : '' ),
			);
		}

		return null;
	}


	/**
	 * Whether an order is a split payment order.
	 *
	 * @since 2.8.0
	 * @param \WC_Order $order | Order
	 * @return bool
	 */
	protected static function is_split_order( $order ) {
		$ledger = '\MeuMouse\Headpress\Modules\Split_Payments\Payment_Ledger';

		return class_exists( $ledger ) && method_exists( $ledger, 'is_split_order' ) && $ledger::is_split_order( $order );
	}


	/**
	 * Reconciled split payment state of an order (`total`, `paid` in minor units).
	 *
	 * @since 2.8.0
	 * @param \WC_Order $order | Order
	 * @return array|null
	 */
	protected static function split_state( $order ) {
		return self::remember( 'state', $order->get_id(), static function() use ( $order ) {
			$payments = self::service('split_payments');

			return $payments ? (array) $payments->state( $order ) : null;
		} );
	}


	/**
	 * What is still due on an order (minor units).
	 *
	 * @since 2.8.0
	 * @param \WC_Order $order | Order
	 * @return int
	 */
	protected static function due( $order ) {
		$state = self::split_state( $order );

		return null === $state ? 0 : max( 0, (int) $state['total'] - (int) $state['paid'] );
	}


	/**
	 * Payment parts of an order (ledger rows), oldest first.
	 *
	 * @since 2.8.0
	 * @param int $order_id | Order id
	 * @return array[]
	 */
	protected static function parts( $order_id ) {
		return (array) self::remember( 'parts', $order_id, static function() use ( $order_id ) {
			$ledger = self::service('split_payments.ledger');

			if ( ! $ledger ) {
				return array();
			}

			return array_values( array_filter( (array) $ledger->for_order( (int) $order_id ), static fn( $part ) => is_array( $part ) && ! in_array( $part['status'] ?? '', array( 'cancelled', 'expired', 'failed' ), true ) ) );
		} );
	}


	/**
	 * The last paid part of an order.
	 *
	 * @since 2.8.0
	 * @param int $order_id | Order id
	 * @return array|null
	 */
	protected static function last_paid_part( $order_id ) {
		$paid = array_values( array_filter( self::parts( $order_id ), static fn( $part ) => 'paid' === ( $part['status'] ?? '' ) ) );

		usort( $paid, static fn( $a, $b ) => strcmp( (string) ( $a['paid_at'] ?? '' ), (string) ( $b['paid_at'] ?? '' ) ) );

		return $paid ? end( $paid ) : null;
	}


	/**
	 * Payment link of an order: the one of the event, else the active one.
	 *
	 * @since 2.8.0
	 * @param int $order_id | Order id
	 * @param int $link_id | Link id of the event (0 = the active one)
	 * @return array|null
	 */
	protected static function payment_link( $order_id, $link_id = 0 ) {
		return self::remember( 'link', $order_id . ':' . $link_id, static function() use ( $order_id, $link_id ) {
			$links = self::service('split_payments.links');

			if ( ! $links ) {
				return null;
			}

			$link = $link_id > 0 ? $links->get( (int) $link_id ) : null;

			return is_array( $link ) ? $link : $links->active_for_order( (int) $order_id );
		} );
	}


	/**
	 * Storefront URL of a payment link.
	 *
	 * @since 2.8.0
	 * @param array $link | Payment link
	 * @return string
	 */
	protected static function link_url( array $link ) {
		$links = self::service('split_payments.links');

		return $links ? (string) $links->url( $link ) : '';
	}


	/**
	 * Saved payment method of a trigger payload.
	 *
	 * @since 2.8.0
	 * @param array $payload | Trigger payload
	 * @return array|null
	 */
	protected static function saved_method( array $payload ) {
		$user_id = (int) ( $payload['user_id'] ?? 0 );
		$method_id = (string) ( $payload['payment_method_id'] ?? '' );

		if ( $user_id <= 0 || '' === $method_id ) {
			return null;
		}

		return self::remember( 'method', $user_id . ':' . $method_id, static function() use ( $user_id, $method_id ) {
			$methods = self::service('saved_payment_methods');

			return $methods ? $methods->get( $user_id, $method_id ) : null;
		} );
	}


	/**
	 * Cart capture.
	 *
	 * @since 2.8.0
	 * @param int $capture_id | Capture id
	 * @return array|null
	 */
	protected static function capture( $capture_id ) {
		if ( $capture_id <= 0 ) {
			return null;
		}

		return self::remember( 'capture', $capture_id, static function() use ( $capture_id ) {
			$captures = self::service('woocommerce.cart_captures');

			return $captures ? $captures->get( (int) $capture_id ) : null;
		} );
	}


	/**
	 * Whether a cart capture may get a marketing message: its own opt-in, and no account with its
	 * email or phone opted out.
	 *
	 * @since 2.8.0
	 * @param int $capture_id | Capture id
	 * @return bool
	 */
	protected static function capture_consents( $capture_id ) {
		$capture = self::capture( $capture_id );
		$consent = self::service('joinotify');

		if ( null === $capture || empty( $capture['consent_marketing'] ) || ! $consent ) {
			return false;
		}

		foreach ( (array) $consent->users_of( (string) $capture['email'], self::e164( (string) $capture['phone'], '' ) ) as $user_id ) {
			if ( $consent->has_opted_out( (int) $user_id ) ) {
				return false;
			}
		}

		return true;
	}


	/**
	 * Whether a customer has a marketing opt-in recorded by Headpress.
	 *
	 * @since 2.8.0
	 * @param int $user_id | User id
	 * @return bool
	 */
	protected static function user_consents( $user_id ) {
		$consent = self::service('joinotify');

		return $consent && $user_id > 0 && $consent->has_consented( $user_id );
	}


	/**
	 * Whether the customer of an order has a marketing opt-in (the account's, or the checkbox
	 * ticked on the order), never after an opt-out.
	 *
	 * @since 2.8.0
	 * @param \WC_Order $order | Order
	 * @return bool
	 */
	protected static function order_consents( $order ) {
		$consent = self::service('joinotify');

		return $consent && $consent->order_consents( $order );
	}


	/**
	 * Customers who saved a product.
	 *
	 * @since 2.8.0
	 * @param int $product_id | Product id
	 * @return int[]
	 */
	protected static function wishlist_users( $product_id ) {
		$wishlist = self::service('wishlist');

		return $wishlist && $product_id > 0 ? array_map( 'intval', (array) $wishlist->users_for_product( $product_id ) ) : array();
	}


	/**
	 * A Headpress service, or null when Headpress or the module is off.
	 *
	 * @since 2.8.0
	 * @param string $id | Service id
	 * @return object|null
	 */
	protected static function service( $id ) {
		if ( ! self::is_headpress_active() ) {
			return null;
		}

		$container = headpress()->container();

		return $container->has( $id ) ? $container->get( $id ) : null;
	}


	/**
	 * Order by id.
	 *
	 * @since 2.8.0
	 * @param int $order_id | Order id
	 * @return \WC_Order|null
	 */
	protected static function order( $order_id ) {
		if ( $order_id <= 0 || ! function_exists('wc_get_order') ) {
			return null;
		}

		$order = wc_get_order( $order_id );

		return $order instanceof \WC_Order ? $order : null;
	}


	/**
	 * Phone in international format, digits only (country from the billing country).
	 *
	 * @since 2.8.0
	 * @param string $phone | Phone as typed
	 * @param string $country | ISO country code
	 * @return string
	 */
	protected static function e164( $phone, $country ) {
		$helper = '\MeuMouse\Headpress\Modules\Joinotify\Joinotify';

		if ( '' !== $phone && class_exists( $helper ) && method_exists( $helper, 'e164' ) ) {
			$formatted = (string) $helper::e164( $phone, $country );

			if ( '' !== $formatted ) {
				return preg_replace( '/\D+/', '', $formatted );
			}
		}

		return preg_replace( '/\D+/', '', $phone );
	}


	/**
	 * Minor units to a decimal amount.
	 *
	 * @since 2.8.0
	 * @param int $amount | Minor units
	 * @return float
	 */
	protected static function from_minor( $amount ) {
		$money = '\MeuMouse\Headpress\Core\Money';

		return class_exists( $money ) ? (float) $money::from_minor( (int) $amount ) : $amount / 100;
	}


	/**
	 * Price as plain text.
	 *
	 * @since 2.8.0
	 * @param float  $amount | Amount
	 * @param string $currency | Currency
	 * @return string
	 */
	protected static function price( $amount, $currency = '' ) {
		return joinotify_format_price( $amount, $currency );
	}


	/**
	 * Price of a builder sample.
	 *
	 * @since 2.8.0
	 * @param float $amount | Amount
	 * @return string
	 */
	protected static function sample_price( $amount ) {
		return function_exists('joinotify_format_price') ? joinotify_format_price( $amount ) : (string) $amount;
	}


	/**
	 * Date and time in the site format and timezone.
	 *
	 * @since 2.8.0
	 * @param int $timestamp | Unix time
	 * @return string
	 */
	protected static function datetime( $timestamp ) {
		/* translators: 1: date, 2: time */
		return sprintf( __( '%1$s at %2$s', 'joinotify' ), wp_date( get_option('date_format'), $timestamp ), wp_date( get_option('time_format'), $timestamp ) );
	}


	/**
	 * Resolve a value once per request.
	 *
	 * @since 2.8.0
	 * @param string   $kind | Value kind
	 * @param mixed    $id | Value id
	 * @param callable $resolver | Resolver
	 * @return mixed
	 */
	protected static function remember( $kind, $id, callable $resolver ) {
		$key = $kind . ':' . $id;

		if ( ! array_key_exists( $key, self::$cache ) ) {
			self::$cache[ $key ] = $resolver();
		}

		return self::$cache[ $key ];
	}


	/**
	 * Forget the values resolved in this request (tests, long-running jobs).
	 *
	 * @since 2.8.0
	 * @return void
	 */
	public static function flush_cache() {
		self::$cache = array();
	}


	/**
	 * Headpress icon.
	 *
	 * @since 2.8.0
	 * @param string $class | CSS class
	 * @return string
	 */
	protected static function icon( $class = '' ) {
		$class_attr = '' !== $class ? ' class="' . esc_attr( $class ) . '"' : '';

		return '<svg' . $class_attr . ' xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="4"/><path d="M8 7v10M16 7v10M8 12h8"/></svg>';
	}
}
