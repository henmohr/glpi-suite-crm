<?php

include '../../../inc/includes.php';

use GlpiPlugin\Suitecrm\ConfigRepository;

header('Content-Type: application/json; charset=utf-8');

function suitecrmWebhookResponse(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    suitecrmWebhookResponse(405, ['error' => 'method_not_allowed']);
}

$raw = file_get_contents('php://input') ?: '';
$config = ConfigRepository::get();
$secret = (string) ($config['webhook_secret'] ?? '');
$signature = (string) ($_SERVER['HTTP_X_GLPI_SUITECRM_SIGNATURE'] ?? '');
$timestamp = (string) ($_SERVER['HTTP_X_GLPI_SUITECRM_TIMESTAMP'] ?? '');
if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) {
    suitecrmWebhookResponse(401, ['error' => 'expired_or_missing_timestamp']);
}
$expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $raw, $secret);
if ($secret === '' || !hash_equals($expected, $signature)) {
    suitecrmWebhookResponse(401, ['error' => 'invalid_signature']);
}

try {
    $payload = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    suitecrmWebhookResponse(400, ['error' => 'invalid_json']);
}

if (($payload['event'] ?? '') !== 'opportunity.won') {
    suitecrmWebhookResponse(422, ['error' => 'unsupported_event']);
}

$opportunity = $payload['opportunity'] ?? [];
$suiteCrmId = trim((string) ($opportunity['id'] ?? ''));
$name = trim((string) ($opportunity['name'] ?? ''));
if ($suiteCrmId === '' || $name === '') {
    suitecrmWebhookResponse(422, ['error' => 'opportunity.id_and_name_are_required']);
}

global $DB;
$existing = $DB->request([
    'SELECT' => ['tickets_id'],
    'FROM' => 'glpi_plugin_suitecrm_inbounds',
    'WHERE' => ['suitecrm_opportunity_id' => $suiteCrmId],
    'LIMIT' => 1,
]);
if (count($existing)) {
    suitecrmWebhookResponse(200, [
        'ticket_id' => (int) $existing->current()['tickets_id'],
        'duplicate' => true,
    ]);
}

$GLOBALS['PLUGIN_SUITECRM_IMPORTING'] = true;
$ticket = new Ticket();
$ticketId = $ticket->add([
    'name' => '[SuiteCRM] Implantação: ' . $name,
    'content' => sprintf(
        "Implantação originada pela oportunidade %s no SuiteCRM.\n\nCliente: %s\nContato: %s <%s>",
        $suiteCrmId,
        (string) ($payload['account']['name'] ?? ''),
        (string) ($payload['contact']['name'] ?? ''),
        (string) ($payload['contact']['email'] ?? '')
    ),
    'entities_id' => (int) ($config['default_entities_id'] ?? 0),
    'status' => 1,
    'urgency' => 3,
    'impact' => 3,
    'priority' => 3,
]);
unset($GLOBALS['PLUGIN_SUITECRM_IMPORTING']);

if (!$ticketId) {
    suitecrmWebhookResponse(500, ['error' => 'ticket_creation_failed']);
}

$DB->insert('glpi_plugin_suitecrm_inbounds', [
    'suitecrm_opportunity_id' => $suiteCrmId,
    'tickets_id' => (int) $ticketId,
    'date_creation' => date('Y-m-d H:i:s'),
]);

suitecrmWebhookResponse(201, ['ticket_id' => (int) $ticketId]);
