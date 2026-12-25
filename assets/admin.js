/* Lifeboat Backup admin. No dependencies. */
( function () {
	'use strict';

	var L = window.Lifeboat || {};
	var t = L.i18n || {};

	function post( action, data ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', L.nonce );
		Object.keys( data || {} ).forEach( function ( k ) {
			var v = data[ k ];
			if ( Array.isArray( v ) ) {
				v.forEach( function ( item ) {
					body.append( k + '[]', item );
				} );
			} else {
				body.append( k, v );
			}
		} );
		return fetch( L.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( j ) {
				if ( ! j || ! j.success ) {
					var failed = new Error( ( j && j.data && j.data.message ) || t.error );
					failed.fromServer = !! ( j && j.data && j.data.message );
					throw failed;
				}
				return j.data;
			} );
	}

	function values( form, name ) {
		return Array.prototype.map.call( form.querySelectorAll( 'input[name="' + name + '"]:checked' ), function ( i ) {
			return i.value;
		} );
	}

	/* ---------------------------------------------------------- job card */

	var card = document.getElementById( 'lb-job' );
	var form = document.getElementById( 'lb-backup-form' );
	var timer = null;

	function dismissedId() {
		try {
			return window.localStorage.getItem( 'lifeboat_dismissed_job' ) || '';
		} catch ( e ) {
			return '';
		}
	}

	function el( tag, cls, text ) {
		var n = document.createElement( tag );
		if ( cls ) {
			n.className = cls;
		}
		if ( text !== undefined ) {
			n.textContent = text;
		}
		return n;
	}

	/** The finished-backup summary: what, how big, how long, and a tick per place it is stored. */
	function renderResult( job ) {
		var box = card.querySelector( '.lb-job__result' );
		box.innerHTML = '';
		var r = job.result;
		box.hidden = ! r;
		if ( ! r ) {
			return;
		}
		var facts = el( 'dl', 'lb-facts' );
		[
			[ t.included, ( r.components || [] ).join( ', ' ) ],
			[ t.size, r.size ],
			[ t.took, r.duration ],
			[ t.finishedAt, r.when ],
			[ t.encryption, r.encrypted ? t.encryptedYes : '' ],
		].forEach( function ( pair ) {
			if ( pair[ 1 ] ) {
				facts.appendChild( el( 'dt', '', pair[ 0 ] ) );
				facts.appendChild( el( 'dd', '', pair[ 1 ] ) );
			}
		} );
		box.appendChild( facts );
		var list = el( 'ul', 'lb-places' );
		( r.stored || [] ).forEach( function ( place ) {
			var li = el( 'li', 'is-ok' );
			li.appendChild( el( 'span', 'lb-tick', '✓' ) );
			li.appendChild( document.createTextNode( ' ' + place + ( r.verified ? ' — ' + t.verified : '' ) ) );
			list.appendChild( li );
		} );
		( r.failed || [] ).forEach( function ( f ) {
			var li = el( 'li', 'is-bad' );
			li.appendChild( el( 'span', 'lb-tick', '✗' ) );
			li.appendChild( document.createTextNode( ' ' + f.label + ' — ' + t.notUploaded + ' ' + f.message ) );
			list.appendChild( li );
		} );
		if ( list.children.length ) {
			box.appendChild( list );
		}
	}

	function render( job ) {
		if ( ! card || ! job ) {
			return;
		}
		var running = job.status === 'running';
		var partial = job.status === 'done' && ( job.problems || ( job.result && job.result.failed && job.result.failed.length ) );
		card.hidden = false;
		card.dataset.job = job.id;
		card.dataset.type = job.type;
		card.classList.toggle( 'is-failed', job.status === 'failed' );
		card.classList.toggle( 'is-cancelled', job.status === 'cancelled' );
		card.classList.toggle( 'is-done', job.status === 'done' && ! partial );
		card.classList.toggle( 'is-partial', !! partial );
		var restore = job.type === 'restore';
		var title;
		if ( running ) {
			title = ( restore ? t.restoring : t.backingUp ) + ' · ' + ( job.mode === 'easy' ? t.modeEasy : t.modeRush );
		} else if ( job.status === 'done' ) {
			title = partial && ! restore ? t.partialTitle : ( restore ? ( job.problems ? t.restorePartial : t.restoreDone ) : t.backupDone );
		} else if ( job.status === 'failed' ) {
			title = restore ? t.restoreFailed : t.backupFailed;
		} else {
			title = restore ? t.restoreCancelled : t.backupCancelled;
		}
		card.querySelector( '.lb-job__icon' ).textContent = running ? '' : ( job.status === 'done' ? ( partial ? '!' : '✓' ) : '✗' );
		card.querySelector( '.lb-job__icon' ).hidden = running;
		var head = card.querySelector( '.lb-job__title' );
		if ( head.textContent !== title ) {
			head.textContent = title; // Announced to screen readers, so only when it changes.
		}
		card.querySelector( '.lb-progress' ).hidden = ! running;
		card.querySelector( '.lb-progress span' ).style.width = ( job.percent || 0 ) + '%';
		card.querySelector( '.lb-job__msg' ).textContent = running || job.status !== 'done' || restore ? job.message || '' : '';
		card.querySelector( '.lb-job__cancel' ).hidden = ! running;
		card.querySelector( '.lb-job__dismiss' ).hidden = running;
		card.querySelector( '.lb-job__hint' ).hidden = ! running;
		renderResult( job );
		var ul = card.querySelector( '.lb-job__warnings' );
		ul.innerHTML = '';
		( job.warnings || [] ).forEach( function ( w ) {
			ul.appendChild( el( 'li', '', w ) );
		} );
		if ( form ) {
			// Not "disabled": that would throw the keyboard focus away.
			form.querySelector( 'button[type="submit"]' ).setAttribute( 'aria-disabled', running ? 'true' : 'false' );
		}
	}

	/** Show the new list, unless someone is in the middle of a restore form or an upload. */
	function refresh() {
		var open = document.getElementById( 'lb-restore' );
		var up = document.getElementById( 'lb-import-btn' );
		if ( ! ( open && open.open ) && ! ( up && up.getAttribute( 'aria-disabled' ) === 'true' ) ) {
			window.location.reload();
			return;
		}
		if ( document.querySelector( '.lb-refresh' ) ) {
			return;
		}
		var p = el( 'p', 'lb-warn lb-refresh', t.refresh + ' ' );
		var b = el( 'button', 'button button-small', t.reload );
		b.type = 'button';
		b.addEventListener( 'click', function () {
			window.location.reload();
		} );
		p.appendChild( b );
		card.appendChild( p );
	}

	var pollFails = 0;
	function poll() {
		clearTimeout( timer );
		post( 'lifeboat_status' )
			.then( function ( job ) {
				pollFails = 0;
				render( job );
				if ( job && job.status === 'running' ) {
					timer = setTimeout( poll, 2000 );
				} else if ( job ) {
					// Reload so the backups list updates; the result card is shown again after the reload.
					setTimeout( refresh, 2500 );
				}
			} )
			.catch( function () {
				pollFails++;
				if ( pollFails === 2 && card && card.dataset.type === 'restore' ) {
					// The restored database has its own users and sessions.
					card.querySelector( '.lb-job__msg' ).textContent = t.signedOut;
				}
				if ( pollFails < 12 ) {
					timer = setTimeout( poll, 5000 );
				} else if ( card ) {
					card.querySelector( '.lb-job__msg' ).textContent = t.lostContact;
				}
			} );
	}

	if ( card && L.job ) {
		var finishedRecently = ( L.job.finished || L.job.started ) > Date.now() / 1000 - 86400;
		if ( L.job.status === 'running' ) {
			render( L.job );
			poll();
		} else if ( finishedRecently && L.job.id !== dismissedId() ) {
			render( L.job ); // Keep the last result visible (success or failure) until dismissed.
		}
	}

	if ( card ) {
		card.querySelector( '.lb-job__dismiss' ).addEventListener( 'click', function () {
			try {
				window.localStorage.setItem( 'lifeboat_dismissed_job', card.dataset.job || '' );
			} catch ( e ) {}
			card.hidden = true;
		} );
	}

	// Notice jobs started elsewhere (schedule, after-update, another tab) while this page is open.
	if ( card && ! ( L.job && L.job.status === 'running' ) ) {
		var lastId = L.job ? L.job.id : '';
		var idle = setInterval( function () {
			if ( document.hidden ) {
				return;
			}
			post( 'lifeboat_status' ).then( function ( job ) {
				if ( job && job.status === 'running' && job.id !== lastId ) {
					clearInterval( idle );
					render( job );
					poll();
				}
			} );
		}, 15000 );
	}

	if ( form ) {
		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			var btn = form.querySelector( 'button[type="submit"]' );
			if ( btn.getAttribute( 'aria-disabled' ) === 'true' ) {
				return;
			}
			btn.setAttribute( 'aria-disabled', 'true' );
			post( 'lifeboat_backup_now', {
				components: values( form, 'components[]' ),
				destinations: values( form, 'destinations[]' ),
				mode: ( form.querySelector( 'input[name="mode"]:checked' ) || {} ).value || 'rush',
			} )
				.then( function ( job ) {
					render( job );
					poll();
				} )
				.catch( function ( err ) {
					btn.setAttribute( 'aria-disabled', 'false' );
					window.alert( err.message );
				} );
		} );
	}

	if ( card ) {
		card.querySelector( '.lb-job__cancel' ).addEventListener( 'click', function () {
			if ( window.confirm( t.confirmCancel ) ) {
				post( 'lifeboat_cancel' ).then( function ( job ) {
					render( job );
					setTimeout( function () {
						window.location.reload();
					}, 800 );
				} );
			}
		} );
	}

	/* --------------------------------------------------------- backups list */

	var dialog = document.getElementById( 'lb-restore' );
	var labels = t.labels || {};

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '[data-act]' );
		if ( ! btn ) {
			return;
		}
		var row = btn.closest( 'tr' );
		var id = row.getAttribute( 'data-backup' );
		if ( btn.getAttribute( 'data-act' ) === 'delete' ) {
			if ( btn.getAttribute( 'aria-disabled' ) === 'true' || ! window.confirm( t.confirmDelete.replace( '%s', row.querySelector( 'strong' ).textContent ) ) ) {
				return;
			}
			btn.setAttribute( 'aria-disabled', 'true' );
			post( 'lifeboat_delete', { backup: id } )
				.then( function ( r ) {
					row.remove();
					document.getElementById( 'lb-list-t' ).focus();
					if ( r && r.note ) {
						window.alert( r.message );
					}
				} )
				.catch( function ( err ) {
					btn.setAttribute( 'aria-disabled', 'false' );
					window.alert( err.message );
				} );
			return;
		}
		// Restore dialog.
		var comps = JSON.parse( row.getAttribute( 'data-components' ) || '[]' );
		var sources = JSON.parse( row.getAttribute( 'data-sources' ) || '{}' );
		var parts = dialog.querySelector( '.lb-restore-parts' );
		var src = dialog.querySelector( '.lb-restore-source' );
		parts.querySelectorAll( 'label' ).forEach( function ( l ) {
			l.remove();
		} );
		src.querySelectorAll( 'label' ).forEach( function ( l ) {
			l.remove();
		} );
		comps.forEach( function ( c ) {
			var l = document.createElement( 'label' );
			l.className = 'lb-pick';
			l.innerHTML = '<input type="checkbox" name="rc" value="' + c + '" checked><span></span>';
			l.querySelector( 'span' ).textContent = labels[ c ] || c;
			parts.appendChild( l );
		} );
		Object.keys( sources ).forEach( function ( k, i ) {
			var l = document.createElement( 'label' );
			l.className = 'lb-pick';
			l.innerHTML = '<input type="radio" name="rs" value="' + k + '"' + ( i === 0 ? ' checked' : '' ) + '><span></span>';
			l.querySelector( 'span' ).textContent = sources[ k ];
			src.appendChild( l );
		} );
		dialog.querySelector( '.lb-restore-date' ).textContent = row.querySelector( 'strong' ).textContent;
		var pw = dialog.querySelector( '.lb-password' );
		pw.hidden = row.getAttribute( 'data-locked' ) !== '1';
		pw.querySelector( 'input' ).value = '';
		dialog.dataset.backup = id;
		dialog.querySelector( '.lb-restore-trust' ).hidden = row.getAttribute( 'data-imported' ) !== '1';
		dialog.showModal();
	} );

	if ( dialog ) {
		// Handle the button directly: the dialog "close" event is not reliable across browsers
		// when the dialog is reopened.
		dialog.querySelector( 'button[value="ok"]' ).addEventListener( 'click', function ( e ) {
			e.preventDefault();
			var comps = values( dialog, 'rc' );
			if ( ! comps.length ) {
				window.alert( t.pickPart );
				return;
			}
			if ( ! window.confirm( t.confirmRestore ) ) {
				return;
			}
			var src = dialog.querySelector( 'input[name="rs"]:checked' );
			var payload = {
				backup: dialog.dataset.backup,
				components: comps,
				source: src ? src.value : 'local',
				keep_url: dialog.querySelector( 'input[name="keep_url"]' ).checked ? '1' : '',
			};
			var pw = dialog.querySelector( '.lb-password' );
			if ( ! pw.hidden ) {
				payload.password = pw.querySelector( 'input' ).value;
				if ( ! payload.password ) {
					window.alert( t.passwordNeeded );
					pw.querySelector( 'input' ).focus();
					return;
				}
			}
			// Keep the dialog open until the restore has really started, so a mistyped
			// password can be corrected without starting over.
			var okBtn = dialog.querySelector( 'button[value="ok"]' );
			if ( okBtn.getAttribute( 'aria-busy' ) === 'true' ) {
				return;
			}
			okBtn.setAttribute( 'aria-busy', 'true' );
			post( 'lifeboat_restore', payload )
				.then( function ( job ) {
					okBtn.removeAttribute( 'aria-busy' );
					dialog.close();
					window.scrollTo( 0, 0 );
					render( job );
					poll();
				} )
				.catch( function ( err ) {
					okBtn.removeAttribute( 'aria-busy' );
					window.alert( err.message );
					if ( ! pw.hidden ) {
						pw.querySelector( 'input' ).select();
					}
				} );
		} );
	}

	/* ------------------------------------------------- restore from a file */

	var pick = document.getElementById( 'lb-import' );
	var pickBtn = document.getElementById( 'lb-import-btn' );

	function openRestore( id ) {
		var row = Array.prototype.find.call( document.querySelectorAll( 'tr[data-backup]' ), function ( r ) {
			return r.getAttribute( 'data-backup' ) === id;
		} );
		if ( row ) {
			row.querySelector( '[data-act="restore"]' ).click();
		}
	}

	if ( pick && pickBtn ) {
		var state = document.querySelector( '.lb-import__state' );
		var bar = state.querySelector( '.lb-progress' );
		var said = -1;
		var say = function ( text, pct, bad ) {
			state.hidden = false;
			state.classList.toggle( 'is-error', !! bad );
			// Screen readers hear the start, each quarter and the end, not every piece.
			var part = Math.floor( pct / 25 );
			state.querySelector( '.lb-import__text' ).textContent = text;
			if ( bad || part !== said || text === t.checkingFile ) {
				said = part;
				state.querySelector( '[role="status"]' ).textContent = text;
			}
			bar.hidden = !! bad;
			bar.setAttribute( 'aria-valuenow', pct );
			bar.querySelector( 'span' ).style.width = pct + '%';
		};
		// The same file gets the same token, so a stopped upload can continue.
		var token = function ( f ) {
			var h1 = 5381, h2 = 52711, s = f.name + '|' + f.size + '|' + f.lastModified;
			for ( var i = 0; i < s.length; i++ ) {
				h1 = ( ( h1 * 33 ) ^ s.charCodeAt( i ) ) >>> 0;
				h2 = ( ( h2 * 31 ) ^ s.charCodeAt( i ) ) >>> 0;
			}
			return ( '0000000' + h1.toString( 16 ) ).slice( -8 ) + ( '0000000' + h2.toString( 16 ) ).slice( -8 );
		};
		var leave = function ( e ) {
			e.preventDefault();
			e.returnValue = '';
		};
		var size = parseInt( L.chunk, 10 ) || 1048576; // Localized values arrive as text.
		var upload = function ( f ) {
			var id = token( f );
			var tries = 0;
			var finish = function ( text ) {
				window.removeEventListener( 'beforeunload', leave );
				pickBtn.setAttribute( 'aria-disabled', 'false' );
				pick.value = '';
				say( text, 0, true );
			};
			var step = function ( offset ) {
				var data = { token: id, size: f.size, offset: offset };
				if ( offset >= 0 ) {
					data.chunk = f.slice( offset, offset + size );
					var pct = Math.floor( ( 100 * offset ) / f.size );
					say( offset + size >= f.size ? t.checkingFile : t.uploadingFile.replace( '%1$s', f.name ).replace( '%2$d', pct ).replace( '%%', '%' ), pct );
				}
				post( 'lifeboat_import', data ).then(
					function ( r ) {
						tries = 0;
						if ( r.backup ) {
							window.removeEventListener( 'beforeunload', leave );
							window.location.hash = 'lb-restore-' + r.backup;
							window.location.reload();
							return;
						}
						step( r.offset );
					},
					function ( err ) {
						// A message from the server is final; a dropped connection is tried again.
						if ( err.fromServer || ++tries > 5 ) {
							finish( err.fromServer ? err.message : t.uploadStopped );
							return;
						}
						size = Math.max( 131072, Math.floor( size / 2 ) ); // Many servers refuse requests over 1 MB.
						setTimeout( function () {
							step( -1 );
						}, 1000 * tries );
					}
				);
			};
			window.addEventListener( 'beforeunload', leave );
			pickBtn.setAttribute( 'aria-disabled', 'true' );
			say( t.uploadingFile.replace( '%1$s', f.name ).replace( '%2$d', 0 ).replace( '%%', '%' ), 0 );
			step( -1 );
		};
		pickBtn.addEventListener( 'click', function () {
			if ( pickBtn.getAttribute( 'aria-disabled' ) !== 'true' ) {
				pick.click();
			}
		} );
		pick.addEventListener( 'change', function () {
			var f = pick.files[ 0 ];
			if ( ! f ) {
				return;
			}
			if ( ! /\.tar$/i.test( f.name ) ) {
				pick.value = '';
				say( t.notBackup, 0, true );
				return;
			}
			upload( f );
		} );
		var opened = /^#lb-restore-([A-Za-z0-9-]+)$/.exec( window.location.hash );
		if ( opened && dialog ) {
			window.history.replaceState( null, '', window.location.pathname + window.location.search );
			openRestore( opened[ 1 ] );
		}
	}

	/* -------------------------------------------------------------- storage */

	document.addEventListener( 'click', function ( e ) {
		var b = e.target.closest( '[data-test]' );
		if ( b ) {
			var out = b.closest( '.lb-dest' ).querySelector( '.lb-dest__status' );
			out.textContent = t.testing;
			post( 'lifeboat_test', { dest: b.getAttribute( 'data-test' ) } )
				.then( function ( r ) {
					out.textContent = r.message;
					out.classList.remove( 'is-error' );
				} )
				.catch( function ( err ) {
					out.textContent = err.message;
					out.classList.add( 'is-error' );
				} );
		}
		var c = e.target.closest( '[data-copy]' );
		if ( c ) {
			var input = document.getElementById( c.getAttribute( 'data-copy' ) );
			var told = function ( text ) {
				c.textContent = text;
				c.setAttribute( 'aria-live', 'polite' );
			};
			input.focus();
			input.select();
			if ( navigator.clipboard ) {
				navigator.clipboard.writeText( input.value ).then( function () {
					told( '✓ ' + t.copied );
				}, function () {
					told( t.copyByHand );
				} );
			} else {
				told( document.execCommand( 'copy' ) ? '✓ ' + t.copied : t.copyByHand ); // Sites without https.
			}
		}
	} );

	// Show the weekday / month-day pickers only for the matching frequency.
	var freq = document.getElementById( 'lb-schedule' );
	if ( freq ) {
		var sync = function () {
			document.querySelectorAll( '.lb-when' ).forEach( function ( el ) {
				el.hidden = ! el.classList.contains( 'lb-when--' + freq.value );
			} );
		};
		freq.addEventListener( 'change', sync );
		sync();
	}
} )();
