/* Toggle arithmetic for the inline-mark toolbar buttons, shared by the block
   source editor, the classic source editor and the comment toolbar.

   The editors load the Carve engine, so the marks come from its tree. Without
   it (the public comment form, or live preview switched off) a plain match
   within the paragraph finds the marks that hold no other one of their kind.

   A click removes one whole mark or adds one. A wrap that would not read back
   as a mark, or would break another construct, is not written; the result then
   carries `refused`, the text that tells the author why. */
( function () {
	'use strict';

	// Not `[\p{L}\p{N}]$`: V8 14 misses letters outside the BMP there.
	const WORD_BEFORE = /(?:\p{L}|\p{N})$/u;
	const WORD_AFTER = /^[\p{L}\p{N}]/u;
	const TYPES = {
		strong: '*',
		emphasis: '/',
		underline: '_',
		strike: '~',
		highlight: '=',
		superscript: '^',
		subscript: ',',
		code: '`',
	};
	const TEXT = [ 'text', 'smart_punctuation' ];
	// Directives whose content is an address or a key.
	const LITERAL = [ 'media', 'youtube', 'vimeo', 'cite' ];

	function afterWord( value, index ) {
		return WORD_BEFORE.test( value.slice( Math.max( 0, index - 2 ), index ) );
	}

	function beforeWord( value, index ) {
		return WORD_AFTER.test( value.slice( index, index + 2 ) );
	}

	function lineStart( value, index ) {
		return index > 0 ? value.lastIndexOf( '\n', index - 1 ) + 1 : 0;
	}

	// Engine positions count UTF-8 bytes.
	function byteIndex( value ) {
		if ( ! /[^\0-\x7f]/.test( value ) ) {
			return ( byte ) => byte;
		}
		const indexes = [];
		let index = 0;
		for ( const character of value ) {
			const code = character.codePointAt( 0 );
			const bytes = code < 0x80 ? 1 : code < 0x800 ? 2 : code < 0x10000 ? 3 : 4;
			for ( let i = 0; i < bytes; i++ ) {
				indexes.push( index );
			}
			index += character.length;
		}
		indexes.push( index );

		return ( byte ) => indexes[ byte ];
	}

	// Where the delimiters of a mark node lie; attributes may follow the closer.
	function markSpan( value, node, mark, at ) {
		const openStart = at( node.pos.startOffset );
		if ( mark === '`' ) {
			const code = /^(`+)[\s\S]*?[^`]\1(?!`)/.exec( value.slice( openStart, at( node.pos.endOffset ) ) );

			return code && {
				mark: mark,
				openStart: openStart,
				openEnd: openStart + code[ 1 ].length,
				closeStart: openStart + code[ 0 ].length - code[ 1 ].length,
				closeEnd: openStart + code[ 0 ].length,
			};
		}
		const last = node.children?.at( -1 );
		const length = value[ openStart ] === '{' ? 2 : 1;
		const closeStart = last?.pos ? at( last.pos.endOffset ) : -1;
		if ( value.slice( closeStart, closeStart + length ) !== ( length === 2 ? mark + '}' : mark ) ) {
			return null;
		}

		return { mark: mark, openStart: openStart, openEnd: openStart + length, closeStart: closeStart, closeEnd: closeStart + length };
	}

	// All marks, inner ones before the ones around them, and the place of
	// everything else that a wrap must not break.
	let last = null;
	function read( value ) {
		if ( last?.value === value && last.engine === window.wpCarveEngine ) {
			return last;
		}
		const marks = [];
		const parts = [];
		const headings = new Set();
		const engine = window.wpCarveEngine;
		if ( engine?.parse ) {
			const at = byteIndex( value );
			const walk = ( node ) => {
				const content = node.type === 'inline_extension' && LITERAL.includes( node.name ) ? {} : node;
				Object.values( content ).forEach( ( child ) => {
					if ( Array.isArray( child ) ) {
						child.forEach( ( item ) => item?.type && walk( item ) );
					} else if ( child?.type ) {
						walk( child );
					}
				} );
				if ( ! node.pos || TEXT.includes( node.type ) ) {
					return;
				}
				if ( node.type === 'heading' ) {
					// Attributes may stand on lines above the marker, more text on lines below.
					const first = node.children?.find( ( child ) => child.pos );
					headings.add( lineStart( value, at( first ? first.pos.startOffset : node.pos.endOffset ) ) );
				}
				const mark = Object.hasOwn( TYPES, node.type ) ? TYPES[ node.type ] : '';
				const span = mark && markSpan( value, node, mark, at );
				if ( span ) {
					marks.push( span );
				}
				parts.push( { type: node.type, start: at( node.pos.startOffset ), end: at( node.pos.endOffset ) } );
			};
			walk( engine.parse( value ) );
		} else {
			Object.entries( TYPES ).forEach( ( [ type, mark ] ) => lineMarks( value, mark ).forEach( ( span ) => {
				marks.push( span );
				parts.push( { type: type, start: span.openStart, end: span.closeEnd } );
			} ) );
		}

		last = { value: value, engine: engine, marks: marks, parts: parts, headings: headings };

		return last;
	}

	// A line break inside a paragraph: no blank line and no block marker follows.
	const SOFT = '\\n(?![ \\t]*(?:\\r?\\n|$|[>|]|\\*{3,}[ \\t]*(?:\\r?\\n|$)|:::?|```|#{1,6} |={1,6} |[-*+] |\\w+[.)] ))';

	function lineMarks( value, mark ) {
		const c = mark === '^' ? '\\^' : mark;
		const text = `(?:\\\\.|\`[^\`\\n]*\`|(?!\\{[${ c }]|[${ c }]\\})[^\\\\\`\\n]|${ SOFT })+`;
		const braced = `(?<!\\\\)(?<open>\\{[${ c }])${ text }[${ c }]\\}`;
		const bare = `(?<![\\p{L}\\p{N}\\\\{${ c }])(?<bare>[${ c }])(?!\\{[${ c }])[^\\s${ c }](?:(?:[^\\n${ c }]|${ SOFT })*[^\\s\\\\{${ c }])?[${ c }](?![\\p{L}\\p{N}}${ c }])`;
		const pattern = mark === '`'
			? /(?<open>(?<!`)`+(?!`))[^\n]*?[^`\n]\k<open>(?!`)/g
			: new RegExp( mark === '*' || mark === '/' ? braced + '|' + bare : braced, 'gu' );

		const heading = ( match, index ) => match.includes( '\n' )
			&& /^[ \t>]*(?:#{1,6}|={1,6}) /.test( value.slice( lineStart( value, index ), index ) + 'x' );

		return [ ...value.matchAll( pattern ) ].filter( ( { 0: match, index } ) => ! heading( match, index ) ).map( ( { 0: match, index, groups } ) => {
			const length = ( groups.open || groups.bare ).length;

			return { mark: mark, openStart: index, openEnd: index + length, closeStart: index + match.length - length, closeEnd: index + match.length };
		} );
	}

	// The text of a mark without the space that keeps a backtick off the fence.
	function inside( value, span ) {
		const content = value.slice( span.openEnd, span.closeStart );
		const padded = span.mark === '`' && content.length > 2 && content.startsWith( ' ' ) && content.endsWith( ' ' )
			&& ( content[ 1 ] === '`' || content[ content.length - 2 ] === '`' );

		return { start: span.openEnd + ( padded ? 1 : 0 ), end: span.closeStart - ( padded ? 1 : 0 ) };
	}

	function remove( value, span, caret ) {
		const inner = inside( value, span );
		const next = value.slice( 0, span.openStart ) + value.slice( inner.start, inner.end ) + value.slice( span.closeEnd );
		const end = span.openStart + inner.end - inner.start;
		if ( caret === undefined ) {
			return { value: next, start: span.openStart, end: end };
		}
		const at = Math.min( Math.max( span.openStart, caret - ( inner.start - span.openStart ) ), end );

		return { value: next, start: at, end: at };
	}

	function delimiters( value, start, end, before, after, content ) {
		const mark = before[ before.length - 1 ];
		if ( mark === '`' ) {
			const runs = content.match( /`+/g ) || [];
			const fence = '`'.repeat( Math.max( 1, ...runs.map( ( found ) => found.length + 1 ) ) );
			const padding = content.startsWith( '`' ) || content.endsWith( '`' ) ? ' ' : '';

			return [ fence + padding, padding + fence ];
		}
		// A bare `*` or `/` is text next to a letter or digit.
		if (
			before.length === 1
			&& (
				afterWord( value, start ) || beforeWord( value, end )
				|| /^\s|\s$/.test( content ) || content.includes( mark )
				|| [ mark, '{' ].includes( value[ start - 1 ] ) || [ mark, '}' ].includes( value[ end ] )
			)
		) {
			return [ '{' + mark, mark + '}' ];
		}

		return [ before, after ];
	}

	// Whether the wrap gave the mark and kept every construct that was there.
	function reads( source, next, mark, start, end, open, close ) {
		// The match without the engine does not see that two marks overlap.
		if ( source.parts.some( ( part ) => ( part.start < start && part.end > start && part.end < end )
			|| ( part.start > start && part.start < end && part.end > end ) ) ) {
			return false;
		}
		const written = read( next );
		const closeEnd = end + open.length + close.length;
		if ( ! written.marks.some( ( span ) => span.mark === mark && span.openStart === start && span.closeEnd === closeEnd ) ) {
			return false;
		}
		const places = new Set( written.parts.map( ( part ) => part.type + ':' + part.start + ':' + part.end ) );
		// A part that touches an edge of the selection may lie in the wrap or around it.
		const starts = ( at ) => at === start ? [ at, at + open.length ] : [ at < start ? at : at + open.length + ( at >= end ? close.length : 0 ) ];
		const ends = ( at ) => at === end ? [ at + open.length, closeEnd ] : [ at <= start ? at : at + open.length + ( at > end ? close.length : 0 ) ];

		return source.parts.every( ( part ) => ( mark === '`' && part.start >= start && part.end <= end )
			|| starts( part.start ).some( ( from ) => ends( part.end ).some( ( to ) => places.has( part.type + ':' + from + ':' + to ) ) ) );
	}

	// The mark that the selection covers, with or without its delimiters.
	function exactMark( value, found, start, end ) {
		return found.find( ( span ) => {
			const inner = inside( value, span );

			return ( span.openStart === start && span.closeEnd === end )
				|| ( span.openEnd === start && span.closeStart === end )
				|| ( inner.start === start && inner.end === end );
		} );
	}

	function refusal() {
		return window.wpCarveInlineToggleL10n?.refused
			|| 'This format cannot start or end here. Select text inside one paragraph, without cutting other formatting in half.';
	}

	// Shows below a toolbar why a click changed nothing, until the next action.
	function report( toolbar, result ) {
		if ( ! result.refused ) {
			return;
		}
		let status = toolbar.nextElementSibling;
		if ( ! status?.classList.contains( 'wpcarve-toolbar-status' ) ) {
			status = toolbar.ownerDocument.createElement( 'p' );
			status.className = 'wpcarve-toolbar-status';
			status.setAttribute( 'role', 'status' );
			toolbar.after( status );
			[ 'click', 'change', 'input', 'keydown' ].forEach( ( type ) => toolbar.ownerDocument.addEventListener( type, () => {
				status.textContent = '';
			}, true ) );
		}
		status.textContent = result.refused;
	}

	function toggle( value, start, end, before, after, placeholder ) {
		const mark = before[ before.length - 1 ];
		const source = read( value );
		const found = source.marks.filter( ( span ) => span.mark === mark );
		if ( start === end ) {
			const empty = before.length > 1 && value.slice( start - before.length, start ) === before && value.startsWith( after, start )
				? { mark: mark, openStart: start - before.length, openEnd: start, closeStart: start, closeEnd: start + after.length }
				: null;
			const around = found.find( ( span ) => span.openEnd <= start && start <= span.closeStart ) || empty;
			if ( around ) {
				return remove( value, around, start );
			}
		} else {
			const exact = exactMark( value, found, start, end );
			if ( exact ) {
				return remove( value, exact );
			}
			// The space around a paragraph is not part of it.
			const selected = value.slice( start, end );
			if ( ! selected.trim() ) {
				return { value: value, start: start, end: end };
			}
			const lead = selected.length - selected.trimStart().length;
			const trail = selected.length - selected.trimEnd().length;
			if ( start === 0 || value[ start - 1 ] === '\n' || selected.slice( 0, lead ).includes( '\n' ) ) {
				start += lead;
			}
			if ( end === value.length || value[ end ] === '\n' || selected.slice( selected.length - trail ).includes( '\n' ) ) {
				end -= trail;
			}
			const trimmed = exactMark( value, found, start, end );
			if ( trimmed ) {
				return remove( value, trimmed );
			}
		}

		const content = start === end ? placeholder || '' : value.slice( start, end );
		// Older versions wrote `a*b*c` inside a word, which is text. Not for `/`: `and/or/not`.
		if (
			start !== end && mark === '*' && ! content.includes( mark )
			&& value[ start - 1 ] === mark && value[ end ] === mark
			&& value[ start - 2 ] !== mark && value[ end + 1 ] !== mark
			&& ! found.some( ( span ) => span.closeStart === start - 1 || span.openStart === end )
		) {
			return remove( value, { mark: mark, openStart: start - 1, openEnd: start, closeStart: end, closeEnd: end + 1 } );
		}

		const [ open, close ] = delimiters( value, start, end, before, after, content );
		const next = value.slice( 0, start ) + open + content + close + value.slice( end );
		const at = start + open.length;
		if ( start !== end && ! reads( source, next, mark, start, end, open, close ) ) {
			return { value: value, start: start, end: end, refused: refusal() };
		}

		return { value: next, start: at, end: at + content.length };
	}

	// Whether the line that starts at the index is a heading. Without the
	// engine only a line below a blank one is sure to be no text.
	function isHeading( value, index ) {
		if ( window.wpCarveEngine?.parse ) {
			return read( value ).headings.has( index );
		}
		const above = index > 0 ? value.slice( lineStart( value, index - 1 ), index - 1 ) : '';

		return ! above.trim();
	}

	// The range without the marks that lie completely in it and without the
	// given `[ from, to ]` cuts, all found in the source as it stands.
	function strip( value, start, end, others ) {
		const cuts = [ ...( others || [] ) ];
		read( value ).marks.forEach( ( span ) => {
			if ( span.openStart >= start && span.closeEnd <= end ) {
				const inner = inside( value, span );
				cuts.push( [ span.openStart, inner.start ], [ inner.end, span.closeEnd ] );
			}
		} );
		let text = '';
		let at = start;
		cuts.sort( ( a, b ) => a[ 0 ] - b[ 0 ] ).forEach( ( [ from, to ] ) => {
			text += value.slice( at, Math.max( at, from ) );
			at = Math.max( at, to );
		} );

		return text + value.slice( at, end );
	}

	window.wpCarveInlineToggle = { toggle: toggle, strip: strip, isHeading: isHeading, afterWord: afterWord, report: report };
}() );
