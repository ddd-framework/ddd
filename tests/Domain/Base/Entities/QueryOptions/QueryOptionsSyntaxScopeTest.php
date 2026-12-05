<?php

declare(strict_types=1);

namespace DDD\Tests\Domain\Base\Entities\QueryOptions;

use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsSyntax;
use DDD\Domain\Base\Entities\QueryOptions\QueryOptionsSyntaxScope;
use PHPUnit\Framework\TestCase;

/**
 * The QueryOptions grammar for a scope: without one the whole block as before; with one only the families it shows,
 * fulltext and dot-notation only where a shown property can use them; nothing when no family is shown.
 */
class QueryOptionsSyntaxScopeTest extends TestCase
{
    public function testWithoutAScopeTheWholeGrammarIsDocumented(): void
    {
        $documentation = QueryOptionsSyntax::getSyntaxDocumentation();
        $this->assertSame($documentation, QueryOptionsSyntax::getSyntaxDocumentation(QueryOptionsSyntaxScope::forEverything()));
        foreach (['### filters', '### orderBy', '### expand', '### select', '`ft`', 'business.name ft', 'nameScore desc', 'foo.bar_baz'] as $expectedText) {
            $this->assertStringContainsString($expectedText, $documentation);
        }
    }

    public function testANarrowScopeLeavesOutHiddenFamiliesFulltextAndDotNotation(): void
    {
        $queryOptionsSyntaxScope = new QueryOptionsSyntaxScope();
        $queryOptionsSyntaxScope->showsFilters = true;
        $queryOptionsSyntaxScope->showsOrderBy = true;
        $documentation = QueryOptionsSyntax::getSyntaxDocumentation($queryOptionsSyntaxScope);

        $this->assertStringContainsString('(`filters`, `orderBy`)', $documentation);
        $this->assertStringContainsString("someStatus in ['UPCOMING','RUNNING']", $documentation);
        $this->assertStringContainsString("isDraft eq 'true'", $documentation);
        foreach (['### expand', '### select', ' ft ', ' fb ', '`ft`', 'Fulltext', 'Score', 'someEntity.subEntity', 'business.', 'dot-notation:'] as $leftOutText) {
            $this->assertStringNotContainsString($leftOutText, $documentation, $leftOutText);
        }
        $this->assertLessThan(strlen(QueryOptionsSyntax::getSyntaxDocumentation()) / 2, strlen($documentation));
    }

    public function testFulltextAndDotNotationComeBackOnlyWhenAShownPropertyUsesThem(): void
    {
        $fulltextScope = new QueryOptionsSyntaxScope();
        $fulltextScope->showsFilters = true;
        $fulltextScope->showsFulltext = true;
        $fulltextDocumentation = QueryOptionsSyntax::getSyntaxDocumentation($fulltextScope);
        $this->assertStringContainsString("name ft 'berlin brandenburg'", $fulltextDocumentation);
        $this->assertStringNotContainsString('business.name ft', $fulltextDocumentation);

        $dottedScope = new QueryOptionsSyntaxScope();
        $dottedScope->showsOrderBy = true;
        $mergedScope = $dottedScope->mergedWith($fulltextScope);
        $mergedScope->showsDottedPaths = true;
        $mergedDocumentation = QueryOptionsSyntax::getSyntaxDocumentation($mergedScope);
        $this->assertStringContainsString('business.name ft', $mergedDocumentation);
        $this->assertStringContainsString('business.nameScore desc', $mergedDocumentation);
        $this->assertTrue($mergedScope->covers($fulltextScope));
        $this->assertFalse($fulltextScope->covers($mergedScope));
        $this->assertTrue(QueryOptionsSyntaxScope::forEverything()->covers($mergedScope));
    }

    public function testNoFamilyMeansNoBlock(): void
    {
        $this->assertFalse((new QueryOptionsSyntaxScope())->showsAnyFamily());
        $this->assertSame('', QueryOptionsSyntax::getSyntaxDocumentation(new QueryOptionsSyntaxScope()));
    }
}
