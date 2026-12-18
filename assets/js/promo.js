( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.wpoau-campaign__copy-button' );
		if ( ! button || ! navigator.clipboard ) {
			return;
		}
		navigator.clipboard.writeText( button.dataset.coupon ).then( function () {
			button.textContent = button.dataset.copiedLabel;
			button.classList.add( 'is-copied' );
			window.setTimeout( function () {
				button.textContent = button.dataset.copyLabel;
				button.classList.remove( 'is-copied' );
			}, 1600 );
		} );
	} );
}() );
