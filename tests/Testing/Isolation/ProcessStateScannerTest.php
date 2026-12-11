<?php

declare(strict_types=1);

namespace DDD\Tests\Testing\Isolation;

use DDD\Testing\Isolation\ProcessStateClassification;
use DDD\Testing\Isolation\ProcessStateFinding;
use DDD\Testing\Isolation\ProcessStateFindings;
use DDD\Testing\Isolation\ProcessStateReflector;
use DDD\Testing\Isolation\ProcessStateScanner;
use DDD\Tests\Testing\Isolation\Fixtures\NeverLoadedStateHolder;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ProcessStateScannerTest extends TestCase
{
    public function testTheScanReportsStateOfAFileNeverLoaded(): void
    {
        $this->assertFalse(class_exists(NeverLoadedStateHolder::class, false), 'precondition: the fixture is not loaded');
        $processStateFindings = $this->scanFixture();
        $this->assertFalse(class_exists(NeverLoadedStateHolder::class, false), 'the scan loads nothing');

        $fixtureClass = NeverLoadedStateHolder::class;
        $identifiersByKind = [];
        foreach ($processStateFindings->getElements() as $processStateFinding) {
            $identifiersByKind[$processStateFinding->kind][] = $processStateFinding->identifier;
        }
        $this->assertEqualsCanonicalizing(
            [
                $fixtureClass . '::$cachedRowsById',
                $fixtureClass . '::$secondProperty',
                $fixtureClass . '::$instance',
                'DDD\Tests\Testing\Isolation\Fixtures\class@anonymous1::$anonymousCounter',
            ],
            $identifiersByKind[ProcessStateFinding::KIND_STATIC_PROPERTY]
        );
        $this->assertEqualsCanonicalizing(
            [
                $fixtureClass . '::findRow()::$rowsByIdOfMethod',
                $fixtureClass . '::findRow()::$hitCount',
                $fixtureClass . '::findRow()::$closureMemo',
                'neverLoadedFunction()::$callCount',
            ],
            $identifiersByKind[ProcessStateFinding::KIND_FUNCTION_STATIC_VARIABLE]
        );
        $this->assertSame(
            ['tests/Testing/Isolation/Fixtures/NeverLoadedStateHolder.php:18'],
            $identifiersByKind[ProcessStateFinding::KIND_DEFAULT_SCOPE_REFERENCE]
        );
    }

    public function testAnUnclassifiedFindingIsReportedAndAWildcardClassifiesAClass(): void
    {
        $processStateClassification = new ProcessStateClassification();
        $processStateClassification->classify(
            NeverLoadedStateHolder::class . '::$*',
            ProcessStateClassification::CATEGORY_RESET_ON_SCOPE_CHANGE,
            'fixture'
        );
        $unclassifiedIdentifiers = [];
        foreach ($this->scanFixture()->getElements() as $processStateFinding) {
            if ($processStateFinding->kind !== ProcessStateFinding::KIND_DEFAULT_SCOPE_REFERENCE
                && $processStateClassification->findCategory($processStateFinding->identifier) === null) {
                $unclassifiedIdentifiers[] = $processStateFinding->identifier;
            }
        }
        $this->assertContains(NeverLoadedStateHolder::class . '::findRow()::$rowsByIdOfMethod', $unclassifiedIdentifiers);
        $this->assertNotContains(NeverLoadedStateHolder::class . '::$cachedRowsById', $unclassifiedIdentifiers);
    }

    public function testAnEntryNeedsAReasonAndOneCategory(): void
    {
        $processStateClassification = new ProcessStateClassification();
        $processStateClassification->classify('A::$b', ProcessStateClassification::CATEGORY_TENANT_NEUTRAL, 'code only');
        try {
            $processStateClassification->classify('A::$b', ProcessStateClassification::CATEGORY_KEYED_BY_SCOPE, 'other');
            $this->fail('a contradicting entry is refused');
        } catch (InvalidArgumentException) {
        }
        $this->expectException(InvalidArgumentException::class);
        $processStateClassification->classify('A::$c', ProcessStateClassification::CATEGORY_TENANT_NEUTRAL, ' ');
    }

    public function testReflectionReportsTraitStaticsUnderTheTrait(): void
    {
        $processStateFindings = (new ProcessStateReflector())->reflectLoadedStaticProperties(['DDD\Infrastructure\Traits\Serializer\\']);
        $this->assertTrue($processStateFindings->contains('DDD\Infrastructure\Traits\Serializer\SerializerTrait::$toonEnabledSerialization')
            || !trait_exists('DDD\Infrastructure\Traits\Serializer\SerializerTrait', false));
        foreach ($processStateFindings->getElements() as $processStateFinding) {
            $this->assertStringNotContainsString('DefaultObject::$toonEnabledSerialization', $processStateFinding->identifier);
        }
    }

    protected function scanFixture(): ProcessStateFindings
    {
        $packageRootDirectory = dirname(__DIR__, 3);
        return (new ProcessStateScanner())->scanDirectories([__DIR__ . '/Fixtures'], $packageRootDirectory);
    }
}
