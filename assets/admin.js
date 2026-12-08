/**
 * MuseConnect wp-admin behaviour: remember notice dismissals and keep the agent-rule cap in step.
 *
 * Config arrives as window.museconnectAdmin ({ ajaxUrl, nonce }) from an inline script printed before this file.
 */
( function () {
	'use strict';

	var config = window.museconnectAdmin;

	function persistDismissals() {
		if ( ! config || ! config.ajaxUrl || ! config.nonce || ! window.fetch || ! window.URLSearchParams ) {
			return;
		}
		document.addEventListener( 'click', function ( event ) {
			var button = event.target.closest( '.notice.is-dismissible .notice-dismiss' );
			if ( ! button ) {
				return;
			}
			var notice = button.closest( '[data-museconnect-notice]' );
			if ( ! notice ) {
				return;
			}
			var body = new URLSearchParams();
			body.set( 'action', 'museconnect_dismiss_notice' );
			body.set( 'notice', notice.getAttribute( 'data-museconnect-notice' ) );
			body.set( '_ajax_nonce', config.nonce );
			window.fetch( config.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: body
			} );
		} );
	}

	function syncAgentRules() {
		var table = document.getElementById( 'museconnect-agent-rules' );
		if ( ! table ) {
			return;
		}
		function syncRow( row ) {
			var action = row.querySelector( '.museconnect-agent-rule-action' );
			var cap = row.querySelector( '.museconnect-agent-rule-cap' );
			if ( ! action || ! cap ) {
				return;
			}
			var on = 'limit' === action.value || 'handoff' === action.value;
			cap.disabled = ! on;
			if ( ! on ) {
				cap.value = '';
			}
		}
		table.addEventListener( 'change', function ( event ) {
			if ( event.target && event.target.classList.contains( 'museconnect-agent-rule-action' ) ) {
				syncRow( event.target.closest( 'tr' ) );
			}
		} );
		Array.prototype.forEach.call( table.querySelectorAll( 'tbody tr' ), syncRow );
	}

	persistDismissals();
	// With defer the DOM is parsed by now, but guard anyway.
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', syncAgentRules );
	} else {
		syncAgentRules();
	}
}() );
