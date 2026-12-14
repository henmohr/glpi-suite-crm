<?php

namespace GlpiPlugin\Suitecrm;

use Html;
use Session;

final class Config extends \CommonDBTM
{
    public static function getTypeName($nb = 0): string
    {
        return __('SuiteCRM Integration', 'suitecrm');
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
        echo "<div class='card mx-auto' style='max-width: 900px'><div class='card-header'><h2>"
            . __('GLPI ↔ SuiteCRM Integration', 'suitecrm')
            . "</h2></div><div class='card-body'>";

        self::help(__("What you need from SuiteCRM: the base URL plus the Client ID and Client Secret of an OAuth2 client with the <em>client_credentials</em> grant (SuiteCRM: Admin → OAuth2 Clients and Tokens).", 'suitecrm'));

        echo "<div class='mb-3'><label class='form-label'>" . __('SuiteCRM URL', 'suitecrm') . "</label>"
            . "<input class='form-control' type='url' name='suitecrm_url' required value='"
            . Html::entities_deep($config['suitecrm_url']) . "' placeholder='https://crm.example.org'>"
            . "<div class='form-text'>" . __('Base URL of the SuiteCRM instance, without a trailing slash.', 'suitecrm') . "</div></div>";
        echo "<div class='mb-3'><label class='form-label'>" . __('OAuth2 Client ID', 'suitecrm') . "</label>"
            . "<input class='form-control' name='client_id' required value='"
            . Html::entities_deep($config['client_id']) . "'>"
            . "<div class='form-text'>" . __('Created in SuiteCRM with the client_credentials grant type.', 'suitecrm') . "</div></div>";
        echo "<div class='mb-3'><label class='form-label'>" . __('OAuth2 Client Secret', 'suitecrm') . "</label>"
            . "<input class='form-control' type='password' name='client_secret' autocomplete='new-password' placeholder='"
            . __('Leave empty to keep the current one', 'suitecrm') . "'></div>";
        echo "<div class='mb-3'><label class='form-label'>" . __('Reverse webhook secret', 'suitecrm') . "</label>"
            . "<input class='form-control' type='password' name='webhook_secret' autocomplete='new-password' placeholder='"
            . __('Leave empty to keep the current one', 'suitecrm') . "'>"
            . "<div class='form-text'>" . __('Shared with the SuiteCRM side that signs the opportunity.won webhooks.', 'suitecrm') . "</div></div>";
        echo "<div class='mb-3'><label class='form-label'>" . __('Default entity for received tickets', 'suitecrm') . "</label>";
        \Entity::dropdown(['name' => 'default_entities_id', 'value' => $config['default_entities_id'], 'entity' => -1]);
        echo '</div>';
        echo "<div class='mb-3'><label class='form-label'>" . __('Maximum attachment size (MB)', 'suitecrm') . "</label>"
            . "<input class='form-control' type='number' name='max_attach_mb' min='1' max='100' value='"
            . Html::entities_deep($config['max_attach_mb']) . "'>"
            . "<div class='form-text'>" . __('Attachments larger than this are skipped, not sent to SuiteCRM.', 'suitecrm') . "</div></div>";

        foreach ([
            'enabled' => __('Enable synchronization', 'suitecrm'),
            'sync_requester' => __('Link the Case to the contact matching the requester e-mail', 'suitecrm'),
            'sync_attachments' => __('Synchronize ticket attachments as Case notes', 'suitecrm'),
            'verify_tls' => __('Verify the SuiteCRM TLS certificate', 'suitecrm'),
        ] as $field => $label) {
            echo "<div class='form-check mb-2'><input type='hidden' name='$field' value='0'>"
                . "<input class='form-check-input' type='checkbox' name='$field' value='1' "
                . (!empty($config[$field]) ? 'checked' : '') . ">"
                . "<label class='form-check-label'>$label</label></div>";
        }
        echo "</div><div class='card-footer text-end'>"
            . "<button class='btn btn-outline-secondary me-2' name='test' value='1'>" . __('Test connection', 'suitecrm') . "</button>"
            . "<button class='btn btn-primary' name='save' value='1'>" . __('Save', 'suitecrm') . "</button>"
            . "</div></div>";
        Html::closeForm();
    }

    private static function help(string $html): void
    {
        echo "<div class='alert alert-info'>" . $html . "</div>";
    }
}
