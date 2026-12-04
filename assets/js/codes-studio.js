/**
 * Discount codes studio: chat on the left, saved chats in a rail, and the codes the AI proposes on the right.
 * The conversation lives on the server, so a chat survives leaving the page; the address names the open chat.
 */
( function () {
	'use strict';

	const cfg = window.iftpBtnCodeStudio;
	const root = document.querySelector( '[data-iftp-cs]' );

	if ( ! cfg || ! root ) {
		return;
	}

	const i18n = cfg.i18n;
	const target = cfg.target;
	const log = root.querySelector( '[data-iftp-cs-log]' );
	const ideas = root.querySelector( '[data-iftp-cs-ideas]' );
	const form = root.querySelector( '[data-iftp-cs-form]' );
	const input = root.querySelector( '[data-iftp-cs-input]' );
	const sendButton = root.querySelector( '[data-iftp-cs-send]' );
	const rail = root.querySelector( '[data-iftp-cs-history]' );
	const chatList = root.querySelector( '[data-iftp-cs-chats]' );
	const chatTitle = root.querySelector( '[data-iftp-cs-chat-title]' );
	const historyFine = root.querySelector( '[data-iftp-cs-history-fine]' );
	const collapse = root.querySelector( '[data-iftp-cs-collapse]' );
	const reset = root.querySelector( '[data-iftp-cs-reset]' ) || document.querySelector( '[data-iftp-cs-reset]' );
	const resetDialog = root.querySelector( '[data-iftp-cs-reset-dialog]' );
	const deleteDialog = root.querySelector( '[data-iftp-cs-delete-dialog]' );
	const empty = root.querySelector( '[data-iftp-cs-empty]' );
	const items = root.querySelector( '[data-iftp-cs-items]' );
	const count = root.querySelector( '[data-iftp-cs-count]' );
	const applyBar = root.querySelector( '[data-iftp-cs-applybar]' );
	const apply = root.querySelector( '[data-iftp-cs-apply]' );
	const discard = root.querySelector( '[data-iftp-cs-discard]' );
	const model = root.querySelector( '.iftp-btn-studio__model' );
	let view = cfg.view;
	let chat = cfg.chat;
	let busy = false;
	let thinkingTimer = 0;
	let pollTimer = 0;
	let toDelete = null;
	let toastTimer = 0;
	let leaving = false;

	/* ---- Small helpers */

	function el( tag, className, text ) {
		const node = document.createElement( tag );

		if ( className ) {
			node.className = className;
		}

		if ( undefined !== text ) {
			node.textContent = text;
		}

		return node;
	}

	function post( action, fields, endpoint ) {
		const body = new window.FormData();

		body.append( 'action', endpoint || 'iftp_btn_cs_' + action );
		body.append( '_ajax_nonce', endpoint ? cfg.modelNonce : cfg.nonce );
		body.append( 'target', target );
		body.append( 'chat', chat );
		Object.keys( fields || {} ).forEach( function ( key ) {
			body.set( key, fields[ key ] );
		} );

		return window.fetch( cfg.url, { method: 'POST', credentials: 'same-origin', body } ).then( function ( response ) {
			return response.json();
		} );
	}

	function errorOf( response ) {
		return response && response.data && response.data.message ? response.data.message : i18n.error;
	}

	function toast( message, isError ) {
		let box = document.querySelector( '[data-iftp-toasts]' );

		if ( ! box ) {
			box = el( 'div', 'iftp-btn-toasts' );
			box.setAttribute( 'data-iftp-toasts', '' );
			document.body.appendChild( box );
		}

		const item = el( 'div', 'iftp-btn-toast' + ( isError ? ' iftp-btn-toast--error' : '' ) );

		item.setAttribute( 'role', isError ? 'alert' : 'status' );
		item.appendChild( el( 'span', 'iftp-btn-toast__message', message ) );
		box.textContent = '';
		box.appendChild( item );
		window.clearTimeout( toastTimer );

		if ( ! isError ) {
			toastTimer = window.setTimeout( function () {
				item.remove();
			}, 3200 );
		}
	}

	function randomId() {
		const letters = 'abcdefghijklmnopqrstuvwxyz0123456789';
		const bytes = window.crypto.getRandomValues( new Uint8Array( 10 ) );

		return Array.prototype.map.call( bytes, function ( byte ) {
			return letters[ byte % letters.length ];
		} ).join( '' );
	}

	function money( value ) {
		return String( Math.round( value * 100 ) / 100 );
	}

	function fill( template, value ) {
		return template.replace( '%s', value );
	}

	/* ---- Messages */

	function avatar( role ) {
		const mark = el( 'span', 'iftp-btn-studio__avatar iftp-btn-studio__avatar--' + role );

		mark.setAttribute( 'aria-hidden', 'true' );

		if ( 'assistant' === role ) {
			mark.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" focusable="false"><path d="M10.5 3.5c.4 3.9 2.6 6.1 6.5 6.5-3.9.4-6.1 2.6-6.5 6.5-.4-3.9-2.6-6.1-6.5-6.5 3.9-.4 6.1-2.6 6.5-6.5z"/><path d="M18 14c.2 1.9 1.1 2.8 3 3-1.9.2-2.8 1.1-3 3-.2-1.9-1.1-2.8-3-3 1.9-.2 2.8-1.1 3-3z"/></svg>';
		}

		return mark;
	}

	function bubble( role, text, extra ) {
		const row = el( 'div', 'iftp-btn-studio__msg iftp-btn-studio__msg--' + role + ( extra ? ' ' + extra : '' ) );
		const body = el( 'div', 'iftp-btn-studio__bubble' );

		body.appendChild( el( 'span', 'screen-reader-text', ( 'user' === role ? i18n.you : i18n.assistant ) + ': ' ) );
		body.appendChild( document.createTextNode( text ) );
		row.appendChild( avatar( role ) );
		row.appendChild( body );

		return row;
	}

	function scrollDown() {
		log.scrollTop = log.scrollHeight;
	}

	function renderLog() {
		const welcome = target === 'new' ? i18n.welcomeNew : i18n.welcomeEdit;
		let lastAsked = '';

		window.clearInterval( thinkingTimer );
		log.textContent = '';
		log.appendChild( bubble( 'assistant', welcome, 'iftp-btn-studio__msg--welcome' ) );

		view.messages.forEach( function ( message ) {
			const row = bubble( message.role, message.text, message.error ? 'iftp-btn-studio__msg--error' : '' );

			if ( 'user' === message.role ) {
				lastAsked = message.text;
			}

			if ( message.error && lastAsked ) {
				const again = lastAsked;
				const retry = el( 'button', 'iftp-btn-studio__retry', i18n.retry );

				retry.type = 'button';
				retry.addEventListener( 'click', function () {
					send( again );
				} );
				row.querySelector( '.iftp-btn-studio__bubble' ).appendChild( retry );
			}

			log.appendChild( row );
		} );

		if ( view.pending ) {
			log.appendChild( thinkingRow() );
		}

		scrollDown();
	}

	// While the answer is on its way: it walks through what it is doing, and says so when it runs long.
	function thinkingRow() {
		const row = bubble( 'assistant', '', 'iftp-btn-studio__msg--thinking' );
		const text = el( 'span', 'iftp-btn-studio__thinking' );
		const dots = el( 'span', 'iftp-btn-studio__dots' );
		const clock = el( 'span', 'iftp-btn-studio__clock', '0s' );
		const started = Date.now();

		dots.setAttribute( 'aria-hidden', 'true' );
		dots.innerHTML = '<i></i><i></i><i></i>';
		text.textContent = i18n.thinking[ 0 ];
		row.querySelector( '.iftp-btn-studio__bubble' ).append( dots, text, clock );

		thinkingTimer = window.setInterval( function () {
			const seconds = Math.floor( ( Date.now() - started ) / 1000 );
			let line = i18n.thinking[ Math.min( Math.floor( seconds / 4 ), i18n.thinking.length - 1 ) ];

			i18n.thinkingSlow.forEach( function ( pair ) {
				if ( seconds >= pair[ 0 ] ) {
					line = pair[ 1 ];
				}
			} );
			text.textContent = line;
			clock.textContent = seconds + 's';
		}, 1000 );

		return row;
	}

	function renderIdeas() {
		const list = target === 'new' ? i18n.ideasNew : i18n.ideasEdit;

		ideas.textContent = '';
		ideas.hidden = view.messages.length > 0 || view.pending;

		list.forEach( function ( idea ) {
			const chip = el( 'button', 'iftp-btn-studio__idea', idea );

			chip.type = 'button';
			chip.addEventListener( 'click', function () {
				input.value = idea;
				grow();
				input.focus();
			} );
			ideas.appendChild( chip );
		} );
	}

	/* ---- The proposed codes */

	function ticket( item ) {
		const li = el( 'li', 'iftp-btn-cs__item' + ( item.problem ? ' has-problem' : '' ) );
		const stub = el( 'div', 'iftp-btn-cs__stub' );
		const main = el( 'div', 'iftp-btn-cs__main' );
		const top = el( 'div', 'iftp-btn-cs__top' );
		const facts = el( 'ul', 'iftp-btn-cs__facts' );
		const list = [];

		stub.appendChild( el( 'strong', '', item.type === 'percent' ? money( item.value ) + ' %' : money( item.value ) + ' €' ) );
		stub.appendChild( el( 'em', '', i18n.off ) );

		top.appendChild( el( 'span', 'iftp-btn-cs__code', item.code ) );
		top.appendChild( el( 'span', 'iftp-btn-cs__badge' + ( item.id ? ' is-change' : '' ), item.id ? i18n.editBadge : i18n.newBadge ) );
		main.appendChild( top );

		if ( item.name ) {
			main.appendChild( el( 'p', 'iftp-btn-cs__name', item.name ) );
		}

		list.push( item.max_uses > 0 ? fill( i18n.uses, item.max_uses ) : i18n.noLimit );

		if ( item.min_amount > 0 ) {
			list.push( fill( i18n.from, money( item.min_amount ) ) );
		}

		if ( item.starts ) {
			list.push( fill( i18n.starts, item.starts ) );
		}

		if ( item.ends ) {
			list.push( fill( i18n.ends, item.ends ) );
		}

		list.push( item.button_ids.length ? ( 1 === item.button_ids.length ? i18n.buttonOne : fill( i18n.buttons, item.button_ids.length ) ) : i18n.allButtons );

		const productCount = Object.keys( item.products || {} ).reduce( function ( sum, id ) {
			return sum + item.products[ id ].length;
		}, 0 );

		if ( productCount ) {
			list.push( 1 === productCount ? i18n.productOne : fill( i18n.products, productCount ) );
		}

		if ( ! item.active ) {
			list.push( i18n.inactive );
		}

		list.forEach( function ( fact ) {
			facts.appendChild( el( 'li', '', fact ) );
		} );
		main.appendChild( facts );

		// An edit shows what moves: the label, the old value struck through, the new one.
		if ( item.changes && item.changes.length ) {
			const changes = el( 'ul', 'iftp-btn-cs__changes' );

			item.changes.forEach( function ( change ) {
				const parts = change.split( ': ' );
				const values = parts.slice( 1 ).join( ': ' ).split( ' → ' );
				const row = el( 'li', '' );

				row.appendChild( el( 'span', 'iftp-btn-cs__label', parts[ 0 ] ) );
				row.appendChild( el( 'del', '', values[ 0 ] ) );
				row.appendChild( el( 'ins', '', values[ 1 ] || '' ) );
				changes.appendChild( row );
			} );
			main.appendChild( changes );
		}

		if ( item.problem ) {
			main.appendChild( el( 'p', 'iftp-btn-cs__problem', item.problem ) );
		}

		li.appendChild( stub );
		li.appendChild( main );

		return li;
	}

	function renderStage() {
		const proposal = view.proposal || [];
		const good = proposal.filter( function ( item ) {
			return ! item.problem;
		} ).length;

		items.textContent = '';
		proposal.forEach( function ( item ) {
			items.appendChild( ticket( item ) );
		} );
		empty.hidden = proposal.length > 0;
		items.hidden = 0 === proposal.length;
		applyBar.hidden = 0 === proposal.length;
		count.hidden = 0 === proposal.length;
		count.textContent = String( proposal.length );
		apply.disabled = 0 === good || busy;
		apply.textContent = 1 === good ? i18n.applyOne : fill( i18n.applyMany, good );
	}

	/* ---- Chats */

	function chatName( item ) {
		return item.title;
	}

	function iconButton( label, path, className ) {
		const button = el( 'button', 'iftp-btn-studio__chat-action ' + className );

		button.type = 'button';
		button.title = label;
		button.setAttribute( 'aria-label', label );
		button.innerHTML = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' + path + '</svg>';

		return button;
	}

	function syncUrl() {
		const address = new URL( window.location.href );

		if ( address.searchParams.get( 'chat' ) !== chat ) {
			address.searchParams.set( 'chat', chat );
			window.history.replaceState( null, '', address.toString() );
		}
	}

	function setHistory( open ) {
		root.classList.toggle( 'is-history-open', open );
		root.querySelectorAll( '.iftp-btn-studio__chats-toggle' ).forEach( function ( toggle ) {
			toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		} );
	}

	function renameInline( item, title ) {
		const field = el( 'input', 'iftp-btn-studio__chat-rename' );
		let done = false;

		field.type = 'text';
		field.value = item.title;
		field.maxLength = 60;
		field.setAttribute( 'aria-label', i18n.renameLabel );
		title.replaceWith( field );
		field.focus();
		field.select();

		function finish( save ) {
			if ( done ) {
				return;
			}

			done = true;

			if ( ! save || field.value.trim() === item.title ) {
				renderChats();
				return;
			}

			post( 'rename', { chat: item.id, title: field.value.trim() } ).then( function ( response ) {
				if ( response && response.success ) {
					view.chats = response.data.chats;
				} else {
					toast( errorOf( response ), true );
				}

				renderChats();
			} );
		}

		field.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				finish( true );
			} else if ( 'Escape' === event.key ) {
				event.preventDefault();
				finish( false );
			}
		} );
		field.addEventListener( 'blur', function () {
			finish( true );
		} );
	}

	function openChat( item ) {
		if ( busy || item.id === chat ) {
			setHistory( false );
			return;
		}

		// A chat about another code is another screen.
		if ( item.target !== target ) {
			window.location.href = item.url;
			return;
		}

		chat = item.id;
		view = Object.assign( {}, view, { chat: item.id, messages: [], proposal: [], pending: false } );
		setHistory( false );
		renderAll();
		post( 'open' ).then( function ( response ) {
			if ( response && response.success && response.data.chat === chat ) {
				view = response.data;
				renderAll();
				watch();
			}
		} );
		syncUrl();
	}

	function renderChats() {
		const list = view.chats || [];
		const known = list.some( function ( item ) {
			return item.id === chat;
		} );
		const days = cfg.keepDays || 0;

		chatList.textContent = '';

		// A chat that has no message yet isn't kept; it still shows, so the list says where you are.
		if ( ! known ) {
			const draftRow = el( 'li', 'iftp-btn-studio__chat-item is-current is-draft' );
			const draftOpen = el( 'span', 'iftp-btn-studio__chat-open' );

			draftOpen.appendChild( el( 'span', 'iftp-btn-studio__chat-name', i18n.newChat ) );
			draftRow.appendChild( draftOpen );
			chatList.appendChild( draftRow );
		}

		list.forEach( function ( item ) {
			const row = el( 'li', 'iftp-btn-studio__chat-item' + ( item.id === chat ? ' is-current' : '' ) );
			const open = el( 'button', 'iftp-btn-studio__chat-open' );
			const name = el( 'span', 'iftp-btn-studio__chat-name', chatName( item ) );
			const meta = el( 'span', 'iftp-btn-studio__chat-meta' );
			const actions = el( 'span', 'iftp-btn-studio__chat-actions' );
			const rename = iconButton( i18n.rename, '<path d="M4 20h4L19 9a2.1 2.1 0 0 0-3-3L5 17z"/><path d="m14.5 7.5 3 3"/>', 'iftp-btn-studio__chat-action--rename' );
			const remove = iconButton( i18n.delete, '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 12a1.5 1.5 0 0 0 1.5 1.5h7A1.5 1.5 0 0 0 17 19l1-12M9 7V4.5h6V7"/>', 'iftp-btn-studio__chat-action--delete' );

			open.type = 'button';
			open.title = chatName( item );

			if ( item.id === chat ) {
				open.setAttribute( 'aria-current', 'true' );
			}

			meta.append( el( 'span', 'iftp-btn-studio__chat-sub', item.sub ), el( 'span', 'iftp-btn-studio__chat-when', '· ' + item.when ) );
			open.append( name, meta );
			open.addEventListener( 'click', function () {
				openChat( item );
			} );
			rename.addEventListener( 'click', function () {
				renameInline( item, name );
			} );
			remove.addEventListener( 'click', function () {
				toDelete = item;
				deleteDialog.querySelector( '[data-iftp-cs-delete-name]' ).textContent = '“' + chatName( item ) + '”';
				deleteDialog.showModal();
			} );
			actions.append( rename, remove );
			row.append( open, actions );
			chatList.appendChild( row );
		} );

		if ( ! list.length ) {
			chatList.appendChild( el( 'li', 'iftp-btn-studio__chat-empty', i18n.noChats ) );
		}

		const current = list.filter( function ( item ) {
			return item.id === chat;
		} )[ 0 ];

		chatTitle.textContent = current ? chatName( current ) : i18n.newChat;
		historyFine.textContent = days ? ( 1 === days ? i18n.keptForOne : i18n.keptFor.replace( '%d', days ) ) : '';
		reset.hidden = 0 === view.messages.length && ! view.pending;
	}

	function newChat() {
		if ( busy ) {
			return;
		}

		chat = randomId();
		view = { chat: chat, target: target, pending: false, messages: [], proposal: [], chats: view.chats };
		setHistory( false );
		renderAll();
		syncUrl();
		input.focus();
	}

	/* ---- Sending */

	function setBusy( on ) {
		busy = on;
		input.disabled = on;
		sendButton.disabled = on;
		root.classList.toggle( 'is-busy', on );
	}

	function renderAll() {
		// Busy first: the Apply button is worked out from it.
		setBusy( !! view.pending );
		renderLog();
		renderIdeas();
		renderStage();
		renderChats();
	}

	// A question the server is still on: look in on it until the answer is in the chat.
	function watch() {
		window.clearInterval( pollTimer );

		if ( ! view.pending ) {
			return;
		}

		const started = Date.now();

		pollTimer = window.setInterval( function () {
			post( 'open' ).then( function ( response ) {
				if ( ! response || ! response.success || response.data.chat !== chat ) {
					return;
				}

				if ( ! response.data.pending || Date.now() - started > 300000 ) {
					window.clearInterval( pollTimer );
					view = response.data;
					renderAll();
				}
			} );
		}, 3000 );
	}

	function send( text ) {
		if ( busy || ! text ) {
			return;
		}

		view.messages.push( { role: 'user', text: text } );
		view.pending = true;
		input.value = '';
		grow();
		renderAll();
		syncUrl();

		post( 'send', { message: text } )
			.then( function ( response ) {
				if ( ! response || ! response.success ) {
					throw new Error( errorOf( response ) );
				}

				if ( response.data.chat === chat ) {
					view = response.data;
				}
			} )
			.catch( function ( error ) {
				// The browser lost the request: the server may still be answering, so look in on it.
				if ( error && 'TypeError' === error.name ) {
					view.pending = true;
					watch();
					return;
				}

				view.pending = false;
				view.messages.push( { role: 'assistant', text: error.message || i18n.sendError, error: true } );
			} )
			.finally( function () {
				renderAll();

				if ( ! view.pending ) {
					input.focus();
				}
			} );
	}

	function grow() {
		input.style.height = 'auto';
		input.style.height = Math.min( input.scrollHeight, 160 ) + 'px';
	}

	form.addEventListener( 'submit', function ( event ) {
		event.preventDefault();
		send( input.value.trim() );
	} );

	input.addEventListener( 'input', grow );
	input.addEventListener( 'keydown', function ( event ) {
		if ( 'Enter' === event.key && ! event.shiftKey && ! event.isComposing ) {
			event.preventDefault();
			form.requestSubmit();
		}
	} );

	/* ---- Apply and discard */

	apply.addEventListener( 'click', function () {
		if ( busy ) {
			return;
		}

		const label = apply.textContent;

		setBusy( true );
		apply.disabled = true;
		apply.textContent = i18n.applying;

		post( 'apply' )
			.then( function ( response ) {
				if ( ! response || ! response.success ) {
					throw new Error( errorOf( response ) );
				}

				view = response.data;

				// All saved: the chat is deleted on the server, so there is nothing to stay for.
				if ( response.data.done ) {
					leaving = true;
					window.location.href = cfg.listUrl;
					return;
				}

				toast( 1 === response.data.saved ? i18n.savedOne : fill( i18n.savedMany, response.data.saved ), false );
			} )
			.catch( function ( error ) {
				apply.textContent = label;
				toast( error.message || i18n.applyError, true );
			} )
			.finally( function () {
				if ( leaving ) {
					return;
				}

				setBusy( false );
				renderAll();
			} );
	} );

	discard.addEventListener( 'click', function () {
		post( 'discard' ).then( function ( response ) {
			if ( response && response.success ) {
				view = response.data;
				renderAll();
			}
		} );
	} );

	/* ---- Chats: new, start over, delete, rail */

	root.querySelector( '[data-iftp-cs-new]' ).addEventListener( 'click', newChat );

	reset.addEventListener( 'click', function () {
		resetDialog.showModal();
	} );

	resetDialog.addEventListener( 'click', function ( event ) {
		if ( event.target.closest( '[data-iftp-dialog-close]' ) ) {
			resetDialog.close();
		}

		if ( event.target.closest( '[data-iftp-cs-reset-confirm]' ) ) {
			resetDialog.close();
			post( 'delete' ).then( function ( response ) {
				if ( response && response.success ) {
					view.chats = response.data.chats;
				}

				newChat();
			} );
		}
	} );

	deleteDialog.addEventListener( 'click', function ( event ) {
		if ( event.target.closest( '[data-iftp-dialog-close]' ) ) {
			deleteDialog.close();
		}

		if ( ! event.target.closest( '[data-iftp-cs-delete-confirm]' ) || ! toDelete ) {
			return;
		}

		const gone = toDelete;

		deleteDialog.close();
		post( 'delete', { chat: gone.id } ).then( function ( response ) {
			if ( ! response || ! response.success ) {
				toast( errorOf( response ), true );
				return;
			}

			view.chats = response.data.chats;

			if ( gone.id === chat ) {
				newChat();
			} else {
				renderChats();
			}
		} );
	} );

	function setCollapsed( folded ) {
		root.classList.toggle( 'is-rail-collapsed', folded );
		collapse.setAttribute( 'aria-expanded', folded ? 'false' : 'true' );
		collapse.setAttribute( 'aria-label', folded ? i18n.expandChats : i18n.collapseChats );

		try {
			window.localStorage.setItem( 'iftpBtnChatsFolded', folded ? '1' : '0' );
		} catch ( e ) {}
	}

	collapse.addEventListener( 'click', function () {
		setCollapsed( ! root.classList.contains( 'is-rail-collapsed' ) );
	} );

	try {
		setCollapsed( '1' === window.localStorage.getItem( 'iftpBtnChatsFolded' ) );
	} catch ( e ) {}

	root.querySelectorAll( '[data-iftp-cs-history-toggle]' ).forEach( function ( toggle ) {
		toggle.addEventListener( 'click', function () {
			setHistory( ! root.classList.contains( 'is-history-open' ) );
		} );
	} );

	rail.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' === event.key && root.classList.contains( 'is-history-open' ) ) {
			setHistory( false );
		}
	} );

	// The same site-wide model choice as the button studio and Configuration › AI.
	if ( model ) {
		model.addEventListener( 'change', function () {
			const parts = model.value.split( '|' );

			model.disabled = true;
			post( 'model', { provider: parts[ 0 ], model: parts.slice( 1 ).join( '|' ) }, 'iftp_btn_ai_model' )
				.then( function ( response ) {
					const ok = response && response.success;

					toast( ok ? i18n.modelSaved : ( response && response.data && response.data.message ) || i18n.modelError, ! ok );
				} )
				.catch( function () {
					toast( i18n.modelError, true );
				} )
				.finally( function () {
					model.disabled = false;
				} );
		} );
	}

	renderAll();
	watch();
	syncUrl();
	input.focus();
}() );
