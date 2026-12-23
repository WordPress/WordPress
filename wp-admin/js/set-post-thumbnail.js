/**
 * @output wp-admin/js/set-post-thumbnail.js
 */

/* global ajaxurl, post_id, alert */
/* exported WPSetAsThumbnail */

/**
 * Sets the selected attachment as the post's featured image via AJAX.
 *
 * @param {string|number} id    Attachment ID.
 * @param {string}        nonce Security nonce.
 */
window.WPSetAsThumbnail = function( id, nonce ) {
	if ( typeof ajaxurl !== 'string' || typeof post_id === 'undefined' ) {
		return;
	}

	var $link = jQuery( 'a#wp-post-thumbnail-' + id );

	$link.text( wp.i18n.__( 'Saving…' ) );
	jQuery.post(
		ajaxurl,
		{
			action: 'set-post-thumbnail',
			post_id: post_id,
			thumbnail_id: id,
			_ajax_nonce: nonce,
			cookie: encodeURIComponent( document.cookie )
		},
		/**
		 * Handles the AJAX response after setting the post thumbnail.
		 *
		 * @param {string} str Response HTML or `'0'` on failure.
		 */
		function( str ) {
			var win = window.dialogArguments || opener || parent || top;
			$link.text( wp.i18n.__( 'Use as featured image' ) );
			if ( '0' === str ) {
				alert( wp.i18n.__( 'Could not set that as the thumbnail image. Try a different attachment.' ) );
			} else {
				jQuery( 'a.wp-post-thumbnail' ).show();
				$link.text( wp.i18n.__( 'Done' ) );
				$link.fadeOut( 2000 );
				if ( win && typeof win.WPSetThumbnailID === 'function' ) {
					win.WPSetThumbnailID( id );
				}
				if ( win && typeof win.WPSetThumbnailHTML === 'function' ) {
					win.WPSetThumbnailHTML( str );
				}
			}
		}
	);
};
