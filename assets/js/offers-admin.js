/* Products → Offers: add and remove offer cards. */
jQuery( function ( $ ) {
	'use strict';

	var $list = $( '.bdc-ofc__list' );
	var next = Date.now();

	function tidyEmpty() {
		$( '.bdc-ofc__empty' ).toggle( ! $list.children( '.bdc-ofc' ).length );
	}

	// The product search adds "(#123)" after each name; leave it off the chosen tags.
	function tidyTags() {
		$list.find( '.select2-selection__choice' ).each( function () {
			var node = this.lastChild;
			if ( node && node.nodeType === 3 && /\s*\(#\d+\)\s*$/.test( node.nodeValue ) ) {
				node.nodeValue = node.nodeValue.replace( /\s*\(#\d+\)\s*$/, '' );
			}
		} );
	}

	$( '.bdc-ofc__add' ).on( 'click', function () {
		var html = $( '.bdc-ofc__template' ).html().replace( /__i__/g, next++ );
		var $card = $( $.trim( html ) );
		$list.append( $card );
		$( document.body ).trigger( 'wc-enhanced-select-init' );
		tidyEmpty();
		$card[ 0 ].scrollIntoView( { behavior: 'smooth', block: 'center' } );
	} );

	$list
		.on( 'click', '.bdc-ofc__remove', function () {
			$( this ).closest( '.bdc-ofc' ).remove();
			tidyEmpty();
		} )
		.on( 'input', '.bdc-ofc__title', function () {
			$( this ).closest( '.bdc-ofc' ).find( '.bdc-ofc__name' ).text( this.value || bdcOffersAdmin.untitled );
		} )
		.on( 'change', '.bdc-switch input', function () {
			$( this ).closest( '.bdc-ofc' ).toggleClass( 'is-off', ! this.checked );
		} );

	if ( $list.length ) {
		new window.MutationObserver( tidyTags ).observe( $list[ 0 ], { childList: true, subtree: true } );
	}
	tidyTags();
	tidyEmpty();
} );
