/* Carve comment editor: Write/Preview tabs + formatting toolbar above the
   comment field. Preview renders through the public preview-comment REST
   endpoint (comment profile + strict safe mode), so commenters see exactly
   what would be published. */
( function () {
	'use strict';

	const BUTTONS = [
		{ label: 'B', title: 'Strong', wrap: [ '*', '*' ] },
		{ label: 'I', title: 'Italic', wrap: [ '/', '/' ] },
		{ label: 'S', title: 'Strike', wrap: [ '{~', '~}' ] },
		{ label: '<>', title: 'Code', wrap: [ '`', '`' ] },
		{ label: 'Link', title: 'Link', action: 'link' },
		{ label: 'Quote', title: 'Quote', line: '> ' },
		{ label: 'List', title: 'List item', line: '- ' },
	];

	// A second click removes the mark: in Carve a doubled delimiter renders as
	// literal text, so wrapping twice would break the markup.
	function surround( ta, bar, before, after ) {
		const next = window.wpCarveInlineToggle.toggle(
			ta.value,
			ta.selectionStart,
			ta.selectionEnd,
			before,
			after,
			'',
		);
		window.wpCarveInlineToggle.report( bar, next );
		ta.value = next.value;
		ta.focus();
		ta.selectionStart = next.start;
		ta.selectionEnd = next.end;
		ta.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	}

	function prefixLine( ta, prefix ) {
		const s = ta.selectionStart;
		const lineStart = ta.value.lastIndexOf( '\n', s - 1 ) + 1;
		ta.value = ta.value.slice( 0, lineStart ) + prefix + ta.value.slice( lineStart );
		ta.focus();
		ta.selectionStart = ta.selectionEnd = s + prefix.length;
		ta.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	}

	function insertLink( ta, cfg ) {
		const start = ta.selectionStart;
		const end = ta.selectionEnd;
		const selected = ta.value.slice( start, end );
		const url = window.prompt( cfg.linkUrlLabel || 'Link URL', '' );
		if ( ! url || ! url.trim() ) {
			return;
		}
		const label = selected || window.prompt( cfg.linkTextLabel || 'Link text', '' );
		if ( ! label || ! label.trim() ) {
			return;
		}
		const escapedLabel = label.replace( /\\/g, '\\\\' ).replace( /([\[\]])/g, '\\$1' );
		const target = encodeURI( url.trim() ).replace( /%25([0-9a-fA-F]{2})/g, '%$1' ).replace( /\(/g, '%28' ).replace( /\)/g, '%29' );
		ta.setRangeText( '[' + escapedLabel + '](' + target + ')', start, end, 'end' );
		ta.focus();
		ta.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		const ta = document.getElementById( 'comment' );
		if ( ! ta || document.querySelector( '.wpcarve-comment-toolbar' ) ) {
			return;
		}

		const cfg = window.wpCarveComment || {};
		const hasPreview = !! cfg.previewUrl;
		let current = 'write';
		let sourceWrap = ta;
		const lists = window.wpCarveListContinuation;
		if ( lists ) {
			ta.addEventListener( 'keydown', function ( event ) {
				let next = null;
				if ( lists.isPlainEnter( event ) && ta.selectionStart === ta.selectionEnd ) {
					next = lists.edit( ta.value, ta.selectionStart );
				} else if ( event.key === 'Tab' && ! event.altKey && ! event.ctrlKey && ! event.metaKey ) {
					next = lists.indent( ta.value, ta.selectionStart, ta.selectionEnd, event.shiftKey );
				}
				if ( ! next ) {
					return;
				}
				event.preventDefault();
				ta.setRangeText( next.text, next.from, next.to );
				ta.setSelectionRange( next.cursor ?? next.start, next.cursor ?? next.end );
				ta.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			} );
		}

		// Formatting toolbar.
		const bar = document.createElement( 'div' );
		bar.className = 'wpcarve-comment-toolbar';
		BUTTONS.forEach( function ( b ) {
			const btn = document.createElement( 'button' );
			btn.type = 'button';
			btn.textContent = b.label;
			btn.title = b.title;
			btn.addEventListener( 'click', function () {
				if ( hasPreview && current !== 'write' ) {
					switchTab( 'write' );
				}
				if ( b.action === 'link' ) {
					insertLink( ta, cfg );
				} else if ( b.wrap ) {
					surround( ta, bar, b.wrap[ 0 ], b.wrap[ 1 ] );
				} else if ( b.line ) {
					prefixLine( ta, b.line );
				}
			} );
			bar.appendChild( btn );
		} );

		if ( ! hasPreview ) {
			ta.parentNode.insertBefore( bar, ta );
			return;
		}

		// Write / Preview tabs (parity with wp-djot's comment editor).
		const tabs = document.createElement( 'div' );
		tabs.className = 'wpcarve-comment-tabs';
		tabs.setAttribute( 'role', 'tablist' );

		function makeTab( label, active ) {
			const tab = document.createElement( 'button' );
			tab.type = 'button';
			tab.className = 'wpcarve-tab' + ( active ? ' is-active' : '' );
			tab.textContent = label;
			tab.setAttribute( 'role', 'tab' );
			tab.setAttribute( 'aria-selected', String( active ) );
			tabs.appendChild( tab );

			return tab;
		}

		const writeTab = makeTab( cfg.writeLabel || 'Write', true );
		const previewTab = makeTab( cfg.previewLabel || 'Preview', false );

		// Preview pane: .wpcarve so rendered constructs get the same styling
		// as published comments.
		const pane = document.createElement( 'div' );
		pane.className = 'wpcarve wpcarve-comment-preview';
		pane.hidden = true;

		let requestSeq = 0;

		function setState( text, stateClass ) {
			pane.innerHTML = '';
			const p = document.createElement( 'p' );
			p.className = stateClass;
			p.textContent = text;
			pane.appendChild( p );
		}

		function renderPreview() {
			const src = ta.value.trim();
			if ( ! src ) {
				setState( cfg.emptyText || 'Nothing to preview yet.', 'wpcarve-preview-empty' );
				return;
			}
			setState( cfg.loadingText || 'Rendering preview…', 'wpcarve-preview-loading' );
			const seq = ++requestSeq;
			fetch( cfg.previewUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( { carve: src } ),
			} )
				.then( function ( r ) {
					return r.json();
				} )
				.then( function ( data ) {
					if ( seq !== requestSeq || current !== 'preview' ) {
						return;
					}
					if ( data && data.html ) {
						// Server response is fully wp_kses-sanitized.
						pane.innerHTML = data.html;
					} else {
						setState( cfg.errorText || 'Preview failed.', 'wpcarve-preview-error' );
					}
				} )
				.catch( function () {
					if ( seq === requestSeq && current === 'preview' ) {
						setState( cfg.errorText || 'Preview failed.', 'wpcarve-preview-error' );
					}
				} );
		}

		function switchTab( tab ) {
			current = tab;
			const isWrite = tab === 'write';
			writeTab.classList.toggle( 'is-active', isWrite );
			writeTab.setAttribute( 'aria-selected', String( isWrite ) );
			previewTab.classList.toggle( 'is-active', ! isWrite );
			previewTab.setAttribute( 'aria-selected', String( ! isWrite ) );
			sourceWrap.style.display = isWrite ? '' : 'none';
			bar.style.display = isWrite ? '' : 'none';
			window.wpCarveInlineToggle.report( bar, {} );
			pane.hidden = isWrite;
			if ( isWrite ) {
				ta.focus();
			} else {
				renderPreview();
			}
		}

		writeTab.addEventListener( 'click', function () {
			switchTab( 'write' );
		} );
		previewTab.addEventListener( 'click', function () {
			switchTab( 'preview' );
		} );

		ta.parentNode.insertBefore( tabs, ta );
		ta.parentNode.insertBefore( bar, ta );
		ta.parentNode.insertBefore( pane, ta.nextSibling );
		if ( window.wpCarveHighlight ) {
			sourceWrap = window.wpCarveHighlight.attachTextarea( ta );
		}
	} );
} )();
