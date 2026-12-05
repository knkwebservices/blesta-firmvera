# FirmVera for Blesta

Keeps [FirmVera](https://firmvera.com) up to date with Blesta through the FirmVera Workspace Billing API.

Built by [K & K Web Services](https://knkws.com) for FirmVera.

## What it sends

| Blesta | FirmVera |
|---|---|
| Clients | Companies |
| Contacts (primary, billing and others) | Contacts |
| Active invoices (drafts and pro forma invoices once they become real invoices) | Issued invoices, in the invoice currency |
| Voided invoices | Cancelled (only when nothing has been paid) |
| Payments and credit applied to an invoice | Settled payments, one per invoice the payment covers |
| Payments refunded, voided or returned | Settled refunds against the original payment |
| Active and suspended services | Services (monthly price) |
| Service renewal dates | Renewals |
| New support tickets and orders (optional) | Timeline events |

Sync is one way, from Blesta to FirmVera. Each company in a multi-company install has its own settings.

## Requirements

- Blesta 5.x or 6.x, PHP 7.4 or newer with cURL
- A FirmVera workspace with the Billing module
- A FirmVera API key with these permissions: Read billing customer records, Create and update company records, Create and update customer contacts, Import invoices and synchronize their issue or cancellation, Record confirmed payments received outside FirmVera, Record confirmed refunds completed outside FirmVera, Synchronize customer services, Synchronize renewal records, Record customer timeline events

## Install

1. Upload the `firmvera` folder to `plugins/` in your Blesta install.
2. In Blesta go to Settings, Company, Plugins, Available, and install **FirmVera**.
3. Open Billing, FirmVera. Under Settings, enter your workspace address (for example `yourcompany.firmvera.com`) and the API key, choose what to send, and save.
4. Click **Test connection**.
5. Use the buttons under **Send existing data** once to send what you already have. New changes are sent automatically.

## How it works

- Blesta events only add work to a queue, so FirmVera never slows down Blesta.
- The plugin's cron task runs every 5 minutes and sends up to 25 records, in order: clients, contacts, services, renewals, invoices, payments, refunds, timeline events. It also looks for changes no event reported, such as payments applied to invoices already in FirmVera.
- FirmVera allows 30 writes a minute per key. If it asks the plugin to slow down (HTTP 429), sending pauses for the time FirmVera gives.
- Records that haven't changed are skipped without an API call.
- Every record uses a permanent external ID built from its Blesta ID, for example `blesta-client-12` or `blesta-invoice-1042`.
- If FirmVera already has a matching company or contact (HTTP 409), the item waits under **Needs your attention**. Enter the FirmVera ID to link it, or remove it.
- Failed items are retried with growing delays, up to 8 times, then wait for you to click Retry.
- The API key is stored encrypted.

## Things to know

- FirmVera invoice numbers are unique per workspace. If another billing system also sends invoices to the same workspace, set an invoice number prefix (for example `B-`) so numbers don't clash.
- Use a separate FirmVera API key (connection) for each Blesta install. FirmVera links each record to one external ID per connection, so two installs on one key can't share a company.
- FirmVera invoice lines can't be negative. Coupon and credit lines are taken off the item above them (or the largest items). Totals still match.
- FirmVera uses one tax rate per invoice. When only some lines are taxed, the plugin sends the effective rate, which can differ by a cent. The log notes any difference.
- Once an invoice is issued in FirmVera its amounts are fixed, so later line edits are not sent. Payments and refunds still are.
- New invoices and payments are sent from the day the plugin is installed. Use the backfill buttons for older ones.

## License

MIT. See LICENSE.
