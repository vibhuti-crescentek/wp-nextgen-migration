/**
 * WP NextGEN Migration admin interactions. Every control here calls a real endpoint
 * and reports the verified server response.
 */
( function () {
	'use strict';

	const { __ } = wp.i18n;
	const api = ( path, opts = {} ) => wp.apiFetch( { path: WPNGM.restNs + path, ...opts } );
	const live = document.querySelector( '.wpngm-live' );

	function announce( message, type = 'info' ) {
		if ( ! live ) {
			return;
		}
		live.textContent = '';
		const div = document.createElement( 'div' );
		div.className = 'notice notice-' + ( type === 'error' ? 'error' : type === 'success' ? 'success' : 'info' ) + ' is-dismissible';
		const p = document.createElement( 'p' );
		p.textContent = message;
		div.appendChild( p );
		live.appendChild( div );
	}

	function errorMessage( err ) {
		return ( err && err.message ) || __( 'The request failed.', 'wp-nextgen-migration' );
	}

	async function withBusy( button, fn ) {
		if ( button.disabled ) {
			return;
		}
		button.disabled = true;
		button.setAttribute( 'aria-busy', 'true' );
		try {
			await fn();
		} finally {
			button.disabled = false;
			button.removeAttribute( 'aria-busy' );
		}
	}

	const actions = {
		async maintenance( button ) {
			try {
				const res = await api( '/maintenance', { method: 'POST' } );
				announce( __( 'Maintenance job queued (#', 'wp-nextgen-migration' ) + res.job.id + ').', 'success' );
				pollJob( res.job.id );
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'verify-audit'() {
			const out = document.getElementById( 'wpngm-audit-result' );
			if ( out ) {
				out.textContent = __( 'Verifying…', 'wp-nextgen-migration' );
			}
			try {
				const res = await api( '/audit/verify', { method: 'POST' } );
				const text = res.valid
					? __( 'Intact', 'wp-nextgen-migration' ) + ' (' + res.checked + ')'
					: __( 'TAMPERING DETECTED', 'wp-nextgen-migration' ) + ( res.first_invalid_id ? ' #' + res.first_invalid_id : '' );
				if ( out ) {
					out.textContent = text;
					out.className = out.className.replace( /\swpngm-status-\w+/g, '' ) + ( res.valid ? ' wpngm-status-pass' : ' wpngm-status-fail' );
				}
				announce( res.valid ? __( 'Audit trail verified: no tampering found.', 'wp-nextgen-migration' ) : res.reason, res.valid ? 'success' : 'error' );
			} catch ( err ) {
				if ( out ) {
					out.textContent = __( 'Check failed', 'wp-nextgen-migration' );
				}
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'create-backup'() {
			const form = document.getElementById( 'wpngm-backup-form' );
			const data = new FormData( form );
			const body = {
				type: data.get( 'type' ) || 'full',
				encrypt: data.get( 'encrypt' ) === '1',
				label: ( data.get( 'label' ) || '' ).trim(),
				exclusions: ( data.get( 'exclusions' ) || '' ).split( /\r?\n/ ).map( ( s ) => s.trim() ).filter( Boolean ),
			};
			if ( body.type === 'custom' ) {
				body.components = data.getAll( 'components[]' );
			}
			try {
				const res = await api( '/backups', { method: 'POST', data: body } );
				announce( __( 'Backup queued. Progress is shown below; the page refreshes when it finishes.', 'wp-nextgen-migration' ), 'success' );
				window.location.reload();
				return res;
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'verify-backup'( button ) {
			try {
				const res = await api( '/backups/' + encodeURIComponent( button.dataset.uuid ) + '/verify', { method: 'POST' } );
				announce( __( 'Verification queued. Every file and checksum in the backup will be re-read.', 'wp-nextgen-migration' ), 'success' );
				pollJob( res.job_id, 0, true );
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'protect-backup'( button ) {
			try {
				await api( '/backups/' + encodeURIComponent( button.dataset.uuid ) + '/protect', { method: 'POST' } );
				window.location.reload();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'unprotect-backup'( button ) {
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( __( 'Remove protection? The backup can then be deleted.', 'wp-nextgen-migration' ) ) ) {
				return;
			}
			try {
				await api( '/backups/' + encodeURIComponent( button.dataset.uuid ) + '/unprotect', { method: 'POST' } );
				window.location.reload();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'delete-backup'( button ) {
			const path = '/backups/' + encodeURIComponent( button.dataset.uuid );
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( __( 'Permanently delete this backup? This cannot be undone.', 'wp-nextgen-migration' ) ) ) {
				return;
			}
			try {
				await api( path, { method: 'DELETE' } );
			} catch ( err ) {
				if ( err && err.code === 'wpngm_backup_last_verified' ) {
					// eslint-disable-next-line no-alert
					if ( ! window.confirm( err.message + '\n\n' + __( 'Delete it anyway?', 'wp-nextgen-migration' ) ) ) {
						return;
					}
					try {
						await api( path + '?confirm_last=1', { method: 'DELETE' } );
					} catch ( err2 ) {
						announce( errorMessage( err2 ), 'error' );
						return;
					}
				} else {
					announce( errorMessage( err ), 'error' );
					return;
				}
			}
			const row = button.closest( 'tr' );
			if ( row ) {
				row.remove();
			}
			announce( __( 'Backup deleted.', 'wp-nextgen-migration' ), 'success' );
		},

		async 'create-package'() {
			const form = document.getElementById( 'wpngm-package-form' );
			const data = new FormData( form );
			const pass = data.get( 'passphrase' ) || '';
			if ( pass !== ( data.get( 'passphrase2' ) || '' ) ) {
				announce( __( 'The passphrases do not match.', 'wp-nextgen-migration' ), 'error' );
				return;
			}
			try {
				await api( '/backups', { method: 'POST', data: { type: 'custom', components: data.getAll( 'components[]' ), passphrase: pass } } );
				form.reset();
				announce( __( 'Migration package queued. Download it from the Backups page when it is verified.', 'wp-nextgen-migration' ), 'success' );
				window.location.reload();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'upload-package'() {
			const input = document.getElementById( 'wpngm-upload-file' );
			const file = input && input.files[ 0 ];
			if ( ! file ) {
				announce( __( 'Choose the .tar package first.', 'wp-nextgen-migration' ), 'error' );
				return;
			}
			const bar = document.getElementById( 'wpngm-upload-progress' );
			const text = document.getElementById( 'wpngm-upload-text' );
			bar.hidden = false;
			try {
				const session = await api( '/imports', { method: 'POST', data: { filename: file.name, size: file.size } } );
				const size = Math.min( session.max_chunk, WPNGM.maxChunk );
				let offset = session.received_bytes;
				while ( offset < file.size ) {
					const buf = await file.slice( offset, offset + size ).arrayBuffer();
					const hash = await sha256Hex( buf );
					for ( let attempt = 1; ; attempt++ ) {
						try {
							const res = await wp.apiFetch( {
								path: WPNGM.restNs + '/imports/' + session.uuid + '/chunk',
								method: 'POST',
								body: buf,
								headers: { 'Content-Type': 'application/octet-stream', 'X-WPNGM-Offset': String( offset ), 'X-WPNGM-Chunk-SHA256': hash },
							} );
							offset = res.received_bytes;
							break;
						} catch ( err ) {
							if ( err && err.code === 'wpngm_backup_offset' ) {
								offset = ( await api( '/imports/' + session.uuid ) ).received_bytes; // Resume where the server is.
								break;
							}
							if ( attempt >= 6 || ( err && /_(format|refused)$/.test( err.code || '' ) ) ) {
								throw err;
							}
							text.textContent = __( 'Connection problem, retrying…', 'wp-nextgen-migration' );
							await new Promise( ( r ) => setTimeout( r, 1500 * attempt ) );
						}
					}
					bar.value = Math.floor( ( offset / file.size ) * 100 );
					text.textContent = Math.floor( offset / 1048576 ) + ' / ' + Math.ceil( file.size / 1048576 ) + ' MB';
				}
				announce( __( 'Upload complete. The package is being extracted; then unlock it with its passphrase.', 'wp-nextgen-migration' ), 'success' );
				window.location.reload();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'import-server-file'( button ) {
			try {
				await api( '/imports/server-files', { method: 'POST', data: { name: button.dataset.name } } );
				window.location.reload();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'unlock-import'( button ) {
			const field = document.getElementById( 'wpngm-unlock-' + button.dataset.uuid );
			try {
				await api( '/imports/' + button.dataset.uuid + '/unlock', { method: 'POST', data: { passphrase: field ? field.value : '' } } );
				announce( __( 'Unlocked. The whole package is now being verified.', 'wp-nextgen-migration' ), 'success' );
				window.location.reload();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'discard-import'( button ) {
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( __( 'Discard this import and its files?', 'wp-nextgen-migration' ) ) ) {
				return;
			}
			try {
				await api( '/imports/' + button.dataset.uuid, { method: 'DELETE' } );
				window.location.reload();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'migration-preflight'() {
			const { uuid, body } = migrationRequest();
			const list = document.getElementById( 'wpngm-preflight' );
			list.textContent = __( 'Checking…', 'wp-nextgen-migration' );
			try {
				const res = await api( '/backups/' + uuid + '/migration/preflight', { method: 'POST', data: body } );
				list.textContent = '';
				res.checks.forEach( ( c ) => {
					const li = document.createElement( 'li' );
					li.className = 'wpngm-status-' + c.status;
					li.textContent = ( c.status === 'pass' ? '✓ ' : c.status === 'warn' ? '! ' : '✗ ' ) + c.message;
					list.appendChild( li );
				} );
				announce( res.ok ? __( 'All checks passed.', 'wp-nextgen-migration' ) : __( 'Some checks failed. Resolve them before migrating.', 'wp-nextgen-migration' ), res.ok ? 'success' : 'error' );
			} catch ( err ) {
				list.textContent = '';
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'start-migration'() {
			const { uuid, body } = migrationRequest();
			body.confirm = ( document.getElementById( 'wpngm-confirm' ).value || '' ).trim();
			// eslint-disable-next-line no-alert
			if ( body.confirm !== 'MIGRATE' || ! window.confirm( __( 'Replace this site\'s content with the package now?', 'wp-nextgen-migration' ) ) ) {
				announce( __( 'Type MIGRATE to confirm.', 'wp-nextgen-migration' ), 'error' );
				return;
			}
			try {
				await api( '/backups/' + uuid + '/migration', { method: 'POST', data: body } );
				announce( __( 'Migration started. You may be asked to log in again with the source site\'s account when the database is switched.', 'wp-nextgen-migration' ), 'success' );
				window.location.reload();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'undo-migration'() {
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( __( 'Undo the migration? Changes made since it finished will be lost.', 'wp-nextgen-migration' ) ) ) {
				return;
			}
			try {
				await api( '/migration/undo', { method: 'POST' } );
				window.location.reload();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'finalize-migration'() {
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( __( 'Keep the migration and permanently delete the undo data?', 'wp-nextgen-migration' ) ) ) {
				return;
			}
			try {
				await api( '/migration/finalize', { method: 'POST' } );
				window.location.reload();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'restore-preflight'() {
			const list = document.getElementById( 'wpngm-restore-checks' );
			list.textContent = __( 'Checking…', 'wp-nextgen-migration' );
			try {
				const res = await api( '/backups/' + encodeURIComponent( restoreState.uuid() ) + '/restore/preflight', { method: 'POST', data: restoreRequest() } );
				renderChecks( list, res.checks );
				announce( res.ok ? __( 'All checks passed.', 'wp-nextgen-migration' ) : __( 'Some checks failed. Resolve them before restoring.', 'wp-nextgen-migration' ), res.ok ? 'success' : 'error' );
			} catch ( err ) {
				list.textContent = '';
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'start-restore'() {
			const body = restoreRequest();
			body.confirm = ( document.getElementById( 'wpngm-restore-confirm' ).value || '' ).trim();
			// eslint-disable-next-line no-alert
			if ( body.confirm !== 'RESTORE' || ! window.confirm( __( 'Restore now? The selected parts of this site will be replaced (you can undo afterwards).', 'wp-nextgen-migration' ) ) ) {
				announce( __( 'Type RESTORE to confirm.', 'wp-nextgen-migration' ), 'error' );
				return;
			}
			try {
				await api( '/backups/' + encodeURIComponent( restoreState.uuid() ) + '/restore', { method: 'POST', data: body } );
				announce( __( 'Restore started. Progress is shown on this page.', 'wp-nextgen-migration' ), 'success' );
				window.location.reload();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'undo-restore'() {
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( __( 'Undo? Changes made since then will be lost.', 'wp-nextgen-migration' ) ) ) {
				return;
			}
			try {
				await api( '/restore/undo', { method: 'POST' } );
				window.location.reload();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'finalize-restore'() {
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( __( 'Keep the result and permanently delete the undo data?', 'wp-nextgen-migration' ) ) ) {
				return;
			}
			try {
				await api( '/restore/finalize', { method: 'POST' } );
				window.location.reload();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'save-schedule'() {
			const form = document.getElementById( 'wpngm-schedule-form' );
			const d = new FormData( form );
			const num = ( k ) => parseInt( d.get( k ) || '0', 10 );
			const body = {
				name: ( d.get( 'name' ) || '' ).trim(),
				enabled: d.get( 'enabled' ) === '1',
				frequency: d.get( 'frequency' ),
				time: d.get( 'time' ) || '03:00',
				weekday: num( 'weekday' ),
				monthday: num( 'monthday' ) || 1,
				interval_hours: num( 'interval_hours' ) || 24,
				backup: {
					components: d.getAll( 'components[]' ),
					encrypt: d.get( 'encrypt' ) === '1',
					mode: d.get( 'mode' ),
					full_every: num( 'full_every' ) || 7,
				},
				retention: { keep_last: num( 'keep_last' ), keep_days: num( 'keep_days' ), daily: num( 'daily' ), weekly: num( 'weekly' ), monthly: num( 'monthly' ) },
			};
			const id = d.get( 'id' );
			try {
				await api( id ? '/schedules/' + encodeURIComponent( id ) : '/schedules', { method: id ? 'PUT' : 'POST', data: body } );
				announce( __( 'Schedule saved.', 'wp-nextgen-migration' ), 'success' );
				window.location.reload();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'edit-schedule'( button ) {
			const s = JSON.parse( button.dataset.schedule );
			const form = document.getElementById( 'wpngm-schedule-form' );
			const set = ( name, value ) => {
				const el = form.querySelector( '[name="' + name + '"]' );
				if ( el ) {
					if ( el.type === 'checkbox' ) {
						el.checked = !! value;
					} else {
						el.value = value;
					}
				}
			};
			set( 'id', s.id );
			set( 'name', s.name );
			set( 'enabled', s.enabled );
			set( 'frequency', s.frequency );
			set( 'time', s.time );
			set( 'weekday', s.weekday );
			set( 'monthday', s.monthday );
			set( 'interval_hours', s.interval_hours );
			set( 'encrypt', s.backup.encrypt !== false );
			set( 'mode', s.backup.mode || 'full' );
			set( 'full_every', s.backup.full_every || 7 );
			[ 'keep_last', 'keep_days', 'daily', 'weekly', 'monthly' ].forEach( ( k ) => set( k, ( s.retention || {} )[ k ] || 0 ) );
			form.querySelectorAll( '[name="components[]"]' ).forEach( ( b ) => {
				b.checked = ( s.backup.components || [] ).includes( b.value );
			} );
			document.getElementById( 'wpngm-schedule-title' ).textContent = __( 'Edit schedule', 'wp-nextgen-migration' ) + ': ' + s.name;
			document.getElementById( 'wpngm-schedule-box' ).open = true;
			form.dispatchEvent( new Event( 'change' ) );
			form.scrollIntoView( { behavior: 'smooth' } );
		},

		'new-schedule'() {
			const form = document.getElementById( 'wpngm-schedule-form' );
			form.reset();
			form.querySelector( '[name="id"]' ).value = '';
			document.getElementById( 'wpngm-schedule-title' ).textContent = __( 'Add a schedule', 'wp-nextgen-migration' );
			form.dispatchEvent( new Event( 'change' ) );
		},

		async 'run-schedule'( button ) {
			try {
				const res = await api( '/schedules/' + encodeURIComponent( button.dataset.id ) + '/run', { method: 'POST' } );
				announce( __( 'Backup started.', 'wp-nextgen-migration' ), 'success' );
				pollJob( res.job_id, 0, true );
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'delete-schedule'( button ) {
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( __( 'Delete this schedule? Its existing backups are kept.', 'wp-nextgen-migration' ) ) ) {
				return;
			}
			try {
				await api( '/schedules/' + encodeURIComponent( button.dataset.id ), { method: 'DELETE' } );
				window.location.reload();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'save-destination'() {
			const form = document.getElementById( 'wpngm-dest-form' );
			const body = { config: {}, secrets: {} };
			const type = form.querySelector( '[name="type"]' ).value;
			body.type = type;
			body.name = form.querySelector( '[name="name"]' ).value.trim();
			body.enabled = form.querySelector( '[name="enabled"]' ).checked;
			body.auto_sync = form.querySelector( '[name="auto_sync"]' ).checked;
			body.keep_remote = parseInt( form.querySelector( '[name="keep_remote"]' ).value || '0', 10 );
			form.querySelectorAll( '[data-types]' ).forEach( ( wrap ) => {
				if ( ! wrap.dataset.types.split( ' ' ).includes( type ) ) {
					return;
				}
				wrap.querySelectorAll( '[name^="config."], [name^="secrets."]' ).forEach( ( el ) => {
					const [ group, key ] = el.name.split( '.' );
					if ( el.type === 'checkbox' ) {
						body[ group ][ key ] = el.checked;
					} else if ( group === 'secrets' ) {
						if ( el.value !== '' ) {
							body.secrets[ key ] = el.value; // Empty keeps the stored secret.
						}
					} else {
						body.config[ key ] = el.value;
					}
				} );
			} );
			const id = form.querySelector( '[name="id"]' ).value;
			try {
				await api( id ? '/storage/' + encodeURIComponent( id ) : '/storage', { method: id ? 'PUT' : 'POST', data: body } );
				announce( __( 'Destination saved. Run "Test" to check it.', 'wp-nextgen-migration' ), 'success' );
				window.location.reload();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		'edit-destination'( button ) {
			const d = JSON.parse( button.dataset.destination );
			const form = document.getElementById( 'wpngm-dest-form' );
			form.reset();
			form.querySelector( '[name="id"]' ).value = d.id;
			const type = form.querySelector( '[name="type"]' );
			type.value = d.type;
			type.disabled = true; // The type of an existing destination cannot change.
			form.querySelector( '[name="name"]' ).value = d.name;
			form.querySelector( '[name="enabled"]' ).checked = !! d.enabled;
			form.querySelector( '[name="auto_sync"]' ).checked = !! d.auto_sync;
			form.querySelector( '[name="keep_remote"]' ).value = d.keep_remote;
			Object.keys( d.config || {} ).forEach( ( key ) => {
				const el = form.querySelector( '[name="config.' + key + '"]' );
				if ( ! el ) {
					return;
				}
				const v = d.config[ key ];
				if ( el.type === 'checkbox' ) {
					el.checked = !! v;
				} else if ( typeof v === 'boolean' ) {
					el.value = v ? '1' : '0';
				} else {
					el.value = v === null ? '' : v;
				}
			} );
			form.querySelectorAll( '[data-secret]' ).forEach( ( el ) => {
				const key = el.name.split( '.' )[ 1 ];
				el.value = '';
				el.placeholder = d.secrets_set && d.secrets_set[ key ] ? __( '(stored — leave empty to keep)', 'wp-nextgen-migration' ) : '';
			} );
			form.querySelector( '.wpngm-secret-hint' ).hidden = false;
			document.getElementById( 'wpngm-dest-title' ).textContent = __( 'Edit destination', 'wp-nextgen-migration' ) + ': ' + d.name;
			document.getElementById( 'wpngm-dest-box' ).open = true;
			form.dispatchEvent( new Event( 'change' ) );
			form.scrollIntoView( { behavior: 'smooth' } );
		},

		'new-destination'() {
			const form = document.getElementById( 'wpngm-dest-form' );
			form.reset();
			form.querySelector( '[name="id"]' ).value = '';
			form.querySelector( '[name="type"]' ).disabled = false;
			form.querySelectorAll( '[data-secret]' ).forEach( ( el ) => {
				el.placeholder = '';
			} );
			form.querySelector( '.wpngm-secret-hint' ).hidden = true;
			document.getElementById( 'wpngm-dest-title' ).textContent = __( 'Add a destination', 'wp-nextgen-migration' );
			form.dispatchEvent( new Event( 'change' ) );
		},

		async 'test-destination'( button ) {
			announce( __( 'Testing: uploading, checking and deleting a small file…', 'wp-nextgen-migration' ) );
			try {
				const res = await api( '/storage/' + encodeURIComponent( button.dataset.id ) + '/test', { method: 'POST' } );
				announce( res.message, res.ok ? 'success' : 'error' );
				setTimeout( () => window.location.reload(), 2500 );
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'connect-destination'( button ) {
			try {
				const res = await api( '/storage/' + encodeURIComponent( button.dataset.id ) + '/connect', { method: 'POST' } );
				if ( ! /^https:\/\//.test( res.url ) ) {
					throw new Error( __( 'Unexpected authorization URL.', 'wp-nextgen-migration' ) );
				}
				window.location.assign( res.url );
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'delete-destination'( button ) {
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( __( 'Remove this destination? Backups already stored there are not deleted.', 'wp-nextgen-migration' ) ) ) {
				return;
			}
			try {
				await api( '/storage/' + encodeURIComponent( button.dataset.id ), { method: 'DELETE' } );
				window.location.reload();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'browse-destination'( button ) {
			const panel = document.getElementById( 'wpngm-remote' );
			const rows = document.getElementById( 'wpngm-remote-rows' );
			panel.hidden = false;
			panel.dataset.id = button.dataset.id;
			document.getElementById( 'wpngm-remote-title' ).textContent = __( 'Backups at', 'wp-nextgen-migration' ) + ' ' + button.dataset.name;
			rows.textContent = '';
			const status = ( text ) => {
				const tr = document.createElement( 'tr' );
				const td = document.createElement( 'td' );
				td.colSpan = 5;
				td.textContent = text;
				tr.appendChild( td );
				rows.textContent = '';
				rows.appendChild( tr );
			};
			status( __( 'Loading…', 'wp-nextgen-migration' ) );
			let list;
			try {
				list = await api( '/storage/' + encodeURIComponent( button.dataset.id ) + '/backups' );
			} catch ( err ) {
				status( errorMessage( err ) );
				return;
			}
			if ( ! list.length ) {
				status( __( 'No backups at this destination yet.', 'wp-nextgen-migration' ) );
				return;
			}
			rows.textContent = '';
			const fmt = ( n ) => ( n >= 1073741824 ? ( n / 1073741824 ).toFixed( 2 ) + ' GB' : n >= 1048576 ? ( n / 1048576 ).toFixed( 1 ) + ' MB' : Math.ceil( n / 1024 ) + ' KB' );
			list.forEach( ( b ) => {
				const tr = document.createElement( 'tr' );
				const cell = ( text ) => {
					const td = document.createElement( 'td' );
					td.textContent = text;
					tr.appendChild( td );
					return td;
				};
				cell( b.site + ( b.own ? ' ' + __( '(this site)', 'wp-nextgen-migration' ) : '' ) );
				cell( b.uuid + ( b.uploaded_at ? ' — ' + b.uploaded_at + ' UTC' : '' ) );
				cell( fmt( b.size ) + ' (' + b.files + ')' );
				const states = [];
				states.push( b.complete ? __( 'complete', 'wp-nextgen-migration' ) : __( 'incomplete', 'wp-nextgen-migration' ) );
				if ( b.local ) {
					states.push( __( 'also on this server', 'wp-nextgen-migration' ) );
				}
				if ( b.locked_until ) {
					states.push( __( 'locked until', 'wp-nextgen-migration' ) + ' ' + b.locked_until );
				}
				cell( states.join( ', ' ) );
				const act = cell( '' );
				act.className = 'wpngm-actions';
				const btn = ( label, action, cls ) => {
					const el = document.createElement( 'button' );
					el.type = 'button';
					el.className = 'button button-small ' + ( cls || '' );
					el.textContent = label;
					el.dataset.wpngmAction = action;
					el.dataset.id = panel.dataset.id;
					el.dataset.site = b.site;
					el.dataset.uuid = b.uuid;
					act.appendChild( el );
				};
				if ( panel.dataset.canDownload === '1' && b.complete && ! b.local ) {
					btn( __( 'Download to this site', 'wp-nextgen-migration' ), 'download-remote' );
				}
				if ( panel.dataset.canDelete === '1' && ! ( b.locked_until && new Date( b.locked_until.replace( ' ', 'T' ) + 'Z' ) > new Date() ) ) {
					btn( __( 'Delete', 'wp-nextgen-migration' ), 'delete-remote', 'button-link-delete' );
				}
				rows.appendChild( tr );
			} );
			panel.scrollIntoView( { behavior: 'smooth' } );
		},

		async 'download-remote'( button ) {
			const path = '/storage/' + encodeURIComponent( button.dataset.id ) + '/backups/' + encodeURIComponent( button.dataset.site ) + '/' + encodeURIComponent( button.dataset.uuid );
			try {
				const res = await api( path + '/download', { method: 'POST' } );
				announce( __( 'Download started. Follow it on the Migration page, then unlock the package there.', 'wp-nextgen-migration' ), 'success' );
				if ( res.job_id ) {
					pollJob( res.job_id );
				}
				button.remove();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'delete-remote'( button ) {
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( __( 'Permanently delete this backup from the destination?', 'wp-nextgen-migration' ) ) ) {
				return;
			}
			const path = '/storage/' + encodeURIComponent( button.dataset.id ) + '/backups/' + encodeURIComponent( button.dataset.site ) + '/' + encodeURIComponent( button.dataset.uuid );
			try {
				await api( path, { method: 'DELETE' } );
				announce( __( 'Remote copy deleted.', 'wp-nextgen-migration' ), 'success' );
				button.closest( 'tr' ).remove();
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'copy-backup'( button ) {
			const select = document.getElementById( 'wpngm-copy-dest-' + button.dataset.uuid );
			if ( ! select || ! select.value ) {
				return;
			}
			try {
				const res = await api( '/backups/' + encodeURIComponent( button.dataset.uuid ) + '/copies', { method: 'POST', data: { destination_id: parseInt( select.value, 10 ) } } );
				announce( __( 'Copy queued.', 'wp-nextgen-migration' ), 'success' );
				if ( res.job_id ) {
					pollJob( res.job_id );
				}
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},

		async 'cancel-job'( button ) {
			const id = button.dataset.jobId;
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( __( 'Cancel this job? Partial work will be cleaned up.', 'wp-nextgen-migration' ) ) ) {
				return;
			}
			try {
				await api( '/jobs/' + encodeURIComponent( id ) + '/cancel', { method: 'POST' } );
				announce( __( 'Cancellation requested. The job stops at its next checkpoint.', 'wp-nextgen-migration' ), 'success' );
				pollJob( id );
			} catch ( err ) {
				announce( errorMessage( err ), 'error' );
			}
		},
	};

	// Destination form: show only the fields of the chosen type.
	const destForm = document.getElementById( 'wpngm-dest-form' );
	if ( destForm ) {
		const syncDest = () => {
			const type = destForm.querySelector( '[name="type"]' ).value;
			destForm.querySelectorAll( '[data-types]' ).forEach( ( el ) => {
				el.hidden = ! el.dataset.types.split( ' ' ).includes( type );
			} );
		};
		destForm.addEventListener( 'change', syncDest );
		syncDest();
	}

	// Schedule form: show only the fields that apply to the chosen frequency/mode.
	const scheduleForm = document.getElementById( 'wpngm-schedule-form' );
	if ( scheduleForm ) {
		const syncSchedule = () => {
			const freq = scheduleForm.querySelector( '[name="frequency"]' ).value;
			scheduleForm.querySelectorAll( '[data-show]' ).forEach( ( el ) => {
				el.hidden = el.dataset.show !== freq;
			} );
			scheduleForm.querySelector( '[name="time"]' ).closest( 'label' ).hidden = freq === 'every_15_minutes';
			scheduleForm.querySelector( '[data-show-mode]' ).hidden = scheduleForm.querySelector( '[name="mode"]' ).value === 'full';
		};
		scheduleForm.addEventListener( 'change', syncSchedule );
		syncSchedule();
	}

	function renderChecks( list, checks ) {
		list.textContent = '';
		checks.forEach( ( c ) => {
			const li = document.createElement( 'li' );
			li.className = 'wpngm-status-' + c.status;
			li.textContent = ( c.status === 'pass' ? '✓ ' : c.status === 'warn' ? '! ' : '✗ ' ) + c.message;
			list.appendChild( li );
		} );
	}

	// ---- Restore page: scope, table list, and a browser into the backup's files.
	const aliasComponent = { plugins: 'plugins', 'mu-plugins': 'mu_plugins', themes: 'themes', uploads: 'uploads', 'wp-content': 'content_other', core: 'core' };
	const restoreState = {
		form: document.getElementById( 'wpngm-restore-form' ),
		paths: new Set(),
		tables: [],
		uuid() {
			return this.form.querySelector( '[name="backup"]' ).value;
		},
	};

	function restoreRequest() {
		const f = restoreState.form;
		const body = {
			pre_backup: f.querySelector( '[name="pre_backup"]' ).checked,
			acknowledge_no_recent_backup: f.querySelector( '[name="acknowledge_no_recent_backup"]' ).checked,
		};
		if ( f.querySelector( '[name="scope"]:checked' ).value === 'selective' ) {
			const comps = new Set( Array.from( f.querySelectorAll( '[name="components[]"]:checked' ) ).map( ( b ) => b.value ) );
			restoreState.paths.forEach( ( p ) => comps.add( aliasComponent[ p.split( '/' )[ 0 ] ] ) );
			body.components = Array.from( comps );
			const tables = Array.from( f.querySelectorAll( '[name="tables[]"]:checked' ) ).map( ( b ) => b.value );
			if ( tables.length && tables.length < restoreState.tables.length ) {
				body.tables = tables;
			}
			if ( restoreState.paths.size ) {
				body.paths = Array.from( restoreState.paths );
			}
		}
		return body;
	}

	function renderPaths() {
		const out = document.getElementById( 'wpngm-paths' );
		if ( ! out ) {
			return; // Selective restore is a Pro feature.
		}
		out.textContent = '';
		if ( ! restoreState.paths.size ) {
			out.textContent = __( 'none (whole components)', 'wp-nextgen-migration' );
		}
		restoreState.paths.forEach( ( p ) => {
			const tag = document.createElement( 'button' );
			tag.type = 'button';
			tag.className = 'button button-small';
			tag.textContent = p + ' ✕';
			tag.addEventListener( 'click', () => {
				restoreState.paths.delete( p );
				renderPaths();
				browse( restoreState.prefix || '' );
			} );
			out.appendChild( tag );
		} );
	}

	async function browse( prefix ) {
		const box = document.getElementById( 'wpngm-browser' );
		if ( ! box ) {
			return;
		}
		restoreState.prefix = prefix;
		box.textContent = __( 'Loading…', 'wp-nextgen-migration' );
		let res;
		try {
			res = await api( '/backups/' + encodeURIComponent( restoreState.uuid() ) + '/contents?prefix=' + encodeURIComponent( prefix ) );
		} catch ( err ) {
			box.textContent = errorMessage( err );
			return;
		}
		box.textContent = '';
		if ( prefix ) {
			const up = document.createElement( 'button' );
			up.type = 'button';
			up.className = 'button-link';
			up.textContent = '↑ ' + prefix;
			const parent = prefix.replace( /[^/]+\/$/, '' );
			up.addEventListener( 'click', () => browse( parent ) );
			box.appendChild( up );
		}
		const ul = document.createElement( 'ul' );
		res.entries.forEach( ( e ) => {
			const li = document.createElement( 'li' );
			const cb = document.createElement( 'input' );
			cb.type = 'checkbox';
			cb.checked = restoreState.paths.has( e.path );
			cb.disabled = ! prefix; // Top level = whole components (use the checkboxes above).
			cb.setAttribute( 'aria-label', e.path );
			cb.addEventListener( 'change', () => {
				if ( cb.checked ) {
					restoreState.paths.add( e.path );
				} else {
					restoreState.paths.delete( e.path );
				}
				renderPaths();
			} );
			li.appendChild( cb );
			const name = document.createElement( e.type === 'dir' ? 'button' : 'span' );
			name.textContent = ' ' + e.name + ( e.type === 'dir' ? '/' : '' ) + ' ';
			if ( e.type === 'dir' ) {
				name.type = 'button';
				name.className = 'button-link';
				name.addEventListener( 'click', () => browse( e.path ) );
			}
			li.appendChild( name );
			const meta = document.createElement( 'span' );
			meta.className = 'wpngm-muted';
			meta.textContent = '(' + e.files + ' ' + __( 'files', 'wp-nextgen-migration' ) + ', ' + Math.max( 1, Math.round( e.bytes / 1024 ) ) + ' KB)';
			li.appendChild( meta );
			ul.appendChild( li );
		} );
		box.appendChild( ul );
		if ( res.truncated ) {
			box.appendChild( document.createTextNode( __( 'Only the first entries are shown; open a sub-folder.', 'wp-nextgen-migration' ) ) );
		}
		if ( ! prefix && res.tables ) {
			restoreState.tables = res.tables;
			const tbox = document.getElementById( 'wpngm-tables' );
			tbox.textContent = '';
			res.tables.forEach( ( t ) => {
				const label = document.createElement( 'label' );
				label.className = 'wpngm-check-inline';
				const cb = document.createElement( 'input' );
				cb.type = 'checkbox';
				cb.name = 'tables[]';
				cb.value = t;
				cb.checked = true;
				label.appendChild( cb );
				label.appendChild( document.createTextNode( ' ' + t + ' (' + ( res.rows[ t ] || 0 ) + ')' ) );
				tbox.appendChild( label );
			} );
		}
	}

	if ( restoreState.form ) {
		const f = restoreState.form;
		const sync = () => {
			const selective = f.querySelector( '[name="scope"]:checked' ).value === 'selective';
			document.getElementById( 'wpngm-selective' ).hidden = ! selective;
			document.getElementById( 'wpngm-ack' ).hidden = f.querySelector( '[name="pre_backup"]' ).checked;
		};
		f.addEventListener( 'change', ( e ) => {
			if ( e.target.name === 'backup' ) {
				restoreState.paths.clear();
				renderPaths();
				browse( '' );
			}
			sync();
		} );
		sync();
		renderPaths();
		browse( '' );
	}

	function migrationRequest() {
		const form = document.getElementById( 'wpngm-migrate-form' );
		const data = new FormData( form );
		return {
			uuid: encodeURIComponent( data.get( 'package' ) ),
			body: {
				components: data.getAll( 'components[]' ),
				acknowledge_no_recent_backup: data.get( 'acknowledge_no_recent_backup' ) === '1',
			},
		};
	}

	// SHA-256 of an ArrayBuffer as hex. crypto.subtle only exists on HTTPS or
	// localhost, so plain-HTTP admin screens use the small fallback below.
	async function sha256Hex( buf ) {
		if ( window.crypto && window.crypto.subtle ) {
			const d = await window.crypto.subtle.digest( 'SHA-256', buf );
			return Array.from( new Uint8Array( d ) ).map( ( b ) => b.toString( 16 ).padStart( 2, '0' ) ).join( '' );
		}
		return sha256Fallback( new Uint8Array( buf ) );
	}

	function sha256Fallback( bytes ) {
		const K = new Uint32Array( [
			0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5, 0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
			0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da, 0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
			0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85, 0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
			0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3, 0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
		] );
		const H = new Uint32Array( [ 0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19 ] );
		const len = bytes.length;
		const padded = new Uint8Array( ( ( len + 9 + 63 ) >> 6 ) << 6 );
		padded.set( bytes );
		padded[ len ] = 0x80;
		const view = new DataView( padded.buffer );
		view.setUint32( padded.length - 8, Math.floor( len / 0x20000000 ) );
		view.setUint32( padded.length - 4, ( len << 3 ) >>> 0 );
		const W = new Uint32Array( 64 );
		const rotr = ( x, n ) => ( x >>> n ) | ( x << ( 32 - n ) );
		for ( let off = 0; off < padded.length; off += 64 ) {
			for ( let i = 0; i < 16; i++ ) {
				W[ i ] = view.getUint32( off + i * 4 );
			}
			for ( let i = 16; i < 64; i++ ) {
				const s0 = rotr( W[ i - 15 ], 7 ) ^ rotr( W[ i - 15 ], 18 ) ^ ( W[ i - 15 ] >>> 3 );
				const s1 = rotr( W[ i - 2 ], 17 ) ^ rotr( W[ i - 2 ], 19 ) ^ ( W[ i - 2 ] >>> 10 );
				W[ i ] = ( W[ i - 16 ] + s0 + W[ i - 7 ] + s1 ) >>> 0;
			}
			let [ a, b, c, d, e, f, g, h ] = H;
			for ( let i = 0; i < 64; i++ ) {
				const t1 = ( h + ( rotr( e, 6 ) ^ rotr( e, 11 ) ^ rotr( e, 25 ) ) + ( ( e & f ) ^ ( ~e & g ) ) + K[ i ] + W[ i ] ) >>> 0;
				const t2 = ( ( rotr( a, 2 ) ^ rotr( a, 13 ) ^ rotr( a, 22 ) ) + ( ( a & b ) ^ ( a & c ) ^ ( b & c ) ) ) >>> 0;
				h = g;
				g = f;
				f = e;
				e = ( d + t1 ) >>> 0;
				d = c;
				c = b;
				b = a;
				a = ( t1 + t2 ) >>> 0;
			}
			H[ 0 ] += a;
			H[ 1 ] += b;
			H[ 2 ] += c;
			H[ 3 ] += d;
			H[ 4 ] += e;
			H[ 5 ] += f;
			H[ 6 ] += g;
			H[ 7 ] += h;
		}
		return Array.from( H ).map( ( x ) => x.toString( 16 ).padStart( 8, '0' ) ).join( '' );
	}

	const terminal = [ 'completed', 'failed', 'cancelled' ];

	function updateRow( job ) {
		const row = document.querySelector( 'tr[data-job-id="' + job.id + '"]' );
		if ( ! row ) {
			return;
		}
		const status = row.querySelector( '[data-field="status"]' );
		if ( status ) {
			status.textContent = job.status;
			status.className = 'wpngm-badge wpngm-badge-' + job.status;
		}
		const progress = row.querySelector( '[data-field="progress"]' );
		if ( progress ) {
			progress.value = job.progress;
			progress.textContent = Math.round( job.progress ) + '%';
		}
		const msg = row.querySelector( '[data-field="message"]' );
		if ( msg ) {
			msg.textContent = job.message;
		}
		if ( terminal.includes( job.status ) ) {
			row.dataset.terminal = '1';
			const btn = row.querySelector( '[data-wpngm-action="cancel-job"]' );
			if ( btn ) {
				btn.remove();
			}
		}
	}

	// Long backups keep polling (about 2 hours at the slow interval).
	function pollJob( id, attempt = 0, reload = false ) {
		if ( attempt > 2000 ) {
			return;
		}
		setTimeout( async () => {
			try {
				const job = await api( '/jobs/' + encodeURIComponent( id ) );
				updateRow( job );
				if ( terminal.includes( job.status ) ) {
					const row = document.querySelector( 'tr[data-job-id="' + job.id + '"]' );
					announce(
						job.status === 'completed' ? job.message : job.status + ': ' + ( job.error || job.message ),
						job.status === 'completed' ? 'success' : 'error'
					);
					if ( ! row || row.dataset.reload === '1' || reload ) {
						setTimeout( () => window.location.reload(), 2500 );
					}
					return;
				}
			} catch ( e ) {
				// Keep polling on transient errors.
			}
			pollJob( id, attempt + 1, reload );
		}, attempt < 5 ? 1500 : 4000 );
	}

	// Backup form: components are editable only for a custom selection; the
	// wp-config.php component requires encryption.
	const backupForm = document.getElementById( 'wpngm-backup-form' );
	if ( backupForm ) {
		const defaults = JSON.parse( backupForm.dataset.defaults || '{}' );
		const sync = () => {
			const type = ( backupForm.querySelector( 'input[name="type"]:checked' ) || {} ).value || 'full';
			const encrypt = backupForm.querySelector( 'input[name="encrypt"]' );
			backupForm.querySelectorAll( 'input[name="components[]"]' ).forEach( ( box ) => {
				if ( type !== 'custom' ) {
					box.checked = ( defaults[ type ] || [] ).includes( box.value );
				}
				const needsCrypt = box.dataset.requiresEncryption === '1' && ! ( encrypt && encrypt.checked );
				if ( needsCrypt ) {
					box.checked = false;
				}
				box.disabled = type !== 'custom' || needsCrypt;
			} );
		};
		backupForm.addEventListener( 'change', sync );
		sync();
	}

	document.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( '[data-wpngm-action]' );
		if ( ! button ) {
			return;
		}
		const handler = actions[ button.dataset.wpngmAction ];
		if ( handler ) {
			event.preventDefault();
			withBusy( button, () => handler( button ) );
		}
	} );

	// Poll unfinished jobs already on the page.
	document.querySelectorAll( 'tr[data-job-id][data-terminal="0"]' ).forEach( ( row ) => pollJob( row.dataset.jobId ) );

	// Theme preference (persisted per user).
	const themeSelect = document.getElementById( 'wpngm-theme' );
	if ( themeSelect ) {
		themeSelect.addEventListener( 'change', async () => {
			const wrap = document.querySelector( '.wpngm' );
			const theme = themeSelect.value;
			wrap.classList.remove( 'wpngm-theme-auto', 'wpngm-theme-light', 'wpngm-theme-dark' );
			wrap.classList.add( 'wpngm-theme-' + theme );
			const body = new URLSearchParams( { action: 'wpngm_set_theme', theme, _ajax_nonce: WPNGM.themeNonce } );
			try {
				const res = await fetch( WPNGM.ajaxUrl, { method: 'POST', credentials: 'same-origin', body } );
				if ( ! res.ok ) {
					throw new Error();
				}
			} catch ( e ) {
				announce( __( 'Theme preference could not be saved.', 'wp-nextgen-migration' ), 'error' );
			}
		} );
	}
}() );
