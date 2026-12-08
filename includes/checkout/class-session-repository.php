<?php
/**
 * CRUD for museconnect_checkout_sessions.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Checkout;

use MuseConnect\Installer;
use MuseConnect\Security\Signature_Verifier;
use MuseConnect\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Persists checkout sessions. Not WC_Session: a session must outlive the browser and be addressable by id.
 */
final class Session_Repository {

	/**
	 * Regex fragment (no delimiters or anchors) for a checkout session id in routes and URLs.
	 * Generated ids are chk_ plus 20 characters; 32 is the most the idempotency route column
	 * fits (see Installer::ROUTE_MAX). Longer ids get a 404 from routing.
	 */
	public const ID_PATTERN = 'chk_[A-Za-z0-9]{1,32}';

	/**
	 * Set when the last conditional write hit a database error.
	 *
	 * @var bool
	 */
	private bool $failed = false;

	/**
	 * Insert a new session. Id and expiry are assigned here.
	 *
	 * @param Checkout_Session $session Session without an id.
	 * @return bool False on a database error.
	 */
	public function insert( Checkout_Session $session ): bool {
		global $wpdb;

		$this->note_signature( $session );

		$now                 = current_time( 'mysql', true );
		$session->id         = $this->new_id();
		$session->expires_at = gmdate( 'Y-m-d H:i:s', time() + ( (int) Settings::get( 'session_ttl_minutes' ) * MINUTE_IN_SECONDS ) );

		$session->version = 0;
		$inserted         = $wpdb->insert(
			Installer::sessions_table(),
			array(
				'id'         => $session->id,
				'status'     => $session->status,
				'currency'   => $session->currency,
				'data'       => $this->encode_data( $session ),
				'agent'      => '' !== $session->agent ? $session->agent : null,
				'created_at' => $now,
				'updated_at' => $now,
				'expires_at' => $session->expires_at,
				'version'    => 0,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d' )
		);

		return false !== $inserted;
	}

	/**
	 * Load a session by id.
	 *
	 * @param string $id Session id.
	 */
	public function find( string $id ): ?Checkout_Session {
		global $wpdb;

		$table = Installer::sessions_table();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %s',
				$table,
				$id
			),
			ARRAY_A
		);

		return is_array( $row ) ? Checkout_Session::from_row( $row ) : null;
	}

	/**
	 * Load a session by id only when it was created for the given protocol.
	 *
	 * Cross-protocol access returns null (same as missing) so UCP and ACP cannot
	 * read or mutate each other's sessions.
	 *
	 * @param string $id       Session id.
	 * @param string $protocol ucp or acp.
	 */
	public function find_for_protocol( string $id, string $protocol ): ?Checkout_Session {
		$session = $this->find( $id );
		if ( null === $session ) {
			return null;
		}
		$want = ( 'acp' === $protocol ) ? 'acp' : 'ucp';
		return $session->protocol === $want ? $session : null;
	}

	/**
	 * Overwrite the row unconditionally and bump its version. Only for a caller that holds the claim.
	 *
	 * @param Checkout_Session $session Session that already has an id.
	 * @return bool False on a database error.
	 */
	public function save( Checkout_Session $session ): bool {
		global $wpdb;

		$this->note_signature( $session );

		$table    = Installer::sessions_table();
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = %s, currency = %s, data = %s, agent = NULLIF(%s, ''), updated_at = %s, order_id = NULLIF(%d, 0), version = version + 1 WHERE id = %s",
				$table,
				$session->status,
				$session->currency,
				$this->encode_data( $session ),
				$session->agent,
				current_time( 'mysql', true ),
				(int) $session->order_id,
				$session->id
			)
		);
		if ( false === $affected ) {
			return false;
		}

		++$session->version;
		return true;
	}

	/**
	 * Compare-and-swap on status and version: true only when exactly this call moved the row.
	 *
	 * On success the row's version is $version + 1; the caller's session object is not touched.
	 *
	 * @param string $id      Session id.
	 * @param string $from    Status the row must currently have.
	 * @param int    $version Version the caller read.
	 * @param string $to      Status to move to.
	 */
	public function claim( string $id, string $from, int $version, string $to = Status_Lifecycle::COMPLETE_IN_PROGRESS ): bool {
		global $wpdb;

		$table    = Installer::sessions_table();
		$affected = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, updated_at = %s, version = version + 1 WHERE id = %s AND status = %s AND version = %d',
				$table,
				$to,
				current_time( 'mysql', true ),
				$id,
				$from,
				$version
			)
		);

		return 1 === (int) $affected;
	}

	/**
	 * Overwrite the row only when it is unlocked and still at the version the caller read.
	 *
	 * @param Checkout_Session $session Session that already has an id and the version it was read at.
	 * @return bool False when the row was locked, changed since it was read, or the write failed.
	 *              Check had_error() to tell a database failure apart.
	 */
	public function save_unless_locked( Checkout_Session $session ): bool {
		global $wpdb;

		$this->note_signature( $session );

		$this->failed = false;
		$table        = Installer::sessions_table();
		$affected     = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = %s, currency = %s, data = %s, agent = NULLIF(%s, ''), updated_at = %s, order_id = NULLIF(%d, 0), version = version + 1 WHERE id = %s AND version = %d AND status NOT IN ( %s, %s )",
				$table,
				$session->status,
				$session->currency,
				$this->encode_data( $session ),
				$session->agent,
				current_time( 'mysql', true ),
				(int) $session->order_id,
				$session->id,
				$session->version,
				Status_Lifecycle::COMPLETE_IN_PROGRESS,
				Status_Lifecycle::COMPLETED
			)
		);

		if ( false === $affected ) {
			$this->failed = true;
			return false;
		}
		if ( (int) $affected > 0 ) {
			++$session->version;
			return true;
		}
		return false;
	}

	/**
	 * Overwrite the row only at the version the caller holds, and never a completed row.
	 *
	 * For the request that holds the claim: a false return means another writer got there first
	 * and the caller must not overwrite or release anything.
	 *
	 * @param Checkout_Session $session Session with the version of the caller's last successful write.
	 * @return bool False when the version moved, the row is completed, or the write failed.
	 */
	public function save_if_version( Checkout_Session $session ): bool {
		global $wpdb;

		$this->note_signature( $session );

		$this->failed = false;
		$table        = Installer::sessions_table();
		$affected     = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = %s, currency = %s, data = %s, agent = NULLIF(%s, ''), updated_at = %s, order_id = NULLIF(%d, 0), version = version + 1 WHERE id = %s AND version = %d AND status <> %s",
				$table,
				$session->status,
				$session->currency,
				$this->encode_data( $session ),
				$session->agent,
				current_time( 'mysql', true ),
				(int) $session->order_id,
				$session->id,
				$session->version,
				Status_Lifecycle::COMPLETED
			)
		);

		if ( false === $affected ) {
			$this->failed = true;
			return false;
		}
		if ( (int) $affected > 0 ) {
			++$session->version;
			return true;
		}
		return false;
	}

	/**
	 * Raw rows whose data JSON contains the given string, case-insensitively, ordered by id.
	 *
	 * The string is JSON-escaped before matching because the column holds wp_json_encode() output
	 * (a "/" is stored as "\/"). This is a prefilter: callers must verify a hit after decoding.
	 *
	 * @param string $needle        Plain string to look for.
	 * @param int    $limit         Maximum rows.
	 * @param int    $offset        Rows to skip in id order.
	 * @param string $only_status   Restrict to this status when not empty.
	 * @param string $except_status Exclude this status when not empty.
	 * @return array<int, array<string, mixed>>
	 */
	public function find_rows_containing( string $needle, int $limit, int $offset = 0, string $only_status = '', string $except_status = '' ): array {
		global $wpdb;

		$escaped = trim( (string) wp_json_encode( $needle ), '"' );
		if ( '' === $escaped ) {
			return array();
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE LOWER( data ) LIKE %s AND ( %s = '' OR status = %s ) AND ( %s = '' OR status <> %s ) ORDER BY id ASC LIMIT %d OFFSET %d",
				Installer::sessions_table(),
				'%' . $wpdb->esc_like( strtolower( $escaped ) ) . '%',
				$only_status,
				$only_status,
				$except_status,
				$except_status,
				max( 1, $limit ),
				max( 0, $offset )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Remove buyer contact data from a session row without disturbing anything else.
	 *
	 * Clears buyer, every fulfillment destination (they are the postal address), the legacy
	 * fulfillment.address and the payment blob. A ready_for_complete row, or a requires_escalation row
	 * with no order yet, drops back to incomplete with the messages an agent needs, because the data
	 * it was ready with is gone (and a later switch to autonomous must not make it ready again). The write is a compare-and-swap on the version
	 * read with the row and never touches a complete_in_progress row, so it cannot clobber a charge.
	 * The data JSON is edited directly (no Checkout_Session round trip), so signature, signer,
	 * ap2_locked and protocol survive and no request signature verdict is recorded.
	 *
	 * @param array<string, mixed> $row Row as returned by find_rows_containing().
	 * @return bool True when this call changed the row.
	 */
	public function scrub_personal_data( array $row ): bool {
		global $wpdb;

		$data = json_decode( (string) ( $row['data'] ?? '' ), true );
		if ( ! is_array( $data ) ) {
			return false;
		}

		$data['buyer']   = null;
		$data['payment'] = null;
		$had_destination = ! empty( $data['fulfillment']['address'] );
		if ( is_array( $data['fulfillment'] ?? null ) ) {
			unset( $data['fulfillment']['address'] );
			if ( is_array( $data['fulfillment']['methods'] ?? null ) ) {
				foreach ( $data['fulfillment']['methods'] as $i => $method ) {
					if ( ! is_array( $method ) ) {
						continue;
					}
					$had_destination        = $had_destination || ! empty( $method['destinations'] );
					$method['destinations'] = array();
					unset( $method['selected_destination_id'] );
					$data['fulfillment']['methods'][ $i ] = $method;
				}
			}
		}

		$status = (string) ( $row['status'] ?? '' );
		if ( Status_Lifecycle::READY_FOR_COMPLETE === $status || ( Status_Lifecycle::REQUIRES_ESCALATION === $status && empty( $row['order_id'] ) ) ) {
			$kept = array_filter(
				is_array( $data['messages'] ?? null ) ? $data['messages'] : array(),
				static fn( $message ) => is_array( $message ) && ! in_array( $message['code'] ?? '', array( 'requires_buyer_review', 'buyer_incomplete', 'fulfillment_incomplete' ), true )
			);

			$decision = ( new Status_Lifecycle() )->evaluate(
				array(
					'line_messages'     => array_values( $kept ),
					'has_buyer'         => false,
					'needs_fulfillment' => $had_destination,
					'has_fulfillment'   => false,
				)
			);

			$status           = Status_Lifecycle::INCOMPLETE;
			$data['messages'] = $decision['messages'];
		}

		$json = wp_json_encode( $data );
		if ( ! is_string( $json ) ) {
			return false;
		}

		$affected = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, data = %s, updated_at = %s, version = version + 1 WHERE id = %s AND version = %d AND status <> %s',
				Installer::sessions_table(),
				$status,
				$json,
				current_time( 'mysql', true ),
				(string) ( $row['id'] ?? '' ),
				(int) ( $row['version'] ?? 0 ),
				Status_Lifecycle::COMPLETE_IN_PROGRESS
			)
		);

		return 1 === (int) $affected;
	}

	/**
	 * JSON for the data column, including a stored signature verdict when present.
	 *
	 * @param Checkout_Session $session Session about to be written.
	 */
	private function encode_data( Checkout_Session $session ): string {
		$data = $session->to_data();
		if ( 'pass' === $session->signature || 'fail' === $session->signature ) {
			$data['signature'] = $session->signature;
			if ( 'pass' === $session->signature && '' !== $session->signer ) {
				$data['signer'] = $session->signer;
			}
		}
		return (string) wp_json_encode( $data );
	}

	/**
	 * Record this request's signature verdict on the session when check() ran.
	 *
	 * @param Checkout_Session $session Session about to be written.
	 */
	private function note_signature( Checkout_Session $session ): void {
		$verdict = Signature_Verifier::verdict();
		if ( 'pass' === $verdict ) {
			$session->signature = 'pass';
			$session->signer    = Signature_Verifier::signer();
		} elseif ( 'fail' === $verdict && 'pass' !== $session->signature ) {
			$session->signature = 'fail';
			$session->signer    = '';
		}
	}

	/**
	 * Whether the last save_unless_locked() call failed because of a database error.
	 */
	public function had_error(): bool {
		return $this->failed;
	}

	/**
	 * Opaque id matching ID_PATTERN (chk_ plus 20 alphanumerics).
	 */
	private function new_id(): string {
		global $wpdb;

		$table = Installer::sessions_table();
		do {
			$id     = 'chk_' . wp_generate_password( 20, false, false );
			$exists = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE id = %s',
					$table,
					$id
				)
			);
		} while ( $exists );

		return $id;
	}
}
