/**
 * The entry panel: paste or scan serials under a line of the Serial numbers
 * box (SPEC §9 #6, F1, F4). Every serial and message goes in with textContent,
 * never innerHTML.
 */
( function () {
	'use strict';

	const apiFetch = window.wp.apiFetch;
	const __ = window.wp.i18n.__;
	const sprintf = window.wp.i18n.sprintf;
	const CHUNK = 500;
	const MAX_BYTES = 1048576;
	const BASE = '/performant-serial/v1';
	let open = null;

	function el( tag, attrs, text ) {
		const node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( key ) {
			node.setAttribute( key, attrs[ key ] );
		} );
		if ( text ) {
			node.textContent = text;
		}
		return node;
	}

	function button( label, onClick ) {
		const b = el( 'button', { type: 'button', class: 'button' }, label );
		b.addEventListener( 'click', onClick );
		return b;
	}

	// Same rule as Entry\Parser::split(): any line ending, blanks dropped.
	function split( text ) {
		return text
			.split( /\r\n|\r|\n/ )
			.map( function ( line ) {
				return line.trim();
			} )
			.filter( function ( line ) {
				return line !== '';
			} );
	}

	function errorMessage( error ) {
		if ( error && error.message ) {
			return error.message;
		}
		return __( 'The request failed.', 'performant-serial-numbers' );
	}

	function enteredText( entered, expected ) {
		return sprintf(
			/* translators: 1: serials entered, 2: serials expected */
			__( '%1$d of %2$d entered', 'performant-serial-numbers' ),
			entered,
			expected
		);
	}

	function Panel( trigger ) {
		this.trigger = trigger;
		this.itemId = trigger.getAttribute( 'data-item-id' );
		this.page = 1;
		this.count = document.querySelector(
			'.perfserial-count[data-item-id="' + this.itemId + '"]'
		);
		this.build();
	}

	Panel.prototype.build = function () {
		const self = this;
		const row = this.trigger.closest( 'tr' );
		const cell = el( 'td', { colspan: row.children.length } );
		const id = 'perfserial-text-' + this.itemId;

		this.row = el( 'tr', { class: 'perfserial-panel' } );
		cell.appendChild(
			el(
				'label',
				{ for: id },
				__(
					'Serial numbers, one per line',
					'performant-serial-numbers'
				)
			)
		);
		this.textarea = el( 'textarea', { id, rows: 8 } );
		cell.appendChild( this.textarea );
		this.save = button(
			__( 'Save', 'performant-serial-numbers' ),
			function () {
				self.submit();
			}
		);
		this.save.classList.add( 'button-primary' );
		this.spinner = el( 'span', { class: 'spinner' } );
		cell.appendChild( this.save );
		cell.appendChild( this.spinner );
		this.addImport( cell, id );
		this.status = el( 'p', { class: 'perfserial-status', role: 'status' } );
		this.refused = el( 'ul', { class: 'perfserial-refused' } );
		this.list = el( 'ul', { class: 'perfserial-list' } );
		this.pager = el( 'p', { class: 'perfserial-pager' } );
		cell.appendChild( this.status );
		cell.appendChild( this.refused );
		cell.appendChild( this.list );
		cell.appendChild( this.pager );

		this.row.appendChild( cell );
		row.parentNode.insertBefore( this.row, row.nextSibling );
		this.textarea.focus();
		this.load();
	};

	// Import CSV: read in the browser, the first column replaces the textarea. Never uploaded.
	Panel.prototype.addImport = function ( cell, id ) {
		const self = this;
		const input = el( 'input', {
			type: 'file',
			id: id + '-csv',
			accept: '.csv,.txt,text/csv,text/plain',
		} );
		const wrap = el( 'p', { class: 'perfserial-import' } );
		wrap.appendChild(
			el(
				'label',
				{ for: id + '-csv' },
				__( 'Import CSV', 'performant-serial-numbers' ) + ' '
			)
		);
		wrap.appendChild( input );
		input.addEventListener( 'change', function () {
			const file = input.files[ 0 ];
			if ( file ) {
				self.importFile( file );
			}
			input.value = '';
		} );
		cell.appendChild( wrap );
	};

	Panel.prototype.importFile = function ( file ) {
		const self = this;
		if ( file.size > MAX_BYTES ) {
			this.say(
				__(
					'The file is larger than 1 MB.',
					'performant-serial-numbers'
				)
			);
			return Promise.resolve();
		}
		return file.text().then( function ( text ) {
			const result = window.perfserialReadCsv( text );
			if ( result.error ) {
				self.say( result.error );
				return;
			}
			// An empty or header-only file must not wipe serials already typed here.
			if ( ! result.serials.length ) {
				self.say(
					__(
						'No serial numbers found in this file.',
						'performant-serial-numbers'
					)
				);
				return;
			}
			self.textarea.value = result.serials.join( '\n' );
			self.say(
				sprintf(
					/* translators: %d: number of serials read from the file */
					__(
						'%d serials read. Review them, then Save.',
						'performant-serial-numbers'
					),
					result.serials.length
				)
			);
		} );
	};

	Panel.prototype.close = function () {
		this.row.remove();
	};

	Panel.prototype.setBusy = function ( busy ) {
		this.save.disabled = busy;
		this.spinner.classList.toggle( 'is-active', busy );
	};

	Panel.prototype.setCount = function ( entered, expected ) {
		this.entered = entered;
		this.expected = expected;
		if ( this.count ) {
			this.count.textContent = enteredText( entered, expected );
		}
	};

	Panel.prototype.say = function ( message ) {
		this.status.textContent = message;
	};

	Panel.prototype.load = function () {
		const self = this;
		const path = BASE + '/items/' + this.itemId + '/serials';
		return apiFetch( { path: path + '?page=' + this.page } ).then(
			function ( data ) {
				// The server may answer an earlier page than asked for; the pager follows its answer.
				self.page = data.page;
				self.setCount( data.entered, data.expected );
				self.renderList( data );
			},
			function ( error ) {
				self.say( errorMessage( error ) );
			}
		);
	};

	Panel.prototype.renderList = function ( data ) {
		const self = this;
		this.list.textContent = '';
		data.serials.forEach( function ( serial ) {
			self.list.appendChild( self.renderSerial( serial ) );
		} );
		this.pager.textContent = '';
		if ( data.pages <= 1 ) {
			return;
		}
		const prev = button(
			__( 'Previous', 'performant-serial-numbers' ),
			function () {
				self.page--;
				self.load();
			}
		);
		const next = button(
			__( 'Next', 'performant-serial-numbers' ),
			function () {
				self.page++;
				self.load();
			}
		);
		prev.disabled = data.page <= 1;
		next.disabled = data.page >= data.pages;
		this.pager.appendChild( prev );
		this.pager.appendChild( next );
	};

	// Run a change on one serial, then reload the page; show a failure on its row.
	Panel.prototype.change = function ( serial, options, errorNode ) {
		const self = this;
		options.path = BASE + '/serials/' + serial.id;
		return apiFetch( options ).then(
			function () {
				return self.load();
			},
			function ( err ) {
				errorNode.textContent = errorMessage( err );
			}
		);
	};

	Panel.prototype.renderSerial = function ( serial ) {
		const self = this;
		const li = el( 'li' );
		const returned = serial.status === 'returned';
		const error = el( 'span', { class: 'perfserial-row-error' } );
		const state = returned
			? __( 'Returned', 'performant-serial-numbers' )
			: __( 'Shipped', 'performant-serial-numbers' );
		const toggle = returned
			? __( 'Mark shipped', 'performant-serial-numbers' )
			: __( 'Mark returned', 'performant-serial-numbers' );

		li.appendChild(
			el( 'span', { class: 'perfserial-serial' }, serial.serial )
		);
		li.appendChild( el( 'span', { class: 'perfserial-state' }, state ) );
		li.appendChild(
			button( toggle, function () {
				const data = { status: returned ? 'shipped' : 'returned' };
				self.change( serial, { method: 'PATCH', data }, error );
			} )
		);
		li.appendChild(
			button( __( 'Remove', 'performant-serial-numbers' ), function () {
				const warning = __(
					'Remove this serial? Use Mark returned for a unit that came back.',
					'performant-serial-numbers'
				);
				// eslint-disable-next-line no-alert
				if ( window.confirm( warning ) ) {
					self.change( serial, { method: 'DELETE' }, error );
				}
			} )
		);
		li.appendChild( error );
		return li;
	};

	Panel.prototype.summary = function ( failure, stored, refused ) {
		const parts = [];
		if ( failure ) {
			parts.push( failure );
		}
		parts.push(
			sprintf(
				/* translators: %d: number of serials stored */
				__( '%d stored.', 'performant-serial-numbers' ),
				stored
			)
		);
		if ( refused ) {
			parts.push(
				sprintf(
					/* translators: %d: number of serials refused */
					__( '%d refused.', 'performant-serial-numbers' ),
					refused
				)
			);
		}
		if ( this.expected !== undefined ) {
			parts.push( enteredText( this.entered, this.expected ) );
		}
		return parts.join( ' ' );
	};

	Panel.prototype.submit = function () {
		const self = this;
		const serials = split( this.textarea.value );
		const left = [];
		let refusedCount = 0;
		let stored = 0;

		if ( ! serials.length ) {
			this.textarea.focus();
			return;
		}
		this.setBusy( true );
		this.refused.textContent = '';

		function finish( failure ) {
			self.say( self.summary( failure, stored, refusedCount ) );
			self.setBusy( false );
			self.textarea.focus();
			self.page = 1;
			return self.load();
		}

		function send( index ) {
			if ( index >= serials.length ) {
				self.textarea.value = left.join( '\n' );
				return finish( '' );
			}
			const chunk = serials.slice( index, index + CHUNK );
			return apiFetch( {
				path: BASE + '/items/' + self.itemId + '/serials',
				method: 'POST',
				data: { serials: chunk },
			} ).then(
				function ( data ) {
					stored += data.stored;
					self.setCount( data.entered, data.expected );
					data.refused.forEach( function ( item ) {
						refusedCount++;
						left.push( item.serial );
						self.showRefusal( item );
					} );
					return send( index + CHUNK );
				},
				function ( error ) {
					// Keep what was not sent, and what was refused so far.
					const unsent = serials.slice( index );
					self.textarea.value = left.concat( unsent ).join( '\n' );
					return finish( errorMessage( error ) );
				}
			);
		}
		return send( 0 );
	};

	Panel.prototype.showRefusal = function ( item ) {
		const li = el( 'li' );
		li.appendChild( el( 'strong', {}, item.serial ) );
		li.appendChild( document.createTextNode( ': ' ) );
		if ( item.order_url && /^https?:\/\//i.test( item.order_url ) ) {
			const a = el( 'a', { href: item.order_url }, item.message );
			li.appendChild( a );
		} else {
			li.appendChild( document.createTextNode( item.message ) );
		}
		this.refused.appendChild( li );
	};

	document.addEventListener( 'click', function ( event ) {
		const target = event.target;
		const trigger = target.closest
			? target.closest( '.perfserial-enter' )
			: null;
		if ( ! trigger ) {
			return;
		}
		const wasThis = open && open.trigger === trigger;
		if ( open ) {
			open.close();
			open = null;
		}
		if ( ! wasThis ) {
			open = new Panel( trigger );
		}
	} );
} )();
