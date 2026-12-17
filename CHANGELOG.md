# Changelog

## 1.0.1 (December 17, 2026)

- An invoice, payment or refund that FirmVera rejects now stays in the Needs attention list instead of being sent again every 5 minutes. It is sent again when the record changes in Blesta or when you click Retry.
- A long list of rejected invoices can no longer keep new invoices from being picked up.

## 1.0.0 (December 2026)

- First release.
- Sends clients, contacts, invoices, payments, applied credit, refunds, services, service renewals and (optionally) ticket and order timeline events to FirmVera.
- Background queue that stays under FirmVera's 30 writes a minute, with retries, linking of existing records and an activity log.
