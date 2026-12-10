/* global jQuery, advdwData, wp, tb_show */
( function ( $ ) {
	'use strict';

	var S = window.advdwData || {};
	var i18n = S.i18n || {};

	// wp_localize_script() turns top-level numbers into strings, and "0" is truthy.
	S.translations = parseInt( S.translations, 10 ) || 0;
	var $doc = $( document );

	function sprintf( str ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return str.replace( /%(\d+\$)?[sd]/g, function ( match, pos ) {
			return pos ? args[ parseInt( pos, 10 ) - 1 ] : args[ i++ ];
		} );
	}

	function speak( msg ) {
		if ( window.wp && window.wp.a11y ) {
			wp.a11y.speak( msg );
		}
	}

	function errorFrom( response ) {
		var data = response && response.data;
		if ( data && data.errorCode === 'unable_to_connect_to_filesystem' ) {
			return i18n.fsError;
		}
		if ( data && ( data.errorMessage || data.message ) ) {
			return data.errorMessage || data.message;
		}
		if ( typeof data === 'string' && data ) {
			return data;
		}
		return i18n.genericError;
	}

	/**
	 * Finds a WordPress JSON response inside text that may have PHP notices
	 * or other output printed before it (common when WP_DEBUG_DISPLAY is on).
	 */
	function salvageJson( text ) {
		var start = ( text || '' ).indexOf( '{"success"' );
		if ( start === -1 ) {
			return null;
		}
		try {
			return JSON.parse( text.slice( start ) );
		} catch ( e ) {
			return null;
		}
	}

	/** A specific, actionable message for a request that didn't return a normal response. */
	function describeFailure( xhr, status ) {
		var body = $.trim( xhr.responseText || '' );
		if ( body === '0' ) {
			// admin-ajax.php says "0" when no plugin handles the action.
			return i18n.errHandlerMissing;
		}
		if ( body === '-1' || xhr.status === 403 ) {
			return i18n.errSession;
		}
		if ( status === 'timeout' ) {
			return i18n.errTimeout;
		}
		if ( xhr.status === 0 ) {
			return i18n.errNetwork;
		}
		// DOMParser never runs scripts or loads images, so it's safe for arbitrary server output.
		var text = body ? new DOMParser().parseFromString( body, 'text/html' ).body.textContent : '';
		var snippet = ( text || '' ).replace( /\s+/g, ' ' ).trim().slice( 0, 160 );
		return sprintf( xhr.status >= 500 ? i18n.errServer : i18n.errUnexpected, xhr.status ) + ( snippet ? ' — ' + snippet : '' );
	}

	/**
	 * POST to admin-ajax and normalise the result into a resolved (data) or
	 * rejected (message) promise.
	 */
	// Actions that change plugins, themes or core, so Health Checks re-runs after them.
	var CHANGES_SITE = [ 'advdw_toggle_plugin', 'advdw_activate_theme', 'advdw_update_core', 'advdw_update_translations', 'advdw_cleanup' ];

	function post( action, data, nonce ) {
		var deferred = $.Deferred();
		var settle = function ( response ) {
			if ( response && response.success ) {
				if ( CHANGES_SITE.indexOf( action ) !== -1 ) {
					queueHealthCheck();
				}
				deferred.resolve( response.data || {} );
			} else {
				deferred.reject( errorFrom( response ) );
			}
		};

		$.ajax( {
			url: S.ajaxUrl,
			method: 'POST',
			dataType: 'json',
			data: $.extend( { action: action, _ajax_nonce: nonce || S.nonce }, data || {} ),
		} ).done( function ( response, status, xhr ) {
			// "0" and "-1" are valid JSON, so they arrive here rather than in fail().
			if ( response === 0 || response === -1 ) {
				deferred.reject( describeFailure( xhr, status ) );
				return;
			}
			settle( response );
		} ).fail( function ( xhr, status ) {
			var json = xhr.responseJSON || salvageJson( xhr.responseText );
			if ( json && typeof json === 'object' && 'success' in json ) {
				settle( json );
				return;
			}
			deferred.reject( describeFailure( xhr, status ) );
		} );
		return deferred.promise();
	}

	var api = {
		updatePlugin: function ( file, slug ) {
			return post( 'update-plugin', { plugin: file, slug: slug }, S.updatesNonce );
		},
		updateTheme: function ( slug ) {
			return post( 'update-theme', { slug: slug }, S.updatesNonce );
		},
		deletePlugin: function ( file, slug ) {
			return post( 'delete-plugin', { plugin: file, slug: slug }, S.updatesNonce );
		},
		deleteTheme: function ( slug ) {
			return post( 'delete-theme', { slug: slug }, S.updatesNonce );
		},
		togglePlugin: function ( file, state ) {
			return post( 'advdw_toggle_plugin', { plugin: file, state: state } );
		},
		toggleAuto: function ( type, asset, state ) {
			return post( 'toggle-auto-updates', { type: type, asset: asset, state: state }, S.updatesNonce );
		},
		updateCore: function () {
			return post( 'advdw_update_core', { version: S.core.to, locale: S.core.locale } );
		},
		updateTranslations: function () {
			return post( 'advdw_update_translations' );
		},
	};

	/* ------------------------------------------------------------------
	 * Item helpers
	 * ------------------------------------------------------------------ */

	function itemData( $item ) {
		return {
			type: $item.attr( 'data-type' ),
			id: $item.attr( 'data-id' ),
			slug: $item.attr( 'data-slug' ),
			name: $item.attr( 'data-name' ),
		};
	}

	function findItem( type, id ) {
		return $( '.advdw-item' ).filter( function () {
			return this.getAttribute( 'data-type' ) === type && this.getAttribute( 'data-id' ) === id;
		} );
	}

	function showItemError( $item, message ) {
		$item.find( '.advdw-item-error' ).first().text( message ).prop( 'hidden', ! message );
	}

	function setBusy( $btn, busy, label ) {
		if ( ! $btn.data( 'label' ) ) {
			$btn.data( 'label', $btn.text().trim() );
		}
		$btn.prop( 'disabled', busy ).toggleClass( 'updating-message', busy );
		$btn.text( label || $btn.data( 'label' ) );
	}

	/** Refresh every stat counter from the DOM. */
	function recount() {
		var $plugins = $( '.advdw-plugins details[data-advdw-key="plugins"] .advdw-item' );
		var $themes = $( '.advdw-themes .advdw-item' );
		var pending = S.updates.filter( function ( u ) {
			return ! u.done;
		} ).length + ( S.core ? 1 : 0 ) + ( S.translations ? 1 : 0 );

		var counts = {
			'plugins-total': $plugins.length,
			'plugins-active': $plugins.filter( '.is-active' ).length,
			'plugins-inactive': $plugins.filter( '.is-inactive' ).length,
			'plugins-updates': $plugins.filter( '.has-update' ).length,
			'themes-total': $themes.length,
			'themes-others': $( '.advdw-themes details .advdw-item' ).length,
			'themes-updates': $themes.filter( '.has-update' ).length,
			'themes-others-updates': $( '.advdw-themes details .advdw-item.has-update' ).length,
			'updates-total': pending,
		};

		$.each( counts, function ( key, value ) {
			$( '[data-stat="' + key + '"]' ).text( value );
		} );

		// Update pills: show the count, or swap to a green "Up to date" once nothing is left.
		$( '[data-pill]' ).each( function () {
			var n = counts[ this.getAttribute( 'data-pill' ) ];
			if ( n === undefined ) {
				return;
			}
			if ( n ) {
				$( this ).text( sprintf( n === 1 ? i18n.nUpdateShort : i18n.nUpdatesShort, n ) );
			} else {
				$( this ).replaceWith(
					$( '<span class="advdw-pill advdw-pill-good">' ).append( '<span class="dashicons dashicons-yes" aria-hidden="true"></span>', document.createTextNode( i18n.upToDate ) )
				);
			}
		} );

		refreshOverviewRows();

		// Overview banner: live count, or green once everything's done.
		var $banner = $( '[data-banner]' );
		if ( pending ) {
			$banner.find( '[data-banner-title]' ).text( sprintf( pending === 1 ? i18n.nUpdate : i18n.nUpdates, pending ) );
		} else if ( $banner.hasClass( 'is-update' ) ) {
			$banner.removeClass( 'is-update' ).addClass( 'is-good' );
			$banner.find( '.advdw-banner-icon .dashicons' ).removeClass( 'dashicons-update' ).addClass( 'dashicons-yes' );
			$banner.find( '[data-banner-title]' ).text( i18n.everythingUpToDate );
		}

		// Hide "Update N …" buttons once nothing is left for their scope.
		$( '.advdw-update-all' ).each( function () {
			var scope = this.getAttribute( 'data-scope' );
			var left = S.updates.filter( function ( u ) {
				return ! u.done && ( scope === 'all' || u.type === scope );
			} ).length;
			if ( scope === 'all' ) {
				left += ( S.core ? 1 : 0 ) + ( S.translations ? 1 : 0 );
			}
			$( this ).toggle( left > 0 );
		} );
	}

	var OK_ICON = '<span class="dashicons dashicons-yes-alt advdw-status advdw-status-good" aria-hidden="true"></span>';

	/** Keeps the System Overview update rows and tiles in step with S.updates. */
	function refreshOverviewRows() {
		[ 'plugin', 'theme' ].forEach( function ( scope ) {
			var left = S.updates.filter( function ( u ) {
				return ! u.done && u.type === scope;
			} );
			var $row = $( '[data-update-row="' + scope + '"]' );
			var countText = sprintf( left.length === 1 ? i18n.nUpdate : i18n.nUpdates, left.length );

			if ( left.length ) {
				$row.find( '.advdw-row-status' ).text( countText );
			} else if ( $row.hasClass( 'has-update' ) ) {
				markRowUpToDate( $row );
			}

			var $tile = $( '[data-update-status="' + scope + '"]' );
			if ( scope === 'plugin' ) {
				$tile.text( left.length ? countText : i18n.upToDate );
				$tile.closest( '.advdw-stat' ).toggleClass( 'advdw-stat-update', !! left.length ).toggleClass( 'advdw-stat-good', ! left.length );
			} else {
				var activeLeft = left.filter( function ( u ) {
					return u.active;
				} ).length;
				if ( ! activeLeft && $tile.closest( '.advdw-stat' ).hasClass( 'advdw-stat-update' ) ) {
					$tile.text( i18n.upToDate );
					$tile.closest( '.advdw-stat' ).removeClass( 'advdw-stat-update' ).addClass( 'advdw-stat-good' );
				}
			}
		} );
	}

	function markUpdated( type, id, newVersion ) {
		S.updates.forEach( function ( u ) {
			if ( u.type === type && u.id === id ) {
				u.done = true;
				newVersion = newVersion || u.to;
			}
		} );

		var $item = findItem( type, id );
		$item.removeClass( 'has-update' );
		$item.find( '.advdw-item-version' ).first().text( newVersion );
		$item.find( '.advdw-item-update, .advdw-upgrade-notice' ).remove();
		$item.find( '.advdw-do-update' )
			.removeClass( 'updating-message button-primary' )
			.addClass( 'updated-message' )
			.prop( 'disabled', true )
			.text( i18n.updated );
		showItemError( $item, '' );
		recount();
		queueHealthCheck();
	}

	function runItemUpdate( type, id, slug ) {
		return type === 'plugin' ? api.updatePlugin( id, slug ) : api.updateTheme( slug );
	}

	/* ------------------------------------------------------------------
	 * Per-item actions
	 * ------------------------------------------------------------------ */

	$doc.on( 'click', '.advdw-do-update', function () {
		var $btn = $( this );
		var $item = $btn.closest( '.advdw-item' );
		var d = itemData( $item );

		setBusy( $btn, true, i18n.updating );
		showItemError( $item, '' );

		runItemUpdate( d.type, d.id, d.slug )
			.done( function ( data ) {
				markUpdated( d.type, d.id, data.newVersion );
				speak( d.name + ': ' + i18n.updated );
			} )
			.fail( function ( message ) {
				setBusy( $btn, false, i18n.retry );
				showItemError( $item, message );
				speak( d.name + ': ' + message );
			} );
	} );

	$doc.on( 'click', '.advdw-do-toggle', function () {
		var $btn = $( this );
		var $item = $btn.closest( '.advdw-item' );
		var d = itemData( $item );
		var state = $btn.attr( 'data-state' );
		var question;

		if ( state === 'deactivate' ) {
			question = $item.attr( 'data-self' ) === '1' ? i18n.confirmDeactivateSelf : i18n.confirmDeactivate;
		} else {
			question = i18n.confirmActivate;
		}
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( sprintf( question, d.name ) ) ) {
			return;
		}

		setBusy( $btn, true, state === 'deactivate' ? i18n.deactivating : i18n.activating );
		showItemError( $item, '' );

		api.togglePlugin( d.id, state )
			.done( function ( data ) {
				var active = !! data.active;
				$item.toggleClass( 'is-active', active ).toggleClass( 'is-inactive', ! active );
				$item.find( '.advdw-state-badge' ).toggleClass( 'advdw-badge-good', active ).text( active ? i18n.active : i18n.inactive );
				$btn.attr( 'data-state', active ? 'deactivate' : 'activate' ).data( 'label', active ? i18n.deactivate : i18n.activate );
				setBusy( $btn, false );
				recount();
				speak( d.name + ': ' + ( active ? i18n.active : i18n.inactive ) );
			} )
			.fail( function ( message ) {
				setBusy( $btn, false );
				showItemError( $item, state === 'activate' && message === i18n.genericError ? i18n.activationFailed : message );
			} );
	} );

	$doc.on( 'click', '.advdw-do-auto', function () {
		var $btn = $( this );
		var $item = $btn.closest( '.advdw-item' );
		var d = itemData( $item );
		var state = $btn.attr( 'data-state' );

		setBusy( $btn, true );
		api.toggleAuto( d.type, d.id, state )
			.done( function () {
				var on = state === 'enable';
				$item.find( '.advdw-auto-badge' ).prop( 'hidden', ! on );
				$btn.attr( 'data-state', on ? 'disable' : 'enable' ).data( 'label', on ? i18n.disableAuto : i18n.enableAuto );
				setBusy( $btn, false );
			} )
			.fail( function ( message ) {
				setBusy( $btn, false );
				showItemError( $item, message );
			} );
	} );

	$doc.on( 'click', '.advdw-do-delete', function () {
		var $btn = $( this );
		var $item = $btn.closest( '.advdw-item' );
		var d = itemData( $item );
		var isActivePlugin = d.type === 'plugin' && $item.hasClass( 'is-active' );

		// eslint-disable-next-line no-alert
		if ( ! window.confirm( sprintf( isActivePlugin ? i18n.confirmDeleteActive : i18n.confirmDelete, d.name ) ) ) {
			return;
		}

		setBusy( $btn, true, i18n.deleting );
		showItemError( $item, '' );

		var chain;
		if ( d.type === 'plugin' ) {
			// Core refuses to delete active plugins, so deactivate first.
			chain = ( isActivePlugin ? api.togglePlugin( d.id, 'deactivate' ) : $.Deferred().resolve().promise() )
				.then( function () {
					return api.deletePlugin( d.id, d.slug );
				} );
		} else {
			chain = api.deleteTheme( d.slug );
		}

		chain
			.done( function () {
				S.updates.forEach( function ( u ) {
					if ( u.type === d.type && u.id === d.id ) {
						u.done = true;
					}
				} );
				$item.fadeOut( 200, function () {
					$item.remove();
					recount();
				} );
				speak( d.name + ' deleted.' );
			} )
			.fail( function ( message ) {
				setBusy( $btn, false );
				showItemError( $item, message );
				if ( isActivePlugin ) {
					// It may have been deactivated before the delete failed.
					$item.removeClass( 'is-active' ).addClass( 'is-inactive' );
					recount();
				}
			} );
	} );

	$doc.on( 'click', '.advdw-do-activate-theme', function () {
		var $btn = $( this );
		var $item = $btn.closest( '.advdw-item' );
		var d = itemData( $item );

		// eslint-disable-next-line no-alert
		if ( ! window.confirm( sprintf( i18n.confirmActivateTheme, d.name ) ) ) {
			return;
		}

		setBusy( $btn, true, i18n.activating );
		post( 'advdw_activate_theme', { stylesheet: d.id } )
			.done( function () {
				window.location.reload();
			} )
			.fail( function ( message ) {
				setBusy( $btn, false );
				showItemError( $item, message );
			} );
	} );

	/** Switches an overview update row to its "Up to date" state. */
	function markRowUpToDate( $row ) {
		$row.removeClass( 'has-update' );
		$row.find( '.advdw-row-status' ).removeClass( 'advdw-item-update' ).addClass( 'advdw-item-meta' ).html( OK_ICON ).append( document.createTextNode( i18n.upToDate ) );
		$row.find( '.advdw-item-actions' ).remove();
		$row.find( '.advdw-item-error' ).prop( 'hidden', true );
	}

	function markCoreUpdated( newVersion ) {
		newVersion = newVersion || ( S.core && S.core.to );
		S.core = null;
		S.coreUpdated = true;
		markRowUpToDate( $( '[data-update-row="core"]' ) );
		$( '[data-stat="core-version"]' ).text( newVersion );
		$( '[data-update-status="core"]' ).text( i18n.upToDate ).closest( '.advdw-stat' ).removeClass( 'advdw-stat-update' ).addClass( 'advdw-stat-good' );
		recount();
	}

	function markTranslationsUpdated() {
		S.translations = 0;
		markRowUpToDate( $( '[data-update-row="translations"]' ) );
		recount();
	}

	function coreError( message ) {
		var $err = $( '[data-update-row="core"] .advdw-item-error' ).empty().prop( 'hidden', false );
		$err.append( document.createTextNode( message + ' ' ) );
		$err.append( $( '<a>' ).attr( 'href', i18n.coreFallbackUrl ).text( i18n.coreFallback ) );
	}

	/** Runs one queued update by key: 'core', 'translations' or 'u{index}'. */
	function runUpdate( key ) {
		if ( key === 'core' ) {
			return api.updateCore().done( function ( data ) {
				markCoreUpdated( data.newVersion );
			} ).fail( coreError );
		}
		if ( key === 'translations' ) {
			return api.updateTranslations().done( markTranslationsUpdated ).fail( function ( message ) {
				showItemError( $( '[data-update-row="translations"]' ), message );
			} );
		}
		var u = S.updates[ parseInt( key.slice( 1 ), 10 ) ];
		return runItemUpdate( u.type, u.id, u.slug ).done( function ( data ) {
			markUpdated( u.type, u.id, data.newVersion );
		} ).fail( function ( message ) {
			showItemError( findItem( u.type, u.id ), message );
		} );
	}

	$doc.on( 'click', '.advdw-core-update', function () {
		var $btn = $( this );
		// eslint-disable-next-line no-alert
		if ( ! S.core || ! window.confirm( sprintf( i18n.confirmCore, S.core.to ) ) ) {
			return;
		}
		$( '[data-update-row="core"] .advdw-item-error' ).prop( 'hidden', true );
		setBusy( $btn, true, i18n.updating );
		runUpdate( 'core' )
			.done( function () {
				speak( i18n.coreReloadNote );
			} )
			.fail( function () {
				setBusy( $btn, false, i18n.retry );
			} );
	} );

	$doc.on( 'click', '.advdw-translations-update', function () {
		var $btn = $( this );
		setBusy( $btn, true, i18n.updating );
		runUpdate( 'translations' )
			.done( function () {
				speak( i18n.updated );
			} )
			.fail( function () {
				setBusy( $btn, false, i18n.retry );
			} );
	} );

	/* ------------------------------------------------------------------
	 * "Update all" dialog
	 * ------------------------------------------------------------------ */

	var dialog = document.getElementById( 'advdw-update-dialog' );
	var $dialog = $( dialog );
	var running = false;

	function dialogRow( key, label, type, from, to, enabled, note ) {
		var $tr = $( '<tr>' ).attr( 'data-key', key );
		var $check = $( '<input type="checkbox" class="advdw-dialog-check">' ).prop( { checked: enabled, disabled: ! enabled } ).val( key );
		if ( ! enabled ) {
			$check.attr( 'data-locked', '1' );
		}
		$tr.append( $( '<th scope="row" class="check-column">' ).append( $check ) );
		var $name = $( '<td>' ).append( $( '<strong>' ).text( label ) );
		if ( note ) {
			$name.append( $( '<br>' ), $( '<span class="advdw-item-meta">' ).text( note ) );
		}
		$tr.append( $name );
		$tr.append( $( '<td>' ).text( type ) );
		$tr.append( $( '<td class="advdw-version-cell">' ).text( from ? from + ' → ' + to : to ) );
		$tr.append( '<td class="advdw-col-status"></td>' );
		return $tr;
	}

	function openDialog( scope ) {
		if ( ! dialog ) {
			return;
		}

		var $body = $dialog.find( 'tbody' ).empty();
		$dialog.find( '.advdw-dialog-summary' ).text( '' );
		$dialog.find( '.advdw-check-all' ).prop( 'checked', true ).prop( 'disabled', false );

		S.updates.forEach( function ( u, index ) {
			if ( u.done || ( scope !== 'all' && scope !== u.type ) ) {
				return;
			}
			var allowed = u.type === 'plugin' ? S.can.updatePlugins : S.can.updateThemes;
			var note = '';
			if ( ! u.compatible ) {
				note = i18n.incompatible;
			} else if ( ! u.package ) {
				note = i18n.noPackage;
			} else if ( u.type === 'theme' && u.active ) {
				note = i18n.active_theme;
			}
			$body.append( dialogRow( 'u' + index, u.name, u.type === 'plugin' ? i18n.plugin : i18n.theme, u.from, u.to, allowed && u.compatible && u.package, note ) );
		} );

		if ( scope === 'all' && S.core ) {
			$body.append( dialogRow( 'core', 'WordPress', i18n.core, S.core.from, S.core.to, S.core.compatible, S.core.compatible ? i18n.coreNote : i18n.incompatible ) );
		}
		if ( scope === 'all' && S.translations ) {
			$body.append( dialogRow( 'translations', i18n.translationsLabel + ' (' + S.translations + ')', i18n.translationsLabel, '', '—', true, i18n.translationsNote ) );
		}

		if ( ! $body.children().length ) {
			$body.append( $( '<tr><td colspan="5"></td></tr>' ).find( 'td' ).text( i18n.allUpToDate ).end() );
		}

		setRunState( 'ready' );
		refreshRunLabel();
		if ( typeof dialog.showModal === 'function' ) {
			dialog.showModal();
		} else {
			dialog.setAttribute( 'open', '' );
		}
	}

	function selectedKeys() {
		return $dialog.find( '.advdw-dialog-check:checked:not(:disabled)' ).map( function () {
			return this.value;
		} ).get();
	}

	function refreshRunLabel() {
		var count = selectedKeys().length;
		$dialog.find( '.advdw-dialog-run' ).text( sprintf( i18n.updateSelected, count ) ).prop( 'disabled', count === 0 );
	}

	function setRunState( state ) {
		var $run = $dialog.find( '.advdw-dialog-run' );
		var lock = state !== 'ready';
		running = state === 'running';
		$dialog.find( '[data-close]' ).prop( 'disabled', running );
		$dialog.find( '.advdw-check-all' ).prop( 'disabled', lock );
		$dialog.find( '.advdw-dialog-check' ).each( function () {
			this.disabled = lock || this.hasAttribute( 'data-locked' );
		} );
		if ( state === 'done' ) {
			// A core update replaces admin files, so offer a reload; otherwise the page is already current.
			$run.removeClass( 'updating-message' ).prop( 'disabled', false )
				.text( S.coreUpdated ? i18n.reload : i18n.done )
				.data( 'reload', !! S.coreUpdated )
				.data( 'finished', true );
		} else {
			$run.toggleClass( 'updating-message', running ).data( 'reload', false );
		}
	}

	function setRowStatus( key, status, message ) {
		var $cell = $dialog.find( 'tr[data-key="' + key + '"] .advdw-col-status' ).empty();
		if ( status === 'running' ) {
			$cell.append( '<span class="spinner is-active"></span>' );
		} else if ( status === 'ok' ) {
			$cell.append( '<span class="dashicons dashicons-yes-alt advdw-status-good" aria-hidden="true"></span>' );
			$cell.append( $( '<span class="screen-reader-text">' ).text( i18n.updated ) );
		} else if ( status === 'error' ) {
			$cell.append( $( '<span class="dashicons dashicons-dismiss advdw-status-critical">' ).attr( 'title', message ) );
			$dialog.find( 'tr[data-key="' + key + '"] td' ).eq( 0 ).append( $( '<br>' ), $( '<span class="advdw-text-error">' ).text( message ) );
		}
	}

	function runDialog() {
		var keys = selectedKeys();
		if ( ! keys.length ) {
			$dialog.find( '.advdw-dialog-summary' ).text( i18n.nothingSelected );
			return;
		}

		setRunState( 'running' );
		$dialog.find( '.advdw-dialog-run' ).text( i18n.updating );

		// Plugins and themes first, then translations, then WordPress core last.
		var queue = keys.filter( function ( k ) {
			return k.charAt( 0 ) === 'u';
		} );
		[ 'translations', 'core' ].forEach( function ( k ) {
			if ( keys.indexOf( k ) !== -1 ) {
				queue.push( k );
			}
		} );
		var ok = 0;
		var failed = 0;

		function next() {
			if ( ! queue.length ) {
				finish();
				return;
			}
			var key = queue.shift();
			setRowStatus( key, 'running' );

			runUpdate( key )
				.done( function () {
					ok++;
					setRowStatus( key, 'ok' );
				} )
				.fail( function ( message ) {
					failed++;
					setRowStatus( key, 'error', message );
				} )
				.always( next );
		}

		function finish() {
			var summary = sprintf( i18n.doneSummary, ok, failed );
			if ( S.coreUpdated ) {
				summary += ' ' + i18n.coreReloadNote;
			}
			$dialog.find( '.advdw-dialog-summary' ).text( summary );
			speak( summary );
			setRunState( 'done' );
		}

		next();
	}

	$doc.on( 'click', '.advdw-update-all', function () {
		openDialog( this.getAttribute( 'data-scope' ) || 'all' );
	} );

	$dialog.on( 'change', '.advdw-check-all', function () {
		$dialog.find( '.advdw-dialog-check:not(:disabled)' ).prop( 'checked', this.checked );
		refreshRunLabel();
	} );
	$dialog.on( 'change', '.advdw-dialog-check', refreshRunLabel );

	$dialog.on( 'click', '.advdw-dialog-run', function () {
		if ( $( this ).data( 'reload' ) ) {
			window.location.reload();
			return;
		}
		if ( $( this ).data( 'finished' ) ) {
			dialog.close();
			return;
		}
		if ( ! running ) {
			runDialog();
		}
	} );

	$dialog.on( 'click', '[data-close]', function () {
		if ( ! running ) {
			dialog.close();
		}
	} );

	// Block Esc while updates are in progress.
	$dialog.on( 'cancel', function ( e ) {
		if ( running ) {
			e.preventDefault();
		}
	} );

	// Click on the backdrop closes the dialog.
	$dialog.on( 'click', function ( e ) {
		if ( e.target === dialog && ! running ) {
			dialog.close();
		}
	} );

	/* ------------------------------------------------------------------
	 * Changelog popover
	 * ------------------------------------------------------------------ */

	var $pop = $( '#advdw-popover' );
	var popCache = {};
	var $popOwner = null;
	var pinned = false;
	var hideTimer = null;

	function positionPopover( $btn ) {
		var rect = $btn[ 0 ].getBoundingClientRect();
		var width = Math.min( 380, window.innerWidth - 32 );
		var left = Math.min( Math.max( 16, rect.left + rect.width / 2 - width / 2 ), window.innerWidth - width - 16 );
		var below = window.innerHeight - rect.bottom;

		$pop.css( { width: width, left: left + window.scrollX } );
		if ( below < 260 && rect.top > below ) {
			$pop.addClass( 'is-above' ).css( { top: 'auto', bottom: document.documentElement.clientHeight - rect.top - window.scrollY + 8 } );
		} else {
			$pop.removeClass( 'is-above' ).css( { bottom: 'auto', top: rect.bottom + window.scrollY + 8 } );
		}
	}

	function showPopover( $btn ) {
		clearTimeout( hideTimer );
		if ( $popOwner && $popOwner[ 0 ] === $btn[ 0 ] && ! $pop.prop( 'hidden' ) ) {
			return;
		}
		if ( $popOwner ) {
			$popOwner.attr( 'aria-expanded', 'false' );
		}
		$popOwner = $btn.attr( 'aria-expanded', 'true' );

		var key = [ 'kind', 'slug', 'from', 'to' ].map( function ( k ) {
			return $btn.attr( 'data-' + k );
		} ).join( '|' );

		$pop.prop( 'hidden', false );
		positionPopover( $btn );

		if ( popCache[ key ] ) {
			$pop.html( popCache[ key ] );
			return;
		}

		$pop.html( '<p><span class="spinner is-active"></span> ' + $( '<span>' ).text( i18n.loading ).html() + '</p>' );
		post( 'advdw_changelog', {
			kind: $btn.attr( 'data-kind' ),
			slug: $btn.attr( 'data-slug' ),
			name: $btn.attr( 'data-name' ),
			from: $btn.attr( 'data-from' ),
			to: $btn.attr( 'data-to' ),
		} ).done( function ( data ) {
			popCache[ key ] = data.html;
			if ( $popOwner && $popOwner[ 0 ] === $btn[ 0 ] ) {
				$pop.html( data.html );
				$pop.find( '.advdw-changelog a' ).attr( { target: '_blank', rel: 'noopener' } );
				positionPopover( $btn );
			}
		} ).fail( function ( message ) {
			$pop.empty().append( $( '<p class="advdw-text-error">' ).text( message ) );
		} );
	}

	function hidePopover( delay ) {
		clearTimeout( hideTimer );
		hideTimer = setTimeout( function () {
			if ( pinned ) {
				return;
			}
			$pop.prop( 'hidden', true );
			if ( $popOwner ) {
				$popOwner.attr( 'aria-expanded', 'false' );
			}
			$popOwner = null;
		}, delay || 0 );
	}

	$doc.on( 'mouseenter focus', '.advdw-info', function () {
		if ( ! pinned ) {
			showPopover( $( this ) );
		}
	} );
	$doc.on( 'mouseleave blur', '.advdw-info', function () {
		hidePopover( 250 );
	} );
	$doc.on( 'click', '.advdw-info', function ( e ) {
		e.preventDefault();
		var same = $popOwner && $popOwner[ 0 ] === this;
		if ( pinned && same ) {
			pinned = false;
			hidePopover();
			return;
		}
		pinned = false;
		showPopover( $( this ) );
		pinned = true;
	} );
	$pop.on( 'mouseenter', function () {
		clearTimeout( hideTimer );
	} ).on( 'mouseleave', function () {
		hidePopover( 250 );
	} );
	// Thickbox links inside the popover.
	$pop.on( 'click', 'a.thickbox', function ( e ) {
		if ( typeof tb_show === 'function' ) {
			e.preventDefault();
			pinned = false;
			hidePopover();
			tb_show( '', this.href );
		}
	} );
	$doc.on( 'click', function ( e ) {
		if ( pinned && ! $( e.target ).closest( '#advdw-popover, .advdw-info' ).length ) {
			pinned = false;
			hidePopover();
		}
	} );
	$doc.on( 'keydown', function ( e ) {
		if ( e.key === 'Escape' && ! $pop.prop( 'hidden' ) ) {
			pinned = false;
			hidePopover();
			if ( $popOwner ) {
				$popOwner.trigger( 'focus' );
			}
		}
	} );
	$( window ).on( 'resize', function () {
		if ( $popOwner && ! $pop.prop( 'hidden' ) ) {
			positionPopover( $popOwner );
		}
	} );

	/* ------------------------------------------------------------------
	 * Accordions, filters, toolbar
	 * ------------------------------------------------------------------ */

	function storage( key, value ) {
		try {
			if ( value === undefined ) {
				return window.localStorage.getItem( 'advdw:' + key );
			}
			window.localStorage.setItem( 'advdw:' + key, value );
		} catch ( e ) {}
		return null;
	}

	$( 'details[data-advdw-key]' ).each( function () {
		var saved = storage( 'open:' + this.getAttribute( 'data-advdw-key' ) );
		if ( saved !== null ) {
			this.open = saved === '1';
		}
		$( this ).on( 'toggle', function () {
			storage( 'open:' + this.getAttribute( 'data-advdw-key' ), this.open ? '1' : '0' );
		} );
	} );

	$doc.on( 'input', '.advdw-filter', function () {
		var term = this.value.trim().toLowerCase();
		$( this ).closest( '.advdw-accordion-body' ).find( '.advdw-item' ).each( function () {
			var hay = this.getAttribute( 'data-search' ) || '';
			this.hidden = term !== '' && hay.indexOf( term ) === -1;
		} );
	} );

	$doc.on( 'click', '.advdw-check-updates', function () {
		var $btn = $( this );
		$btn.prop( 'disabled', true ).addClass( 'updating-message' );
		speak( i18n.checking );
		post( 'advdw_force_check' )
			.done( function () {
				window.location.reload();
			} )
			.fail( function ( message ) {
				$btn.prop( 'disabled', false ).removeClass( 'updating-message' );
				window.alert( message ); // eslint-disable-line no-alert
			} );
	} );

	$doc.on( 'click', '.advdw-clear-log', function () {
		var $btn = $( this );
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( i18n.confirmClearLog ) ) {
			return;
		}
		setBusy( $btn, true );
		post( 'advdw_clear_log' )
			.done( function () {
				window.location.reload();
			} )
			.fail( function ( message ) {
				setBusy( $btn, false );
				window.alert( message ); // eslint-disable-line no-alert
			} );
	} );

	/* ------------------------------------------------------------------
	 * Lazy-loaded blocks
	 * ------------------------------------------------------------------ */

	function loadGeo( refresh ) {
		var $geo = $( '#advdw-geo' );
		if ( ! $geo.length ) {
			return;
		}
		if ( refresh ) {
			$geo.html( '<p><span class="spinner is-active"></span> ' + $( '<span>' ).text( i18n.loading ).html() + '</p>' );
		}
		post( 'advdw_geo', { refresh: refresh ? 1 : 0 } )
			.done( function ( data ) {
				$geo.html( data.html );
				$( '#advdw-geo-summary' ).text( data.summary || '' );
			} )
			.fail( function ( message ) {
				$geo.empty().append( $( '<p class="advdw-text-error advdw-pad">' ).text( message ) );
				$( '#advdw-geo-summary' ).text( '' );
			} );
	}

	/**
	 * Loads a lazily-rendered panel whose AJAX response is { html, summary }.
	 */
	function loadPanel( action, bodySel, summarySel, refresh ) {
		var $body = $( bodySel );
		if ( ! $body.length ) {
			return;
		}
		if ( refresh ) {
			$body.html( '<p class="advdw-pad"><span class="spinner is-active"></span> ' + $( '<span>' ).text( i18n.loading ).html() + '</p>' );
			$( summarySel ).text( i18n.checking );
		}
		post( action, { refresh: refresh ? 1 : 0 } )
			.done( function ( data ) {
				$body.html( data.html );
				// Summary is server-rendered HTML (status icons); already escaped.
				$( summarySel ).html( data.summary || '' );
			} )
			.fail( function ( message ) {
				$body.empty().append( $( '<p class="advdw-text-error advdw-pad">' ).text( message ) );
				$( summarySel ).text( '' );
			} );
	}

	$doc.on( 'click', '.advdw-domain-refresh', function () {
		loadPanel( 'advdw_domain', '#advdw-domain', '#advdw-domain-summary', true );
	} );

	$doc.on( 'click', '.advdw-mailauth-refresh', function () {
		loadPanel( 'advdw_email_auth', '#advdw-mailauth', '#advdw-mailauth-summary', true );
	} );

	/* ------------------------------------------------------------------
	 * Test email
	 * ------------------------------------------------------------------ */

	$doc.on( 'submit', '.advdw-mail-test', function ( e ) {
		e.preventDefault();
		var $form = $( this );
		var $btn = $form.find( 'button[type=submit]' );
		var $result = $form.find( '.advdw-mail-result' );

		setBusy( $btn, true, i18n.sending );
		$result.empty();

		post( 'advdw_test_email', { to: $form.find( 'input[type=email]' ).val() } )
			.done( function ( data ) {
				$result.html( data.html );
				speak( data.sent ? i18n.testSent : i18n.testFailed );
			} )
			.fail( function ( message ) {
				$result.empty().append( $( '<div class="notice notice-error inline">' ).append( $( '<p>' ).text( message ) ) );
			} )
			.always( function () {
				setBusy( $btn, false );
			} );
	} );

	$doc.on( 'click', '.advdw-geo-refresh', function () {
		loadGeo( true );
	} );

	if ( $( '#advdw-log-exposure' ).length ) {
		post( 'advdw_log_exposure' ).done( function ( data ) {
			$( '#advdw-log-exposure' ).html( data.html );
		} );
	}

	if ( $( '#advdw-media-size' ).length ) {
		post( 'advdw_media_size' )
			.done( function ( data ) {
				$( '#advdw-media-size' ).text( data.size );
				$( '#advdw-media-files' ).text( data.files );
				$( '#advdw-media-size-tile' ).attr( 'title', data.title );
			} )
			.fail( function () {
				$( '#advdw-media-size-tile' ).remove();
			} );
	}

	/* ------------------------------------------------------------------
	 * Overview cards → jump to their widget
	 * ------------------------------------------------------------------ */

	$doc.on( 'click', '.advdw-jump', function ( e ) {
		var $box = $( '#' + this.getAttribute( 'data-widget' ) );
		if ( ! $box.length || ! $box.is( ':visible' ) ) {
			return; // Widget hidden via Screen Options: follow the link instead.
		}
		e.preventDefault();
		$box.removeClass( 'closed' ).find( '.handlediv' ).attr( 'aria-expanded', 'true' );
		$box[ 0 ].scrollIntoView( { behavior: 'smooth', block: 'start' } );
		$box.addClass( 'advdw-highlight' );
		setTimeout( function () {
			$box.removeClass( 'advdw-highlight' );
		}, 1600 );
		var heading = $box.find( '.hndle, h2' ).first().attr( 'tabindex', '-1' )[ 0 ];
		if ( heading ) {
			heading.focus( { preventScroll: true } );
		}
	} );

	/* ------------------------------------------------------------------
	 * Tabs (Content widget)
	 * ------------------------------------------------------------------ */

	function selectTab( $tab, focus ) {
		var $list = $tab.closest( '[role="tablist"]' );
		$list.find( '[role="tab"]' ).each( function () {
			var selected = this === $tab[ 0 ];
			this.setAttribute( 'aria-selected', selected ? 'true' : 'false' );
			this.tabIndex = selected ? 0 : -1;
			document.getElementById( this.getAttribute( 'aria-controls' ) ).hidden = ! selected;
		} );
		if ( focus ) {
			$tab.trigger( 'focus' );
		}
		storage( 'tab:' + $list.closest( '.postbox' ).attr( 'id' ), $tab.attr( 'data-tab' ) );
	}

	$doc.on( 'click', '.advdw-tabs [role="tab"]', function () {
		selectTab( $( this ), false );
	} );

	// Arrow keys / Home / End move between tabs, as per the WAI-ARIA tabs pattern.
	$doc.on( 'keydown', '.advdw-tabs [role="tab"]', function ( e ) {
		var $tabs = $( this ).closest( '[role="tablist"]' ).find( '[role="tab"]' );
		var index = $tabs.index( this );
		var next = { ArrowRight: index + 1, ArrowLeft: index - 1, Home: 0, End: $tabs.length - 1 }[ e.key ];
		if ( next === undefined ) {
			return;
		}
		e.preventDefault();
		selectTab( $tabs.eq( ( next + $tabs.length ) % $tabs.length ), true );
	} );

	// Restore the last-used tab.
	$( '.advdw-tabs' ).each( function () {
		var saved = storage( 'tab:' + $( this ).closest( '.postbox' ).attr( 'id' ) );
		var $saved = saved ? $( this ).find( '[data-tab="' + saved + '"]' ) : $();
		if ( $saved.length ) {
			selectTab( $saved, false );
		}
	} );

	loadGeo( false );
	loadPanel( 'advdw_domain', '#advdw-domain', '#advdw-domain-summary', false );
	/* ------------------------------------------------------------------
	 * System Overview: always a full-width panel above the four columns.
	 * ------------------------------------------------------------------ */

	var $overview = $( '#advdw_overview' );
	if ( $overview.length ) {
		$( '<div id="advdw-overview-wide" class="advdw-overview-wide">' )
			.prependTo( '#dashboard-widgets' )
			.append( $overview );
	}

	/*
	 * Overview panels: when they don't fit on one row, spread them evenly
	 * (8 cards become 4 + 4 rather than 6 + 2). Without JS, CSS auto-fit applies.
	 */
	function balanceGrid( grid, min ) {
		var items = grid.children.length;
		var width = grid.clientWidth;
		if ( ! items || ! width ) {
			return;
		}
		var gap = parseFloat( getComputedStyle( grid ).columnGap ) || 0;
		var fit = Math.max( 1, Math.floor( ( width + gap ) / ( min + gap ) ) );
		var rows = Math.ceil( items / Math.min( fit, items ) );
		var cols = Math.ceil( items / rows );
		grid.style.gridTemplateColumns = 'repeat(' + cols + ', minmax(0, 1fr))';
		// A lone panel on the last row takes the full width.
		var last = grid.lastElementChild;
		last.style.gridColumn = ( cols > 1 && items % cols === 1 ) ? '1 / -1' : '';
	}

	var balanced = [];
	$( '.advdw-overview .advdw-cards' ).each( function () {
		balanced.push( [ this, 150 ] );
	} );
	$( '.advdw-overview .advdw-facts' ).each( function () {
		balanced.push( [ this, 280 ] );
	} );
	function balanceAll() {
		balanced.forEach( function ( b ) {
			balanceGrid( b[ 0 ], b[ 1 ] );
		} );
	}
	if ( balanced.length ) {
		balanceAll();
		if ( window.ResizeObserver ) {
			var ro = new ResizeObserver( function () {
				window.requestAnimationFrame( balanceAll );
			} );
			balanced.forEach( function ( b ) {
				ro.observe( b[ 0 ] );
			} );
		} else {
			$( window ).on( 'resize', balanceAll );
		}
	}

	/* ------------------------------------------------------------------
	 * Notices widget
	 *
	 * Moves admin notices and banners (from WordPress and other plugins)
	 * into the widget. Anything between the page heading and the widgets
	 * counts, plus notices printed above the page. Moving keeps each
	 * notice's own buttons and dismiss handling working.
	 * ------------------------------------------------------------------ */

	// Fingerprint of a notice's text. Must match ADVDW_Notices::fingerprint_js().
	var fingerprint = function ( el ) {
		var c = el.cloneNode( true );
		c.querySelectorAll( '.notice-dismiss,.screen-reader-text,script,style,noscript' ).forEach( function ( n ) {
			n.remove();
		} );
		var t = ( c.textContent || '' ).replace( /\s+/g, ' ' ).trim().toLowerCase().slice( 0, 1000 );
		if ( ! t ) {
			return '';
		}
		var h = 5381;
		for ( var i = 0; i < t.length; i++ ) {
			h = ( ( h << 5 ) + h + t.charCodeAt( i ) ) | 0;
		}
		return ( h >>> 0 ).toString( 36 );
	};
	var $notices = $( '#advdw-notices' );
	var hiddenNotices = $.isArray( S.hiddenNotices ) ? S.hiddenNotices.slice() : [];

	function noticeCandidates() {
		var found = [];
		var $wrap = $( '#wpbody-content > .wrap' ).first();
		var skipIds = [ 'screen-meta', 'screen-meta-links', 'advdw-welcome', 'welcome-panel', 'dashboard-widgets-wrap' ];
		var usable = function ( el ) {
			if ( /^(SCRIPT|STYLE|LINK|NOSCRIPT|TEMPLATE|INPUT|BR|HR)$/.test( el.tagName ) || skipIds.indexOf( el.id ) !== -1 ) {
				return false;
			}
			if ( $( el ).is( '.clear, .hidden, .wp-header-end, .advdw-notice-item' ) || el.style.display === 'none' ) {
				return false;
			}
			return fingerprint( el ) !== '';
		};

		// Printed above the page (all_admin_notices) and left there.
		$( '#wpbody-content' ).children().each( function () {
			if ( this === $wrap[ 0 ] ) {
				return false;
			}
			if ( usable( this ) ) {
				found.push( this );
			}
		} );

		// Inside the page: after the heading, before the widgets. The dashboard
		// has no .wp-header-end, so the first heading marks the spot instead.
		var hasHeaderEnd = $wrap.children( '.wp-header-end' ).length > 0;
		var afterHeading = false;
		$wrap.children().each( function () {
			var $el = $( this );
			if ( $el.is( '.wp-header-end' ) || ( ! hasHeaderEnd && ! afterHeading && $el.is( 'h1, h2' ) ) ) {
				afterHeading = true;
				return;
			}
			if ( this.id === 'dashboard-widgets-wrap' ) {
				return false;
			}
			if ( ( afterHeading || $el.is( '.notice, .updated, .error, .update-nag' ) ) && usable( this ) ) {
				found.push( this );
			}
		} );
		return found;
	}

	function noticeItem( el, hash, hidden ) {
		// "inline" stops WordPress moving the notice back under the page heading.
		var $item = $( '<li class="advdw-notice-item">' ).attr( 'data-hash', hash ).append( $( el ).addClass( 'inline' ) );
		$( '<button type="button" class="button-link advdw-notice-toggle">' )
			.text( hidden ? i18n.noticeRestore : i18n.noticeHide )
			.appendTo( $( '<div class="advdw-notice-actions">' ).appendTo( $item ) );
		return $item;
	}

	function refreshNotices() {
		var shown = $notices.find( '[data-notices-list] > .advdw-notice-item' ).length;
		var hidden = $notices.find( '[data-notices-hidden-list] > .advdw-notice-item' ).length;
		$notices.find( '[data-notices-empty]' ).prop( 'hidden', shown > 0 );
		$notices.find( '[data-notices-toolbar]' ).prop( 'hidden', shown < 2 );
		$notices.find( '[data-notices-hidden]' ).prop( 'hidden', hidden === 0 );
		$notices.find( '[data-notices-hidden-count]' ).text( hidden );

		var $title = $( '#advdw_notices .hndle' );
		var $count = $title.find( '.advdw-count' );
		if ( ! $count.length ) {
			$count = $( '<span class="advdw-count advdw-count-alert">' ).appendTo( $title );
		}
		$count.text( shown ).prop( 'hidden', shown === 0 );
	}

	function collectNotices() {
		var added = false;
		noticeCandidates().forEach( function ( el ) {
			var hash = fingerprint( el );
			var hidden = hiddenNotices.indexOf( hash ) !== -1;
			var $existing = $notices.find( '.advdw-notice-item[data-hash="' + hash + '"]' );
			if ( $existing.length ) {
				if ( $existing.children().not( '.advdw-notice-actions' ).length ) {
					// The same notice printed twice only needs listing once.
					$( el ).remove();
				} else {
					// Something moved it out of its row: put it back.
					$existing.prepend( $( el ).addClass( 'inline' ) );
				}
				return;
			}
			noticeItem( el, hash, hidden ).appendTo( $notices.find( hidden ? '[data-notices-hidden-list]' : '[data-notices-list]' ) );
			added = true;
		} );
		if ( added ) {
			refreshNotices();
		}
	}

	function saveNotices( hide, show ) {
		hide.forEach( function ( h ) {
			if ( hiddenNotices.indexOf( h ) === -1 ) {
				hiddenNotices.push( h );
			}
		} );
		hiddenNotices = hiddenNotices.filter( function ( h ) {
			return show.indexOf( h ) === -1 && show.indexOf( '*' ) === -1;
		} );
		post( 'advdw_notices', { hide: hide, show: show } );
	}

	function hideNotice( $item, useNativeDismiss ) {
		var $dismiss = $item.find( '.notice-dismiss' ).first();
		// Let the notice's own dismiss run too, so plugins that remember it do.
		if ( useNativeDismiss && $dismiss.length ) {
			$dismiss.trigger( 'click' );
		}
		$item.find( '.advdw-notice-toggle' ).text( i18n.noticeRestore );
		$item.appendTo( $notices.find( '[data-notices-hidden-list]' ) );
		// Core's dismiss removes the notice itself; keep the row only if something is left.
		setTimeout( function () {
			if ( ! $item.children().not( '.advdw-notice-actions' ).length ) {
				$item.remove();
				refreshNotices();
			}
		}, 600 );
	}

	if ( $notices.length && $( '#advdw_notices' ).is( ':visible' ) ) {
		// After every other ready handler (core moves notices on ready too).
		setTimeout( function () {
			collectNotices();
			refreshNotices();
		}, 0 );
		// Catch notices that other scripts add a little later.
		var noticeTimer = null;
		var observer = new MutationObserver( function () {
			clearTimeout( noticeTimer );
			noticeTimer = setTimeout( collectNotices, 50 );
		} );
		var wpbody = document.getElementById( 'wpbody-content' );
		var wrap = $( '#wpbody-content > .wrap' )[ 0 ];
		if ( wpbody ) {
			observer.observe( wpbody, { childList: true } );
		}
		if ( wrap ) {
			observer.observe( wrap, { childList: true } );
		}
		setTimeout( function () {
			observer.disconnect();
		}, 15000 );
	}

	$doc.on( 'click', '.advdw-notice-toggle', function () {
		var $item = $( this ).closest( '.advdw-notice-item' );
		var hash = $item.attr( 'data-hash' );
		if ( $item.parent().is( '[data-notices-hidden-list]' ) ) {
			$( this ).text( i18n.noticeHide );
			$item.appendTo( $notices.find( '[data-notices-list]' ) );
			saveNotices( [], [ hash ] );
		} else {
			hideNotice( $item, false );
			saveNotices( [ hash ], [] );
		}
		refreshNotices();
	} );

	// A notice's own dismiss (×) button also hides it here for good.
	$doc.on( 'click', '#advdw-notices [data-notices-list] .notice-dismiss', function () {
		var $item = $( this ).closest( '.advdw-notice-item' );
		saveNotices( [ $item.attr( 'data-hash' ) ], [] );
		hideNotice( $item, false );
		refreshNotices();
	} );

	$doc.on( 'click', '.advdw-notices-dismiss-all', function () {
		var hashes = [];
		$notices.find( '[data-notices-list] > .advdw-notice-item' ).each( function () {
			hashes.push( this.getAttribute( 'data-hash' ) );
			hideNotice( $( this ), true );
		} );
		saveNotices( hashes, [] );
		refreshNotices();
		speak( i18n.noticesDismissed );
	} );

	$doc.on( 'click', '.advdw-notices-restore-all', function () {
		$notices.find( '[data-notices-hidden-list] > .advdw-notice-item' ).each( function () {
			$( this ).find( '.advdw-notice-toggle' ).text( i18n.noticeHide );
			$( this ).appendTo( $notices.find( '[data-notices-list]' ) );
		} );
		saveNotices( [], [ '*' ] );
		refreshNotices();
	} );

	/* ------------------------------------------------------------------
	 * De-bloat widget
	 * ------------------------------------------------------------------ */

	$doc.on( 'click', '.advdw-cleanup', function () {
		var $btn = $( this );
		var op = $btn.attr( 'data-op' );
		var question = i18n[ $btn.attr( 'data-confirm' ) ];
		var data = { op: op };
		var $message = $( '.advdw-debloat-message' );

		if ( op === 'deactivate' ) {
			data.plugins = $( '[data-unused-plugin]:checked' ).map( function () {
				return this.value;
			} ).get();
			if ( ! data.plugins.length ) {
				$message.html( $( '<div class="notice notice-warning inline"><p></p></div>' ).find( 'p' ).text( i18n.nothingSelected ).end() );
				return;
			}
		}
		if ( question && ! window.confirm( question ) ) {
			return;
		}

		setBusy( $btn, true, i18n.loading );
		$message.empty();
		post( 'advdw_cleanup', data )
			.done( function ( res ) {
				$( '#advdw-debloat-body' ).html( res.html );
				var $note = $( '<div class="notice notice-success inline"><p></p></div>' );
				$note.find( 'p' ).text( res.message + ' ' );
				// Other widgets (and the admin menu) change too: offer a reload.
				$( '<a href="">' ).text( i18n.reload ).appendTo( $note.find( 'p' ) );
				$message.html( $note );
				speak( res.message );
			} )
			.fail( function ( msg ) {
				setBusy( $btn, false );
				$message.html( $( '<div class="notice notice-error inline"><p></p></div>' ).find( 'p' ).text( msg ).end() );
			} );
	} );

	/* ------------------------------------------------------------------
	 * Site Health tests
	 *
	 * Runs the same tests as Tools → Site Health, the same way: direct tests
	 * on the server, then each async test from the browser (REST or
	 * admin-ajax), one at a time. The full set is then cached server-side.
	 * ------------------------------------------------------------------ */

	var healthRunning = false;
	var healthTimer;

	// Re-run the tests shortly after something changes (several updates in a row run them once).
	function queueHealthCheck() {
		window.clearTimeout( healthTimer );
		healthTimer = window.setTimeout( function () {
			if ( healthRunning ) {
				queueHealthCheck();
				return;
			}
			runSiteHealth();
		}, 1500 );
	}

	function runSiteHealth() {
		var $body = $( '#advdw-health-body' );
		if ( ! $body.length || healthRunning ) {
			return;
		}
		healthRunning = true;
		$body.find( '.advdw-health-status' ).first().html( '<span class="spinner is-active"></span> ' + $( '<span>' ).text( i18n.healthRunning ).html() );

		var filter = function ( result ) {
			// Plugins can adjust results in JS too, as on the Site Health screen.
			return window.wp && wp.hooks && wp.hooks.applyFilters ? wp.hooks.applyFilters( 'site_status_test_result', result ) : result;
		};
		var unavailable = function ( test ) {
			return { test: test.test, status: 'recommended', label: i18n.testUnavailable, badge: { label: i18n.unavailable } };
		};
		var done = function () {
			healthRunning = false;
		};

		post( 'advdw_site_health_start' ).done( function ( run ) {
			var results = ( run.direct || [] ).filter( Boolean );
			var queue = ( run.async || [] ).slice();

			var save = function () {
				post( 'advdw_site_health_save', { results: JSON.stringify( results ) } )
					.done( function ( data ) {
						$body.html( data.html );
					} )
					.fail( function ( message ) {
						$body.find( '.advdw-health-status' ).first().empty().append( $( '<span class="advdw-text-error">' ).text( message ) );
					} )
					.always( done );
			};

			var next = function () {
				var test = queue.shift();
				var request;
				if ( ! test ) {
					save();
					return;
				}
				if ( test.has_rest ) {
					request = $.ajax( {
						url: test.test + ( test.test.indexOf( '?' ) === -1 ? '?' : '&' ) + '_locale=user',
						method: 'GET',
						dataType: 'json',
						headers: $.extend( { 'X-WP-Nonce': run.restNonce }, test.headers || {} ),
					} );
				} else {
					request = $.post( S.ajaxUrl, {
						action: 'health-check-' + test.test.replace( '_', '-' ),
						_wpnonce: run.ajaxNonce,
					} ).then( function ( response ) {
						return response && response.data;
					} );
				}
				request
					.done( function ( result ) {
						result = filter( result );
						// Site Health ignores results that aren't in the expected shape.
						if ( result && typeof result === 'object' && typeof result.label === 'string' && typeof result.status === 'string' ) {
							results.push( result );
						}
					} )
					.fail( function () {
						results.push( filter( unavailable( test ) ) );
					} )
					.always( next );
			};

			next();
		} ).fail( function ( message ) {
			$body.find( '.advdw-health-status' ).first().empty().append( $( '<span class="advdw-text-error">' ).text( message ) );
			done();
		} );
	}

	$doc.on( 'click', '.advdw-health-refresh', runSiteHealth );

	if ( $( '#advdw-health-body' ).attr( 'data-run' ) === '1' ) {
		runSiteHealth();
	}

	loadPanel( 'advdw_email_auth', '#advdw-mailauth', '#advdw-mailauth-summary', false );
	recount();
}( jQuery ) );
