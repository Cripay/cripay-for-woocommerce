/**
 * Cripay for WooCommerce: the payment method in the Checkout block.
 *
 * Plain JavaScript over the globals WooCommerce and WordPress load (wc.wcBlocksRegistry, wc.wcSettings, wp.element,
 * wp.htmlEntities), so the plugin needs no build step. Title, description and icon come from the gateway settings.
 *
 * @package Cripay_For_WooCommerce
 */
( function () {
	'use strict';

	var registry = window.wc && window.wc.wcBlocksRegistry;
	var settings = window.wc && window.wc.wcSettings;
	if ( ! registry || ! settings || ! window.wp || ! window.wp.element ) {
		return;
	}

	var el = window.wp.element.createElement;
	var decode = window.wp.htmlEntities ? window.wp.htmlEntities.decodeEntities : function ( text ) { return text; };
	var data = settings.getSetting( 'cripay_data', {} );
	var title = decode( data.title || 'Crypto' );
	var description = decode( data.description || '' );

	function Label() {
		return el(
			'span',
			{ style: { display: 'inline-flex', alignItems: 'center', gap: '8px' } },
			data.icon ? el( 'img', { src: data.icon, alt: '', width: 20, height: 20, style: { width: '20px', height: '20px' } } ) : null,
			el( 'span', null, title )
		);
	}

	function Content() {
		return description ? el( 'p', null, description ) : null;
	}

	registry.registerPaymentMethod( {
		name: 'cripay',
		label: el( Label ),
		ariaLabel: title,
		content: el( Content ),
		edit: el( Content ),
		canMakePayment: function () {
			return true;
		},
		supports: { features: data.supports || [ 'products' ] },
	} );
}() );
