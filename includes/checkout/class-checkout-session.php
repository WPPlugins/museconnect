<?php
/**
 * Checkout session entity stored in museconnect_checkout_sessions.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * In-memory session. Persistence lives in Session_Repository.
 */
final class Checkout_Session {

	/**
	 * Opaque chk_ id.
	 *
	 * @var string
	 */
	public string $id = '';

	/**
	 * UCP status.
	 *
	 * @var string
	 */
	public string $status = Status_Lifecycle::INCOMPLETE;

	/**
	 * ISO currency.
	 *
	 * @var string
	 */
	public string $currency = '';

	/**
	 * Echoed line items.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $line_items = array();

	/**
	 * Buyer object, or null when omitted.
	 *
	 * @var array<string, mixed>|null
	 */
	public ?array $buyer = null;

	/**
	 * Fulfillment object, or null when omitted.
	 *
	 * @var array<string, mixed>|null
	 */
	public ?array $fulfillment = null;

	/**
	 * Payment blob, stored unused in Phase 3.
	 *
	 * @var array<string, mixed>|null
	 */
	public ?array $payment = null;

	/**
	 * UCP totals.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $totals = array();

	/**
	 * Session messages.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $messages = array();

	/**
	 * MySQL datetime (GMT).
	 *
	 * @var string
	 */
	public string $expires_at = '';

	/**
	 * UCP-Agent header, if any.
	 *
	 * @var string
	 */
	public string $agent = '';

	/**
	 * Inbound signature verdict for this request: pass, fail, or empty.
	 *
	 * @var string
	 */
	public string $signature = '';

	/**
	 * Verified signer URL stored with a passing signature, or empty.
	 *
	 * @var string
	 */
	public string $signer = '';

	/**
	 * WooCommerce order id once Complete Checkout succeeds. Not part of the JSON snapshot.
	 *
	 * @var int|null
	 */
	public ?int $order_id = null;

	/**
	 * Optimistic-lock counter; every write to the row increments it.
	 *
	 * @var int
	 */
	public int $version = 0;

	/**
	 * MySQL datetime (GMT) of the last write.
	 *
	 * @var string
	 */
	public string $updated_at = '';

	/**
	 * Whether AP2 mandates were negotiated for this session (security-locked).
	 *
	 * @var bool
	 */
	public bool $ap2_locked = false;

	/**
	 * Protocol that created this session: ucp or acp. Defaults to ucp for legacy rows.
	 *
	 * @var string
	 */
	public string $protocol = 'ucp';

	/**
	 * Adopt every field of another instance of the same session.
	 *
	 * @param Checkout_Session $other Source.
	 */
	public function copy_from( Checkout_Session $other ): void {
		foreach ( get_object_vars( $other ) as $name => $value ) {
			$this->$name = $value;
		}
	}

	/**
	 * Hydrate from a table row.
	 *
	 * @param array<string, mixed> $row Database row.
	 */
	public static function from_row( array $row ): self {
		$session             = new self();
		$session->id         = (string) ( $row['id'] ?? '' );
		$session->status     = (string) ( $row['status'] ?? Status_Lifecycle::INCOMPLETE );
		$session->currency   = (string) ( $row['currency'] ?? '' );
		$session->expires_at = (string) ( $row['expires_at'] ?? '' );
		$session->agent      = (string) ( $row['agent'] ?? '' );
		$session->signature  = '';
		$session->signer     = '';
		$session->updated_at = (string) ( $row['updated_at'] ?? '' );
		$order_id            = $row['order_id'] ?? null;
		$session->version    = max( 0, (int) ( $row['version'] ?? 0 ) );
		$session->order_id   = ( is_numeric( $order_id ) && (int) $order_id > 0 ) ? (int) $order_id : null;

		$data = json_decode( (string) ( $row['data'] ?? '' ), true );
		if ( ! is_array( $data ) ) {
			return $session;
		}

		$session->line_items  = is_array( $data['line_items'] ?? null ) ? $data['line_items'] : array();
		$session->buyer       = is_array( $data['buyer'] ?? null ) ? $data['buyer'] : null;
		$session->fulfillment = is_array( $data['fulfillment'] ?? null ) ? $data['fulfillment'] : null;
		$session->payment     = is_array( $data['payment'] ?? null ) ? $data['payment'] : null;
		$session->totals      = is_array( $data['totals'] ?? null ) ? $data['totals'] : array();
		$session->messages    = is_array( $data['messages'] ?? null ) ? $data['messages'] : array();
		$signature            = $data['signature'] ?? '';
		$session->signature   = ( 'pass' === $signature || 'fail' === $signature ) ? $signature : '';
		$signer               = $data['signer'] ?? '';
		$session->signer      = ( 'pass' === $session->signature && is_string( $signer ) ) ? $signer : '';
		$session->ap2_locked  = ! empty( $data['ap2_locked'] );
		$protocol             = $data['protocol'] ?? 'ucp';
		$session->protocol    = ( 'acp' === $protocol ) ? 'acp' : 'ucp';

		return $session;
	}

	/**
	 * JSON stored in the data column.
	 *
	 * @return array<string, mixed>
	 */
	public function to_data(): array {
		$data = array(
			'line_items'  => $this->line_items,
			'buyer'       => $this->buyer,
			'fulfillment' => $this->fulfillment,
			'payment'     => $this->payment,
			'totals'      => $this->totals,
			'messages'    => $this->messages,
			'protocol'    => ( 'acp' === $this->protocol ) ? 'acp' : 'ucp',
		);
		if ( $this->ap2_locked ) {
			$data['ap2_locked'] = true;
		}
		return $data;
	}

	/**
	 * True when expires_at is in the past.
	 */
	public function is_expired(): bool {
		if ( '' === $this->expires_at ) {
			return false;
		}
		$expires = strtotime( $this->expires_at . ' UTC' );
		return false !== $expires && $expires < time();
	}
}
