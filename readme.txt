=== TropShip for WooCommerce ===
Contributors: jacobrackd
Tags: dropshipping, woocommerce, sports nutrition, supplements, tropicana wholesale
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell Tropicana Wholesale's sports nutrition range from your WooCommerce shop: products, prices and stock kept right, and orders sent for you.

== Description ==

TropShip for WooCommerce is for UK shops that hold a TropShip (dropshipping) account with Tropicana Wholesale, the UK sports nutrition wholesaler.

Connect your shop, pick the brands or single products you want to sell, and set your markup. TropShip then:

* **adds the products to your shop**: one WooCommerce product per range, with its flavours and sizes as options, photos, nutrition, ingredients and allergens, barcodes and weights;
* **keeps prices and stock right**: Tropicana Wholesale's trade prices and stock are checked every hour and your shop follows;
* **sends your orders**: when an order is paid, its Tropicana Wholesale items go to TropShip automatically, with your own TropShip login. Tropicana Wholesale delivers to your customer, next working day by DPD, with your shop's details on the packing list;
* **tells you when something needs you**: an order Tropicana Wholesale couldn't take, or one that needs checking, is flagged on the order and emailed to you.

Your own products are never touched, and can be on the same order as TropShip products.

= What you need =

* A WooCommerce shop that sells in pounds (GBP) and ships to the UK.
* A TropShip (dropshipping) account with Tropicana Wholesale, and its API login (My Account → API Credentials on Tropicana Wholesale's site).
* A TropShip for WooCommerce plan: £39 a month, with a 14-day free trial. Cancel any time.

Tropicana Wholesale's own charges (the products at trade price, and £5 + VAT delivery per order) are billed to your TropShip account by Tropicana Wholesale.

= Good to know =

* Tropicana Wholesale delivers to mainland UK only, and DPD texts the customer. So when a basket has TropShip products, your checkout asks for a mainland UK delivery address and a UK mobile number.
* Until you go live, your TropShip products stay as drafts and orders are only checked with Tropicana Wholesale, never placed.
* TropShip keeps its products up to date: changes you make to their names, descriptions, options, prices or stock are overwritten. Their categories, tags and short descriptions are yours. Move one to the bin to stop selling it.
* Works with WooCommerce's order storage (HPOS) and with both the block checkout and the classic checkout.

== External services ==

This plugin is the connection between your shop and the **TropShip service**, and it can't work without it. The service is run by RACKD Fitness Limited, the company behind TropShip Connect (https://tropshipconnect.co.uk), and is hosted with Supabase. It holds Tropicana Wholesale's catalogue, works out your prices, and places your orders with Tropicana Wholesale using your TropShip API login.

**Nothing is sent anywhere until you press "Connect this shop to TropShip"**, and that screen tells you what will be sent first.

= 1. The TropShip service =

Address: `https://dmvxfoepsoobrpdmburt.supabase.co/functions/v1/tropship-woo` (the service's API, hosted with Supabase).

What your shop sends to it, and when:

* **When you connect, and whenever your shop checks in** (at least hourly, and when you use the TropShip screen): your shop's address, its name, the email address for TropShip's messages, your WooCommerce currency, whether your prices include VAT, whether your checkout asks for a phone number, whether you ship to the UK, and your WordPress, WooCommerce and plugin versions.
* **When you set it up**: your TropShip API client ID and secret (stored encrypted by the service, never in your shop), your product choices and your pricing settings.
* **When an order with TropShip products is paid, refunded or cancelled**: the order's number, its TropShip items and quantities, and the customer's name, delivery address, email address and phone numbers. Orders with no TropShip products are never sent. Delivery details are deleted 90 days after an order closes, and never kept more than 120 days.
* **When products change**: which TropShip products your shop has (their WooCommerce product IDs), so they can be kept up to date.
* **When you deactivate or delete the plugin**: that it has been switched off or removed. Deleting it ends your plan at the end of the period you've paid for.

The service calls your shop in two ways only, both signed with a key only your shop and the service can work out: to check your shop's address is really yours, and to say "there's something to fetch" (your shop then fetches it).

* Terms of service: https://tropshipconnect.co.uk/woocommerce/terms
* Privacy policy: https://tropshipconnect.co.uk/woocommerce/privacy

= 2. Product photos =

Address: `https://tqqtyuvgtspwfvqiikii.supabase.co` (the service's image storage, hosted with Supabase).

When a TropShip product is added to your shop, or its photos change, your shop downloads the photos from here into your media library. Only the request for each image file is made, as with any download: no shop, customer or order data is sent. The same terms and privacy policy apply:

* Terms of service: https://tropshipconnect.co.uk/woocommerce/terms
* Privacy policy: https://tropshipconnect.co.uk/woocommerce/privacy

= 3. Supabase (hosting for both of the above) =

Supabase hosts the service's API, database and image storage on RACKD Fitness Limited's behalf.

* Terms of service: https://supabase.com/terms
* Privacy policy: https://supabase.com/privacy

= Services this plugin does not contact itself =

* **Tropicana Wholesale** (https://www.tropicanawholesale.com/): the TropShip service passes each order's TropShip items and the customer's delivery details to Tropicana Wholesale, who deliver the order (by DPD). Your shop never contacts Tropicana Wholesale directly.
* **Stripe**: when you start or manage your plan, your browser goes to pages hosted by Stripe. No card details pass through your shop or this plugin, and the plugin sends nothing to Stripe. Stripe's terms: https://stripe.com/gb/legal/ssa and privacy policy: https://stripe.com/gb/privacy

== Installation ==

1. Install and activate the plugin (WooCommerce must be active).
2. Go to **WooCommerce → TropShip** and press **Connect this shop to TropShip**.
3. Follow the steps: start your free trial, enter your TropShip API login, run the test order, choose what to sell, and go live.

== Frequently Asked Questions ==

= Do I need an account with Tropicana Wholesale? =

Yes: a TropShip (dropshipping) account, which is separate from a Tropicana Wholesale trade account. Register on Tropicana Wholesale's site as a dropshipping customer; they usually approve within a working day. Then add a payment card to it and create your API login under My Account → API Credentials.

= Who pays Tropicana Wholesale? =

You do, through your own TropShip account: each order's products at trade price plus £5 + VAT delivery. Your customer pays you, through your shop's own checkout, as usual.

= Where does it deliver? =

Mainland UK only. Orders for anywhere else, or without a UK mobile number for the customer, can't be sent, so the checkout checks both when a basket has TropShip products.

= Can I sell my own products too? =

Yes. Your own products are never changed, and an order can have both: only the TropShip items go to Tropicana Wholesale.

= What happens if I deactivate or delete the plugin? =

Deactivating turns your TropShip products into drafts (nothing would send their orders); activating puts them back on sale. Deleting the plugin also ends your plan at the end of the period you've paid for. The products stay in your shop as drafts.

= What if Tropicana Wholesale can't take an order? =

Nothing is ordered or charged by Tropicana Wholesale, the order says why, and you're emailed. Fix it (or refund the customer) and choose "TropShip: send to TropShip" in the order's actions.

== Screenshots ==

1. The set-up steps.
2. Choosing brands and products.
3. Pricing and settings.
4. A test order in WooCommerce, checked by Tropicana Wholesale, with its TropShip reference.

== Changelog ==

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.0 =
First release.
