/**
 * Read the serials out of a CSV or text file's contents (SPEC F2), and a supplier's
 * file into order number, SKU and serial rows (SPEC F12). Pure: no DOM, no network;
 * the file is read in the browser and never uploaded (SPEC §13).
 * perfserialReadCsv returns { serials: string[] } or { error: string };
 * perfserialReadSupplierCsv returns { rows: [ { line, order, sku, serial } ] } or { error: string }.
 */
( function () {
	'use strict';

	const __ = window.wp.i18n.__;
	const MAX_ROWS = 5000;

	function looksBinary( text ) {
		const head = text.slice( 0, 1024 );
		return head.indexOf( '\u0000' ) !== -1 || head.indexOf( '�' ) !== -1;
	}

	function notCsvError() {
		return {
			error: __(
				'This is not a CSV or text file.',
				'performant-serial-numbers'
			),
		};
	}

	function tooManyRowsError() {
		return {
			error: __(
				'The file has more than 5,000 rows.',
				'performant-serial-numbers'
			),
		};
	}

	function noSerialsError() {
		return {
			error: __(
				'No serial numbers were found in this file.',
				'performant-serial-numbers'
			),
		};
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

	// Every cell of a row, trimmed, honouring double quotes ("" is a quote). One splitter
	// for both readers, so a quoted cell means the same thing in each.
	function cellsOf( row, separator ) {
		const cells = [ '' ];
		let quoted = false;
		for ( let i = 0; i < row.length; i++ ) {
			const char = row[ i ];
			if ( quoted ) {
				if ( char !== '"' ) {
					cells[ cells.length - 1 ] += char;
				} else if ( row[ i + 1 ] === '"' ) {
					cells[ cells.length - 1 ] += '"';
					i++;
				} else {
					quoted = false;
				}
			} else if ( char === '"' ) {
				quoted = true;
			} else if ( char === separator ) {
				cells.push( '' );
			} else {
				cells[ cells.length - 1 ] += char;
			}
		}
		return cells.map( function ( cell ) {
			return cell.trim();
		} );
	}

	// The non-blank lines of the file, each with its 1-based line number in the file.
	function linesOf( text ) {
		return text
			.replace( new RegExp( '^' + String.fromCharCode( 0xfeff ) ), '' )
			.split( /\r\n|\r|\n/ )
			.map( function ( row, index ) {
				return { line: index + 1, text: row };
			} )
			.filter( function ( row ) {
				return row.text.trim() !== '';
			} );
	}

	// A file's separator is whichever of ; and , outnumbers the other in its first row.
	function separatorOf( firstRow ) {
		return countUnquoted( firstRow, ';' ) > countUnquoted( firstRow, ',' )
			? ';'
			: ',';
	}

	window.perfserialReadCsv = function ( text ) {
		if ( looksBinary( text ) ) {
			return notCsvError();
		}
		const rows = linesOf( text );
		if ( ! rows.length ) {
			return { serials: [] };
		}
		const separator = separatorOf( rows[ 0 ].text );
		let cells = rows.map( function ( row ) {
			return cellsOf( row.text, separator )[ 0 ];
		} );
		if ( cells[ 0 ].toLowerCase() === 'serial' ) {
			cells = cells.slice( 1 );
		}
		if ( cells.length > MAX_ROWS ) {
			return tooManyRowsError();
		}
		return {
			serials: cells.filter( function ( cell ) {
				return cell !== '';
			} ),
		};
	};

	// Supplier files: columns by position (order number, SKU, serial); the header row is
	// skipped when its third cell is "serial". Rows with three empty cells are dropped.
	window.perfserialReadSupplierCsv = function ( text ) {
		if ( looksBinary( text ) ) {
			return notCsvError();
		}
		let rows = linesOf( text );
		if ( ! rows.length ) {
			return noSerialsError();
		}
		const separator = separatorOf( rows[ 0 ].text );
		rows = rows.map( function ( row ) {
			return { line: row.line, cells: cellsOf( row.text, separator ) };
		} );
		if ( ( rows[ 0 ].cells[ 2 ] || '' ).toLowerCase() === 'serial' ) {
			rows = rows.slice( 1 );
		}
		if ( rows.length > MAX_ROWS ) {
			return tooManyRowsError();
		}
		const found = rows
			.map( function ( row ) {
				return {
					line: row.line,
					order: row.cells[ 0 ] || '',
					sku: row.cells[ 1 ] || '',
					serial: row.cells[ 2 ] || '',
				};
			} )
			.filter( function ( row ) {
				return row.order !== '' || row.sku !== '' || row.serial !== '';
			} );
		if ( ! found.length ) {
			return noSerialsError();
		}
		return { rows: found };
	};
} )();
