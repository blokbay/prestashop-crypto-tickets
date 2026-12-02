# Blokbay Crypto Tickets – Decentralized USDT & USDC Payments for PrestaShop

> **Decentralized crypto payment gateway** by [Blokbay](https://blokbay.com/crypto-payment-gateway): non-custodial, each payment is settled on the blockchain and goes straight to your own wallet, never to a Blokbay wallet. The 1% fee is withheld in the same transaction.

**All Blokbay crypto payment plugins and guides: https://blokbay.com/crypto-payment-gateway#plugins**

Sell event tickets for USDT or USDC and split the revenue at the moment of payment between the organizer, the venue and other partners. A public contract pays every share straight to each wallet in the same transaction: Blokbay never holds the money and withholds 1% of each payment (every wallet receives its share minus the same 1%). No monthly fee, no documents to send.

## Shares
- For each ticket or event product: an optional event name (products with the same name are counted together, for example the standard and the VIP ticket), the organizer (name and wallet, empty = main wallet of the shop) and up to 6 partners with a percentage (at most 2 decimals).
- Up to 7 wallets per payment, the main one included. Wallets are EVM addresses checked with the EIP-55 checksum; the same wallet cannot appear twice; the shares of the partners cannot exceed 100% and the organizer receives the rest.
- Each order is planned exactly as in the Blokbay Crypto Tickets plugin for WooCommerce (largest remainder, shared 1% fee, the largest part receives the rest) and sent in the `split` field of the Blokbay API.

## When an order cannot be split
Split not active on the account yet (`split_unavailable`), an order below 10 USD, a share below 1 USD, more than 7 wallets: by default the payment goes in full to the wallet of your Blokbay account and a private message on the order lists the parts to pay by hand. Or choose to hide the crypto option for that order.

## Install
1. Back office > Modules > Module Manager > **Upload a module** > `blokbay-crypto-tickets-prestashop.zip` (folder `blokbaytickets`).
2. **Configure**: click **Connect with Blokbay** (or start with just a wallet and an email): keys and webhook are set up for you; with the Blokbay crypto payments module or another Blokbay module already connected this page shows the status of that account and the keys are shared (API keys by hand under Advanced settings). Then the main wallet, what to do when an order cannot be split.
3. Webhook: one URL per Blokbay account. With the `blokbay` module keep its URL; otherwise set the URL shown on the module page.
4. Add the shares of each ticket or event product.

## Reports
- Order page in the back office: the shares of the order (paid on payment, or to pay yourself).
- Module page: revenue, tickets and shares per event for the last 30 or 90 days, 12 months or all time.

Split payments are made in USDC or USDT on EVM networks (Ethereum, Polygon, BNB Chain, Base, Arbitrum). Cart currency: USD, EUR, GBP, CHF, JPY, CAD, AUD, SGD, HKD or AED.

License: MIT (see LICENSE).
