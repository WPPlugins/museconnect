<?php
/**
 * Per-agent controls: block, force a human handoff, or cap the order total.
 *
 * The one place the merchant's agent_rules are evaluated, so Get Checkout and
 * Complete Checkout always reach the same decision for the same agent.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Security;

use MuseConnect\Checkout\Checkout_Session;
use MuseConnect\Money;
use MuseConnect\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Matches the agent against agent_rules (first match wins).
 */
final class Agent_Policy {

	/**
	 * Decision for a session or a raw UCP-Agent header.
	 *
	 * An allow rule needs a verified signature; block, handoff and limit may act on a claimed identity.
	 *
	 * @param Checkout_Session|string $agent   Session, UCP-Agent header, or bare profile URL.
	 * @param string|null             $verdict pass, fail or empty. Null uses the session's stored verdict.
	 * @return array{blocked:bool,force_handoff:bool,max_total:int|null}
	 */
	public static function for_session( $agent, ?string $verdict = null ): array {
		$signer = null;
		$strict = false;
		if ( $agent instanceof Checkout_Session ) {
			$strict = true;
			if ( null === $verdict ) {
				$verdict = $agent->signature;
				$signer  = $agent->signer;
			}
			$agent = $agent->agent;
		}
		$verdict = $verdict ?? '';
		$agent   = is_string( $agent ) ? $agent : '';
		if ( null === $signer ) {
			$signer = 'pass' === $verdict ? Signature_Verifier::signer() : '';
		}

		$decision = self::defaults();
		$rules    = Settings::get( 'agent_rules' );
		if ( ! is_array( $rules ) || array() === $rules ) {
			return $decision;
		}

		$claimed       = self::profile_from( $agent );
		$signer_origin = 'pass' === $verdict ? self::origin( $signer ) : '';
		$verified      = 'pass' === $verdict && ( '' !== $signer_origin || ( ! $strict && '' === $signer ) );
		$claim_proven  = $verified && '' !== $claimed && ( '' === $signer_origin || self::origin( $claimed ) === $signer_origin );

		foreach ( $rules as $rule ) {
			$match     = (string) ( $rule['match'] ?? '' );
			$wildcard  = '*' === $match;
			$action    = (string) ( $rule['action'] ?? '' );
			$by_url    = ! $wildcard && '' !== $claimed && self::normalize_url( $match ) === $claimed;
			$by_signer = ! $wildcard && '' !== $signer_origin && self::origin( $match ) === $signer_origin;

			if ( 'allow' === $action ) {
				$hit = $wildcard ? $verified : ( ( $by_url && $claim_proven ) || $by_signer );
				if ( $hit ) {
					return $decision;
				}
				continue;
			}

			if ( ! $wildcard && ! $by_url && ! $by_signer ) {
				continue;
			}

			if ( 'block' === $action ) {
				$decision['blocked'] = true;
				return $decision;
			}
			if ( 'handoff' === $action ) {
				$decision['force_handoff'] = true;
			}
			$cap = $rule['max_total'] ?? '';
			if ( is_string( $cap ) && '' !== $cap ) {
				$minor = self::cap_to_minor( $cap );
				if ( null === $minor ) {
					$decision['force_handoff'] = true;
				} else {
					$decision['max_total'] = $minor;
				}
			} elseif ( 'limit' === $action ) {
				$decision['force_handoff'] = true;
			}
			return $decision;
		}//end foreach

		return $decision;
	}

	/**
	 * Minor units of a merchant-entered cap, or null when it is unusable.
	 *
	 * @param string $cap Cap in major units.
	 */
	private static function cap_to_minor( string $cap ): ?int {
		$cap = trim( $cap );
		if ( 1 !== preg_match( '/^\d{1,12}(\.\d+)?$/', $cap ) || (float) $cap <= 0 ) {
			return null;
		}
		try {
			$minor = Money::to_minor( $cap, get_woocommerce_currency() );
		} catch ( \Throwable ) {
			return null;
		}
		return $minor > 0 ? $minor : null;
	}

	/**
	 * Scheme, host and port of a URL, lowercased. Empty for anything that is not http(s).
	 *
	 * @param string $url Raw URL.
	 */
	private static function origin( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return '';
		}
		return $scheme . '://' . strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}

	/**
	 * Strictest combination of two decisions.
	 *
	 * @param array{blocked:bool,force_handoff:bool,max_total:int|null} $a First decision.
	 * @param array{blocked:bool,force_handoff:bool,max_total:int|null} $b Second decision.
	 * @return array{blocked:bool,force_handoff:bool,max_total:int|null}
	 */
	public static function strictest( array $a, array $b ): array {
		$caps = array_filter( array( $a['max_total'], $b['max_total'] ), 'is_int' );
		return array(
			'blocked'       => $a['blocked'] || $b['blocked'],
			'force_handoff' => $a['force_handoff'] || $b['force_handoff'],
			'max_total'     => array() === $caps ? null : min( $caps ),
		);
	}

	/**
	 * Decision when no rule applies.
	 *
	 * @return array{blocked:bool,force_handoff:bool,max_total:int|null}
	 */
	public static function defaults(): array {
		return array(
			'blocked'       => false,
			'force_handoff' => false,
			'max_total'     => null,
		);
	}

	/**
	 * Normalized profile URL from a UCP-Agent header, or a bare URL. Empty when there is none.
	 *
	 * @param string $agent Header value.
	 */
	private static function profile_from( string $agent ): string {
		$agent = trim( $agent );
		if ( 1 === preg_match( '/(?:^|[;,\s])profile\s*=\s*"([^"]*)"/i', $agent, $m ) ) {
			return self::normalize_url( $m[1] );
		}
		if ( 1 === preg_match( '#^https?://[^\s"]+$#i', $agent ) ) {
			return self::normalize_url( $agent );
		}
		return '';
	}

	/**
	 * Lowercased scheme and host, explicit path, no fragment. Empty for anything that is not http(s).
	 *
	 * @param string $url Raw URL.
	 */
	public static function normalize_url( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return '';
		}
		$out = $scheme . '://' . strtolower( $parts['host'] );
		if ( isset( $parts['port'] ) ) {
			$out .= ':' . $parts['port'];
		}
		$out .= $parts['path'] ?? '/';
		if ( isset( $parts['query'] ) ) {
			$out .= '?' . $parts['query'];
		}
		return $out;
	}
}
