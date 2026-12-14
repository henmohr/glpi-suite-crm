<?php

/**
 * GLPI SuiteCRM integration plugin.
 *
 * @copyright 2026 LibreCode Coop
 * @license   GPL-3.0-or-later
 */

use GlpiPlugin\Suitecrm\Config;
use GlpiPlugin\Suitecrm\SyncQueue;

define('PLUGIN_SUITECRM_VERSION', '0.2.0');
define('PLUGIN_SUITECRM_MIN_GLPI', '10.0.10');
define('PLUGIN_SUITECRM_MAX_GLPI', '13.0.0');

require_once __DIR__ . '/src/ConfigRepository.php';
require_once __DIR__ . '/src/StatusMapper.php';
require_once __DIR__ . '/src/TicketPayloadBuilder.php';
require_once __DIR__ . '/src/SuiteCrmClient.php';
require_once __DIR__ . '/src/SyncQueue.php';
require_once __DIR__ . '/src/AttachmentSync.php';
require_once __DIR__ . '/src/WebhookSignature.php';
require_once __DIR__ . '/src/Config.php';

function plugin_init_suitecrm(): void
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['suitecrm'] = true;
    $PLUGIN_HOOKS['config_page']['suitecrm'] = 'front/config.form.php';

    // GLPI 12 routes all requests through its front controller. Mark the
    // signed machine-to-machine endpoint as stateless when that API exists.
    if (class_exists(\Glpi\Http\SessionManager::class)) {
        \Glpi\Http\SessionManager::registerPluginStatelessPath(
            'suitecrm',
            '#^/front/webhook\.php$#'
        );
    }

    Plugin::registerClass(Config::class);
    Plugin::registerClass(SyncQueue::class);

    $PLUGIN_HOOKS['item_add']['suitecrm'] = [
        Ticket::class => 'plugin_suitecrm_ticket_changed',
        ITILFollowup::class => 'plugin_suitecrm_followup_changed',
        Document_Item::class => 'plugin_suitecrm_document_added',
    ];
    $PLUGIN_HOOKS['item_update']['suitecrm'] = [
        Ticket::class => 'plugin_suitecrm_ticket_changed',
        ITILFollowup::class => 'plugin_suitecrm_followup_changed',
    ];
}

function plugin_version_suitecrm(): array
{
    return [
        'name'           => 'SuiteCRM Integration',
        'version'        => PLUGIN_SUITECRM_VERSION,
        'author'         => 'LibreCode Coop',
        'license'        => 'GPLv3+',
        'homepage'       => 'https://librecode.coop',
        'requirements'   => [
            'glpi' => [
                'min' => PLUGIN_SUITECRM_MIN_GLPI,
                'max' => PLUGIN_SUITECRM_MAX_GLPI,
            ],
            'php' => ['min' => '8.1'],
        ],
    ];
}

function plugin_suitecrm_check_prerequisites(): bool
{
    return version_compare(GLPI_VERSION, PLUGIN_SUITECRM_MIN_GLPI, '>=')
        && version_compare(GLPI_VERSION, PLUGIN_SUITECRM_MAX_GLPI, '<')
        && version_compare(PHP_VERSION, '8.1.0', '>=')
        && extension_loaded('curl');
}

function plugin_suitecrm_check_config(bool $verbose = false): bool
{
    return true;
}
