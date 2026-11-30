/**
 * @output wp-admin/js/password-toggle.js
 */

/**
 * Adds functionality for password visibility buttons to toggle between text and password input types.
 *
 * @since 6.3.0
 */
( function () {
	var toggleElements, status, input, icon, label, __ = wp.i18n.__;

	toggleElements = document.querySelectorAll( '.pwd-toggle' );

	toggleElements.forEach( function ( toggle ) {
		toggle.classList.remove( 'hide-if-no-js' );
		toggle.addEventListener( 'click', togglePassword );
	} );

	/**
	 * Toggles the password input field visibility.
	 *
	 * @this {HTMLElement}
	 */
	function togglePassword() {
		status = this.getAttribute( 'data-toggle' );
		input = this.parentElement ? this.parentElement.children.namedItem( 'pwd' ) : null;
		icon = this.getElementsByClassName( 'dashicons' )[ 0 ];
		label = this.getElementsByClassName( 'text' )[ 0 ];

		if ( ! input || ! icon || ! label ) {
			return;
		}

		if ( 0 === parseInt( status || '', 10 ) ) {
			this.setAttribute( 'data-toggle', '1' );
			this.setAttribute( 'aria-label', __( 'Hide password' ) );
			input.setAttribute( 'type', 'text' );
			label.innerHTML = __( 'Hide' );
			icon.classList.remove( 'dashicons-visibility' );
			icon.classList.add( 'dashicons-hidden' );
		} else {
			this.setAttribute( 'data-toggle', '0' );
			this.setAttribute( 'aria-label', __( 'Show password' ) );
			input.setAttribute( 'type', 'password' );
			label.innerHTML = __( 'Show' );
			icon.classList.remove( 'dashicons-hidden' );
			icon.classList.add( 'dashicons-visibility' );
		}
	}
} )();
