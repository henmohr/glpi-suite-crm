<?php

namespace GlpiPlugin\Suitecrm;

use GLPIKey;
use RuntimeException;

final class ConfigRepository
{
    private const TABLE = 'glpi_plugin_suitecrm_configs';

    public static function get(): array
    {
        global $DB;

        $defaults = [
            'id' => 1,
            'enabled' => 0,
            'suitecrm_url' => '',
            'client_id' => '',
            'client_secret' => '',
            'webhook_secret' => '',
            'default_entities_id' => 0,
            'sync_requester' => 1,
            'sync_attachments' => 1,
            'max_attach_mb' => 10,
            'verify_tls' => 1,
        ];

        if (!$DB->tableExists(self::TABLE)) {
            return $defaults;
        }

        $iterator = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => 1], 'LIMIT' => 1]);
        $row = count($iterator) ? $iterator->current() : [];
        $config = array_merge($defaults, $row ?: []);
        $config['client_secret'] = self::decrypt((string) $config['client_secret']);
        $config['webhook_secret'] = self::decrypt((string) $config['webhook_secret']);
        return $config;
    }

    public static function save(array $input): void
    {
        global $DB;

        $current = self::get();
        $clientSecret = trim((string) ($input['client_secret'] ?? ''));
        $webhookSecret = trim((string) ($input['webhook_secret'] ?? ''));

        $values = [
            'enabled' => !empty($input['enabled']) ? 1 : 0,
            'suitecrm_url' => rtrim(trim((string) ($input['suitecrm_url'] ?? '')), '/'),
            'client_id' => trim((string) ($input['client_id'] ?? '')),
            'client_secret' => self::encrypt($clientSecret !== '' ? $clientSecret : $current['client_secret']),
            'webhook_secret' => self::encrypt($webhookSecret !== '' ? $webhookSecret : $current['webhook_secret']),
            'default_entities_id' => max(0, (int) ($input['default_entities_id'] ?? 0)),
            'sync_requester' => !empty($input['sync_requester']) ? 1 : 0,
            'sync_attachments' => !empty($input['sync_attachments']) ? 1 : 0,
            'max_attach_mb' => max(1, (int) ($input['max_attach_mb'] ?? 10)),
            'verify_tls' => !empty($input['verify_tls']) ? 1 : 0,
            'date_mod' => date('Y-m-d H:i:s'),
        ];

        $DB->update(self::TABLE, $values, ['id' => 1]);
    }

    private static function encrypt(string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (!class_exists(GLPIKey::class)) {
            throw new RuntimeException('GLPIKey não está disponível; o segredo não será salvo sem criptografia.');
        }
        return 'enc:' . (new GLPIKey())->encrypt($value);
    }

    private static function decrypt(string $value): string
    {
        if ($value === '' || !str_starts_with($value, 'enc:')) {
            return $value;
        }
        if (!class_exists(GLPIKey::class)) {
            throw new RuntimeException('GLPIKey não está disponível para descriptografar as credenciais.');
        }
        return (string) (new GLPIKey())->decrypt(substr($value, 4));
    }
}
