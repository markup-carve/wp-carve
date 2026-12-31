/* global wp, wpCarve */
( function ( wp, cfg ) {
	'use strict';

	const { registerBlockType } = wp.blocks;
	const { createElement: el, useState, useEffect, useRef } = wp.element;
	const { InspectorControls, BlockControls, useBlockProps } = wp.blockEditor;
	const {
		TextareaControl,
		Notice,
		Button,
		ButtonGroup,
		PanelBody,
		SelectControl,
		RangeControl,
		TextControl,
		Modal,
		ToolbarGroup,
		ToolbarButton,
		ToolbarDropdownMenu,
	} = wp.components;
	const ServerSideRender = wp.serverSideRender;
	const { __ } = wp.i18n;

	cfg = cfg || {};

	const ADMONITIONS = [
		'note',
		'tip',
		'info',
		'warning',
		'danger',
		'success',
		'example',
		'quote',
	];

	function cap( s ) {
		return s.charAt( 0 ).toUpperCase() + s.slice( 1 );
	}

	let highlightFieldId = 0;
	function HighlightedTextarea( { label, help, value, onChange, rows, placeholder } ) {
		const inputRef = useRef( null );
		const layerRef = useRef( null );
		const idRef = useRef( null );
		const highlightedRef = useRef( { text: null, html: '' } );
		if ( ! idRef.current ) {
			idRef.current = 'wpcarve-highlight-field-' + ++highlightFieldId;
		}
		const highlighter = window.wpCarveHighlight;
		const textToHighlight = value || placeholder || '';
		if ( highlighter && highlightedRef.current.text !== textToHighlight ) {
			highlightedRef.current = { text: textToHighlight, html: highlighter.highlightHtml( textToHighlight ) };
		}
		function onKeyDown( event ) {
			const lists = window.wpCarveListContinuation;
			const input = inputRef.current;
			if ( ! lists || ! input ) {
				return;
			}
			let next = null;
			if ( lists.isPlainEnter( event.nativeEvent || event ) && input.selectionStart === input.selectionEnd ) {
				next = lists.edit( value, input.selectionStart );
			} else if ( event.key === 'Tab' && ! event.altKey && ! event.ctrlKey && ! event.metaKey ) {
				next = lists.indent( value, input.selectionStart, input.selectionEnd, event.shiftKey );
			}
			if ( ! next ) {
				return;
			}
			event.preventDefault();
			const updated = value.slice( 0, next.from ) + next.text + value.slice( next.to );
			onChange( updated );
			window.requestAnimationFrame( () => {
				if ( inputRef.current ) {
					inputRef.current.focus();
					inputRef.current.setSelectionRange( next.cursor ?? next.start, next.cursor ?? next.end );
				}
			} );
		}
		return el( 'div', { className: 'wpcarve-highlight-control' },
			el( 'label', { className: 'wpcarve-highlight-label', htmlFor: idRef.current }, label ),
			el( 'div', { className: 'wpcarve-highlight-editor' + ( highlighter ? ' has-highlight' : '' ) },
				highlighter && el( 'pre', {
					ref: layerRef,
					className: 'wpcarve-highlight-layer' + ( ! value && placeholder ? ' is-placeholder' : '' ),
					'aria-hidden': 'true',
					dangerouslySetInnerHTML: { __html: highlightedRef.current.html + '\n' },
				} ),
				el( 'textarea', {
					ref: inputRef,
					id: idRef.current,
					'aria-describedby': help ? idRef.current + '-help' : undefined,
					className: 'wpcarve-source',
					value, rows,
					placeholder: highlighter ? undefined : placeholder,
					'aria-placeholder': highlighter ? placeholder : undefined,
					spellCheck: false,
					onChange: ( event ) => onChange( event.target.value ),
					onKeyDown,
					onScroll: () => {
						if ( layerRef.current ) {
							layerRef.current.scrollTop = inputRef.current.scrollTop;
							layerRef.current.scrollLeft = inputRef.current.scrollLeft;
						}
					},
				} ),
			),
			help && el( 'p', { id: idRef.current + '-help', className: 'components-base-control__help' }, help ),
		);
	}

	// Innovation A: prefer the in-browser Carve engine for instant preview.
	// `window.wpCarveEngine` is set by the optional carve-js module bundle
	// (assets/js/vendor/carve.js). Falls back to the REST render endpoint.
	// `blockId` keeps the generated names and ids of two previews in one post apart.
	function renderPreview( source, done, fail, profile, forceServer, context, bibliography, citationMode, blockId ) {
		const engine = window.wpCarveEngine;
		const ctx = context || 'post';
		// The in-browser engine can't apply a WordPress content profile, nor the
		// 'editor' context that strips non-round-trippable markup (TOC, heading
		// permalinks) from the visual-editor seed - both fall through to the
		// server render. forceServer is available for callers that need
		// server-faithful HTML.
		const serverIncludes = cfg.includes && source.indexOf( '{{' ) !== -1;
		if ( ctx === 'post' && ! forceServer && ! serverIncludes && ! profile && cfg.livePreview && engine && typeof engine.carveToHtml === 'function' ) {
			try {
				done( engine.carveToHtml( source, blockId ? { ...cfg.preview, idPrefix: 'block-' + blockId + '-' } : cfg.preview ) );
				return;
			} catch ( e ) {
				// fall through to server render
			}
		}
		// Pass the post id so the server gates raw HTML on the POST AUTHOR (the
		// published behavior), not the viewer - a reviewer previewing a lower-
		// privilege author's content can't be XSS'd by stored raw HTML.
		const postId = ( wp.data && wp.data.select( 'core/editor' ) &&
			wp.data.select( 'core/editor' ).getCurrentPostId() ) || 0;
		wp.apiFetch( {
			url: cfg.restRender,
			method: 'POST',
			data: { carve: source, context: ctx, profile: profile || '', post_id: postId, bibliography: bibliography || [], citation_mode: citationMode || 'numbered', block_id: blockId || '' },
		} )
			.then( ( res ) => done( res.html || '' ) )
			.catch( ( error ) => fail( error.message || cfg.previewError || __( 'Preview failed.', 'carve-markup' ) ) );
	}

	// Optional Tiptap visual editor. Lazy-loaded as an ES module
	// (assets/js/tiptap/visual-editor.js) only when the user switches to Visual
	// mode, so the locally bundled editor never loads for source-only editing.
	// Normalize Carve to comparable non-empty, whitespace-collapsed lines so a
	// round-trip diff ignores cosmetic reflow.
	// Normalize rendered HTML for equivalence comparison: sort each tag's
	// attributes and collapse insignificant whitespace, so visually-identical
	// output (attribute order, reflow) compares equal.
	function normHtml( html ) {
		return ( html || '' )
			.replace( /<([a-z0-9]+)((?:\s[^<>]*?)?)\s*(\/?)>/gi, ( m, tag, attrs, sl ) => {
				const parts = ( attrs.match( /[\w-]+(?:="[^"]*")?/g ) || [] ).sort();
				return '<' + tag.toLowerCase() + ( parts.length ? ' ' + parts.join( ' ' ) : '' ) + sl + '>';
			} )
			.replace( /\s+/g, ' ' )
			.trim();
	}

	function normalizeLines( carve ) {
		return ( carve || '' )
			.split( '\n' )
			.map( ( l ) => l.replace( /\s+/g, ' ' ).trim() )
			.filter( Boolean );
	}

	// Lines present in `a` but not `b` (multiset-aware), capped.
	function missingFrom( a, b ) {
		const pool = b.slice();
		const out = [];
		a.forEach( ( line ) => {
			const i = pool.indexOf( line );
			if ( i === -1 ) {
				out.push( line );
			} else {
				pool.splice( i, 1 );
			}
		} );
		return out;
	}

	function VisualMode( { attributes, setAttributes, approved, onApprove, onExit } ) {
		const hostRef = useRef( null );
		const ctlRef = useRef( null );
		const currentSourceRef = useRef( attributes.carve || '' );
		const visualRevisionRef = useRef( attributes.carve || '' );
		const sessionActiveRef = useRef( true );
		const [ lossy, setLossy ] = useState( null );
		const [ ready, setReady ] = useState( false );
		const [ failed, setFailed ] = useState( false );
		const [ revisionConflict, setRevisionConflict ] = useState( false );
		// eslint-disable-next-line no-unused-vars
		const [ tick, setTick ] = useState( 0 );

		useEffect( () => {
			const current = attributes.carve || '';
			currentSourceRef.current = current;
			if ( current !== visualRevisionRef.current ) {
				setRevisionConflict( true );
				sessionActiveRef.current = false;
				ctlRef.current?.destroy();
				ctlRef.current = null;
			}
		}, [ attributes.carve ] );

		useEffect( () => {
			let active = true;
			let ctl = null;
			sessionActiveRef.current = true;
			// Seed directly from Carve source through carve-grammars' AST loader.
			// Preservation mode keeps unsupported subtrees source-local and makes an
			// untouched open/save byte-for-byte lossless, which the old rendered-HTML
			// pivot could not guarantee for attributes, comments or raw constructs.
			if ( ! hostRef.current ) {
				return undefined;
			}
			import( /* webpackIgnore: true */ cfg.visualEditor )
					.then( ( mod ) => {
						// StrictMode remounts reuse this host; a stale mount that inits late would wipe the live editor.
						if ( ! active || ! sessionActiveRef.current ) {
							return null;
						}
						return mod.initVisualEditor( hostRef.current, visualRevisionRef.current, ( carve ) => {
							// Undo, collaborative editing, or a revision restore can replace
							// the block source while the lazy visual editor is still open.
							// Never overwrite that newer source with a serialization based on
							// the stale visual snapshot.
							if ( currentSourceRef.current !== visualRevisionRef.current ) {
								setRevisionConflict( true );
								return;
							}
							visualRevisionRef.current = carve;
							currentSourceRef.current = carve;
							setAttributes( { carve } );
						} );
					} )
					.then( ( instance ) => {
						if ( ! instance ) {
							return;
						}
						if ( ! active || ! sessionActiveRef.current ) {
							instance.destroy();
							return;
						}
						ctl = instance;
						ctlRef.current = instance;
						// Re-render the toolbar as the cursor moves so context
						// controls (code language, admonition type) track the node.
						instance.editor.on( 'selectionUpdate', () => setTick( ( t ) => t + 1 ) );
						// Round-trip check: seed -> serialize back. Only a change in
						// the RENDERED output gates entry - cosmetic source
						// normalization (attribute order, `|=` vs `|---|` table
						// headers, blockquote soft-break reflow,
						// code-span padding) renders identically and is ignored.
						// Compare the editable serialization, not the preservation
						// envelope's exact untouched source. If editing this tree would
						// normalize or drop a construct, retain the approval gate.
						const rt = instance.getEditableCarve();
						const engine = window.wpCarveEngine;
						let rendersSame = false;
						if ( engine && typeof engine.carveToHtml === 'function' ) {
							try {
								rendersSame = normHtml( engine.carveToHtml( attributes.carve || '', cfg.preview ) ) === normHtml( engine.carveToHtml( rt, cfg.preview ) );
							} catch ( e ) {
								rendersSame = false;
							}
						}
						if ( ! rendersSame ) {
							// Show a line diff (whitespace-collapsed) of what changed.
							const original = normalizeLines( attributes.carve );
							const roundtrip = normalizeLines( rt );
							const removed = missingFrom( original, roundtrip );
							const added = missingFrom( roundtrip, original );
							if ( removed.length || added.length ) {
								setLossy( { removed, added } );
							}
						}
						setReady( true );
					} )
					.catch( () => setFailed( true ) );
			return () => {
				active = false;
				sessionActiveRef.current = false;
				if ( ctl && ctlRef.current === ctl ) {
					ctl.destroy();
				}
				ctlRef.current = null;
			};
			// Mount once per Visual-mode entry; edits flow out via onChange.
			// eslint-disable-next-line react-hooks/exhaustive-deps
		}, [] );

		// Gate: when the round-trip would change content and the user has not yet
		// approved, block the editor behind a modal.
		const gated = ready && lossy && ! approved;

		// Visual-mode toolbar rendered through the SAME WordPress block toolbar as
		// Write mode, so both look identical - only the actions differ (Tiptap
		// commands here vs source-text inserts in Write).
		function cmd( fn ) {
			return () => {
				const ed = ctlRef.current && ctlRef.current.editor;
				if ( ed ) {
					fn( ed.chain().focus() ).run();
				}
			};
		}
		function selectedVisualText( ed ) {
			const { from, to } = ed.state.selection;
			// Comments, raw blocks and frontmatter are block leaves whose leafText is
			// their hidden source; it must never become visible content.
			const leafText = ( leaf ) => ( ! leaf.isBlock && leaf.type.spec.leafText ? leaf.type.spec.leafText( leaf ) : '' );
			return ed.state.doc.textBetween( from, to, '\n', leafText );
		}
		function insertInlineNote() {
			const ed = ctlRef.current && ctlRef.current.editor;
			if ( ed ) {
				ed.chain().focus().setTextSelection( ed.state.selection.to ).insertContent( {
					type: 'text',
					text: 'note',
					marks: [ { type: 'carveInlineFootnote' } ],
				} ).run();
			}
		}
		function insertMath( display ) {
			const ed = ctlRef.current && ctlRef.current.editor;
			if ( ed ) {
				ed.chain().focus().insertContent( {
					type: 'carveMath', attrs: { value: selectedVisualText( ed ) || 'x', display },
				} ).run();
			}
		}
		function promptLink() {
			const ed = ctlRef.current && ctlRef.current.editor;
			if ( ! ed ) {
				return;
			}
			const selected = selectedVisualText( ed );
			const url = window.prompt( __( 'Link URL', 'carve-markup' ) );
			if ( url === null ) {
				return;
			}
			if ( url && ! selected ) {
				const label = window.prompt( __( 'Link text', 'carve-markup' ), '' );
				if ( ! label ) {
					return;
				}
				ed.chain().focus().insertContent( { type: 'text', text: label, marks: [ { type: 'link', attrs: { href: url } } ] } ).unsetMark( 'link' ).run();
				return;
			}
			const chain = ed.chain().focus();
			( url === '' ? chain.unsetLink() : chain.setLink( { href: url } ) ).run();
		}
		// The visual pick is inserted as the source the source editors write, read
		// by the editor kit, so `{.wp-image-N}` and a `^ Caption` line come out the same.
		function insertVisualImage( ed, chosen ) {
			const ctl = ctlRef.current;
			if ( ctl && typeof ctl.insertCarve === 'function' ) {
				ctl.insertCarve( window.wpCarveMedia.toSource( chosen ) );

				return;
			}
			ed.chain().focus().setImage( { src: chosen.url, alt: chosen.alt } ).run();
		}

		function promptImage() {
			const ed = ctlRef.current && ctlRef.current.editor;
			if ( ! ed ) {
				return;
			}
			const media = window.wpCarveMedia;
			if ( media && media.available() ) {
				media.open( {
					fallback: () => promptImageUrl( ed ),
					onSelect: ( chosen ) => insertVisualImage( ed, chosen ),
				} );

				return;
			}
			promptImageUrl( ed );
		}

		function promptImageUrl( ed ) {
			const selected = selectedVisualText( ed );
			const src = window.prompt( __( 'Image URL', 'carve-markup' ) );
			if ( ! src ) {
				return;
			}
			const alt = window.prompt( __( 'Alt text', 'carve-markup' ), selected );
			if ( alt === null ) {
				return;
			}
			ed.chain().focus().setImage( { src, alt } ).run();
		}

		function promptEmbed() {
			const ed = ctlRef.current && ctlRef.current.editor;
			if ( ! ed ) {
				return;
			}
			const url = window.prompt( __( 'YouTube / Vimeo URL or video ID:', 'carve-markup' ), '' );
			if ( ! url ) {
				return;
			}
			// A bare id (no scheme) is assumed to be YouTube. The visual editor
			// writes the src as :youtube[id] / :vimeo[id] / :media[url].
			const src = /^https?:|^\/\//.test( url ) ? url : 'https://www.youtube.com/watch?v=' + url;
			ed.chain().focus().setCarveEmbed( { src } ).run();
		}

		// Context controls: attribute editors for the node the cursor is in.
		// (Code-block language has its own in-block picker from carve-grammars.)
		const ed = ctlRef.current && ctlRef.current.editor;
		const setAttr = ( name, attrs ) => () => ed && ed.chain().focus().updateAttributes( name, attrs ).run();
		const contextGroup =
			ed &&
			ed.isActive( 'carveAdmonition' ) &&
			el(
				ToolbarGroup,
				null,
				el( ToolbarDropdownMenu, {
					icon: 'info',
					label: __( 'Admonition type', 'carve-markup' ),
					controls: ADMONITIONS.map( ( t ) => ( { title: cap( t ), onClick: setAttr( 'carveAdmonition', { kind: t } ) } ) ),
				} )
			);

		const visualToolbar =
			ready && ! gated &&
			el(
				BlockControls,
				null,
				el(
					ToolbarGroup,
					null,
					el( ToolbarDropdownMenu, {
						icon: 'heading',
						label: __( 'Heading', 'carve-markup' ),
						controls: [ 1, 2, 3, 4, 5, 6 ].map( ( n ) => ( { title: 'H' + n, onClick: cmd( ( c ) => c.toggleHeading( { level: n } ) ) } ) ),
					} ),
					el( ToolbarButton, { icon: 'editor-bold', title: __( 'Strong (bold)', 'carve-markup' ), onClick: cmd( ( c ) => c.toggleBold() ) } ),
					el( ToolbarButton, { icon: 'editor-italic', title: __( 'Emphasis (italic)', 'carve-markup' ), onClick: cmd( ( c ) => c.toggleItalic() ) } ),
					el( ToolbarButton, { icon: 'editor-underline', title: __( 'Underline', 'carve-markup' ), onClick: cmd( ( c ) => c.toggleUnderline() ) } ),
					el( ToolbarButton, { icon: 'editor-code', title: __( 'Inline code', 'carve-markup' ), onClick: cmd( ( c ) => c.toggleCode() ) } ),
					el( ToolbarButton, { icon: 'admin-links', title: __( 'Link', 'carve-markup' ), onClick: promptLink } ),
					el( ToolbarButton, { icon: 'format-image', title: __( 'Image', 'carve-markup' ), onClick: promptImage } )
				),
				el(
					ToolbarGroup,
					null,
					el( ToolbarDropdownMenu, {
						icon: 'editor-ul',
						label: __( 'List', 'carve-markup' ),
						controls: [
							{ title: __( 'Bullet list', 'carve-markup' ), onClick: cmd( ( c ) => c.toggleBulletList() ) },
							{ title: __( 'Ordered list', 'carve-markup' ), onClick: cmd( ( c ) => c.toggleOrderedList() ) },
						],
					} ),
					el( ToolbarButton, { icon: 'editor-quote', title: __( 'Blockquote', 'carve-markup' ), onClick: cmd( ( c ) => c.toggleBlockquote() ) } ),
					el( ToolbarButton, { icon: 'editor-table', title: __( 'Table', 'carve-markup' ), onClick: cmd( ( c ) => c.insertTable( { rows: 3, cols: 3, withHeaderRow: true } ) ) } ),
					el( ToolbarButton, { icon: 'editor-code', title: __( 'Code block', 'carve-markup' ), onClick: cmd( ( c ) => c.toggleCodeBlock() ) } ),
					el( ToolbarDropdownMenu, {
						icon: 'info',
						label: __( 'Admonition', 'carve-markup' ),
						controls: ADMONITIONS.map( ( t ) => ( { title: cap( t ), onClick: cmd( ( c ) => c.toggleCarveDiv( { class: t } ) ) } ) ),
					} ),
					el( ToolbarDropdownMenu, {
						icon: 'arrow-down-alt2',
						label: __( 'Disclosure', 'carve-markup' ),
						controls: [
							{ title: __( 'Details (collapsible)', 'carve-markup' ), onClick: cmd( ( c ) => c.toggleCarveDiv( { class: 'details' } ) ) },
							{ title: __( 'Spoiler', 'carve-markup' ), onClick: cmd( ( c ) => c.toggleCarveDiv( { class: 'spoiler' } ) ) },
						],
					} ),
					el( ToolbarButton, { icon: 'format-video', title: __( 'Media embed', 'carve-markup' ), onClick: promptEmbed } ),
					el( ToolbarButton, { icon: 'minus', title: __( 'Divider', 'carve-markup' ), onClick: cmd( ( c ) => c.setHorizontalRule() ) } )
				),
				el(
					ToolbarGroup,
					null,
					el( ToolbarButton, { icon: 'format-aside', title: __( 'Footnote', 'carve-markup' ), onClick: insertInlineNote } ),
					el( ToolbarDropdownMenu, {
						icon: 'calculator',
						label: __( 'Math', 'carve-markup' ),
						controls: [
							{ title: __( 'Inline math', 'carve-markup' ), onClick: () => insertMath( false ) },
							{ title: __( 'Display math', 'carve-markup' ), onClick: () => insertMath( true ) },
						],
					} ),
					el( ToolbarButton, { icon: 'editor-removeformatting', title: __( 'Clear formatting', 'carve-markup' ), onClick: cmd( ( c ) => c.clearNodes().unsetAllMarks() ) } )
				),
				contextGroup
			);

		const modal =
			gated &&
			el(
				Modal,
				{
					title: __( 'Visual editing may change this content', 'carve-markup' ),
					onRequestClose: onExit,
					className: 'wpcarve-ve-modal',
				},
				el(
					'p',
					null,
					__( 'The visual editor could not preserve the rendered result for these constructs. Edit in the Visual tab anyway, or go back to the Write tab to keep them intact.', 'carve-markup' )
				),
				el(
					'p',
					{ className: 'description' },
					__( 'The source comparison below shows the complete serialization and may also include harmless canonical formatting changes.', 'carve-markup' )
				),
				el(
					'pre',
					{ className: 'wpcarve-ve-diff' },
					lossy.removed.slice( 0, 15 ).map( ( l, i ) => el( 'div', { key: 'r' + i, className: 'wpcarve-diff-del' }, '- ' + l ) ),
					lossy.added.slice( 0, 15 ).map( ( l, i ) => el( 'div', { key: 'a' + i, className: 'wpcarve-diff-add' }, '+ ' + l ) )
				),
				el(
					'div',
					{ className: 'wpcarve-ve-modal-actions' },
					el( Button, { variant: 'secondary', onClick: onExit }, __( 'Back to Write', 'carve-markup' ) ),
					' ',
					el( Button, { variant: 'primary', onClick: onApprove }, __( 'Edit in Visual anyway', 'carve-markup' ) )
				)
			);

		const failNotice =
			failed &&
			el(
				Notice,
				{ status: 'warning', isDismissible: false },
				__( 'The visual editor could not load. Switch to Write mode to keep editing.', 'carve-markup' ),
				' ',
				el( Button, { variant: 'secondary', size: 'small', onClick: onExit }, __( 'Back to Write', 'carve-markup' ) )
			);

		const revisionNotice = revisionConflict &&
			el(
				Notice,
				{ status: 'error', isDismissible: false },
				__( 'The block source changed outside this Visual session. Your newer revision was kept; reopen Visual mode to edit it.', 'carve-markup' ),
				' ',
				el( Button, { variant: 'secondary', size: 'small', onClick: onExit }, __( 'Back to Write', 'carve-markup' ) )
			);

		return el(
			'div',
			{ className: 'wpcarve-ve-wrap' },
			failNotice,
			revisionNotice,
			revisionConflict ? null : visualToolbar,
			revisionConflict ? null : modal,
			el( 'div', {
				className: 'wpcarve-ve',
				ref: hostRef,
				// Keep it mounted (needed to compute the round-trip) but hidden
				// while the approval modal is up.
				style: gated || revisionConflict ? { display: 'none' } : undefined,
			} )
		);
	}

	function editorModeKey( clientId, select ) {
		const postId = select( 'core/editor' )?.getCurrentPostId() ||
			( window.location?.search || '' ).match( /[?&]post=(\d+)/ )?.[ 1 ];
		const blocks = select( 'core/block-editor' );
		if ( ! postId || ! clientId || ! blocks?.getBlockOrder ) {
			return '';
		}
		const path = [];
		let current = clientId;
		let parent = blocks.getBlockRootClientId?.( current );
		while ( current ) {
			const index = blocks.getBlockOrder( parent ).indexOf( current );
			if ( index < 0 ) {
				return '';
			}
			path.unshift( index );
			current = parent;
			parent = current ? blocks.getBlockRootClientId?.( current ) : undefined;
		}
		return 'wpcarve:editor-mode:' + postId + ':' + path.join( '.' );
	}

	function sourceSignature( source ) {
		let hash = 2166136261;
		for ( let index = 0; index < source.length; index++ ) {
			hash = Math.imul( hash ^ source.charCodeAt( index ), 16777619 );
		}
		return source.length + ':' + ( hash >>> 0 ).toString( 16 );
	}

	const modesByClientId = new Map();
	const signaturesByClientId = new Map();
	const modesBySignature = new Map();

	function Edit( props ) {
		const { attributes, setAttributes, clientId } = props;
		const blockRef = useRef( null );
		const blockProps = useBlockProps( { className: 'wpcarve-block', ref: blockRef } );
		const source = attributes.carve || '';
		const highlighter = window.wpCarveHighlight;
		const highlightedRef = useRef( { text: null, html: '' } );
		if ( highlighter && highlightedRef.current.text !== source ) {
			highlightedRef.current = { text: source, html: highlighter.highlightHtml( source ) };
		}

		const hasVisual = !! cfg.visualEditor;
		const startMode = hasVisual && cfg.startMode === 'visual' ? 'visual' : 'write';
		const modeKey = wp.data.useSelect( ( select ) => editorModeKey( clientId, select ), [ clientId ] );
		const signature = sourceSignature( source );
		function initialMode() {
			const current = modesByClientId.get( clientId );
			if ( [ 'write', 'split', 'preview' ].includes( current ) || ( hasVisual && current === 'visual' ) ) {
				return current;
			}
			const matchingModes = source && modesBySignature.get( signature );
			if ( matchingModes ) {
				const modes = new Set( matchingModes.values() );
				if ( modes.size === 1 ) {
					const matched = modes.values().next().value;
					if ( [ 'write', 'split', 'preview' ].includes( matched ) || ( hasVisual && matched === 'visual' ) ) {
						return matched;
					}
				}
			}
			try {
				const saved = source && modeKey && JSON.parse( window.sessionStorage.getItem( modeKey ) );
				if ( saved?.signature === signature &&
					( [ 'write', 'split', 'preview' ].includes( saved.mode ) || ( hasVisual && saved.mode === 'visual' ) ) ) {
					return saved.mode;
				}
			} catch ( error ) {
				// Storage may be disabled; keep the configured start mode.
			}
			return startMode;
		}
		const initialModeRef = useRef( null );
		if ( initialModeRef.current === null ) {
			initialModeRef.current = initialMode();
		}
		const [ mode, setMode ] = useState( initialModeRef.current );
		useEffect( () => {
			modesByClientId.set( clientId, mode );
			const previous = signaturesByClientId.get( clientId );
			if ( previous && previous !== signature ) {
				modesBySignature.get( previous )?.delete( clientId );
			}
			if ( source ) {
				signaturesByClientId.set( clientId, signature );
				if ( ! modesBySignature.has( signature ) ) {
					modesBySignature.set( signature, new Map() );
				}
				modesBySignature.get( signature ).set( clientId, mode );
			}
		}, [ clientId, mode, signature, source ] );
		const [ html, setHtml ] = useState( '' );
		const [ previewError, setPreviewError ] = useState( '' );
		const [ ingest, setIngest ] = useState( null );
		const [ ingestReport, setIngestReport ] = useState( null );
		const [ tableOpen, setTableOpen ] = useState( false );
		const [ insertDialog, setInsertDialog ] = useState( '' );
		const [ insertUrl, setInsertUrl ] = useState( '' );
		const [ insertLabel, setInsertLabel ] = useState( '' );
		const [ insertError, setInsertError ] = useState( '' );
		const [ cols, setCols ] = useState( 3 );
		const [ rows, setRows ] = useState( 2 );
		const [ importOpen, setImportOpen ] = useState( false );
		const [ importFrom, setImportFrom ] = useState( 'auto' );
		const [ importText, setImportText ] = useState( '' );
		// Approve entering Visual mode once per block session when lossy.
		const [ visualApproved, setVisualApproved ] = useState( false );
		const [ fullscreen, setFullscreen ] = useState( false );
		const [ commandOpen, setCommandOpen ] = useState( false );
		const [ commandQuery, setCommandQuery ] = useState( '' );
		const [ bibliographyError, setBibliographyError ] = useState( '' );
		const [ movingToDocument, setMovingToDocument ] = useState( false );
		const [ moveError, setMoveError ] = useState( '' );
		const taRef = useRef( null );
		const highlightRef = useRef( null );
		const insertSelectionRef = useRef( null );
		const previewRef = useRef( null );
		const timer = useRef( null );
		const heldRef = useRef( false );
		const renderNowRef = useRef( null );

		useEffect( () => {
			if ( ! modeKey ) {
				return;
			}
			try {
				window.sessionStorage.setItem( modeKey, JSON.stringify( { mode, signature } ) );
			} catch ( error ) {
				// The editor still works when browser storage is disabled.
			}
		}, [ modeKey, mode, signature ] );

		useEffect( () => {
			const syncFullscreen = () => {
				setFullscreen( document.fullscreenElement === blockRef.current );
			};
			document.addEventListener( 'fullscreenchange', syncFullscreen );
			return () => document.removeEventListener( 'fullscreenchange', syncFullscreen );
		}, [] );

		// Escape is handled natively when the Fullscreen API is available. Keep
		// the listener for browsers where the fixed-position fallback is used.
		useEffect( () => {
			if ( ! fullscreen || document.fullscreenElement ) {
				return undefined;
			}
			const exitOnEscape = ( event ) => {
				if ( event.key === 'Escape' ) {
					setFullscreen( false );
				}
			};
			window.addEventListener( 'keydown', exitOnEscape );
			return () => window.removeEventListener( 'keydown', exitOnEscape );
		}, [ fullscreen ] );

		function toggleFullscreen() {
			if ( document.fullscreenElement ) {
				document.exitFullscreen();
				return;
			}
			const block = blockRef.current;
			if ( block && block.requestFullscreen ) {
				block.requestFullscreen().catch( () => setFullscreen( true ) );
				return;
			}
			setFullscreen( ! fullscreen );
		}

		const showPreview = mode === 'preview' || mode === 'split';
		const engine = window.wpCarveEngine;
		const workbench = engine && engine.analyzeDocument
			? engine.analyzeDocument( source, attributes.bibliography || '' )
			: { outline: [], diagnostics: [], citations: [], bibliography: [] };
		let savedSource = '';
		if ( wp.data && wp.data.select( 'core/block-editor' ) ) {
			const blocks = wp.data.select( 'core/block-editor' ).getBlocks();
			const carveIds = [];
			const collect = ( list ) => list.forEach( ( block ) => {
				if ( block.name === 'carve/markup' ) carveIds.push( block.clientId );
				if ( block.innerBlocks ) collect( block.innerBlocks );
			} );
			collect( blocks );
			savedSource = ( cfg.savedCarveBlocks || [] )[ carveIds.indexOf( clientId ) ] || '';
		}
		const changes = engine && engine.semanticChanges ? engine.semanticChanges( savedSource, source ) : [];

		renderNowRef.current = () => {
			heldRef.current = false;
			// Both Preview and Split render server-side (carve-php) so the preview
			// matches the front end exactly - media embeds show as real players,
			// server-only constructs render faithfully.
			let bibliography = [];
			try { bibliography = attributes.bibliography ? JSON.parse( attributes.bibliography ) : []; } catch ( error ) { bibliography = []; }
			renderPreview(
				source,
				( rendered ) => { setPreviewError( '' ); setHtml( rendered ); },
				setPreviewError,
				attributes.profile || '',
				true,
				'post',
				bibliography,
				attributes.citationMode,
				clientId
			);
		};

		// A bare list marker under the focused cursor would render folded into
		// the item above; the preview keeps its last render until the line changes.
		function holdsPreview( value ) {
			const lists = window.wpCarveListContinuation;
			const ta = taRef.current;
			if ( ! lists || ! lists.holdsPreview || ! ta || ( ta.ownerDocument && ta.ownerDocument.activeElement !== ta ) ) {
				return false;
			}

			return lists.holdsPreview( value, ta.selectionEnd );
		}

		function releaseHold( force ) {
			if ( ! heldRef.current || timer.current || ( ! force && holdsPreview( source ) ) ) {
				return;
			}
			renderNowRef.current();
		}

		useEffect( () => {
			if ( mode === 'visual' || ! showPreview ) {
				return undefined;
			}
			clearTimeout( timer.current );
			// Debounced, so live typing in Split stays responsive.
			timer.current = setTimeout( () => {
				timer.current = null;
				if ( holdsPreview( source ) ) {
					heldRef.current = true;
					return;
				}
				renderNowRef.current();
			}, 200 );
			return () => {
				clearTimeout( timer.current );
				timer.current = null;
			};
		}, [ source, mode, showPreview, attributes.profile, attributes.bibliography, attributes.citationMode ] );

		// Surface the code-block language as the floating badge in Preview/Split
		// (the front-end code-blocks.js does this, but it doesn't run in the
		// editor). The pill CSS renders `pre[data-lang]::after`.
		useEffect( () => {
			if ( mode === 'visual' || ! showPreview || ! previewRef.current ) {
				return;
			}
			// The pane shows the display render: typeset math and initialize
			// diagram canvases after every re-render (both are idempotent).
			if ( window.renderMathInElement ) {
				window.renderMathInElement( previewRef.current, { throwOnError: false } );
			}
			if ( window.wpCarveDiagrams && window.wpCarveDiagrams.run ) {
				// The block canvas is an iframe: pass the preview's document.
				window.wpCarveDiagrams.run( previewRef.current.ownerDocument );
			}
			previewRef.current.querySelectorAll( 'pre > code' ).forEach( ( code ) => {
				const pre = code.parentElement;
				if ( ! pre ) {
					return;
				}
				if ( ! pre.dataset.lang ) {
					const m = ( code.className || '' ).match( /language-([\w+#-]+)/ );
					if ( m && m[ 1 ] !== 'text' ) {
						pre.dataset.lang = m[ 1 ];
					}
				}

				// Match the front-end enhancement: the pre scrolls horizontally,
				// while its title and language stay pinned to this wrapper.
				let wrap = pre.parentElement;
				if ( ! wrap.classList.contains( 'wpcarve-codewrap' ) ) {
					wrap = pre.ownerDocument.createElement( 'div' );
					wrap.className = 'wpcarve-codewrap';
					pre.parentNode.insertBefore( wrap, pre );
					wrap.appendChild( pre );
				}
				if ( pre.dataset.title || pre.title ) {
					wrap.dataset.title = pre.dataset.title || pre.title;
				}
				if ( pre.dataset.lang ) {
					wrap.dataset.lang = pre.dataset.lang;
				}
			} );
		}, [ html, mode, showPreview ] );

		// --- source manipulation (operate on the raw textarea selection) ---
		function setVal( value, selStart, selEnd ) {
			setAttributes( { carve: value } );
			window.requestAnimationFrame( () => {
				const ta = taRef.current;
				if ( ta ) {
					ta.focus();
					ta.selectionStart = selStart;
					ta.selectionEnd = selEnd === undefined ? selStart : selEnd;
				}
			} );
		}

		function sel() {
			const ta = taRef.current;
			if ( ! ta ) {
				return { value: source, start: source.length, end: source.length };
			}
			return { value: source, start: ta.selectionStart, end: ta.selectionEnd };
		}

		// A second click removes the mark rather than doubling the delimiter:
		// `**text**` is literal text in Carve, so wrapping twice would break
		// the markup instead of merely over-applying it. The arithmetic lives
		// in assets/js/inline-toggle.js, shared with the other toolbars.
		function wrap( before, after, placeholder ) {
			const { value, start, end } = sel();
			const next = window.wpCarveInlineToggle.toggle( value, start, end, before, after, placeholder );
			if ( next.refused ) {
				const notices = wp.data.dispatch && wp.data.dispatch( 'core/notices' );
				if ( notices && notices.createNotice ) {
					notices.createNotice( 'info', next.refused, { id: 'wpcarve-inline-toggle', type: 'snackbar' } );
				}
			}
			setVal( next.value, next.start, next.end );
		}

		function insertSelected( before, after, placeholder, selectedText ) {
			const { value, start, end } = sel();
			const chosen = selectedText === undefined ? value.slice( start, end ) : selectedText;
			const content = chosen || placeholder;
			const next = value.slice( 0, start ) + before + content + after + value.slice( end );
			setVal( next, start + before.length, start + before.length + content.length );
		}

		function insertMathSelected() {
			const { value, start, end } = sel();
			const chosen = value.slice( start, end ) || 'x';
			const runs = chosen.match( /`+/g ) || [];
			const width = Math.max( 1, ...runs.map( ( run ) => run.length + 1 ) );
			const fence = '`'.repeat( width );
			const padding = chosen.startsWith( '`' ) || chosen.endsWith( '`' ) ? ' ' : '';
			const markup = '$' + fence + padding + chosen + padding + fence;
			setVal( value.slice( 0, start ) + markup + value.slice( end ), start + markup.length );
		}

		function insertFootnote() {
			const { value, end } = sel();
			setVal( value.slice( 0, end ) + '^[note]' + value.slice( end ), end + 2, end + 6 );
		}

		function insertCitation() {
			const { value, start, end } = sel();
			// Right after a word, `:cite[` is plain text.
			const space = window.wpCarveInlineToggle.afterWord( value, start ) ? ' ' : '';
			insertSelected( space + ':cite[', ']', 'key', value.slice( start, end ).replace( /^@/, '' ) );
		}

		// Source mode: core's media modal, with the URL dialog as the fallback
		// when wp.media is not on the screen. Both the toolbar button and the
		// keyboard shortcut come through here.
		function openImagePicker() {
			const media = window.wpCarveMedia;
			if ( ! media || ! media.available() ) {
				openInsertDialog( 'image' );

				return;
			}
			const selection = sel();
			media.open( {
				fallback: () => openInsertDialog( 'image' ),
				onSelect: ( chosen ) => {
					const markup = media.toSourceAt(
						chosen,
						selection.value.slice( 0, selection.start ),
						selection.value.slice( selection.end )
					);
					setVal(
						selection.value.slice( 0, selection.start ) + markup + selection.value.slice( selection.end ),
						selection.start + markup.length
					);
				},
			} );
		}

		function openInsertDialog( kind ) {
			const selection = sel();
			insertSelectionRef.current = selection;
			setInsertError( '' );
			const chosen = selection.value.slice( selection.start, selection.end );
			setInsertLabel( kind === 'link' || kind === 'image' ? chosen : '' );
			setInsertUrl( kind === 'link' || kind === 'image' ? '' : chosen );
			setInsertDialog( kind );
		}

		function submitInsertDialog() {
			const saved = insertSelectionRef.current;
			if ( ! saved || saved.value !== source ) {
				setInsertError( __( 'The source changed while this dialog was open. Close and try again.', 'carve-markup' ) );
				return;
			}
			const url = insertUrl.trim();
			if ( ! url ) {
				return;
			}
			const escapeText = ( text ) => text.replace( /\\/g, '\\\\' ).replace( /([\[\]])/g, '\\$1' );
			const escapeTarget = ( text ) => encodeURI( text ).replace( /%25([0-9a-fA-F]{2})/g, '%$1' ).replace( /\(/g, '%28' ).replace( /\)/g, '%29' );
			let markup;
			if ( insertDialog === 'link' ) {
				if ( ! insertLabel.trim() ) {
					return;
				}
				markup = '[' + escapeText( insertLabel ) + '](' + escapeTarget( url ) + ')';
			} else if ( insertDialog === 'image' ) {
				markup = '![' + escapeText( insertLabel ) + '](' + escapeTarget( url ) + ')';
			} else {
				// Right after a word, `:media[` is plain text.
				const space = window.wpCarveInlineToggle.afterWord( saved.value, saved.start ) ? ' ' : '';
				markup = space + ':' + insertDialog + '[' + escapeText( url ) + ']';
			}
			setInsertDialog( '' );
			setVal( saved.value.slice( 0, saved.start ) + markup + saved.value.slice( saved.end ), saved.start + markup.length );
		}

		function linePrefix( prefix ) {
			const { value, start, end } = sel();
			const lineStart = value.lastIndexOf( '\n', start - 1 ) + 1;
			const lineEnd = end > start && value[ end - 1 ] === '\n' ? end - 1 : end;
			const seg = value.slice( lineStart, lineEnd );
			const replaced = seg
				.split( '\n' )
				.map( ( l ) => prefix + l )
				.join( '\n' );
			const next = value.slice( 0, lineStart ) + replaced + value.slice( lineEnd );
			setVal( next, lineStart, lineStart + replaced.length );
		}

		function blockWrap( open, close ) {
			const { value, start, end } = sel();
			if ( start === end ) {
				blockInsert( open + '\n\n' + close );
				return;
			}
			const before = value.slice( 0, start );
			const after = value.slice( end );
			const pre = before && ! before.endsWith( '\n\n' ) ? ( before.endsWith( '\n' ) ? '\n' : '\n\n' ) : '';
			const post = after && ! after.startsWith( '\n' ) ? '\n\n' : '';
			const chosen = value.slice( start, end ).replace( /\n$/, '' );
			const marker = /^(`{3,}|:{3,})/.exec( open );
			if ( marker ) {
				const character = marker[ 0 ][ 0 ];
				const longest = chosen.split( '\n' ).reduce( ( width, line ) => {
					const run = line.match( new RegExp( '^' + character + '{3,}' ) );
					return Math.max( width, run ? run[ 0 ].length + 1 : 0 );
				}, marker[ 0 ].length );
				open = character.repeat( longest ) + open.slice( marker[ 0 ].length );
				close = character.repeat( longest );
			}
			const wrapped = open + '\n' + chosen + '\n' + close;
			setVal( before + pre + wrapped + post + after, before.length + pre.length + open.length + 1, before.length + pre.length + open.length + 1 + chosen.length );
		}

		function blockInsert( text ) {
			const { value, end } = sel();
			const before = value.slice( 0, end );
			const after = value.slice( end );
			const pre = before && ! before.endsWith( '\n\n' ) ? ( before.endsWith( '\n' ) ? '\n' : '\n\n' ) : '';
			const post = after && ! after.startsWith( '\n' ) ? '\n\n' : '';
			const next = before + pre + text + post + after;
			const pos = before.length + pre.length + text.length;
			setVal( next, pos, pos );
		}

		// Set (or toggle off) the heading level of the selected lines, replacing
		// any existing `#` or `=` markers instead of stacking more.
		function setHeadingLine( level ) {
			const { value, start, end } = sel();
			const lineStart = value.lastIndexOf( '\n', start - 1 ) + 1;
			const lineEnd = end > start && value[ end - 1 ] === '\n' ? end - 1 : end;
			const seg = value.slice( lineStart, lineEnd );
			const lines = seg.split( '\n' );
			const marker = '#'.repeat( level ) + ' ';
			const exact = new RegExp( '^(?:#{' + level + '}|={' + level + '}) ' );
			const allSame = lines.every( ( l ) => exact.test( l ) );
			const replaced = lines
				.map( ( l ) => {
					const stripped = l.replace( /^(?:#{1,6}|={1,6}(?= ))\s+/, '' );
					return allSame ? stripped : marker + stripped;
				} )
				.join( '\n' );
			const next = value.slice( 0, lineStart ) + replaced + value.slice( lineEnd );
			setVal( next, lineStart, lineStart + replaced.length );
		}

		// Strip Carve inline + line markers from the selection ("clear formatting").
		function stripFormatting() {
			const { value, start, end } = sel();
			if ( start === end ) {
				return;
			}
			const { strip, isHeading } = window.wpCarveInlineToggle;
			const before = start ? value.slice( value.lastIndexOf( '\n', start - 1 ) + 1, start ) : '';
			const midLine = ! /^(?:\s*(?:>\s|[-*]\s+(?:\[[ xX]\]\s+)?|\d+[.)]\s+))*\s*$/.test( before );
			const markers = [];
			let from = start;
			value.slice( start, end ).split( '\n' ).forEach( ( line, index ) => {
				const heading = ! /^\s*=/.test( line ) || isHeading( value, index === 0 ? start - before.length : from ) ? /^\s*(?:#{1,6}|={1,6}(?= ))\s+/ : /^(?!)/;
				const body = index === 0 && midLine ? line : line
					.replace( heading, '' )
					.replace( /^\s*>\s?/, '' )
					.replace( /^\s*[-*+]\s+(\[[ xX]\]\s+)?/, '' )
					.replace( /^\s*\d+\.\s+/, '' );
				markers.push( [ from, from + line.length - body.length ] );
				from += line.length + 1;
			} );
			const seg = strip( value, start, end, markers );
			const next = value.slice( 0, start ) + seg + value.slice( end );
			setVal( next, start, start + seg.length );
		}

		function buildTable( c, r ) {
			const head = '|= ' + Array.from( { length: c }, ( _, i ) => 'Col ' + ( i + 1 ) ).join( ' |= ' ) + ' |';
			const body = Array.from( { length: r }, () =>
				'| ' + Array.from( { length: c }, () => '   ' ).join( ' | ' ) + ' |'
			).join( '\n' );
			return head + '\n' + body;
		}

		function onKeyDown( e ) {
			const lists = window.wpCarveListContinuation;
			if ( lists && lists.isPlainEnter( e.nativeEvent || e ) ) {
				const { value, start, end } = sel();
				const next = start === end ? lists.edit( value, start ) : null;
				if ( next ) {
					e.preventDefault();
					setVal( value.slice( 0, next.from ) + next.text + value.slice( next.to ), next.cursor );
				}
				return;
			}
			if ( ( e.ctrlKey || e.metaKey ) && e.shiftKey && e.key.toLowerCase() === 'p' ) {
				e.preventDefault();
				setCommandOpen( true );
				return;
			}
			// Tab / Shift+Tab nest or un-nest the selected list items, and
			// indent-outdent any other line by two spaces.
			if ( e.key === 'Tab' ) {
				const { value, start, end } = sel();
				const next = lists && ( lists.indent( value, start, end, e.shiftKey )
					|| lists.plainIndent( value, start, end, e.shiftKey ) );
				if ( next ) {
					e.preventDefault();
					setVal( value.slice( 0, next.from ) + next.text + value.slice( next.to ), next.start, next.end );
				}
				return;
			}
			if ( ! ( e.ctrlKey || e.metaKey ) ) {
				return;
			}
			const k = e.key.toLowerCase();
			const code = e.code;
			let handled = true;
			// Only `*`, `/` and code have a bare form in Carve.
			if ( e.shiftKey ) {
				if ( k === 'x' ) {
					wrap( '{~', '~}', 'strike' );
				} else if ( k === 'h' ) {
					wrap( '{=', '=}', 'highlight' );
				} else if ( k === 'e' ) {
					blockWrap( '```', '```' );
				} else if ( k === '.' ) {
					linePrefix( '> ' );
				} else if ( code === 'Digit8' ) {
					linePrefix( '- ' );
				} else if ( code === 'Digit7' ) {
					linePrefix( '1. ' );
				} else if ( k === 'i' ) {
					openImagePicker();
				} else {
					handled = false;
				}
			} else if ( k === 'b' ) {
				wrap( '*', '*', 'bold' );
			} else if ( k === 'i' ) {
				wrap( '/', '/', 'italic' );
			} else if ( k === 'u' ) {
				wrap( '{_', '_}', 'underline' );
			} else if ( k === 'e' ) {
				wrap( '`', '`', 'code' );
			} else if ( k === 'k' ) {
				openInsertDialog( 'link' );
			} else if ( k === '.' ) {
				wrap( '{^', '^}', 'sup' );
			} else if ( k === ',' ) {
				wrap( '{,', ',}', 'sub' );
			} else if ( /^Digit[1-6]$/.test( code ) ) {
				setHeadingLine( Number( code.slice( 5 ) ) );
			} else if ( k === '\\' ) {
				stripFormatting();
			} else {
				handled = false;
			}
			if ( handled ) {
				e.preventDefault();
			}
		}

		function jumpToLine( line ) {
			setMode( 'write' );
			window.requestAnimationFrame( () => {
				const ta = taRef.current;
				if ( ! ta ) return;
				const offset = source.split( '\n' ).slice( 0, Math.max( 0, line - 1 ) ).join( '\n' ).length + ( line > 1 ? 1 : 0 );
				ta.focus();
				ta.selectionStart = offset;
				ta.selectionEnd = offset;
				const lines = Math.max( 1, source.split( '\n' ).length );
				ta.scrollTop = ( line - 1 ) / lines * ta.scrollHeight;
			} );
		}

		const commands = [
			{ label: __( 'Heading 2', 'carve-markup' ), keywords: 'section heading', run: () => setHeadingLine( 2 ) },
			{ label: __( 'Admonition', 'carve-markup' ), keywords: 'note warning callout', run: () => blockWrap( '::: note', ':::' ) },
			{ label: __( 'Code block', 'carve-markup' ), keywords: 'fence snippet', run: () => blockWrap( '```text', '```' ) },
			{ label: __( 'Table', 'carve-markup' ), keywords: 'grid', run: () => blockInsert( buildTable( 3, 2 ) ) },
			{ label: __( 'Citation', 'carve-markup' ), keywords: 'reference bibliography', run: insertCitation },
			{ label: __( 'References list', 'carve-markup' ), keywords: 'bibliography works cited', run: () => blockInsert( '::: references\n:::' ) },
		].filter( ( command ) => ( command.label + ' ' + command.keywords ).toLowerCase().includes( commandQuery.toLowerCase() ) );

		function onPaste( event ) {
			if ( ! cfg.pasteIngest ) {
				return;
			}
			const text = ( event.clipboardData || window.clipboardData ).getData( 'text' );
			if ( ! text ) {
				return;
			}
			// Carve-distinctive structure means the paste already IS Carve -
			// never offer a conversion for it. `[`, `# `, and fenced code are
			// shared with Markdown and must not trigger on their own.
			const carveish = /^:{3,}(\s|$)|^\|=|^\{[.#][\w-]/m.test( text );
			if ( carveish ) {
				return;
			}
			// Only offer conversion on signals a Carve document cannot have:
			// HTML tags, BBCode, double-delimiter Markdown emphasis, setext
			// underlines, or `* ` bullet lists.
			const foreign =
				/<\/?(p|div|h[1-6]|ul|ol|li|strong|em|a|img|pre|code)\b|\[(b|i|u|url|img|code|quote)\b\]|\*\*[^*\n]+\*\*|__[^_\n]+__|^={3,}\s*$|^\*\s+\S/im.test( text );
			if ( ! foreign ) {
				return;
			}
			setIngest( text );
		}

		function ingestNow( raw, from ) {
			// BBCode imports in carve-js only (Carve 0.2): convert it here.
			const importer = window.wpCarveImport;
			const bbcode = from === 'bbcode' || ( ( ! from || from === 'auto' ) && importer && importer.looksLikeBbcode( raw ) );
			if ( bbcode ) {
				if ( ! importer ) {
					return Promise.reject( new Error( __( 'BBCode import needs the in-browser Carve importer, which did not load.', 'carve-markup' ) ) );
				}
				try {
					return Promise.resolve( importer.importBbcode( raw ) );
				} catch ( error ) {
					return Promise.reject( error );
				}
			}
			return wp.apiFetch( {
				url: cfg.restIngest,
				method: 'POST',
				data: { source: raw, from: from || 'auto' },
			} );
		}

		function reportIngestError( error ) {
			const notices = wp.data && wp.data.dispatch( 'core/notices' );
			if ( notices && notices.createErrorNotice ) {
				notices.createErrorNotice( ( error && error.message ) || __( 'The content could not be converted to Carve.', 'carve-markup' ), { type: 'snackbar' } );
			}
		}

		function doPasteIngest() {
			setIngestReport( null );
			ingestNow( ingest, 'auto' )
				.then( ( res ) => {
					setAttributes( { carve: source + res.carve } );
					setIngestReport( res.report || null );
					setIngest( null );
				} )
				.catch( ( error ) => { setIngestReport( null ); setIngest( null ); reportIngestError( error ); } );
		}

		function doImport() {
			setIngestReport( null );
			ingestNow( importText, importFrom )
				.then( ( res ) => {
					blockInsert( res.carve || '' );
					setIngestReport( res.report || null );
					setImportOpen( false );
					setImportText( '' );
				} )
				.catch( ( error ) => { setIngestReport( null ); setImportOpen( false ); reportIngestError( error ); } );
		}

		function moveToDocument() {
			if ( ! cfg.toDocumentUrl || movingToDocument ) {
				return;
			}
			setMovingToDocument( true );
			setMoveError( '' );
			const editor = wp.data && wp.data.dispatch( 'core/editor' );
			const save = editor && editor.savePost ? editor.savePost() : Promise.resolve();
			Promise.resolve( save )
				.then( () => window.location.assign( cfg.toDocumentUrl ) )
				.catch( () => {
					setMovingToDocument( false );
					setMoveError( __( 'Save failed. The post was not converted.', 'carve-markup' ) );
				} );
		}

		// --- toolbar ---
		const toolbar =
			( mode === 'write' || mode === 'split' ) &&
			el(
				BlockControls,
				null,
				el(
					ToolbarGroup,
					null,
					el( ToolbarDropdownMenu, {
						icon: 'heading',
						label: __( 'Heading', 'carve-markup' ),
						controls: [ 1, 2, 3, 4, 5, 6 ].map( ( n ) => ( {
							title: 'H' + n,
							onClick: () => setHeadingLine( n ),
						} ) ),
					} ),
					el( ToolbarButton, { icon: 'editor-bold', title: __( 'Strong (bold)', 'carve-markup' ), onClick: () => wrap( '*', '*', 'bold' ) } ),
					el( ToolbarButton, { icon: 'editor-italic', title: __( 'Emphasis (italic)', 'carve-markup' ), onClick: () => wrap( '/', '/', 'italic' ) } ),
					el( ToolbarButton, { icon: 'editor-underline', title: __( 'Underline', 'carve-markup' ), onClick: () => wrap( '{_', '_}', 'underline' ) } ),
					el( ToolbarButton, { icon: 'editor-code', title: __( 'Inline code', 'carve-markup' ), onClick: () => wrap( '`', '`', 'code' ) } ),
					el( ToolbarButton, { icon: 'admin-links', title: __( 'Link', 'carve-markup' ), onClick: () => openInsertDialog( 'link' ) } ),
					el( ToolbarButton, { icon: 'format-image', title: __( 'Image', 'carve-markup' ), onClick: openImagePicker } )
				),
				el(
					ToolbarGroup,
					null,
					el( ToolbarDropdownMenu, {
						icon: 'editor-ul',
						label: __( 'List', 'carve-markup' ),
						controls: [
							{ title: __( 'Bullet list', 'carve-markup' ), onClick: () => linePrefix( '- ' ) },
							{ title: __( 'Ordered list', 'carve-markup' ), onClick: () => linePrefix( '1. ' ) },
							{ title: __( 'Task list', 'carve-markup' ), onClick: () => linePrefix( '- [ ] ' ) },
						],
					} ),
					el( ToolbarButton, { icon: 'editor-quote', title: __( 'Blockquote', 'carve-markup' ), onClick: () => linePrefix( '> ' ) } ),
					el( ToolbarButton, { icon: 'editor-table', title: __( 'Table', 'carve-markup' ), onClick: () => setTableOpen( true ) } ),
					el( ToolbarButton, { icon: 'editor-code', title: __( 'Code block', 'carve-markup' ), onClick: () => blockWrap( '```', '```' ) } ),
					el( ToolbarDropdownMenu, {
						icon: 'info',
						label: __( 'Admonition', 'carve-markup' ),
						controls: ADMONITIONS.map( ( t ) => ( {
							title: cap( t ),
							onClick: () => blockWrap( '::: ' + t, ':::' ),
						} ) ),
					} ),
					el( ToolbarDropdownMenu, {
						icon: 'format-video',
						label: __( 'Media embed', 'carve-markup' ),
						controls: [
							{ title: 'YouTube', onClick: () => openInsertDialog( 'youtube' ) },
							{ title: 'Vimeo', onClick: () => openInsertDialog( 'vimeo' ) },
							{ title: __( 'Auto (URL)', 'carve-markup' ), onClick: () => openInsertDialog( 'media' ) },
						],
					} ),
					el( ToolbarButton, { icon: 'minus', title: __( 'Divider', 'carve-markup' ), onClick: () => blockInsert( '***' ) } )
				),
				el(
					ToolbarGroup,
					null,
					el( ToolbarButton, { icon: 'format-aside', title: __( 'Footnote', 'carve-markup' ), onClick: insertFootnote } ),
					el( ToolbarDropdownMenu, {
						icon: 'calculator',
						label: __( 'Math', 'carve-markup' ),
						controls: [
							{ title: __( 'Inline math', 'carve-markup' ), onClick: insertMathSelected },
							{ title: __( 'Display math', 'carve-markup' ), onClick: () => blockInsert( '$$`x`' ) },
						],
					} ),
					el( ToolbarButton, { icon: 'book', title: __( 'Citation', 'carve-markup' ), onClick: insertCitation } ),
					el( ToolbarButton, { icon: 'editor-justify', title: __( 'Definition list', 'carve-markup' ), onClick: () => blockInsert( ':: Term\n:  Definition' ) } ),
					el( ToolbarButton, { icon: 'editor-removeformatting', title: __( 'Clear formatting', 'carve-markup' ), onClick: stripFormatting } )
				)
			);

		// --- mode tabs ---
		const modes = [ [ 'write', __( 'Write', 'carve-markup' ) ], [ 'split', __( 'Split', 'carve-markup' ) ] ];
		if ( hasVisual ) {
			modes.push( [ 'visual', __( 'Visual', 'carve-markup' ) ] );
		}
		modes.push( [ 'preview', __( 'Preview', 'carve-markup' ) ] );

		const tabs = el(
			'div',
			{ className: 'wpcarve-modes' },
			el(
				ButtonGroup,
				null,
				modes.map( ( [ m, label ] ) =>
					el(
						Button,
						{
							key: m,
							size: 'small',
							variant: mode === m ? 'primary' : 'secondary',
							isPressed: mode === m,
							onClick: () => setMode( m ),
						},
						label
					)
				)
			),
			el(
				Button,
				{
					size: 'small',
					variant: 'tertiary',
					className: 'wpcarve-fullscreen-toggle',
					isPressed: fullscreen,
					onClick: toggleFullscreen,
					icon: fullscreen ? 'fullscreen-exit-alt' : 'fullscreen-alt',
					label: fullscreen ? __( 'Exit full screen', 'carve-markup' ) : __( 'Full screen', 'carve-markup' ),
					showTooltip: true,
				},
				fullscreen ? __( 'Exit full screen', 'carve-markup' ) : __( 'Full screen', 'carve-markup' )
			)
		);

		// In Write (stacked) mode the source grows with its content; Split mode
		// keeps a fixed, scrollable box so the scroll-sync below works.
		useEffect( () => {
			const ta = taRef.current;
			if ( ! ta || mode === 'split' ) {
				if ( ta ) {
					ta.style.height = '';
					ta.style.overflowY = '';
				}
				return;
			}
			const grow = () => {
				ta.style.height = 'auto';
				// Cap the autogrow so a long document does not stretch the block
				// past the viewport and push the mode tabs far above the edit
				// point. Beyond the cap the textarea scrolls internally. The
				// floor matches the CSS min-height (18em); full screen gets more
				// room since that mode is for focused, long-form editing.
				const cap = Math.max( 288, ( fullscreen ? 0.85 : 0.6 ) * window.innerHeight );
				const full = ta.scrollHeight + 2;
				ta.style.height = Math.min( full, cap ) + 'px';
				ta.style.overflowY = full > cap ? 'auto' : 'hidden';
			};
			grow();
			// Recompute against the current viewport height on resize.
			window.addEventListener( 'resize', grow );
			return () => window.removeEventListener( 'resize', grow );
		}, [ source, mode, fullscreen ] );

		// In Split mode, scrolling the source scrolls the preview proportionally.
		function syncScroll() {
			if ( highlightRef.current && taRef.current ) {
				highlightRef.current.scrollTop = taRef.current.scrollTop;
				highlightRef.current.scrollLeft = taRef.current.scrollLeft;
			}
			if ( mode !== 'split' ) {
				return;
			}
			const ta = taRef.current;
			const pv = previewRef.current;
			if ( ! ta || ! pv ) {
				return;
			}
			const ratio = ta.scrollTop / Math.max( 1, ta.scrollHeight - ta.clientHeight );
			pv.scrollTop = ratio * Math.max( 0, pv.scrollHeight - pv.clientHeight );
		}

		const sourceInput = el( 'textarea', {
			ref: taRef,
			className: 'wpcarve-source',
			'aria-label': __( 'Carve source', 'carve-markup' ),
			value: source,
			spellCheck: false,
			rows: mode === 'split' ? 18 : 12,
			onChange: ( e ) => setAttributes( { carve: e.target.value } ),
			onKeyDown,
			onPaste,
			onScroll: syncScroll,
			onSelect: () => releaseHold( false ),
			onBlur: () => releaseHold( true ),
		} );
		const sourceField = highlighter
			? el( 'div', { className: 'wpcarve-highlight-editor has-highlight' },
				el( 'pre', {
					ref: highlightRef,
					className: 'wpcarve-highlight-layer',
					'aria-hidden': 'true',
					dangerouslySetInnerHTML: { __html: highlightedRef.current.html + '\n' },
				} ),
				sourceInput,
			)
			: sourceInput;

		const previewField = previewError
			? el( Notice, { status: 'error', isDismissible: false }, previewError )
			: el( 'div', {
				ref: previewRef,
				className: 'wpcarve wpcarve-preview',
				dangerouslySetInnerHTML: { __html: html },
			} );

		let body;
		if ( mode === 'visual' ) {
			body = el( VisualMode, {
				attributes,
				setAttributes,
				approved: visualApproved,
				onApprove: () => setVisualApproved( true ),
				onExit: () => setMode( 'write' ),
			} );
		} else if ( mode === 'preview' ) {
			body = previewField;
		} else if ( mode === 'split' ) {
			body = el( 'div', { className: 'wpcarve-split' }, sourceField, previewField );
		} else {
			body = sourceField;
		}

		const words = source.trim() ? source.trim().split( /\s+/ ).length : 0;
		const topLevelBlocks = wp.data && wp.data.select( 'core/block-editor' )
			? wp.data.select( 'core/block-editor' ).getBlocks()
			: [];
		const canMoveToDocument = !! cfg.toDocumentUrl
			&& topLevelBlocks.length === 1
			&& topLevelBlocks[ 0 ].name === 'carve/markup';

		const blockClassName = ( blockProps.className || '' )
			+ ( mode === 'split' ? ' is-carve-split-mode' : '' )
			+ ( fullscreen ? ' is-carve-fullscreen' : '' );

		return el(
			'div',
			{ ...blockProps, className: blockClassName },
			toolbar,
			el(
				InspectorControls,
				null,
				el(
					PanelBody,
					{ title: __( 'Tools', 'carve-markup' ), initialOpen: true },
					el( SelectControl, {
						label: __( 'Content profile', 'carve-markup' ),
						help: __( 'Override the site default for this block.', 'carve-markup' ),
						value: attributes.profile || '',
						options: [
							{ label: __( 'Default (site setting)', 'carve-markup' ), value: '' },
							{ label: __( 'Full', 'carve-markup' ), value: 'full' },
							{ label: __( 'Article', 'carve-markup' ), value: 'article' },
							{ label: __( 'Comment', 'carve-markup' ), value: 'comment' },
							{ label: __( 'Minimal', 'carve-markup' ), value: 'minimal' },
							{ label: __( 'None', 'carve-markup' ), value: 'none' },
						],
						onChange: ( profile ) => setAttributes( { profile } ),
						__nextHasNoMarginBottom: true,
					} ),
					el( 'p', { className: 'wpcarve-count' }, words + ' ' + __( 'words', 'carve-markup' ) ),
					cfg.pasteIngest &&
						el(
							Button,
							{ variant: 'secondary', size: 'small', onClick: () => setImportOpen( true ) },
							__( 'Import & convert…', 'carve-markup' )
						),
					cfg.pasteIngest && ' ',
					el(
						Button,
						{ variant: 'secondary', size: 'small', isDestructive: true, onClick: () => setAttributes( { carve: '' } ) },
						__( 'Clear', 'carve-markup' )
					),
					canMoveToDocument && ' ',
					canMoveToDocument &&
						el(
							Button,
							{ variant: 'secondary', size: 'small', isBusy: movingToDocument, disabled: movingToDocument, onClick: moveToDocument },
							__( 'Move to Carve Document', 'carve-markup' )
						),
					moveError && el( Notice, { status: 'error', isDismissible: false }, moveError )
				),
				el(
					PanelBody,
					{ title: __( 'Carve syntax', 'carve-markup' ), initialOpen: false },
					el(
						'ul',
						{ className: 'wpcarve-cheat' },
						[
							'*strong*  /emphasis/  {_underline_}  `code`',
							'{~strike~}  {^sup^}  {,sub,}',
							'# Heading   > quote',
							[ '***', __( 'Divider', 'carve-markup' ) ],
							'- bullet   1. ordered   - [ ] task',
							'[text](url)   ![alt](url)',
							[ '::: note\ntext\n:::', __( 'Admonition', 'carve-markup' ) ],
							':youtube[ID]  :media[url]',
							'^[footnote]   $`math`   :cite[key]',
							[ ':: term\n:  definition', __( 'Definition list', 'carve-markup' ) ],
						].map( ( line, i ) => {
							const [ code, label ] = [].concat( line );

							return el( 'li', { key: i }, label && el( 'div', null, label ), el( 'code', null, code ) );
						} )
					)
				),
				el(
					PanelBody,
					{ title: __( 'Keyboard shortcuts', 'carve-markup' ), initialOpen: false },
					el(
						'ul',
						{ className: 'wpcarve-cheat' },
						[
							[ 'Ctrl/Cmd + B', __( 'Strong', 'carve-markup' ) ],
							[ 'Ctrl/Cmd + I', __( 'Emphasis', 'carve-markup' ) ],
							[ 'Ctrl/Cmd + U', __( 'Underline', 'carve-markup' ) ],
							[ 'Ctrl/Cmd + E', __( 'Inline code', 'carve-markup' ) ],
							[ 'Ctrl/Cmd + K', __( 'Link', 'carve-markup' ) ],
							[ 'Ctrl/Cmd + .', __( 'Superscript', 'carve-markup' ) ],
							[ 'Ctrl/Cmd + ,', __( 'Subscript', 'carve-markup' ) ],
							[ 'Ctrl/Cmd + 1…6', __( 'Heading level', 'carve-markup' ) ],
							[ 'Ctrl/Cmd + Shift + X', __( 'Strikethrough', 'carve-markup' ) ],
							[ 'Ctrl/Cmd + Shift + H', __( 'Highlight', 'carve-markup' ) ],
							[ 'Ctrl/Cmd + Shift + E', __( 'Code block', 'carve-markup' ) ],
							[ 'Ctrl/Cmd + Shift + .', __( 'Blockquote', 'carve-markup' ) ],
							[ 'Ctrl/Cmd + Shift + 8', __( 'Bullet list', 'carve-markup' ) ],
							[ 'Ctrl/Cmd + Shift + 7', __( 'Ordered list', 'carve-markup' ) ],
							[ 'Ctrl/Cmd + Shift + I', __( 'Image', 'carve-markup' ) ],
							[ 'Tab / Shift + Tab', __( 'Indent / outdent', 'carve-markup' ) ],
						].map( ( [ keys, label ], i ) =>
							el( 'li', { key: i }, el( 'code', null, keys ), ' — ' + label )
						)
					)
				)
				,
				el(
					PanelBody,
					{ title: __( 'Document health', 'carve-markup' ), initialOpen: true },
					workbench.diagnostics.length === 0
						? el( Notice, { status: 'success', isDismissible: false }, __( 'No document problems found.', 'carve-markup' ) )
						: el( 'ul', { className: 'wpcarve-workbench-list' }, workbench.diagnostics.map( ( item, i ) =>
							el( 'li', { key: item.rule + i },
								el( Button, { variant: 'link', onClick: () => jumpToLine( item.line ) }, 'L' + item.line + ' · ' + item.message )
							)
						) )
				),
				el(
					PanelBody,
					{ title: __( 'Navigator', 'carve-markup' ), initialOpen: true },
					workbench.outline.length
						? el( 'ol', { className: 'wpcarve-outline' }, workbench.outline.map( ( item, i ) =>
							el( 'li', { key: i, style: { paddingLeft: ( item.level - 1 ) * 10 + 'px' } },
								el( Button, { variant: 'link', onClick: () => jumpToLine( item.line ) }, item.text || __( 'Untitled heading', 'carve-markup' ) )
							)
						) )
						: el( 'p', null, __( 'Add headings to build an outline.', 'carve-markup' ) ),
					el( Button, { variant: 'secondary', size: 'small', onClick: () => setCommandOpen( true ) }, __( 'Open command palette', 'carve-markup' ) ),
					el( 'p', { className: 'description' }, 'Ctrl/Cmd + Shift + P' )
				),
				el(
					PanelBody,
					{ title: __( 'Semantic changes', 'carve-markup' ), initialOpen: false },
					changes.length === 0
						? el( 'p', null, __( 'No structural changes since the last save.', 'carve-markup' ) )
						: el( 'ul', { className: 'wpcarve-workbench-list' }, changes.slice( 0, 30 ).map( ( change, i ) =>
							el( 'li', { key: i }, cap( change.kind ) + ' ' + change.type + ( change.detail ? ': ' + change.detail : '' ) )
						) )
				),
				el(
					PanelBody,
					{ title: __( 'Citations', 'carve-markup' ), initialOpen: false },
					el( SelectControl, {
						label: __( 'Citation style', 'carve-markup' ), value: attributes.citationMode || 'numbered',
						options: [ { label: __( 'Numbered', 'carve-markup' ), value: 'numbered' }, { label: __( 'Author–date', 'carve-markup' ), value: 'author-date' } ],
						onChange: ( citationMode ) => setAttributes( { citationMode } ),
					} ),
					el( TextareaControl, {
						label: 'CSL-JSON', value: attributes.bibliography || '', rows: 7,
						help: __( 'Paste a CSL-JSON array. Entries are resolved by their id.', 'carve-markup' ),
						onChange: ( bibliography ) => {
							setAttributes( { bibliography } );
							try { if ( bibliography ) JSON.parse( bibliography ); setBibliographyError( '' ); } catch ( error ) { setBibliographyError( error.message ); }
						},
					} ),
					bibliographyError && el( Notice, { status: 'error', isDismissible: false }, bibliographyError ),
					el( 'p', null, workbench.citations.length + ' ' + __( 'citation keys used', 'carve-markup' ) + ' · ' + workbench.bibliography.length + ' ' + __( 'library entries', 'carve-markup' ) )
				)
			),
			tabs,
			ingestReport && ingestReport.diagnostics && ingestReport.diagnostics.some(
				( item ) => ! [ 'preserved', 'normalized' ].includes( item.fidelity )
			) &&
				el(
					Notice,
					{ status: 'warning', isDismissible: true, onRemove: () => setIngestReport( null ) },
					__( 'Import completed with fidelity findings. Review the converted source before saving.', 'carve-markup' ),
					el( 'ul', null, ingestReport.diagnostics.filter(
						( item ) => ! [ 'preserved', 'normalized' ].includes( item.fidelity )
					).map( ( item, index ) =>
						el( 'li', { key: item.code + '-' + index }, item.message )
					) )
				),
			ingest &&
				el(
					Notice,
					{ status: 'info', isDismissible: true, onRemove: () => setIngest( null ) },
					__( 'Pasted content looks like Markdown/Djot/HTML/BBCode.', 'carve-markup' ),
					' ',
					el( Button, { variant: 'primary', size: 'small', onClick: doPasteIngest }, __( 'Convert to Carve', 'carve-markup' ) )
				),
			body,
			insertDialog && el(
				Modal,
				{
					title: insertDialog === 'link' ? __( 'Add link', 'carve-markup' )
						: insertDialog === 'image' ? __( 'Add image', 'carve-markup' )
						: __( 'Add media embed', 'carve-markup' ),
					onRequestClose: () => setInsertDialog( '' ),
				},
				el( 'form', { onSubmit: ( event ) => { event.preventDefault(); submitInsertDialog(); } },
					insertError && el( Notice, { status: 'error', isDismissible: false }, insertError ),
					( insertDialog === 'link' || insertDialog === 'image' ) && el( TextControl, {
						label: insertDialog === 'link' ? __( 'Link text', 'carve-markup' ) : __( 'Alt text', 'carve-markup' ),
						value: insertLabel,
						onChange: setInsertLabel,
					} ),
					el( TextControl, {
						label: insertDialog === 'youtube' ? __( 'YouTube video ID', 'carve-markup' )
							: insertDialog === 'vimeo' ? __( 'Vimeo video ID', 'carve-markup' )
							: __( 'URL', 'carve-markup' ),
						value: insertUrl,
						onChange: setInsertUrl,
						autoFocus: true,
					} ),
					el( Button, {
						type: 'submit',
						variant: 'primary',
						disabled: ! insertUrl.trim() || ( insertDialog === 'link' && ! insertLabel.trim() ),
					}, __( 'Insert', 'carve-markup' ) )
				)
			),
			commandOpen && el(
				Modal,
				{ title: __( 'Insert Carve construct', 'carve-markup' ), onRequestClose: () => setCommandOpen( false ) },
				el( TextControl, { label: __( 'Search commands', 'carve-markup' ), value: commandQuery, onChange: setCommandQuery, autoFocus: true } ),
				el( 'div', { className: 'wpcarve-command-list' }, commands.map( ( command ) => el( Button, {
					key: command.label, variant: 'secondary', onClick: () => { command.run(); setCommandOpen( false ); setCommandQuery( '' ); },
				}, command.label ) ) )
			),
			tableOpen &&
				el(
					Modal,
					{ title: __( 'Insert table', 'carve-markup' ), onRequestClose: () => setTableOpen( false ) },
					el( RangeControl, { label: __( 'Columns', 'carve-markup' ), value: cols, min: 1, max: 8, onChange: setCols } ),
					el( RangeControl, { label: __( 'Rows', 'carve-markup' ), value: rows, min: 1, max: 20, onChange: setRows } ),
					el(
						Button,
						{ variant: 'primary', onClick: () => { blockInsert( buildTable( cols, rows ) ); setTableOpen( false ); } },
						__( 'Insert', 'carve-markup' )
					)
				),
			importOpen &&
				el(
					Modal,
					{ title: __( 'Import & convert', 'carve-markup' ), onRequestClose: () => setImportOpen( false ) },
					el( SelectControl, {
						label: __( 'Source format', 'carve-markup' ),
						value: importFrom,
						options: [
							{ label: __( 'Auto-detect', 'carve-markup' ), value: 'auto' },
							{ label: 'Markdown', value: 'markdown' },
							{ label: 'Djot', value: 'djot' },
							{ label: 'BBCode', value: 'bbcode' },
							{ label: 'HTML', value: 'html' },
						],
						onChange: setImportFrom,
						__nextHasNoMarginBottom: true,
					} ),
					el( TextareaControl, {
						label: __( 'Paste source to convert', 'carve-markup' ),
						value: importText,
						onChange: setImportText,
						rows: 8,
						__nextHasNoMarginBottom: true,
					} ),
					el(
						Button,
						{ variant: 'primary', disabled: ! importText, onClick: doImport },
						__( 'Convert & insert', 'carve-markup' )
					)
				)
		);
	}

	registerBlockType( 'carve/markup', {
		edit: Edit,
		save: () => null, // dynamic (server-rendered)
	} );

	function NativeFragmentEdit( props ) {
		const { attributes, setAttributes, name, clientId } = props;
		const [ html, setHtml ] = useState( '' );
		const timer = useRef( null );
		const labels = {
			'carve/admonition': __( 'Admonition source', 'carve-markup' ),
			'carve/code-group': __( 'Code group source', 'carve-markup' ),
			'carve/table-spans': __( 'Table with spans source', 'carve-markup' ),
		};
		const help = {
			'carve/admonition': __( 'Use a ::: note, tip, warning, or danger container. Nested Carve remains editable as source.', 'carve-markup' ),
			'carve/code-group': __( 'Put fenced code blocks directly inside a code-group container; each language becomes a tab.', 'carve-markup' ),
			'carve/table-spans': __( 'Use Carve table markers, including ^ for row spans and < for column spans.', 'carve-markup' ),
		};
		const examples = {
			'carve/admonition': '::: note\nWrite the note here.\n:::\n',
			'carve/code-group': '::: code-group\n``` php\n$a = 1;\n```\n\n``` js\nconst a = 1;\n```\n:::\n',
			'carve/table-spans': '|= Heading |= Value |\n| Group | First |\n| ^ | Second |\n| Wide | < |\n',
		};
		useEffect( () => {
			clearTimeout( timer.current );
			timer.current = setTimeout( () => renderPreview( attributes.carve || '', setHtml, undefined, '', false, 'post', [], '', clientId ), 150 );
			return () => clearTimeout( timer.current );
		}, [ attributes.carve ] );
		return el(
			'div',
			useBlockProps( { className: 'wpcarve-native-block' } ),
			el( HighlightedTextarea, {
				label: labels[ name ],
				help: help[ name ],
				value: attributes.carve || '',
				placeholder: examples[ name ],
				onChange: ( carve ) => setAttributes( { carve } ),
				rows: 10,
			} ),
			el( 'div', {
				className: 'wpcarve wpcarve-preview',
				dangerouslySetInnerHTML: { __html: html },
			} )
		);
	}

	[
		[ 'carve/admonition', __( 'Carve Admonition', 'carve-markup' ), 'info' ],
		[ 'carve/code-group', __( 'Carve Code Group', 'carve-markup' ), 'editor-code' ],
		[ 'carve/table-spans', __( 'Carve Table with Spans', 'carve-markup' ), 'editor-table' ],
	].forEach( ( [ name, title, icon ] ) => registerBlockType( name, {
		apiVersion: 3,
		title,
		category: 'text',
		icon,
		description: __( 'A focused Carve construct with source-preserving server preview.', 'carve-markup' ),
		attributes: { carve: { type: 'string', default: '' } },
		supports: { html: false },
		edit: NativeFragmentEdit,
		save: () => null,
	} ) );

	function SlidesEdit( props ) {
		const { attributes, setAttributes } = props;
		const blockProps = useBlockProps( {
			className: 'wpcarve-slides-editor',
		} );

		return el(
			'div',
			blockProps,
			el(
				InspectorControls,
				null,
				el(
					PanelBody,
					{ title: __( 'Presentation', 'carve-markup' ), initialOpen: true },
					el( SelectControl, {
						label: __( 'Theme', 'carve-markup' ),
						value: attributes.theme || 'signal',
						options: [
							{ label: __( 'Signal', 'carve-markup' ), value: 'signal' },
							{ label: __( 'Paper', 'carve-markup' ), value: 'paper' },
							{ label: __( 'Night', 'carve-markup' ), value: 'night' },
						],
						onChange: ( theme ) => setAttributes( { theme } ),
						__nextHasNoMarginBottom: true,
					} ),
					el( SelectControl, {
						label: __( 'Layout', 'carve-markup' ),
						value: attributes.layout || 'standard',
						options: [
							{ label: __( 'Standard', 'carve-markup' ), value: 'standard' },
							{ label: __( 'Wide', 'carve-markup' ), value: 'wide' },
							{ label: __( 'Compact', 'carve-markup' ), value: 'compact' },
						],
						onChange: ( layout ) => setAttributes( { layout } ),
						__nextHasNoMarginBottom: true,
					} )
				)
			),
			el( HighlightedTextarea, {
				label: __( 'Carve slide source', 'carve-markup' ),
				help: __( 'Separate slides with a standalone --- line.', 'carve-markup' ),
				value: attributes.carve || '',
				onChange: ( carve ) => setAttributes( { carve } ),
				rows: 14,
			} ),
			el(
				'div',
				{ className: 'wpcarve-slides-preview-frame' },
				el( ServerSideRender, {
					block: 'carve/slides',
					attributes,
				} )
			)
		);
	}

	registerBlockType( 'carve/slides', {
		edit: SlidesEdit,
		save: () => null,
	} );
} )( window.wp, window.wpCarve );
