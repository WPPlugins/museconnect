<?php
/**
 * Plugin settings: the single option schema every phase reads.
 *
 * @package MuseConnect
 */

namespace MuseConnect;

use MuseConnect\Payments\Payment_Bridge_Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Typed access to the museconnect_settings option.
 */
final class Settings {

	public const OPTION = 'museconnect_settings';

	public const MODE_HUMAN_CONFIRMS = 'human_confirms';
	public const MODE_AUTONOMOUS     = 'autonomous';

	public const SIGNATURES_LOG_ONLY = 'log_only';
	public const SIGNATURES_STRICT   = 'strict';

	public const POLICY_LINK_TYPES = array( 'privacy_policy', 'terms_of_service', 'refund_policy', 'shipping_policy' );

	public const AGENT_ACTIONS = array( 'allow', 'block', 'handoff', 'limit' );

	public const STRIPE_HANDLER_KEY = 'stripe';

	public const HANDLER_FIELDS = array( 'name', 'id', 'version', 'spec', 'schema' );

	/**
	 * Last stored value and its sanitized form. A changed option misses the cache.
	 *
	 * @var array{stored:array<string, mixed>, clean:array<string, mixed>}|null
	 */
	private static ?array $memo = null;

	/**
	 * Default values. Keys here are the complete schema.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'business_name'                => '',
			'support_email'                => '',
			'policy_links'                 => array_fill_keys( self::POLICY_LINK_TYPES, '' ),
			'payment_gateway'              => '',
			'confirmation_mode'            => self::MODE_HUMAN_CONFIRMS,
			'catalog_exclude_out_of_stock' => true,
			'catalog_excluded_categories'  => array(),
			'signature_mode'               => self::SIGNATURES_LOG_ONLY,
			'allow_remote_key_fetch'       => false,
			'session_ttl_minutes'          => 60,
			'delete_data_on_uninstall'     => false,
			'handlers'                     => array( self::STRIPE_HANDLER_KEY => self::empty_handler() ),
			'stripe_handler'               => self::empty_handler(),
			'agent_rules'                  => array(),
			'acp_bearer_hash'              => '',
			'acp_agent_identity'           => '',
			'ap2_enabled'                  => false,
			'ap2_required'                 => false,
			'ap2_clock_skew_seconds'       => 60,
			'ap2_key_id'                   => '',
		);
	}

	/**
	 * All settings, merged over defaults and sanitized.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		if ( null === self::$memo || self::$memo['stored'] !== $stored ) {
			self::$memo = array(
				'stored' => $stored,
				'clean'  => self::sanitize( $stored ),
			);
		}
		return self::$memo['clean'];
	}

	/**
	 * One setting value.
	 *
	 * @param string $key Setting key from defaults().
	 * @return mixed
	 */
	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Store settings (unknown keys dropped, values sanitized).
	 *
	 * @param array<string, mixed> $values Partial or full settings.
	 */
	public static function update( array $values ): void {
		$current = self::all();
		if ( isset( $values['policy_links'] ) && is_array( $values['policy_links'] ) ) {
			$values['policy_links'] = array_merge( $current['policy_links'], $values['policy_links'] );
		}
		$posted_handlers = isset( $values['handlers'] ) && is_array( $values['handlers'] ) ? $values['handlers'] : array();
		if ( isset( $values['stripe_handler'] ) && is_array( $values['stripe_handler'] ) && ! isset( $posted_handlers[ self::STRIPE_HANDLER_KEY ] ) ) {
			$posted_handlers[ self::STRIPE_HANDLER_KEY ] = $values['stripe_handler'];
		}
		if ( $posted_handlers ) {
			$merged = $current['handlers'];
			foreach ( $posted_handlers as $key => $fields ) {
				if ( is_array( $fields ) ) {
					$merged[ $key ] = array_merge( is_array( $merged[ $key ] ?? null ) ? $merged[ $key ] : array(), $fields );
				}
			}
			$values['handlers'] = $merged;
		}
		unset( $values['stripe_handler'], $current['stripe_handler'] );
		if ( array_key_exists( 'agent_rules', $values ) ) {
			$rejected = array();
			$zero_cap = array();
			self::sanitize_agent_rules( $values['agent_rules'], $rejected, $zero_cap );
			foreach ( $rejected as $match ) {
				if ( class_exists( '\WC_Admin_Settings' ) ) {
					\WC_Admin_Settings::add_error(
						sprintf(
							/* translators: %s: the match text the merchant entered. */
							__( 'Agent rule not saved: "%s" is not a valid profile URL or *.', 'museconnect' ),
							sanitize_text_field( $match )
						)
					);
				}
			}
			foreach ( $zero_cap as $match ) {
				if ( class_exists( '\WC_Admin_Settings' ) ) {
					\WC_Admin_Settings::add_error(
						sprintf(
							/* translators: %s: the match text the merchant entered. */
							__( 'Agent rule "%s": a cap of 0 is ignored. Use Block to refuse the agent, or Always hand off to require a human.', 'museconnect' ),
							sanitize_text_field( $match )
						)
					);
				}
			}
		}//end if
		$merged = array_merge( $current, $values );
		$clean  = self::sanitize( $merged );
		if (
			self::MODE_AUTONOMOUS === ( $merged['confirmation_mode'] ?? '' )
			&& self::SIGNATURES_STRICT !== ( $clean['signature_mode'] ?? '' )
			&& class_exists( '\WC_Admin_Settings' )
		) {
			\WC_Admin_Settings::add_error(
				__( 'Autonomous checkout was not saved. Turn Signature verification to Strict first, then save Autonomous again.', 'museconnect' )
			);
		}
		update_option( self::OPTION, $clean, true );
	}

	/**
	 * Business name, falling back to the site title.
	 */
	public static function business_name(): string {
		$name = (string) self::get( 'business_name' );
		return '' !== $name ? $name : (string) get_bloginfo( 'name' );
	}

	/**
	 * Support email, falling back to the admin email.
	 */
	public static function support_email(): string {
		$email = (string) self::get( 'support_email' );
		return '' !== $email ? $email : (string) get_option( 'admin_email' );
	}

	/**
	 * True only when the merchant opted into autonomous checkout with strict signatures.
	 */
	public static function is_autonomous(): bool {
		return self::MODE_AUTONOMOUS === self::get( 'confirmation_mode' )
			&& self::SIGNATURES_STRICT === self::get( 'signature_mode' );
	}

	/**
	 * Coerce arbitrary input into the schema. Anything invalid falls back to the safe default.
	 *
	 * @param array<string, mixed> $input Raw values.
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $input ): array {
		$defaults     = self::defaults();
		$has_handlers = is_array( $input['handlers'] ?? null );
		$input        = array_merge( $defaults, $input );
		$out          = $defaults;

		$out['business_name'] = is_scalar( $input['business_name'] ?? '' )
			? sanitize_text_field( (string) ( $input['business_name'] ?? '' ) )
			: '';

		$out['support_email'] = sanitize_email( is_scalar( $input['support_email'] ?? '' ) ? (string) $input['support_email'] : '' );

		$links = is_array( $input['policy_links'] ?? null ) ? $input['policy_links'] : array();
		foreach ( self::POLICY_LINK_TYPES as $type ) {
			$raw                          = $links[ $type ] ?? '';
			$out['policy_links'][ $type ] = esc_url_raw( is_scalar( $raw ) ? (string) $raw : '' );
		}

		$out['payment_gateway'] = sanitize_key( is_scalar( $input['payment_gateway'] ?? '' ) ? (string) $input['payment_gateway'] : '' );

		$mode                     = $input['confirmation_mode'] ?? '';
		$out['confirmation_mode'] = self::MODE_AUTONOMOUS === $mode ? self::MODE_AUTONOMOUS : self::MODE_HUMAN_CONFIRMS;

		if ( array_key_exists( 'catalog_exclude_out_of_stock', $input ) ) {
			$out['catalog_exclude_out_of_stock'] = self::parse_bool( $input['catalog_exclude_out_of_stock'] );
		}

		$cats = array();
		if ( is_array( $input['catalog_excluded_categories'] ?? null ) ) {
			foreach ( $input['catalog_excluded_categories'] as $cat ) {
				if ( ! is_scalar( $cat ) ) {
					continue;
				}
				$id = absint( $cat );
				if ( $id > 0 ) {
					$cats[] = $id;
				}
			}
		}
		$out['catalog_excluded_categories'] = array_values( array_unique( $cats ) );

		$sig                   = $input['signature_mode'] ?? '';
		$out['signature_mode'] = self::SIGNATURES_STRICT === $sig ? self::SIGNATURES_STRICT : self::SIGNATURES_LOG_ONLY;

		$out['allow_remote_key_fetch'] = array_key_exists( 'allow_remote_key_fetch', $input )
			? (bool) $input['allow_remote_key_fetch']
			: (bool) $defaults['allow_remote_key_fetch'];

		// Autonomous checkout is only stored when signatures are Strict.
		if ( self::MODE_AUTONOMOUS === $out['confirmation_mode'] && self::SIGNATURES_STRICT !== $out['signature_mode'] ) {
			$out['confirmation_mode'] = self::MODE_HUMAN_CONFIRMS;
		}

		if ( array_key_exists( 'session_ttl_minutes', $input ) ) {
			$raw = $input['session_ttl_minutes'];
			if ( is_numeric( $raw ) && '' !== (string) $raw && (int) $raw > 0 ) {
				$out['session_ttl_minutes'] = min( 1440, max( 5, (int) $raw ) );
			} else {
				$out['session_ttl_minutes'] = (int) $defaults['session_ttl_minutes'];
			}
		}

		$out['delete_data_on_uninstall'] = array_key_exists( 'delete_data_on_uninstall', $input )
			? (bool) $input['delete_data_on_uninstall']
			: (bool) $defaults['delete_data_on_uninstall'];

		$handlers = $has_handlers ? $input['handlers'] : array();
		if ( ! $has_handlers && is_array( $input['stripe_handler'] ?? null ) ) {
			$handlers[ self::STRIPE_HANDLER_KEY ] = $input['stripe_handler'];
		}
		$out['handlers']       = self::sanitize_handlers( $handlers );
		$out['stripe_handler'] = $out['handlers'][ self::STRIPE_HANDLER_KEY ];

		$out['agent_rules'] = self::sanitize_agent_rules( $input['agent_rules'] ?? array() );

		$out['acp_bearer_hash'] = is_string( $input['acp_bearer_hash'] ?? null )
			? sanitize_text_field( $input['acp_bearer_hash'] )
			: '';
		if ( '' !== $out['acp_bearer_hash'] && 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $out['acp_bearer_hash'] ) ) {
			$out['acp_bearer_hash'] = (string) $defaults['acp_bearer_hash'];
		}

		$identity = is_scalar( $input['acp_agent_identity'] ?? '' ) ? trim( (string) $input['acp_agent_identity'] ) : '';
		if ( '' === $identity ) {
			$out['acp_agent_identity'] = '';
		} else {
			$scheme                    = wp_parse_url( $identity, PHP_URL_SCHEME );
			$host                      = wp_parse_url( $identity, PHP_URL_HOST );
			$out['acp_agent_identity'] = ( in_array( $scheme, array( 'http', 'https' ), true ) && is_string( $host ) && '' !== $host )
				? esc_url_raw( $identity, array( 'http', 'https' ) )
				: '';
		}

		$out['ap2_enabled']  = array_key_exists( 'ap2_enabled', $input )
			? self::parse_bool( $input['ap2_enabled'] )
			: (bool) $defaults['ap2_enabled'];
		$out['ap2_required'] = array_key_exists( 'ap2_required', $input )
			? self::parse_bool( $input['ap2_required'] )
			: (bool) $defaults['ap2_required'];

		if ( array_key_exists( 'ap2_clock_skew_seconds', $input ) ) {
			$raw = $input['ap2_clock_skew_seconds'];
			if ( is_numeric( $raw ) && '' !== (string) $raw ) {
				$out['ap2_clock_skew_seconds'] = min( 300, max( 0, (int) $raw ) );
			} else {
				$out['ap2_clock_skew_seconds'] = (int) $defaults['ap2_clock_skew_seconds'];
			}
		}

		$kid               = is_scalar( $input['ap2_key_id'] ?? '' ) ? sanitize_text_field( (string) $input['ap2_key_id'] ) : '';
		$out['ap2_key_id'] = $kid;

		return $out;
	}

	/**
	 * SHA-256 hex digest of an ACP API key (never store plaintext).
	 *
	 * @param string $plaintext Merchant API key.
	 */
	public static function hash_acp_key( string $plaintext ): string {
		return hash( 'sha256', $plaintext );
	}

	/**
	 * Valid agent rules in order. Bad entries are dropped. A bad cap is stored as empty: on a limit
	 * rule Agent_Policy then forces a handoff, on other rules it means no cap.
	 *
	 * @param mixed         $raw      Raw rule list.
	 * @param string[]|null $rejected Receives the match text of rows dropped for an invalid match.
	 * @param string[]|null $zero_cap Receives the match text of rows whose cap was cleared because it was zero or negative.
	 * @return array<int, array{match:string,action:string,max_total:string}>
	 */
	public static function sanitize_agent_rules( $raw, ?array &$rejected = null, ?array &$zero_cap = null ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $rule ) {
			if ( ! is_array( $rule ) || ! is_string( $rule['match'] ?? null ) || ! is_string( $rule['action'] ?? null ) ) {
				continue;
			}
			$action = $rule['action'];
			if ( ! in_array( $action, self::AGENT_ACTIONS, true ) ) {
				continue;
			}
			$match = trim( $rule['match'] );
			if ( '*' !== $match ) {
				$scheme = wp_parse_url( $match, PHP_URL_SCHEME );
				$host   = wp_parse_url( $match, PHP_URL_HOST );
				if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || ! is_string( $host ) || '' === $host ) {
					self::note_rejected( $rejected, $match );
					continue;
				}
				$match = esc_url_raw( $match, array( 'http', 'https' ) );
				if ( '' === $match ) {
					self::note_rejected( $rejected, trim( $rule['match'] ) );
					continue;
				}
			}
			$cap = $rule['max_total'] ?? '';
			$cap = is_scalar( $cap ) ? trim( (string) $cap ) : '';
			if ( '' !== $cap && 1 === preg_match( '/^\d{1,12}(\.\d+)?$/', $cap ) && (float) $cap <= 0 ) {
				self::note_rejected( $zero_cap, $match );
				$cap = '';
			} elseif ( 1 !== preg_match( '/^\d{1,12}(\.\d+)?$/', $cap ) || (float) $cap <= 0 ) {
				$cap = '';
			}
			$out[] = array(
				'match'     => $match,
				'action'    => $action,
				'max_total' => $cap,
			);
		}//end foreach
		return $out;
	}

	/**
	 * Remember a rejected rule's match text. Blank rows are form placeholders, not mistakes.
	 *
	 * @param string[]|null $rejected Collector, or null when nobody listens.
	 * @param string        $text     Match text as entered.
	 */
	private static function note_rejected( ?array &$rejected, string $text ): void {
		if ( null !== $rejected && '' !== $text ) {
			$rejected[] = $text;
		}
	}

	/**
	 * Empty UCP handler declaration. Nothing is advertised until the merchant fills every field.
	 *
	 * @return array{name:string,id:string,version:string,spec:string,schema:string}
	 */
	public static function empty_handler(): array {
		return array_fill_keys( self::HANDLER_FIELDS, '' );
	}

	/**
	 * Handlers keyed by bridge handler key. Malformed keys and entries are dropped.
	 * The Stripe entry is always present.
	 *
	 * @param mixed $raw Raw handlers map.
	 * @return array<string,array{name:string,id:string,version:string,spec:string,schema:string}>
	 */
	public static function sanitize_handlers( $raw ): array {
		$out = array();
		if ( is_array( $raw ) ) {
			foreach ( $raw as $key => $fields ) {
				if ( ! is_string( $key ) || 1 !== preg_match( '/\A[a-z0-9][a-z0-9._-]{0,254}\z/D', $key ) || ! is_array( $fields ) ) {
					continue;
				}
				$out[ $key ] = self::sanitize_handler( $fields );
			}
		}
		if ( ! isset( $out[ self::STRIPE_HANDLER_KEY ] ) ) {
			$out[ self::STRIPE_HANDLER_KEY ] = self::empty_handler();
		}
		return $out;
	}

	/**
	 * Saved handler for one bridge key, after sanitizing.
	 *
	 * @param string $key Bridge handler key.
	 * @return array{name:string,id:string,version:string,spec:string,schema:string}
	 */
	public static function handler( string $key ): array {
		$stored = self::get( 'handlers' );
		return self::sanitize_handler( is_array( $stored ) && is_array( $stored[ $key ] ?? null ) ? $stored[ $key ] : array() );
	}

	/**
	 * Handler fields safe to store or to accept from a handler filter.
	 *
	 * A non-string id or version is dropped. Spec and schema must be https URLs.
	 * The name must be a reverse-DNS handler key.
	 *
	 * @param array<string,mixed> $raw Raw handler fields.
	 * @return array{name:string,id:string,version:string,spec:string,schema:string}
	 */
	public static function sanitize_handler( array $raw ): array {
		$out = self::empty_handler();

		$name = $raw['name'] ?? '';
		if ( is_string( $name ) && Payment_Bridge_Registry::is_valid_handler_key( $name ) ) {
			$out['name'] = $name;
		}

		foreach ( array( 'id', 'version' ) as $field ) {
			if ( ! is_string( $raw[ $field ] ?? null ) ) {
				continue;
			}
			$out[ $field ] = sanitize_text_field( $raw[ $field ] );
		}

		foreach ( array( 'spec', 'schema' ) as $field ) {
			$out[ $field ] = self::https_url( $raw[ $field ] ?? '' );
		}

		return $out;
	}

	/**
	 * Alias of empty_handler().
	 *
	 * @return array{name:string,id:string,version:string,spec:string,schema:string}
	 */
	public static function empty_stripe_handler(): array {
		return self::empty_handler();
	}

	/**
	 * Alias of sanitize_handler().
	 *
	 * @param array<string,mixed> $raw Raw handler fields.
	 * @return array{name:string,id:string,version:string,spec:string,schema:string}
	 */
	public static function sanitize_stripe_handler( array $raw ): array {
		return self::sanitize_handler( $raw );
	}

	/**
	 * Saved Stripe handler, after sanitizing.
	 *
	 * @return array{name:string,id:string,version:string,spec:string,schema:string}
	 */
	public static function stripe_handler(): array {
		return self::handler( self::STRIPE_HANDLER_KEY );
	}

	/**
	 * Privacy, terms, refund, and shipping links for checkout responses.
	 *
	 * Merchant settings win. Empty privacy falls back to the WordPress privacy
	 * page. Empty terms falls back to the WooCommerce terms page only when that
	 * page is set; an unset terms page is omitted (WooCommerce's empty fallback
	 * would otherwise be the store home URL).
	 *
	 * @return array<int, array{type: string, url: string}>
	 */
	public static function response_links(): array {
		$stored    = self::get( 'policy_links' );
		$stored    = is_array( $stored ) ? $stored : array();
		$terms     = function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'terms', '' ) : '';
		$fallbacks = array(
			'privacy_policy'   => (string) get_privacy_policy_url(),
			'terms_of_service' => $terms,
		);
		$links     = array();

		foreach ( self::POLICY_LINK_TYPES as $type ) {
			$url = (string) ( $stored[ $type ] ?? '' );
			if ( '' === $url && isset( $fallbacks[ $type ] ) ) {
				$url = $fallbacks[ $type ];
			}
			if ( '' === $url ) {
				continue;
			}
			$links[] = array(
				'type' => $type,
				'url'  => $url,
			);
		}

		return $links;
	}

	/**
	 * An https URL, or an empty string.
	 *
	 * @param mixed $value Raw URL.
	 */
	private static function https_url( $value ): string {
		if ( ! is_string( $value ) || '' === $value ) {
			return '';
		}
		$url = esc_url_raw( $value );
		if ( '' === $url ) {
			return '';
		}
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		return 'https' === $scheme ? $url : '';
	}

	/**
	 * Interpret checkbox-style booleans from forms and JSON.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function parse_bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			$lower = strtolower( trim( $value ) );
			if ( in_array( $lower, array( 'false', 'no', 'off', '0', '' ), true ) ) {
				return false;
			}
			if ( in_array( $lower, array( 'true', 'yes', 'on', '1' ), true ) ) {
				return true;
			}
		}
		return (bool) $value;
	}
}
