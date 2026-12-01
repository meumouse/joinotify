<?php
/**
 * Standalone test harness for the Headpress integration added in 2.8.0.
 *
 * Covers which Headpress events become workflows (split orders only, WhatsApp payment links
 * only, marketing events only with the opt-in Headpress records, one workflow per customer on
 * the wishlist events), the hooks the integration wires, and the `{{ headpress_* }}`
 * placeholders: contact, order balance, payment link, split parts, saved card, account change,
 * cart, wishlist product and review link, plus their trigger scoping.
 *
 * No WordPress bootstrap is required: the workflow processor records the payloads it receives
 * instead of running them, Headpress is a fake container, and the WP/WC functions reached are
 * stubbed.
 *
 * Run (Windows / Local):
 *   & "C:\path\to\Local\php.exe" tests/headpress-integration-test.php
 *
 * @since 2.8.0
 */

namespace MeuMouse\Joinotify\Core {

	class Workflow_Processor {
		public static $payloads = array();

		public static function process_workflows( $payload ) {
			self::$payloads[] = $payload;
		}
	}
}

namespace MeuMouse\Joinotify\Integrations {

	abstract class Integrations_Base {
		public static $enabled = true;

		protected function register_settings_tab( $priority = 10 ) {
			add_filter( 'Joinotify/Settings/Tabs/Integrations', array( $this, 'add_integration_item' ), $priority, 1 );
		}

		protected function register_builder_hooks( $tab_priority = 10, $placeholder_args = 1 ) {
			add_filter( 'Joinotify/Builder/Get_All_Triggers', array( $this, 'add_triggers' ), 10, 1 );
			add_filter( 'Joinotify/Builder/Placeholders_List', array( $this, 'add_placeholders' ), 10, $placeholder_args );
		}

		protected static function is_setting_enabled( $setting_key ) {
			return self::$enabled;
		}

		protected function render_integration_trigger_tab( $slug, $name, $icon ) {}

		protected function render_integration_trigger_content( $slug ) {}
	}
}

namespace MeuMouse\Headpress\Core {

	class Money {
		public static function from_minor( $amount ) { return $amount / 100; }
	}
}

namespace MeuMouse\Headpress\Modules\Split_Payments {

	class Payment_Ledger {
		public static function is_split_order( $order ) { return 'headpress-split' === $order->get_payment_method(); }
	}
}

namespace MeuMouse\Headpress\Storefront {

	class Route_Map {
		public static function expand( $pattern, $values ) {
			foreach ( $values as $key => $value ) {
				$pattern = str_replace( '{' . $key . '}', (string) $value, $pattern );
			}

			return $pattern;
		}
	}
}

namespace MeuMouse\Headpress\Modules\Joinotify {

	class Joinotify {
		public static function e164( $raw, $country ) {
			$digits = preg_replace( '/\D+/', '', (string) $raw );

			return '' === $digits ? '' : '+55' . $digits;
		}
	}
}

namespace {

define( 'ABSPATH', __DIR__ . '/' );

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

// ---------------------------------------------------------------------------
// WordPress / WooCommerce stubs
// ---------------------------------------------------------------------------

$hooks = array();
$users = array();
$user_meta = array();
$orders = array();
$products = array();

function __( $text, $domain = 'default' ) { return $text; }
function esc_attr( $text ) { return (string) $text; }
function apply_filters( $hook, $value ) { return $value; }
function get_option( $key, $default = false ) { return array( 'date_format' => 'd/m/Y', 'time_format' => 'H:i' )[ $key ] ?? $default; }
function wp_date( $format, $timestamp = null ) { return gmdate( $format, $timestamp ?? time() ); }
function add_query_arg( $key, $value, $url ) { return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $key . '=' . $value; }
function joinotify_format_price( $value, $currency = '' ) { return 'R$ ' . number_format( (float) $value, 2, ',', '.' ); }
function get_post( $id ) { return (object) array( 'ID' => $id ); }

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	global $hooks;
	$hooks[] = $hook;

	return true;
}

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	return add_action( $hook, $callback, $priority, $args );
}

function get_userdata( $user_id ) {
	global $users;

	return $users[ $user_id ] ?? false;
}

function get_user_meta( $user_id, $key, $single = false ) {
	global $user_meta;

	return $user_meta[ $user_id ][ $key ] ?? '';
}

function wc_get_order( $id ) {
	global $orders;

	return $orders[ $id ] ?? false;
}

function wc_get_product( $id ) {
	global $products;

	return $products[ $id ] ?? false;
}

class WC_Order {
	public function __construct( public array $data ) {}
	public function get_id() { return $this->data['id']; }
	public function get_order_number() { return (string) $this->data['id']; }
	public function get_total() { return $this->data['total']; }
	public function get_currency() { return 'BRL'; }
	public function get_payment_method() { return $this->data['method'] ?? 'pix'; }
	public function get_billing_first_name() { return 'Ana'; }
	public function get_billing_last_name() { return 'Souza'; }
	public function get_billing_phone() { return '(47) 99999-0000'; }
	public function get_billing_country() { return 'BR'; }
	public function get_billing_email() { return 'ana@example.com'; }
	public function get_customer_id() { return 7; }
}

class Fake_Product {
	public function __construct( public array $data ) {}
	public function get_id() { return $this->data['id']; }
	public function get_parent_id() { return 0; }
	public function get_name() { return $this->data['name']; }
	public function get_slug() { return $this->data['slug']; }
	public function get_price() { return $this->data['price']; }
	public function get_regular_price() { return $this->data['regular_price']; }
	public function get_permalink() { return 'https://wp.example/?p=' . $this->data['id']; }
}

// ---------------------------------------------------------------------------
// Headpress fake container
// ---------------------------------------------------------------------------

class Fake_Container {
	public array $services = array();
	public function has( $id ) { return isset( $this->services[ $id ] ); }
	public function get( $id ) { return $this->services[ $id ]; }
}

$container = new Fake_Container();

function headpress() {
	global $container;

	return new class( $container ) {
		public function __construct( private $container ) {}
		public function container() { return $this->container; }
	};
}

$container->services['split_payments'] = new class {
	public function state( $order ) { return array( 'total' => 987000, 'paid' => 400000 ); }
};

$container->services['split_payments.ledger'] = new class {
	public function for_order( $order_id ) {
		return array(
			array( 'title' => 'Pix', 'amount' => 200000, 'status' => 'paid', 'paid_at' => '2026-11-10 10:00:00' ),
			array( 'title' => 'Cartão', 'amount' => 200000, 'status' => 'paid', 'paid_at' => '2026-11-12 10:00:00' ),
			array( 'title' => 'Boleto', 'amount' => 587000, 'status' => 'pending', 'paid_at' => null ),
			array( 'title' => 'Pix', 'amount' => 100000, 'status' => 'cancelled', 'paid_at' => null ),
		);
	}
};

$container->services['split_payments.links'] = new class {
	public function get( $id ) { return 9 === $id ? array( 'id' => 9, 'token' => 'tok9', 'amount' => 150000, 'expires_at' => '2026-11-15 23:59:00' ) : null; }
	public function active_for_order( $order_id ) { return array( 'id' => 3, 'token' => 'tok3', 'amount' => null, 'expires_at' => '2026-11-20 12:00:00' ); }
	public function url( array $link ) { return 'https://shop.example/pay/' . $link['token']; }
};

$container->services['saved_payment_methods'] = new class {
	public function get( $user_id, $id ) { return 'card1' === $id ? array( 'brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2026 ) : null; }
};

$container->services['woocommerce.cart_captures'] = new class {
	public function get( $id ) {
		$base = array(
			'email' => 'cart@example.com',
			'phone' => '47988887777',
			'first_name' => 'Bruno',
			'last_name' => 'Lima',
			'recovery_token' => 'AbC',
			'cart' => array( 'items' => array( array( 'name' => 'Gramado 5 noites' ), array( 'name' => 'Seguro' ) ), 'total' => 378000, 'currency' => 'BRL' ),
		);

		return match ( (int) $id ) {
			1 => array_merge( $base, array( 'consent_marketing' => true ) ),
			2 => array_merge( $base, array( 'consent_marketing' => false ) ),
			3 => array_merge( $base, array( 'consent_marketing' => true, 'email' => 'optout@example.com' ) ),
			default => null,
		};
	}
};

$container->services['joinotify'] = new class {
	public function users_of( $email, $phone ) { return 'optout@example.com' === $email ? array( 12 ) : array(); }
	public function has_opted_out( $user_id ) { return 12 === $user_id; }
	public function has_consented( $user_id ) { return in_array( $user_id, array( 7, 8 ), true ); }
	public function order_consents( $order ) { return 501 === $order->get_id(); }
	public function contact_from_user( $user ) { return 7 === $user->ID ? array( 'first_name' => 'Ana', 'last_name' => 'Souza', 'phone' => '+5547999990001' ) : array(); }
};

$container->services['wishlist'] = new class {
	public function users_for_product( $product_id ) { return array( 7, 8, 9 ); }
};

$container->services['storefront.routes'] = new class {
	public function pattern( $route ) { return array( 'cart' => '/carrinho', 'product_review' => '/pacotes/{slug}/review' )[ $route ] ?? ''; }
};

$container->services['storefront.urls'] = new class {
	public function absolute( $path ) { return 'https://shop.example' . $path; }
	public function for_object( $post ) { return 'https://shop.example/pacotes/gramado'; }
};

$container->services['reviews.customer'] = new class {
	public function reviewable_products( $order, $user_id ) {
		return array( new Fake_Product( array( 'id' => 30, 'name' => 'Gramado 5 noites', 'slug' => 'gramado', 'price' => 3780, 'regular_price' => 4200 ) ) );
	}

	public function product_summary( $product ) { return array( 'name' => $product->get_name(), 'url' => 'https://shop.example/pacotes/gramado' ); }
};

$orders[500] = new WC_Order( array( 'id' => 500, 'total' => 9870, 'method' => 'headpress-split' ) );
$orders[501] = new WC_Order( array( 'id' => 501, 'total' => 3780, 'method' => 'pix' ) );
$products[30] = new Fake_Product( array( 'id' => 30, 'name' => 'Gramado 5 noites', 'slug' => 'gramado', 'price' => 3780, 'regular_price' => 4200 ) );
$users[7] = (object) array( 'ID' => 7, 'user_email' => 'ana.souza@gmail.com', 'first_name' => 'Ana', 'last_name' => 'Souza' );
$users[8] = (object) array( 'ID' => 8, 'user_email' => 'carla@example.com', 'first_name' => 'Carla', 'last_name' => '' );
$user_meta[8] = array( 'billing_phone' => '(47) 98888-1111', 'billing_country' => 'BR', 'billing_first_name' => 'Carla' );

require dirname( __DIR__ ) . '/admin/src/Integrations/Headpress.php';

use MeuMouse\Joinotify\Core\Workflow_Processor;
use MeuMouse\Joinotify\Integrations\Headpress;
use MeuMouse\Joinotify\Integrations\Integrations_Base;

// ---------------------------------------------------------------------------
// Hooks
// ---------------------------------------------------------------------------

echo "Hooks\n";

$integration = new Headpress();

check( 'listens to every forwarded Headpress event', 12 === count( array_filter( $hooks, fn( $hook ) => str_starts_with( $hook, 'Headpress/Events/' ) ) ) );
check( 'registers the triggers and placeholders', in_array( 'Joinotify/Builder/Get_All_Triggers', $hooks, true ) && in_array( 'Joinotify/Builder/Placeholders_List', $hooks, true ) );

$hooks = array();
Integrations_Base::$enabled = false;
new Headpress();
check( 'switched off: builder only, no event listeners', 0 === count( array_filter( $hooks, fn( $hook ) => str_starts_with( $hook, 'Headpress/Events/' ) ) ) );
Integrations_Base::$enabled = true;

$triggers = $integration->add_triggers( array() );
check( 'twelve triggers in the headpress context', 12 === count( $triggers['headpress'] ) );
check( 'trigger slugs match the event map', array_column( $triggers['headpress'], 'data_trigger' ) === array_values( Headpress::EVENTS ) );

// ---------------------------------------------------------------------------
// Which events become workflows
// ---------------------------------------------------------------------------

echo "Dispatch\n";

$run = function( $name, $payload ) use ( $integration ) {
	Workflow_Processor::$payloads = array();
	Headpress::flush_cache();
	$integration->on_event( $payload, $name );

	return Workflow_Processor::$payloads;
};

$fired = $run( 'order.created', array( 'id' => 500 ) );
check( 'split order fires with its order id', 1 === count( $fired ) && 500 === $fired[0]['order_id'] && 'headpress_split_order_created' === $fired[0]['hook'] && 'headpress' === $fired[0]['integration'] );
check( 'ordinary order does not fire', array() === $run( 'order.created', array( 'id' => 501 ) ) );
check( 'partially paid fires', 1 === count( $run( 'order.partially_paid', array( 'order_id' => 500 ) ) ) );
check( 'payment link by email does not fire', array() === $run( 'payment.link_shared', array( 'order_id' => 500, 'link_id' => 9, 'channel' => 'email' ) ) );

$fired = $run( 'payment.link_shared', array( 'order_id' => 500, 'link_id' => 9, 'channel' => 'whatsapp' ) );
check( 'payment link by WhatsApp fires with the link id', 1 === count( $fired ) && 9 === $fired[0]['link_id'] );

$fired = $run( 'payment_method.expiring', array( 'id' => 'card1', 'user_id' => 7, 'expires' => '2026-12' ) );
check( 'expiring card fires for its customer', 1 === count( $fired ) && 'card1' === $fired[0]['payment_method_id'] );

$fired = $run( 'account.login_method_added', array( 'user_id' => 7, 'method' => 'google', 'at' => 1794600000 ) );
check( 'login method keeps the method and time', 'google' === $fired[0]['method'] && 1794600000 === $fired[0]['changed_at'] );

check( 'cart with opt-in fires', 1 === count( $run( 'cart.abandoned', array( 'capture_id' => 1 ) ) ) );
check( 'cart without opt-in does not fire', array() === $run( 'cart.abandoned', array( 'capture_id' => 2 ) ) );
check( 'cart of an account that opted out does not fire', array() === $run( 'cart.abandoned', array( 'capture_id' => 3 ) ) );

$fired = $run( 'wishlist.product_on_sale', array( 'product_id' => 30 ) );
check( 'wishlist fires once per consenting customer', array( 7, 8 ) === array_column( $fired, 'user_id' ) );

check( 'review request with opt-in fires', 1 === count( $run( 'review.requested', array( 'order_id' => 501 ) ) ) );
check( 'review request without opt-in does not fire', array() === $run( 'review.requested', array( 'order_id' => 500 ) ) );

// ---------------------------------------------------------------------------
// Placeholders
// ---------------------------------------------------------------------------

echo "Placeholders\n";

$value = function( $key, $payload ) {
	Headpress::flush_cache();

	return Headpress::resolve( $key, $payload );
};

$order = array( 'hook' => 'headpress_order_partially_paid', 'order_id' => 500 );

check( 'first name from the order', 'Ana' === $value( 'headpress_first_name', $order ) );
check( 'phone in international digits', '5547999990000' === $value( 'headpress_phone', $order ) );
check( 'order total', 'R$ 9.870,00' === $value( 'headpress_order_total', $order ) );
check( 'amount paid', 'R$ 4.000,00' === $value( 'headpress_order_paid', $order ) );
check( 'balance due', 'R$ 5.870,00' === $value( 'headpress_order_remaining', $order ) );
check( 'last paid part amount', 'R$ 2.000,00' === $value( 'headpress_last_payment_amount', $order ) );
check( 'last paid part method', 'Cartão' === $value( 'headpress_last_payment_method', $order ) );
check( 'active payment link url', 'https://shop.example/pay/tok3' === $value( 'headpress_payment_url', $order ) );

$split = array( 'hook' => 'headpress_split_order_created', 'order_id' => 500 );
check( 'parts count skips cancelled parts', '3' === $value( 'headpress_split_parts_count', $split ) );
check( 'parts summary in one line', 'Pix of R$ 2.000,00 (paid), Cartão of R$ 2.000,00 (paid) and Boleto of R$ 5.870,00' === $value( 'headpress_split_parts_summary', $split ) );

$link = array( 'hook' => 'headpress_payment_link_shared', 'order_id' => 500, 'link_id' => 9 );
check( 'link of the event', 'https://shop.example/pay/tok9' === $value( 'headpress_payment_url', $link ) );
check( 'link amount', 'R$ 1.500,00' === $value( 'headpress_link_amount', $link ) );
check( 'link expiry', '15/11/2026 at 23:59' === $value( 'headpress_link_expires_at', $link ) );
check( 'link without a fixed amount uses the balance', 'R$ 5.870,00' === $value( 'headpress_link_amount', array( 'hook' => 'headpress_payment_link_shared', 'order_id' => 500 ) ) );

$card = array( 'hook' => 'headpress_payment_method_expiring', 'user_id' => 7, 'payment_method_id' => 'card1', 'expires' => '2026-12' );
check( 'card brand and digits', 'Visa ending in 4242' === $value( 'headpress_card', $card ) );
check( 'card expiry', '12/2026' === $value( 'headpress_card_expires', $card ) );
check( 'user phone from the verified WhatsApp', '5547999990001' === $value( 'headpress_phone', $card ) );
check( 'user phone falls back to billing', '5547988881111' === $value( 'headpress_phone', array( 'hook' => 'headpress_account_password_changed', 'user_id' => 8 ) ) );

check( 'password change sentence', 'the password was changed' === $value( 'headpress_account_change', array( 'hook' => 'headpress_account_password_changed', 'user_id' => 7 ) ) );
check( 'email change masks the new address', 'the account email is now a***@gmail.com' === $value( 'headpress_account_change', array( 'hook' => 'headpress_account_email_changed', 'user_id' => 7 ) ) );
check( 'Google link sentence', 'a Google account was linked to sign in' === $value( 'headpress_account_change', array( 'hook' => 'headpress_account_login_method_added', 'user_id' => 7, 'method' => 'google' ) ) );
check( 'change time', '13/11/2026 at 18:40' === $value( 'headpress_account_changed_at', array( 'hook' => 'headpress_account_password_changed', 'user_id' => 7, 'changed_at' => gmmktime( 18, 40, 0, 11, 13, 2026 ) ) ) );

$cart = array( 'hook' => 'headpress_cart_abandoned', 'capture_id' => 1 );
check( 'cart contact name', 'Bruno' === $value( 'headpress_first_name', $cart ) );
check( 'cart items', 'Gramado 5 noites and Seguro' === $value( 'headpress_cart_items', $cart ) );
check( 'cart first item', 'Gramado 5 noites' === $value( 'headpress_cart_first_item', $cart ) );
check( 'cart total', 'R$ 3.780,00' === $value( 'headpress_cart_total', $cart ) );
check( 'cart recovery link', 'https://shop.example/carrinho?recover=AbC' === $value( 'headpress_cart_recovery_url', $cart ) );

$wish = array( 'hook' => 'headpress_wishlist_on_sale', 'product_id' => 30, 'user_id' => 8 );
check( 'product name', 'Gramado 5 noites' === $value( 'headpress_product_name', $wish ) );
check( 'product storefront url', 'https://shop.example/pacotes/gramado' === $value( 'headpress_product_url', $wish ) );
check( 'product prices', 'R$ 3.780,00' === $value( 'headpress_product_price', $wish ) && 'R$ 4.200,00' === $value( 'headpress_product_regular_price', $wish ) );

$review = array( 'hook' => 'headpress_review_requested', 'order_id' => 501 );
check( 'review product', 'Gramado 5 noites' === $value( 'headpress_review_product_name', $review ) );
check( 'review link from the product_review route', 'https://shop.example/pacotes/gramado/review' === $value( 'headpress_review_url', $review ) );

$list = $integration->add_placeholders( array(), array() );
check( 'placeholders registered in the headpress context', isset( $list['headpress']['{{ headpress_payment_url }}'] ) );
check( 'payment placeholders scoped to the payment triggers', Headpress::PAYMENT_TRIGGERS === $list['headpress']['{{ headpress_order_remaining }}']['triggers'] );
check( 'customer placeholders on every trigger', array_values( Headpress::EVENTS ) === $list['headpress']['{{ headpress_phone }}']['triggers'] );
check( 'production values resolve at send time', 'Ana' === call_user_func( $list['headpress']['{{ headpress_first_name }}']['replacement']['production'], $order ) );

echo "\n{$assertions} assertions, {$failures} failures\n";

exit( $failures > 0 ? 1 : 0 );
}
