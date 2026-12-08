=== MuseConnect ===
Contributors: carenetsolutions
Tags: woocommerce, checkout, catalog, ai, ucp
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

MuseConnect makes a WooCommerce store discoverable and purchasable by AI shopping agents through the Universal Commerce Protocol (UCP).

== Description ==

MuseConnect lets a WooCommerce store speak the [Universal Commerce Protocol](https://ucp.dev). Agents can read the public catalog and open a checkout. Products, prices, tax, shipping, and orders stay in WooCommerce. The plugin does not store or transmit card numbers.

By default the agent hands the buyer to your store checkout to pay (human confirms). You can also set per-agent rules to allow, block, always hand off, or cap an order total.

Payment uses the store's existing WooCommerce Stripe gateway when you turn on autonomous checkout with Strict signature verification and that gateway is enabled and keyed. Otherwise the buyer is handed to the store's own checkout page. Autonomous checkout is off until you opt in, and it is not saved unless Signature verification is Strict.

Signature verification defaults to log only, so a checkout can be created before signing keys are in place. Switch it to Strict under WooCommerce → Settings → MuseConnect once signatures verify. Unsigned checkout changes are rejected only in Strict mode.

Advanced options under Settings (off by default): ACP bearer API key for Agentic Commerce Protocol checkout routes, and AP2 mandates for UCP. These are for merchants who need them; they are not required for normal UCP handoff.

== Installation ==

1. Upload the plugin directory to `/wp-content/plugins/`, or install the zip from the Plugins screen.
2. Activate MuseConnect. WooCommerce must already be active.
3. Open WooCommerce → Settings → MuseConnect and set the business name, support email, and policy links.
4. Set permalinks to any structure other than Plain.
5. Confirm `https://your-store.example/.well-known/ucp` returns JSON.

== Frequently Asked Questions ==

= Why does discovery 404? =

`/.well-known/ucp` and the handoff path `/ucp-checkout/` are served from WordPress `parse_request`. Plain permalinks make those paths 404. Choose a pretty permalink structure under Settings → Permalinks.

Some hosts and CDNs block `/.well-known/` before the request reaches WordPress. Allow `/.well-known/ucp` through that layer. Exclude `/.well-known/ucp`, `/ucp-checkout/`, the cart, and the checkout page from page caches.

= What is deleted when I delete the plugin? =

Nothing, unless you checked "Delete MuseConnect sessions, idempotency keys, and settings when the plugin is deleted" before deleting it. With that box checked, the plugin drops its session and idempotency tables (including unfinished idempotency rows) and deletes its settings, alerts, signing key, cached keys, rate-limit counters, dismissed-notice records, and per-product "hide from agents" flags (`_museconnect_hidden`). On multisite each site is cleaned only if that site's own box was checked. WooCommerce orders and MuseConnect order meta (`_museconnect_*` on orders) are kept either way.

= Does this work on multisite? =

Yes, per site. Tables use that site's `$wpdb->prefix`. Activating on the network still creates each site's tables the first time that site loads the plugin.

= Should I turn on strict signatures? =

Yes, after a signed request verifies. Signatures can only verify once "Remote key fetch" is turned on, because the agent's public keys must be downloaded first (see External services). Log only is the default so a store can be discovered before keys are configured. Strict rejects unsigned checkout changes with HTTP 401. Strict-mode signatures must include the `created` parameter and be no more than five minutes old. Reading a checkout stays open in both modes.

In the default log-only mode, anyone can create, update, or cancel a checkout session without a cryptographic signature. Anyone who knows a session id (a long random value) can also read that session, including buyer name, email, and address. That is intentional for easy setup. For a live store, switch Signature verification to Strict and enable Remote key fetch once agents are signing correctly.

Autonomous checkout is saved only when Signature verification is Strict. A captured signed request without an Idempotency-Key can still be replayed for about six minutes. Open-session caps are best-effort.

= Why does an old checkout return not found instead of canceled? =

While a checkout session row still exists past its expiry, GET returns it as `canceled`. Abandoned sessions with no linked order are removed by the daily purge at expiry so buyer details do not linger; after that, the same id is an application `not_found`. Completed and already-canceled sessions are kept for the retention window (default 30 days) before purge.

= Where do I get support, and how do I report a vulnerability? =

Store buyers should use the support email configured under WooCommerce → Settings → MuseConnect. Report a vulnerability in this plugin to the WordPress.org Plugin Security Team (plugins@wordpress.org) so it can be passed to the author privately. Please do not file a public ticket or post details of an undisclosed security issue.

== External services ==

MuseConnect has no service of its own and sends no usage data. It connects to the following.

= Public keys of AI agents =

This is off by default. Nothing is downloaded until you tick "Remote key fetch" under WooCommerce → Settings → MuseConnect.

When it is on, the plugin downloads the public keys of the AI agent that sent a request, to check who signed it. The address is chosen by the sender, in the request it makes to your store, so there is no single provider. The plugin fetches an address only when:

* a checkout change carries an HTTP message signature. The address comes from the `Signature-Agent` header (including `/.well-known/http-message-signatures-directory` on that host) or the profile URL in the `UCP-Agent` header, plus a `jwks_uri` or key URL listed in the document it returns.
* you turned on AP2 and a request carries a checkout mandate. The address is the platform profile URL in the request, plus a `jwks_uri` listed there.

Only HTTPS addresses are fetched, with `wp_safe_remote_get()`. Your server's IP address and a `WordPress/<version>` user agent are visible to that host. No buyer, order, or card data is sent. Responses are cached. The terms and privacy policy are those of the agent's operator.

= Stripe, through the WooCommerce Stripe gateway =

Only when you turn on autonomous checkout with Strict signatures and have the separate WooCommerce Stripe Payment Gateway plugin enabled. The payment token the agent sent, and the order being paid, are passed to that plugin, which sends them to Stripe to charge the order. MuseConnect itself does not contact Stripe and never sees a card number or CVV. If the gateway is missing, disabled, not keyed, or not a supported version, the buyer is handed to your checkout instead.

Stripe is provided by Stripe, Inc.: [terms of service](https://stripe.com/legal/ssa), [privacy policy](https://stripe.com/privacy).

= Requests that stay on your site =

* The status screen requests this site's own `/.well-known/ucp` URL to show whether discovery is reachable.
* If a payment cannot be confirmed, or an order cannot be cleaned up, the plugin emails the support address in its settings with `wp_mail()`, at most once per hour per alert type. The message names the alert and contains no card number.

== Screenshots ==

1. MuseConnect settings: business details and agent rules
2. Discovery / status checks for agents
3. AI orders log
4. Per-product agent visibility

== Changelog ==

= 0.1.1 =
* Harden public catalog and checkout against oversized requests: line-item and variation caps, catalog product rate limits, tighter per-IP session create default.
* Safer degraded paths: keep Create idempotency claims when response storage fails; AP2 display sign failure no longer rewrites terminal status; canceled sessions block unpaid storefront handoff; order-insensitive totals drift check.
* Prefix REST namespaces with museconnect/; purge abandoned expired checkouts and unfinished idempotency rows; clear per-product hide flags on opt-in uninstall.
* Align AP2 JSON canonicalization with RFC 8785; narrow Stripe bridge POST writes; create-per-IP default 50; reject short ACP keys; dismissible schema notices; clearer readme on open defaults.
* Omit an unset WooCommerce terms page from checkout links; declare Cart and Checkout block compatibility; ask before a handoff replaces a cart that already has items; fail closed when OpenSSL is missing; cap failed remote key fetches per IP and per hour.

= 0.1.0 =
* First release. Catalog search and lookup, checkout sessions, human handoff, per-agent block/handoff/cap rules, and an optional WooCommerce Stripe bridge (autonomous only with Strict signatures). Privacy export/erase for checkout sessions. Advanced ACP and AP2 settings remain off by default.

== Upgrade Notice ==

= 0.1.1 =
Review hardening, namespace prefix, privacy purge, and related WordPress.org resubmission fixes.

= 0.1.0 =
First release.
