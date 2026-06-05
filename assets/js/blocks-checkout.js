( function () {
    const registry = window.wc && window.wc.wcBlocksRegistry;
    const settingsApi = window.wc && window.wc.wcSettings;
    const element = window.wp && window.wp.element;
    const htmlEntities = window.wp && window.wp.htmlEntities;

    if ( ! registry || ! settingsApi || ! element || ! htmlEntities ) {
        return;
    }

    const settings = settingsApi.getSetting( 'payjunction_hp_gateway_data', {} );
    const decodeEntities = htmlEntities.decodeEntities;
    const createElement = element.createElement;
    const title = decodeEntities( settings.title || 'Credit/Debit - Secure Checkout' );
    const description = settings.description || '';

    const Content = function () {
        return createElement( 'div', {
            dangerouslySetInnerHTML: { __html: description },
        } );
    };

    const Label = function ( props ) {
        const PaymentMethodLabel = props.components.PaymentMethodLabel;
        return createElement( PaymentMethodLabel, { text: title } );
    };

    registry.registerPaymentMethod( {
        name: 'payjunction_hp_gateway',
        paymentMethodId: 'payjunction_hp_gateway',
        gatewayId: 'payjunction_hp_gateway',
        label: createElement( Label, null ),
        ariaLabel: title,
        content: createElement( Content, null ),
        edit: createElement( Content, null ),
        canMakePayment: function () {
            return settings.enabled !== false;
        },
        supports: {
            features: settings.supports || [ 'products' ],
        },
    } );
}() );
