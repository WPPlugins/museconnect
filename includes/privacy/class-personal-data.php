<?php
/**
 * WordPress personal-data export and erase for UCP checkout sessions.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Privacy;

use MuseConnect\Checkout\Address_Normalizer;
use MuseConnect\Checkout\Checkout_Session;
use MuseConnect\Checkout\Session_Repository;
use MuseConnect\Checkout\Status_Lifecycle;
use MuseConnect\Installer;

defined( 'ABSPATH' ) || exit;

/**
 * Exporter and eraser for buyer PII stored on checkout sessions.
 */
final class Personal_Data {

	public const EXPORTER_ID = 'museconnect-checkout-sessions';

	public const GROUP_ID = 'museconnect-checkout-sessions';

	private const BATCH_SIZE = 100;

	/**
	 * Register privacy hooks.
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'register_eraser' ) );
		add_action( 'admin_init', array( self::class, 'add_privacy_policy_content' ) );
	}

	/**
	 * Register the checkout-session exporter.
	 *
	 * @param array<string, array<string, mixed>> $exporters Existing exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_exporter( array $exporters ): array {
		$exporters[ self::EXPORTER_ID ] = array(
			'exporter_friendly_name' => __( 'UCP checkout sessions', 'museconnect' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Register the checkout-session eraser.
	 *
	 * @param array<string, array<string, mixed>> $erasers Existing erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_eraser( array $erasers ): array {
		$erasers[ self::EXPORTER_ID ] = array(
			'eraser_friendly_name' => __( 'UCP checkout sessions', 'museconnect' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Register suggested privacy policy text (wp-admin only).
	 */
	public static function add_privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( 'MuseConnect', self::policy_text() );
	}

	/**
	 * Suggested privacy policy text.
	 */
	public static function policy_text(): string {
		/** This filter is documented in includes/class-installer.php */
		$days = max( 1, (int) apply_filters( 'museconnect_retention_days', 30 ) );
		$text = '<h2>' . __( 'AI shopping agent checkouts', 'museconnect' ) . '</h2>'
			. '<p>' . __( 'When an AI shopping agent starts a checkout on this store through the Universal Commerce Protocol, we store the details the agent sends so the purchase can be completed. This can include the buyer name, email address, phone number and shipping or billing address.', 'museconnect' ) . '</p>'
			. '<p>' . sprintf(
				/* translators: %d: number of days. */
				__( 'Finished (completed or canceled) checkout sessions are kept for %d days by default and then deleted. Orders are stored in WooCommerce and follow the store order retention rules; erasing a checkout session does not change the order.', 'museconnect' ),
				$days
			) . '</p>'
			. '<p>' . __( 'If the merchant enables remote key fetch, the store may contact an HTTPS URL from the request to retrieve the agent\'s public keys for signature verification. That setting is off by default. Only that public URL is contacted; no buyer data is sent.', 'museconnect' ) . '</p>';
		return wp_kses_post( $text );
	}

	/**
	 * Export sessions whose buyer or destination email matches.
	 *
	 * @param string $email_address Request email.
	 * @param int    $page          1-based page of BATCH_SIZE prefiltered rows.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( string $email_address, int $page = 1 ): array {
		$email = self::normalize_email( $email_address );
		if ( '' === $email ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$rows = ( new Session_Repository() )->find_rows_containing( $email, self::BATCH_SIZE, ( max( 1, $page ) - 1 ) * self::BATCH_SIZE );
		$data = array();
		foreach ( $rows as $row ) {
			if ( ! self::row_matches( $row, strtolower( $email ) ) ) {
				continue;
			}
			$session = Checkout_Session::from_row( $row );
			$buyer   = Address_Normalizer::buyer( is_array( $session->buyer ) ? $session->buyer : null );
			$address = is_array( $buyer['address'] ) ? $buyer['address'] : array();
			$fields  = array(
				array(
					'name'  => __( 'Session ID', 'museconnect' ),
					'value' => $session->id,
				),
				array(
					'name'  => __( 'Status', 'museconnect' ),
					'value' => $session->status,
				),
				array(
					'name'  => __( 'Name', 'museconnect' ),
					'value' => trim( $buyer['first_name'] . ' ' . $buyer['last_name'] ),
				),
				array(
					'name'  => __( 'Email', 'museconnect' ),
					'value' => $buyer['email'],
				),
				array(
					'name'  => __( 'Phone', 'museconnect' ),
					'value' => $buyer['phone_number'],
				),
				array(
					'name'  => __( 'Address', 'museconnect' ),
					'value' => self::format_address( $address ),
				),
			);
			$fields  = array_merge(
				$fields,
				self::destination_fields( $session ),
				array(
					array(
						'name'  => __( 'Updated (UTC)', 'museconnect' ),
						'value' => $session->updated_at,
					),
					array(
						'name'  => __( 'Expires (UTC)', 'museconnect' ),
						'value' => $session->expires_at,
					),
				)
			);

			$data[] = array(
				'group_id'          => self::GROUP_ID,
				'group_label'       => __( 'UCP checkout sessions', 'museconnect' ),
				'group_description' => __( 'Checkout sessions created for AI shopping agents.', 'museconnect' ),
				'item_id'           => 'museconnect-session-' . $session->id,
				'data'              => $fields,
			);
		}//end foreach

		return array(
			'data' => $data,
			'done' => count( $rows ) < self::BATCH_SIZE,
		);
	}

	/**
	 * Scrub buyer and destination data from matching sessions; delete matching idempotency bodies.
	 *
	 * Each call scans the matching rows from the start, skipping the ones it had to keep, and stops
	 * once it has scrubbed a full batch (done is false and WordPress calls again; scrubbed rows no
	 * longer match). A call that reaches the end reports done and the retention outcome, so a row
	 * that lost a race in an earlier call has been retried by then. The page number is not used.
	 *
	 * @param string $email_address Request email.
	 * @param int    $page          1-based page (ignored).
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( string $email_address, int $page = 1 ): array {
		unset( $page );
		$email = self::normalize_email( $email_address );
		if ( '' === $email ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		$needle   = strtolower( $email );
		$repo     = new Session_Repository();
		$removed  = false;
		$lost     = false;
		$orders   = false;
		$offset   = 0;
		$scrubbed = 0;
		do {
			$rows = $repo->find_rows_containing( $email, self::BATCH_SIZE, $offset, '', Status_Lifecycle::COMPLETE_IN_PROGRESS );
			foreach ( $rows as $row ) {
				if ( ! self::row_matches( $row, $needle ) ) {
					++$offset;
					continue;
				}
				if ( (int) ( $row['order_id'] ?? 0 ) > 0 ) {
					$orders = true;
				}
				if ( $repo->scrub_personal_data( $row ) ) {
					$removed = true;
					++$scrubbed;
				} else {
					$lost = true;
					++$offset;
				}
			}
			$exhausted = count( $rows ) < self::BATCH_SIZE;
		} while ( ! $exhausted && $scrubbed < self::BATCH_SIZE );

		$retained = false;
		$messages = array();
		if ( $exhausted ) {
			if ( self::delete_idempotency_for_email( $email ) ) {
				$removed = true;
			}
			if ( $lost || self::has_in_progress_match( $repo, $email ) ) {
				$retained   = true;
				$messages[] = __( 'Some UCP checkout sessions for this email are being completed or were changed while erasing, so they were kept. Run the erasure again later.', 'museconnect' );
			}
		}
		if ( $orders ) {
			$messages[] = __( 'WooCommerce orders linked to UCP checkout sessions are not changed here. They are handled by the WooCommerce personal data eraser.', 'museconnect' );
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => $exhausted,
		);
	}

	/**
	 * Whether a verified-matching complete_in_progress session exists.
	 *
	 * @param Session_Repository $repo  Repository.
	 * @param string             $email Request email.
	 */
	private static function has_in_progress_match( Session_Repository $repo, string $email ): bool {
		$needle = strtolower( $email );
		$offset = 0;
		do {
			$rows = $repo->find_rows_containing( $email, self::BATCH_SIZE, $offset, Status_Lifecycle::COMPLETE_IN_PROGRESS );
			foreach ( $rows as $row ) {
				if ( self::row_matches( $row, $needle ) ) {
					return true;
				}
			}
			$offset += self::BATCH_SIZE;
			$full    = count( $rows ) === self::BATCH_SIZE;
		} while ( $full );
		return false;
	}

	/**
	 * Whether the row's buyer, a destination, or the legacy address carries exactly this email.
	 *
	 * @param array<string, mixed> $row    Session row.
	 * @param string               $needle Lower-cased email.
	 */
	private static function row_matches( array $row, string $needle ): bool {
		$data = json_decode( (string) ( $row['data'] ?? '' ), true );
		if ( ! is_array( $data ) ) {
			return false;
		}

		$candidates = array();
		if ( is_array( $data['buyer'] ?? null ) ) {
			$candidates[] = $data['buyer']['email'] ?? null;
		}
		$fulfillment = is_array( $data['fulfillment'] ?? null ) ? $data['fulfillment'] : array();
		foreach ( self::destinations( $fulfillment ) as $destination ) {
			$candidates[] = $destination['email'] ?? null;
		}
		foreach ( $candidates as $candidate ) {
			if ( is_string( $candidate ) && strtolower( trim( $candidate ) ) === $needle ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Every destination array of a fulfillment object, plus the legacy fulfillment.address.
	 *
	 * @param array<string, mixed> $fulfillment Fulfillment object.
	 * @return array<int, array<string, mixed>>
	 */
	private static function destinations( array $fulfillment ): array {
		$out     = array();
		$methods = is_array( $fulfillment['methods'] ?? null ) ? $fulfillment['methods'] : array();
		foreach ( $methods as $method ) {
			if ( ! is_array( $method ) || ! is_array( $method['destinations'] ?? null ) ) {
				continue;
			}
			foreach ( $method['destinations'] as $destination ) {
				if ( is_array( $destination ) ) {
					$out[] = $destination;
				}
			}
		}
		if ( is_array( $fulfillment['address'] ?? null ) ) {
			$out[] = $fulfillment['address'];
		}
		return $out;
	}

	/**
	 * Export fields for the session's shipping destinations.
	 *
	 * @param Checkout_Session $session Session.
	 * @return array<int, array{name: string, value: string}>
	 */
	private static function destination_fields( Checkout_Session $session ): array {
		$fields = array();
		$n      = 0;
		foreach ( self::destinations( is_array( $session->fulfillment ) ? $session->fulfillment : array() ) as $destination ) {
			$address = Address_Normalizer::address( $destination );
			$email   = is_string( $destination['email'] ?? null ) ? $destination['email'] : '';
			$name    = trim( $address['first_name'] . ' ' . $address['last_name'] );
			$line    = self::format_address( $address );
			if ( '' === $line && '' === $name && '' === $email && '' === $address['phone_number'] ) {
				continue;
			}
			++$n;
			$suffix = $n > 1 ? ' ' . $n : '';

			$fields[] = array(
				'name'  => sprintf(
					/* translators: %s: sequence number, empty for the first destination. */
					__( 'Shipping address%s', 'museconnect' ),
					$suffix
				),
				'value' => $line,
			);
			if ( '' !== $name ) {
				$fields[] = array(
					'name'  => sprintf(
						/* translators: %s: sequence number, empty for the first destination. */
						__( 'Shipping recipient%s', 'museconnect' ),
						$suffix
					),
					'value' => $name,
				);
			}
			if ( '' !== $email ) {
				$fields[] = array(
					'name'  => sprintf(
						/* translators: %s: sequence number, empty for the first destination. */
						__( 'Shipping email%s', 'museconnect' ),
						$suffix
					),
					'value' => $email,
				);
			}
			if ( '' !== $address['phone_number'] ) {
				$fields[] = array(
					'name'  => sprintf(
						/* translators: %s: sequence number, empty for the first destination. */
						__( 'Shipping phone%s', 'museconnect' ),
						$suffix
					),
					'value' => $address['phone_number'],
				);
			}
		}//end foreach
		return $fields;
	}

	/**
	 * Delete finished idempotency rows whose stored response mentions the email.
	 *
	 * In-flight rows (no response yet) are kept. The SQL match is a prefilter; a row is deleted only
	 * when a decoded string value equals the email, so a longer address that contains it is spared.
	 *
	 * @param string $email Normalized email.
	 */
	private static function delete_idempotency_for_email( string $email ): bool {
		global $wpdb;

		$table   = Installer::idempotency_table();
		$needle  = strtolower( $email );
		$like    = '%' . $wpdb->esc_like( strtolower( trim( (string) wp_json_encode( $email ), '"' ) ) ) . '%';
		$last_id = 0;
		$deleted = false;
		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, response_body FROM %i WHERE response_code IS NOT NULL AND id > %d AND LOWER( response_body ) LIKE %s ORDER BY id ASC LIMIT %d',
					$table,
					$last_id,
					$like,
					self::BATCH_SIZE
				),
				ARRAY_A
			);
			$rows = is_array( $rows ) ? $rows : array();
			foreach ( $rows as $row ) {
				$last_id = (int) $row['id'];
				$body    = json_decode( (string) $row['response_body'], true );
				if ( ! is_array( $body ) || ! self::contains_string( $body, $needle ) ) {
					continue;
				}
				if ( $wpdb->delete( $table, array( 'id' => $last_id ), array( '%d' ) ) ) {
					$deleted = true;
				}
			}
			$full = count( $rows ) === self::BATCH_SIZE;
		} while ( $full );
		return $deleted;
	}

	/**
	 * Whether any string value in the structure equals the needle, case-insensitively.
	 *
	 * @param mixed  $value  Decoded JSON.
	 * @param string $needle Lower-cased string.
	 */
	private static function contains_string( $value, string $needle ): bool {
		if ( is_string( $value ) ) {
			return strtolower( trim( $value ) ) === $needle;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::contains_string( $item, $needle ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Sanitize and validate an email, or return empty.
	 *
	 * @param string $email Raw email.
	 */
	private static function normalize_email( string $email ): string {
		$email = sanitize_email( trim( $email ) );
		return false !== is_email( $email ) ? $email : '';
	}

	/**
	 * Join address fields into one export string.
	 *
	 * @param array<string, string> $address Spec address fields.
	 */
	private static function format_address( array $address ): string {
		$parts = array_filter(
			array(
				$address['street_address'] ?? '',
				$address['extended_address'] ?? '',
				$address['address_locality'] ?? '',
				$address['address_region'] ?? '',
				$address['postal_code'] ?? '',
				$address['address_country'] ?? '',
			)
		);
		return implode( ', ', $parts );
	}
}
