/**
 * Supplier import (SPEC F12): read a file in the browser, preview a verdict per row, save the
 * ready rows through the F1 route, and put the refused rows in a box to copy. The file is never
 * uploaded; every cell is inserted as text, never as HTML.
 */
( function () {
	'use strict';

	const __ = window.wp.i18n.__;
	const sprintf = window.wp.i18n.sprintf;
	const apiFetch = window.wp.apiFetch;
	const speak = window.wp.a11y.speak;
	const MAX_BYTES = 1048576;
	const CHUNK = 500;
	const MAX_SERIAL = 80;
	const BASE = '/performant-serial/v1';

	const file = document.getElementById( 'perfserial-import-file' );
	const message = document.getElementById( 'perfserial-import-message' );
	const preview = document.getElementById( 'perfserial-import-preview' );
	const save = document.getElementById( 'perfserial-import-save' );
	const refusedBox = document.getElementById( 'perfserial-import-refused' );
	if ( ! file || ! message || ! preview || ! save || ! refusedBox ) {
		return;
	}
	const spinner = document.getElementById( 'perfserial-import-spinner' );
	const copy = document.getElementById( 'perfserial-import-copy' );

	// Each row: { line, order, sku, serial, status: ready|refused|saved, reason, itemId }.
	let rows = [];

	function say( text ) {
		message.textContent = text;
		speak( text );
	}

	function chunks( list ) {
		const out = [];
		for ( let i = 0; i < list.length; i += CHUNK ) {
			out.push( list.slice( i, i + CHUNK ) );
		}
		return out;
	}

	function errorText( error ) {
		return error && error.message
			? error.message
			: __(
					'The request failed. Try again.',
					'performant-serial-numbers'
				);
	}

	function refuse( row, reason ) {
		row.status = 'refused';
		row.reason = reason;
	}

	// One request after another, so the server is never asked for two chunks at once.
	function inSequence( jobs ) {
		return jobs.reduce( function ( chain, job ) {
			return chain.then( job );
		}, Promise.resolve() );
	}

	function lookUp( parsed ) {
		const seen = {};
		const pairs = [];
		parsed.forEach( function ( row ) {
			const key = row.order + '\u0000' + row.sku;
			if ( ! seen[ key ] ) {
				seen[ key ] = { order: row.order, sku: row.sku, line: null };
				pairs.push( seen[ key ] );
			}
		} );
		return inSequence(
			chunks( pairs ).map( function ( part ) {
				return function () {
					return apiFetch( {
						path: BASE + '/import/lines',
						method: 'POST',
						data: {
							rows: part.map( function ( pair ) {
								return { order: pair.order, sku: pair.sku };
							} ),
						},
					} ).then( function ( data ) {
						part.forEach( function ( pair, i ) {
							pair.line = data.lines[ i ];
						} );
					} );
				};
			} )
		).then( function () {
			return seen;
		} );
	}

	// Verdicts in file order: the route's refusals, the serial's own, then the line's quantity.
	function judge( parsed, found ) {
		const taken = {};
		return parsed.map( function ( source ) {
			const row = Object.assign( {}, source, { status: 'ready' } );
			const line = found[ row.order + '\u0000' + row.sku ].line;
			if ( line.reason ) {
				refuse( row, line.message );
			} else if ( row.serial === '' ) {
				refuse( row, __( 'empty', 'performant-serial-numbers' ) );
			} else if ( Array.from( row.serial ).length > MAX_SERIAL ) {
				refuse(
					row,
					__(
						'longer than 80 characters',
						'performant-serial-numbers'
					)
				);
			} else {
				row.itemId = line.item_id;
				taken[ line.item_id ] = ( taken[ line.item_id ] || 0 ) + 1;
				if ( taken[ line.item_id ] > line.expected - line.entered ) {
					refuse(
						row,
						sprintf(
							/* translators: %d: the quantity of the order line. */
							__(
								"more than the line's quantity (%d)",
								'performant-serial-numbers'
							),
							line.expected
						)
					);
				}
			}
			return row;
		} );
	}

	function cell( tag, text ) {
		const node = document.createElement( tag );
		node.textContent = text;
		return node;
	}

	function verdictText( row ) {
		if ( row.status === 'refused' ) {
			return sprintf(
				/* translators: %s: the reason a row is refused. */
				__( 'Refused: %s', 'performant-serial-numbers' ),
				row.reason
			);
		}
		return row.status === 'saved'
			? __( 'Saved', 'performant-serial-numbers' )
			: __( 'Ready', 'performant-serial-numbers' );
	}

	function count( status ) {
		return rows.filter( function ( row ) {
			return row.status === status;
		} ).length;
	}

	function quoted( text ) {
		return /[",\r\n]/.test( text )
			? '"' + text.replace( /"/g, '""' ) + '"'
			: text;
	}

	function render() {
		const table = document.createElement( 'table' );
		table.className = 'widefat striped';
		const head = document.createElement( 'tr' );
		[
			__( 'Line', 'performant-serial-numbers' ),
			__( 'Order', 'performant-serial-numbers' ),
			__( 'SKU', 'performant-serial-numbers' ),
			__( 'Serial', 'performant-serial-numbers' ),
			__( 'Verdict', 'performant-serial-numbers' ),
		].forEach( function ( label ) {
			head.appendChild( cell( 'th', label ) );
		} );
		const thead = document.createElement( 'thead' );
		thead.appendChild( head );
		table.appendChild( thead );
		const body = document.createElement( 'tbody' );
		rows.forEach( function ( row ) {
			const tr = document.createElement( 'tr' );
			[
				String( row.line ),
				row.order,
				row.sku,
				row.serial,
				verdictText( row ),
			].forEach( function ( text ) {
				tr.appendChild( cell( 'td', text ) );
			} );
			body.appendChild( tr );
		} );
		table.appendChild( body );
		preview.textContent = '';
		preview.appendChild( table );

		refusedBox.value = rows
			.filter( function ( row ) {
				return row.status === 'refused';
			} )
			.map( function ( row ) {
				return [ row.order, row.sku, row.serial, row.reason ]
					.map( quoted )
					.join( ',' );
			} )
			.join( '\n' );
		save.disabled = count( 'ready' ) === 0;
	}

	function summary() {
		const saved = count( 'saved' );
		const text = sprintf(
			/* translators: 1: rows ready, 2: rows refused. */
			__( '%1$d rows ready, %2$d refused.', 'performant-serial-numbers' ),
			count( 'ready' ),
			count( 'refused' )
		);
		if ( ! saved ) {
			return text;
		}
		const done = sprintf(
			/* translators: %d: rows saved. */
			__( '%d rows saved.', 'performant-serial-numbers' ),
			saved
		);
		return done + ' ' + text;
	}

	function busy( on ) {
		spinner.classList.toggle( 'is-active', on );
		file.disabled = on;
		save.disabled = on || count( 'ready' ) === 0;
	}

	function previewFile( text ) {
		const read = window.perfserialReadSupplierCsv( text );
		if ( read.error ) {
			say( read.error );
			return;
		}
		busy( true );
		say( __( 'Checking the rows…', 'performant-serial-numbers' ) );
		lookUp( read.rows )
			.then( function ( found ) {
				rows = judge( read.rows, found );
				render();
				say( summary() );
			} )
			.catch( function ( error ) {
				say( errorText( error ) );
			} )
			.then( function () {
				busy( false );
			} );
	}

	file.addEventListener( 'change', function () {
		const chosen = file.files && file.files[ 0 ];
		if ( ! chosen ) {
			return;
		}
		if ( chosen.size > MAX_BYTES ) {
			say(
				__(
					'The file is larger than 1 MB.',
					'performant-serial-numbers'
				)
			);
			return;
		}
		const reader = new window.FileReader();
		reader.onload = function () {
			previewFile( String( reader.result ) );
		};
		reader.onerror = function () {
			say(
				__( 'The file could not be read.', 'performant-serial-numbers' )
			);
		};
		reader.readAsText( chosen );
	} );

	// Match the answer's refused entries to rows of the chunk, then call the rest saved.
	function applyAnswer( part, data ) {
		( data.refused || [] ).forEach( function ( item ) {
			const open = part.filter( function ( row ) {
				return row.status === 'ready' && row.serial === item.serial;
			} );
			const row = item.reason === 'repeated' ? open.pop() : open[ 0 ];
			if ( row ) {
				refuse( row, item.message );
			}
		} );
		part.forEach( function ( row ) {
			if ( row.status === 'ready' ) {
				row.status = 'saved';
			}
		} );
	}

	// Lines in file order of first appearance, each in requests of at most 500 serials.
	function saveJobs() {
		const groups = [];
		const byItem = {};
		rows.forEach( function ( row ) {
			if ( row.status !== 'ready' ) {
				return;
			}
			if ( ! byItem[ row.itemId ] ) {
				byItem[ row.itemId ] = [];
				groups.push( byItem[ row.itemId ] );
			}
			byItem[ row.itemId ].push( row );
		} );
		return groups.reduce( function ( jobs, group ) {
			return jobs.concat(
				chunks( group ).map( function ( part ) {
					return function () {
						return apiFetch( {
							path: sprintf(
								'%1$s/items/%2$d/serials',
								BASE,
								part[ 0 ].itemId
							),
							method: 'POST',
							data: {
								serials: part.map( function ( row ) {
									return row.serial;
								} ),
							},
						} ).then( function ( data ) {
							applyAnswer( part, data );
							render();
						} );
					};
				} )
			);
		}, [] );
	}

	save.addEventListener( 'click', function () {
		busy( true );
		inSequence( saveJobs() )
			.then( function () {
				say( summary() );
			} )
			.catch( function ( error ) {
				say( errorText( error ) );
			} )
			.then( function () {
				render();
				busy( false );
			} );
	} );

	if ( copy ) {
		copy.hidden = false;
		copy.addEventListener( 'click', function () {
			if ( ! navigator.clipboard || ! navigator.clipboard.writeText ) {
				refusedBox.focus();
				refusedBox.select();
				speak(
					__(
						'Press Ctrl+C or Cmd+C to copy.',
						'performant-serial-numbers'
					)
				);
				return;
			}
			navigator.clipboard
				.writeText( refusedBox.value )
				.then( function () {
					speak( __( 'Copied.', 'performant-serial-numbers' ) );
				} );
		} );
	}
} )();
