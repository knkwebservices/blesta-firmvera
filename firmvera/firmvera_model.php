<?php
/**
 * FirmVera parent model
 *
 * @package blesta
 * @subpackage blesta.plugins.firmvera
 * @copyright Copyright (c) 2026, K & K Web Services LLC
 * @license MIT
 */
class FirmveraModel extends AppModel
{
    public function __construct()
    {
        parent::__construct();
        Language::loadLang('firmvera_plugin', null, PLUGINDIR . 'firmvera' . DS . 'language' . DS);
    }
}
