=== FELCORE FEL Guatemala for WooCommerce ===
Contributors: apifelcore
Tags: woocommerce, guatemala, fel, sat, factura electronica
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Issue SAT Guatemala electronic invoices (FEL) from your WooCommerce orders.

== Description ==

Issues the FEL electronic invoice required by SAT, the Guatemalan tax authority, for each WooCommerce order.

* Create your FELCORE account from WordPress, with a free plan, or connect the one you already have.
* Automatic invoicing when the order is paid, created or completed, or manual only.
* NIT or CUI field in both the block checkout and the classic checkout.
* Blocks final consumer (CF) sales from Q2,500.00, as SAT requires.
* Invoice status, PDF download and cancellation from the order screen.
* Keeps the invoice in step with the order: a credit note for each partial refund, and cancellation when the order is cancelled, marked as failed or fully refunded. If you invoice when the order is created, a failed payment does not cancel the invoice, because the customer can retry it. Deleting an order does not cancel its invoice: it warns you, and you can cancel it from the FEL invoices list. Where credit notes are not allowed (final consumer or small taxpayer), it cancels the invoice and issues a new one for the remaining amount. With manual invoicing, nothing is sent until you confirm it.
* If SAT does not answer in time, the plugin checks whether the invoice exists before sending it again.
* Web point of sale inside WordPress: your store products, barcode scanner support, cash change and instant invoicing.
* Prints every invoice and credit note as an 80 mm receipt or a letter-size page.
* Emails the invoice PDF to the buyer (WooCommerce > Settings > Emails) and lets customers download it from My account.
* Look up the name registered at SAT for a NIT or CUI with a button, in the order, the point of sale and, optionally, the checkout. An order whose buyer typed a NIT without looking it up is not invoiced automatically; you can issue the invoice from the order.
* Download the certified XML from the order, the invoice list and My account.
* If the products of an invoiced order change, it warns you and, once you confirm, cancels the invoice and issues a new one.
* Credit sales invoice (factura cambiaria) with payment schedule and signature lines on the printed copy.
* Export invoice for orders shipped outside Guatemala (API token connection only).
* Invoice list with filters, monthly summary and CSV download.
* Test mode with simulated invoices.

The plugin interface is in Spanish. Only orders in Guatemalan quetzales (GTQ) are invoiced.

The plugin is free. Issuing invoices requires a FELCORE account and plan; there is a free plan. See the current plans at [apifelcore.com](https://apifelcore.com).

== External services ==

This plugin connects to the FELCORE API (https://apifelcore.com/api), which certifies the invoices with SAT Guatemala. Nothing is sent until a store administrator accepts it and creates or connects an account.

* When creating an account from the plugin: the email, the new FELCORE password, the issuer NIT, the phone number and the FEL signing password. If the administrator chooses automatic SAT permissions, also the SAT online account (Agencia Virtual) password and its two-factor code, which FELCORE uses once to assign the permissions. The plugin does not store any of these passwords.
* When connecting: the email and password of the FELCORE account, or an API token and the issuer NIT, and a random identifier of the installation. The password is not stored.
* When issuing an invoice: the buyer's NIT or CUI, billing address, order number, and the products, quantities, prices and discounts.
* For an export invoice: the buyer's passport or foreign ID, name, and shipping address and country, plus the exporter details from the settings.
* When someone presses "Consultar" next to a NIT or CUI in the order, the point of sale or, if that option is enabled, the checkout: that number, to get the name registered at SAT.
* When an administrator plays the help video about SAT permissions: the video is loaded from apifelcore.com. Nothing is loaded before pressing play.
* When issuing a credit note: the above for the refunded lines, the original invoice reference and the refund reason.
* When checking, downloading or cancelling an invoice: its authorization number, the buyer's NIT or CUI and the cancellation reason.

The service is provided by FELCORE SOLUTIONS: [terms of service](https://apifelcore.com/terminos), [privacy policy](https://apifelcore.com/privacidad).

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Go to WooCommerce > FEL Guatemala and create your FELCORE account, or connect the one you have.
3. Choose the issuer, the establishment and when to issue, and activate invoicing.

== Frequently Asked Questions ==

= Do I need a FELCORE account? =

Yes. FELCORE issues the invoices with SAT. You can create it from the plugin with your email, NIT and FEL signing password.

= Can I try it without issuing real invoices? =

Yes. Connect with a FELCORE test token: invoices are simulated and never reach SAT.

= What happens to my invoices if I delete the plugin? =

They remain valid at SAT, and the plugin keeps its invoice table in your database.

== Screenshots ==

1. Invoice list with monthly summary, filters and CSV.
2. Invoice status, printing and cancellation in the order.
3. Create a FELCORE account from the plugin.
4. NIT and SAT name in the checkout.
5. Web point of sale.

== Changelog ==

= 0.4.0 =
* Create a FELCORE account from the plugin.
* Invoice email with PDF, download from My account, invoice list, monthly summary and CSV.
* Name registered at SAT with a "Consultar" button, optional at checkout.
* Invoices can be updated when the order products change.
* Credit sales and export invoices.

= 0.3.0 =
* Web point of sale. 80 mm and letter-size printing.

= 0.2.0 =
* Credit notes, cancellations and reissued invoices for refunds and cancelled orders.

= 0.1.0 =
* First version.
