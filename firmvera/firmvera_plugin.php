<?php
/**
 * FirmVera for Blesta
 *
 * Keeps FirmVera (firmvera.com) up to date with Blesta: clients and contacts,
 * invoices, payments, refunds, services and renewals, through the FirmVera
 * Workspace Billing API.
 *
 * Built by K & K Web Services (https://knkws.com) for FirmVera.
 *
 * @package blesta
 * @subpackage blesta.plugins.firmvera
 * @copyright Copyright (c) 2026, K & K Web Services LLC
 * @license MIT
 */
class FirmveraPlugin extends Plugin
{
    public function __construct()
    {
        Language::loadLang('firmvera_plugin', null, dirname(__FILE__) . DS . 'language' . DS);
        $this->loadConfig(dirname(__FILE__) . DS . 'config.json');
    }

    public function install($plugin_id)
    {
        Loader::loadComponents($this, ['Input', 'Record']);

        try {
            $this->createTables();
        } catch (Exception $e) {
            $this->Input->setErrors(['db' => ['create' => $e->getMessage()]]);
            return;
        }

        $this->addCronTasks($this->getCronTasks());

        $this->safely(function () {
            $this->sync()->initCompany(Configure::get('Blesta.company_id'));
        });
    }

    public function upgrade($current_version, $plugin_id)
    {
        Loader::loadComponents($this, ['Input', 'Record']);
        try {
            $this->createTables();
        } catch (Exception $e) {
            $this->Input->setErrors(['db' => ['upgrade' => $e->getMessage()]]);
        }
    }

    public function uninstall($plugin_id, $last_instance)
    {
        Loader::loadComponents($this, ['Record']);
        Loader::loadModels($this, ['CronTasks']);

        $cron_tasks = $this->getCronTasks();
        foreach ($cron_tasks as $task) {
            $task_run = $this->CronTasks->getTaskRunByKey($task['key'], $task['dir'], false, $task['task_type']);
            if ($task_run) {
                $this->CronTasks->deleteTaskRun($task_run->task_run_id);
            }
        }

        $tables = ['firmvera_queue', 'firmvera_map', 'firmvera_log', 'firmvera_settings'];

        if (!$last_instance) {
            $company_id = (int)Configure::get('Blesta.company_id');
            foreach ($tables as $table) {
                $this->Record->from($table)->where('company_id', '=', $company_id)->delete();
            }
            return;
        }

        foreach ($cron_tasks as $task) {
            $cron_task = $this->CronTasks->getByKey($task['key'], $task['dir'], $task['task_type']);
            if ($cron_task) {
                $this->CronTasks->deleteTask($cron_task->id, $task['task_type'], $task['dir']);
            }
        }
        foreach ($tables as $table) {
            $this->Record->drop($table);
        }
    }

    private function createTables()
    {
        // Work waiting to be sent
        $this->Record
            ->setField('id', ['type' => 'int', 'size' => 10, 'unsigned' => true, 'auto_increment' => true])
            ->setField('company_id', ['type' => 'int', 'size' => 10, 'unsigned' => true])
            ->setField('entity', ['type' => 'varchar', 'size' => 32])
            ->setField('local_key', ['type' => 'varchar', 'size' => 64])
            ->setField('priority', ['type' => 'smallint', 'size' => 5, 'unsigned' => true, 'default' => 50])
            ->setField('status', ['type' => 'varchar', 'size' => 16, 'default' => 'pending'])
            ->setField('attempts', ['type' => 'smallint', 'size' => 5, 'unsigned' => true, 'default' => 0])
            ->setField('last_error', ['type' => 'text', 'is_null' => true, 'default' => null])
            ->setField('link_id', ['type' => 'varchar', 'size' => 80, 'is_null' => true, 'default' => null])
            ->setField('available_at', ['type' => 'int', 'size' => 10, 'unsigned' => true, 'default' => 0])
            ->setField('created_at', ['type' => 'int', 'size' => 10, 'unsigned' => true, 'default' => 0])
            ->setField('updated_at', ['type' => 'int', 'size' => 10, 'unsigned' => true, 'default' => 0])
            ->setKey(['id'], 'primary')
            ->setKey(['company_id', 'entity', 'local_key'], 'unique', 'fv_queue_item')
            ->setKey(['company_id', 'status', 'available_at', 'priority'], 'index', 'fv_queue_next')
            ->create('firmvera_queue', true);

        // What has been sent
        $this->Record
            ->setField('id', ['type' => 'int', 'size' => 10, 'unsigned' => true, 'auto_increment' => true])
            ->setField('company_id', ['type' => 'int', 'size' => 10, 'unsigned' => true])
            ->setField('entity', ['type' => 'varchar', 'size' => 32])
            ->setField('local_key', ['type' => 'varchar', 'size' => 64])
            ->setField('external_id', ['type' => 'varchar', 'size' => 128])
            ->setField('remote_id', ['type' => 'varchar', 'size' => 80, 'is_null' => true, 'default' => null])
            ->setField('remote_state', ['type' => 'varchar', 'size' => 32, 'is_null' => true, 'default' => null])
            ->setField('payload_hash', ['type' => 'char', 'size' => 40, 'is_null' => true, 'default' => null])
            ->setField('parent_key', ['type' => 'varchar', 'size' => 64, 'is_null' => true, 'default' => null])
            ->setField('amount_cents', ['type' => 'bigint', 'size' => 20, 'default' => 0])
            ->setField('synced_at', ['type' => 'int', 'size' => 10, 'unsigned' => true, 'default' => 0])
            ->setKey(['id'], 'primary')
            ->setKey(['company_id', 'entity', 'local_key'], 'unique', 'fv_map_item')
            ->setKey(['company_id', 'parent_key', 'entity'], 'index', 'fv_map_parent')
            ->create('firmvera_map', true);

        // Activity log
        $this->Record
            ->setField('id', ['type' => 'int', 'size' => 10, 'unsigned' => true, 'auto_increment' => true])
            ->setField('company_id', ['type' => 'int', 'size' => 10, 'unsigned' => true])
            ->setField('level', ['type' => 'varchar', 'size' => 8])
            ->setField('entity', ['type' => 'varchar', 'size' => 32, 'is_null' => true, 'default' => null])
            ->setField('local_key', ['type' => 'varchar', 'size' => 64, 'is_null' => true, 'default' => null])
            ->setField('message', ['type' => 'text'])
            ->setField('created_at', ['type' => 'int', 'size' => 10, 'unsigned' => true])
            ->setKey(['id'], 'primary')
            ->setKey(['company_id', 'created_at'], 'index', 'fv_log_time')
            ->create('firmvera_log', true);

        // Settings and runtime state, per company
        $this->Record
            ->setField('company_id', ['type' => 'int', 'size' => 10, 'unsigned' => true])
            ->setField('setting_key', ['type' => 'varchar', 'size' => 64])
            ->setField('setting_value', ['type' => 'text', 'is_null' => true, 'default' => null])
            ->setField('encrypted', ['type' => 'tinyint', 'size' => 1, 'unsigned' => true, 'default' => 0])
            ->setKey(['company_id', 'setting_key'], 'primary')
            ->create('firmvera_settings', true);
    }

    public function getEvents()
    {
        return [
            ['event' => 'Clients.create', 'callback' => ['this', 'onClient']],
            ['event' => 'Clients.edit', 'callback' => ['this', 'onClient']],
            ['event' => 'Contacts.add', 'callback' => ['this', 'onContact']],
            ['event' => 'Contacts.edit', 'callback' => ['this', 'onContact']],
            ['event' => 'Invoices.add', 'callback' => ['this', 'onInvoice']],
            ['event' => 'Invoices.edit', 'callback' => ['this', 'onInvoice']],
            ['event' => 'Transactions.add', 'callback' => ['this', 'onTransaction']],
            ['event' => 'Transactions.edit', 'callback' => ['this', 'onTransaction']],
            ['event' => 'Services.add', 'callback' => ['this', 'onService']],
            ['event' => 'Services.edit', 'callback' => ['this', 'onService']],
            ['event' => 'Services.suspend', 'callback' => ['this', 'onService']],
            ['event' => 'Services.unsuspend', 'callback' => ['this', 'onService']],
            ['event' => 'Services.cancel', 'callback' => ['this', 'onService']],
        ];
    }

    public function getActions()
    {
        return [
            [
                'action' => 'nav_secondary_staff',
                'uri' => 'plugin/firmvera/admin_main/',
                'name' => 'FirmveraPlugin.nav_secondary_staff.firmvera',
                'options' => ['parent' => 'billing/']
            ]
        ];
    }

    public function getCronTasks()
    {
        return [
            [
                'key' => 'firmvera_sync',
                'task_type' => 'plugin',
                'dir' => 'firmvera',
                'name' => Language::_('FirmveraPlugin.cron.sync_name', true),
                'description' => Language::_('FirmveraPlugin.cron.sync_desc', true),
                'type' => 'interval',
                'type_value' => 5,
                'enabled' => 1
            ]
        ];
    }

    public function cron($key)
    {
        if ($key == 'firmvera_sync') {
            $this->safely(function () {
                $this->sync()->cronRun(Configure::get('Blesta.company_id'));
            });
        }
    }

    // Events only add work to the queue. Nothing here calls FirmVera, so a slow or
    // offline FirmVera never slows down Blesta. The cron also scans for anything
    // an event did not report.

    public function onClient($event)
    {
        $id = $this->idFrom($event->getParams(), ['client_id', 'client']);
        if ($id) {
            $this->safely(function () use ($id) {
                $this->sync()->queueClient($id);
            });
        }
    }

    public function onContact($event)
    {
        $id = $this->idFrom($event->getParams(), ['contact_id', 'contact']);
        if ($id) {
            $this->safely(function () use ($id) {
                $this->sync()->queueContact($id);
            });
        }
    }

    public function onInvoice($event)
    {
        $id = $this->idFrom($event->getParams(), ['invoice_id', 'invoice']);
        if ($id) {
            $this->safely(function () use ($id) {
                $this->sync()->queueInvoice($id);
            });
        }
    }

    public function onTransaction($event)
    {
        $id = $this->idFrom($event->getParams(), ['transaction_id', 'transaction']);
        if ($id) {
            $this->safely(function () use ($id) {
                $this->sync()->queueTransaction($id);
            });
        }
    }

    public function onService($event)
    {
        $id = $this->idFrom($event->getParams(), ['service_id', 'service']);
        if ($id) {
            $this->safely(function () use ($id) {
                $this->sync()->queueService($id);
            });
        }
    }

    /** Event parameters differ between Blesta versions: accept an ID or an object with one. */
    private function idFrom($params, array $keys)
    {
        if (!is_array($params)) {
            return 0;
        }
        foreach ($keys as $key) {
            if (!isset($params[$key])) {
                continue;
            }
            $value = $params[$key];
            if (is_numeric($value)) {
                return (int)$value;
            }
            if (is_object($value) && isset($value->id)) {
                return (int)$value->id;
            }
            if (is_array($value) && isset($value['id'])) {
                return (int)$value['id'];
            }
        }
        return 0;
    }

    /** Sync problems must never break an order, an invoice, a page or the cron. */
    private function safely(callable $callback)
    {
        try {
            $callback();
        } catch (Throwable $e) {
            error_log('[FirmVera] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        }
    }

    private function sync()
    {
        if (!isset($this->FirmveraSync)) {
            Loader::loadModels($this, ['Firmvera.FirmveraSync']);
        }
        return $this->FirmveraSync;
    }

    private function addCronTasks(array $tasks)
    {
        Loader::loadModels($this, ['CronTasks']);

        foreach ($tasks as $task) {
            $task_id = $this->CronTasks->add($task);

            if (!$task_id) {
                $cron_task = $this->CronTasks->getByKey($task['key'], $task['dir'], $task['task_type']);
                if ($cron_task) {
                    $task_id = $cron_task->id;
                }
            }

            if ($task_id) {
                $task_vars = ['enabled' => $task['enabled']];
                if ($task['type'] === 'interval') {
                    $task_vars['interval'] = $task['type_value'];
                } else {
                    $task_vars['time'] = $task['type_value'];
                }
                $this->CronTasks->addTaskRun($task_id, $task_vars);
            }
        }
    }
}
