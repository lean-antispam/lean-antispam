/**
 * Admin feedback without a page reload (docs/ADMIN-TOAST-PLAN.md, ADR-263).
 *
 * Progressive enhancement: every form works with JavaScript off. When it is on, a form marked
 * `data-las-ajax` posts over `fetch`, swaps `.las-wrap` with the answer, and says what happened in a
 * toast. The outcome is still the server's query flag — this file invents no second contract.
 */
( function () {
	'use strict';

	var config = window.lasAdmin || {};
	var i18n = config.i18n || {};
	var TOAST_MS = 4000;

	function t( key ) {
		return typeof i18n[ key ] === 'string' ? i18n[ key ] : key;
	}

	if ( ! window.fetch || ! window.FormData || ! window.DOMParser || ! window.URL || ! document.querySelector ) {
		return;
	}

	var wrap = document.querySelector( '.las-wrap' );

	if ( ! wrap ) {
		return;
	}

	/* ------------------------------------------------------------------ toasts */

	var toasts = document.createElement( 'div' );
	toasts.className = 'las-toasts';
	toasts.setAttribute( 'role', 'status' );
	toasts.setAttribute( 'aria-live', 'polite' );
	document.body.appendChild( toasts );

	function dismiss( node ) {
		if ( node && node.parentNode ) {
			node.parentNode.removeChild( node );
		}
	}

	function toast( text, kind ) {
		var node = document.createElement( 'div' );
		node.className = 'las-toast las-toast--' + ( 'err' === kind ? 'err' : 'ok' );

		var label = document.createElement( 'span' );
		label.className = 'las-toast__text';
		label.textContent = text;

		var close = document.createElement( 'button' );
		close.type = 'button';
		close.className = 'las-toast__close';
		close.setAttribute( 'aria-label', t( 'toast.close' ) );
		close.textContent = '×';

		node.appendChild( label );
		node.appendChild( close );

		var timer = window.setTimeout( function () {
			dismiss( node );
		}, TOAST_MS );

		function pause() {
			window.clearTimeout( timer );
		}

		function resume() {
			window.clearTimeout( timer );
			timer = window.setTimeout( function () {
				dismiss( node );
			}, TOAST_MS );
		}

		node.addEventListener( 'mouseenter', pause );
		node.addEventListener( 'mouseleave', resume );
		node.addEventListener( 'focusin', pause );
		node.addEventListener( 'focusout', resume );
		close.addEventListener( 'click', function () {
			window.clearTimeout( timer );
			dismiss( node );
		} );

		toasts.appendChild( node );
	}

	/* ------------------------------------------------------------------- modal */

	var modal = null;
	var modalResolver = null;

	function buildModal() {
		var dialog = document.createElement( 'dialog' );
		dialog.className = 'las-modal';
		dialog.setAttribute( 'aria-labelledby', 'las-modal-title' );
		dialog.setAttribute( 'aria-describedby', 'las-modal-text' );

		var title = document.createElement( 'h2' );
		title.className = 'las-modal__title';
		title.id = 'las-modal-title';

		var text = document.createElement( 'p' );
		text.className = 'las-modal__text';
		text.id = 'las-modal-text';

		var arg = document.createElement( 'p' );
		arg.className = 'las-modal__arg';
		arg.id = 'las-modal-arg';
		arg.hidden = true;

		var actions = document.createElement( 'div' );
		actions.className = 'las-modal__actions';

		var cancel = document.createElement( 'button' );
		cancel.type = 'button';
		cancel.className = 'button las-modal__cancel';

		var ok = document.createElement( 'button' );
		ok.type = 'button';
		ok.className = 'button button-primary las-modal__ok';
		ok.setAttribute( 'aria-describedby', 'las-modal-text' );

		actions.appendChild( cancel );
		actions.appendChild( ok );
		dialog.appendChild( title );
		dialog.appendChild( text );
		dialog.appendChild( arg );
		dialog.appendChild( actions );
		document.body.appendChild( dialog );

		cancel.addEventListener( 'click', function () {
			settleModal( false );
		} );
		ok.addEventListener( 'click', function () {
			settleModal( true );
		} );
		dialog.addEventListener( 'click', function ( event ) {
			if ( event.target === dialog ) {
				settleModal( false );
			}
		} );
		dialog.addEventListener( 'close', function () {
			if ( null !== modalResolver ) {
				settleModal( false );
			}
		} );

		modal = { dialog: dialog, title: title, text: text, arg: arg, cancel: cancel, ok: ok };
	}

	function settleModal( confirmed ) {
		var resolver = modalResolver;
		modalResolver = null;

		if ( null !== resolver ) {
			resolver( confirmed );
		}

		if ( modal && modal.dialog.open ) {
			modal.dialog.close();
		}
	}

	function askConfirm( key, arg ) {
		if ( ! ( 'HTMLDialogElement' in window ) || ! modal || typeof modal.dialog.showModal !== 'function' ) {
			return Promise.resolve( window.confirm( t( key ) + ( arg ? ' ' + arg : '' ) ) );
		}

		return new Promise( function ( resolve ) {
			modalResolver = resolve;
			modal.title.textContent = t( 'modal.delete.title' );
			modal.text.textContent = t( key );
			modal.arg.textContent = arg || '';
			modal.arg.hidden = ! arg;
			modal.cancel.textContent = t( 'modal.cancel' );
			modal.ok.textContent = t( 'modal.delete.ok' );
			modal.dialog.showModal();
			modal.cancel.focus();
		} );
	}

	/* --------------------------------------------------------------- swap + focus */

	function swap( html, url, flag, ok ) {
		var parsed = new DOMParser().parseFromString( html, 'text/html' );
		var fresh = parsed.querySelector( '.las-wrap' );

		if ( ! fresh ) {
			return ok;
		}

		// The server's own error notice is a refusal the flag does not always carry (an invalid key
		// still redirects with `settings-updated=true`): believe the notice, not the query string.
		if ( fresh.querySelector( '.notice-error' ) ) {
			ok = false;
		}

		// One message, not two: on success the toast replaces the server notice.
		if ( ok ) {
			Array.prototype.forEach.call(
				fresh.querySelectorAll( '.notice-success, .notice-error' ),
				function ( notice ) {
					dismiss( notice );
				}
			);
		}

		// Admin notices sit outside `.las-wrap`; a full reload would show the fresh set, so the AJAX
		// path swaps them too (the licence-state banner lives there).
		var currentBody = document.querySelector( '#wpbody-content' );
		var freshBody = parsed.querySelector( '#wpbody-content' );
		var noticeSelector = '#wpbody-content > .notice, #wpbody-content > .updated, #wpbody-content > .error';

		if ( currentBody && freshBody ) {
			Array.prototype.forEach.call( document.querySelectorAll( noticeSelector ), function ( notice ) {
				dismiss( notice );
			} );

			Array.prototype.forEach.call( freshBody.querySelectorAll( ':scope > .notice, :scope > .updated, :scope > .error' ), function ( notice ) {
				currentBody.insertBefore( document.adoptNode( notice ), wrap );
			} );
		}

		while ( wrap.firstChild ) {
			wrap.removeChild( wrap.firstChild );
		}

		while ( fresh.firstChild ) {
			wrap.appendChild( document.adoptNode( fresh.firstChild ) );
		}

		if ( flag ) {
			url.searchParams.delete( flag );
		}

		window.history.replaceState( null, '', url.pathname + url.search + url.hash );

		return ok;
	}

	function sameButton( submitter ) {
		if ( ! submitter ) {
			return null;
		}

		if ( submitter.id ) {
			var byId = document.getElementById( submitter.id );

			if ( byId ) {
				return byId;
			}
		}

		var name = submitter.getAttribute( 'name' ) || '';
		var value = submitter.getAttribute( 'value' ) || '';
		var label = ( submitter.textContent || '' ).trim();
		var buttons = document.querySelectorAll( 'button[type="submit"], input[type="submit"]' );

		for ( var i = 0; i < buttons.length; i++ ) {
			var candidate = buttons[ i ];

			if (
				( candidate.getAttribute( 'name' ) || '' ) === name &&
				( candidate.getAttribute( 'value' ) || '' ) === value &&
				( candidate.textContent || '' ).trim() === label
			) {
				return candidate;
			}
		}

		return null;
	}

	function focusAfter( submitter ) {
		var target = sameButton( submitter );

		if ( ! target ) {
			target = wrap.querySelector( 'h1' );
		}

		if ( ! target ) {
			return;
		}

		if ( 'h1' === target.tagName.toLowerCase() ) {
			target.setAttribute( 'tabindex', '-1' );
		}

		target.focus( { preventScroll: true } );
	}

	/* -------------------------------------------------------------------- send */

	function attr( name, form, submitter ) {
		if ( submitter && submitter.hasAttribute && submitter.hasAttribute( name ) ) {
			return submitter.getAttribute( name );
		}

		return form.getAttribute( name );
	}

	function release( form, submitter, busy ) {
		form.removeAttribute( 'data-las-busy' );

		if ( submitter ) {
			submitter.disabled = false;
			submitter.removeAttribute( 'aria-busy' );
		}

		if ( busy ) {
			busy.disabled = false;
			busy.removeAttribute( 'aria-busy' );
		}
	}

	function send( form, submitter, trigger ) {
		var okKey = attr( 'data-las-ok', form, submitter ) || 'toast.saved';
		var errKey = attr( 'data-las-error', form, submitter ) || 'toast.error';
		var flag = attr( 'data-las-flag', form, submitter );
		var expected = attr( 'data-las-value', form, submitter );
		var body = new FormData( form );

		if ( submitter && submitter.name ) {
			body.append( submitter.name, submitter.value );
		}

		form.setAttribute( 'data-las-busy', '1' );

		if ( submitter ) {
			submitter.disabled = true;
			submitter.setAttribute( 'aria-busy', 'true' );
		}

		// `form.action` is shadowed by the `<input name="action">` every admin-post form carries, so
		// read the attribute — the one value that is really the endpoint.
		var endpoint = form.getAttribute( 'action' ) || window.location.href;

		window
			.fetch( endpoint, {
				method: 'POST',
				body: body,
				credentials: 'same-origin',
				headers: { 'X-Requested-With': 'XMLHttpRequest' },
			} )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'HTTP ' + response.status );
				}

				return response.text().then( function ( html ) {
					return { response: response, html: html };
				} );
			} )
			.then( function ( result ) {
				var url = new URL( result.response.url, window.location.href );
				var value = null !== flag && '' !== flag ? url.searchParams.get( flag ) : null;
				var ok = null === flag || '' === flag
					? true
					: null !== value && ( null === expected || '' === expected || value === expected );

				release( form, submitter, trigger );
				ok = swap( result.html, url, flag, ok );

				if ( ok ) {
					var text = t( okKey );

					if ( null !== value && -1 !== text.indexOf( '%count%' ) ) {
						text = text.replace( '%count%', value );
					}

					toast( text, 'ok' );
				} else {
					toast( t( errKey ), 'err' );
				}

				focusAfter( submitter );
			} )
			.catch( function () {
				release( form, submitter, trigger );
				toast( t( errKey ), 'err' );
				focusAfter( submitter );
			} );
	}

	/* ------------------------------------------------------------------ wiring */

	buildModal();

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;

		if ( ! form || ! form.matches || ! form.matches( 'form[data-las-ajax]' ) ) {
			return;
		}

		event.preventDefault();

		if ( '1' === form.getAttribute( 'data-las-busy' ) ) {
			return;
		}

		var submitter = event.submitter || null;
		var trigger = submitter || document.activeElement;
		var confirmKey = attr( 'data-las-confirm', form, submitter );

		if ( ! confirmKey ) {
			send( form, submitter, trigger );
			return;
		}

		askConfirm( confirmKey, attr( 'data-las-confirm-arg', form, submitter ) ).then( function ( confirmed ) {
			if ( ! confirmed ) {
				if ( submitter && submitter.focus ) {
					submitter.focus();
				}

				return;
			}

			send( form, submitter, trigger );
		} );
	} );
}() );
