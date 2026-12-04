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

					card.classList.toggle( 'iftp-btn-bcard--off', ! wanted || ended );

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

	const list = document.querySelector( '[data-iftp-ticketlist]' );
	/* ---------------------------------------------------------------- The list: search, filter, sort, pages, select */

	const toolbar = document.querySelector( '[data-iftp-ctoolbar]' );
	const cards = list ? Array.prototype.slice.call( list.querySelectorAll( '[data-iftp-code-card]' ) ) : [];
	const views = document.querySelectorAll( '[data-iftp-ticket-view]' );
	const storeKey = 'iftpBtnCodesList';
	const defaultSize = 12;
	let filter = 'all';
	let perPage = defaultSize;
	let page = 1;
	let batching = false;

	function remembered() {
		try {
			return JSON.parse( window.localStorage.getItem( storeKey ) ) || {};
		} catch ( e ) {
			return {};
		}
	}

	function remember( key, value ) {
		try {
			const saved = remembered();

			saved[ key ] = value;
			window.localStorage.setItem( storeKey, JSON.stringify( saved ) );
		} catch ( e ) {}
	}

	function showView( view ) {
		if ( ! list ) {
			return;
		}

		list.classList.toggle( 'iftp-btn-bcards--list', view === 'list' );
		views.forEach( function ( option ) {
			option.setAttribute( 'aria-pressed', option.dataset.iftpTicketView === view ? 'true' : 'false' );
		} );
	}

	const num = function ( card, key ) {
		return parseFloat( card.dataset[ key ] ) || 0;
	};
	// A code with no date goes last when sorting by one.
	const day = function ( card, key ) {
		return num( card, key ) || Number.MAX_SAFE_INTEGER;
	};
	const byOrder = function ( a, b ) {
		return num( b, 'order' ) - num( a, 'order' );
	};
	const sorts = {
		newest: byOrder,
		oldest: function ( a, b ) {
			return num( a, 'order' ) - num( b, 'order' );
		},
		name: function ( a, b ) {
			// Unnamed codes go last.
			return ( ! a.dataset.name - ! b.dataset.name ) || a.dataset.name.localeCompare( b.dataset.name );
		},
		code: function ( a, b ) {
			return a.dataset.code.localeCompare( b.dataset.code );
		},
		biggest: function ( a, b ) {
			return num( b, 'value' ) - num( a, 'value' );
		},
		smallest: function ( a, b ) {
			return num( a, 'value' ) - num( b, 'value' );
		},
		ending: function ( a, b ) {
			return day( a, 'ends' ) - day( b, 'ends' );
		},
		starting: function ( a, b ) {
			return day( a, 'starts' ) - day( b, 'starts' );
		},
		used: function ( a, b ) {
			return num( b, 'used' ) - num( a, 'used' );
		},
	};

	const newTile = list ? list.querySelector( '[data-iftp-bcard-new]' ) : null;

	function applySort( key ) {
		const by = sorts[ key ] || byOrder;

		cards.slice().sort( function ( a, b ) {
			return by( a, b ) || byOrder( a, b );
		} ).forEach( function ( card ) {
			// The "new code" tile stays last.
			list.insertBefore( card, newTile );
		} );
	}

	function states( card ) {
		const ended = card.dataset.ended === '1';
		const usedUp = card.dataset.usedup === '1';
		const active = card.dataset.active === '1';

		return { all: true, on: active && ! ended && ! usedUp, off: ! active, ended: ended, used_up: usedUp };
	}

	function updateCounts() {
		const counts = { all: 0, on: 0, off: 0, ended: 0, used_up: 0 };

		cards.forEach( function ( card ) {
			const now = states( card );

			Object.keys( counts ).forEach( function ( key ) {
				counts[ key ] += now[ key ] ? 1 : 0;
			} );
		} );

		Object.keys( counts ).forEach( function ( key ) {
			const badge = document.querySelector( '[data-iftp-cfilter-count="' + key + '"]' );

			if ( badge ) {
				badge.textContent = counts[ key ].toLocaleString();
			}
		} );
	}

	const searchBox = toolbar ? toolbar.querySelector( '[data-iftp-csearch]' ) : null;
	const typeSelect = toolbar ? toolbar.querySelector( '[data-iftp-ctype]' ) : null;
	const sortSelect = toolbar ? toolbar.querySelector( '[data-iftp-csort]' ) : null;
	const sizeSelect = toolbar ? toolbar.querySelector( '[data-iftp-csize]' ) : null;
	const sizeCustom = toolbar ? toolbar.querySelector( '[data-iftp-csize-custom]' ) : null;
	const batchToggle = document.querySelector( '[data-iftp-cbatch-toggle]' );
	const batchBar = document.querySelector( '[data-iftp-cbatch]' );
	const batchDialog = document.querySelector( '[data-iftp-cbatch-dialog]' );

	function applyFilter( keepPage ) {
		const term = searchBox.value.trim().toLowerCase().normalize( 'NFD' ).replace( /[̀-ͯ]/g, '' );
		const type = typeSelect.value;
		const matches = [];

		cards.forEach( function ( card ) {
			const visible = states( card )[ filter ] && ( ! type || card.dataset.type === type ) && ( ! term || card.dataset.search.indexOf( term ) !== -1 );

			card.hidden = true;
			// Told apart from a card that is only on another page: the pick of the first survives paging.
			card.iftpOutOfFilter = ! visible;

			if ( visible ) {
				matches.push( card );
			}
		} );

		// The "new code" tile takes a place on every page, so a page shows one code less while it is there.
		const tileShown = newTile && filter === 'all' && term === '' && type === '';
		const size = tileShown ? Math.max( 1, perPage - 1 ) : perPage;
		const pages = Math.max( 1, Math.ceil( matches.length / size ) );

		page = keepPage === true ? Math.min( page, pages ) : 1;
		matches.slice( ( page - 1 ) * size, page * size ).forEach( function ( card ) {
			card.hidden = false;
		} );

		document.querySelector( '[data-iftp-bnone]' ).hidden = matches.length > 0;

		// The tile that makes a new code is for the whole list, not for a search or a filter.
		if ( newTile ) {
			newTile.hidden = ! tileShown;
		}

		const pager = document.querySelector( '[data-iftp-bpager]' );
		const status = pager.querySelector( '[data-iftp-bpager-status]' );

		pager.hidden = pages < 2;
		status.textContent = status.dataset.template.replace( '%1$s', page ).replace( '%2$s', pages );
		pager.querySelector( '[data-iftp-bpage="prev"]' ).disabled = page <= 1;
		pager.querySelector( '[data-iftp-bpage="next"]' ).disabled = page >= pages;

		syncBatch();
	}

	function setSize( size ) {
		const count = Math.min( 200, Math.max( 1, parseInt( size, 10 ) || defaultSize ) );

		perPage = count;

		return count;
	}

	function syncDropdown( select ) {
		if ( select.iftpDropdown ) {
			select.iftpDropdown.sync();
		}
	}

	/* Select mode */

	function picked() {
		return cards.filter( function ( card ) {
			return card.classList.contains( 'is-selected' );
		} );
	}

	function setPicked( card, on ) {
		card.classList.toggle( 'is-selected', on );
		card.setAttribute( 'aria-checked', on ? 'true' : 'false' );
		syncBatch();
	}

	// A card the filter rules out can't stay picked, or Apply would reach codes nobody can see. One that is just on another
	// page stays picked, so a selection can be built up across the pages.
	function syncBatch() {
		if ( ! batchBar ) {
			return;
		}

		cards.forEach( function ( card ) {
			if ( card.iftpOutOfFilter && card.classList.contains( 'is-selected' ) ) {
				card.classList.remove( 'is-selected' );
				card.setAttribute( 'aria-checked', 'false' );
			}
		} );

		const count = picked().length;
		const words = data.i18n;

		batchBar.querySelector( '[data-iftp-cbatch-count]' ).textContent = count === 0 ? words.pick_none : ( count === 1 ? words.pick_one : words.pick_many.replace( '%s', count ) );
		batchBar.querySelector( '[data-iftp-cbatch-apply]' ).disabled = count === 0 || ! batchBar.querySelector( '[data-iftp-cbatch-op]' ).value;
	}

	function setBatching( on ) {
		batching = on;
		list.classList.toggle( 'iftp-btn-bcards--batch', on );
		batchBar.hidden = ! on;
		batchToggle.setAttribute( 'aria-pressed', on ? 'true' : 'false' );

		cards.forEach( function ( card ) {
			if ( on ) {
				card.setAttribute( 'role', 'checkbox' );
				card.setAttribute( 'aria-checked', 'false' );
				card.tabIndex = 0;
			} else {
				card.classList.remove( 'is-selected' );
				card.removeAttribute( 'role' );
				card.removeAttribute( 'aria-checked' );
				card.removeAttribute( 'tabindex' );
			}
		} );

		syncBatch();
	}

	function applyBatch( op, ids ) {
		const apply = batchBar.querySelector( '[data-iftp-cbatch-apply]' );
		const body = new window.FormData();

		body.append( 'action', data.batch.action );
		body.append( '_ajax_nonce', data.batch.nonce );
		body.append( 'op', op );
		ids.forEach( function ( id ) {
			body.append( 'ids[]', id );
		} );
		apply.disabled = true;

		window.fetch( data.url, { method: 'POST', credentials: 'same-origin', body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( result ) {
				if ( ! result || ! result.success ) {
					throw new Error( ( result && result.data && result.data.message ) || data.i18n.error );
				}

				window.location.href = result.data.url;
			} )
			.catch( function ( error ) {
				toast( error.message || data.i18n.error, true );
				syncBatch();
			} );
	}

	if ( toolbar && cards.length ) {
		const saved = remembered();

		toolbar.hidden = false;

		searchBox.addEventListener( 'input', function () {
			applyFilter();
		} );
		typeSelect.addEventListener( 'change', function () {
			applyFilter();
		} );
		sortSelect.addEventListener( 'change', function () {
			applySort( sortSelect.value );
			applyFilter();
			remember( 'sort', sortSelect.value );
		} );

		toolbar.querySelectorAll( '[data-iftp-cfilter]' ).forEach( function ( option ) {
			option.addEventListener( 'click', function () {
				filter = option.dataset.iftpCfilter;
				toolbar.querySelectorAll( '[data-iftp-cfilter]' ).forEach( function ( other ) {
					other.setAttribute( 'aria-pressed', other === option ? 'true' : 'false' );
				} );
				applyFilter();
			} );
		} );

		document.querySelectorAll( '[data-iftp-bpage]' ).forEach( function ( step ) {
			step.addEventListener( 'click', function () {
				page += step.dataset.iftpBpage === 'next' ? 1 : -1;
				applyFilter( true );
				list.scrollIntoView( { block: 'start', behavior: 'smooth' } );
			} );
		} );

		const presets = Array.prototype.map.call( sizeSelect.options, function ( option ) {
			return option.value;
		} );
		const showSize = function ( custom ) {
			sizeCustom.hidden = ! custom;
			syncDropdown( sizeSelect );
		};

		sizeSelect.addEventListener( 'change', function () {
			const custom = sizeSelect.value === 'custom';

			showSize( custom );

			if ( custom ) {
				sizeCustom.value = setSize( sizeCustom.value || perPage );
				sizeCustom.focus();
				remember( 'size', sizeCustom.value );
			} else {
				setSize( sizeSelect.value );
				remember( 'size', sizeSelect.value );
			}

			applyFilter();
		} );
		sizeCustom.addEventListener( 'input', function () {
			if ( sizeCustom.value === '' ) {
				return;
			}

			setSize( sizeCustom.value );
			remember( 'size', String( perPage ) );
			applyFilter();
		} );
		sizeCustom.addEventListener( 'blur', function () {
			sizeCustom.value = perPage;
		} );

		if ( saved.size ) {
			const wanted = String( setSize( saved.size ) );

			if ( presets.indexOf( wanted ) !== -1 ) {
				sizeSelect.value = wanted;
			} else {
				sizeSelect.value = 'custom';
				sizeCustom.value = wanted;
			}

			showSize( sizeSelect.value === 'custom' );
		}

		views.forEach( function ( option ) {
			option.addEventListener( 'click', function () {
				showView( option.dataset.iftpTicketView );
				remember( 'view', option.dataset.iftpTicketView );
			} );
		} );

		if ( saved.sort && sortSelect.querySelector( 'option[value="' + saved.sort + '"]' ) ) {
			sortSelect.value = saved.sort;
			syncDropdown( sortSelect );
		}

		showView( saved.view === 'list' ? 'list' : 'grid' );
		applySort( sortSelect.value );
		applyFilter();

		/* Select mode wiring */

		const opSelect = batchBar.querySelector( '[data-iftp-cbatch-op]' );

		batchToggle.addEventListener( 'click', function () {
			setBatching( ! batching );
		} );
		batchBar.querySelector( '[data-iftp-cbatch-done]' ).addEventListener( 'click', function () {
			setBatching( false );
		} );
		batchBar.querySelector( '[data-iftp-cbatch-clear]' ).addEventListener( 'click', function () {
			cards.forEach( function ( card ) {
				setPicked( card, false );
			} );
		} );
		batchBar.querySelector( '[data-iftp-cbatch-all]' ).addEventListener( 'click', function () {
			cards.forEach( function ( card ) {
				setPicked( card, ! card.hidden );
			} );
		} );
		opSelect.addEventListener( 'change', syncBatch );

		batchBar.querySelector( '[data-iftp-cbatch-apply]' ).addEventListener( 'click', function () {
			const ids = picked().map( function ( card ) {
				return card.dataset.id;
			} );

			if ( ! ids.length || ! opSelect.value ) {
				toast( data.i18n.none, true );

				return;
			}

			if ( opSelect.value === 'delete' && typeof batchDialog.showModal === 'function' ) {
				batchDialog.querySelector( '[data-iftp-cbatch-title]' ).textContent = ids.length === 1 ? data.i18n.delete_one : data.i18n.delete_ask.replace( '%s', ids.length );
				batchDialog.showModal();

				return;
			}

			applyBatch( opSelect.value, ids );
		} );

		batchDialog.querySelector( '[data-iftp-cbatch-cancel]' ).addEventListener( 'click', function () {
			batchDialog.close();
		} );
		batchDialog.querySelector( '[data-iftp-cbatch-confirm]' ).addEventListener( 'click', function () {
			batchDialog.close();
			applyBatch( 'delete', picked().map( function ( card ) {
				return card.dataset.id;
			} ) );
		} );

		// In select mode a click anywhere on a code picks it, so its switch, copy chip and links don't fire.
		list.addEventListener(
			'click',
			function ( event ) {
				const card = batching ? event.target.closest( '[data-iftp-code-card]' ) : null;

				if ( ! card ) {
					return;
				}

				event.preventDefault();
				event.stopPropagation();
				setPicked( card, ! card.classList.contains( 'is-selected' ) );
			},
			true
		);

		list.addEventListener( 'keydown', function ( event ) {
			if ( batching && event.target.matches( '[data-iftp-code-card]' ) && ( event.key === ' ' || event.key === 'Enter' ) ) {
				event.preventDefault();
				setPicked( event.target, ! event.target.classList.contains( 'is-selected' ) );
			}
		} );

		document.addEventListener( 'keydown', function ( event ) {
			if ( batching && event.key === 'Escape' && ! batchDialog.open ) {
				setBatching( false );
			}
		} );

		// The switch on a card changes what the filters and counts say.
		window.iftpBtnCodesList = {
			refresh: function () {
				updateCounts();
				applyFilter( true );
			},
		};
	}

	// The "…" menu on a card closes when you click elsewhere or press Escape, and only one is open at a time.
	document.addEventListener( 'click', function ( event ) {
		document.querySelectorAll( '[data-iftp-more][open]' ).forEach( function ( menu ) {
			if ( ! menu.contains( event.target ) || event.target.closest( '.iftp-btn-more__item' ) ) {
				menu.open = false;
			}
		} );
	} );
	document.addEventListener( 'keydown', function ( event ) {
		if ( event.key === 'Escape' ) {
			document.querySelectorAll( '[data-iftp-more][open]' ).forEach( function ( menu ) {
				menu.open = false;
			} );
		}
	} );

	// The cards arrive in their server order; they show once the saved sort, filter and page are on them.
	if ( list ) {
		list.classList.add( 'is-ready' );
	}

	// The add / edit popup opens by itself when the URL asks for it, and closing it goes back to the plain list.
	const dialog = document.querySelector( '[data-iftp-code-dialog]' );

	if ( dialog && typeof dialog.showModal === 'function' ) {
		const back = function () {
			try {
				window.history.replaceState( null, '', dialog.dataset.iftpCloseUrl );
			} catch ( e ) {}
		};

		dialog.addEventListener( 'close', back );
		dialog.querySelector( '[data-iftp-code-cancel]' ).addEventListener( 'click', function ( event ) {
			event.preventDefault();
			dialog.close();
		} );
		dialog.addEventListener( 'click', function ( event ) {
			// A click on the dimmed backdrop is a click on the dialog itself, outside its box.
			const box = dialog.getBoundingClientRect();
			const outside = event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom;

			if ( event.target === dialog && outside ) {
				dialog.close();
			}
		} );
		dialog.showModal();
	}
}() );
