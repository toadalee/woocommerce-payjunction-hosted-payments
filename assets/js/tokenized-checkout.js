( function ( $ ) {
    let tokenizing = false;
    let tokenReady = false;

    function selectedGateway() {
        return $( 'input[name="payment_method"]:checked' ).val();
    }

    function parseExpiry( value ) {
        const parts = String( value || '' ).replace( /\s/g, '' ).split( '/' );
        if ( parts.length !== 2 ) {
            return null;
        }

        let month = parts[0].replace( /\D/g, '' );
        let year = parts[1].replace( /\D/g, '' );

        if ( month.length === 1 ) {
            month = '0' + month;
        }

        if ( year.length === 4 ) {
            year = year.slice( -2 );
        }

        if ( month.length !== 2 || year.length !== 2 ) {
            return null;
        }

        return {
            month: month,
            year: year
        };
    }

    function setError( message ) {
        $( '.woocommerce-error, .woocommerce-message' ).remove();
        $( 'form.checkout' ).prepend(
            '<ul class="woocommerce-error" role="alert"><li>' + $( '<div />' ).text( message ).html() + '</li></ul>'
        );
        $( document.body ).trigger( 'checkout_error', [ message ] );
    }

    function clearSensitiveFields() {
        $( '#payjunction-hp-card-number, #payjunction-hp-card-expiry, #payjunction-hp-card-cvv' ).val( '' );
    }

    $( 'form.checkout' ).on( 'checkout_place_order_' + PayJunctionHPTokenized.gatewayId, function () {
        if ( selectedGateway() !== PayJunctionHPTokenized.gatewayId ) {
            return true;
        }

        if ( tokenReady ) {
            tokenReady = false;
            return true;
        }

        if ( tokenizing ) {
            return false;
        }

        const cardNumber = $( '#payjunction-hp-card-number' ).val();
        const expiry = parseExpiry( $( '#payjunction-hp-card-expiry' ).val() );
        const cardCvv = $( '#payjunction-hp-card-cvv' ).val();

        if ( ! cardNumber || ! expiry || ! cardCvv ) {
            setError( PayJunctionHPTokenized.messages.missingFields );
            return false;
        }

        if ( typeof window.PayJunction !== 'function' ) {
            setError( PayJunctionHPTokenized.messages.tokenFailed );
            return false;
        }

        tokenizing = true;

        window.PayJunction( PayJunctionHPTokenized.publishableKey ).createToken( {
            cardNumber: String( cardNumber ).replace( /\s/g, '' ),
            cardExpMonth: expiry.month,
            cardExpYear: expiry.year,
            cardCvv: String( cardCvv ).replace( /\s/g, '' )
        } ).then( function ( result ) {
            tokenizing = false;

            if ( ! result || ! result.tokenId ) {
                setError( PayJunctionHPTokenized.messages.tokenFailed );
                return;
            }

            $( '#payjunction-hp-token-id' ).val( result.tokenId );
            clearSensitiveFields();
            tokenReady = true;
            $( 'form.checkout' ).trigger( 'submit' );
        } ).catch( function () {
            tokenizing = false;
            setError( PayJunctionHPTokenized.messages.tokenFailed );
        } );

        return false;
    } );
}( jQuery ) );
