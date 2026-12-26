( function () {
	var button = document.getElementById( 'perfda_copy_diagnostics' );
	var box = document.getElementById( 'perfda_diagnostics' );
	if ( ! button || ! box || ! navigator.clipboard ) {
		return;
	}
	button.hidden = false;
	button.addEventListener( 'click', function () {
		navigator.clipboard.writeText( box.value ).then( function () {
			box.select();
		} );
	} );
}() );
