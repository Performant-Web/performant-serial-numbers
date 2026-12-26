/**
 * Read the serials out of a CSV or text file's contents (SPEC F2). Pure: no DOM,
 * no network; the file is read in the browser and never uploaded (SPEC §13).
 * Returns { serials: string[] } or { error: string }.
 */
( function () {
	'use strict';

	const __ = window.wp.i18n.__;
	const MAX_ROWS = 5000;

	function looksBinary( text ) {
		const head = text.slice( 0, 1024 );
		return head.indexOf( '\u0000' ) !== -1 || head.indexOf( '�' ) !== -1;
	}

	// Count a character outside double quotes.
	function countUnquoted( row, char ) {
		let quoted = false;
		let count = 0;
		for ( let i = 0; i < row.length; i++ ) {
			if ( row[ i ] === '"' ) {
				quoted = ! quoted;
			} else if ( row[ i ] === char && ! quoted ) {
				count++;
			}
		}
		return count;
	}

	// The first cell of a row, honouring double quotes ("" is a quote).
	function firstCell( row, separator ) {
		let cell = '';
		let quoted = false;
		for ( let i = 0; i < row.length; i++ ) {
			const char = row[ i ];
			if ( quoted ) {
				if ( char !== '"' ) {
					cell += char;
				} else if ( row[ i + 1 ] === '"' ) {
					cell += '"';
					i++;
				} else {
					quoted = false;
				}
			} else if ( char === '"' ) {
				quoted = true;
			} else if ( char === separator ) {
				break;
			} else {
				cell += char;
			}
		}
		return cell.trim();
	}

	window.perfserialReadCsv = function ( text ) {
		if ( looksBinary( text ) ) {
			return {
				error: __(
					'This is not a CSV or text file.',
					'performant-serial-numbers'
				),
			};
		}
		const rows = text
			.replace( new RegExp( '^' + String.fromCharCode( 0xfeff ) ), '' )
			.split( /\r\n|\r|\n/ )
			.filter( function ( row ) {
				return row.trim() !== '';
			} );
		if ( ! rows.length ) {
			return { serials: [] };
		}
		const separator =
			countUnquoted( rows[ 0 ], ';' ) > countUnquoted( rows[ 0 ], ',' )
				? ';'
				: ',';
		let cells = rows.map( function ( row ) {
			return firstCell( row, separator );
		} );
		if ( cells[ 0 ].toLowerCase() === 'serial' ) {
			cells = cells.slice( 1 );
		}
		if ( cells.length > MAX_ROWS ) {
			return {
				error: __(
					'The file has more than 5,000 rows.',
					'performant-serial-numbers'
				),
			};
		}
		return {
			serials: cells.filter( function ( cell ) {
				return cell !== '';
			} ),
		};
	};
} )();
