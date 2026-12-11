<?php
/**
 * Notices widget: on the dashboard, admin notices and banners from WordPress
 * and other plugins are moved into one widget (in admin.js). Each user can
 * hide notices; hidden ones are remembered by a fingerprint of their text,
 * so they stay hidden on the dashboard and on every other admin screen
 * until their wording changes.
 *
 * @package AdvancedDashboardWidgets
 */

defined( 'ABSPATH' ) || exit;

class ADVDW_Notices {

	const META = 'advdw_hidden_notices';

	/** Most fingerprints kept per user (oldest dropped first). */
	const MAX = 300;

	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'hide_script' ) );
	}

	/** @return string[] */
	public static function hidden() {
		$hidden = get_user_meta( get_current_user_id(), self::META, true );
		return is_array( $hidden ) ? array_values( $hidden ) : array();
	}

	/**
	 * @param string[] $add    Fingerprints to hide.
	 * @param string[] $remove Fingerprints to show again ( '*' for all ).
	 * @return string[]
	 */
	public static function update( $add, $remove ) {
		$valid  = function ( $hash ) {
			return is_string( $hash ) && preg_match( '/^[a-z0-9]{1,16}$/', $hash );
		};
		$hidden = self::hidden();
		if ( in_array( '*', (array) $remove, true ) ) {
			$hidden = array();
		} else {
			$hidden = array_diff( $hidden, array_filter( (array) $remove, $valid ) );
		}
		$hidden = array_values( array_unique( array_merge( $hidden, array_filter( (array) $add, $valid ) ) ) );
		$hidden = array_slice( $hidden, -self::MAX );
		update_user_meta( get_current_user_id(), self::META, $hidden );
		return $hidden;
	}

	/**
	 * Fingerprint function shared with admin.js. Keep the two in step.
	 *
	 * @return string
	 */
	public static function fingerprint_js() {
		return 'function(el){var c=el.cloneNode(true);c.querySelectorAll(".notice-dismiss,.screen-reader-text,script,style,noscript").forEach(function(n){n.remove();});'
			. 'var t=(c.textContent||"").replace(/\s+/g," ").trim().toLowerCase().slice(0,1000);if(!t){return "";}'
			. 'var h=5381;for(var i=0;i<t.length;i++){h=((h<<5)+h+t.charCodeAt(i))|0;}return (h>>>0).toString(36);}';
	}

	/**
	 * On admin screens other than the dashboard, hide notices this user has
	 * hidden in the Notices widget.
	 */
	public static function hide_script() {
		$screen = get_current_screen();
		if ( ! $screen || 'dashboard' === $screen->id || ! current_user_can( advdw_capability() ) ) {
			return;
		}
		$hidden = self::hidden();
		if ( ! $hidden ) {
			return;
		}
		// A script handle with no file, so the code can go through wp_add_inline_script().
		wp_register_script( 'advdw-hide-notices', false, array(), ADVDW_VERSION, true );
		wp_enqueue_script( 'advdw-hide-notices' );
		wp_add_inline_script(
			'advdw-hide-notices',
			'( function () {'
			. 'var hidden = ' . wp_json_encode( $hidden ) . ';'
			. 'var fingerprint = ' . self::fingerprint_js() . ';'
			// Notices anywhere, plus custom banners at the top level of the page.
			// Only exact text matches are hidden, so page content is never affected.
			. 'var run = function () {'
			. 'document.querySelectorAll( "#wpbody-content .notice:not(.inline), #wpbody-content div.updated:not(.inline), #wpbody-content div.error:not(.inline), #wpbody-content .update-nag, #wpbody-content > div:not(.wrap), #wpbody-content > .wrap > div" ).forEach( function ( el ) {'
			. 'if ( hidden.indexOf( fingerprint( el ) ) !== -1 ) { el.style.display = "none"; }'
			. '} );'
			. '};'
			. 'if ( document.readyState === "loading" ) { document.addEventListener( "DOMContentLoaded", run ); } else { run(); }'
			. 'setTimeout( run, 500 ); setTimeout( run, 2000 );'
			. '}() );'
		);
	}
}
