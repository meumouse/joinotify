# Joinotify — Developer Extension API

Joinotify is **extensible end‑to‑end with PHP only**. Every part of the system — actions,
categories, triggers, integrations, conditions, placeholders, settings and REST endpoints — can be
extended by third‑party plugins through WordPress filters, with **no core edits and no JavaScript**.

There are two equivalent ways to extend it:

1. **Facade helpers** (recommended) — global `joinotify_register_*()` functions (and the
   `MeuMouse\Joinotify\Api\Extensions` class). Clean, discoverable, documented here.
2. **Raw filters** — the underlying `apply_filters()` hooks. The facade is just sugar over these,
   so you can always drop down to a filter when you need full control.

> All helpers are loaded with the plugin (`admin/src/Core/Functions.php`). Register your
> extensions on a normal hook such as `plugins_loaded` or `init`. A complete, runnable example
> lives in [`examples/joinotify-extension-example.php`](examples/joinotify-extension-example.php).

---

## Reference

| Facade helper | Underlying filter | Shape |
|---|---|---|
| `joinotify_register_action_category($cat)` | `Joinotify/Builder/Action_Categories` | `{id, label, icon?, priority?}` |
| `joinotify_register_action($def)` | `Joinotify/Builder/Actions` | action definition (see below) |
| `joinotify_register_action_handler($slug, $cb)` | `Joinotify/Workflow_Processor/Handle_Actions` | `cb($action_data, $action, $post_id, $event_data): bool` |
| `joinotify_register_action_description($slug, $cb)` | `Joinotify/Builder/Action_Description` | `cb($action_data, $workflow_action): string` |
| `joinotify_register_integration($int)` | `Joinotify/Settings/Tabs/Integrations` | `{slug, title, description, icon, setting_key?, ...}` |
| `joinotify_register_trigger($context, $trigger)` | `Joinotify/Builder/Get_All_Triggers` | `{data_trigger, title, description, require_settings?, settings?}` |
| `joinotify_dispatch_trigger($hook, $integration, $payload)` | `Workflow_Processor::process_workflows()` | runtime dispatch |
| `joinotify_register_conditions($trigger, $conds)` | `Joinotify/Validations/Get_Action_Conditions` | `{cond_key: {title, description}}` |
| `joinotify_register_condition_operators($type, $ops)` | `Joinotify/Conditions/Check_Condition_Type` | `['is','is_not',...]` |
| `joinotify_register_condition_value($type, $cb)` | `Joinotify/Conditions/Get_Compare_Value` | `cb($value_map, $type, $payload): mixed` |
| `joinotify_register_placeholders($integration, $ph)` | `Joinotify/Builder/Placeholders_List` | `{'{{ x }}': {triggers, description, replacement}}` |
| `joinotify_register_dynamic_placeholder($pattern, $cb)` | `Joinotify/Builder/Resolve_Dynamic_Token` | `cb($matches, $payload): string\|null` |
| `joinotify_register_placeholder_modifier($name, $cb)` | `Joinotify/Builder/Placeholder_Modifiers` | `cb($value, $args, $payload): string\|null` |
| `joinotify_register_settings_tab($tab)` | `Joinotify/Admin/Settings/Section_Tabs` | `{id, name, icon, section}` |
| `joinotify_register_settings_section($section)` | `Joinotify/Admin/Settings/Schema` | `{id, title, layout?, cards}` |
| `joinotify_register_rest_route($route)` | `Joinotify/Rest/Routes` | `{route, methods?, callback, permission?, args?}` |
| `joinotify_track($name, $data, $contact)` | `Cloud_Sync\Emitters::track()` | queue a `custom.*` site event for Joinotify Cloud ([details](#joinotify-cloud-sync)) |

Other useful filters: `Joinotify/Builder/Action_Settings_Schema` (custom/overridden action settings
schema), `Joinotify/Builder/Action_Default_Data` (custom/overridden action default data),
`Joinotify/Workflow_Processor/Delaying_Actions` and `Joinotify/Workflow_Processor/Branching_Actions`
(register structural — delay/branch — actions), `Joinotify/Builder/Trigger_Context_Icons`,
`Joinotify/Download_Template/Fill_Sender_Actions`, `Joinotify/Init/{Init,Admin_Init,WP_Loaded}_Classes`.

---

## Actions

An action is a step a user can drop on the workflow canvas. A fully data‑driven custom action needs
**four** things (all PHP): a **category** (tab), the **definition** (catalog + default data +
settings schema), a **runtime handler**, and a **canvas description**.

```php
// 1) A category = a tab in the "Add an action" modal.
// Optional: you can skip this call and pass `category_label`/`category_icon` to
// joinotify_register_action() below to have the tab auto-created (deduped by id).
joinotify_register_action_category([
    'id'       => 'my_app',
    'label'    => __( 'My App', 'my-textdomain' ),
    'icon'     => '<svg ...>...</svg>', // monochrome, fill="currentColor"
    'priority' => 40,
]);

// 2) The action. `settings_schema` drives the settings UI with NO JavaScript.
joinotify_register_action([
    'action'        => 'my_app_send_sms',
    'title'         => __( 'My App: Send SMS', 'my-textdomain' ),
    'description'   => __( 'Send an SMS through My App.', 'my-textdomain' ),
    'category'      => 'my_app',
    'icon'          => '<svg ...>...</svg>',
    'has_settings'  => true,
    'is_expansible' => true,   // can have actions chained after it
    'priority'      => 70,     // sort order inside the tab (lower first)
    'context'       => [],     // [] = available for every trigger; or ['woocommerce']
    'default_data'  => [
        'action'  => 'my_app_send_sms',
        'title'   => __( 'My App: Send SMS', 'my-textdomain' ),
        'to'      => '{{ wc_billing_phone }}',
        'message' => '',
    ],
    'settings_schema' => [
        [ 'key' => 'to',      'label' => __( 'Recipient', 'my-textdomain' ), 'component' => 'input',    'required' => true ],
        [ 'key' => 'message', 'label' => __( 'Message', 'my-textdomain' ),   'component' => 'textarea', 'required' => true, 'rows' => 4 ],
        // 'attachments' gives the user a file list (media library / URL / order digital
        // files). The key must be named "attachments" to be sanitized as a structured list.
        [ 'key' => 'attachments', 'label' => __( 'Attachments', 'my-textdomain' ), 'component' => 'attachments' ],
    ],

    // Convenience keys (auto-wired to their own filters):
    'fill_sender'     => false, // set true to auto-fill a WhatsApp sender on template import
    'category_label'  => __( 'My App', 'my-textdomain' ), // when set, the category tab is auto-created
    'category_icon'   => '<svg ...>...</svg>',            // optional icon for the auto-created tab
    // 'category_priority' => 40,                          // optional sort order for the auto-created tab

    // 3) Runtime handler — runs when the workflow reaches this action.
    'handler' => function( $action_data, $action, $post_id, $event_data ) {
        $to      = MeuMouse\Joinotify\Builder\Placeholders::replace_placeholders( $action_data['to'] ?? '', $event_data );
        $message = MeuMouse\Joinotify\Builder\Placeholders::replace_placeholders( $action_data['message'] ?? '', $event_data );

        // Turn the declared attachments into real files (see "Attachments" below).
        $files = MeuMouse\Joinotify\Builder\Attachments::resolve( $action_data['attachments'] ?? [], $event_data );

        // ... call your SMS gateway here ...
        return true; // return bool
    },
]);
```

> **4) Canvas description.** Because the array key `description` is already used for the action's
> static description text, register the **dynamic** node description (shown under the title on the
> canvas) separately:

```php
joinotify_register_action_description( 'my_app_send_sms', function( $data, $workflow_action ) {
    return esc_html( sprintf( __( 'SMS to %s', 'my-textdomain' ), $data['to'] ?? '' ) );
});
```

> A string `description` always stays in the catalog as the library text. For backward
> compatibility, a closure (or array callable) passed as `description` is still taken as the canvas
> builder and removed from the catalog entry — but then the library card has no text, so prefer the
> separate call above.

**Settings field components** (`settings_schema[].component`): `input`, `textarea`, `number`,
`select` (with `options: [{label, value}]`), `date`, `time`, `code`, `switch`, `placeholder` (a
one-line input with the variable picker of the trigger's placeholders — resolve it in the handler
with `joinotify_replace_placeholders()`), plus nested `group` and `repeater`. Common keys: `key`, `label`, `component`, `required`, `placeholder`, `options`,
`rows`, `description`, `componentProps`, and `condition` (an array of `{key, value, operator}` for
conditional visibility — operators: `eq`, `neq`, `in`, `not_in`, `truthy`, `falsy`).

**How the settings form is rendered (no JavaScript).** When your action has **no** registered Vue
settings component, Joinotify renders your `settings_schema` **generically** — the exact same
schema-driven renderer the trigger settings use. So a standard action needs only PHP: declare
`settings_schema` and the fields appear in the node settings drawer, bound to flat top-level keys of
the action data (e.g. `to`, `message`). No frontend build required.

> **Advanced (optional).** A built-in-quality, bespoke settings UI (custom widgets, live previews)
> can still ship a Vue `settings_component`. When present it takes precedence over the schema; when
> absent the schema fallback above is used. This is opt-in and only needed for non-standard controls —
> see [Custom field components](#custom-field-components).

**Schema/defaults precedence.** For every action, an inline `settings_schema` / `default_data` on the
catalog entry is the single source of truth and can even **override a built-in action's** schema or
defaults (via the `Joinotify/Builder/Actions`, `Joinotify/Builder/Action_Settings_Schema` and
`Joinotify/Builder/Action_Default_Data` filters). Built-in hardcoded values remain only as a fallback.

### Structural actions (delay / branch)

Leaf actions run through the handler map above. The two **structural** behaviors — pausing the funnel
(delay) and splicing a branch (condition) — are dispatched by capability lists so third parties can add
their own. Register your slug on the relevant filter; it then reuses the same delay-resolution /
condition-evaluation data shape as the built-ins:

```php
// A custom delaying action (reuses delay_type/delay_value/delay_period/date_value/time_value data).
add_filter( 'Joinotify/Workflow_Processor/Delaying_Actions', function( $slugs ) {
    $slugs[] = 'my_app_wait';

    return $slugs;
});

// A custom branching action (reuses the condition-evaluation data shape).
add_filter( 'Joinotify/Workflow_Processor/Branching_Actions', function( $slugs ) {
    $slugs[] = 'my_app_switch';

    return $slugs;
});
```

### Actions that hand a value to the next ones

A regular handler gets a **copy** of the payload, so whatever it stores on `$event_data` is lost.
Pass `'writes_payload' => true` and the handler takes the payload **by reference** instead: what it
stores reaches the actions that run after it and travels with the payload through delays. The same
`($action_data, $action, $post_id, &$event_data)` arguments, the `&` being the only difference:

```php
joinotify_register_action([
    'action'         => 'my_app_lookup',
    'title'          => __( 'My App: Look up the customer', 'my-textdomain' ),
    'writes_payload' => true,
    'handler'        => function( $action_data, $action, $post_id, &$event_data ) {
        $event_data['my_app'] = [ 'tier' => 'gold' ]; // read it in your own resolver

        return true;
    },
]);
```

The same wiring is available as `joinotify_register_payload_action_handler( $slug, $callback )`, and
underneath as the `Joinotify/Workflow_Processor/Payload_Actions` filter (slug => callable). The
payload goes into the scheduler's arguments when a delay follows, so keep what you store small.

The built-in **HTTP request** action (`http_request`) uses it: the response it keeps under a name is
read with `{{ http:NAME.status }}`, `{{ http:NAME.ok }}` (`true`/`false`), `{{ http:NAME.error }}`,
`{{ http:NAME }}` (the body; a JSON object comes out as JSON) and `{{ http:NAME.body.a.b.0 }}` (a
field of a JSON body, dots for nested keys and list positions). They resolve in
`joinotify_replace_placeholders()` and accept token modifiers. A body above 4 KB, JSON encoded, is
not kept (the status is) — `Joinotify/Builder/Http_Request_Action/Max_Stored_Bytes` changes the limit.
Its credential is sealed with the Token_Vault on save, through `Joinotify/Builder/Sealed_Action_Fields`
(action slug => data keys), which a custom action can use for its own secrets; open them with
`Token_Vault::decrypt( $value, Token_Vault::WORKFLOW_CONTEXT )`. The AI workflow generator never uses
it — `Joinotify/AI/Workflow_Generator/Excluded_Actions` lists the slugs it leaves out.

---

## Triggers & integrations

A **trigger** starts a workflow. Triggers are grouped by **context** (an integration slug). For the
context to appear in the builder, register an **integration card** (Settings → Integrations) with a
matching `slug`, and make sure its `setting_key` option is enabled.

```php
joinotify_register_integration([
    'slug'        => 'my_app',
    'title'       => __( 'My App', 'my-textdomain' ),
    'description' => __( 'Automate messages for My App events.', 'my-textdomain' ),
    'icon'        => '<svg ...>...</svg>',
    'setting_key' => 'enable_my_app_integration', // option that toggles the context on/off
]);

joinotify_register_trigger( 'my_app', [
    'data_trigger'     => 'my_app_order_paid',
    'title'            => __( 'My App: order paid', 'my-textdomain' ),
    'description'      => __( 'Fires when a My App order is paid.', 'my-textdomain' ),
    'require_settings' => false,
]);

// Fire it at runtime from your own hook:
add_action( 'my_app_order_paid', function( $order_id ) {
    joinotify_dispatch_trigger( 'my_app_order_paid', 'my_app', [ 'order_id' => $order_id ] );
});
```

The `$payload` you pass to `joinotify_dispatch_trigger()` is available to placeholders and
conditions at send time (keys like `order_id`, `user_id`, `fields`, ...).

---

## Conditions

Conditions let a `condition` action branch the workflow. Register which conditions a trigger
exposes, the operators each condition allows, and how to resolve its value from the payload.

```php
joinotify_register_conditions( 'my_app_order_paid', [
    'my_app_plan' => [
        'title'       => __( 'Subscription plan', 'my-textdomain' ),
        'description' => __( 'Check the customer plan.', 'my-textdomain' ),
    ],
]);

joinotify_register_condition_operators( 'my_app_plan', [ 'is', 'is_not' ] );

joinotify_register_condition_value( 'my_app_plan', function( $value_map, $type, $payload ) {
    return get_post_meta( $payload['order_id'] ?? 0, '_my_app_plan', true );
});
```

---

## Placeholders

Placeholders (`{{ name }}`) are replaced inside messages. Each has a `sandbox` value (shown in the
builder preview) and a `production` value (used at send time).

```php
joinotify_register_placeholders( 'my_app', [
    '{{ my_app_plan }}' => [
        'triggers'    => [ 'my_app_order_paid' ], // [] = all triggers of this integration
        'description' => __( 'The customer plan name.', 'my-textdomain' ),
        'replacement' => [
            'sandbox'    => __( 'Premium', 'my-textdomain' ),
            'production' => get_post_meta( get_the_ID(), '_my_app_plan', true ),
        ],
    ],
]);
```

> The `production` value may also be a **callable** `fn( $payload )` resolved at send time.
> Tokens are matched whitespace-tolerantly, so `{{ my_app_plan }}` and `{{my_app_plan}}` both resolve.

> **`triggers` applies at send time, not only in the builder.** Since 2.1.0 the runtime
> payload carries the trigger slug, so a token whose `triggers` list does not contain the
> fired trigger is left unresolved. The slugs must be the same `data_trigger` values you
> registered — a typo silently stops the token from resolving. Use `[]` for a token that is
> valid on every trigger of the integration. Before 2.1.0 the list was ignored at send time
> and every token of the group resolved; if that regressed an existing integration, return
> `false` from `Joinotify/Workflow_Processor/Scope_Placeholders_By_Trigger` while you fix
> the slugs.

### Parametric (bracket-syntax) tokens

Static `{{ name }}` tokens cover most cases. For tokens that carry an **argument** — e.g.
`{{ my_app_field=[order_total] }}` or `{{ my_app_meta[plan] }}` — register a **resolver** with a PCRE
pattern. The callback receives the `preg_match` result and the runtime payload, and returns the
replacement (or `null` to leave the token untouched):

```php
joinotify_register_dynamic_placeholder( '/\{\{\s*my_app_field=\[(.+?)\]\s*\}\}/', function( $matches, $payload ) {
    $field_id = $matches[1]; // first capture group

    return $payload['fields'][ $field_id ] ?? null; // null keeps the original token
});
```

Registered resolvers run **before** the built-in bracket handlers (`{{ field_id=[...] }}`,
`{{ wc_checkout_field=[...] }}`, `{{ wc_download_link=[...] }}`, `{{ user_meta[...] }}`), so you can
also override those for your own context. The built-ins remain as a backward-compatible fallback.

### Token modifiers

Since 2.6.1 any token — static, parametric, `{{ loop_* }}` or one of your own — can carry
**modifiers** after a pipe. They run left to right on the resolved value:

```
{{ wc_review_links | remove:"https://shop.com/" }}
{{ wc_payment_url | remove_home_url }}
{{ field_id=[12] | replace:"R$ ","" | remove:"." }}
```

| Modifier | Effect |
|---|---|
| `remove:"text"` | Removes every occurrence of the text. |
| `replace:"from","to"` | Replaces every occurrence of `from` with `to`. |
| `remove_home_url` | Turns every link to this site into a path relative to it: `https://shop.com/product/shirt/` becomes `product/shirt/`. Handles `http`/`https`, `www.` and a site in a subfolder; links to other sites are kept. |

Arguments are separated by commas and quoted with `"` or `'` (a quoted argument may hold commas and
pipes, but never `}}`). A token whose base does not resolve is left exactly as written, modifiers
included, and an unknown modifier is skipped. `{{ ai:NAME }}` tokens do not take modifiers yet.

The typical use is the link of a WhatsApp template URL button: the template declares
`https://shop.com/{{1}}`, so the variable must carry only what comes after the site address.
`{{ wc_first_product_review_path }}` already does that for the review link of the first purchased
product.

Register your own modifier (a built-in name replaces the built-in):

```php
joinotify_register_placeholder_modifier( 'upper', function( $value, $args, $payload ) {
    return mb_strtoupper( $value ); // null keeps the value unchanged
});
// {{ wc_billing_first_name | upper }}
```

---

## Settings

Add your own settings tab + page (cards/fields) to the plugin's Settings screen.

```php
joinotify_register_settings_tab([
    'id'      => 'my_app',
    'name'    => __( 'My App', 'my-textdomain' ),
    'icon'    => '<svg class="joinotify-tab-icon" ...>...</svg>',
    'section' => 'my_app',
]);

joinotify_register_settings_section([
    'id'     => 'my_app',
    'title'  => __( 'My App', 'my-textdomain' ),
    'layout' => 'cards',
    'cards'  => [[
        'id'     => 'my_app-credentials',
        'title'  => __( 'Credentials', 'my-textdomain' ),
        'fields' => [
            [ 'type' => 'text', 'key' => 'my_app_api_key', 'label' => __( 'API key', 'my-textdomain' ) ],
        ],
    ]],
]);
```

**Standard field types (no JavaScript):** `toggle`, `text`, `textarea`, `richtext`, `select`,
`phone`, `color`, `color-scale`, `input-group`, `input-button`. Integration cards (Settings →
Integrations) are declared the same way through `joinotify_register_integration()` (see
[Triggers & integrations](#triggers--integrations)); a card with these fields and an HTML `modal` is
fully configurable from PHP alone. Toggle keys declared only in your schema (not in the plugin's
default options) are still reset correctly to `'no'` when unchecked.

A `textarea` field can be edited as rich text with a variable picker: set `'component' => 'richtext'`,
a `placeholders` list and, in `component_props`, `single_line`, `allow_formatting` or `allow_emoji`
(see [`docs/integrations.md`](docs/integrations.md)). The value is still stored as plain text.

WhatsApp is always on since 2.8.0: it has no integration card, and the `enable_whatsapp_integration`
setting is kept at `'yes'` for add-ons that still read it, but nothing in Joinotify does. The
connection to Joinotify lives in a card at the top of Settings → General, fed by the `connection`
key of the settings bootstrap (`Joinotify/Admin/Settings/Bootstrap_Data`).

### Custom field components

Standard fields need no JavaScript. If your app needs a **custom control** (an OAuth "Connect"
widget, a provider-specific picker, a bespoke modal block), you can ship a Vue component and register
it in the global field registry — then reference it from PHP by `component` name. The registry is
race-safe: it exposes `window.JoinotifyFieldComponents` and fires a `joinotify:field-registry-ready`
event once it is ready (and sets `.ready = true` for listeners that attach later).

```js
// my-app-fields.js — enqueue this AFTER the Joinotify settings bundle.
function registerMyAppFields( api ) {
    api.register( 'my-app-connect', MyAppConnectComponent ); // Vue component
}

if ( window.JoinotifyFieldComponents && window.JoinotifyFieldComponents.ready ) {
    registerMyAppFields( window.JoinotifyFieldComponents );
} else {
    window.addEventListener( 'joinotify:field-registry-ready', ( event ) => registerMyAppFields( event.detail ) );
}
```

```php
// Reference it from a settings field or an integration modal block:
[ 'type' => 'my-app-connect', 'key' => 'my_app_connection', 'label' => __( 'Connection', 'my-textdomain' ) ]
```

If a referenced `component` is not registered, the field degrades gracefully (a plain text field /
"custom block not available" notice) instead of breaking the page.

---

## REST endpoints

Register a route under the plugin namespace (`joinotify/v1`) without authoring a class.

```php
joinotify_register_rest_route([
    'route'      => '/admin/my-app/ping',
    'methods'    => 'GET',
    'callback'   => function ( WP_REST_Request $request ) {
        return rest_ensure_response( [ 'status' => 'success', 'pong' => true ] );
    },
    // 'permission' => fn() => current_user_can( 'manage_options' ), // default
]);
// → GET /wp-json/joinotify/v1/admin/my-app/ping
```

---

## Runtime helpers

Besides the `joinotify_register_*()` registration facade, Joinotify ships read/resolve helpers you
can call anywhere at runtime (inside action handlers, your own hooks, REST callbacks, …). They are
thin, documented wrappers over the internal classes, so you never have to couple to namespaced code.

| Helper | Wraps | Returns |
|---|---|---|
| `joinotify_replace_placeholders($message, $payload, $mode)` | `Placeholders::replace_placeholders` | `string` |
| `joinotify_prepare_message($message, $payload)` | `Placeholders` + `{{ ai:NAME }}` | `string` |
| `joinotify_convert_html_to_whatsapp($message)` | rich text HTML → WhatsApp markdown | `string` |
| `joinotify_prepare_receiver($receiver, $payload)` | placeholders + phone format | `string` (digits) |
| `joinotify_get_placeholders($integration, $trigger, $context)` | `Placeholders::get_placeholders_list` | `array` |
| `joinotify_get_workflows($args)` | `get_posts()` (post type locked) | `WP_Post[]`/`int[]` |
| `joinotify_get_workflow_content($post_id)` | `Helpers::get_workflow_content_meta` | `array` |
| `joinotify_get_workflow_context($post_id)` | `Utils::get_context_from_post` | `string\|null` |
| `joinotify_find_workflow_item($content, $item_id)` | `Utils::find_workflow_item_by_id` | `array\|null` |
| `joinotify_workflow_has_content($post_id, $type)` | `Utils::check_workflow_content` | `bool` |
| `joinotify_get_senders()` | `Phone_Manager::get_senders` | `array` |
| `joinotify_is_valid_sender($sender)` | `Helpers::allowed_sender` | `bool` |
| `joinotify_format_phone($phone)` | `Helpers::validate_and_format_phone` | `string` |
| `joinotify_get_first_sender()` | first connected sender | `string\|null` |
| `joinotify_get_setting($key)` | `Admin::get_setting` | `mixed` (false if unset) |
| `joinotify_get_message_history($args)` | `Message_History::get_items` | `array` |
| `joinotify_send_whatsapp_message_text($sender, $receiver, $message, $delay)` | `Controller::send_message_text` | `int` |
| `joinotify_send_whatsapp_message_media($sender, $receiver, $media_type, $media, $caption, $delay)` | `Controller::send_message_media` | `int` |
| `joinotify_send_whatsapp_template($receiver, $template_name, $language, $components, $args)` | `Transport::send_message_template` (details) | `array{message_id, status}\|WP_Error` ([details](#sending-a-template-and-reading-the-outcome)) |
| `joinotify_get_whatsapp_templates($args)` | `Template_Repository::get_templates` | `array\|WP_Error` ([details](#reading-templates-and-the-customer-service-window)) |
| `joinotify_get_whatsapp_template($name, $language)` | `Template_Repository::find_or_fetch` | `array\|null` |
| `joinotify_build_whatsapp_template_components($variables)` | `Workflow_Processor::components_from_values` | `array` (components) |
| `joinotify_render_whatsapp_template($name, $language, $components)` | `Template_Repository::render` | `string` |
| `joinotify_get_whatsapp_window($phone, $sender)` | `Contact_Window::get` | `array{state, expires_at, remaining_seconds}` |

```php
// Resolve {{ ... }} tokens against a payload (eg: inside a custom action handler).
$text = joinotify_replace_placeholders( '{{ wc_billing_first_name }}, your order is ready!', $event_data );

// Send a WhatsApp message from the first connected sender.
$sender = joinotify_get_first_sender();

if ( $sender && joinotify_is_valid_sender( $sender ) ) {
    joinotify_send_whatsapp_message_text( $sender, joinotify_format_phone( '11999998888' ), $text );
}

// Introspect workflows: find every WooCommerce workflow that has at least one action.
foreach ( joinotify_get_workflows( array( 'fields' => 'ids' ) ) as $id ) {
    if ( joinotify_get_workflow_context( $id ) === 'woocommerce' && joinotify_workflow_has_content( $id, 'action' ) ) {
        // ... do something with $id ...
    }
}
```

### Sending a template and reading the outcome

`joinotify_send_whatsapp_template()` sends an approved template and tells you what happened, which
the other send helpers (they answer an HTTP code) do not. It goes through the same path as the
workflow actions — sender check, one-line parameters, message history, debug log — but makes a
single attempt unless you ask for the retry queue.

```php
$result = joinotify_send_whatsapp_template(
    '5541987654321',
    'codigo_acesso',
    'pt_BR',
    array(
        array( 'type' => 'body', 'parameters' => array( array( 'type' => 'text', 'text' => $code ) ) ),
        array( 'type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => array( array( 'type' => 'text', 'text' => $code ) ) ),
    ),
    array(
        'context' => array( 'source' => 'otp' ), // masks the code in the message history
    )
);

if ( is_wp_error( $result ) ) {
    $data = $result->get_error_data(); // status, response_code, reason, detail, meta_code, retryable, retry_after (429)
} else {
    $wamid = $result['message_id']; // $result['status'] is 'sent'
}
```

| `$args` key | Default | Meaning |
|---|---|---|
| `sender` | `joinotify_get_first_sender()` | origin number, digits only |
| `queue_on_failure` | `false` | put a send refused for a transient reason (429, 5xx, API unreachable) in the retry queue; the helper then answers `status: 'queued'` with an empty `message_id` |
| `context` | `array()` | dispatch context for the message history while the send runs (`source`: `otp`, `api`, …); the context set before the call is restored |

The error codes are `joinotify_no_sender`, `joinotify_invalid_sender`, `joinotify_template_missing`,
`joinotify_not_connected`, `joinotify_unreachable`, `joinotify_unauthorized` (401/403),
`joinotify_payment_required` (402), `joinotify_rate_limited` (429, with `retry_after` in seconds),
`joinotify_template_rejected` (Meta refused the template or its parameters) and
`joinotify_send_failed`. `response_code` is the HTTP status of the Joinotify API (0 when it was not
reached), `reason` the failure reason the history records, `detail` WhatsApp's own explanation, and
`status` the HTTP status a REST route of yours can answer with.

### Reading templates and the customer service window

A plugin that sends templates with its own placeholders — a recovery message, a reminder — reads
the account's templates, fills their variables itself and hands the values over already
resolved:

```php
$template = joinotify_get_whatsapp_template( 'carrinho_abandonado', 'pt_BR' );

if ( $template && 'APPROVED' === $template['status'] ) {
    $variables = array();

    foreach ( $template['variables'] as $variable ) {
        // `component` (header, body, button), `sub_type`, `index`, `key`, `label` and, for a URL
        // button, `url` as declared ("https://shop.test/?r={{1}}"): the value replaces the token only.
        $variables[] = array_merge( $variable, array( 'value' => my_value_for( $variable ) ) );
    }

    if ( 'IMAGE' === $template['header_format'] ) {
        $variables[] = array( 'component' => 'header', 'format' => 'image', 'value' => $image_url );
    }

    $components = joinotify_build_whatsapp_template_components( $variables );
    $result = joinotify_send_whatsapp_template( $phone, $template['name'], $template['language'], $components );
}
```

`joinotify_build_whatsapp_template_components()` does not run the values through the Joinotify
placeholders: a value goes out as given, brought to the one line Meta accepts (line breaks become
commas, markup is dropped), and named variables carry their `parameter_name`. `header_format` is
`TEXT`, `IMAGE`, `VIDEO`, `DOCUMENT`, `LOCATION`, or empty when the template has no header; a media
header has no token, yet Meta refuses the send without its link.

Free text and media reach a contact only inside the customer service window — 24 hours after the
contact's last message, 72 hours after a click-to-WhatsApp ad. `joinotify_get_whatsapp_window()`
asks the platform (`GET /contacts/{id}/window`) for one origin number:

```php
$window = joinotify_get_whatsapp_window( '5541987654321', $sender );

if ( 'open' === $window['state'] && $window['remaining_seconds'] > 5 * MINUTE_IN_SECONDS ) {
    joinotify_send_whatsapp_message_text( $sender, '5541987654321', $text );
} else {
    // closed or unknown: an approved template is always allowed.
}
```

`state` is `open`, `closed` (also for a number that never wrote in) or `unknown` (not connected,
platform unreachable, rate limited); `expires_at` is ISO 8601. The phone is matched once to a
contact of the base and the id kept; an open answer is cached until a minute before it closes, a
closed one for two minutes, and an inbound message forgets it.

---

## OTP login delivery channels

The passwordless login feature delivers verification codes through a pluggable
**channel** layer. WhatsApp ships by default; you can add e‑mail, Telegram, SMS
or any other transport by implementing `Channel_Interface` and registering it on
the `Joinotify/Otp_Login/Channels` filter — no core edits, no JavaScript. The
channel you register becomes selectable in the OTP Login integration modal
("Delivery channel").

```php
use MeuMouse\Joinotify\Otp_Login\Channel_Interface;
use MeuMouse\Joinotify\Otp_Login\Otp_Message;

class My_Email_Channel implements Channel_Interface {

    public function get_id() {
        return 'email';
    }

    public function get_label() {
        return __( 'E-mail', 'my-textdomain' );
    }

    public function is_configured() {
        // Everything an e-mail send needs is always available.
        return true;
    }

    public function supports( Otp_Message $message ) {
        // This channel needs a destination e-mail address.
        return '' !== trim( (string) $message->email );
    }

    public function send( Otp_Message $message ) {
        $sent = wp_mail(
            $message->email,
            __( 'Your verification code', 'my-textdomain' ),
            $message->body
        );

        return $sent ? true : new WP_Error( 'email_failed', __( 'Could not send the e-mail.', 'my-textdomain' ) );
    }
}

add_filter( 'Joinotify/Otp_Login/Channels', function( $channels ) {
    $channels['email'] = My_Email_Channel::class;

    return $channels;
});
```

`Otp_Message` carries everything a channel needs: `code`, `phone`, `email`,
`user` (the resolved `WP_User`, when any), `expiry_seconds`, the already‑composed
`body`, and a `context` array. The active channel is chosen by the
`otp_login_channel` setting and resolved through `Channel_Manager::send()`, which
validates `is_configured()`/`supports()`, dispatches, and logs failures.

**Related filters:** `Joinotify/Otp_Login/Message` (code message body),
`Joinotify/Otp_Login/Otp_Length`, `Joinotify/Otp_Login/Otp_Expiry_Time`,
`Joinotify/Otp_Login/Max_Attempts`, `Joinotify/Otp_Login/Sender` (WhatsApp sender),
`Joinotify/Otp_Login/Phone_Meta_Keys` (account lookup), and the
`Joinotify/Otp_Login/Code_Sent` action (fired after a successful delivery).

---

## Notification delivery channels

Workflow notifications are delivered through a pluggable **channel** layer
(`MeuMouse\Joinotify\Notifications`). WhatsApp (Evolution/slots proxy) ships by
default; you can add WhatsApp Official (Cloud API), Telegram, e‑mail, SMS or any
other transport by implementing `Channel_Interface` and registering it on the
`Joinotify/Notifications/Channels` filter — no core edits, no JavaScript.

This is the general-purpose sibling of the OTP channel layer above: OTP channels
deliver login codes (`Otp_Message`), notification channels deliver arbitrary
workflow messages (`Notification_Message`).

```php
use MeuMouse\Joinotify\Notifications\Channel_Interface;
use MeuMouse\Joinotify\Notifications\Notification_Message;
use MeuMouse\Joinotify\Notifications\Channel_Result;

class My_Telegram_Channel implements Channel_Interface {

    public function get_id() {
        return 'telegram';
    }

    public function get_label() {
        return __( 'Telegram', 'my-textdomain' );
    }

    public function is_configured() {
        return '' !== get_option( 'my_telegram_bot_token', '' );
    }

    public function get_capabilities() {
        return array( 'text', 'media' );
    }

    public function supports( Notification_Message $message ) {
        // Telegram needs a chat id (carried in meta) and a supported type.
        return '' !== (string) $message->get_meta( 'chat_id' )
            && in_array( $message->type, $this->get_capabilities(), true );
    }

    public function send( Notification_Message $message ) {
        $ok = my_telegram_send( $message->get_meta( 'chat_id' ), $message->content );

        return $ok
            ? Channel_Result::success( $this->get_id() )
            : Channel_Result::failure( $this->get_id(), 'telegram_failed', true );
    }
}

// 1 class + 1 filter line — that's it.
add_filter( 'Joinotify/Notifications/Channels', function( $channels ) {
    $channels['telegram'] = My_Telegram_Channel::class;

    return $channels;
});

// or, with the global helper:
joinotify_register_notification_channel( 'telegram', My_Telegram_Channel::class );
```

`Notification_Message` carries everything a channel needs: `channel`, `type`
(`text|media|audio`), `sender`, `receiver`, `content`, `media_type`, `media_url`,
`caption`, `attachments`, `delay`, a `context` array (e.g. `source`, `workflow_id`)
and a free‑form `meta` array for service‑specific fields (e‑mail subject, Telegram
`chat_id`, template params, ...). Read meta with `$message->get_meta( $key )`.

### Attachments

`$message->attachments` holds files already resolved by
`Builder\Attachments::resolve()`, so a channel never has to know where they came
from (media library, URL or the digital products of a WooCommerce order). Each
entry is:

```php
array(
    'name'   => 'guide.pdf',              // safe file name, extension guaranteed
    'path'   => '/abs/path/guide.pdf',    // set for local files, empty for remote
    'url'    => '',                       // set for remote files, empty for local
    'size'   => 128394,                   // bytes; 0 when unknown (remote)
    'mime'   => 'application/pdf',
    'remote' => false,
    'link'   => '',                       // download link, when the source has one
)
```

Read a file with `Attachments::get_contents( $file )`, which reads from disk or
downloads it, and returns `false` when unavailable. Decide per entry whether to
embed the bytes or hand the URL to the remote API:

```php
foreach ( $message->attachments as $file ) {
    if ( ! empty( $file['remote'] ) ) {
        $this->attach_by_url( $file['url'], $file['name'] );
        continue;
    }

    $contents = Attachments::get_contents( $file );

    if ( false !== $contents ) {
        $this->attach_bytes( $contents, $file['name'], $file['mime'] );
    }
}
```

> **Never fetch a WooCommerce download permission link to re‑send its bytes.**
> Every fetch spends one of the customer's own downloads and can leave them
> without access to what they bought. Use the resolved `path`, or send `link` as
> a link. The resolver already redirects a permission URL used as an attachment
> source to the order files for this reason.
>
> Attachments are a **modifier of an existing message type**, not a type of their
> own — do not add them to `get_capabilities()`, or `supports()` will reject
> plain messages. Guard on `$message->attachments` being non‑empty instead.

Send a notification through the layer with the global helper, which returns a
normalized `Channel_Result` (`is_success()`, `response_code`, `retryable`,
`queued`, `error`):

```php
$result = joinotify_dispatch_notification( array(
    'channel'  => 'telegram',  // omit to use the default channel (WhatsApp)
    'type'     => 'text',
    'receiver' => '123456',
    'content'  => 'Hello!',
    'meta'     => array( 'chat_id' => '123456' ),
) );

if ( $result->is_success() ) { /* ... */ }
```

`Channel_Manager::dispatch()` resolves the target channel (from the message or
the `Joinotify/Notifications/Default_Channel` filter), validates
`is_configured()`/`supports()`, dispatches, and logs failures. The default
WhatsApp channel (`whatsapp`, resolved to `Whatsapp_Cloud_Channel`) delegates
to `Api\Cloud_Client`, so its retry queue and message history are preserved
unchanged.

**Related filters/actions:** `Joinotify/Notifications/Channels` (registry),
`Joinotify/Notifications/Default_Channel` (fallback channel id),
`Joinotify/Notifications/Message_Before_Send` (mutate the message before send),
and the `Joinotify/Notifications/Message_Sent` action (fired after every
dispatch attempt, success or failure).

### What a template send records

Every WhatsApp template send (workflow action, builder test, retry queue, OTP
login) goes through `Api\Cloud_Client::send_message_template()`, which records it
twice:

- **Message history** — `content` holds the message as the recipient read it
  (the template header, body and footer with the values in place), and the new
  `meta` column holds `{ "template": { name, language, rendered_from, masked,
  parameters, components } }`. `parameters` has one entry per value
  (`component`, `index`, `key`, `value`); `components` is the payload sent to
  WhatsApp. The history REST items expose it as `template`.
- **Debug log** — while debug mode is on, every delivered message (template,
  text or media) is logged at `info` with code `dispatch_sent`; its context carries
  `source`, `workflow_id`, the recipient, the message body and, for templates, the
  same `template` block. Failed and queued sends are always logged as
  `error`/`warning`, and carry the `template` block even with debug mode off.

The template text comes from the local template listing, backed by a
long-lived copy in the `joinotify_template_snapshots` option, so the 15-minute
listing cache expiring does not lose it. When neither knows the template — a
site that has not listed its templates since updating, for one — the send loads
the listing once through `Template_Repository::find_or_fetch()` before going
out. Only when the account does not list the template does `content` fall back
to the name plus one `{{key}} = value` line per parameter, with `rendered_from`
set to `fallback`; the listing is then not asked for that template again for
10 minutes.

Components you build yourself are held to Meta's one-line rule before they go
out: a text parameter with a line break, a tab or more than four spaces in a
row (refused with error 132018) has its lines joined with a comma and its
blanks collapsed, through `Template_Repository::flatten_components()`. Values
Meta already accepts are sent exactly as given, and non-text parameters are
never touched. Markup is not stripped at this point — send plain text.

Login codes are never written down: values are masked (`••••••`) for sends
tagged with the `otp` source and for any `AUTHENTICATION` template. To redact
anything else, filter the details before they are stored — this changes both
stores, never the payload sent to WhatsApp:

```php
add_filter( 'Joinotify/Api/Template_Dispatch_Log', function( $template, $context ) {
    if ( 'nota_fiscal' === $template['name'] ) {
        $template['text'] = $template['name'];
        $template['parameters'] = array();
        $template['components'] = array();
    }

    return $template;
}, 10, 2 );
```

`$template` carries `name`, `language`, `text` (what goes into `content`),
`rendered_from`, `masked`, `parameters` and `components`; `$context` is the
dispatch context (`source`, `workflow_id`, ...).

---

## Joinotify Cloud sync

When the owner switches on **Joinotify Cloud sync** (Settings → General, or the Sources tab of
Joinotify → Audiences & Contacts, where each source also gets its own tags, site meta can be mapped
to custom fields and each form gets a rule), the plugin sends
the site's customers to the connected Joinotify account as contacts and what happens on the site
as **site events**, which start the account's flows through the "Site event" trigger. Everything
goes through a local outbox table and is sent in batches from a scheduled task — never during the
request that caused it. Nothing is queued while the switch is off.

### Sending your own events

```php
// Queue a custom event. The name must be "custom." plus 1–3 segments of [a-z0-9_].
// Returns the event id, or false when the sync is off or the name is out of the custom space.
joinotify_track(
    'custom.quote.requested',
    array( 'quote' => array( 'id' => 991, 'total' => '1290.00' ) ),   // read in flows as {{trigger.quote.total}}
    array(                                                              // optional: who it is about
        'ref'        => array( 'kind' => 'wp_user', 'id' => (string) $user_id ),
        'phone'      => '+5511987654321',
        'email'      => 'ana@example.com',
        'first_name' => 'Ana',
    )
);

// Describe it in the catalog the site reports, so the flow editor offers it with its fields.
add_filter( 'Joinotify/Cloud_Sync/Catalog', function( $entries ) {
    $entries[] = array(
        'name'          => 'custom.quote.requested',
        'schemaVersion' => 1,
        'sample'        => array( 'quote' => array( 'id' => 1, 'total' => '100.00' ) ), // made-up values only
    );

    return $entries;
} );
```

The contact block needs a `ref`: without one the event is still recorded, but reaches no contact. Joinotify finds the person by the `ref` first and by the phone after. A `ref` kind is one of `wp_user`,
`wc_customer`, `wc_guest` or `lead`; for the last two the id must be a hash (the plugin uses
`Contact::anonymous_ref()`, the SHA-256 of the lowercase e-mail), never personal data in the clear.

### Filters

| Filter | Receives | Use it to |
|---|---|---|
| `Joinotify/Cloud_Sync/Event_Data` | `$data, $name, $contact` | add data to one event or all of them; return `false` to drop the event |
| `Joinotify/Cloud_Sync/Order_Data` | `$data, $order` | add an order meta to every order the sync sends |
| `Joinotify/WooCommerce/Order_Types` | `$order_types` | set the order types the WooCommerce order triggers and the sync run for — `array( 'shop_order' )` by default, so the hidden orders other plugins create (such as Headpress split payment parts, `headpress_payment`) are skipped. Check an order with `Integrations\Woocommerce::is_shop_order( $order )` |
| `Joinotify/Cloud_Sync/Links` | `$links, $order, $event` | replace the order links (`payment_url`, `order_received_url`, `my_account_url`, `review_urls`) — a headless store points them at its own pages. `$event` is the site event (`wc.order.paid`, …) or `webhook` for the "Send webhook" action |
| `Joinotify/Cloud_Sync/Contact_Block` | `$block, $fields` | add a tag or attribute to the contact of every event and backfill row; `$fields['source']` says which integration built it (`woocommerce`, `wordpress`, `forms`, `carts`) |
| `Joinotify/Contacts/Sources/Forms` | `$forms` | list a form of another plugin on the Sources tab, as `{ plugin, id, title, fields: [{ id, label, type }] }` |
| `Joinotify/Cloud_Sync/Catalog` | `$entries` | describe `custom.*` events (see above) |
| `Joinotify/Cloud_Sync/Integrations` | `$found` | report an integration the site has, as `id => { version }` |
| `Joinotify/Cloud_Sync/Settings_Fields` | `$fields` | add a field to the sync's settings window |
| `Joinotify/Cloud_Api/Webhook_Events` | `$events` | subscribe the site's webhook endpoint to more Joinotify events |
| `Joinotify/Builder/Webhook_Action/Trigger_Body` | `$body, $event_data` | change what the "Send webhook" action sends in "trigger's data" mode |

The action `Joinotify/Cloud_Sync/Ready` fires once the sync is on and its emitters are listening —
the place to hook your own emitters. Platform webhook deliveries (including `contact.opted_in` /
`contact.opted_out`) reach `Joinotify/Cloud_Api/Webhook_Event` as `( $field, $value )`. The
platform's test event (sent from the "Delivery reports" block of Settings → General, marked
`joinotify_test` in its `value`) never reaches that hook: it is only recorded as the last test received.

The event catalog, with a sample of every event's data, is published in the Joinotify
documentation ("Catálogo de eventos do site"); the samples come from `Cloud_Sync\Catalog::definitions()`.

---

## Notes & gotchas

- **The API key at rest.** The Joinotify API key is stored sealed in `joinotify_settings`
  (`enc:v1:` + libsodium `crypto_secretbox`, keyed by `wp_salt( 'auth' )`). Read it with
  `MeuMouse\Joinotify\Core\Helpers::cloud_api_token()` (or `joinotify_get_setting(
  'whatsapp_cloud_api_token' )`), never from the option. Changing `AUTH_KEY`/`AUTH_SALT` makes the
  sealed key unreadable and the site reads as disconnected until the key is pasted again. Define
  `JOINOTIFY_CLOUD_API_TOKEN` in `wp-config.php` to keep the key out of the database altogether: it
  wins over the stored one, and the settings screen shows it as connected and locked.

- **Register early.** Hook your registrations on `plugins_loaded`/`init` so the filters are wired
  before the builder bootstrap and REST catalog are built.
- **Trigger context visibility.** A trigger context only shows up when its integration card is
  registered **and enabled** (its `setting_key` option is `'yes'`).
- **Handler return value.** Action handlers must return `bool`. Returning a non‑bool may stop the
  funnel unexpectedly.
- **Placeholder replacement.** Use `joinotify_replace_placeholders( $text, $payload )` (or the
  underlying `MeuMouse\Joinotify\Builder\Placeholders::replace_placeholders()`) inside your handler
  to resolve `{{ ... }}` tokens. See the [Runtime helpers](#runtime-helpers) table for the full set.
- **No JavaScript required for standard cases.** The action library modal renders your category tab,
  and the node settings drawer renders your `settings_schema` fields generically (the same renderer
  the triggers use) — you never touch the Vue frontend. A bespoke Vue `settings_component` (actions)
  or a [custom field component](#custom-field-components) (settings/integrations) is **optional** and
  only needed for non-standard widgets.
- **Backward compatible by design.** Every new extension point is additive: built-in schemas,
  defaults, structural (delay/branch) slugs and bracket-token handlers all still work exactly as
  before and act as the fallback when you don't override them.
