<?php

use GlpiPlugin\Suitecrm\SyncQueue;

function plugin_suitecrm_install(): bool
{
    global $DB;

    $migration = new Migration(PLUGIN_SUITECRM_VERSION);

    if (!$DB->tableExists('glpi_plugin_suitecrm_configs')) {
        $DB->doQuery("CREATE TABLE `glpi_plugin_suitecrm_configs` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `enabled` tinyint NOT NULL DEFAULT 0,
            `suitecrm_url` varchar(255) NOT NULL DEFAULT '',
            `client_id` varchar(255) NOT NULL DEFAULT '',
            `client_secret` text NULL,
            `webhook_secret` text NULL,
            `default_entities_id` int unsigned NOT NULL DEFAULT 0,
            `sync_requester` tinyint NOT NULL DEFAULT 1,
            `verify_tls` tinyint NOT NULL DEFAULT 1,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $DB->insert('glpi_plugin_suitecrm_configs', ['id' => 1]);
    }

    if (!$DB->tableExists('glpi_plugin_suitecrm_links')) {
        $DB->doQuery("CREATE TABLE `glpi_plugin_suitecrm_links` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `tickets_id` int unsigned NOT NULL,
            `suitecrm_case_id` varchar(36) NOT NULL,
            `suitecrm_contact_id` varchar(36) DEFAULT NULL,
            `last_sync_at` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `tickets_id` (`tickets_id`),
            KEY `suitecrm_case_id` (`suitecrm_case_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    if (!$DB->tableExists('glpi_plugin_suitecrm_queues')) {
        $DB->doQuery("CREATE TABLE `glpi_plugin_suitecrm_queues` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `tickets_id` int unsigned NOT NULL,
            `event` varchar(50) NOT NULL,
            `status` varchar(20) NOT NULL DEFAULT 'pending',
            `attempts` int unsigned NOT NULL DEFAULT 0,
            `next_attempt_at` timestamp NULL DEFAULT NULL,
            `last_error` text NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `worker` (`status`, `next_attempt_at`),
            KEY `tickets_id` (`tickets_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    if (!$DB->tableExists('glpi_plugin_suitecrm_inbounds')) {
        $DB->doQuery("CREATE TABLE `glpi_plugin_suitecrm_inbounds` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `suitecrm_opportunity_id` varchar(36) NOT NULL,
            `tickets_id` int unsigned NOT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `suitecrm_opportunity_id` (`suitecrm_opportunity_id`),
            KEY `tickets_id` (`tickets_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    CronTask::Register(SyncQueue::class, 'process', 60, [
        'comment' => 'Sincroniza chamados do GLPI com Cases do SuiteCRM',
        'mode'    => CronTask::MODE_EXTERNAL,
    ]);

    $migration->executeMigration();
    return true;
}

function plugin_suitecrm_uninstall(): bool
{
    global $DB;

    CronTask::Unregister(SyncQueue::class);
    foreach ([
        'glpi_plugin_suitecrm_inbounds',
        'glpi_plugin_suitecrm_queues',
        'glpi_plugin_suitecrm_links',
        'glpi_plugin_suitecrm_configs',
    ] as $table) {
        if ($DB->tableExists($table)) {
            $DB->doQuery("DROP TABLE `$table`");
        }
    }

    return true;
}

function plugin_suitecrm_ticket_changed(CommonDBTM $item): void
{
    if (!empty($GLOBALS['PLUGIN_SUITECRM_IMPORTING']) || !($item instanceof Ticket)) {
        return;
    }

    SyncQueue::enqueue((int) $item->getID(), 'ticket.changed');
}

function plugin_suitecrm_followup_changed(CommonDBTM $item): void
{
    if (!empty($GLOBALS['PLUGIN_SUITECRM_IMPORTING']) || !($item instanceof ITILFollowup)) {
        return;
    }

    $ticketId = (int) ($item->fields['items_id'] ?? 0);
    if (($item->fields['itemtype'] ?? Ticket::class) === Ticket::class && $ticketId > 0) {
        SyncQueue::enqueue($ticketId, 'followup.changed');
    }
}
