<?php

namespace GlpiPlugin\Suitecrm;

use Html;
use Session;

final class Config extends \CommonDBTM
{
    public static function getTypeName($nb = 0): string
    {
        return 'Integração SuiteCRM';
    }

    public static function canView(): bool
    {
        return Session::haveRight('config', READ);
    }

    public static function canUpdate(): bool
    {
        return Session::haveRight('config', UPDATE);
    }

    public static function showConfigForm(): void
    {
        $config = ConfigRepository::get();
        echo "<form method='post' action='config.form.php'>";
        echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken()]);
        echo "<div class='card mx-auto' style='max-width: 900px'><div class='card-header'><h2>Integração GLPI ↔ SuiteCRM</h2></div><div class='card-body'>";
        echo "<div class='mb-3'><label class='form-label'>URL do SuiteCRM</label><input class='form-control' type='url' name='suitecrm_url' required value='" . Html::entities_deep($config['suitecrm_url']) . "' placeholder='https://crm.exemplo.org'></div>";
        echo "<div class='mb-3'><label class='form-label'>OAuth2 Client ID</label><input class='form-control' name='client_id' required value='" . Html::entities_deep($config['client_id']) . "'></div>";
        echo "<div class='mb-3'><label class='form-label'>OAuth2 Client Secret</label><input class='form-control' type='password' name='client_secret' autocomplete='new-password' placeholder='Deixe vazio para manter o atual'></div>";
        echo "<div class='mb-3'><label class='form-label'>Segredo do webhook inverso</label><input class='form-control' type='password' name='webhook_secret' autocomplete='new-password' placeholder='Deixe vazio para manter o atual'></div>";
        echo "<div class='mb-3'><label class='form-label'>Entidade padrão para tickets recebidos</label>";
        \Entity::dropdown(['name' => 'default_entities_id', 'value' => $config['default_entities_id'], 'entity' => -1]);
        echo '</div>';
        foreach ([
            'enabled' => 'Ativar sincronização',
            'sync_requester' => 'Vincular Case ao contato pelo e-mail do solicitante',
            'verify_tls' => 'Verificar certificado TLS do SuiteCRM',
        ] as $field => $label) {
            echo "<div class='form-check mb-2'><input type='hidden' name='$field' value='0'><input class='form-check-input' type='checkbox' name='$field' value='1' " . (!empty($config[$field]) ? 'checked' : '') . "><label class='form-check-label'>$label</label></div>";
        }
        echo "</div><div class='card-footer text-end'><button class='btn btn-outline-secondary me-2' name='test' value='1'>Testar conexão</button><button class='btn btn-primary' name='save' value='1'>Salvar</button></div></div>";
        Html::closeForm();
    }
}
