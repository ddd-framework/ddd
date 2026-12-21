<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Common\Files;

use DDD\Domain\Common\Entities\Files\Sources\FileFacts;
use DDD\Domain\Common\Entities\MediaItems\AIImageKind;
use PHPUnit\Framework\TestCase;

/**
 * The facts of an AI picture name the model beside its mark when the source's record holds it, so a host can record
 * the origin ("AI · <model>"); a source that does not know leaves it null.
 */
class FileFactsAIModelNameTest extends TestCase
{
    public function testTheModelNameIsUnknownUntilASourceSetsIt(): void
    {
        $fileFacts = new FileFacts();

        self::assertNull($fileFacts->aiModelName);
        self::assertNull($fileFacts->aiImageKind);
    }

    public function testTheModelNameTravelsBesideTheMark(): void
    {
        $fileFacts = new FileFacts();
        $fileFacts->aiImageKind = AIImageKind::GENERATED;
        $fileFacts->aiModelName = 'gpt-image-1';

        $serializedFacts = $fileFacts->toObject();

        self::assertSame(AIImageKind::GENERATED, $serializedFacts['aiImageKind']);
        self::assertSame('gpt-image-1', $serializedFacts['aiModelName']);
    }
}
