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
            (new SuiteCrmClient(ConfigRepository::get()))->testConnection();
            Session::addMessageAfterRedirect('Conexão com o SuiteCRM realizada com sucesso.', true, INFO);
        } catch (Throwable $error) {
            Session::addMessageAfterRedirect($error->getMessage(), true, ERROR);
        }
    } else {
        Session::addMessageAfterRedirect('Configuração salva.', true, INFO);
    }
    Html::redirect($_SERVER['PHP_SELF']);
}

Html::header('Integração SuiteCRM', $_SERVER['PHP_SELF'], 'config', 'plugins');
Config::showConfigForm();
Html::footer();
