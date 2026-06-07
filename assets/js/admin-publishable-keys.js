( function ( $ ) {
    function setMessage( $fieldset, message, isError ) {
        $fieldset.find( '.payjunction-hp-key-message' )
            .text( message || '' )
            .css( 'color', isError ? '#b32d2e' : '#008a20' );
    }

    function setBusy( $fieldset, busy ) {
        $fieldset.find( 'button, select, input' ).prop( 'disabled', !! busy );
    }

    function request( $fieldset, operation, extraData ) {
        const data = $.extend( {
            action: 'payjunction_hp_publishable_keys',
            nonce: PayJunctionHPAdmin.nonce,
            operation: operation,
            environment: $fieldset.data( 'environment' )
        }, extraData || {} );

        setBusy( $fieldset, true );
        setMessage( $fieldset, 'Working...', false );

        return $.post( PayJunctionHPAdmin.ajaxUrl, data )
            .always( function () {
                setBusy( $fieldset, false );
            } )
            .fail( function ( xhr ) {
                const response = xhr.responseJSON || {};
                const message = response.data && response.data.message ? response.data.message : 'PayJunction request failed.';
                setMessage( $fieldset, message, true );
            } );
    }

    function populateKeys( $fieldset, keys ) {
        const $select = $fieldset.find( '.payjunction-hp-key-select' );
        $select.empty().append( $( '<option />' ).val( '' ).text( 'Select a key...' ) );

        keys.forEach( function ( key ) {
            const suffix = key.created ? ' - created ' + key.created : '';
            $select.append( $( '<option />' ).val( key.keyValue ).text( key.keyValue + suffix ) );
        } );
    }

    $( document ).on( 'click', '.payjunction-hp-fetch-keys', function () {
        const $fieldset = $( this ).closest( '.payjunction-hp-publishable-key' );

        request( $fieldset, 'list' ).done( function ( response ) {
            const keys = response.data && response.data.keys ? response.data.keys : [];
            populateKeys( $fieldset, keys );
            setMessage( $fieldset, keys.length ? 'Publishable keys loaded.' : 'No publishable keys found. You can create one.', false );
        } );
    } );

    $( document ).on( 'click', '.payjunction-hp-save-key', function () {
        const $fieldset = $( this ).closest( '.payjunction-hp-publishable-key' );
        const keyValue = $fieldset.find( '.payjunction-hp-key-select' ).val();

        if ( ! keyValue ) {
            setMessage( $fieldset, 'Select a publishable key first.', true );
            return;
        }

        request( $fieldset, 'save', { keyValue: keyValue } ).done( function ( response ) {
            $fieldset.find( 'input.input-text' ).val( keyValue );
            setMessage( $fieldset, response.data.message || 'Publishable key saved.', false );
        } );
    } );

    $( document ).on( 'click', '.payjunction-hp-create-key', function () {
        const $fieldset = $( this ).closest( '.payjunction-hp-publishable-key' );

        request( $fieldset, 'create' ).done( function ( response ) {
            const key = response.data && response.data.key ? response.data.key : null;
            if ( key && key.keyValue ) {
                populateKeys( $fieldset, [ key ] );
                $fieldset.find( '.payjunction-hp-key-select' ).val( key.keyValue );
                $fieldset.find( 'input.input-text' ).val( key.keyValue );
            }
            setMessage( $fieldset, response.data.message || 'Publishable key created and saved.', false );
        } );
    } );
}( jQuery ) );
