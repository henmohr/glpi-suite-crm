<?php

include '../../../inc/includes.php';

use GlpiPlugin\Suitecrm\Config;
use GlpiPlugin\Suitecrm\ConfigRepository;
use GlpiPlugin\Suitecrm\SuiteCrmClient;

Session::checkRight('config', READ);

if (isset($_POST['save']) || isset($_POST['test'])) {
    Session::checkRight('config', UPDATE);
    ConfigRepository::save($_POST);
    if (isset($_POST['test'])) {
        try {
            $user = (new SuiteCrmClient(ConfigRepository::get()))->testConnection();
            $who = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
            if ($who === '') {
                $who = (string) ($user['user_name'] ?? '');
            }
            Session::addMessageAfterRedirect(
                sprintf(__('Connection to SuiteCRM successful (logged in as %s).', 'suitecrm'), $who !== '' ? $who : '?'),
                true,
                INFO
            );
        } catch (Throwable $error) {
            Session::addMessageAfterRedirect($error->getMessage(), true, ERROR);
        }
    } else {
        Session::addMessageAfterRedirect(__('Configuration saved.', 'suitecrm'), true, INFO);
    }
    Html::redirect($_SERVER['PHP_SELF']);
}

Html::header(__('SuiteCRM Integration', 'suitecrm'), $_SERVER['PHP_SELF'], 'config', 'plugins');
Config::showConfigForm();
Html::footer();
