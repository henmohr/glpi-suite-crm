<?php

namespace GlpiPlugin\Suitecrm;

/**
 * Assinatura HMAC do webhook inverso (SuiteCRM -> GLPI).
 *
 * O remetente envia os headers:
 *   X-GLPI-SuiteCRM-Timestamp: unix epoch em segundos
 *   X-GLPI-SuiteCRM-Signature: sha256=<hmac de "timestamp.raw">
 */
final class WebhookSignature
{
    public const HEADER_SIGNATURE = 'X-GLPI-SuiteCRM-Signature';
    public const HEADER_TIMESTAMP = 'X-GLPI-SuiteCRM-Timestamp';

    /** Janela máxima de relógio aceita, em segundos. */
    private const MAX_CLOCK_SKEW = 300;

    public static function sign(string $secret, string $timestamp, string $raw): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $raw, $secret);
    }

    public static function isTimestampFresh(string $timestamp, ?int $now = null): bool
    {
        if ($timestamp === '' || !ctype_digit($timestamp)) {
            return false;
        }
        $now ??= time();

        return abs($now - (int) $timestamp) <= self::MAX_CLOCK_SKEW;
    }

    public static function verify(string $secret, string $timestamp, string $raw, string $signature): bool
    {
        if ($secret === '' || !self::isTimestampFresh($timestamp)) {
            return false;
        }

        return hash_equals(self::sign($secret, $timestamp, $raw), $signature);
    }
}
