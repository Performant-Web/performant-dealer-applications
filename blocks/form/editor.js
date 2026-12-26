/**
 * The Dealer application block in the editor. The front end is rendered on the server by Form::shortcode(),
 * so the editor shows a placeholder and makes no request.
 */
( function ( wp ) {
	const { registerBlockType } = wp.blocks;
	const { useBlockProps } = wp.blockEditor;
	const { Placeholder } = wp.components;
	const { createElement: el } = wp.element;
	const { __ } = wp.i18n;

	const domain = 'performant-dealer-applications';

	function Edit() {
		return el(
			'div',
			useBlockProps(),
			el(
				Placeholder,
				{ label: __( 'Dealer application', domain ) },
				__( 'Visitors see the application form here: name, company, email, phone and message.', domain )
			)
		);
	}

	registerBlockType( 'perfda/form', {
		edit: Edit,
		save: function () {
			return null;
		},
	} );
} )( window.wp );
