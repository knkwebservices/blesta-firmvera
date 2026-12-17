<?php
/**
 * FirmVera sync: settings, queue, change scan and the records sent to FirmVera.
 *
 * Every external ID is built from the Blesta record ID, so it never changes when
 * names or emails change: {prefix}-client-12, {prefix}-invoice-1042 ...
 *
 * @package blesta
 * @subpackage blesta.plugins.firmvera.models
 * @copyright Copyright (c) 2026, K & K Web Services LLC
 * @license MIT
 */
class FirmveraSync extends FirmveraModel
{
    const PRIORITY = [
        'company' => 10,
        'contact' => 20,
        'service' => 30,
        'renewal' => 35,
        'invoice' => 40,
        'payment' => 50,
        'refund' => 60,
        'event_ticket' => 70,
        'event_order' => 71,
    ];

    const MAX_ATTEMPTS = 8;
    const WRITE_GAP_US = 2200000; // about 27 writes a minute

    const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    const THREE_DECIMAL = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    const DEFAULTS = [
        'workspace_host' => '',
        'api_key' => '',
        'sync_clients' => '1',
        'sync_invoices' => '1',
        'sync_payments' => '1',
        'sync_services' => '1',
        'sync_renewals' => '1',
        'sync_timeline' => '0',
        'id_prefix' => '',
        'invoice_prefix' => '',
        'debug_log' => '0',
    ];

    private $company_id = 0;
    private $prefix = 'blesta';
    private $api = null;
    private $writes = 0;
    private $settingsCache = [];

    public function __construct()
    {
        parent::__construct();
        require_once PLUGINDIR . 'firmvera' . DS . 'lib' . DS . 'firmvera_api_client.php';
    }

    // ================================================================ settings

    public function initCompany($company_id)
    {
        $company_id = (int)$company_id;
        foreach (self::DEFAULTS as $key => $value) {
            if (!array_key_exists($key, $this->rawSettings($company_id))) {
                if ($key === 'id_prefix') {
                    $value = $company_id === 1 ? 'blesta' : 'blesta' . $company_id;
                }
                $this->setSetting($company_id, $key, $value, $key === 'api_key');
            }
        }
        if ($this->state($company_id, 'start_date') === null) {
            // New invoices and payments are sent from today. Older ones use the backfill buttons.
            $this->setState($company_id, 'start_date', gmdate('Y-m-d H:i:s'));
        }
    }

    private function rawSettings($company_id)
    {
        $rows = $this->Record->select(['setting_key', 'setting_value', 'encrypted'])
            ->from('firmvera_settings')
            ->where('company_id', '=', (int)$company_id)
            ->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $out[$row->setting_key] = $row;
        }
        return $out;
    }

    /** Settings with the API key decrypted. State keys start with an underscore and are left out. */
    public function getSettings($company_id)
    {
        $company_id = (int)$company_id;
        if (isset($this->settingsCache[$company_id])) {
            return $this->settingsCache[$company_id];
        }
        $out = self::DEFAULTS;
        foreach ($this->rawSettings($company_id) as $key => $row) {
            if (substr($key, 0, 1) === '_') {
                continue;
            }
            $value = $row->setting_value;
            if ($row->encrypted && $value !== null && $value !== '') {
                $value = $this->systemDecrypt($value);
            }
            $out[$key] = (string)$value;
        }
        if ($out['id_prefix'] === '') {
            $out['id_prefix'] = $company_id === 1 ? 'blesta' : 'blesta' . $company_id;
        }
        return $this->settingsCache[$company_id] = $out;
    }

    private function setSetting($company_id, $key, $value, $encrypt = false)
    {
        $value = (string)$value;
        $stored = ($encrypt && $value !== '') ? $this->systemEncrypt($value) : $value;
        $this->Record->duplicate('setting_value', '=', $stored)
            ->duplicate('encrypted', '=', $encrypt ? 1 : 0)
            ->insert('firmvera_settings', [
                'company_id' => (int)$company_id,
                'setting_key' => $key,
                'setting_value' => $stored,
                'encrypted' => $encrypt ? 1 : 0,
            ]);
        unset($this->settingsCache[(int)$company_id]);
    }

    /**
     * Save the settings form. A blank API key keeps the saved one.
     *
     * @return bool
     */
    public function saveSettings($company_id, array $vars)
    {
        $host = strtolower(trim((string)($vars['workspace_host'] ?? '')));
        $host = rtrim(preg_replace('#^https?://#i', '', $host), '/');
        if ($host !== '' && !FirmveraApiClient::validHost($host)) {
            $this->Input->setErrors(['workspace_host' => ['valid' => Language::_('FirmveraPlugin.!error.workspace_host', true)]]);
            return false;
        }
        $prefix = strtolower(trim((string)($vars['id_prefix'] ?? '')));
        if ($prefix !== '' && !preg_match('/^[a-z0-9_.:@-]{1,30}$/', $prefix)) {
            $this->Input->setErrors(['id_prefix' => ['valid' => Language::_('FirmveraPlugin.!error.id_prefix', true)]]);
            return false;
        }

        $this->setSetting($company_id, 'workspace_host', $host);
        if (trim((string)($vars['api_key'] ?? '')) !== '') {
            $this->setSetting($company_id, 'api_key', trim($vars['api_key']), true);
        }
        if ($prefix !== '') {
            $this->setSetting($company_id, 'id_prefix', $prefix);
        }
        $inv_prefix = trim((string)($vars['invoice_prefix'] ?? ''));
        if ($inv_prefix !== '' && !preg_match('/^[A-Za-z0-9_.\/#-]{1,20}$/', $inv_prefix)) {
            $this->Input->setErrors(['invoice_prefix' => ['valid' => Language::_('FirmveraPlugin.!error.invoice_prefix', true)]]);
            return false;
        }
        $this->setSetting($company_id, 'invoice_prefix', $inv_prefix);
        foreach (['sync_clients', 'sync_invoices', 'sync_payments', 'sync_services', 'sync_renewals', 'sync_timeline', 'debug_log'] as $key) {
            $this->setSetting($company_id, $key, !empty($vars[$key]) ? '1' : '0');
        }
        return true;
    }

    public function hasApiKey($company_id)
    {
        return $this->getSettings($company_id)['api_key'] !== '';
    }

    private function enabled($key)
    {
        return ($this->getSettings($this->company_id)[$key] ?? '0') === '1';
    }

    public function state($company_id, $key, $default = null)
    {
        $row = $this->Record->select(['setting_value'])->from('firmvera_settings')
            ->where('company_id', '=', (int)$company_id)
            ->where('setting_key', '=', '_' . $key)
            ->fetch();
        return $row ? $row->setting_value : $default;
    }

    public function setState($company_id, $key, $value)
    {
        $this->Record->duplicate('setting_value', '=', (string)$value)
            ->insert('firmvera_settings', [
                'company_id' => (int)$company_id,
                'setting_key' => '_' . $key,
                'setting_value' => (string)$value,
                'encrypted' => 0,
            ]);
    }

    public function api($company_id)
    {
        $s = $this->getSettings($company_id);
        return new FirmveraApiClient($s['workspace_host'], $s['api_key']);
    }

    private function useCompany($company_id)
    {
        $this->company_id = (int)$company_id;
        $this->prefix = $this->getSettings($this->company_id)['id_prefix'];
        $this->api = $this->api($this->company_id);
    }

    // =================================================================== queue

    public function add($company_id, $entity, $key, $delay = 0)
    {
        $key = (string)$key;
        if (!isset(self::PRIORITY[$entity]) || $key === '' || $key === '0') {
            return;
        }
        $now = time();
        try {
            $row = $this->Record->select(['id', 'status'])->from('firmvera_queue')
                ->where('company_id', '=', (int)$company_id)
                ->where('entity', '=', $entity)
                ->where('local_key', '=', $key)
                ->fetch();
            if ($row) {
                if ($row->status === 'failed') {
                    $this->Record->where('id', '=', $row->id)->update('firmvera_queue', [
                        'status' => 'pending', 'attempts' => 0, 'available_at' => $now + $delay, 'updated_at' => $now,
                    ]);
                }
                return;
            }
            $this->Record->insert('firmvera_queue', [
                'company_id' => (int)$company_id,
                'entity' => $entity,
                'local_key' => $key,
                'priority' => self::PRIORITY[$entity],
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => $now + $delay,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (Throwable $e) {
            $this->log($company_id, 'error', 'Could not queue ' . $entity . ' #' . $key . ': ' . $e->getMessage());
        }
    }

    public function counts($company_id)
    {
        $rows = $this->Record->select(['status', 'COUNT(*) AS n'], false)->from('firmvera_queue')
            ->where('company_id', '=', (int)$company_id)
            ->group('status')
            ->fetchAll();
        $out = ['pending' => 0, 'failed' => 0, 'needs_link' => 0];
        foreach ($rows as $r) {
            $out[$r->status] = (int)$r->n;
        }
        return $out;
    }

    public function syncedCount($company_id)
    {
        return (int)$this->Record->select()->from('firmvera_map')
            ->where('company_id', '=', (int)$company_id)->numResults();
    }

    /**
     * Send queued work for one company.
     *
     * @return array writes, done, failed, paused
     */
    public function run($company_id, $max_writes = 25, $throttle = false, $max_seconds = 50)
    {
        $company_id = (int)$company_id;
        $summary = ['writes' => 0, 'done' => 0, 'failed' => 0, 'paused' => false];
        $this->useCompany($company_id);

        if (!$this->api->isConfigured()) {
            return $summary;
        }

        $this->scan($company_id);

        if ((int)$this->state($company_id, 'pause_until', 0) > time()) {
            $summary['paused'] = true;
            return $summary;
        }
        if ((int)$this->state($company_id, 'lock', 0) > time() - 600) {
            return $summary;
        }
        $this->setState($company_id, 'lock', time());

        $started = time();
        try {
            while ($summary['writes'] < $max_writes && (time() - $started) < $max_seconds) {
                $row = $this->Record->select()->from('firmvera_queue')
                    ->where('company_id', '=', $company_id)
                    ->where('status', '=', 'pending')
                    ->where('available_at', '<=', time())
                    ->order(['priority' => 'asc', 'id' => 'asc'])
                    ->fetch();
                if (!$row) {
                    break;
                }

                $res = $this->runOne($row->entity, $row->local_key, $row->link_id);
                $summary['writes'] += $res['writes'];
                $now = time();

                switch ($res['result']) {
                    case 'done':
                    case 'skip':
                        $this->Record->from('firmvera_queue')->where('id', '=', $row->id)->delete();
                        $summary['done']++;
                        break;

                    case 'paused':
                        $wait = max(60, (int)$res['retryAfter']);
                        $this->setState($company_id, 'pause_until', $now + $wait);
                        $this->Record->where('id', '=', $row->id)->update('firmvera_queue', [
                            'available_at' => $now + $wait, 'updated_at' => $now,
                        ]);
                        $this->log($company_id, 'info', 'FirmVera rate limit reached. Pausing for ' . $wait . ' seconds.');
                        $summary['paused'] = true;
                        break 2;

                    case 'needs_link':
                        $this->Record->where('id', '=', $row->id)->update('firmvera_queue', [
                            'status' => 'needs_link', 'last_error' => $res['error'], 'updated_at' => $now,
                        ]);
                        $summary['failed']++;
                        break;

                    case 'retry':
                        $attempts = (int)$row->attempts + 1;
                        $failed = $attempts >= self::MAX_ATTEMPTS;
                        $this->Record->where('id', '=', $row->id)->update('firmvera_queue', [
                            'status' => $failed ? 'failed' : 'pending',
                            'attempts' => $attempts,
                            'last_error' => $res['error'],
                            'available_at' => $now + min(21600, 60 * (1 << min($attempts, 9))),
                            'updated_at' => $now,
                        ]);
                        if ($failed) {
                            $summary['failed']++;
                        }
                        break;

                    default:
                        $this->Record->where('id', '=', $row->id)->update('firmvera_queue', [
                            'status' => 'failed',
                            'attempts' => (int)$row->attempts + 1,
                            'last_error' => $res['error'],
                            'updated_at' => $now,
                        ]);
                        $summary['failed']++;
                }

                if ($throttle && $res['writes'] > 0) {
                    usleep(self::WRITE_GAP_US * $res['writes']);
                }
                $this->setState($company_id, 'lock', time());
            }
        } finally {
            $this->setState($company_id, 'lock', 0);
            $this->setState($company_id, 'last_run', time());
        }

        return $summary;
    }

    /** Called by the Blesta cron every 5 minutes. */
    public function cronRun($company_id)
    {
        $company_id = (int)$company_id;
        $this->useCompany($company_id);
        if (!$this->api->isConfigured()) {
            return;
        }

        // Once a day: refresh clients and services (unchanged ones are skipped
        // without an API call) and prune the log.
        $today = gmdate('Y-m-d');
        if ($this->state($company_id, 'last_daily') !== $today) {
            $this->setState($company_id, 'last_daily', $today);
            $this->backfill($company_id, 'clients');
            $this->backfill($company_id, 'services');
            $this->Record->from('firmvera_log')
                ->where('company_id', '=', $company_id)
                ->where('created_at', '<', time() - 30 * 86400)
                ->delete();
        }

        $this->run($company_id, 25, false, 50);
    }

    // ================================================================= queueing

    public function queueClient($client_id)
    {
        $company_id = $this->clientCompany($client_id);
        if (!$company_id || !$this->settingOn($company_id, 'sync_clients')) {
            return;
        }
        $this->add($company_id, 'company', $client_id);
        $contacts = $this->Record->select(['id'])->from('contacts')->where('client_id', '=', (int)$client_id)->fetchAll();
        foreach ($contacts as $c) {
            $this->add($company_id, 'contact', $c->id);
        }
    }

    public function queueContact($contact_id)
    {
        $contact = $this->Record->select(['client_id'])->from('contacts')->where('id', '=', (int)$contact_id)->fetch();
        if (!$contact) {
            return;
        }
        $company_id = $this->clientCompany($contact->client_id);
        if ($company_id && $this->settingOn($company_id, 'sync_clients')) {
            $this->add($company_id, 'contact', $contact_id);
        }
    }

    public function queueInvoice($invoice_id)
    {
        $inv = $this->Record->select(['client_id'])->from('invoices')->where('id', '=', (int)$invoice_id)->fetch();
        if (!$inv) {
            return;
        }
        $company_id = $this->clientCompany($inv->client_id);
        if ($company_id && $this->settingOn($company_id, 'sync_invoices')) {
            $this->add($company_id, 'invoice', $invoice_id);
        }
    }

    /** A payment was added or changed: queue what it pays, and refunds if it was reversed. */
    public function queueTransaction($transaction_id)
    {
        $tx = $this->Record->select(['client_id'])->from('transactions')->where('id', '=', (int)$transaction_id)->fetch();
        if (!$tx) {
            return;
        }
        $company_id = $this->clientCompany($tx->client_id);
        if (!$company_id || !$this->settingOn($company_id, 'sync_payments')) {
            return;
        }
        $applied = $this->Record->select(['invoice_id'])->from('transaction_applied')
            ->where('transaction_id', '=', (int)$transaction_id)->fetchAll();
        foreach ($applied as $a) {
            $this->add($company_id, 'payment', (int)$transaction_id . '-' . (int)$a->invoice_id);
        }
        $paid = $this->Record->select(['local_key'])->from('firmvera_map')
            ->where('company_id', '=', $company_id)
            ->where('entity', '=', 'payment')
            ->like('local_key', (int)$transaction_id . '-%')
            ->fetchAll();
        foreach ($paid as $p) {
            $this->add($company_id, 'refund', $p->local_key);
        }
    }

    public function queueService($service_id)
    {
        $svc = $this->Record->select(['client_id'])->from('services')->where('id', '=', (int)$service_id)->fetch();
        if (!$svc) {
            return;
        }
        $company_id = $this->clientCompany($svc->client_id);
        if (!$company_id) {
            return;
        }
        if ($this->settingOn($company_id, 'sync_services')) {
            $this->add($company_id, 'service', $service_id);
        }
        if ($this->settingOn($company_id, 'sync_renewals')) {
            $this->add($company_id, 'renewal', $service_id);
        }
    }

    private function settingOn($company_id, $key)
    {
        return ($this->getSettings($company_id)[$key] ?? '0') === '1'
            && $this->getSettings($company_id)['workspace_host'] !== '';
    }

    /**
     * Pick up changes no event reported: new invoices, payments applied to
     * invoices already in FirmVera, reversed payments, voided invoices, and new
     * tickets and orders. Only looks at records from the start date or already
     * sent, so it never starts an unwanted backfill. Records already in the queue
     * are left alone: one that FirmVera rejected stays failed until it changes in
     * Blesta or staff click Retry.
     */
    public function scan($company_id)
    {
        $company_id = (int)$company_id;
        $s = $this->getSettings($company_id);
        try {
            if ($s['sync_invoices'] === '1') {
                $start = $this->state($company_id, 'start_date', gmdate('Y-m-d H:i:s'));
                $rows = $this->Record->query(
                    "SELECT i.id FROM invoices i
                     INNER JOIN clients c ON c.id = i.client_id
                     INNER JOIN client_groups g ON g.id = c.client_group_id
                     LEFT JOIN firmvera_map m ON m.company_id = ? AND m.entity = 'invoice' AND m.local_key = i.id
                     LEFT JOIN firmvera_queue q ON q.company_id = ? AND q.entity = 'invoice' AND q.local_key = i.id
                     WHERE g.company_id = ? AND i.status = 'active' AND i.date_billed >= ? AND m.id IS NULL AND q.id IS NULL
                     LIMIT 500",
                    $company_id, $company_id, $company_id, $start
                )->fetchAll();
                foreach ($rows as $r) {
                    $this->add($company_id, 'invoice', $r->id);
                }

                // Voided after being sent
                $rows = $this->Record->query(
                    "SELECT i.id FROM invoices i
                     INNER JOIN firmvera_map m ON m.company_id = ? AND m.entity = 'invoice' AND m.local_key = i.id
                     LEFT JOIN firmvera_queue q ON q.company_id = ? AND q.entity = 'invoice' AND q.local_key = i.id
                     WHERE i.status = 'void' AND m.remote_state = 'issued' AND q.id IS NULL",
                    $company_id, $company_id
                )->fetchAll();
                foreach ($rows as $r) {
                    $this->add($company_id, 'invoice', $r->id);
                }
            }

            if ($s['sync_invoices'] === '1' && $s['sync_payments'] === '1') {
                // Payments and credit applied to invoices already in FirmVera
                $rows = $this->Record->query(
                    "SELECT a.transaction_id, a.invoice_id FROM transaction_applied a
                     INNER JOIN transactions t ON t.id = a.transaction_id AND t.status = 'approved'
                     INNER JOIN firmvera_map inv ON inv.company_id = ? AND inv.entity = 'invoice'
                        AND inv.local_key = a.invoice_id AND inv.remote_state = 'issued'
                     LEFT JOIN firmvera_map p ON p.company_id = ? AND p.entity = 'payment'
                        AND p.local_key = CONCAT(a.transaction_id, '-', a.invoice_id)
                     LEFT JOIN firmvera_queue q ON q.company_id = ? AND q.entity = 'payment' AND q.local_key = CONCAT(a.transaction_id, '-', a.invoice_id)
                     WHERE p.id IS NULL AND q.id IS NULL
                     LIMIT 500",
                    $company_id, $company_id, $company_id
                )->fetchAll();
                foreach ($rows as $r) {
                    $this->add($company_id, 'payment', $r->transaction_id . '-' . $r->invoice_id);
                }

                // Payments reversed after being sent
                $rows = $this->Record->query(
                    "SELECT p.local_key FROM firmvera_map p
                     INNER JOIN transactions t ON t.id = SUBSTRING_INDEX(p.local_key, '-', 1)
                     LEFT JOIN firmvera_map r ON r.company_id = p.company_id AND r.entity = 'refund' AND r.local_key = p.local_key
                     LEFT JOIN firmvera_queue q ON q.company_id = ? AND q.entity = 'refund' AND q.local_key = p.local_key
                     WHERE p.company_id = ? AND p.entity = 'payment' AND r.id IS NULL AND q.id IS NULL
                        AND t.status IN ('refunded', 'void', 'returned')",
                    $company_id, $company_id
                )->fetchAll();
                foreach ($rows as $r) {
                    $this->add($company_id, 'refund', $r->local_key);
                }
            }

            if ($s['sync_timeline'] === '1') {
                $this->scanNew($company_id, 'support_tickets', 'last_ticket_id', 'event_ticket');
                $this->scanNew($company_id, 'orders', 'last_order_id', 'event_order');
            }
        } catch (Throwable $e) {
            $this->log($company_id, 'error', 'Scan for changes failed: ' . $e->getMessage());
        }
    }

    /** New rows in an optional plugin table (support tickets, orders). */
    private function scanNew($company_id, $table, $stateKey, $entity)
    {
        try {
            $max = $this->Record->query('SELECT MAX(id) AS m FROM `' . $table . '`')->fetch();
        } catch (Throwable $e) {
            return; // That plugin isn't installed
        }
        $max = $max ? (int)$max->m : 0;
        $last = $this->state($company_id, $stateKey);
        if ($last === null) {
            $this->setState($company_id, $stateKey, $max);
            return;
        }
        if ($max > (int)$last) {
            $rows = $this->Record->select(['id'])->from($table)
                ->where('id', '>', (int)$last)->order(['id' => 'asc'])->limit(200)->fetchAll();
            foreach ($rows as $r) {
                $this->add($company_id, $entity, $r->id);
                $last = max((int)$last, (int)$r->id);
            }
            $this->setState($company_id, $stateKey, $last);
        }
    }

    /**
     * Queue existing records once.
     *
     * @param string $type clients, services or invoices
     * @param string|null $since Y-m-d, invoices only
     * @return int number of records queued
     */
    public function backfill($company_id, $type, $since = null)
    {
        $company_id = (int)$company_id;
        $s = $this->getSettings($company_id);
        $n = 0;

        if ($type === 'clients' && $s['sync_clients'] === '1') {
            $rows = $this->Record->select(['clients.id'])->from('clients')
                ->innerJoin('client_groups', 'client_groups.id', '=', 'clients.client_group_id', false)
                ->where('client_groups.company_id', '=', $company_id)
                ->fetchAll();
            foreach ($rows as $r) {
                $this->add($company_id, 'company', $r->id);
                $n++;
            }
            $rows = $this->Record->select(['contacts.id'])->from('contacts')
                ->innerJoin('clients', 'clients.id', '=', 'contacts.client_id', false)
                ->innerJoin('client_groups', 'client_groups.id', '=', 'clients.client_group_id', false)
                ->where('client_groups.company_id', '=', $company_id)
                ->fetchAll();
            foreach ($rows as $r) {
                $this->add($company_id, 'contact', $r->id);
            }
        }

        if ($type === 'services') {
            $rows = $this->Record->select(['services.id'])->from('services')
                ->innerJoin('clients', 'clients.id', '=', 'services.client_id', false)
                ->innerJoin('client_groups', 'client_groups.id', '=', 'clients.client_group_id', false)
                ->where('client_groups.company_id', '=', $company_id)
                ->where('services.status', 'in', ['active', 'suspended'])
                ->fetchAll();
            // Plus anything sent before that has closed since
            $closed = $this->Record->select(['local_key' => 'id'])->from('firmvera_map')
                ->where('company_id', '=', $company_id)->where('entity', '=', 'service')->fetchAll();
            foreach (array_merge($rows, $closed) as $r) {
                if ($s['sync_services'] === '1') {
                    $this->add($company_id, 'service', $r->id);
                }
                if ($s['sync_renewals'] === '1') {
                    $this->add($company_id, 'renewal', $r->id);
                }
                $n++;
            }
        }

        if ($type === 'invoices' && $s['sync_invoices'] === '1') {
            $since = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$since) ? $since : '1970-01-01';
            $rows = $this->Record->select(['invoices.id'])->from('invoices')
                ->innerJoin('clients', 'clients.id', '=', 'invoices.client_id', false)
                ->innerJoin('client_groups', 'client_groups.id', '=', 'clients.client_group_id', false)
                ->where('client_groups.company_id', '=', $company_id)
                ->where('invoices.status', '=', 'active')
                ->where('invoices.date_billed', '>=', $since . ' 00:00:00')
                ->order(['invoices.id' => 'asc'])
                ->fetchAll();
            foreach ($rows as $r) {
                $this->add($company_id, 'invoice', $r->id);
                $n++;
            }
        }

        return $n;
    }

    // ======================================================= admin page helpers

    public function attention($company_id)
    {
        return $this->Record->select()->from('firmvera_queue')
            ->where('company_id', '=', (int)$company_id)
            ->where('status', 'in', ['failed', 'needs_link'])
            ->order(['updated_at' => 'desc'])->limit(100)->fetchAll();
    }

    public function logs($company_id, $limit = 100)
    {
        return $this->Record->select()->from('firmvera_log')
            ->where('company_id', '=', (int)$company_id)
            ->order(['id' => 'desc'])->limit((int)$limit)->fetchAll();
    }

    public function retryAll($company_id)
    {
        $this->Record->where('company_id', '=', (int)$company_id)->where('status', '=', 'failed')
            ->update('firmvera_queue', ['status' => 'pending', 'attempts' => 0, 'available_at' => time(), 'updated_at' => time()]);
    }

    public function retryItem($company_id, $id)
    {
        $this->Record->where('company_id', '=', (int)$company_id)->where('id', '=', (int)$id)
            ->update('firmvera_queue', ['status' => 'pending', 'attempts' => 0, 'available_at' => time(), 'updated_at' => time()]);
    }

    public function removeItem($company_id, $id)
    {
        $this->Record->from('firmvera_queue')->where('company_id', '=', (int)$company_id)->where('id', '=', (int)$id)->delete();
    }

    public function linkItem($company_id, $id, $link_id)
    {
        $link_id = trim((string)$link_id);
        if (!preg_match('/^(?!\.{1,2}$)[A-Za-z0-9_.:@-]{1,80}$/', $link_id)) {
            $this->Input->setErrors(['link_id' => ['valid' => Language::_('FirmveraPlugin.!error.link_id', true)]]);
            return false;
        }
        $this->Record->where('company_id', '=', (int)$company_id)->where('id', '=', (int)$id)
            ->update('firmvera_queue', [
                'status' => 'pending', 'link_id' => $link_id, 'attempts' => 0, 'available_at' => time(), 'updated_at' => time(),
            ]);
        // Records that were waiting on this one can go straight away
        $this->Record->where('company_id', '=', (int)$company_id)->where('status', '=', 'pending')
            ->update('firmvera_queue', ['attempts' => 0, 'available_at' => time()]);
        return true;
    }

    public function log($company_id, $level, $message, $entity = null, $key = null)
    {
        if ($level === 'debug' && ($this->getSettings($company_id)['debug_log'] ?? '0') !== '1') {
            return;
        }
        try {
            $this->Record->insert('firmvera_log', [
                'company_id' => (int)$company_id,
                'level' => $level,
                'entity' => $entity,
                'local_key' => $key === null ? null : (string)$key,
                'message' => mb_substr((string)$message, 0, 4000),
                'created_at' => time(),
            ]);
        } catch (Throwable $e) {
            // Logging must never break a page or the cron
        }
    }

    // ================================================================ records

    /**
     * @return array result (done, skip, retry, failed, needs_link, paused), writes, error, retryAfter
     */
    private function runOne($entity, $key, $link_id = null)
    {
        $this->writes = 0;
        try {
            switch ($entity) {
                case 'company':
                    $r = $this->company((int)$key, $link_id);
                    break;
                case 'contact':
                    $r = $this->contact((int)$key, $link_id);
                    break;
                case 'invoice':
                    $r = $this->invoice((int)$key);
                    break;
                case 'payment':
                    $r = $this->payment($key);
                    break;
                case 'refund':
                    $r = $this->refund($key);
                    break;
                case 'service':
                    $r = $this->service((int)$key);
                    break;
                case 'renewal':
                    $r = $this->renewal((int)$key);
                    break;
                case 'event_ticket':
                    $r = $this->ticketEvent((int)$key);
                    break;
                case 'event_order':
                    $r = $this->orderEvent((int)$key);
                    break;
                default:
                    $r = $this->res('skip');
            }
        } catch (Throwable $e) {
            $this->log($this->company_id, 'error', 'Internal error: ' . $e->getMessage(), $entity, $key);
            $r = $this->res('retry', 'Internal error: ' . $e->getMessage());
        }
        $r['writes'] = $this->writes;
        return $r;
    }

    private function clientRow($client_id)
    {
        $client = $this->Record->select(['clients.*', 'client_groups.company_id'])->from('clients')
            ->innerJoin('client_groups', 'client_groups.id', '=', 'clients.client_group_id', false)
            ->where('clients.id', '=', (int)$client_id)
            ->fetch();
        if (!$client || (int)$client->company_id !== $this->company_id) {
            return null; // Belongs to another company
        }
        return $client;
    }

    private function primaryContact($client_id)
    {
        return $this->Record->select()->from('contacts')
            ->where('client_id', '=', (int)$client_id)
            ->where('contact_type', '=', 'primary')
            ->fetch();
    }

    private function phone($contact_id)
    {
        $row = $this->Record->select(['number'])->from('contact_numbers')
            ->where('contact_id', '=', (int)$contact_id)
            ->where('type', '=', 'phone')
            ->fetch();
        return $row ? $this->nullIfEmpty($this->cut($row->number, 50)) : null;
    }

    private function company($client_id, $link_id = null)
    {
        $client = $this->clientRow($client_id);
        $contact = $client ? $this->primaryContact($client_id) : null;
        if (!$client || !$contact) {
            return $this->res('skip');
        }

        $person = trim($contact->first_name . ' ' . $contact->last_name);
        $name = trim((string)$contact->company) !== '' ? trim($contact->company) : $person;
        if (mb_strlen($name) < 2) {
            $name = 'Client ' . $client_id;
        }
        $body = [
            'name' => $this->cut($name, 160),
            'legalName' => trim((string)$contact->company) !== '' ? $this->cut($contact->company, 160) : null,
            'email' => $this->email($contact->email, 200),
            'phone' => $this->phone($contact->id),
            'status' => 'customer',
        ];
        if ($link_id) {
            $body['linkId'] = $link_id;
        }
        return $this->send('companies', 'company', $client_id, $this->ext('client', $client_id), $body);
    }

    private function contact($contact_id, $link_id = null)
    {
        $c = $this->Record->select()->from('contacts')->where('id', '=', (int)$contact_id)->fetch();
        if (!$c || trim((string)$c->first_name) === '' || !$this->clientRow($c->client_id)) {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($c->client_id);
        if ($dep !== true) {
            return $dep;
        }
        $body = [
            'companyExternalId' => $this->ext('client', $c->client_id),
            'firstName' => $this->cut($c->first_name, 80),
            'lastName' => $this->nullIfEmpty($this->cut($c->last_name, 80)),
            'title' => $this->nullIfEmpty($this->cut($c->title ?? '', 120)),
            'email' => $this->email($c->email, 200),
            'workPhone' => $this->phone($c->id),
        ];
        if ($body['title'] === null) {
            unset($body['title']);
        }
        if ($link_id) {
            $body['linkId'] = $link_id;
        }
        return $this->send('contacts', 'contact', $contact_id, $this->ext('contact', $contact_id), $body);
    }

    private function invoice($invoice_id)
    {
        if (!isset($this->Invoices)) {
            Loader::loadModels($this, ['Invoices']);
        }
        $inv = $this->Invoices->get((int)$invoice_id);
        if (!$inv || !$this->clientRow($inv->client_id)) {
            return $this->res('skip');
        }
        $map = $this->map('invoice', $invoice_id);

        if ($inv->status === 'void') {
            if (!$map || $map->remote_state !== 'issued') {
                return $this->res('skip');
            }
            $r = $this->call('invoices', $map->external_id, ['status' => 'cancelled']);
            if ($r['ok']) {
                $this->saveMap('invoice', $invoice_id, $map->external_id, $map->remote_id, 'cancelled', $map->payload_hash, $map->amount_cents);
                $this->log($this->company_id, 'debug', 'Cancelled invoices/' . $map->external_id, 'invoice', $invoice_id);
                return $this->res('done');
            }
            return $this->fromError($r, 'invoice', $invoice_id);
        }

        // Drafts and pro forma invoices are sent once they become real invoices
        if ($inv->status !== 'active') {
            return $this->res('skip');
        }
        if ($map && $map->remote_state === 'issued') {
            $this->queuePaymentsFor($invoice_id);
            return $this->res('skip');
        }

        $dep = $this->ensureCompany($inv->client_id);
        if ($dep !== true) {
            return $dep;
        }

        $currency = $this->currencyCode($inv->currency);
        $raw = [];
        foreach ((array)($inv->line_items ?? []) as $line) {
            $qty = (float)($line->qty ?? 1);
            $desc = (string)($line->description ?? '');
            if (abs($qty - 1) > 0.0001) {
                $desc .= ' (x' . rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.') . ')';
            }
            $raw[] = ['description' => $desc, 'cents' => $this->cents((float)$line->amount * $qty, $currency)];
        }
        $lines = $this->foldDiscounts($raw);
        if ($lines === null) {
            return $this->res('failed', 'Invoice lines add up to less than zero, so FirmVera cannot accept them.');
        }

        $subtotal = 0;
        foreach ($lines as $l) {
            $subtotal += $l['unitPriceCents'];
        }
        $total = $this->cents($inv->total, $currency);
        $tax = max(0, $total - $subtotal);
        $bps = ($tax > 0 && $subtotal > 0) ? (int)min(10000, round($tax / $subtotal * 10000)) : 0;

        $issued = $this->ts($inv->date_billed);
        $body = [
            'status' => 'issued',
            'companyExternalId' => $this->ext('client', $inv->client_id),
            'number' => $this->cut($this->getSettings($this->company_id)['invoice_prefix'] . (string)($inv->id_code ?? $inv->id), 80),
            'currency' => $currency,
            'issuedAt' => $issued ? min($issued, time()) : time(),
            'dueDate' => $this->ts($inv->date_due),
            'recipientEmail' => $this->clientEmail($inv->client_id),
            'notes' => $this->nullIfEmpty($this->cut($inv->note_public ?? '', 2000)),
            'taxRateBps' => $bps,
            'lines' => $lines,
        ];

        $ext = $this->ext('invoice', $invoice_id);
        $r = $this->call('invoices', $ext, $body);
        if (!$r['ok']) {
            return $this->fromError($r, 'invoice', $invoice_id);
        }
        $data = $this->data($r);
        $remote_total = isset($data['totalCents']) ? (int)$data['totalCents'] : $total;
        $this->saveMap('invoice', $invoice_id, $ext, $data['id'] ?? null, 'issued', self::hash($body), $remote_total);
        $this->log($this->company_id, 'debug', 'Created invoices/' . $ext . ' (total ' . $remote_total . ')', 'invoice', $invoice_id);
        if (abs($remote_total - $total) > 1) {
            $this->log($this->company_id, 'info', 'Invoice total differs: Blesta ' . $total . ', FirmVera ' . $remote_total
                . ' (minor units). Usually a tax rounding difference.', 'invoice', $invoice_id);
        }
        $this->queuePaymentsFor($invoice_id);
        return $this->res('done');
    }

    private function queuePaymentsFor($invoice_id)
    {
        if (!$this->enabled('sync_payments')) {
            return;
        }
        $rows = $this->Record->select(['transaction_applied.transaction_id'])->from('transaction_applied')
            ->innerJoin('transactions', 'transactions.id', '=', 'transaction_applied.transaction_id', false)
            ->where('transaction_applied.invoice_id', '=', (int)$invoice_id)
            ->where('transactions.status', '=', 'approved')
            ->fetchAll();
        foreach ($rows as $r) {
            $this->add($this->company_id, 'payment', (int)$r->transaction_id . '-' . (int)$invoice_id);
        }
    }

    /**
     * FirmVera lines can't be negative. Coupons and credits are negative lines, so
     * each one is taken off the item above it (or the largest items).
     */
    private function foldDiscounts(array $raw)
    {
        $lines = [];
        $negatives = [];
        foreach ($raw as $l) {
            if ($l['cents'] < 0) {
                $negatives[] = ['at' => count($lines) - 1, 'cents' => -$l['cents'], 'description' => $l['description']];
            } else {
                $lines[] = $l;
            }
        }
        foreach ($negatives as $neg) {
            $left = $neg['cents'];
            $order = $neg['at'] >= 0 ? [$neg['at']] : [];
            $byAmount = array_keys($lines);
            usort($byAmount, function ($a, $b) use ($lines) {
                return $lines[$b]['cents'] <=> $lines[$a]['cents'];
            });
            foreach ($byAmount as $i) {
                if (!in_array($i, $order, true)) {
                    $order[] = $i;
                }
            }
            foreach ($order as $i) {
                if ($left <= 0) {
                    break;
                }
                $take = min($left, $lines[$i]['cents']);
                if ($take <= 0) {
                    continue;
                }
                $lines[$i]['cents'] -= $take;
                $left -= $take;
                $label = trim(preg_replace('/\s+/', ' ', $neg['description']));
                $lines[$i]['description'] .= ' (less ' . ($label !== '' ? $label : 'discount') . ')';
            }
            if ($left > 0) {
                return null;
            }
        }
        if (!$lines) {
            $lines[] = ['description' => 'Invoice total', 'cents' => 0];
        }
        if (count($lines) > 100) {
            $extra = array_splice($lines, 99);
            $sum = 0;
            foreach ($extra as $e) {
                $sum += $e['cents'];
            }
            $lines[] = ['description' => count($extra) . ' more items', 'cents' => $sum];
        }
        $out = [];
        foreach ($lines as $l) {
            $desc = trim(preg_replace('/\s+/', ' ', strip_tags((string)$l['description'])));
            $out[] = [
                'description' => $this->cut($desc !== '' ? $desc : 'Item', 500),
                'quantity' => 1,
                'unitPriceCents' => max(0, min(100000000, (int)$l['cents'])),
            ];
        }
        return $out;
    }

    /** One payment per transaction and invoice it was applied to (local key "transactionId-invoiceId"). */
    private function payment($key)
    {
        if ($this->map('payment', $key)) {
            return $this->res('skip');
        }
        list($tx_id, $invoice_id) = array_map('intval', array_pad(explode('-', (string)$key, 2), 2, 0));
        $row = $this->Record->select([
                'transaction_applied.amount' => 'applied',
                'transaction_applied.date' => 'applied_date',
                'transactions.*',
            ])
            ->from('transaction_applied')
            ->innerJoin('transactions', 'transactions.id', '=', 'transaction_applied.transaction_id', false)
            ->where('transaction_applied.transaction_id', '=', $tx_id)
            ->where('transaction_applied.invoice_id', '=', $invoice_id)
            ->fetch();
        if (!$row || $row->status !== 'approved' || (float)$row->applied <= 0 || !$this->clientRow($row->client_id)) {
            return $this->res('skip');
        }
        $dep = $this->ensureInvoice($invoice_id);
        if ($dep !== true) {
            return $dep;
        }
        $inv = $this->Record->select(['currency'])->from('invoices')->where('id', '=', $invoice_id)->fetch();
        $currency = $this->currencyCode($inv->currency);
        $amount = $this->cents($row->applied, $currency);
        $remaining = $this->remaining($invoice_id);
        if ($remaining <= 0) {
            $this->log($this->company_id, 'info', 'Payment not sent: the FirmVera invoice is already fully paid.', 'payment', $key);
            return $this->res('skip');
        }
        if ($amount > $remaining) {
            $amount = $remaining;
        }

        $ref = $this->prefix . '-tx-' . $tx_id . '-' . $invoice_id;
        if (trim((string)$row->transaction_id) !== '') {
            $ref .= ':' . preg_replace('/\s+/', '', $row->transaction_id);
        }
        $settled = $this->ts($row->applied_date) ?: ($this->ts($row->date_added) ?: time());
        $ext = $this->ext('payment', $tx_id . '-' . $invoice_id);
        $body = [
            'invoiceExternalId' => $this->ext('invoice', $invoice_id),
            'status' => 'settled',
            'transactionReference' => $this->cut($ref, 160),
            'settledAt' => min($settled, time()),
            'amountCents' => $amount,
            'currency' => $currency,
        ];
        $r = $this->call('payments', $ext, $body);
        if (!$r['ok']) {
            return $this->fromError($r, 'payment', $key);
        }
        $data = $this->data($r);
        $this->saveMap('payment', $key, $ext, $data['id'] ?? null, 'settled', null, $amount, (string)$invoice_id);
        $this->log($this->company_id, 'debug', 'Recorded payments/' . $ext . ' (' . $amount . ')', 'payment', $key);
        return $this->res('done');
    }

    /** A payment that was refunded, voided or returned in Blesta, for the amount that was sent. */
    private function refund($key)
    {
        if ($this->map('refund', $key)) {
            return $this->res('skip');
        }
        $payment = $this->map('payment', $key);
        if (!$payment) {
            return $this->res('skip');
        }
        list($tx_id, $invoice_id) = array_map('intval', array_pad(explode('-', (string)$key, 2), 2, 0));
        $tx = $this->Record->select()->from('transactions')->where('id', '=', $tx_id)->fetch();
        if (!$tx || !in_array($tx->status, ['refunded', 'void', 'returned'], true)) {
            return $this->res('skip');
        }
        $inv = $this->Record->select(['currency'])->from('invoices')->where('id', '=', $invoice_id)->fetch();
        $currency = $this->currencyCode($inv ? $inv->currency : $tx->currency);
        $ext = $this->ext('refund', $tx_id . '-' . $invoice_id);
        $body = [
            'invoiceExternalId' => $this->ext('invoice', $invoice_id),
            'paymentExternalId' => $payment->external_id,
            'status' => 'settled',
            'transactionReference' => $this->cut($this->prefix . '-' . $tx->status . '-' . $tx_id . '-' . $invoice_id, 160),
            'settledAt' => time(),
            'amountCents' => (int)$payment->amount_cents,
            'currency' => $currency,
            'reason' => 'Payment ' . $tx->status . ' in Blesta',
        ];
        $r = $this->call('refunds', $ext, $body);
        if (!$r['ok']) {
            return $this->fromError($r, 'refund', $key);
        }
        $data = $this->data($r);
        $this->saveMap('refund', $key, $ext, $data['id'] ?? null, 'settled', null, (int)$payment->amount_cents, (string)$invoice_id);
        $this->log($this->company_id, 'debug', 'Recorded refunds/' . $ext . ' (' . (int)$payment->amount_cents . ')', 'refund', $key);
        return $this->res('done');
    }

    private function serviceRow($service_id)
    {
        $s = $this->Record->select([
                'services.*',
                'pricings.term', 'pricings.period', 'pricings.price', 'pricings.price_renews', 'pricings.currency' => 'pricing_currency',
                'package_pricing.package_id',
                'modules.class' => 'module_class',
            ])
            ->from('services')
            ->leftJoin('pricings', 'pricings.id', '=', 'services.pricing_id', false)
            ->leftJoin('package_pricing', 'package_pricing.pricing_id', '=', 'services.pricing_id', false)
            ->leftJoin('packages', 'packages.id', '=', 'package_pricing.package_id', false)
            ->leftJoin('modules', 'modules.id', '=', 'packages.module_id', false)
            ->where('services.id', '=', (int)$service_id)
            ->fetch();
        if (!$s || !$this->clientRow($s->client_id)) {
            return null;
        }
        $name = $this->Record->select(['name'])->from('package_names')
            ->where('package_id', '=', (int)$s->package_id)
            ->order(['lang' => 'asc'])
            ->fetch();
        $s->package_name = $name ? $name->name : 'Service ' . $s->id;

        // The service label (usually the domain), from the service's module fields
        $label = $this->Record->select(['value', 'encrypted'])->from('service_fields')
            ->where('service_id', '=', (int)$service_id)
            ->where('key', 'in', ['domain', 'cpanel_domain', 'direct_admin_domain', 'plesk_domain', 'hostname'])
            ->fetch();
        $s->label = ($label && !$label->encrypted) ? (string)$label->value : '';
        return $s;
    }

    private function serviceName($s)
    {
        return $s->label !== '' ? $s->package_name . ' - ' . $s->label : $s->package_name;
    }

    /** Price per month, in minor units. Renewal price is used when the package has one. */
    private function monthlyCents($s, $currency)
    {
        $term = max(1, (int)$s->term);
        $price = ($s->override_price !== null && $s->override_price !== '')
            ? (float)$s->override_price
            : (($s->price_renews !== null && $s->price_renews !== '') ? (float)$s->price_renews : (float)$s->price);
        $price *= max(1, (float)$s->qty);
        switch ($s->period) {
            case 'day':
                $months = $term * 12 / 365;
                break;
            case 'week':
                $months = $term * 12 / 52;
                break;
            case 'month':
                $months = $term;
                break;
            case 'year':
                $months = $term * 12;
                break;
            default:
                return 0; // one time
        }
        return (int)round($this->cents($price, $currency) / $months);
    }

    private function serviceCurrency($s)
    {
        return $this->currencyCode($s->override_currency ?: $s->pricing_currency);
    }

    private function service($service_id)
    {
        $s = $this->serviceRow($service_id);
        if (!$s) {
            return $this->res('skip');
        }
        $map = $this->map('service', $service_id);
        $statuses = ['active' => 'active', 'suspended' => 'paused', 'canceled' => 'cancelled'];
        $status = $statuses[$s->status] ?? null;
        if ($status === null || ($status === 'cancelled' && !$map)) {
            return $this->res('skip'); // pending or in review, or closed before it was ever sent
        }
        $dep = $this->ensureCompany($s->client_id);
        if ($dep !== true) {
            return $dep;
        }
        $currency = $this->serviceCurrency($s);
        $qty = max(1, (int)$s->qty);
        $class = strtolower((string)$s->module_class);
        if (preg_match('/proxmox|solusvm|virtualizor|virtfusion|vps|dedicated|server/', $class)) {
            $category = 'server';
        } elseif (stripos($s->package_name, 'reseller') !== false) {
            $category = 'reseller_hosting';
        } elseif (preg_match('/cpanel|direct_?admin|plesk|interworx|cyberpanel|hestia|webuzo|ispconfig/', $class)) {
            $category = 'hosting';
        } else {
            $category = 'managed_service';
        }
        $body = [
            'companyExternalId' => $this->ext('client', $s->client_id),
            'name' => $this->cut($this->serviceName($s), 180),
            'category' => $category,
            'currency' => $currency,
            'quantity' => min(100000, $qty),
            'unitPriceCents' => (int)round($this->monthlyCents($s, $currency) / $qty),
            'status' => $status,
            'startedAt' => $this->ts($s->date_added),
            'endedAt' => $status === 'cancelled' ? ($this->ts($s->date_canceled) ?: time()) : null,
        ];
        return $this->send('services', 'service', $service_id, $this->ext('service', $service_id), $body);
    }

    private function renewal($service_id)
    {
        $s = $this->serviceRow($service_id);
        if (!$s || $s->period === 'onetime' || !$this->ts($s->date_renews)) {
            return $this->res('skip');
        }
        $map = $this->map('renewal', $service_id);
        $closed = $s->status === 'canceled';
        if (!in_array($s->status, ['active', 'suspended'], true) && !($closed && $map)) {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($s->client_id);
        if ($dep !== true) {
            return $dep;
        }
        $currency = $this->serviceCurrency($s);
        $body = [
            'companyExternalId' => $this->ext('client', $s->client_id),
            'contractName' => $this->cut($this->serviceName($s), 180),
            'renewalDate' => $this->ts($s->date_renews),
            'currency' => $currency,
            'currentMrrCents' => $this->monthlyCents($s, $currency),
        ];
        if ($closed) {
            $body['stage'] = 'cancelled';
        }
        return $this->send('renewals', 'renewal', $service_id, $this->ext('renewal', $service_id), $body);
    }

    private function ticketEvent($ticket_id)
    {
        if ($this->map('event_ticket', $ticket_id)) {
            return $this->res('skip');
        }
        $t = $this->Record->select()->from('support_tickets')->where('id', '=', (int)$ticket_id)->fetch();
        if (!$t || empty($t->client_id) || !$this->clientRow($t->client_id)) {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($t->client_id);
        if ($dep !== true) {
            return $dep;
        }
        $body = [
            'companyExternalId' => $this->ext('client', $t->client_id),
            'eventType' => 'blesta.ticket_opened',
            'subject' => $this->cut('Ticket #' . $t->code . ' opened: ' . $t->summary, 200),
            'occurredAt' => min($this->ts($t->date_added) ?: time(), time()),
        ];
        return $this->send('timeline-events', 'event_ticket', $ticket_id, $this->ext('ticket', $ticket_id), $body);
    }

    private function orderEvent($order_id)
    {
        if ($this->map('event_order', $order_id)) {
            return $this->res('skip');
        }
        $o = $this->Record->select(['orders.*', 'invoices.client_id', 'invoices.total', 'invoices.currency'])
            ->from('orders')
            ->innerJoin('invoices', 'invoices.id', '=', 'orders.invoice_id', false)
            ->where('orders.id', '=', (int)$order_id)
            ->fetch();
        if (!$o || !$this->clientRow($o->client_id)) {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($o->client_id);
        if ($dep !== true) {
            return $dep;
        }
        $body = [
            'companyExternalId' => $this->ext('client', $o->client_id),
            'eventType' => 'blesta.order_placed',
            'subject' => $this->cut('Order #' . $o->order_number . ' placed (' . number_format((float)$o->total, 2) . ' ' . $o->currency . ')', 200),
            'occurredAt' => min($this->ts($o->date_added) ?: time(), time()),
        ];
        return $this->send('timeline-events', 'event_order', $order_id, $this->ext('order', $order_id), $body);
    }

    // ================================================================ helpers

    private function ensureCompany($client_id)
    {
        if ($this->map('company', $client_id)) {
            return true;
        }
        // Already waiting for the admin to link it: don't ask FirmVera again
        $waiting = $this->Record->select(['id'])->from('firmvera_queue')
            ->where('company_id', '=', $this->company_id)
            ->where('entity', '=', 'company')
            ->where('local_key', '=', (string)$client_id)
            ->where('status', '=', 'needs_link')
            ->fetch();
        if ($waiting) {
            return $this->res('retry', 'Waiting for client #' . $client_id . ' to be linked in FirmVera.');
        }
        $r = $this->company($client_id);
        if ($this->map('company', $client_id)) {
            return true;
        }
        if ($r['result'] === 'needs_link') {
            $this->add($this->company_id, 'company', $client_id);
            $this->Record->where('company_id', '=', $this->company_id)->where('entity', '=', 'company')
                ->where('local_key', '=', (string)$client_id)
                ->update('firmvera_queue', ['status' => 'needs_link', 'last_error' => $r['error'], 'updated_at' => time()]);
            return $this->res('retry', 'Waiting for client #' . $client_id . ' to be linked in FirmVera.');
        }
        return $r['result'] === 'skip' ? $this->res('skip') : $r;
    }

    private function ensureInvoice($invoice_id)
    {
        $map = $this->map('invoice', $invoice_id);
        if ($map && $map->remote_state === 'issued') {
            return true;
        }
        if ($map) {
            return $this->res('skip');
        }
        $r = $this->invoice($invoice_id);
        $map = $this->map('invoice', $invoice_id);
        if ($map && $map->remote_state === 'issued') {
            return true;
        }
        return $r['result'] === 'skip' ? $this->res('skip') : $r;
    }

    private function remaining($invoice_id)
    {
        $map = $this->map('invoice', $invoice_id);
        $total = $map ? (int)$map->amount_cents : 0;
        $paid = $this->Record->select(['SUM(amount_cents) AS paid'], false)->from('firmvera_map')
            ->where('company_id', '=', $this->company_id)
            ->where('entity', '=', 'payment')
            ->where('parent_key', '=', (string)$invoice_id)
            ->fetch();
        return $total - (int)($paid ? $paid->paid : 0);
    }

    private function send($resource, $entity, $key, $external_id, array $body)
    {
        $hash = self::hash($body);
        $map = $this->map($entity, $key);
        if ($map && $map->payload_hash === $hash) {
            return $this->res('skip');
        }
        $r = $this->call($resource, $external_id, $body);
        if (!$r['ok']) {
            return $this->fromError($r, $entity, $key);
        }
        $data = $this->data($r);
        $this->saveMap($entity, $key, $external_id, $data['id'] ?? ($map ? $map->remote_id : null), 'synced', $hash, 0);
        $this->log($this->company_id, 'debug', ($r['status'] === 201 ? 'Created ' : 'Updated ') . $resource . '/' . $external_id, $entity, $key);
        return $this->res('done');
    }

    private function call($resource, $external_id, array $body)
    {
        $this->writes++;
        return $this->api->sync($resource, $external_id, $body);
    }

    private function fromError(array $r, $entity, $key)
    {
        $msg = 'HTTP ' . $r['status'] . ': ' . $r['error'] . ($r['code'] !== '' ? ' (' . $r['code'] . ')' : '');
        if ($r['status'] === 429) {
            $out = $this->res('paused', $msg);
            $out['retryAfter'] = $r['retryAfter'];
            return $out;
        }
        if ($r['status'] === 409 && stripos($r['error'], 'bound to another external ID') !== false) {
            $this->log($this->company_id, 'error', 'That FirmVera record is already linked to a different record on this API key. ' . $msg, $entity, $key);
            return $this->res('needs_link', 'That FirmVera record is already linked to a different record on this API key. '
                . 'Use a separate FirmVera API key for each install, or link a different FirmVera record. ' . $msg);
        }
        if ($r['status'] === 409 && $entity === 'invoice' && stripos($r['error'], 'invoice number') !== false) {
            $this->log($this->company_id, 'error', $msg, $entity, $key);
            return $this->res('failed', 'Another invoice in FirmVera already uses this number. If another billing system '
                . 'also sends invoices to this workspace, set an invoice number prefix in Settings, then click Retry. ' . $msg);
        }
        if ($r['status'] === 409 && in_array($entity, ['company', 'contact'], true)) {
            $this->log($this->company_id, 'info', 'Possible match already in FirmVera. Link it on the FirmVera page. ' . $msg, $entity, $key);
            return $this->res('needs_link', 'FirmVera already has a matching record. Enter its FirmVera ID to link it, or remove it. ' . $msg);
        }
        $this->log($this->company_id, 'error', $msg, $entity, $key);
        if ($r['status'] === 0 || $r['status'] >= 500 || $r['status'] === 401 || $r['status'] === 403) {
            return $this->res('retry', $msg);
        }
        return $this->res('failed', $msg);
    }

    private function res($result, $error = '')
    {
        return ['result' => $result, 'writes' => 0, 'error' => $error, 'retryAfter' => 0];
    }

    private function data(array $r)
    {
        return (is_array($r['body']) && isset($r['body']['data']) && is_array($r['body']['data'])) ? $r['body']['data'] : [];
    }

    private function map($entity, $key)
    {
        return $this->Record->select()->from('firmvera_map')
            ->where('company_id', '=', $this->company_id)
            ->where('entity', '=', $entity)
            ->where('local_key', '=', (string)$key)
            ->fetch();
    }

    private function saveMap($entity, $key, $external_id, $remote_id, $state, $hash, $amount, $parent = null)
    {
        $fields = [
            'external_id' => $external_id,
            'remote_id' => $remote_id,
            'remote_state' => $state,
            'payload_hash' => $hash,
            'parent_key' => $parent,
            'amount_cents' => (int)$amount,
            'synced_at' => time(),
        ];
        $exists = $this->map($entity, $key);
        if ($exists) {
            $this->Record->where('id', '=', $exists->id)->update('firmvera_map', $fields);
        } else {
            $this->Record->insert('firmvera_map', $fields + [
                'company_id' => $this->company_id,
                'entity' => $entity,
                'local_key' => (string)$key,
            ]);
        }
    }

    private static function hash(array $body)
    {
        return substr(hash('sha256', (string)json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE)), 0, 40);
    }

    private function ext($type, $id)
    {
        return $this->prefix . '-' . $type . '-' . $id;
    }

    private function clientCompany($client_id)
    {
        $row = $this->Record->select(['client_groups.company_id'])->from('clients')
            ->innerJoin('client_groups', 'client_groups.id', '=', 'clients.client_group_id', false)
            ->where('clients.id', '=', (int)$client_id)
            ->fetch();
        return $row ? (int)$row->company_id : 0;
    }

    private function clientEmail($client_id)
    {
        $c = $this->primaryContact($client_id);
        return $c ? $this->email($c->email, 254) : null;
    }

    private function currencyCode($code)
    {
        $code = strtoupper(trim((string)$code));
        return preg_match('/^[A-Z]{3}$/', $code) ? $code : 'USD';
    }

    private function cents($amount, $currency)
    {
        $decimals = 2;
        if (in_array($currency, self::ZERO_DECIMAL, true)) {
            $decimals = 0;
        } elseif (in_array($currency, self::THREE_DECIMAL, true)) {
            $decimals = 3;
        }
        return (int)round((float)$amount * (10 ** $decimals));
    }

    /** Blesta stores dates in UTC. Empty and zero dates return null. */
    private function ts($date)
    {
        $date = trim((string)$date);
        if ($date === '' || strpos($date, '0000-00-00') === 0) {
            return null;
        }
        $t = strtotime($date . ' UTC');
        return ($t && $t > 0) ? $t : null;
    }

    private function email($value, $max)
    {
        $value = trim((string)$value);
        if ($value === '' || strlen($value) > $max || !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        return $value;
    }

    private function cut($value, $max)
    {
        $value = trim(html_entity_decode((string)$value, ENT_QUOTES, 'UTF-8'));
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }

    private function nullIfEmpty($value)
    {
        return ($value === null || $value === '') ? null : $value;
    }
}
