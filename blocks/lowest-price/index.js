( function ( wp ) {
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var PanelBody = wp.components.PanelBody;
	var TextControl = wp.components.TextControl;
	var ToggleControl = wp.components.ToggleControl;

	wp.blocks.registerBlockType( 'pricetrail/lowest-price', {
		edit: function ( props ) {
			var a = props.attributes;
			return el(
				'div',
				useBlockProps(),
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Settings', 'pricetrail' ) },
						el( TextControl, {
							label: __( 'Product ID (empty = current product)', 'pricetrail' ),
							type: 'number',
							value: a.productId ? String( a.productId ) : '',
							onChange: function ( v ) {
								props.setAttributes( { productId: parseInt( v, 10 ) || 0 } );
							},
						} ),
						el( ToggleControl, {
							label: __( 'Show also when the product is not on sale', 'pricetrail' ),
							checked: !! a.alwaysShow,
							onChange: function ( v ) {
								props.setAttributes( { alwaysShow: !! v } );
							},
						} )
					)
				),
				el(
					'p',
					{ className: 'pricetrail-block-placeholder' },
					__( 'Omnibus lowest price – shown on the storefront for discounted products.', 'pricetrail' )
				)
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
