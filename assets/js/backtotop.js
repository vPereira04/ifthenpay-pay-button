// Back-to-top button on our admin screens: shows once you've scrolled, smooth-scrolls up.
( function () {
	'use strict';

	var button = document.querySelector( '[data-iftp-totop]' );

	if ( ! button ) {
		return;
	}

	var shown = false;
	var reduce = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

	function update() {
		var show = window.scrollY > 300;

		if ( show === shown ) {
			return;
		}

		shown = show;
		button.classList.toggle( 'is-shown', show );
		button.tabIndex = show ? 0 : -1;
	}

	button.addEventListener( 'click', function () {
		window.scrollTo( { top: 0, behavior: reduce ? 'auto' : 'smooth' } );
	} );

	window.addEventListener( 'scroll', update, { passive: true } );
	update();
}() );
