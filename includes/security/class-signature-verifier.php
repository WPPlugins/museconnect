<?php
/**
 * Verifies inbound RFC 9421 HTTP Message Signatures on UCP requests.
 *
 * Covers the v2026-08-25 required set: @method, @authority, @path, and, when
 * present, @query, content-digest, content-type, idempotency-key, ucp-agent,
 * and signature-agent. One valid candidate accepts the request. ES256 is
 * required; ES384 and Ed25519 are used when OpenSSL supports them.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Signature_Verifier::check() never rejects by itself. Callers enforce strict mode.
 */
final class Signature_Verifier {

	private const MAX_HEADER        = 16384;
	private const MAX_BODY          = 65536;
	private const MAX_SIGNATURES    = 8;
	private const MAX_COMPONENTS    = 20;
	private const FETCH_TIMEOUT     = 5;
	private const CACHE_TTL         = 600;
	private const CLOCK_SKEW        = 60;
	private const MAX_SIGNATURE_AGE = 300;
	private const MAX_FETCHES       = 2;
	private const DIRECTORY_PATH    = '/.well-known/http-message-signatures-directory';
	// Transient name predates profile/jwks_uri support; kept so uninstall.php keeps deleting it.
	private const KEY_FETCHED = 'museconnect_sig_directory_seen';

	/**
	 * Pass, fail, or empty when check() has not run in this request.
	 *
	 * @var string
	 */
	private static string $verdict = '';

	/**
	 * Key source (profile or Signature-Agent URL) of the signature that passed the last check().
	 *
	 * @var string
	 */
	private static string $signer = '';

	/**
	 * Remote key fetches already made for the request currently being checked.
	 *
	 * @var int
	 */
	private static int $fetches = 0;

	/**
	 * Verify the request. Codes are ok, signature_missing, or signature_invalid.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return array{ok:bool,code:string}
	 */
	public static function check( \WP_REST_Request $request ): array {
		self::$signer  = '';
		$result        = self::evaluate( $request );
		self::$verdict = $result['ok'] ? 'pass' : 'fail';
		return $result;
	}

	/**
	 * Outcome of the last check() in this request.
	 */
	public static function verdict(): string {
		return self::$verdict;
	}

	/**
	 * Verified signer URL of the last check(), or empty unless it passed.
	 */
	public static function signer(): string {
		return 'pass' === self::$verdict ? self::$signer : '';
	}

	/**
	 * Forget the verdict once the request that produced it is finished.
	 */
	public static function reset_verdict(): void {
		self::$verdict = '';
		self::$signer  = '';
	}

	/**
	 * True when an agent key document (signature directory, UCP-Agent profile or jwks_uri) has
	 * yielded a usable key in the last day. It means a key was fetched, not that a signature verified.
	 */
	public static function reports_fetched_agent_key(): bool {
		return 'yes' === get_transient( self::KEY_FETCHED );
	}

	/**
	 * Classify the request without throwing.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return array{ok:bool,code:string}
	 */
	private static function evaluate( \WP_REST_Request $request ): array {
		self::$fetches = 0;
		$missing       = array(
			'ok'   => false,
			'code' => 'signature_missing',
		);
		$invalid       = array(
			'ok'   => false,
			'code' => 'signature_invalid',
		);

		$input  = self::header( $request, 'signature-input' );
		$signed = self::header( $request, 'signature' );
		if ( '' === $input || '' === $signed ) {
			return $missing;
		}
		if ( ! Openssl::loaded() ) {
			return $invalid;
		}
		if ( strlen( $input ) > self::MAX_HEADER || strlen( $signed ) > self::MAX_HEADER ) {
			return $invalid;
		}

		$inputs     = self::dictionary( $input );
		$signatures = self::dictionary( $signed );
		if ( array() === $inputs || array() === $signatures ) {
			return $invalid;
		}

		$by_label = array();
		foreach ( $signatures as $member ) {
			$by_label[ $member['label'] ] = $member['raw'];
		}

		$seen = 0;
		foreach ( $inputs as $member ) {
			if ( $seen >= self::MAX_SIGNATURES ) {
				break;
			}
			++$seen;
			if ( ! isset( $by_label[ $member['label'] ] ) ) {
				continue;
			}
			if ( self::candidate_ok( $request, $member['label'], $member['raw'], $by_label[ $member['label'] ] ) ) {
				self::$signer = (string) self::key_source( $request, $member['label'] );
				return array(
					'ok'   => true,
					'code' => 'ok',
				);
			}
		}

		return $invalid;
	}

	/**
	 * One Signature-Input member. False skips it.
	 *
	 * @param \WP_REST_Request $request    Incoming request.
	 * @param string           $label      Signature label.
	 * @param string           $params_raw Raw signature parameters.
	 * @param string           $sig_raw    Raw signature value.
	 */
	private static function candidate_ok( \WP_REST_Request $request, string $label, string $params_raw, string $sig_raw ): bool {
		if ( str_contains( $params_raw, "\n" ) || str_contains( $params_raw, "\r" ) ) {
			return false;
		}
		if ( ! str_starts_with( $params_raw, '(' ) ) {
			return false;
		}

		$components = self::component_list( $params_raw );
		$params     = self::parameters_after_primary( $params_raw );
		if ( null === $components || count( $components ) > self::MAX_COMPONENTS ) {
			return false;
		}

		$keyid = $params['keyid'] ?? null;
		if ( ! is_string( $keyid ) || '' === $keyid ) {
			return false;
		}
		if ( isset( $params['expires'] ) && is_int( $params['expires'] ) && $params['expires'] + self::CLOCK_SKEW < time() ) {
			return false;
		}
		if ( ! isset( $params['created'] ) || ! is_int( $params['created'] ) ) {
			return false;
		}
		if ( $params['created'] > time() + self::CLOCK_SKEW || $params['created'] + self::MAX_SIGNATURE_AGE + self::CLOCK_SKEW < time() ) {
			return false;
		}

		$names = array();
		foreach ( $components as $component ) {
			$names[] = self::component_name( $component );
		}
		if ( ! self::coverage_ok( $request, $names ) ) {
			return false;
		}

		$body = (string) $request->get_body();
		if ( in_array( 'content-digest', $names, true ) && ! self::digest_ok( $request, $body ) ) {
			return false;
		}

		$signature = self::byte_sequence( $sig_raw );
		if ( null === $signature || strlen( $signature ) > 256 ) {
			return false;
		}

		$key = self::find_key( $request, $label, $keyid, isset( $params['tag'] ) ? (string) $params['tag'] : '' );
		if ( null === $key ) {
			return false;
		}

		$base = self::signature_base( $request, $components, $params_raw );
		if ( null === $base ) {
			return false;
		}

		return self::verify_signature( $base, $signature, $key );
	}

	/**
	 * Whether the covered names include every component this request requires.
	 *
	 * @param \WP_REST_Request  $request Incoming request.
	 * @param array<int,string> $names   Lowercased component names, parameters stripped.
	 */
	private static function coverage_ok( \WP_REST_Request $request, array $names ): bool {
		$required = array( '@method', '@authority', '@path' );
		$query    = self::query_string();
		if ( null === $query ) {
			return false;
		}
		if ( '' !== $query ) {
			$required[] = '@query';
		}
		if ( '' !== (string) $request->get_body() ) {
			$required[] = 'content-digest';
			$required[] = 'content-type';
		}
		if ( '' !== self::header( $request, 'idempotency-key' ) ) {
			$required[] = 'idempotency-key';
		}
		if ( '' !== self::header( $request, 'ucp-agent' ) ) {
			$required[] = 'ucp-agent';
		}
		if ( '' !== self::header( $request, 'signature-agent' ) ) {
			$required[] = 'signature-agent';
		}
		foreach ( $required as $component ) {
			if ( ! in_array( $component, $names, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * RFC 9421 signature base. The last line has no trailing newline.
	 *
	 * @param \WP_REST_Request  $request    Incoming request.
	 * @param array<int,string> $components Raw covered-component items.
	 * @param string            $params_raw Raw signature parameters.
	 */
	private static function signature_base( \WP_REST_Request $request, array $components, string $params_raw ): ?string {
		$lines = array();
		foreach ( $components as $component ) {
			$value = self::component_value( $request, $component );
			if ( null === $value || str_contains( $value, "\n" ) || str_contains( $value, "\r" ) ) {
				return null;
			}
			$lines[] = $component . ': ' . $value;
		}
		$lines[] = '"@signature-params": ' . $params_raw;
		return implode( "\n", $lines );
	}

	/**
	 * Lowercased covered-component name, without parameters.
	 *
	 * @param string $component Raw covered-component item.
	 */
	private static function component_name( string $component ): string {
		if ( 1 === preg_match( '/^"([^"]+)"/', $component, $match ) ) {
			return strtolower( $match[1] );
		}
		return strtolower( trim( $component, "\" \t" ) );
	}

	/**
	 * Value of one covered component, or null when it cannot be reconstructed.
	 *
	 * @param \WP_REST_Request $request   Incoming request.
	 * @param string           $component Raw covered-component item.
	 */
	private static function component_value( \WP_REST_Request $request, string $component ): ?string {
		$name = self::component_name( $component );

		if ( '@method' === $name ) {
			return strtoupper( $request->get_method() );
		}
		if ( '@authority' === $name ) {
			$host = self::header( $request, 'host' );
			return '' === $host ? null : $host;
		}
		if ( '@path' === $name ) {
			return self::request_path();
		}
		if ( '@query' === $name ) {
			// RFC 9421 §2.2.7: the value includes the leading "?", and is "?" alone when there is no query.
			$query = self::query_string();
			return null === $query ? null : '?' . $query;
		}

		$header = self::header( $request, $name );
		return '' === $header ? null : $header;
	}

	/**
	 * Whether the sha-256 member of Content-Digest matches the raw body.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @param string           $body    Raw body bytes.
	 */
	private static function digest_ok( \WP_REST_Request $request, string $body ): bool {
		$header = self::header( $request, 'content-digest' );
		$want   = hash( 'sha256', $body, true );
		foreach ( self::dictionary( $header ) as $member ) {
			if ( 'sha-256' !== strtolower( $member['label'] ) ) {
				continue;
			}
			$got = self::byte_sequence( $member['raw'] );
			return null !== $got && hash_equals( $want, $got );
		}
		return false;
	}

	/**
	 * Public key for this signature label and key id.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @param string           $label   Signature label.
	 * @param string           $keyid   JWK key id.
	 * @param string           $tag     Signature tag, or empty.
	 * @return array{pem:string,alg:int,raw_len:int,thumbprint:string}|null
	 */
	private static function find_key( \WP_REST_Request $request, string $label, string $keyid, string $tag ): ?array {
		$url = self::key_source( $request, $label );
		if ( null === $url ) {
			return null;
		}
		foreach ( self::keys_from( $url ) as $jwk ) {
			if ( ! is_array( $jwk ) || ( $jwk['kid'] ?? '' ) !== $keyid ) {
				continue;
			}
			$key = self::public_key( $jwk );
			if ( null === $key ) {
				continue;
			}
			if ( 'web-bot-auth' === $tag && ! hash_equals( $key['thumbprint'], $keyid ) ) {
				continue;
			}
			return $key;
		}
		return null;
	}

	/**
	 * Signature-Agent member for this label, otherwise the UCP-Agent profile.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @param string           $label   Signature label.
	 */
	private static function key_source( \WP_REST_Request $request, string $label ): ?string {
		foreach ( self::dictionary( self::header( $request, 'signature-agent' ) ) as $member ) {
			if ( $member['label'] !== $label ) {
				continue;
			}
			$url  = self::sf_string( $member['raw'] );
			$type = self::parameters_after_primary( $member['raw'] )['type'] ?? '';
			if ( ! is_string( $url ) || ! self::is_https( $url ) ) {
				return null;
			}
			if ( 'directory' === $type ) {
				$origin = wp_parse_url( $url, PHP_URL_SCHEME ) . '://' . wp_parse_url( $url, PHP_URL_HOST );
				$port   = wp_parse_url( $url, PHP_URL_PORT );
				if ( is_int( $port ) ) {
					$origin .= ':' . $port;
				}
				return $origin . self::DIRECTORY_PATH;
			}
			return $url;
		}

		foreach ( self::dictionary( self::header( $request, 'ucp-agent' ) ) as $member ) {
			if ( 'profile' !== $member['label'] ) {
				continue;
			}
			$url = self::sf_string( $member['raw'] );
			return is_string( $url ) && self::is_https( $url ) ? $url : null;
		}
		return null;
	}

	/**
	 * Usable public JWKs from an HTTPS profile, JWK set, or directory.
	 *
	 * @param string $url HTTPS profile, JWK set, or directory URL.
	 * @return array<int,array<string,mixed>>
	 */
	private static function keys_from( string $url ): array {
		$cached = get_transient( self::cache_key( $url ) );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( get_transient( self::miss_key( $url ) ) ) {
			return array();
		}

		$before   = self::$fetches;
		$document = self::fetch_json( $url );
		$fetched  = self::$fetches > $before;
		$keys     = self::keys_in( $document );
		if ( array() === $keys && is_array( $document ) && isset( $document['jwks_uri'] ) && is_string( $document['jwks_uri'] ) && self::is_https( $document['jwks_uri'] ) && $document['jwks_uri'] !== $url ) {
			$keys = self::keys_in( self::fetch_json( $document['jwks_uri'] ) );
		}

		$usable = array();
		foreach ( array_slice( $keys, 0, 20 ) as $jwk ) {
			if ( is_array( $jwk ) && self::key_is_verifiable( $jwk ) ) {
				unset( $jwk['d'] );
				$usable[] = $jwk;
			}
		}

		if ( array() !== $usable ) {
			set_transient( self::cache_key( $url ), $usable, self::CACHE_TTL );
			set_transient( self::KEY_FETCHED, 'yes', DAY_IN_SECONDS );
			return $usable;
		}

		if ( $fetched && Key_Fetch_Budget::allow_miss_write( $url, self::CACHE_TTL ) ) {
			set_transient( self::miss_key( $url ), '1', self::CACHE_TTL );
		}
		return array();
	}

	/**
	 * Key list inside a profile or JWK set.
	 *
	 * @param array<string,mixed>|null $document JSON object.
	 * @return array<int,mixed>
	 */
	private static function keys_in( ?array $document ): array {
		if ( ! is_array( $document ) ) {
			return array();
		}
		if ( isset( $document['keys'] ) && is_array( $document['keys'] ) ) {
			return array_values( $document['keys'] );
		}
		if ( isset( $document['jwks']['keys'] ) && is_array( $document['jwks']['keys'] ) ) {
			return array_values( $document['jwks']['keys'] );
		}
		if ( isset( $document['kty'] ) ) {
			return array( $document );
		}
		return array();
	}

	/**
	 * Whether this JWK can verify a signature.
	 *
	 * @param array<string,mixed> $jwk Public JWK.
	 */
	private static function key_is_verifiable( array $jwk ): bool {
		if ( isset( $jwk['use'] ) && 'sig' !== $jwk['use'] ) {
			return false;
		}
		if ( isset( $jwk['key_ops'] ) && is_array( $jwk['key_ops'] ) && ! in_array( 'verify', $jwk['key_ops'], true ) ) {
			return false;
		}
		return null !== self::public_key( $jwk );
	}

	/**
	 * PEM and algorithm for a supported public JWK.
	 *
	 * @param array<string,mixed> $jwk Public JWK.
	 * @return array{pem:string,alg:int,raw_len:int,thumbprint:string}|null
	 */
	private static function public_key( array $jwk ): ?array {
		if ( ! Openssl::loaded() ) {
			return null;
		}

		$kty = $jwk['kty'] ?? '';
		$crv = $jwk['crv'] ?? '';
		$alg = isset( $jwk['alg'] ) && is_string( $jwk['alg'] ) ? $jwk['alg'] : '';

		if ( 'EC' === $kty && 'P-256' === $crv && ( '' === $alg || 'ES256' === $alg ) ) {
			$point  = self::ec_point( $jwk, 32 );
			$algo   = OPENSSL_ALGO_SHA256;
			$len    = 64;
			$prefix = hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' );
		} elseif ( 'EC' === $kty && 'P-384' === $crv && ( '' === $alg || 'ES384' === $alg ) && defined( 'OPENSSL_ALGO_SHA384' ) ) {
			$point  = self::ec_point( $jwk, 48 );
			$algo   = OPENSSL_ALGO_SHA384;
			$len    = 96;
			$prefix = hex2bin( '3076301006072a8648ce3d020106052b81040022036200' );
		} elseif ( 'OKP' === $kty && 'Ed25519' === $crv && ( '' === $alg || 'EdDSA' === $alg ) && defined( 'OPENSSL_ALGO_ED25519' ) ) {
			$x = isset( $jwk['x'] ) && is_string( $jwk['x'] ) ? self::b64url( $jwk['x'] ) : null;
			if ( null === $x || 32 !== strlen( $x ) ) {
				return null;
			}
			$prefix = hex2bin( '302a300506032b6570032100' );
			$point  = $x;
			$algo   = OPENSSL_ALGO_ED25519;
			$len    = 64;
		} else {
			return null;
		}//end if

		if ( ! is_string( $point ) || ! is_string( $prefix ) ) {
			return null;
		}

		$spki = $prefix . $point;
		$pem  = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $spki ), 64, "\n" ) . "-----END PUBLIC KEY-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$live = openssl_pkey_get_public( $pem );
		if ( false === $live ) {
			return null;
		}

		return array(
			'pem'        => $pem,
			'alg'        => $algo,
			'raw_len'    => $len,
			'thumbprint' => self::thumbprint( $jwk ),
		);
	}

	/**
	 * Uncompressed EC point, or null.
	 *
	 * @param array<string,mixed> $jwk  Public JWK.
	 * @param int                 $size Coordinate length in bytes.
	 */
	private static function ec_point( array $jwk, int $size ): ?string {
		$x = isset( $jwk['x'] ) && is_string( $jwk['x'] ) ? self::b64url( $jwk['x'] ) : null;
		$y = isset( $jwk['y'] ) && is_string( $jwk['y'] ) ? self::b64url( $jwk['y'] ) : null;
		if ( null === $x || null === $y || strlen( $x ) !== $size || strlen( $y ) !== $size ) {
			return null;
		}
		return "\x04" . $x . $y;
	}

	/**
	 * RFC 7638 thumbprint (base64url, no padding).
	 *
	 * @param array<string,mixed> $jwk Public JWK.
	 */
	private static function thumbprint( array $jwk ): string {
		$kty = $jwk['kty'] ?? '';
		if ( 'EC' === $kty ) {
			$canonical = array(
				'crv' => (string) ( $jwk['crv'] ?? '' ),
				'kty' => 'EC',
				'x'   => (string) ( $jwk['x'] ?? '' ),
				'y'   => (string) ( $jwk['y'] ?? '' ),
			);
		} else {
			$canonical = array(
				'crv' => (string) ( $jwk['crv'] ?? '' ),
				'kty' => 'OKP',
				'x'   => (string) ( $jwk['x'] ?? '' ),
			);
		}
		$json = wp_json_encode( $canonical );
		if ( ! is_string( $json ) ) {
			return '';
		}
		return rtrim( strtr( base64_encode( hash( 'sha256', $json, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Verify one signature over the signature base.
	 *
	 * @param string                                                  $base      Signature base.
	 * @param string                                                  $signature Raw signature bytes.
	 * @param array{pem:string,alg:int,raw_len:int,thumbprint:string} $key       Public key.
	 */
	private static function verify_signature( string $base, string $signature, array $key ): bool {
		if ( strlen( $signature ) !== $key['raw_len'] ) {
			return false;
		}
		$eddsa = defined( 'OPENSSL_ALGO_ED25519' ) && OPENSSL_ALGO_ED25519 === $key['alg'];
		$wire  = $eddsa ? $signature : self::raw_ecdsa_to_der( $signature );
		if ( null === $wire ) {
			return false;
		}
		$ok            = openssl_verify( $base, $wire, $key['pem'], $key['alg'] );
		$openssl_error = openssl_error_string();
		while ( false !== $openssl_error ) {
			$openssl_error = openssl_error_string();
		}
		return 1 === $ok;
	}

	/**
	 * Fixed-width r||s to DER. Null when the encoding is not a pair of integers.
	 *
	 * @param string $raw Raw signature bytes.
	 */
	private static function raw_ecdsa_to_der( string $raw ): ?string {
		$half = intdiv( strlen( $raw ), 2 );
		if ( 0 === $half || strlen( $raw ) !== $half * 2 ) {
			return null;
		}
		$r    = self::der_integer( substr( $raw, 0, $half ) );
		$s    = self::der_integer( substr( $raw, $half ) );
		$body = $r . $s;
		return "\x30" . self::der_length( strlen( $body ) ) . $body;
	}

	/**
	 * Unsigned integer to a DER INTEGER.
	 *
	 * @param string $bytes Unsigned integer bytes.
	 */
	private static function der_integer( string $bytes ): string {
		$bytes = ltrim( $bytes, "\x00" );
		if ( '' === $bytes ) {
			$bytes = "\x00";
		}
		if ( ord( $bytes[0] ) > 0x7f ) {
			$bytes = "\x00" . $bytes;
		}
		return "\x02" . self::der_length( strlen( $bytes ) ) . $bytes;
	}

	/**
	 * Short or long DER length.
	 *
	 * @param int $length Byte length.
	 */
	private static function der_length( int $length ): string {
		if ( $length < 128 ) {
			return chr( $length );
		}
		return "\x81" . chr( $length );
	}

	/**
	 * HTTPS JSON object, or null.
	 *
	 * @param string $url HTTPS URL.
	 * @return array<string,mixed>|null
	 */
	private static function fetch_json( string $url ): ?array {
		if ( ! self::is_https( $url ) ) {
			return null;
		}
		if ( ! \MuseConnect\Settings::get( 'allow_remote_key_fetch' ) ) {
			return null;
		}
		if ( get_transient( self::miss_key( $url ) ) ) {
			return null;
		}
		if ( self::$fetches >= self::MAX_FETCHES ) {
			return null;
		}
		if ( ! Key_Fetch_Budget::allow_fetch( $url ) ) {
			return null;
		}
		++self::$fetches;
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::FETCH_TIMEOUT,
				'redirection'         => 2,
				'limit_response_size' => self::MAX_BODY,
				'user-agent'          => 'WordPress/' . get_bloginfo( 'version' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			if ( Key_Fetch_Budget::allow_miss_write( $url, self::CACHE_TTL ) ) {
				set_transient( self::miss_key( $url ), '1', self::CACHE_TTL );
			}
			return null;
		}
		$body = wp_remote_retrieve_body( $response );
		if ( strlen( $body ) >= self::MAX_BODY ) {
			return null;
		}
		$decoded = json_decode( $body, true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Trimmed header value, or an empty string when absent.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @param string           $name    Header name.
	 */
	private static function header( \WP_REST_Request $request, string $name ): string {
		$value = $request->get_header( $name );
		if ( ! is_string( $value ) ) {
			return '';
		}
		return trim( $value );
	}

	/**
	 * Request path exactly as received, without the query, or null when it is absent or not
	 * visible ASCII (verification then fails safe).
	 */
	private static function request_path(): ?string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? self::printable_ascii( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by printable_ascii(); signed bytes must not be rewritten.
		if ( null === $uri || '' === $uri ) {
			return null;
		}
		$path = strtok( $uri, '?' );
		if ( ! is_string( $path ) || ! str_starts_with( $path, '/' ) ) {
			return null;
		}
		return $path;
	}

	/**
	 * Raw query string without the leading question mark ('' when there is none), or null when
	 * it is not visible ASCII (verification then fails safe).
	 */
	private static function query_string(): ?string {
		if ( ! isset( $_SERVER['QUERY_STRING'] ) ) {
			return '';
		}
		return self::printable_ascii( wp_unslash( $_SERVER['QUERY_STRING'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by printable_ascii(); signed bytes must not be rewritten.
	}

	/**
	 * The value unchanged when it is a string of visible ASCII (0x21-0x7E), else null.
	 * A request target carries no spaces, control bytes or raw non-ASCII; clients percent-encode them.
	 *
	 * @param mixed $raw Server value.
	 */
	private static function printable_ascii( $raw ): ?string {
		if ( ! is_string( $raw ) ) {
			return null;
		}
		return 1 === preg_match( '/^[!-~]*$/D', $raw ) ? $raw : null;
	}

	/**
	 * Top-level structured-field dictionary members.
	 *
	 * @param string $field Header field value.
	 * @return array<int,array{label:string,raw:string}>
	 */
	private static function dictionary( string $field ): array {
		$members = array();
		$len     = strlen( $field );
		$i       = 0;
		while ( $i < $len ) {
			$i = self::skip_ows( $field, $i );
			if ( $i >= $len ) {
				break;
			}
			if ( 1 !== preg_match( '/\G([A-Za-z*][A-Za-z0-9_.*-]*)=/', $field, $match, 0, $i ) ) {
				return array();
			}
			$label = strtolower( $match[1] );
			$i    += strlen( $match[0] );
			$end   = self::skip_item( $field, $i );
			if ( null === $end ) {
				return array();
			}
			$members[] = array(
				'label' => $label,
				'raw'   => substr( $field, $i, $end - $i ),
			);
			$i         = self::skip_ows( $field, $end );
			if ( $i < $len && ',' === $field[ $i ] ) {
				++$i;
				continue;
			}
			if ( $i < $len ) {
				return array();
			}
		}//end while
		return $members;
	}

	/**
	 * Covered components inside a signature-params inner list.
	 *
	 * @param string $raw Raw signature parameters.
	 * @return array<int,string>|null
	 */
	private static function component_list( string $raw ): ?array {
		$end = self::matching_paren( $raw, 0 );
		if ( null === $end ) {
			return null;
		}
		$inside = substr( $raw, 1, $end - 1 );
		$items  = array();
		$len    = strlen( $inside );
		$i      = 0;
		while ( $i < $len ) {
			$i = self::skip_ows( $inside, $i );
			if ( $i >= $len ) {
				break;
			}
			$item_end = self::skip_item( $inside, $i );
			if ( null === $item_end ) {
				return null;
			}
			$items[] = substr( $inside, $i, $item_end - $i );
			$i       = $item_end;
		}
		return $items;
	}

	/**
	 * Parameters that follow the primary value.
	 *
	 * @param string $raw Member value.
	 * @return array<string,string|int|bool>
	 */
	private static function parameters_after_primary( string $raw ): array {
		if ( str_starts_with( $raw, '(' ) ) {
			$end = self::matching_paren( $raw, 0 );
			$raw = null === $end ? '' : substr( $raw, $end + 1 );
		} elseif ( str_starts_with( $raw, '"' ) ) {
			$end = self::end_of_string( $raw, 0 );
			$raw = null === $end ? '' : substr( $raw, $end + 1 );
		} elseif ( str_starts_with( $raw, ':' ) ) {
			$end = strpos( $raw, ':', 1 );
			$raw = false === $end ? '' : substr( $raw, $end + 1 );
		}
		return self::parameters( $raw );
	}

	/**
	 * Structured-field parameters.
	 *
	 * @param string $raw Parameter string, including leading semicolons.
	 * @return array<string,string|int|bool>
	 */
	private static function parameters( string $raw ): array {
		$out = array();
		$len = strlen( $raw );
		$i   = 0;
		while ( $i < $len ) {
			$i = self::skip_ows( $raw, $i );
			if ( $i >= $len || ';' !== $raw[ $i ] ) {
				break;
			}
			++$i;
			$i = self::skip_ows( $raw, $i );
			if ( 1 !== preg_match( '/\G([A-Za-z*][A-Za-z0-9_.*-]*)/', $raw, $match, 0, $i ) ) {
				break;
			}
			$name = strtolower( $match[1] );
			$i   += strlen( $match[0] );
			$i    = self::skip_ows( $raw, $i );
			if ( $i < $len && '=' === $raw[ $i ] ) {
				++$i;
				$i = self::skip_ows( $raw, $i );
				if ( $i < $len && '"' === $raw[ $i ] ) {
					$end = self::end_of_string( $raw, $i );
					if ( null === $end ) {
						break;
					}
					$out[ $name ] = self::unescape_sf_string( substr( $raw, $i + 1, $end - $i - 1 ) );
					$i            = $end + 1;
				} elseif ( 1 === preg_match( '/\G(-?\d+)/', $raw, $number, 0, $i ) ) {
					$out[ $name ] = (int) $number[1];
					$i           += strlen( $number[0] );
				} elseif ( 1 === preg_match( '/\G([A-Za-z*][A-Za-z0-9_.*-]*)/', $raw, $token, 0, $i ) ) {
					$out[ $name ] = $token[1];
					$i           += strlen( $token[0] );
				} else {
					break;
				}
			} else {
				$out[ $name ] = true;
			}//end if
		}//end while
		return $out;
	}

	/**
	 * First structured-field string in a member value.
	 *
	 * @param string $raw Member value.
	 */
	private static function sf_string( string $raw ): ?string {
		$start = strpos( $raw, '"' );
		if ( false === $start ) {
			return null;
		}
		$end = self::end_of_string( $raw, $start );
		if ( null === $end ) {
			return null;
		}
		return self::unescape_sf_string( substr( $raw, $start + 1, $end - $start - 1 ) );
	}

	/**
	 * Byte sequence contents, or null.
	 *
	 * @param string $raw Member value.
	 */
	private static function byte_sequence( string $raw ): ?string {
		if ( 1 !== preg_match( '/^:([A-Za-z0-9+\/=]*):/', $raw, $match ) ) {
			return null;
		}
		$decoded = base64_decode( $match[1], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		return false === $decoded ? null : $decoded;
	}

	/**
	 * Index just after a structured-field item and its parameters.
	 *
	 * @param string $field Header or inner-list text.
	 * @param int    $i     Start index.
	 */
	private static function skip_item( string $field, int $i ): ?int {
		$len = strlen( $field );
		if ( $i >= $len ) {
			return null;
		}
		$char = $field[ $i ];
		if ( '(' === $char ) {
			$i = self::matching_paren( $field, $i );
		} elseif ( '"' === $char ) {
			$i = self::end_of_string( $field, $i );
		} elseif ( ':' === $char ) {
			$next = strpos( $field, ':', $i + 1 );
			$i    = false === $next ? null : $next;
		} elseif ( 1 === preg_match( '/\G[A-Za-z*][A-Za-z0-9_.*-]*/', $field, $match, 0, $i ) ) {
			$i = $i + strlen( $match[0] ) - 1;
		} else {
			return null;
		}
		if ( null === $i ) {
			return null;
		}
		++$i;
		while ( $i < $len && ';' === $field[ $i ] ) {
			$next = self::end_of_parameter( $field, $i );
			if ( null === $next ) {
				return null;
			}
			$i = $next;
		}
		return $i;
	}

	/**
	 * Index just after one ;parameter.
	 *
	 * @param string $field Header or inner-list text.
	 * @param int    $i     Index of the semicolon.
	 */
	private static function end_of_parameter( string $field, int $i ): ?int {
		$len = strlen( $field );
		++$i;
		$i = self::skip_ows( $field, $i );
		if ( 1 !== preg_match( '/\G[A-Za-z*][A-Za-z0-9_.*-]*/', $field, $match, 0, $i ) ) {
			return null;
		}
		$i += strlen( $match[0] );
		$i  = self::skip_ows( $field, $i );
		if ( $i >= $len || '=' !== $field[ $i ] ) {
			return $i;
		}
		++$i;
		$i = self::skip_ows( $field, $i );
		if ( $i >= $len ) {
			return null;
		}
		if ( '"' === $field[ $i ] ) {
			$end = self::end_of_string( $field, $i );
			return null === $end ? null : $end + 1;
		}
		if ( ':' === $field[ $i ] ) {
			$end = strpos( $field, ':', $i + 1 );
			return false === $end ? null : $end + 1;
		}
		if ( 1 === preg_match( '/\G-?\d+(?:\.\d+)?|[A-Za-z*][A-Za-z0-9_.*-]*/', $field, $match, 0, $i ) ) {
			return $i + strlen( $match[0] );
		}
		return null;
	}

	/**
	 * Index of the closing parenthesis.
	 *
	 * @param string $field Header or inner-list text.
	 * @param int    $open  Index of the opening parenthesis.
	 */
	private static function matching_paren( string $field, int $open ): ?int {
		$depth  = 0;
		$len    = strlen( $field );
		$string = false;
		for ( $i = $open; $i < $len; $i++ ) {
			$char = $field[ $i ];
			if ( $string ) {
				if ( '\\' === $char ) {
					++$i;
					continue;
				}
				if ( '"' === $char ) {
					$string = false;
				}
				continue;
			}
			if ( '"' === $char ) {
				$string = true;
				continue;
			}
			if ( '(' === $char ) {
				++$depth;
			} elseif ( ')' === $char ) {
				--$depth;
				if ( 0 === $depth ) {
					return $i;
				}
			}
		}//end for
		return null;
	}

	/**
	 * Index of the closing quote.
	 *
	 * @param string $field Header or inner-list text.
	 * @param int    $open  Index of the opening quote.
	 */
	private static function end_of_string( string $field, int $open ): ?int {
		$len = strlen( $field );
		for ( $i = $open + 1; $i < $len; $i++ ) {
			if ( '\\' === $field[ $i ] ) {
				++$i;
				continue;
			}
			if ( '"' === $field[ $i ] ) {
				return $i;
			}
		}
		return null;
	}

	/**
	 * RFC 8941 string unescape.
	 *
	 * @param string $value String contents without the surrounding quotes.
	 */
	private static function unescape_sf_string( string $value ): string {
		return stripcslashes( $value );
	}

	/**
	 * Index after optional whitespace.
	 *
	 * @param string $field Header or inner-list text.
	 * @param int    $i     Start index.
	 */
	private static function skip_ows( string $field, int $i ): int {
		$len = strlen( $field );
		while ( $i < $len && ( ' ' === $field[ $i ] || "\t" === $field[ $i ] ) ) {
			++$i;
		}
		return $i;
	}

	/**
	 * Whether the URL is HTTPS and accepted by wp_safe_remote_get.
	 *
	 * @param string $url URL to check.
	 */
	private static function is_https( string $url ): bool {
		if ( ! wp_http_validate_url( $url ) ) {
			return false;
		}
		return 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
	}

	/**
	 * Decode base64url, or null when the input is not valid base64.
	 *
	 * @param string $data Base64url text.
	 */
	private static function b64url( string $data ): ?string {
		$decoded = base64_decode( strtr( $data, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $data ) % 4 ) % 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		return false === $decoded ? null : $decoded;
	}

	/**
	 * Transient name for one key-set URL.
	 *
	 * @param string $url Key-set URL.
	 */
	private static function cache_key( string $url ): string {
		return 'museconnect_jk_' . substr( hash( 'sha256', $url ), 0, 32 );
	}

	/**
	 * Transient key for a URL that failed to yield a usable key.
	 *
	 * @param string $url HTTPS URL.
	 */
	private static function miss_key( string $url ): string {
		return 'museconnect_jm_' . substr( hash( 'sha256', $url ), 0, 32 );
	}
}
