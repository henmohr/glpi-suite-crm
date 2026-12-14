<?php

use GlpiPlugin\Suitecrm\AttachmentSync;
use GlpiPlugin\Suitecrm\SuiteCrmClient;
use PHPUnit\Framework\TestCase;

final class AttachmentSyncTest extends TestCase
{
    public function testFileExtensionIsExtracted(): void
    {
        self::assertSame('pdf', AttachmentSync::fileExtension('contrato.pdf'));
        self::assertSame('tar', AttachmentSync::fileExtension('backup.tar'));
        self::assertSame('', AttachmentSync::fileExtension('README'));
        self::assertSame('', AttachmentSync::fileExtension('ponto_final.'));
    }

    public function testNoteAttributesEncodeContentAndLinkToCase(): void
    {
        $attributes = SuiteCrmClient::noteAttributes('case-123', [
            'name' => 'GLPI #7 anexo: contrato.pdf',
            'description' => 'Arquivo anexado ao chamado GLPI #7',
            'filename' => 'contrato.pdf',
            'mime' => 'application/pdf',
            'content' => "%PDF-1.4\nconteúdo",
        ]);

        self::assertSame('GLPI #7 anexo: contrato.pdf', $attributes['name']);
        self::assertSame('contrato.pdf', $attributes['filename']);
        self::assertSame('application/pdf', $attributes['file_mime_type']);
        self::assertSame(base64_encode("%PDF-1.4\nconteúdo"), $attributes['filecontents']);
        self::assertSame('Cases', $attributes['parent_type']);
        self::assertSame('case-123', $attributes['parent_id']);
    }

    public function testNoteAttributesDefaults(): void
    {
        $attributes = SuiteCrmClient::noteAttributes('case-1', []);

        self::assertSame('', $attributes['name']);
        self::assertSame('', $attributes['filename']);
        self::assertSame('application/octet-stream', $attributes['file_mime_type']);
        self::assertSame('', $attributes['filecontents']);
    }
}
