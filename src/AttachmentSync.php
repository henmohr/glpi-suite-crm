<?php

namespace GlpiPlugin\Suitecrm;

use CronTask;
use DateTimeImmutable;
use Document;
use RuntimeException;

/**
 * Sincroniza documentos anexados a chamados do GLPI como Notes (com arquivo)
 * no Case correspondente do SuiteCRM.
 */
final class AttachmentSync
{
    private const TABLE = 'glpi_plugin_suitecrm_attachments';
    private const MAX_ATTEMPTS = 5;

    public static function enqueue(int $ticketId, int $documentId): void
    {
        global $DB;

        if ($ticketId <= 0 || $documentId <= 0 || !$DB->tableExists(self::TABLE)) {
            return;
        }
        $config = ConfigRepository::get();
        if (empty($config['enabled']) || empty($config['sync_attachments'])) {
            return;
        }

        $existing = $DB->request([
            'SELECT' => ['id'],
            'FROM' => self::TABLE,
            'WHERE' => ['documents_id' => $documentId],
            'LIMIT' => 1,
        ]);
        if (count($existing)) {
            return;
        }

        $now = date('Y-m-d H:i:s');
        $DB->insert(self::TABLE, [
            'documents_id' => $documentId,
            'tickets_id' => $ticketId,
            'status' => 'pending',
            'attempts' => 0,
            'next_attempt_at' => $now,
            'date_creation' => $now,
            'date_mod' => $now,
        ]);
    }

    public static function processPending(CronTask $task): int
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
            'LIMIT' => 10,
        ]);

        foreach ($iterator as $row) {
            try {
                self::processRow($row);
                $processed++;
                $task->addVolume(1);
            } catch (\Throwable $error) {
                self::recordFailure($row, $error);
                $task->log('Documento #' . $row['documents_id'] . ': ' . $error->getMessage());
            }
        }

        return $processed;
    }

    private static function processRow(array $row): void
    {
        global $DB;

        $config = ConfigRepository::get();

        $links = $DB->request([
            'FROM' => 'glpi_plugin_suitecrm_links',
            'WHERE' => ['tickets_id' => (int) $row['tickets_id']],
            'LIMIT' => 1,
        ]);
        if (!count($links)) {
            throw new RuntimeException(
                __('The ticket has not been synchronized with SuiteCRM yet; the attachment stays queued.', 'suitecrm')
            );
        }
        $caseId = (string) $links->current()['suitecrm_case_id'];

        $document = new Document();
        if (!$document->getFromDB((int) $row['documents_id'])) {
            throw new RuntimeException(__('Document not found.', 'suitecrm'));
        }

        $filename = (string) ($document->fields['filename'] ?? '');
        if (self::fileExtension($filename) === '') {
            self::markSkipped($row, sprintf(__('Attachment skipped: "%s" has no file extension.', 'suitecrm'), $filename));
            return;
        }

        $path = GLPI_DOC_DIR . '/' . ($document->fields['filepath'] ?? '');
        if (!is_file($path)) {
            throw new RuntimeException(__('Physical file of the document not found.', 'suitecrm'));
        }

        $maxBytes = max(1, (int) ($config['max_attach_mb'] ?? 10)) * 1024 * 1024;
        if ((int) filesize($path) > $maxBytes) {
            self::markSkipped($row, sprintf(
                __('Attachment skipped: "%s" exceeds the %d MB limit.', 'suitecrm'),
                $filename,
                (int) ($maxBytes / 1024 / 1024)
            ));
            return;
        }

        $content = file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException(__('Could not read the document file.', 'suitecrm'));
        }

        $ticketId = (int) $row['tickets_id'];
        $note = [
            'name' => sprintf(__('GLPI #%d attachment: %s', 'suitecrm'), $ticketId, $filename),
            'description' => sprintf(
                __('File attached to GLPI ticket #%d (%s, %s).', 'suitecrm'),
                $ticketId,
                $filename,
                (string) ($document->fields['mime'] ?? 'application/octet-stream')
            ),
            'filename' => $filename,
            'mime' => (string) ($document->fields['mime'] ?? 'application/octet-stream'),
            'content' => $content,
        ];

        $client = new SuiteCrmClient($config);
        $noteId = $client->createNote($caseId, $note);
        $now = date('Y-m-d H:i:s');

        $DB->update(self::TABLE, [
            'suitecrm_note_id' => $noteId,
            'status' => 'done',
            'last_error' => null,
            'date_mod' => $now,
        ], ['id' => (int) $row['id']]);
    }

    /**
     * Extensão do arquivo (sem ponto) ou string vazia quando ausente.
     */
    public static function fileExtension(string $filename): string
    {
        $pos = strrpos($filename, '.');
        if ($pos === false || $pos === strlen($filename) - 1) {
            return '';
        }

        return substr($filename, $pos + 1);
    }

    private static function markSkipped(array $row, string $message): void
    {
        global $DB;

        $DB->update(self::TABLE, [
            'status' => 'skipped',
            'last_error' => mb_substr($message, 0, 4000),
            'date_mod' => date('Y-m-d H:i:s'),
        ], ['id' => (int) $row['id']]);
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
