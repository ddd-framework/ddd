<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted;

use DDD\Infrastructure\Untrusted\SafeXml;
use DDD\Infrastructure\Untrusted\UntrustedContentException;
use PHPUnit\Framework\TestCase;

/**
 * SafeXml's parse never collects libxml errors, never reports them, restores the caller's error handling, and reads
 * HTML as UTF-8 whatever charset the document declares.
 */
class SafeXmlTest extends TestCase
{
    public function testABrokenHtmlDocumentCollectsNoErrors(): void
    {
        $brokenDocuments = [
            'ampersands' => '<p>' . str_repeat('&', 512 * 1024),
            'controls' => '<p>' . str_repeat("a\x01", 256 * 1024),
        ];
        foreach ($brokenDocuments as $documentName => $html) {
            gc_collect_cycles();
            memory_reset_peak_usage();
            $memoryBefore = memory_get_usage();
            $startedAt = microtime(true);
            SafeXml::loadHtml($html);
            $peakGrowthBytes = memory_get_peak_usage() - $memoryBefore;

            // before: every error was kept in PHP memory (about 117 bytes each; 2 MB of `&` passed 128 MB)
            $this->assertLessThan(16 * 1024 * 1024, $peakGrowthBytes, $documentName . ': ' . round($peakGrowthBytes / 1048576, 1) . ' MB');
            $this->assertLessThan(1.0, microtime(true) - $startedAt, $documentName);
            $this->assertSame([], libxml_get_errors(), $documentName);
        }
    }

    public function testNoWarningLeaksAndTheCallersErrorHandlingIsRestored(): void
    {
        $reportedErrors = [];
        set_error_handler(static function (int $errorNumber, string $errorMessage) use (&$reportedErrors): bool {
            $reportedErrors[] = $errorMessage;
            return true;
        });
        $previousErrorHandling = libxml_use_internal_errors(true);
        try {
            SafeXml::loadHtml('<p>' . str_repeat('&', 1000) . '<b><i></b>');
            try {
                SafeXml::loadXml('<a>' . str_repeat('&', 1000) . '</a>');
                $this->fail('a broken XML document must be refused');
            } catch (UntrustedContentException) {
            }
            $this->assertTrue(libxml_use_internal_errors(true), 'the caller\'s internal error handling is restored');
            $this->assertSame([], libxml_get_errors(), 'the parses collect no error');
        } finally {
            libxml_use_internal_errors($previousErrorHandling);
            restore_error_handler();
        }
        $this->assertSame([], $reportedErrors);

        $previousErrorHandling = libxml_use_internal_errors(false);
        try {
            SafeXml::loadHtml('<p>&&&<b></i>');
            $this->assertFalse(libxml_use_internal_errors(false));
        } finally {
            libxml_use_internal_errors($previousErrorHandling);
        }
    }

    public function testHtmlIsReadAsUtf8WhateverCharsetItDeclares(): void
    {
        $declaringDocuments = [
            'entity-written meta charset' => '<meta charset="&#117;tf-7"><body><p>+ADw-b+AD4-bold Käse</p>',
            'entity-written http-equiv' => '<meta http-equiv="Content-Type" content="text/html; charset&#61;utf-7"><p>+ADw-b+AD4-bold Käse</p>',
            'plain meta charset' => '<meta charset="iso-8859-1"><p>+ADw-b+AD4-bold Käse</p>',
        ];
        foreach ($declaringDocuments as $documentName => $html) {
            $domDocument = SafeXml::loadHtml($html);
            $this->assertSame('+ADw-b+AD4-bold Käse', $domDocument->getElementsByTagName('p')->item(0)?->textContent, $documentName);
            $this->assertSame(0, $domDocument->getElementsByTagName('b')->length, $documentName);
        }
    }

    public function testInvalidUtf8IsReplacedAndNeverReadAsLatin1(): void
    {
        $domDocument = SafeXml::loadHtml("<body><p>bad \xC3 byte</p><p>Käse</p>");

        $this->assertSame("bad \u{FFFD} byte", $domDocument->getElementsByTagName('p')->item(0)?->textContent);
        $this->assertSame('Käse', $domDocument->getElementsByTagName('p')->item(1)?->textContent);
    }

    public function testTheReplacementLeavesTheCallersSubstituteCharacter(): void
    {
        $previousSubstituteCharacter = mb_substitute_character();
        mb_substitute_character('none');
        try {
            $this->assertSame("a\u{FFFD}b", SafeXml::loadHtml("<body><p>a\xFFb</p>")->getElementsByTagName('p')->item(0)?->textContent);
            $this->assertSame('none', mb_substitute_character());
        } finally {
            mb_substitute_character($previousSubstituteCharacter);
        }
    }

    public function testXmlKeepsItsGuarantees(): void
    {
        $this->assertSame('x', SafeXml::loadXml('<a><b>x</b></a>')->documentElement->textContent);
        $this->expectException(UntrustedContentException::class);
        SafeXml::loadXml('<?xml version="1.0"?><!DOCTYPE a [<!ENTITY x "y">]><a>&x;</a>');
    }

    public function testAReaderRefusesADoctypeInAnyEncoding(): void
    {
        $documentXml = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE a [<!ENTITY e "entity text">]><a>&e;</a>';
        $xmlReader = SafeXml::createReader("\xFF\xFE" . mb_convert_encoding($documentXml, 'UTF-16LE', 'UTF-8'));

        $this->expectException(UntrustedContentException::class);
        while (SafeXml::readNextNode($xmlReader)) {
            // the DOCTYPE node is refused before any element is read
        }
    }

    public function testAnEmptyDocumentIsRefusedBeforeTheParser(): void
    {
        $this->expectException(UntrustedContentException::class);
        SafeXml::createReader('');
    }
}
