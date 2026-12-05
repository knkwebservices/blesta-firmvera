<?php
/**
 * FirmVera parent controller
 *
 * @package blesta
 * @subpackage blesta.plugins.firmvera
 * @copyright Copyright (c) 2026, K & K Web Services LLC
 * @license MIT
 */
class FirmveraController extends AppController
{
    public function preAction()
    {
        $this->structure->setDefaultView(APPDIR);
        parent::preAction();

        // Use this plugin's views
        $this->view->view = 'default';
        $this->orig_structure_view = $this->structure->view;
        $this->structure->view = 'default';
    }
}
