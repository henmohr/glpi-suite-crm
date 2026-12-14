<?php

namespace GlpiPlugin\Suitecrm;

use CronTask;
use DateTimeImmutable;
use RuntimeException;
use Ticket;

final class SyncQueue extends \CommonDBTM
{
    private const TABLE = 'glpi_plugin_suitecrm_queues';
    private const MAX_ATTEMPTS = 8;

    public static function getTable($classname = null): string
    {
        return self::TABLE;
    }

    public static function enqueue(int $ticketId, string $event): void
    {
        global $DB;

        if ($ticketId <= 0 || !$DB->tableExists(self::TABLE)) {
            return;
        }
        $config = ConfigRepository::get();
        if (empty($config['enabled'])) {
            return;
        }

        $existing = $DB->request([
            'SELECT' => ['id'],
            'FROM' => self::TABLE,
            'WHERE' => ['tickets_id' => $ticketId, 'status' => 'pending'],
            'LIMIT' => 1,
        ]);
        if (count($existing)) {
            $DB->update(self::TABLE, [
                'event' => $event,
                'next_attempt_at' => date('Y-m-d H:i:s'),
                'date_mod' => date('Y-m-d H:i:s'),
            ], ['id' => (int) $existing->current()['id']]);
            return;
        }

        $now = date('Y-m-d H:i:s');
        $DB->insert(self::TABLE, [
            'tickets_id' => $ticketId,
            'event' => $event,
            'status' => 'pending',
            'attempts' => 0,
            'next_attempt_at' => $now,
            'date_creation' => $now,
            'date_mod' => $now,
        ]);
    }

    public static function cronInfo($name): array
    {
        return ['description' => __('Synchronizes pending tickets with SuiteCRM', 'suitecrm')];
    }

    public static function cronProcess(CronTask $task): int
    {
        global $DB;

        $processed = 0;
        $iterator = $DB->request([
            'FROM' => self::TABLE,
            'WHERE' => [
                'status' => 'pending',
                'next_attempt_at' => ['<=', date('Y-m-d H:i:s')],
            ],
            'ORDER' => ['id ASC'],
            'LIMIT' => 25,
        ]);

        foreach ($iterator as $row) {
            try {
                self::processRow($row);
                $processed++;
                $task->addVolume(1);
            } catch (\Throwable $error) {
                self::recordFailure($row, $error);
                $task->log('Ticket #' . $row['tickets_id'] . ': ' . $error->getMessage());
            }
        }

        // Depois dos tickets, para que os vínculos (Case) já existam.
        $processed += AttachmentSync::processPending($task);

        return $processed > 0 ? 1 : 0;
    }

    private static function processRow(array $row): void
    {
        global $DB;

        $ticket = new Ticket();
        if (!$ticket->getFromDB((int) $row['tickets_id'])) {
            throw new RuntimeException(__('Ticket not found.', 'suitecrm'));
        }

        $linkIterator = $DB->request([
            'FROM' => 'glpi_plugin_suitecrm_links',
            'WHERE' => ['tickets_id' => (int) $row['tickets_id']],
            'LIMIT' => 1,
        ]);
        $link = count($linkIterator) ? $linkIterator->current() : null;
        $client = new SuiteCrmClient(ConfigRepository::get());
        $result = $client->upsertCase(TicketPayloadBuilder::build($ticket), $link['suitecrm_case_id'] ?? null);
        $contactId = $result['contact_id'] ?? ($link['suitecrm_contact_id'] ?? null);
        $now = date('Y-m-d H:i:s');

        if ($link) {
            $DB->update('glpi_plugin_suitecrm_links', [
                'suitecrm_case_id' => $result['case_id'],
                'suitecrm_contact_id' => $contactId,
                'last_sync_at' => $now,
                'date_mod' => $now,
            ], ['id' => (int) $link['id']]);
        } else {
            $DB->insert('glpi_plugin_suitecrm_links', [
                'tickets_id' => (int) $row['tickets_id'],
                'suitecrm_case_id' => $result['case_id'],
                'suitecrm_contact_id' => $contactId,
                'last_sync_at' => $now,
                'date_creation' => $now,
                'date_mod' => $now,
            ]);
        }

        $DB->update(self::TABLE, ['status' => 'done', 'last_error' => null, 'date_mod' => $now], ['id' => (int) $row['id']]);
    }

    private static function recordFailure(array $row, \Throwable $error): void
    {
        global $DB;

        $attempts = (int) $row['attempts'] + 1;
        $status = $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending';
        $delayMinutes = min(360, 2 ** $attempts);
        $next = (new DateTimeImmutable())->modify("+$delayMinutes minutes")->format('Y-m-d H:i:s');
        $DB->update(self::TABLE, [
            'status' => $status,
            'attempts' => $attempts,
            'next_attempt_at' => $next,
            'last_error' => mb_substr($error->getMessage(), 0, 4000),
            'date_mod' => date('Y-m-d H:i:s'),
        ], ['id' => (int) $row['id']]);
    }
}
