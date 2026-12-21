/**
 * "AI translation" settings page.
 *
 * 1. Shows only the key/model rows of the selected provider (without JS all rows stay visible).
 * 2. Turns each model text input into a dropdown with price and quality hints.
 *
 * All server text is inserted through textContent / createElement, never innerHTML.
 */
( function () {
	'use strict';

	/*
	 * Provider switch: rows carry data-provider-block="openai deepseek" (a space-separated
	 * list of providers they belong to). Rows without the attribute are always visible.
	 */
	var radios = document.querySelectorAll( 'input[name="provider"][type="radio"]' );
	var blocks = document.querySelectorAll( '[data-provider-block]' );

	/**
	 * Hides the rows that do not belong to the selected provider.
	 */
	function selectedProvider() {
		var current = '';

		Array.prototype.forEach.call( radios, function ( radio ) {
			if ( radio.checked ) {
				current = radio.value;
			}
		} );

		return current;
	}

	function syncBlocks() {
		var current = selectedProvider();

		if ( '' === current ) {
			return;
		}

		// Accent colour of the page (Save button) and the selected-card fallback for browsers without :has().
		var page = document.querySelector( '.lingocanvas-ai' );

		if ( page ) {
			page.className = page.className.replace( /\bmlp-accent-\S+/g, '' ).replace( /\s+$/, '' ) + ' mlp-accent-' + current;
		}

		Array.prototype.forEach.call( radios, function ( radio ) {
			var card = radio.closest ? radio.closest( '.mlp-card' ) : null;

			if ( card ) {
				card.classList.toggle( 'is-selected', radio.checked );
			}
		} );

		Array.prototype.forEach.call( blocks, function ( block ) {
			var providers = ( block.getAttribute( 'data-provider-block' ) || '' ).split( /\s+/ );

			block.style.display = -1 === providers.indexOf( current ) ? 'none' : '';
		} );
	}

	Array.prototype.forEach.call( radios, function ( radio ) {
		radio.addEventListener( 'change', syncBlocks );
	} );
	syncBlocks();

	/*
	 * Model dropdowns. The text input stays in the form and always holds the value that is
	 * submitted; the dropdown only writes into it. Without the script, or when the list
	 * cannot be loaded at all, the plain input works.
	 */
	var cfg = window.lingocanvasAiSettings;

	if ( ! cfg ) {
		return;
	}

	var i18n = cfg.i18n || {};

	/*
	 * "Show key" buttons. The saved key is never in the page. With a typed value the button only
	 * toggles masking of the field. With an empty field the saved key is requested from the REST
	 * route (database keys only) and shown in a separate read-only, unnamed element, never in the
	 * submitted input: a stale tab must not be able to save a rotated or deleted key back.
	 */
	Array.prototype.forEach.call( document.querySelectorAll( '.mlp-key-toggle[data-target]' ), function ( button ) {
		var input = document.getElementById( button.getAttribute( 'data-target' ) );
		var note = button.parentNode.parentNode.querySelector( '.mlp-key-note' );
		var icon = button.querySelector( '.dashicons' );
		var label = button.querySelector( '.screen-reader-text' );
		var reveal = null;
		var copy = null;
		var chip = null;

		if ( ! input ) {
			return;
		}

		/**
		 * Hides the separate key element, if any.
		 */
		function hideReveal() {
			if ( reveal ) {
				reveal.hidden = true;
				reveal.textContent = '';
			}

			if ( copy ) {
				copy.hidden = true;
			}

			if ( chip ) {
				chip.hidden = true;
			}
		}

		/**
		 * Shows the fetched key in a read-only element next to the field (textContent only).
		 *
		 * @param {string} key Saved key.
		 */
		function showReveal( key ) {
			if ( ! reveal ) {
				var lock = document.createElement( 'span' );

				chip = document.createElement( 'div' );
				chip.className = 'mlp-key-chip';
				lock.className = 'dashicons dashicons-lock';
				lock.setAttribute( 'aria-hidden', 'true' );
				reveal = document.createElement( 'code' );
				reveal.className = 'mlp-key-reveal';
				copy = document.createElement( 'button' );
				copy.type = 'button';
				copy.className = 'button mlp-key-copy';
				copy.textContent = i18n.copyKey || 'Copy';
				copy.addEventListener( 'click', function () {
					if ( window.navigator && window.navigator.clipboard && reveal ) {
						window.navigator.clipboard.writeText( reveal.textContent ).then( function () {
							setNote( i18n.copied || 'Copied' );
						}, function () {
							setNote( i18n.keyError || 'Error' );
						} );
					}
				} );
				chip.appendChild( lock );
				chip.appendChild( reveal );
				chip.appendChild( copy );
				// The chip sits on its own line right after the input group.
				button.parentNode.parentNode.insertBefore( chip, button.parentNode.nextSibling );
			}

			chip.hidden = false;
			reveal.textContent = key;
			reveal.hidden = false;
			copy.hidden = false;
		}

		function setNote( text ) {
			if ( note ) {
				note.textContent = text || '';
			}
		}

		function setShown( shown ) {
			input.classList.toggle( 'mlp-secret', ! shown );
			button.setAttribute( 'aria-pressed', shown ? 'true' : 'false' );

			if ( icon ) {
				icon.className = 'dashicons ' + ( shown ? 'dashicons-hidden' : 'dashicons-visibility' );
			}

			if ( label ) {
				label.textContent = shown ? ( i18n.hideKey || 'Hide key' ) : ( i18n.showKey || 'Show key' );
			}
		}

		button.addEventListener( 'click', function () {
			var shown = 'true' === button.getAttribute( 'aria-pressed' );

			if ( shown ) {
				setShown( false );
				hideReveal();
				setNote( '' );

				return;
			}

			setNote( '' );

			if ( '' !== input.value || ! cfg.keyUrl ) {
				setShown( true );

				return;
			}

			button.disabled = true;

			window.fetch( cfg.keyUrl + ( -1 === cfg.keyUrl.indexOf( '?' ) ? '?' : '&' ) + 'provider=' + encodeURIComponent( button.getAttribute( 'data-provider' ) ), {
				credentials: 'same-origin',
				cache: 'no-store',
				headers: { 'X-WP-Nonce': cfg.nonce }
			} ).then( function ( response ) {
				return response.json().then( function ( data ) {
					return { ok: response.ok, data: data };
				} );
			} ).then( function ( result ) {
				button.disabled = false;

				if ( ! result.ok || ! result.data ) {
					setNote( i18n.keyError || 'Error' );

					return;
				}

				// Never written into the submitted input.
				if ( 'string' === typeof result.data.key && '' !== result.data.key ) {
					showReveal( result.data.key );
				}

				setNote( 'string' === typeof result.data.note ? result.data.note : '' );
				setShown( true );
			} ).catch( function () {
				button.disabled = false;
				setNote( i18n.keyError || 'Error' );
			} );
		} );
	} );
	var CUSTOM = '__custom__';
	var PRICE = { 1: '$', 2: '$$', 3: '$$$' };

	/**
	 * Builds the dropdown for one model field.
	 *
	 * @param {HTMLElement} wrap Element .mlp-model-field with data-provider.
	 */
	function enhance( wrap ) {
		var input = wrap.querySelector( 'input[type="text"]' );
		var provider = wrap.getAttribute( 'data-provider' );

		// A model fixed by a wp-config.php constant stays a read-only input.
		if ( ! input || ! provider || '1' === wrap.getAttribute( 'data-locked' ) ) {
			return;
		}

		var saved = input.value;
		// Text of the "use the default model" option (environment value or built-in default).
		var defaultLabel = wrap.getAttribute( 'data-default-label' ) || '';
		var loaded = false;
		var select = document.createElement( 'select' );
		var refresh = document.createElement( 'button' );
		var status = document.createElement( 'div' );
		var all = [];
		var filter = null;

		// OpenRouter offers hundreds of models: add a text filter above the dropdown.
		if ( 'openrouter' === provider ) {
			filter = document.createElement( 'input' );
			filter.type = 'search';
			filter.className = 'mlp-model-filter regular-text';
			filter.placeholder = i18n.filter || 'Filter models…';
			filter.setAttribute( 'aria-label', i18n.filter || 'Filter models…' );
			filter.autocomplete = 'off';
		}

		select.id = input.id + '-select';
		select.className = 'mlp-model-select';
		refresh.type = 'button';
		refresh.className = 'button mlp-model-refresh';
		var refreshIcon = document.createElement( 'span' );
		var refreshText = document.createElement( 'span' );
		var info = document.createElement( 'div' );

		refreshIcon.className = 'dashicons dashicons-update';
		refreshIcon.setAttribute( 'aria-hidden', 'true' );
		refreshText.textContent = i18n.refresh || 'Refresh list';
		refresh.appendChild( refreshIcon );
		refresh.appendChild( refreshText );
		info.className = 'mlp-model-info';
		info.hidden = true;
		status.className = 'mlp-model-status';
		status.setAttribute( 'role', 'status' );
		status.setAttribute( 'aria-live', 'polite' );

		/**
		 * Shows a message under the dropdown. All text goes through textContent.
		 *
		 * @param {string} kind  '' (clear), 'loading' (plain gray text), 'error' (red notice)
		 *                       or 'warning' (yellow notice).
		 * @param {string} title Main text (bold in notices).
		 * @param {string} hint  Explanation of what to do.
		 * @param {string} note  Extra small line.
		 */
		function setStatus( kind, title, hint, note ) {
			while ( status.firstChild ) {
				status.removeChild( status.firstChild );
			}

			status.className = 'mlp-model-status' + ( kind && 'loading' !== kind ? ' notice notice-' + kind + ' inline' : '' );
			refresh.classList.toggle( 'is-loading', 'loading' === kind );

			if ( ! kind ) {
				return;
			}

			if ( 'loading' === kind ) {
				status.textContent = title;

				return;
			}

			[ [ title, true ], [ hint, false ], [ note, false ] ].forEach( function ( line ) {
				if ( ! line[ 0 ] ) {
					return;
				}

				var paragraph = document.createElement( 'p' );

				if ( line[ 1 ] ) {
					var strong = document.createElement( 'strong' );

					strong.textContent = line[ 0 ];
					paragraph.appendChild( strong );
				} else {
					paragraph.textContent = line[ 0 ];
				}

				status.appendChild( paragraph );
			} );
		}

		/**
		 * Shows either the dropdown or the text input.
		 *
		 * @param {boolean} custom True when the model is typed by hand.
		 */
		function showInput( custom ) {
			input.hidden = ! custom;
		}

		/**
		 * Formats a USD price.
		 *
		 * @param {number} value USD per 1M tokens.
		 * @return {string} Text such as "$0.27" or "$0".
		 */
		function money( value ) {
			return '$' + ( 0 === value ? '0' : String( parseFloat( value.toFixed( value < 1 ? 3 : 2 ) ) ) );
		}

		/**
		 * Option text: id, price (signs or real USD price), note and the recommended mark.
		 *
		 * @param {Object} model Row from the REST response.
		 * @return {string} Text.
		 */
		function label( model ) {
			var price = PRICE[ model.tier ] || '?';

			// OpenRouter reports real prices (USD per 1M tokens): show them instead of $ signs.
			if ( 'number' === typeof model.price_in ) {
				price = money( model.price_in );

				if ( 'number' === typeof model.price_out ) {
					price += ' / ' + money( model.price_out );
				}

				price += ' ' + ( i18n.perMillion || 'per 1M tokens' );
			}

			var parts = [ model.id, price ];

			if ( model.note ) {
				parts.push( String( model.note ) );
			}

			var text = parts.join( ' \u2014 ' );

			if ( model.recommended ) {
				text += ' ' + ( i18n.recommended || '\u2605 recommended' );
			}

			return text;
		}

		/**
		 * Appends a pill to the info line.
		 *
		 * @param {string} cls  Extra class.
		 * @param {string} text Text (textContent).
		 */
		function addPill( cls, text ) {
			var pill = document.createElement( 'span' );

			pill.className = 'mlp-pill ' + cls;
			pill.textContent = text;
			info.appendChild( pill );
		}

		/**
		 * Info line for the selected option: tier pill, recommended pill, real price and the note.
		 */
		function updateInfo() {
			var model = null;

			while ( info.firstChild ) {
				info.removeChild( info.firstChild );
			}

			all.forEach( function ( item ) {
				if ( item.id === select.value ) {
					model = item;
				}
			} );

			if ( ! model || CUSTOM === select.value ) {
				info.hidden = true;

				return;
			}

			info.hidden = false;
			addPill( 'mlp-pill--' + ( PRICE[ model.tier ] ? model.tier : 0 ), PRICE[ model.tier ] || '?' );

			if ( model.recommended ) {
				addPill( 'mlp-pill--star', '\u2605 ' + ( i18n.pillRecommended || 'Recommended' ) );
			}

			if ( 'number' === typeof model.price_in ) {
				var price = money( model.price_in );

				if ( 'number' === typeof model.price_out ) {
					price += ' / ' + money( model.price_out );
				}

				var priceText = document.createElement( 'span' );

				priceText.textContent = price + ' ' + ( i18n.perMillion || 'per 1M tokens' );
				info.appendChild( priceText );
			}

			if ( model.note ) {
				var noteText = document.createElement( 'span' );

				noteText.textContent = String( model.note );
				info.appendChild( noteText );
			}
		}

		/**
		 * Fills the dropdown. Recommended models come first; the saved model is always
		 * present and selected.
		 *
		 * @param {Array<Object>} models Models from the server.
		 */
		function fill( models ) {
			var current = input.value;
			var found = false;
			var needle = filter ? filter.value.trim().toLowerCase() : '';

			all = models;

			// The saved model always stays in the list, even when the filter hides it.
			var visible = models.filter( function ( model ) {
				return '' === needle || model.id === current || -1 !== model.id.toLowerCase().indexOf( needle );
			} );
			var ordered = visible.filter( function ( model ) {
				return model.recommended;
			} ).concat( visible.filter( function ( model ) {
				return ! model.recommended;
			} ) );

			while ( select.firstChild ) {
				select.removeChild( select.firstChild );
			}

			ordered.forEach( function ( model ) {
				var option = document.createElement( 'option' );

				option.value = model.id;
				option.textContent = label( model );
				select.appendChild( option );

				if ( model.id === current ) {
					found = true;
				}
			} );

			if ( '' !== current && ! found ) {
				var keep = document.createElement( 'option' );

				keep.value = current;
				keep.textContent = current + ' ' + ( i18n.saved || '(saved)' );
				select.insertBefore( keep, select.firstChild );
			}

			// The empty value means "use the default"; only an explicit choice is saved.
			if ( defaultLabel || '' === current ) {
				var empty = document.createElement( 'option' );

				empty.value = '';
				empty.textContent = defaultLabel || '\u2014';
				select.insertBefore( empty, select.firstChild );
			}

			var other = document.createElement( 'option' );

			other.value = CUSTOM;
			other.textContent = i18n.custom || 'Other model\u2026';
			select.appendChild( other );

			select.value = current;
			showInput( false );
			updateInfo();
		}

		/**
		 * Loads the list from the server.
		 *
		 * @param {boolean} force True to bypass the server cache.
		 */
		function load( force ) {
			var url = cfg.modelsUrl + ( -1 === cfg.modelsUrl.indexOf( '?' ) ? '?' : '&' ) + 'provider=' + encodeURIComponent( provider ) + ( force ? '&refresh=1' : '' );

			setStatus( 'loading', i18n.loading || '\u2026', '', '' );
			refresh.disabled = true;

			window.fetch( url, {
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': cfg.nonce }
			} ).then( function ( response ) {
				return response.json().then( function ( data ) {
					return { ok: response.ok, data: data };
				} );
			} ).then( function ( result ) {
				refresh.disabled = false;

				if ( ! result.ok || ! result.data || ! Array.isArray( result.data.models ) ) {
					var message = result.data && result.data.message ? String( result.data.message ) : ( i18n.error || 'Error' );

					setStatus( 'error', message, '', '' );
					select.hidden = true;
					showInput( true );

					return;
				}

				if ( 'fallback' === result.data.source ) {
					var code = String( result.data.error_code || '' );

					// "Not loaded yet" is neutral (blue), a missing key is a normal state (yellow);
					// real failures are red.
					setStatus(
						'not_loaded' === code ? 'info' : ( '' === code || 'no_key' === code ? 'warning' : 'error' ),
						String( result.data.error || '' ),
						String( result.data.error_hint || '' ),
						i18n.builtin || 'Showing built-in list'
					);
				} else {
					setStatus( '', '', '', '' );
				}

				select.hidden = false;
				fill( result.data.models );
			} ).catch( function () {
				refresh.disabled = false;
				setStatus( 'error', i18n.error || 'Error', '', '' );
				select.hidden = true;
				showInput( true );
			} );
		}

		select.addEventListener( 'change', function () {
			if ( CUSTOM === select.value ) {
				showInput( true );
				input.focus();

				return;
			}

			input.value = select.value;
			showInput( false );
			updateInfo();
		} );

		refresh.addEventListener( 'click', function () {
			loaded = true;
			load( true );
		} );

		if ( filter ) {
			filter.addEventListener( 'input', function () {
				fill( all );
			} );
			// Enter in the filter must not submit the whole form.
			filter.addEventListener( 'keydown', function ( event ) {
				if ( 'Enter' === event.key ) {
					event.preventDefault();
				}
			} );
			wrap.insertBefore( filter, input );
		}

		wrap.insertBefore( select, input );
		wrap.appendChild( refresh );
		wrap.appendChild( info );
		wrap.appendChild( status );
		showInput( false );
		fill( saved ? [ { id: saved, created: 0, tier: 0, note: '', recommended: false } ] : [] );

		// The list is fetched lazily, once, when the provider of this field is selected.
		return function () {
			if ( loaded ) {
				return;
			}

			loaded = true;
			load( false );
		};
	}

	var loaders = [];

	Array.prototype.forEach.call( document.querySelectorAll( '.mlp-model-field[data-provider]' ), function ( wrap ) {
		var loader = enhance( wrap );

		if ( loader ) {
			loaders.push( { provider: wrap.getAttribute( 'data-provider' ), run: loader } );
		}
	} );

	/**
	 * Loads the model lists of the selected provider only: hidden providers must not
	 * trigger requests to services the owner did not choose.
	 */
	function loadSelected() {
		var current = selectedProvider();

		loaders.forEach( function ( item ) {
			if ( '' === current || item.provider === current ) {
				item.run();
			}
		} );
	}

	Array.prototype.forEach.call( radios, function ( radio ) {
		radio.addEventListener( 'change', loadSelected );
	} );
	loadSelected();
}() );
