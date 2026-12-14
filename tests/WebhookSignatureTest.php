<?php

use GlpiPlugin\Suitecrm\WebhookSignature;
use PHPUnit\Framework\TestCase;

final class WebhookSignatureTest extends TestCase
{
    private const SECRET = 'segredo-de-teste';
    private const BODY = '{"event":"opportunity.won","opportunity":{"id":"abc"}}';

    public function testValidSignatureVerifies(): void
    {
        $timestamp = (string) time();
        $signature = WebhookSignature::sign(self::SECRET, $timestamp, self::BODY);

        self::assertStringStartsWith('sha256=', $signature);
        self::assertTrue(WebhookSignature::verify(self::SECRET, $timestamp, self::BODY, $signature));
    }

    public function testTamperedBodyFails(): void
    {
        $timestamp = (string) time();
        $signature = WebhookSignature::sign(self::SECRET, $timestamp, self::BODY);

        self::assertFalse(WebhookSignature::verify(self::SECRET, $timestamp, self::BODY . 'x', $signature));
    }

    public function testWrongSecretFails(): void
    {
        $timestamp = (string) time();
        $signature = WebhookSignature::sign('outro-segredo', $timestamp, self::BODY);

        self::assertFalse(WebhookSignature::verify(self::SECRET, $timestamp, self::BODY, $signature));
    }

    public function testEmptySecretNeverVerifies(): void
    {
        $timestamp = (string) time();
        $signature = WebhookSignature::sign('', $timestamp, self::BODY);

        self::assertFalse(WebhookSignature::verify('', $timestamp, self::BODY, $signature));
    }

    public function testStaleTimestampIsRejected(): void
    {
        $timestamp = (string) (time() - 3600);
        $signature = WebhookSignature::sign(self::SECRET, $timestamp, self::BODY);

        self::assertFalse(WebhookSignature::isTimestampFresh($timestamp));
        self::assertFalse(WebhookSignature::verify(self::SECRET, $timestamp, self::BODY, $signature));
    }

    public function testNonNumericTimestampIsRejected(): void
    {
        self::assertFalse(WebhookSignature::isTimestampFresh('abc'));
        self::assertFalse(WebhookSignature::isTimestampFresh(''));
        self::assertFalse(WebhookSignature::isTimestampFresh('-100'));
    }

    public function testClockSkewWindowIsRespected(): void
    {
        $now = 1_700_000_000;
        self::assertTrue(WebhookSignature::isTimestampFresh((string) ($now - 300), $now));
        self::assertTrue(WebhookSignature::isTimestampFresh((string) ($now + 300), $now));
        self::assertFalse(WebhookSignature::isTimestampFresh((string) ($now - 301), $now));
        self::assertFalse(WebhookSignature::isTimestampFresh((string) ($now + 301), $now));
    }
}
