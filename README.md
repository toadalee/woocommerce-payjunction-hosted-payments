# PayJunction Hosted Payments Gateway for WooCommerce

WooCommerce payment gateway plugin for PayJunction Hosted Payments.

This version keeps compatibility with classic WooCommerce shortcode checkout and adds support for the WooCommerce Checkout block.

## Features

- PayJunction Hosted Payments redirect flow.
- Classic checkout shortcode support through the WooCommerce payment gateway API.
- Checkout block support through WooCommerce Blocks payment method registration.
- Declares WooCommerce High-Performance Order Storage (HPOS) compatibility.
- Sandbox/test mode support.
- Refund support through the PayJunction REST API.
- WooCommerce logging support with redaction for potentially sensitive callback fields.

## JavaScript Tokenization Beta Notes

The `1.1.0-beta` branch adds PayJunction JavaScript Tokenization for classic shortcode checkout.

The beta settings can list existing PayJunction publishable keys, save a selected key, or create and save a new key for sandbox or production.

Hosted Payments redirect remains the default checkout flow. JavaScript Tokenization can be selected in the payment gateway settings for classic shortcode checkout only.

Checkout Blocks should continue using Hosted Payments redirect mode. JavaScript Tokenization is hidden from Checkout Blocks in this beta and should be added/tested in a later beta before merchants use tokenization with block checkout.

Do not use JavaScript Tokenization for live orders until sandbox tokenization checkout, PayJunction capture, WooCommerce order completion, refunds, and error handling have been tested end to end.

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
14. With HPOS enabled, confirm checkout, callback completion, and refunds still work.

## HPOS Compatibility

This plugin declares compatibility with WooCommerce High-Performance Order Storage (HPOS), also known as custom order tables.

The payment flow uses WooCommerce order APIs for order reads/writes and PayJunction transaction mode metadata.

## Security Notes

- Do not commit API passwords, production credentials, or customer payment data.
- Do not test live card processing from a development or staging site.
- Keep production mode changes behind a deployment review.
