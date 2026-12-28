# Paddle Billing for WHMCS

A WHMCS payment gateway for [Paddle Billing](https://developer.paddle.com/): cards, PayPal, Apple Pay and Google Pay in USD.

> **Status:** tested on WHMCS 9.1.3 with Paddle's sandbox. Not used with real money yet. Test it in the sandbox before you go live.

## Features

- **Payment on the invoice.** Paddle's window opens on the invoice page, in every theme. No template changes.
- **One customer and one address per client.** Changed details are updated in Paddle, not added again.
- **One open payment per invoice.** Clicking the button again uses the same payment, with the amount of today.
- **The webhook marks the invoice as paid.** If a message is missing, the module asks Paddle itself, also from the WHMCS cron.
- **VAT stays out of WHMCS.** Paddle adds it on top of the invoice amount.
- **Refunds** from WHMCS, full or partial. Chargebacks, rejected refunds and refunds made in Paddle are reported to staff.
- **Automatic payments.** The customer chooses "Pay once" or "Pay and renew automatically". WHMCS decides the amount and the date of each charge, from the renewal invoice. Cancelling the service in WHMCS cancels the Paddle subscription.
- **Saved cards**, kept by Paddle. No card data touches your server.
- **A client area page** (Billing > Automatic payments) where customers change the card, turn automatic payment off and delete saved cards. It uses your theme, and is part of the module: no addon needed.

## Requirements

- WHMCS 9 (tested on 9.1.3; older versions are not tested)
- PHP 8.1 or newer with cURL
- A Paddle Billing account (not Paddle Classic)
- Invoices in USD. Other currencies are refused.
- The WHMCS cron, best every 5 minutes

## Installation

1. Copy `modules/` into your WHMCS folder. Everything is inside the module's own folder, so nothing goes into `includes/hooks` or your theme.
2. Activate **DCT IT Paddle** in the payment gateway settings, and enter the API key, the client-side token and the webhook secret. Opening the settings also makes the database tables.
3. In Paddle:
   - **Notifications:** add the address `https://YOUR-WHMCS/modules/gateways/callback/dctitpaddle.php` with the events `transaction.completed`, `transaction.payment_failed`, `adjustment.created`, `adjustment.updated`, and all `subscription.*` events.
   - **Checkout settings:** set the default payment link to `https://YOUR-WHMCS/modules/gateways/dctitpaddle/autopay.php`. Turn on "Saved payment methods" if you want saved cards.
4. Turn on **Automatic Payments** and **Saved Cards** in the gateway settings if you want them.
5. Keep "Automatic Subscription Management" on in the WHMCS automation settings, so cancelled services also stop their subscription.

## Good to know

- One subscription covers the services, addons and domains of an invoice that have the same period and due date.
- Paddle allows no changes in the last 30 minutes before a charge.
- On live, Paddle has to approve most refunds.
- After a chargeback, look at the invoice and the service yourself. WHMCS can still show the invoice as paid.
- Saved cards are shown only when the client's email is verified, or when this module made the Paddle customer.
- Leave **Debug Logging** off on live: the Module Log then has customer details in it.

To check for missed payments by hand:

```bash
php modules/gateways/dctitpaddle/reconcile.php
```

## Licence

There is no open source licence yet. All rights reserved by DCT IT.
