# Changelog

## 1.0.0 (December 2026)

- First release.
- Sends clients, contacts, invoices, payments, applied credit, refunds, services, service renewals and (optionally) ticket and order timeline events to FirmVera.
- Background queue that stays under FirmVera's 30 writes a minute, with retries, linking of existing records and an activity log.
