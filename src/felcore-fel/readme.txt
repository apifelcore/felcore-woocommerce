=== FELCORE FEL Guatemala for WooCommerce ===
Contributors: felcore
Tags: woocommerce, guatemala, fel, sat, factura electronica
Requires at least: 6.6
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Issue SAT Guatemala electronic invoices (FEL) from your WooCommerce orders.

== Description ==

Issues the FEL electronic invoice required by SAT, the Guatemalan tax authority, for each WooCommerce order.

* Automatic invoicing when the order is paid, created or completed, or manual only.
* NIT or CUI field in both the block checkout and the classic checkout.
* Blocks final consumer (CF) sales from Q2,500.00, as SAT requires.
* Invoice status, PDF download and cancellation from the order screen.
* If SAT does not answer in time, the plugin checks whether the invoice exists before sending it again.
* Test mode with simulated invoices.

The plugin interface is in Spanish. Only orders in Guatemalan quetzales (GTQ) are invoiced.

The plugin is free. Issuing invoices requires a FELCORE account and plan; there is a free plan. See the current plans at [apifelcore.com](https://apifelcore.com).

== External services ==

This plugin connects to the FELCORE API (https://apifelcore.com/api), which certifies the invoices with SAT Guatemala. Nothing is sent until a store administrator accepts it and connects the store.

* When connecting: the email and password of the FELCORE account, or an API token and the issuer NIT, and a random identifier of the installation. The password is not stored.
* When issuing an invoice: the buyer's NIT or CUI, billing address, order number, and the products, quantities, prices and discounts.
* When checking, downloading or cancelling an invoice: its authorization number, the buyer's NIT or CUI and the cancellation reason.

The service is provided by FELCORE SOLUTIONS: [terms of service](https://apifelcore.com/terminos), [privacy policy](https://apifelcore.com/privacidad).

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Go to WooCommerce > FEL Guatemala and connect your FELCORE account.
3. Choose the issuer, the establishment and when to issue, and activate invoicing.

== Frequently Asked Questions ==

= Do I need a FELCORE account? =

Yes. FELCORE issues the invoices with SAT.

= What happens to my invoices if I delete the plugin? =

They remain valid at SAT, and the plugin keeps its invoice table in your database.

== Changelog ==

= 0.1.0 =
* First version.
