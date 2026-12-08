<?php
/**
 * WooCommerce → Settings → MuseConnect tab.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Admin;

use MuseConnect\Payments\Configurable_Handler;
use MuseConnect\Plugin;
use MuseConnect\Security\Ap2_Signer;
use MuseConnect\Security\Signature_Verifier;
use MuseConnect\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Settings tab with Settings, AI orders and Status sections.
 */
class Settings_Page extends \WC_Settings_Page {

	/**
	 * Set the tab id and label.
	 */
	public function __construct() {
		$this->id    = Admin::TAB;
		$this->label = __( 'MuseConnect', 'museconnect' );
		parent::__construct();
	}

	/**
	 * Section id => label.
	 *
	 * @return array<string,string>
	 */
	protected function get_own_sections() {
		return array(
			'settings' => __( 'Settings', 'museconnect' ),
			'orders'   => __( 'AI orders', 'museconnect' ),
			'status'   => __( 'Status', 'museconnect' ),
		);
	}

	/**
	 * Current section id.
	 */
	private function current_section_id(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		return array_key_exists( $section, $this->get_own_sections() ) ? $section : 'settings';
	}

	/**
	 * Render the current section.
	 */
	public function output() {
		global $hide_save_button;

		$section = $this->current_section_id();
		if ( 'orders' === $section ) {
			$hide_save_button = true; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce settings screen reads this global.
			$table            = new Order_Log_Table();
			$table->prepare_items();
			echo '<h2>' . esc_html__( 'AI orders', 'museconnect' ) . '</h2>';
			$table->views();
			$table->display();
			return;
		}
		if ( 'status' === $section ) {
			$hide_save_button = true; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce settings screen reads this global.
			echo '<h2>' . esc_html__( 'Status', 'museconnect' ) . '</h2>';
			Status_Check::render();
			Reconcile_Action::render_list();
			return;
		}

		$this->render_settings_form();
	}

	/**
	 * Persist the Settings section through Settings::update(). Settings::sanitize() stays the final authority.
	 */
	public function save() {
		if ( 'settings' !== $this->current_section_id() || ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
			return;
		}

		check_admin_referer( 'woocommerce-settings' );

		$links = array();
		foreach ( Settings::POLICY_LINK_TYPES as $type ) {
			$links[ $type ] = esc_url_raw( self::posted_string( 'policy_links', $type ) );
		}

		$update = array(
			'business_name'                => sanitize_text_field( self::posted_string( 'business_name' ) ),
			'support_email'                => sanitize_email( self::posted_string( 'support_email' ) ),
			'policy_links'                 => $links,
			'payment_gateway'              => sanitize_key( self::posted_string( 'payment_gateway' ) ),
			'confirmation_mode'            => sanitize_text_field( self::posted_string( 'confirmation_mode' ) ),
			'catalog_exclude_out_of_stock' => ! empty( self::posted( 'catalog_exclude_out_of_stock' ) ),
			'catalog_excluded_categories'  => $this->posted_category_ids(),
			'signature_mode'               => sanitize_text_field( self::posted_string( 'signature_mode' ) ),
			'allow_remote_key_fetch'       => ! empty( self::posted( 'allow_remote_key_fetch' ) ),
			'delete_data_on_uninstall'     => ! empty( self::posted( 'delete_data_on_uninstall' ) ),
		);

		$handlers = $this->posted_handlers();
		if ( $handlers ) {
			$update['handlers'] = $handlers;
		}

		if ( null !== self::posted( 'agent_rules' ) ) {
			$update['agent_rules'] = $this->posted_agent_rules();
		}

		$ttl = self::posted( 'session_ttl_minutes' );
		if ( is_string( $ttl ) && is_numeric( $ttl ) && '' !== $ttl ) {
			$update['session_ttl_minutes'] = $ttl;
		}

		$skew = self::posted( 'ap2_clock_skew_seconds' );

		$update['acp_agent_identity']     = self::posted_verbatim( 'acp_agent_identity' );
		$update['ap2_enabled']            = ! empty( self::posted( 'ap2_enabled' ) );
		$update['ap2_required']           = ! empty( self::posted( 'ap2_required' ) );
		$update['ap2_key_id']             = sanitize_text_field( self::posted_string( 'ap2_key_id' ) );
		$update['ap2_clock_skew_seconds'] = is_string( $skew ) && is_numeric( $skew ) ? $skew : 60;

		// The API key is a secret: it is only trimmed, never run through a sanitizer that could change its characters.
		$api_key      = trim( self::posted_string( 'acp_api_key' ) );
		$generate     = ! empty( self::posted( 'acp_generate_key' ) );
		$revoke       = ! empty( self::posted( 'acp_revoke_key' ) );
		$key_rejected = false;
		$key_accepted = false;

		if ( $revoke ) {
			$update['acp_bearer_hash'] = '';
			delete_transient( $this->acp_key_flash_key() );
		} elseif ( $generate ) {
			$plaintext                 = wp_generate_password( 48, false, false );
			$update['acp_bearer_hash'] = Settings::hash_acp_key( $plaintext );
			set_transient( $this->acp_key_flash_key(), $plaintext, 5 * MINUTE_IN_SECONDS );
			$key_accepted = true;
		} elseif ( '' !== $api_key ) {
			if ( strlen( $api_key ) < 32 ) {
				\WC_Admin_Settings::add_error( __( 'ACP API key must be at least 32 characters.', 'museconnect' ) );
				delete_transient( $this->acp_key_flash_key() );
				$key_rejected = true;
			} else {
				$update['acp_bearer_hash'] = Settings::hash_acp_key( $api_key );
				set_transient( $this->acp_key_flash_key(), $api_key, 5 * MINUTE_IN_SECONDS );
				$key_accepted = true;
			}
		}

		Settings::update( $update );

		if ( ! $key_rejected ) {
			\WC_Admin_Settings::add_message( __( 'MuseConnect settings saved.', 'museconnect' ) );
		}

		$flashed = get_transient( $this->acp_key_flash_key() );
		if ( $key_accepted && is_string( $flashed ) && '' !== $flashed ) {
			\WC_Admin_Settings::add_message(
				sprintf(
					/* translators: %s: newly generated ACP API key (shown once). */
					__( 'ACP API key (copy now; it will not be shown again): %s', 'museconnect' ),
					$flashed
				)
			);
			delete_transient( $this->acp_key_flash_key() );
		}
		if ( $revoke ) {
			\WC_Admin_Settings::add_message( __( 'ACP API key revoked. ACP routes will return 401 until a new key is generated.', 'museconnect' ) );
		}
	}

	/**
	 * One posted museconnect[...] value, or null when absent. Only save() reaches this, after
	 * current_user_can( 'manage_woocommerce' ) and check_admin_referer( 'woocommerce-settings' ).
	 *
	 * The whole tree is unslashed and passed through clean_leaf() as soon as it is read, so no raw
	 * request byte reaches a caller. Each caller then applies the field's own sanitizer
	 * (sanitize_text_field, sanitize_email, sanitize_key, esc_url_raw, absint) or, for values whose
	 * percent-encoding must survive, Settings::sanitize() validation.
	 *
	 * @param string ...$path Array keys under museconnect, outermost first.
	 * @return mixed
	 */
	private static function posted( string ...$path ) {
		if ( ! isset( $_POST['museconnect'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in save().
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in save(); sanitized by map_deep( clean_leaf ) on this line.
		$value = map_deep( wp_unslash( $_POST['museconnect'] ), array( self::class, 'clean_leaf' ) );
		foreach ( $path as $key ) {
			if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
				return null;
			}
			$value = $value[ $key ];
		}
		return $value;
	}

	/**
	 * Baseline sanitizer for every posted leaf: valid UTF-8, no NUL bytes, no control characters,
	 * no outer whitespace. Unlike sanitize_text_field() it keeps percent-encoded octets (agent
	 * profile URLs) and does not alter secrets, so field sanitizers can still run afterwards.
	 *
	 * @param mixed $value Posted leaf.
	 * @return mixed
	 */
	public static function clean_leaf( $value ) {
		if ( ! is_string( $value ) ) {
			return is_scalar( $value ) ? $value : '';
		}
		$value = wp_check_invalid_utf8( wp_kses_no_null( $value ) );
		return trim( (string) preg_replace( '/[[:cntrl:]]/u', '', $value ) );
	}

	/**
	 * A posted scalar as a string, or '' when absent or an array.
	 *
	 * @param string ...$path Array keys under museconnect.
	 */
	private static function posted_string( string ...$path ): string {
		$value = self::posted( ...$path );
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * A posted value kept as typed (URLs, handler names, caps) after clean_leaf().
	 * sanitize_text_field() would strip percent-encoded octets, so it is not used here. Settings::sanitize()
	 * validates each value (URL scheme plus esc_url_raw(), handler key, cap pattern).
	 *
	 * @param string ...$path Array keys under museconnect.
	 */
	private static function posted_verbatim( string ...$path ): string {
		return self::posted_string( ...$path );
	}

	/**
	 * Posted excluded category ids as positive integers. A lone scalar counts as one id.
	 *
	 * @return int[]
	 */
	private function posted_category_ids(): array {
		$ids = array();
		foreach ( (array) self::posted( 'catalog_excluded_categories' ) as $value ) {
			$id = is_scalar( $value ) ? absint( $value ) : 0;
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * Posted agent rules, each field with its own sanitizer. The match keeps its percent-encoding and
	 * may be "*". Settings::sanitize() drops rows with a bad match, action or cap.
	 *
	 * @return array<int,array{match:string,action:string,max_total:string}>
	 */
	private function posted_agent_rules(): array {
		$raw = self::posted( 'agent_rules' );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$rules = array();
		foreach ( $raw as $index => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$index   = (string) $index;
			$rules[] = array(
				'match'     => self::posted_verbatim( 'agent_rules', $index, 'match' ),
				'action'    => sanitize_key( self::posted_string( 'agent_rules', $index, 'action' ) ),
				'max_total' => self::posted_verbatim( 'agent_rules', $index, 'max_total' ),
			);
		}
		return $rules;
	}

	/**
	 * Transient key for flashing a newly generated ACP API key once.
	 */
	private function acp_key_flash_key(): string {
		return 'museconnect_acp_key_' . get_current_user_id();
	}

	/**
	 * Handler fields from the settings form, for registered bridges only. Settings::sanitize() has the last word.
	 *
	 * @return array<string,array<string,string>>
	 */
	private function posted_handlers(): array {
		$out = array();
		foreach ( array_keys( $this->configurable_bridges() ) as $key ) {
			$path = array( 'handlers', (string) $key );
			if ( null === self::posted( ...$path ) && Settings::STRIPE_HANDLER_KEY === $key ) {
				$path = array( 'stripe_handler' );
			}
			if ( ! is_array( self::posted( ...$path ) ) ) {
				continue;
			}
			$entry = Settings::empty_handler();
			foreach ( array_keys( $entry ) as $field ) {
				$field_path      = array( ...$path, $field );
				$entry[ $field ] = in_array( $field, array( 'name', 'spec', 'schema' ), true )
					? self::posted_verbatim( ...$field_path )
					: sanitize_text_field( self::posted_string( ...$field_path ) );
			}
			$out[ $key ] = $entry;
		}
		return $out;
	}

	/**
	 * Registered bridges that expose a configurable handler, by handler key.
	 *
	 * @return array<string,Configurable_Handler>
	 */
	private function configurable_bridges(): array {
		$out = array();
		foreach ( Plugin::instance()->payment_bridges()->bridges() as $bridge ) {
			if ( $bridge instanceof Configurable_Handler ) {
				$out[ $bridge->handler_key() ] = $bridge;
			}
		}
		return $out;
	}

	/**
	 * Gateways that are enabled in WooCommerce and have a registered bridge.
	 *
	 * @return array<string,string> gateway id => title.
	 */
	private function bridgeable_gateways(): array {
		$bridged = array();
		foreach ( Plugin::instance()->payment_bridges()->bridges() as $bridge ) {
			$bridged[ $bridge->get_gateway_id() ] = true;
		}

		$out = array();
		foreach ( WC()->payment_gateways()->get_available_payment_gateways() as $id => $gateway ) {
			if ( isset( $bridged[ $id ] ) ) {
				$out[ $id ] = wp_strip_all_tags( $gateway->get_title() );
			}
		}
		return $out;
	}

	/**
	 * Render the Settings section form fields.
	 */
	private function render_settings_form(): void {
		$s         = Settings::all();
		$gateways  = $this->bridgeable_gateways();
		$cats      = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			)
		);
		$cats      = is_array( $cats ) ? $cats : array();
		$link_labs = array(
			'privacy_policy'   => __( 'Privacy policy URL', 'museconnect' ),
			'terms_of_service' => __( 'Terms of service URL', 'museconnect' ),
			'refund_policy'    => __( 'Refund policy URL', 'museconnect' ),
			'shipping_policy'  => __( 'Shipping policy URL', 'museconnect' ),
		);
		?>
		<h2><?php esc_html_e( 'Business details', 'museconnect' ); ?></h2>
		<table class="form-table">
			<tr>
				<th scope="row"><label for="museconnect_business_name"><?php esc_html_e( 'Business name', 'museconnect' ); ?></label></th>
				<td><input type="text" class="regular-text" id="museconnect_business_name" name="museconnect[business_name]" value="<?php echo esc_attr( $s['business_name'] ); ?>" placeholder="<?php echo esc_attr( Settings::business_name() ); ?>" /></td>
			</tr>
			<tr>
				<th scope="row"><label for="museconnect_support_email"><?php esc_html_e( 'Support email', 'museconnect' ); ?></label></th>
				<td><input type="email" class="regular-text" id="museconnect_support_email" name="museconnect[support_email]" value="<?php echo esc_attr( $s['support_email'] ); ?>" placeholder="<?php echo esc_attr( Settings::support_email() ); ?>" /></td>
			</tr>
			<?php foreach ( $link_labs as $type => $label ) : ?>
			<tr>
				<th scope="row"><label for="museconnect_link_<?php echo esc_attr( $type ); ?>"><?php echo esc_html( $label ); ?></label></th>
				<td><input type="url" class="regular-text" id="museconnect_link_<?php echo esc_attr( $type ); ?>" name="museconnect[policy_links][<?php echo esc_attr( $type ); ?>]" value="<?php echo esc_attr( $s['policy_links'][ $type ] ); ?>" /></td>
			</tr>
			<?php endforeach; ?>
		</table>

		<h2><?php esc_html_e( 'Agent rules', 'museconnect' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Rules are checked top to bottom and the first match applies. Match is an agent profile URL or * for any agent. Allow rules need a verified signature. Cap applies to the grand total and is only used for Limit or Always hand off. Leave Match empty to remove a row. To refuse all spending, use Block — a cap of 0 is ignored.', 'museconnect' ); ?></p>
		<?php
		$has_allow = false;
		foreach ( is_array( $s['agent_rules'] ?? null ) ? $s['agent_rules'] : array() as $existing_rule ) {
			if ( is_array( $existing_rule ) && 'allow' === ( $existing_rule['action'] ?? '' ) ) {
				$has_allow = true;
				break;
			}
		}
		if ( $has_allow && Settings::SIGNATURES_STRICT !== (string) $s['signature_mode'] ) :
			?>
			<p class="museconnect-warning"><?php esc_html_e( 'An Allow rule is saved, but Signature verification is not Strict. Allow only applies when a request carries a verified signature, so this rule is inert until Strict mode is on and agents can prove their identity.', 'museconnect' ); ?></p>
		<?php endif; ?>
		<table class="widefat striped museconnect-agent-rules" id="museconnect-agent-rules">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Match (profile URL or *)', 'museconnect' ); ?></th>
					<th><?php esc_html_e( 'Action', 'museconnect' ); ?></th>
					<th><?php esc_html_e( 'Order cap (store currency)', 'museconnect' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				$rules   = is_array( $s['agent_rules'] ?? null ) ? array_values( $s['agent_rules'] ) : array();
				$rules   = array_merge( $rules, array_fill( 0, 3, array() ) );
				$actions = array(
					'allow'   => __( 'Allow (verified only)', 'museconnect' ),
					'block'   => __( 'Block', 'museconnect' ),
					'handoff' => __( 'Always hand off to a human', 'museconnect' ),
					'limit'   => __( 'Limit order total', 'museconnect' ),
				);
				foreach ( $rules as $i => $rule ) :
					$action = (string) ( $rule['action'] ?? 'handoff' );
					$cap_on = in_array( $action, array( 'limit', 'handoff' ), true );
					?>
				<tr>
					<td><input type="text" class="regular-text" name="museconnect[agent_rules][<?php echo esc_attr( (string) $i ); ?>][match]" value="<?php echo esc_attr( (string) ( $rule['match'] ?? '' ) ); ?>" /></td>
					<td>
						<select class="museconnect-agent-rule-action" name="museconnect[agent_rules][<?php echo esc_attr( (string) $i ); ?>][action]">
							<?php foreach ( $actions as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $action, $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
					<td><input type="text" class="small-text museconnect-agent-rule-cap" name="museconnect[agent_rules][<?php echo esc_attr( (string) $i ); ?>][max_total]" value="<?php echo esc_attr( (string) ( $rule['max_total'] ?? '' ) ); ?>" <?php disabled( ! $cap_on ); ?> /></td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<h2><?php esc_html_e( 'Checkout', 'museconnect' ); ?></h2>
		<table class="form-table">
			<tr>
				<th scope="row"><label for="museconnect_payment_gateway"><?php esc_html_e( 'Payment method', 'museconnect' ); ?></label></th>
				<td>
					<select id="museconnect_payment_gateway" name="museconnect[payment_gateway]">
						<option value=""><?php esc_html_e( 'None (always hand off to a human)', 'museconnect' ); ?></option>
						<?php
						$saved_gateway = (string) $s['payment_gateway'];
						if ( '' !== $saved_gateway && ! isset( $gateways[ $saved_gateway ] ) ) {
							$gateways = array( $saved_gateway => $saved_gateway ) + $gateways;
						}
						foreach ( $gateways as $id => $title ) :
							?>
							<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $s['payment_gateway'], $id ); ?>><?php echo esc_html( $title ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Only enabled WooCommerce gateways that MuseConnect has a payment bridge for are listed.', 'museconnect' ); ?></p>
				</td>
			</tr>
			<?php
			$handler_fields = array(
				'name'    => __( 'Handler name', 'museconnect' ),
				'id'      => __( 'Handler id', 'museconnect' ),
				'version' => __( 'Handler version', 'museconnect' ),
				'spec'    => __( 'Handler spec URL', 'museconnect' ),
				'schema'  => __( 'Handler schema URL', 'museconnect' ),
			);
			$configurable   = $this->configurable_bridges();
			foreach ( $configurable as $key => $bridge ) :
				$handler  = is_array( $s['handlers'][ $key ] ?? null ) ? $s['handlers'][ $key ] : Settings::empty_handler();
				$bridge_l = $bridge->handler_label();
				$id_base  = 'museconnect_handler_' . sanitize_key( $key );
				foreach ( $handler_fields as $field => $label ) :
					$input_type = ( 'spec' === $field || 'schema' === $field ) ? 'url' : 'text';
					$suffix     = count( $configurable ) > 1 ? ' (' . $bridge_l . ')' : '';
					?>
			<tr>
				<th scope="row"><label for="<?php echo esc_attr( $id_base . '_' . $field ); ?>"><?php echo esc_html( $label . $suffix ); ?></label></th>
				<td><input type="<?php echo esc_attr( $input_type ); ?>" class="regular-text" id="<?php echo esc_attr( $id_base . '_' . $field ); ?>" name="museconnect[handlers][<?php echo esc_attr( $key ); ?>][<?php echo esc_attr( $field ); ?>]" value="<?php echo esc_attr( (string) ( $handler[ $field ] ?? '' ) ); ?>" /></td>
			</tr>
			<?php endforeach; ?>
			<tr>
				<td colspan="2"><p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: payment method name, e.g. Stripe. */
							__( 'Autonomous checkout advertises a %s handler only after all five fields are set. Spec and schema must be https URLs. The handler name is a reverse-DNS key such as com.example.pay. Leave them empty to keep handing payment to the store.', 'museconnect' ),
							$bridge_l
						)
					);
					?>
					</p>
						<details class="museconnect-more">
							<summary>
								<span class="museconnect-more__more"><?php esc_html_e( 'Show more', 'museconnect' ); ?></span>
								<span class="museconnect-more__less"><?php esc_html_e( 'Show less', 'museconnect' ); ?></span>
							</summary>
							<ul>
								<li><?php esc_html_e( 'Handler name: reverse-DNS key for the handler, e.g. com.example.pay.', 'museconnect' ); ?></li>
								<li><?php esc_html_e( 'Handler id: the identifier agents send back as payment.instruments[].handler_id. Only instruments with a matching id are charged.', 'museconnect' ); ?></li>
								<li><?php esc_html_e( 'Handler version: the version of your handler declaration.', 'museconnect' ); ?></li>
								<li><?php esc_html_e( 'Handler spec URL: an https link to the handler specification.', 'museconnect' ); ?></li>
								<li><?php esc_html_e( 'Handler schema URL: an https link to the handler JSON schema.', 'museconnect' ); ?></li>
								<li>
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: payment method name, e.g. Stripe. */
											__( 'All five fields must be set before the %s handler is advertised. If any is empty, payment stays with the store and the buyer is handed off to a human.', 'museconnect' ),
											$bridge_l
										)
									);
									?>
								</li>
								<li>
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: payment method name, e.g. Stripe. */
											__( 'These fields matter only when Payment method is set to %s and Confirmation mode is Autonomous.', 'museconnect' ),
											$bridge_l
										)
									);
									?>
								</li>
							</ul>
						</details></td>
			</tr>
				<?php endforeach; ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Confirmation mode', 'museconnect' ); ?></th>
				<td>
					<label><input type="radio" name="museconnect[confirmation_mode]" value="<?php echo esc_attr( Settings::MODE_HUMAN_CONFIRMS ); ?>" <?php checked( $s['confirmation_mode'], Settings::MODE_HUMAN_CONFIRMS ); ?> /> <?php esc_html_e( 'Human confirms (recommended): the agent hands the buyer to the store to pay.', 'museconnect' ); ?></label><br />
					<label><input type="radio" name="museconnect[confirmation_mode]" value="<?php echo esc_attr( Settings::MODE_AUTONOMOUS ); ?>" <?php checked( $s['confirmation_mode'], Settings::MODE_AUTONOMOUS ); ?> /> <?php esc_html_e( 'Autonomous: the agent can charge the configured payment method without a human.', 'museconnect' ); ?></label>
					<p class="description"><?php esc_html_e( 'Autonomous checkout is saved only when Signature verification is Strict.', 'museconnect' ); ?></p>
					<p class="museconnect-warning"><?php esc_html_e( 'Warning: autonomous checkout charges customers without a human reviewing the order. This increases your exposure to chargebacks and refund requests. Enable it only if you accept that risk.', 'museconnect' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="museconnect_session_ttl"><?php esc_html_e( 'Session lifetime (minutes)', 'museconnect' ); ?></label></th>
				<td><input type="number" min="5" max="1440" id="museconnect_session_ttl" name="museconnect[session_ttl_minutes]" value="<?php echo esc_attr( (string) $s['session_ttl_minutes'] ); ?>" /></td>
			</tr>
			<tr>
				<th scope="row"><label for="museconnect_signature_mode"><?php esc_html_e( 'Signature verification', 'museconnect' ); ?></label></th>
				<td>
					<select id="museconnect_signature_mode" name="museconnect[signature_mode]">
						<option value="<?php echo esc_attr( Settings::SIGNATURES_LOG_ONLY ); ?>" <?php selected( $s['signature_mode'], Settings::SIGNATURES_LOG_ONLY ); ?>><?php esc_html_e( 'Log only', 'museconnect' ); ?></option>
						<option value="<?php echo esc_attr( Settings::SIGNATURES_STRICT ); ?>" <?php selected( $s['signature_mode'], Settings::SIGNATURES_STRICT ); ?>><?php esc_html_e( 'Strict', 'museconnect' ); ?></option>
					</select>
					<p class="description"><?php esc_html_e( 'Log only records pass or fail on the checkout and the order. Strict rejects unsigned checkout changes with HTTP 401. Reading a checkout stays open.', 'museconnect' ); ?></p>
					<?php $strict_warning = self::strict_signature_warning( $s ); ?>
					<?php if ( '' !== $strict_warning ) : ?>
						<p class="museconnect-warning"><?php echo esc_html( $strict_warning ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Remote key fetch', 'museconnect' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="museconnect[allow_remote_key_fetch]" value="1" <?php checked( ! empty( $s['allow_remote_key_fetch'] ) ); ?> />
						<?php esc_html_e( 'Allow this store to fetch agent public keys over HTTPS when verifying request signatures (and AP2 key material). Off by default. No buyer data is sent; only the key URL from the request is contacted.', 'museconnect' ); ?>
					</label>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Uninstall', 'museconnect' ); ?></th>
				<td><label><input type="checkbox" name="museconnect[delete_data_on_uninstall]" value="1" <?php checked( ! empty( $s['delete_data_on_uninstall'] ) ); ?> /> <?php esc_html_e( 'Delete MuseConnect sessions, idempotency keys, and settings when the plugin is deleted. WooCommerce orders and their MuseConnect order meta are kept.', 'museconnect' ); ?></label></td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'AP2 mandates', 'museconnect' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Optional UCP extension (dev.ucp.common.payment.ap2_mandate). Off by default. When enabled, new UCP checkout sessions are security-locked: responses include merchant authorization and Complete requires a checkout mandate. ACP is unaffected.', 'museconnect' ); ?></p>
		<table class="form-table">
			<tr>
				<th scope="row"><?php esc_html_e( 'Enable AP2', 'museconnect' ); ?></th>
				<td>
					<label><input type="checkbox" name="museconnect[ap2_enabled]" value="1" <?php checked( ! empty( $s['ap2_enabled'] ) ); ?> /> <?php esc_html_e( 'Advertise AP2 in the UCP manifest and lock new UCP checkout sessions', 'museconnect' ); ?></label>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Require AP2', 'museconnect' ); ?></th>
				<td>
					<label><input type="checkbox" name="museconnect[ap2_required]" value="1" <?php checked( ! empty( $s['ap2_required'] ) ); ?> /> <?php esc_html_e( 'Refuse Complete on sessions that are not AP2-locked (stricter)', 'museconnect' ); ?></label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="museconnect_ap2_key_id"><?php esc_html_e( 'Merchant key id (kid)', 'museconnect' ); ?></label></th>
				<td>
					<input type="text" class="regular-text" id="museconnect_ap2_key_id" name="museconnect[ap2_key_id]" value="<?php echo esc_attr( (string) ( $s['ap2_key_id'] ?? '' ) ); ?>" autocomplete="off" />
					<p class="description"><?php esc_html_e( 'kid placed in the merchant_authorization JWS header. Must match a public key you publish via museconnect_signing_keys.', 'museconnect' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="museconnect_ap2_clock_skew"><?php esc_html_e( 'Clock skew (seconds)', 'museconnect' ); ?></label></th>
				<td>
					<input type="number" min="0" max="300" id="museconnect_ap2_clock_skew" name="museconnect[ap2_clock_skew_seconds]" value="<?php echo esc_attr( (string) (int) ( $s['ap2_clock_skew_seconds'] ?? 60 ) ); ?>" />
					<p class="description"><?php esc_html_e( 'Allowed skew when checking mandate exp (0–300, default 60).', 'museconnect' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Readiness', 'museconnect' ); ?></th>
				<td>
					<?php if ( Ap2_Signer::private_key_configured() ) : ?>
						<p><?php esc_html_e( 'MUSECONNECT_AP2_PRIVATE_JWK is set in wp-config.', 'museconnect' ); ?></p>
					<?php else : ?>
						<p class="museconnect-warning"><?php esc_html_e( 'Define MUSECONNECT_AP2_PRIVATE_JWK in wp-config.php as a JSON JWK string (ES256/ES384/ES512). This AP2 private key is read only from wp-config.php; it is not stored in the database and never appears in the manifest.', 'museconnect' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'ACP (Agentic Commerce Protocol)', 'museconnect' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Lets ACP agents (for example ChatGPT checkout) buy through the same checkout logic as UCP. Checkout only — product feed, cart, orders, and delegate_payment are not implemented. ChatGPT checkout also requires OpenAI merchant approval outside this plugin. Supported API-Version: 2026-04-17.', 'museconnect' ); ?></p>
		<table class="form-table">
			<tr>
				<th scope="row"><label for="museconnect_acp_agent_identity"><?php esc_html_e( 'Agent identity URL', 'museconnect' ); ?></label></th>
				<td>
					<input type="url" class="regular-text" id="museconnect_acp_agent_identity" name="museconnect[acp_agent_identity]" value="<?php echo esc_attr( (string) ( $s['acp_agent_identity'] ?? '' ) ); ?>" placeholder="https://example.com/agent" />
					<p class="description"><?php esc_html_e( 'Profile URL used for Agent rules matching when an ACP bearer token authenticates. Allow rules can match this identity because bearer auth is treated as verified.', 'museconnect' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'API key', 'museconnect' ); ?></th>
				<td>
					<?php if ( '' !== (string) ( $s['acp_bearer_hash'] ?? '' ) ) : ?>
						<p><?php esc_html_e( 'A key is configured (stored as a hash). Generate a new key to rotate, or revoke to disable ACP.', 'museconnect' ); ?></p>
					<?php else : ?>
						<p><?php esc_html_e( 'No key configured — ACP routes return 401 until you generate one.', 'museconnect' ); ?></p>
					<?php endif; ?>
					<p>
						<label><input type="checkbox" name="museconnect[acp_generate_key]" value="1" /> <?php esc_html_e( 'Generate new API key', 'museconnect' ); ?></label>
					</p>
					<p>
						<label><input type="checkbox" name="museconnect[acp_revoke_key]" value="1" /> <?php esc_html_e( 'Revoke API key (disable ACP)', 'museconnect' ); ?></label>
					</p>
					<p>
						<label for="museconnect_acp_api_key"><?php esc_html_e( 'Or set a key (optional)', 'museconnect' ); ?></label><br />
						<input type="text" class="regular-text" id="museconnect_acp_api_key" name="museconnect[acp_api_key]" value="" autocomplete="off" />
					</p>
					<p class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: REST base path */
								__( 'Send Authorization: Bearer <key> and API-Version: 2026-04-17 to %s. Idempotency-Key is required on every POST.', 'museconnect' ),
								rest_url( Plugin::ACP_REST_NAMESPACE . '/checkout_sessions' )
							)
						);
						?>
					</p>
				</td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Catalog', 'museconnect' ); ?></h2>
		<table class="form-table">
			<tr>
				<th scope="row"><?php esc_html_e( 'Out-of-stock products', 'museconnect' ); ?></th>
				<td><label><input type="checkbox" name="museconnect[catalog_exclude_out_of_stock]" value="1" <?php checked( $s['catalog_exclude_out_of_stock'] ); ?> /> <?php esc_html_e( 'Hide out-of-stock products from agent search', 'museconnect' ); ?></label></td>
			</tr>
			<tr>
				<th scope="row"><label for="museconnect_excluded_categories"><?php esc_html_e( 'Excluded categories', 'museconnect' ); ?></label></th>
				<td>
					<select multiple="multiple" size="8" id="museconnect_excluded_categories" name="museconnect[catalog_excluded_categories][]">
						<?php foreach ( $cats as $term ) : ?>
							<option value="<?php echo esc_attr( (string) $term->term_id ); ?>" <?php selected( in_array( (int) $term->term_id, $s['catalog_excluded_categories'], true ) ); ?>><?php echo esc_html( $term->name ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Products in these categories are invisible to AI agents.', 'museconnect' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Warning for the Strict signature setting, or '' when none applies.
	 *
	 * Agent keys are only obtained by fetching them, so Strict with remote key fetch off rejects
	 * signed UCP checkout changes once any cached key expires. The store's own signing key
	 * (museconnect_signing_keys) is for outgoing signatures and does not verify agents.
	 *
	 * @param array $s Current settings.
	 */
	private static function strict_signature_warning( array $s ): string {
		if ( Settings::SIGNATURES_STRICT !== ( $s['signature_mode'] ?? '' ) ) {
			return '';
		}
		if ( empty( $s['allow_remote_key_fetch'] ) ) {
			return __( 'Remote key fetch is off, so agent keys can\'t be downloaded and signed UCP checkout changes will be rejected with 401. Turn on Remote key fetch below, or switch back to Log only.', 'museconnect' );
		}
		if ( ! Signature_Verifier::reports_fetched_agent_key() ) {
			return __( 'No agent key has been fetched yet. Signed UCP checkout changes are rejected with 401 until an agent presents a key this store can download.', 'museconnect' );
		}
		return '';
	}
}
