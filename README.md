# PayJunction Hosted Payments Gateway for WooCommerce

WooCommerce payment gateway plugin for PayJunction Hosted Payments.

This version keeps compatibility with classic WooCommerce shortcode checkout and adds support for the WooCommerce Checkout block.

## Features

- PayJunction Hosted Payments redirect flow.
- Classic checkout shortcode support through the WooCommerce payment gateway API.
- Checkout block support through WooCommerce Blocks payment method registration.
- Explicit WooCommerce product-payment support metadata for compatibility with extensions that filter gateways by supported features.
- Sandbox/test mode support.
- Refund support through the PayJunction REST API.
- WooCommerce logging support with redaction for potentially sensitive callback fields.

## Installation

1. Download or zip this folder.
2. In WordPress, go to `Plugins > Add New > Upload Plugin`.
3. Upload the zip file and activate the plugin.
4. Go to `WooCommerce > Settings > Payments`.
5. Enable `PayJunction Hosted Payments`.
6. Configure sandbox or production credentials.

Use sandbox/test mode for all development and staging tests.

## Testing Checklist

Test on a staging WordPress site before using this plugin on a live store.

1. Enable WooCommerce and this plugin.
2. Configure PayJunction sandbox credentials.
3. Create a classic checkout page with `[woocommerce_checkout]`.
4. Create a block checkout page with the WooCommerce Checkout block.
5. Confirm the PayJunction payment method appears on both checkout pages.
6. Place a test order from the classic checkout page.
7. Place a test order from the block checkout page.
8. Confirm each order redirects to PayJunction Labs.
9. Confirm the PayJunction callback returns to the WooCommerce order received page.
10. Confirm the order is marked paid and stores the transaction ID.
11. Test tax, shipping, coupon discounts, and the `Simple Amounts` setting.
12. Test a refund from the WooCommerce order admin.
13. Temporarily enable debug logging and confirm logs do not contain raw card/account data.

## WooCommerce Bookings Notes

This gateway supports one-time hosted checkout payments for bookable products that collect payment during checkout.

WooCommerce Bookings can also create booking flows that require manual confirmation before payment. Those flows may use WooCommerce Bookings' own confirmation/payment handling and may not offer normal payment gateways until the booking is payable.

This plugin does not currently support recurring payments, automatic subscription renewals, saved payment methods, or delayed authorization/capture workflows.

## Security Notes

- Do not commit API passwords, production credentials, or customer payment data.
- Do not test live card processing from a development or staging site.
- Keep production mode changes behind a deployment review.
