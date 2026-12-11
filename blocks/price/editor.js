/* global wp, tytjPriceEditor */
( function ( blocks, element, blockEditor, components, labels ) {
	'use strict';
	const el = element.createElement;
	const option = ( value, label ) => ( { value, label } );

	function edit( props ) {
		const values = props.attributes;
		const field = ( key ) => ( value ) => props.setAttributes( { [key]: value } );
		const select = ( key, label, options ) => el( components.SelectControl, {
			label, options, value: values[ key ], onChange: field( key ),
		} );
		return el( 'div', blockEditor.useBlockProps(),
			el( 'strong', null, labels.title ),
			el( components.TextControl, {
				label: labels.net, type: 'text', inputMode: 'numeric', pattern: '[0-9]+',
				value: values.net, onChange: field( 'net' ),
			} ),
			select( 'mode', labels.display, [ option( 'single', labels.single ), option( 'restaurant', labels.restaurant ) ] ),
			values.mode === 'single' && select( 'category', labels.category, [
				option( '', labels.choose ), option( 'standard', labels.standard ),
				option( 'reduced_food', labels.food ), option( 'newspaper', labels.newspaper ),
				option( 'exempt', labels.exempt ), option( 'nontaxable', labels.nontaxable ),
				option( 'outside', labels.outside ),
			] ),
			select( 'rounding', labels.rounding, [
				option( 'floor', labels.floor ), option( 'half_up', labels.nearest ), option( 'ceil', labels.ceil ),
			] ),
			( values.mode === 'restaurant' || values.category === 'reduced_food' ) &&
				el( components.CheckboxControl, { label: labels.special, checked: values.special, onChange: field( 'special' ) } ),
			labels.bill && el( 'p', null, labels.bill )
		);
	}

	blocks.registerBlockType( 'tytj/price', { title: labels.title, edit, save: () => null } );
} )( wp.blocks, wp.element, wp.blockEditor, wp.components, tytjPriceEditor );
