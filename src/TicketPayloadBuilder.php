<?php

namespace GlpiPlugin\Suitecrm;

use CommonITILActor;
use Ticket;
use User;

final class TicketPayloadBuilder
{
    public static function build(Ticket $ticket): array
    {
        $id = (int) $ticket->getID();
        $requester = self::requester($id);

        return [
            'ticket_id' => $id,
            'attributes' => [
                'name' => sprintf('[GLPI #%d] %s', $id, (string) ($ticket->fields['name'] ?? __('Ticket', 'suitecrm'))),
                'description' => self::description($ticket),
                'status' => StatusMapper::caseStatus((int) ($ticket->fields['status'] ?? 1)),
                'priority' => StatusMapper::casePriority((int) ($ticket->fields['priority'] ?? 3)),
            ],
            'requester' => $requester,
        ];
    }

    private static function description(Ticket $ticket): string
    {
        global $DB;

        $content = html_entity_decode(strip_tags((string) ($ticket->fields['content'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $parts = [trim($content), __('Source: GLPI', 'suitecrm'), sprintf(__('Ticket: #%s', 'suitecrm'), $ticket->getID())];
        $followups = $DB->request([
            'SELECT' => ['content', 'date', 'users_id'],
            'FROM' => 'glpi_itilfollowups',
            'WHERE' => [
                'itemtype' => Ticket::class,
                'items_id' => (int) $ticket->getID(),
                'is_private' => 0,
            ],
            'ORDER' => ['date ASC'],
            'LIMIT' => 100,
        ]);
        if (count($followups)) {
            $parts[] = __('--- Public support history ---', 'suitecrm');
            foreach ($followups as $followup) {
                $author = 'GLPI';
                if (!empty($followup['users_id'])) {
                    $user = new User();
                    if ($user->getFromDB((int) $followup['users_id'])) {
                        $author = $user->getFriendlyName();
                    }
                }
                $text = trim(html_entity_decode(strip_tags((string) $followup['content']), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $parts[] = sprintf('[%s] %s: %s', $followup['date'], $author, $text);
            }
        }

        return mb_substr(implode("\n\n", array_filter($parts)), 0, 60000);
    }

    private static function requester(int $ticketId): array
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT' => ['users_id', 'alternative_email'],
            'FROM' => 'glpi_tickets_users',
            'WHERE' => ['tickets_id' => $ticketId, 'type' => CommonITILActor::REQUESTER],
            'LIMIT' => 1,
        ]);
        if (!count($iterator)) {
            return [];
        }

        $actor = $iterator->current();
        $email = trim((string) ($actor['alternative_email'] ?? ''));
        $name = '';
        $userId = (int) ($actor['users_id'] ?? 0);
        if ($userId > 0) {
            $user = new User();
            if ($user->getFromDB($userId)) {
                $name = $user->getFriendlyName();
            }
            $emails = $DB->request([
                'SELECT' => ['email'],
                'FROM' => 'glpi_useremails',
                'WHERE' => ['users_id' => $userId],
                'ORDER' => ['is_default DESC', 'id ASC'],
                'LIMIT' => 1,
            ]);
            if ($email === '' && count($emails)) {
                $email = (string) $emails->current()['email'];
            }
        }

        return array_filter(['name' => $name, 'email' => $email]);
    }
}
