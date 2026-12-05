<?php
// Plugin
$lang['FirmveraPlugin.name'] = 'FirmVera';
$lang['FirmveraPlugin.description'] = 'Keeps FirmVera up to date with clients, contacts, invoices, payments, refunds, services and renewals.';
$lang['FirmveraPlugin.nav_secondary_staff.firmvera'] = 'FirmVera';
$lang['FirmveraPlugin.cron.sync_name'] = 'FirmVera Sync';
$lang['FirmveraPlugin.cron.sync_desc'] = 'Sends new and changed records to FirmVera.';

// Messages
$lang['FirmveraPlugin.!success.settings'] = 'FirmVera settings saved.';
$lang['FirmveraPlugin.!success.connected'] = 'Connected to FirmVera.';
$lang['FirmveraPlugin.!success.sent'] = 'Sent %1$s item(s) using %2$s API write(s).';
$lang['FirmveraPlugin.!success.sent_failed'] = ' %1$s need attention.';
$lang['FirmveraPlugin.!success.sent_paused'] = ' Paused by the FirmVera rate limit.';
$lang['FirmveraPlugin.!success.queued'] = '%1$s record(s) queued.';
$lang['FirmveraPlugin.!success.queued_invoices'] = '%1$s invoice(s) queued. Their payments follow automatically.';
$lang['FirmveraPlugin.!success.retry_all'] = 'Failed items will be retried.';
$lang['FirmveraPlugin.!success.retry'] = 'The item will be retried.';
$lang['FirmveraPlugin.!success.removed'] = 'The item was removed from the queue.';
$lang['FirmveraPlugin.!success.linked'] = 'It will be linked to that FirmVera record on the next run.';
$lang['FirmveraPlugin.!success.resumed'] = 'Sending resumed.';
$lang['FirmveraPlugin.!error.connection'] = 'Connection failed: %1$s';
$lang['FirmveraPlugin.!error.connection_401'] = ' Check the workspace address and that the key is active.';
$lang['FirmveraPlugin.!error.connection_403'] = ' The key needs the "Read billing customer records" permission and the Billing module.';
$lang['FirmveraPlugin.!error.workspace_host'] = 'Enter just the workspace address, for example yourcompany.firmvera.com';
$lang['FirmveraPlugin.!error.id_prefix'] = 'The external ID prefix can use letters, numbers and . _ - : @ (up to 30 characters).';
$lang['FirmveraPlugin.!error.invoice_prefix'] = 'The invoice number prefix can use letters, numbers and . _ - / # (up to 20 characters).';
$lang['FirmveraPlugin.!error.link_id'] = 'That FirmVera ID is not valid.';

// Admin page
$lang['FirmveraPlugin.admin.status_heading'] = 'FirmVera';
$lang['FirmveraPlugin.admin.waiting'] = 'Waiting to send';
$lang['FirmveraPlugin.admin.attention'] = 'Need your attention';
$lang['FirmveraPlugin.admin.synced'] = 'Records in sync';
$lang['FirmveraPlugin.admin.last_run'] = 'Last run';
$lang['FirmveraPlugin.admin.never'] = 'Never';
$lang['FirmveraPlugin.admin.not_configured'] = 'Add your FirmVera workspace address and API key under Settings below.';
$lang['FirmveraPlugin.admin.paused'] = 'FirmVera asked us to slow down. Sending resumes at %1$s.';
$lang['FirmveraPlugin.admin.resume'] = 'Resume now';
$lang['FirmveraPlugin.admin.sync_help'] = 'The cron sends up to 25 records every 5 minutes. Use Send now to send the next batch straight away.';
$lang['FirmveraPlugin.admin.test'] = 'Test connection';
$lang['FirmveraPlugin.admin.send_now'] = 'Send now';
$lang['FirmveraPlugin.admin.retry_all'] = 'Retry all failed';

$lang['FirmveraPlugin.admin.backfill_heading'] = 'Send existing data';
$lang['FirmveraPlugin.admin.backfill_help'] = 'New changes are sent automatically. Use these once to send what is already in Blesta. Records already in FirmVera with no changes are skipped without using the API.';
$lang['FirmveraPlugin.admin.backfill_clients'] = 'Queue all clients and contacts';
$lang['FirmveraPlugin.admin.backfill_services'] = 'Queue all active services and renewals';
$lang['FirmveraPlugin.admin.backfill_invoices'] = 'Queue invoices and their payments';
$lang['FirmveraPlugin.admin.invoices_from'] = 'Invoices dated from';
$lang['FirmveraPlugin.admin.backfill_note'] = 'FirmVera accepts 30 writes a minute, so a large first sync takes a while. It keeps going on every cron run.';

$lang['FirmveraPlugin.admin.attention_heading'] = 'Needs your attention';
$lang['FirmveraPlugin.admin.nothing_attention'] = 'Nothing needs attention.';
$lang['FirmveraPlugin.admin.col_record'] = 'Record';
$lang['FirmveraPlugin.admin.col_problem'] = 'Problem';
$lang['FirmveraPlugin.admin.col_action'] = 'Action';
$lang['FirmveraPlugin.admin.tried'] = 'Tried %1$s time(s), %2$s';
$lang['FirmveraPlugin.admin.firmvera_id'] = 'FirmVera ID';
$lang['FirmveraPlugin.admin.link'] = 'Link';
$lang['FirmveraPlugin.admin.retry'] = 'Retry';
$lang['FirmveraPlugin.admin.remove'] = 'Remove';

$lang['FirmveraPlugin.admin.log_heading'] = 'Recent activity';
$lang['FirmveraPlugin.admin.no_log'] = 'No activity yet.';
$lang['FirmveraPlugin.admin.col_when'] = 'When';
$lang['FirmveraPlugin.admin.col_level'] = 'Level';
$lang['FirmveraPlugin.admin.col_message'] = 'Message';

$lang['FirmveraPlugin.admin.settings_heading'] = 'Settings';
$lang['FirmveraPlugin.admin.field_workspace_host'] = 'Workspace address';
$lang['FirmveraPlugin.admin.hint_workspace_host'] = 'The address you use to open FirmVera, for example yourcompany.firmvera.com';
$lang['FirmveraPlugin.admin.field_api_key'] = 'API key';
$lang['FirmveraPlugin.admin.hint_api_key'] = 'From FirmVera: Billing, Workspace billing API, Create API key. Leave blank to keep the saved key.';
$lang['FirmveraPlugin.admin.api_key_saved'] = 'A key is saved';
$lang['FirmveraPlugin.admin.field_id_prefix'] = 'External ID prefix';
$lang['FirmveraPlugin.admin.hint_id_prefix'] = 'Starts every ID sent to FirmVera. Change it only before the first sync, and use a different one for each install or company.';
$lang['FirmveraPlugin.admin.field_invoice_prefix'] = 'Invoice number prefix';
$lang['FirmveraPlugin.admin.hint_invoice_prefix'] = 'Optional. Added in front of invoice numbers in FirmVera, for example B- . Use it when another billing system also sends invoices to the same workspace, so numbers don\'t clash.';
$lang['FirmveraPlugin.admin.what_to_sync'] = 'What to send';
$lang['FirmveraPlugin.admin.sync_clients'] = 'Clients and contacts';
$lang['FirmveraPlugin.admin.sync_invoices'] = 'Invoices (drafts and pro forma invoices are sent once they become real invoices)';
$lang['FirmveraPlugin.admin.sync_payments'] = 'Payments, applied credit and refunds';
$lang['FirmveraPlugin.admin.sync_services'] = 'Active services (monthly price)';
$lang['FirmveraPlugin.admin.sync_renewals'] = 'Service renewal dates';
$lang['FirmveraPlugin.admin.sync_timeline'] = 'Timeline events for new tickets and orders';
$lang['FirmveraPlugin.admin.debug_log'] = 'Detailed log (every record sent, not just errors)';
$lang['FirmveraPlugin.admin.save'] = 'Save';

// Record names
$lang['FirmveraPlugin.entity.company'] = 'Client';
$lang['FirmveraPlugin.entity.contact'] = 'Contact';
$lang['FirmveraPlugin.entity.invoice'] = 'Invoice';
$lang['FirmveraPlugin.entity.payment'] = 'Payment';
$lang['FirmveraPlugin.entity.refund'] = 'Refund';
$lang['FirmveraPlugin.entity.service'] = 'Service';
$lang['FirmveraPlugin.entity.renewal'] = 'Service renewal';
$lang['FirmveraPlugin.entity.event_ticket'] = 'Ticket event';
$lang['FirmveraPlugin.entity.event_order'] = 'Order event';
