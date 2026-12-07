/**
 * Buttons and Checkout screens: the unsaved-changes guard.
 */
( function ( ns ) {
	'use strict';

	const { i18n } = ns;

	ns.bindDirty = bindDirty;

	/* ---------------------------------------------------------------- Unsaved changes */

	function bindDirty( form ) {
		const flag = form.querySelector( '[data-iftp-dirty]' );
		// A version the AI built is unsaved from the start.
		let dirty = form.hasAttribute( 'data-iftp-start-dirty' );

		if ( dirty && flag ) {
			flag.hidden = false;
		}

		const mark = function ( event ) {
			// Tabs, the stage background, the link builder, popups and parts that save themselves don't change what's saved here.
			if ( dirty || ! event.target.name || event.target.closest( '[data-iftp-builder], [data-iftp-no-dirty], dialog' ) ) {
				return;
			}

			dirty = true;

			if ( flag ) {
				flag.hidden = false;
			}
		};

		form.addEventListener( 'input', mark );
		form.addEventListener( 'change', mark );

		// A form that saves over AJAX stops its own submit, so only a real one leaves the page.
		form.addEventListener( 'submit', function ( event ) {
			if ( ! event.defaultPrevented ) {
				ns.leaving = true;
			}
		} );

		window.addEventListener( 'beforeunload', function ( event ) {
			// The tour fills a demo form on purpose and leaves it, so it never asks.
			if ( dirty && ! ns.leaving && ! document.body.classList.contains( 'iftp-btn-touring' ) ) {
				event.preventDefault();
				event.returnValue = i18n.unsaved || '';
			}
		} );
	}
} )( ( window.iftpBtnButtonsParts = window.iftpBtnButtonsParts || {} ) );
