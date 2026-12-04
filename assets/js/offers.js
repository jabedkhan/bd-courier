/* BD Courier checkout offers: add or remove an offered product, then let WooCommerce redraw. */
( function ( $ ) {
	'use strict';

	var nonce = bdcOffers.nonce;
	var busy = false;

	$( document.body ).on( 'click', '.bdc-offer__btn', function () {
		if ( busy ) {
			return;
		}
		var $button = $( this );
		var label = $button.text();
		var key = $button.attr( 'data-key' );
		busy = true;
		$button.prop( 'disabled', true ).text( bdcOffers.wait );

		// Ask for a fresh token first: a cached checkout page can carry an old one.
		window.fetch( bdcOffers.api.replace( /\/$/, '' ), { credentials: 'same-origin', cache: 'no-store' } )
			.then( function ( response ) {
				nonce = response.headers.get( 'Nonce' ) || nonce;
				return window.fetch( bdcOffers.api + ( key ? 'remove-item' : 'add-item' ), {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json', Nonce: nonce },
					body: JSON.stringify( key ? { key: key } : { id: Number( $button.attr( 'data-id' ) ), quantity: 1 } )
				} );
			} )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error();
				}
				busy = false;
				$( document.body ).trigger( 'wc_fragment_refresh' ).trigger( 'update_checkout' );
			} )
			.catch( function () {
				busy = false;
				$button.prop( 'disabled', false ).text( label );
				$( '.bdc-offers__error' ).text( bdcOffers.error );
			} );
	} );
}( jQuery ) );
