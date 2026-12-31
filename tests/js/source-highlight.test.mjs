import assert from 'node:assert/strict';
import test from 'node:test';
import { highlightHtml, highlightRanges } from '../../assets/js/src/highlight-core.js';

test( 'source highlighting recognizes Carve syntax and escapes HTML', () => {
	const source = '# Title\n\nA *strong* and /emphasis/ line.\n\n- [/] In progress\n\n```php\n$x = 1;\n```\n<script>';
	const html = highlightHtml( source );
	assert.match( html, /token title/ );
	assert.match( html, /token bold/ );
	assert.match( html, /token italic/ );
	assert.match( html, /token code-block/ );
	assert.match( html, /&lt;script>/ );
	assert.doesNotMatch( html, /<script>/ );
} );

test( 'CodeMirror ranges retain the source offsets through nested tokens', () => {
	const source = '# Title\n- [/] In progress\n';
	const ranges = highlightRanges( source );
	assert.ok( ranges.some( ( range ) => source.slice( range.from, range.to ).includes( 'Title' ) && range.scopes.includes( 'title' ) ) );
	assert.ok( ranges.some( ( range ) => source.slice( range.from, range.to ) === '[/]' && range.scopes.includes( 'list' ) ) );
	for ( const range of ranges ) {
		assert.ok( range.from < range.to );
		assert.ok( range.to <= source.length );
	}
} );

test( 'braced cell alignment is highlighted as table alignment', () => {
	const source = '|={>} Qty |\n|{<} 12 |\n';
	const ranges = highlightRanges( source );
	const aligned = ranges.filter( ( range ) => range.scopes.includes( 'table-alignment' ) ).map( ( range ) => source.slice( range.from, range.to ) );
	assert.deepEqual( aligned, [ '>', '<' ] );
} );

test( 'a first-line dash run without a closer highlights the rest as front matter', () => {
	const ranges = highlightRanges( '---\ntitle: Draft\n\n# Not a heading\n' );
	assert.ok( ! ranges.some( ( range ) => range.scopes.includes( 'title' ) ) );
} );

test( 'the shipped grammar scopes exact arrows without swallowing adjacent operators', () => {
	const arrows = [ '-->', '--->', '<--', '<---', '<-->', '<--->', '==>', '===>', '<==', '<===', '<==>', '<===>' ];
	for ( const arrow of arrows ) {
		const source = `a ${ arrow } b`;
		const scoped = highlightRanges( source ).filter( ( range ) => range.scopes.includes( 'typography' ) );
		assert.deepEqual( scoped.map( ( range ) => source.slice( range.from, range.to ) ), [ arrow ], source );
	}
	for ( const [ source, expected ] of [ [ 'a >--> b', '-->' ], [ 'a -==> b', '==>' ], [ 'a >-- b', '--' ] ] ) {
		const scoped = highlightRanges( source ).filter( ( range ) => range.scopes.includes( 'typography' ) );
		assert.deepEqual( scoped.map( ( range ) => source.slice( range.from, range.to ) ), [ expected ], source );
	}
	for ( const source of [ 'a <=> b', 'a <-> b', 'a !== b' ] ) {
		assert.ok( ! highlightRanges( source ).some( ( range ) => range.scopes.includes( 'typography' ) ), source );
	}
} );

test( 'CodeMirror ranges leave out what the grammar corrects after reading', () => {
	const literal = highlightRanges( '|= ^ | B |\n| X | Y |\n' );
	const joined = highlightRanges( '| A | B |\n| ^ | Y |\n' );
	const caret = ( source, ranges ) => ranges.filter( ( range ) => source.slice( range.from, range.to ).includes( '^' ) ).flatMap( ( range ) => range.scopes );
	assert.ok( ! caret( '|= ^ | B |\n| X | Y |\n', literal ).includes( 'table-span' ) );
	assert.ok( caret( '| A | B |\n| ^ | Y |\n', joined ).includes( 'table-span' ) );
	const source = '# A\rb *c*\n';
	assert.ok( highlightRanges( source ).some( ( range ) => source.slice( range.from, range.to ).includes( '\r' ) ) );
} );
