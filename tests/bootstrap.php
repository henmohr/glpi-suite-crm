<?php

// Shim para as funções de i18n do GLPI fora do ambiente de testes.
if (!function_exists('__')) {
    function __(string $string, string $domain = 'glpi'): string
    {
        return $string;
    }
}

require_once __DIR__ . '/../src/StatusMapper.php';
require_once __DIR__ . '/../src/WebhookSignature.php';
require_once __DIR__ . '/../src/SuiteCrmClient.php';
require_once __DIR__ . '/../src/AttachmentSync.php';
