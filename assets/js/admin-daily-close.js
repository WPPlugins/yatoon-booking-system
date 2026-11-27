/* Yatoon daily close: live drawer maths, date picker and print. */
( function () {
	'use strict';
	var cfg = window.yatoonDailyClose || {};
	var i18n = cfg.i18n || {};

	// Mirrors YATOON_Tax::format_money(): symbol + 1,234.50 (or "1,234 JPY").
	function money( value ) {
		var places = typeof cfg.decimals === 'number' ? cfg.decimals : 2;
		var parts = Math.abs( value ).toFixed( places ).split( '.' );
		parts[0] = parts[0].replace( /\B(?=(\d{3})+(?!\d))/g, ',' );
		var number = parts.join( '.' );
		var symbol = cfg.symbol || '$';
		var text = symbol === cfg.currency ? number + ' ' + cfg.currency : symbol + number;
		return value < 0 ? '-' + text : text;
	}

	function amount( input ) {
		if ( ! input ) {
			return 0;
		}
		var raw = String( input.value || '' ).replace( ',', '.' ).replace( /[^0-9.\-]/g, '' );
		var n = parseFloat( raw );
		return isFinite( n ) ? Math.max( 0, n ) : 0;
	}

	var date = document.querySelector( '[data-ydc-date]' );
	if ( date ) {
		date.addEventListener( 'change', function () {
			if ( date.value ) {
				date.form.submit();
			}
		} );
	}

	var print = document.querySelector( '[data-ydc-print]' );
	if ( print ) {
		print.addEventListener( 'click', function () {
			window.print();
		} );
	}

	var form = document.querySelector( '[data-ydc-form]' );
	if ( ! form ) {
		return;
	}
	var cashIn = parseFloat( form.getAttribute( 'data-cash-in' ) ) || 0;
	var floatInput = form.querySelector( '[data-ydc-float]' );
	var paidInput = form.querySelector( '[data-ydc-paid]' );
	var countedInput = form.querySelector( '[data-ydc-counted]' );
	var expectedEl = form.querySelector( '[data-ydc-expected]' );
	var diffRow = form.querySelector( '[data-ydc-diff-row]' );
	var diffEl = form.querySelector( '[data-ydc-diff]' );
	var diffLabel = form.querySelector( '[data-ydc-diff-label]' );

	function update() {
		var expected = Math.round( ( amount( floatInput ) + cashIn - amount( paidInput ) ) * 100 ) / 100;
		expectedEl.textContent = money( expected );
		if ( ! countedInput || '' === String( countedInput.value ).trim() ) {
			diffRow.hidden = true;
			return;
		}
		var diff = Math.round( ( amount( countedInput ) - expected ) * 100 ) / 100;
		diffRow.hidden = false;
		diffRow.classList.remove( 'is-over', 'is-short', 'is-even' );
		if ( Math.abs( diff ) < 0.005 ) {
			diffRow.classList.add( 'is-even' );
			diffLabel.textContent = i18n.balanced || 'Balanced';
			diffEl.textContent = money( 0 );
		} else if ( diff > 0 ) {
			diffRow.classList.add( 'is-over' );
			diffLabel.textContent = i18n.over || 'Over';
			diffEl.textContent = '+' + money( diff );
		} else {
			diffRow.classList.add( 'is-short' );
			diffLabel.textContent = i18n.short || 'Short';
			diffEl.textContent = '−' + money( Math.abs( diff ) );
		}
	}

	[ floatInput, paidInput, countedInput ].forEach( function ( input ) {
		if ( input ) {
			input.addEventListener( 'input', update );
		}
	} );
	update();
}() );
