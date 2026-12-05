<?php
/**
 * FirmVera admin page (Billing > FirmVera)
 *
 * @package blesta
 * @subpackage blesta.plugins.firmvera.controllers
 * @copyright Copyright (c) 2026, K & K Web Services LLC
 * @license MIT
 */
class AdminMain extends FirmveraController
{
    public function preAction()
    {
        parent::preAction();
        $this->requireLogin();

        Language::loadLang('firmvera_plugin', null, PLUGINDIR . 'firmvera' . DS . 'language' . DS);

        // Restore the admin portal layout around this plugin's view
        $this->structure->setDefaultView(APPDIR);
        $this->structure->setView(null, $this->orig_structure_view);

        $this->company_id = (int)Configure::get('Blesta.company_id');
        $this->uses(['Firmvera.FirmveraSync']);
        $this->helpers(['Form', 'Html', 'Widget']);
    }

    public function index()
    {
        $this->FirmveraSync->initCompany($this->company_id);
        $api = $this->FirmveraSync->api($this->company_id);
        $settings = $this->FirmveraSync->getSettings($this->company_id);
        unset($settings['api_key']); // never sent to the page

        $this->set('settings', $settings);
        $this->set('has_key', $this->FirmveraSync->hasApiKey($this->company_id));
        $this->set('configured', $api->isConfigured());
        $this->set('counts', $this->FirmveraSync->counts($this->company_id));
        $this->set('synced', $this->FirmveraSync->syncedCount($this->company_id));
        $this->set('last_run', (int)$this->FirmveraSync->state($this->company_id, 'last_run', 0));
        $this->set('pause_until', (int)$this->FirmveraSync->state($this->company_id, 'pause_until', 0));
        $this->set('attention', $this->FirmveraSync->attention($this->company_id));
        $this->set('logs', $this->FirmveraSync->logs($this->company_id));
    }

    public function settings()
    {
        if (!empty($this->post)) {
            if ($this->FirmveraSync->saveSettings($this->company_id, $this->post)) {
                $this->flashMessage('message', Language::_('FirmveraPlugin.!success.settings', true));
            } else {
                $this->flashMessage('error', $this->FirmveraSync->errors());
            }
        }
        $this->back();
    }

    public function test()
    {
        if (!empty($this->post)) {
            $r = $this->FirmveraSync->api($this->company_id)->test();
            if ($r['ok']) {
                $this->flashMessage('message', Language::_('FirmveraPlugin.!success.connected', true));
            } else {
                $hint = '';
                if ($r['status'] === 401) {
                    $hint = Language::_('FirmveraPlugin.!error.connection_401', true);
                } elseif ($r['status'] === 403) {
                    $hint = Language::_('FirmveraPlugin.!error.connection_403', true);
                }
                $this->flashMessage('error', Language::_('FirmveraPlugin.!error.connection', true, $r['error']) . $hint);
            }
        }
        $this->back();
    }

    public function run()
    {
        if (!empty($this->post)) {
            @set_time_limit(180);
            $s = $this->FirmveraSync->run($this->company_id, 25, true, 120);
            $text = Language::_('FirmveraPlugin.!success.sent', true, $s['done'], $s['writes']);
            if ($s['failed']) {
                $text .= Language::_('FirmveraPlugin.!success.sent_failed', true, $s['failed']);
            }
            if ($s['paused']) {
                $text .= Language::_('FirmveraPlugin.!success.sent_paused', true);
            }
            $this->flashMessage('message', $text);
        }
        $this->back();
    }

    public function backfill()
    {
        if (!empty($this->post['type'])) {
            $type = (string)$this->post['type'];
            if (in_array($type, ['clients', 'services', 'invoices'], true)) {
                $n = $this->FirmveraSync->backfill($this->company_id, $type, $this->post['since'] ?? null);
                $key = $type === 'invoices' ? 'FirmveraPlugin.!success.queued_invoices' : 'FirmveraPlugin.!success.queued';
                $this->flashMessage('message', Language::_($key, true, $n));
            }
        }
        $this->back();
    }

    public function queue()
    {
        $id = (int)($this->post['id'] ?? 0);
        switch ($this->post['do'] ?? '') {
            case 'retry_all':
                $this->FirmveraSync->retryAll($this->company_id);
                $this->flashMessage('message', Language::_('FirmveraPlugin.!success.retry_all', true));
                break;
            case 'retry':
                $this->FirmveraSync->retryItem($this->company_id, $id);
                $this->flashMessage('message', Language::_('FirmveraPlugin.!success.retry', true));
                break;
            case 'remove':
                $this->FirmveraSync->removeItem($this->company_id, $id);
                $this->flashMessage('message', Language::_('FirmveraPlugin.!success.removed', true));
                break;
            case 'link':
                if ($this->FirmveraSync->linkItem($this->company_id, $id, $this->post['link_id'] ?? '')) {
                    $this->flashMessage('message', Language::_('FirmveraPlugin.!success.linked', true));
                } else {
                    $this->flashMessage('error', $this->FirmveraSync->errors());
                }
                break;
            case 'resume':
                $this->FirmveraSync->setState($this->company_id, 'pause_until', 0);
                $this->flashMessage('message', Language::_('FirmveraPlugin.!success.resumed', true));
                break;
        }
        $this->back();
    }

    private function back()
    {
        $this->redirect($this->base_uri . 'plugin/firmvera/admin_main/');
    }
}
