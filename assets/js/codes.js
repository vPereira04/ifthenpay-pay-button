/**
 * Discount codes: the switch on a card saves at once, without leaving the page.
 */
( function () {
	'use strict';

	const data = window.iftpBtnCodes;

	if ( ! data ) {
		return;
	}

	let timer = 0;

	// A small message at the bottom, the same toast the other screens show.
	function toast( message, isError ) {
		let box = document.querySelector( '[data-iftp-toasts]' );

		if ( ! box ) {
			box = document.createElement( 'div' );
			box.className = 'iftp-btn-toasts';
			box.setAttribute( 'data-iftp-toasts', '' );
			document.body.appendChild( box );
		}

		const item = document.createElement( 'div' );
		const text = document.createElement( 'span' );

		item.className = 'iftp-btn-toast' + ( isError ? ' iftp-btn-toast--error' : '' );
		item.setAttribute( 'role', isError ? 'alert' : 'status' );
		text.className = 'iftp-btn-toast__message';
		text.textContent = message;
		item.appendChild( text );
		box.textContent = '';
		box.appendChild( item );

		window.clearTimeout( timer );

		if ( ! isError ) {
			timer = window.setTimeout( function () {
				item.remove();
			}, 3200 );
		}
	}

	document.querySelectorAll( '[data-iftp-code-toggle]' ).forEach( function ( toggle ) {
		toggle.addEventListener( 'change', function () {
			const card = toggle.closest( '[data-iftp-code-card]' );
			const wanted = toggle.checked;
			const body = new window.FormData();

			body.append( 'action', data.action );
			body.append( '_ajax_nonce', data.nonce );
			body.append( 'id', toggle.dataset.iftpCodeToggle );
			body.append( 'active', wanted ? '1' : '0' );
			toggle.disabled = true;

			window.fetch( data.url, { method: 'POST', credentials: 'same-origin', body } )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( result ) {
					if ( ! result || ! result.success ) {
						throw new Error( ( result && result.data && result.data.message ) || data.i18n.error );
					}

					// An ended code stays ended whatever the switch says.
					const ended = toggle.dataset.ended === '1';
					const status = card.querySelector( '[data-iftp-code-status]' );

					card.classList.toggle( 'iftp-btn-ticket--off', ! wanted || ended );

					if ( status && ! ended ) {
						status.textContent = wanted ? data.i18n.active : data.i18n.off;
					}

					toast( wanted ? data.i18n.on_msg : data.i18n.off_msg, false );
				} )
				.catch( function ( error ) {
					toggle.checked = ! wanted;
					toast( error.message || data.i18n.error, true );
				} )
				.finally( function () {
					toggle.disabled = false;
				} );
		} );
	} );

	// The code's chip copies it.
	document.querySelectorAll( '[data-iftp-copy-code]' ).forEach( function ( chip ) {
		chip.addEventListener( 'click', function () {
			const code = chip.dataset.iftpCopyCode;
			const done = function () {
				toast( data.i18n.copied, false );
			};

			if ( window.navigator.clipboard && window.navigator.clipboard.writeText ) {
				window.navigator.clipboard.writeText( code ).then( done, function () {
					toast( data.i18n.error, true );
				} );

				return;
			}

			// Without the clipboard API (plain http), a hidden field does the same.
			const field = document.createElement( 'textarea' );

			field.value = code;
			field.setAttribute( 'readonly', '' );
			field.style.position = 'fixed';
			field.style.opacity = '0';
			document.body.appendChild( field );
			field.select();

			try {
				window.document.execCommand( 'copy' );
				done();
			} catch ( e ) {
				toast( data.i18n.error, true );
			}

			field.remove();
		} );
	} );

	// Grid or list, remembered in this browser.
	const list = document.querySelector( '[data-iftp-ticketlist]' );
	const views = document.querySelectorAll( '[data-iftp-ticket-view]' );
	const viewKey = 'iftpBtnCodesView';

	function showView( view ) {
		if ( ! list ) {
			return;
		}

		list.classList.toggle( 'iftp-btn-ticketlist--list', view === 'list' );
		views.forEach( function ( option ) {
			option.setAttribute( 'aria-pressed', option.dataset.iftpTicketView === view ? 'true' : 'false' );
		} );
	}

	views.forEach( function ( option ) {
		option.addEventListener( 'click', function () {
			showView( option.dataset.iftpTicketView );

			try {
				window.localStorage.setItem( viewKey, option.dataset.iftpTicketView );
			} catch ( e ) {}
		} );
	} );

	try {
		showView( window.localStorage.getItem( viewKey ) === 'list' ? 'list' : 'grid' );
	} catch ( e ) {}
}() );
