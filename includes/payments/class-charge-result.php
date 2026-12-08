<?php
/**
 * Immutable outcome of a payment bridge charge attempt.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * Carries only the outcome, an optional transaction id, and a safe code/message.
 * Never holds card data or credentials.
 */
final class Charge_Result {

	public const PAID            = 'paid';
	public const REQUIRES_ACTION = 'requires_action';
	public const DECLINED        = 'declined';
	public const ERROR           = 'error';
	public const UNKNOWN         = 'unknown';

	/**
	 * Outcome constant.
	 *
	 * @var string
	 */
	private string $outcome;

	/**
	 * Gateway transaction id.
	 *
	 * @var string
	 */
	private string $transaction_id;

	/**
	 * Machine-readable code.
	 *
	 * @var string
	 */
	private string $code;

	/**
	 * Safe, human-readable message.
	 *
	 * @var string
	 */
	private string $message;

	/**
	 * Use the static constructors.
	 *
	 * @param string $outcome        Outcome constant.
	 * @param string $transaction_id Transaction id.
	 * @param string $code           Code.
	 * @param string $message        Message.
	 */
	private function __construct( string $outcome, string $transaction_id, string $code, string $message ) {
		$this->outcome        = $outcome;
		$this->transaction_id = $transaction_id;
		$this->code           = $code;
		$this->message        = $message;
	}

	/**
	 * Payment captured or authorised.
	 *
	 * @param string $transaction_id Gateway transaction id.
	 */
	public static function paid( string $transaction_id = '' ): self {
		return new self( self::PAID, $transaction_id, '', '' );
	}

	/**
	 * Buyer action (e.g. 3DS) is needed.
	 *
	 * @param string $code    Code.
	 * @param string $message   Message.
	 * @param string $reference Gateway reference (e.g. PaymentIntent id) for the order note; not a secret.
	 */
	public static function requires_action( string $code = 'requires_action', string $message = '', string $reference = '' ): self {
		return new self( self::REQUIRES_ACTION, $reference, $code, $message );
	}

	/**
	 * Gateway reference attached to a requires_action result, empty if none.
	 */
	public function reference(): string {
		return self::REQUIRES_ACTION === $this->outcome ? $this->transaction_id : '';
	}

	/**
	 * Hard decline.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 */
	public static function declined( string $code = 'declined', string $message = '' ): self {
		return new self( self::DECLINED, '', $code, $message );
	}

	/**
	 * Definite failure; no charge was made.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 */
	public static function error( string $code = 'error', string $message = '' ): self {
		return new self( self::ERROR, '', $code, $message );
	}

	/**
	 * Charge state is indeterminate; must never be retried automatically.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 */
	public static function unknown( string $code = 'unknown', string $message = '' ): self {
		return new self( self::UNKNOWN, '', $code, $message );
	}

	/**
	 * Outcome constant.
	 */
	public function outcome(): string {
		return $this->outcome;
	}

	/**
	 * Whether the charge succeeded.
	 */
	public function is_paid(): bool {
		return self::PAID === $this->outcome;
	}

	/**
	 * Gateway transaction id, empty if none.
	 */
	public function transaction_id(): string {
		return $this->transaction_id;
	}

	/**
	 * Machine-readable code, empty on success.
	 */
	public function code(): string {
		return $this->code;
	}

	/**
	 * Safe message, empty if none.
	 */
	public function message(): string {
		return $this->message;
	}
}
