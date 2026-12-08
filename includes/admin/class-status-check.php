<?php
/**
 * Self-check rendered in the Status section.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Admin;

use MuseConnect\Discovery\Manifest_Builder;
use MuseConnect\Installer;
use MuseConnect\Payments\Configurable_Handler;
use MuseConnect\Plugin;
use MuseConnect\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Builds and renders pass/warn/fail rows.
 */
final class Status_Check {

	private const PROBE_TRANSIENT = 'museconnect_status_probe';

	/**
	 * Run every check.
	 *
	 * @return array<int,array{label:string,level:string,detail:string}>
	 */
	public static function run(): array {
		$rows     = array();
		$manifest = ( new Manifest_Builder() )->build();
		$ucp      = is_array( $manifest['ucp'] ?? null ) ? $manifest['ucp'] : array();

		$rows[] = self::row(
			__( 'Manifest', 'museconnect' ),
			empty( $ucp['version'] ) ? 'fail' : 'pass',
			empty( $ucp['version'] )
				? __( 'The manifest could not be built.', 'museconnect' )
				/* translators: %s: UCP version. */
				: sprintf( __( 'Builds correctly (UCP %s).', 'museconnect' ), $ucp['version'] )
		);

		$rows[] = self::row(
			__( 'Database tables', 'museconnect' ),
			Installer::is_current() ? 'pass' : 'fail',
			Installer::is_current()
				? __( 'Created and up to date.', 'museconnect' )
				: __( 'Missing or out of date. Agent checkouts will fail until they are created. Deactivate and reactivate MuseConnect, or ask your host whether the database user can create tables.', 'museconnect' )
		);

		$rows[] = self::probe_row();
		$rows[] = self::handoff_row();

		$capabilities = array_keys( is_array( $ucp['capabilities'] ?? null ) ? $ucp['capabilities'] : array() );
		$rows[]       = self::row(
			__( 'Capabilities', 'museconnect' ),
			$capabilities ? 'pass' : 'fail',
			$capabilities ? implode( ', ', $capabilities ) : __( 'No capabilities are advertised.', 'museconnect' )
		);

		$bridge = Plugin::instance()->payment_bridges()->active();
		$rows[] = self::row(
			__( 'Payment bridge', 'museconnect' ),
			null !== $bridge ? 'pass' : ( Settings::is_autonomous() ? 'warn' : 'pass' ),
			null !== $bridge
				/* translators: %s: bridge id. */
				? sprintf( __( 'Active: %s', 'museconnect' ), $bridge->get_id() )
				: __( 'No active bridge; checkouts are handed off to a human.', 'museconnect' )
		);

		foreach ( Plugin::instance()->payment_bridges()->bridges() as $candidate ) {
			if ( ! $candidate instanceof Configurable_Handler ) {
				continue;
			}
			$failure = $candidate->handler_warning();
			if ( '' !== $failure ) {
				/* translators: %s: payment method name, e.g. Stripe. */
				$rows[] = self::row( sprintf( __( '%s gateway', 'museconnect' ), $candidate->handler_label() ), 'warn', $failure );
			}
			$rows[] = self::handler_row( $candidate );
		}

		$handlers = $ucp['payment_handlers'] ?? array();
		if ( $handlers instanceof \stdClass ) {
			$handlers = (array) $handlers;
		}
		$handlers       = is_array( $handlers ) ? $handlers : array();
		$handlers_empty = ! $handlers;
		$rows[]         = self::row(
			__( 'Advertised payment handlers', 'museconnect' ),
			$handlers_empty && Settings::is_autonomous() ? 'warn' : 'pass',
			$handlers_empty
				? __( 'None advertised (expected in human-confirms mode or without a bridge).', 'museconnect' )
				: implode( ', ', array_keys( $handlers ) )
		);

		$rows[] = self::row(
			__( 'Confirmation mode', 'museconnect' ),
			'pass',
			Settings::is_autonomous() ? __( 'Autonomous', 'museconnect' ) : __( 'Human confirms', 'museconnect' )
		);

		$rows[] = self::row(
			__( 'Signature mode', 'museconnect' ),
			'pass',
			Settings::SIGNATURES_STRICT === Settings::get( 'signature_mode' ) ? __( 'Strict', 'museconnect' ) : __( 'Log only', 'museconnect' )
		);

		$rows[] = self::signature_keys_row();

		$rows[] = self::last_checkout_row();

		$stuck  = count( Reconcile_Action::stuck_sessions() );
		$rows[] = self::row(
			__( 'Sessions needing reconcile', 'museconnect' ),
			$stuck > 0 ? 'warn' : 'pass',
			(string) $stuck
		);

		$rows[] = Merchant_Alerts::status_row();

		return array_merge( $rows, self::browser_path_rows() );
	}

	/**
	 * Autonomous mode needs a complete handler. The version warning above stays separate.
	 *
	 * @param Configurable_Handler $bridge Bridge to report on.
	 * @return array{label:string,level:string,detail:string}
	 */
	private static function handler_row( Configurable_Handler $bridge ): array {
		/* translators: %s: payment method name, e.g. Stripe. */
		$label   = sprintf( __( '%s handler', 'museconnect' ), $bridge->handler_label() );
		$missing = $bridge->missing_handler_fields();
		if ( ! Settings::is_autonomous() ) {
			return self::row(
				$label,
				'pass',
				__( 'In-chat charge is off until autonomous mode is selected.', 'museconnect' )
			);
		}
		if ( $missing ) {
			return self::row(
				$label,
				'warn',
				sprintf(
					/* translators: %s: comma-separated handler field names. */
					__( 'Autonomous checkout cannot charge in chat until these handler fields are set: %s.', 'museconnect' ),
					implode( ', ', $missing )
				)
			);
		}
		/* translators: %s: payment method name, e.g. Stripe. */
		return self::row( $label, 'pass', sprintf( __( 'The %s handler declaration is complete.', 'museconnect' ), $bridge->handler_label() ) );
	}

	/**
	 * Echo the rows as a table.
	 */
	public static function render(): void {
		echo '<table class="form-table museconnect-status">';
		foreach ( self::run() as $row ) {
			printf(
				'<tr><th scope="row">%1$s</th><td><span class="museconnect-badge museconnect-badge--%2$s">%3$s</span> %4$s</td></tr>',
				esc_html( $row['label'] ),
				esc_attr( $row['level'] ),
				esc_html( strtoupper( $row['level'] ) ),
				esc_html( $row['detail'] )
			);
		}
		echo '</table>';
	}

	/**
	 * Build a row.
	 *
	 * @param string $label  Row label.
	 * @param string $level  pass|warn|fail.
	 * @param string $detail Detail text.
	 * @return array{label:string,level:string,detail:string}
	 */
	private static function row( string $label, string $level, string $detail ): array {
		return array(
			'label'  => $label,
			'level'  => $level,
			'detail' => $detail,
		);
	}

	/**
	 * Fetch /.well-known/ucp over HTTP (cached for a minute).
	 *
	 * @return array{label:string,level:string,detail:string}
	 */
	private static function probe_row(): array {
		$label  = __( 'Discovery endpoint', 'museconnect' );
		$cached = get_transient( self::PROBE_TRANSIENT );
		if ( is_array( $cached ) ) {
			return self::row( $label, (string) $cached['level'], (string) $cached['detail'] );
		}

		$response = wp_safe_remote_get(
			home_url( '/.well-known/ucp' ),
			array( 'timeout' => 5 )
		);

		if ( is_wp_error( $response ) ) {
			$level  = 'fail';
			$detail = $response->get_error_message();
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( 200 === $code && is_array( $body ) && isset( $body['ucp'] ) ) {
				$level  = 'pass';
				$detail = __( 'Reachable and returns JSON.', 'museconnect' );
			} else {
				$level = 'fail';
				/* translators: %d: HTTP status code. */
				$detail = sprintf( __( 'Unexpected response (HTTP %d). Check permalinks and HTTPS.', 'museconnect' ), $code );
			}
		}

		set_transient(
			self::PROBE_TRANSIENT,
			array(
				'level'  => $level,
				'detail' => $detail,
			),
			MINUTE_IN_SECONDS
		);
		return self::row( $label, $level, $detail );
	}

	/**
	 * Remind merchants that the handoff URL must not be page-cached.
	 *
	 * @return array{label:string,level:string,detail:string}
	 */
	private static function handoff_row(): array {
		return self::row(
			__( 'Checkout handoff', 'museconnect' ),
			'pass',
			__( 'GET /ucp-checkout/{id} rebuilds an empty cart and redirects to checkout. A cart that already has items asks the shopper to continue first. Exclude /.well-known/ucp, /ucp-checkout/, the cart, and checkout from page caches.', 'museconnect' )
		);
	}

	/**
	 * Advisory browser-path checks. Levels are pass or warn only.
	 *
	 * @return array<int,array{label:string,level:string,detail:string}>
	 */
	private static function browser_path_rows(): array {
		$plugins = self::readiness_plugins();

		return array(
			self::guest_checkout_row(),
			self::commerce_page_row(
				__( 'Cart page', 'museconnect' ),
				absint( get_option( 'woocommerce_cart_page_id' ) ),
				'woocommerce_cart',
				'woocommerce/cart',
				__( 'Set a published cart page that contains the cart shortcode or cart block.', 'museconnect' )
			),
			self::commerce_page_row(
				__( 'Checkout page', 'museconnect' ),
				absint( get_option( 'woocommerce_checkout_page_id' ) ),
				'woocommerce_checkout',
				'woocommerce/checkout',
				__( 'Set a published checkout page that contains the checkout shortcode or checkout block.', 'museconnect' )
			),
			self::https_row(),
			self::listed_plugin_row(
				__( 'Page cache', 'museconnect' ),
				$plugins['cache'],
				true,
				__( 'No known cache plugin is active.', 'museconnect' ),
				__( 'A cache plugin is active. Exclude the cart, checkout, /.well-known/ucp, and /ucp-checkout/ from it.', 'museconnect' )
			),
			self::listed_plugin_row(
				__( 'Captcha or bot blocker', 'museconnect' ),
				$plugins['captcha'],
				true,
				__( 'No known captcha or bot-blocker plugin is active.', 'museconnect' ),
				__( 'Manual check: a captcha or bot-blocker plugin is active and can stop AI shopping agents in the browser.', 'museconnect' )
			),
			self::product_image_row(),
			self::stock_visibility_row(),
		);
	}

	/**
	 * Plugin basenames used by the browser-path scan.
	 *
	 * @return array{cache: string[], captcha: string[]}
	 */
	private static function readiness_plugins(): array {
		$defaults = array(
			'cache'   => array(
				'wp-rocket/wp-rocket.php',
				'w3-total-cache/w3-total-cache.php',
				'litespeed-cache/litespeed-cache.php',
				'wp-super-cache/wp-cache.php',
			),
			'captcha' => array(
				'wordfence/wordfence.php',
				'google-captcha/google-captcha.php',
				'simple-cloudflare-turnstile/simple-cloudflare-turnstile.php',
				'cloudflare/cloudflare.php',
			),
		);

		/**
		 * Filters plugin basenames the browser readiness scan looks for.
		 *
		 * @since 0.1.0
		 *
		 * @param array{cache: string[], captcha: string[]} $lists Basename lists.
		 */
		$filtered = apply_filters( 'museconnect_readiness_plugins', $defaults );
		if ( ! is_array( $filtered ) ) {
			return $defaults;
		}

		$out = array();
		foreach ( $defaults as $key => $fallback ) {
			$list        = isset( $filtered[ $key ] ) && is_array( $filtered[ $key ] ) ? $filtered[ $key ] : $fallback;
			$out[ $key ] = array_values( array_filter( array_map( 'strval', $list ) ) );
		}
		return $out;
	}

	/**
	 * Whether a plugin basename is active.
	 *
	 * @param string $file Plugin basename.
	 */
	private static function plugin_active( string $file ): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return function_exists( 'is_plugin_active' ) && is_plugin_active( $file );
	}

	/**
	 * Whether any basename in the list is active.
	 *
	 * @param string[] $files Plugin basenames.
	 */
	private static function any_plugin_active( array $files ): bool {
		foreach ( $files as $file ) {
			if ( '' !== $file && self::plugin_active( $file ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Guest checkout option.
	 *
	 * @return array{label:string,level:string,detail:string}
	 */
	private static function guest_checkout_row(): array {
		$enabled = 'yes' === get_option( 'woocommerce_enable_guest_checkout' );
		return self::row(
			__( 'Guest checkout', 'museconnect' ),
			$enabled ? 'pass' : 'warn',
			$enabled
				? __( 'Guests can check out.', 'museconnect' )
				: __( 'Turn on WooCommerce guest checkout so a shopper is not forced to create an account.', 'museconnect' )
		);
	}

	/**
	 * Cart or checkout page contains the shortcode or block.
	 *
	 * @param string $label     Row label.
	 * @param int    $page_id   WooCommerce page id option.
	 * @param string $shortcode Shortcode tag.
	 * @param string $block     Block name without the wp: prefix.
	 * @param string $hint      Warning text.
	 * @return array{label:string,level:string,detail:string}
	 */
	private static function commerce_page_row( string $label, int $page_id, string $shortcode, string $block, string $hint ): array {
		$post    = $page_id > 0 ? get_post( $page_id ) : null;
		$content = ( $post instanceof \WP_Post && 'publish' === $post->post_status ) ? (string) $post->post_content : '';
		$ready   = '' !== $content && ( has_shortcode( $content, $shortcode ) || str_contains( $content, '<!-- wp:' . $block ) );
		return self::row( $label, $ready ? 'pass' : 'warn', $ready ? __( 'Published and contains the cart or checkout UI.', 'museconnect' ) : $hint );
	}

	/**
	 * Site URL scheme.
	 *
	 * @return array{label:string,level:string,detail:string}
	 */
	private static function https_row(): array {
		$https = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );
		return self::row(
			__( 'HTTPS', 'museconnect' ),
			$https ? 'pass' : 'warn',
			$https
				? __( 'The site URL uses https.', 'museconnect' )
				: __( 'Serve the site over https. UCP and browser checkout both expect it.', 'museconnect' )
		);
	}

	/**
	 * One plugin-list row. When $warn_when_active is true, an active plugin warns.
	 *
	 * @param string   $label           Row label.
	 * @param string[] $files           Basenames.
	 * @param bool     $warn_when_active True for cache and captcha lists.
	 * @param string   $pass_detail     Detail when the row passes.
	 * @param string   $warn_detail     Detail when the row warns.
	 * @return array{label:string,level:string,detail:string}
	 */
	private static function listed_plugin_row( string $label, array $files, bool $warn_when_active, string $pass_detail, string $warn_detail ): array {
		$active = self::any_plugin_active( $files );
		$warn   = $warn_when_active ? $active : ! $active;
		return self::row( $label, $warn ? 'warn' : 'pass', $warn ? $warn_detail : $pass_detail );
	}

	/**
	 * Sampled published products should have a featured image.
	 *
	 * @return array{label:string,level:string,detail:string}
	 */
	private static function product_image_row(): array {
		$products = function_exists( 'wc_get_products' ) ? wc_get_products(
			array(
				'status' => 'publish',
				'limit'  => 20,
				'return' => 'objects',
			)
		) : array();
		$missing  = 0;
		$sampled  = 0;
		foreach ( (array) $products as $product ) {
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			++$sampled;
			if ( ! $product->get_image_id() ) {
				++$missing;
			}
		}
		if ( 0 === $sampled ) {
			return self::row( __( 'Product images', 'museconnect' ), 'pass', __( 'No published products to sample.', 'museconnect' ) );
		}
		return self::row(
			__( 'Product images', 'museconnect' ),
			$missing > 0 ? 'warn' : 'pass',
			$missing > 0
				/* translators: 1: products missing an image, 2: sample size. */
				? sprintf( __( '%1$d of %2$d sampled published products have no image. Add images so AI shopping agents can show them.', 'museconnect' ), $missing, $sampled )
				/* translators: %d: sample size. */
				: sprintf( __( 'All %d sampled published products have an image.', 'museconnect' ), $sampled )
		);
	}

	/**
	 * Storefront stock hiding versus what the agent catalog still lists.
	 *
	 * @return array{label:string,level:string,detail:string}
	 */
	private static function stock_visibility_row(): array {
		$storefront_hides = 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' );
		$catalog_hides    = (bool) Settings::get( 'catalog_exclude_out_of_stock' );
		$mismatch         = $storefront_hides && ! $catalog_hides;
		return self::row(
			__( 'Stock visibility', 'museconnect' ),
			$mismatch ? 'warn' : 'pass',
			$mismatch
				? __( 'WooCommerce hides out-of-stock items in the shop, but agent search can still list them. Turn on "Hide out-of-stock products from agent search".', 'museconnect' )
				: __( 'Storefront stock hiding and agent search agree.', 'museconnect' )
		);
	}

	/**
	 * Whether the features that need downloaded agent keys can get them.
	 *
	 * @return array{label:string,level:string,detail:string}
	 */
	private static function signature_keys_row(): array {
		$label  = __( 'Signature keys', 'museconnect' );
		$strict = Settings::SIGNATURES_STRICT === Settings::get( 'signature_mode' );
		$ap2    = ! empty( Settings::get( 'ap2_enabled' ) );

		if ( Settings::get( 'allow_remote_key_fetch' ) ) {
			return self::row( $label, 'pass', __( 'Remote key fetch is on; agent keys can be downloaded.', 'museconnect' ) );
		}

		$problems = array();
		if ( $strict ) {
			$problems[] = __( 'signed UCP checkout changes will be rejected with 401 in Strict mode', 'museconnect' );
		}
		if ( $ap2 ) {
			$problems[] = __( 'AP2 mandates will fail verification once cached keys expire', 'museconnect' );
		}
		if ( ! $problems ) {
			return self::row( $label, 'pass', __( 'Remote key fetch is off. Nothing that is turned on needs it.', 'museconnect' ) );
		}

		return self::row(
			$label,
			'warn',
			sprintf(
				/* translators: %s: what fails while remote key fetch is off. */
				__( 'Remote key fetch is off, so agent keys can\'t be downloaded: %s. Turn it on in MuseConnect settings.', 'museconnect' ),
				implode( '; ', $problems )
			)
		);
	}

	/**
	 * Newest paid UCP order.
	 *
	 * @return array{label:string,level:string,detail:string}
	 */
	private static function last_checkout_row(): array {
		$label  = __( 'Last successful agent checkout', 'museconnect' );
		$orders = wc_get_orders(
			array(
				'created_via' => 'ucp',
				'status'      => array( 'processing', 'completed' ),
				'limit'       => 1,
				'orderby'     => 'date',
				'order'       => 'DESC',
			)
		);
		if ( empty( $orders ) ) {
			return self::row( $label, 'pass', __( 'None yet.', 'museconnect' ) );
		}
		$date = $orders[0]->get_date_created();
		return self::row(
			$label,
			'pass',
			/* translators: 1: order number, 2: date. */
			sprintf( __( 'Order #%1$s on %2$s', 'museconnect' ), $orders[0]->get_order_number(), $date ? wc_format_datetime( $date ) : '' )
		);
	}
}
