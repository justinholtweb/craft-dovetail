<?php

namespace justinholtweb\dovetail\controllers;

use craft\web\Controller;

/**
 * Every Dovetail screen is for admins. Nothing here needs allowAdminChanges: publishing a contract
 * writes Dovetail's own tables, not project config.
 */
abstract class BaseController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireAdmin(false);

        return true;
    }
}
