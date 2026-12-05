<?php

declare(strict_types=1);

namespace DDD\Domain\Base\Entities\QueryOptions;

/**
 * Which parts of the QueryOptions grammar a surface needs ({@see QueryOptionsSyntax::getSyntaxDocumentation()}): the
 * families its tools or endpoints show, and whether any shown filter can use the fulltext operators or dot-notation.
 * A surface whose tools hide `expand` / `select` (or offer no fulltext column) gets a shorter block without them — the
 * text a model reads every turn, and the examples it imitates.
 *
 * A plain class, not a DDD value object: it is built where no container exists (the agent's context, a schema build)
 * and is never serialized or persisted.
 */
class QueryOptionsSyntaxScope
{
    /** @var bool A tool or endpoint shows `filters` */
    public bool $showsFilters = false;

    /** @var bool A tool or endpoint shows `orderBy` */
    public bool $showsOrderBy = false;

    /** @var bool A tool or endpoint shows `expand` */
    public bool $showsExpand = false;

    /** @var bool A tool or endpoint shows `select` */
    public bool $showsSelect = false;

    /** @var bool A shown filter property supports `ft` / `fb` ({@see FiltersDefinition::$supportsFulltext}) */
    public bool $showsFulltext = false;

    /** @var bool A shown filter or sort property is a path into a relation (`relation.field`) */
    public bool $showsDottedPaths = false;

    /** Every family, fulltext and dot-notation: the whole grammar (OpenApi, an external MCP server). */
    public static function forEverything(): static
    {
        $queryOptionsSyntaxScope = new static();
        $queryOptionsSyntaxScope->showsFilters = true;
        $queryOptionsSyntaxScope->showsOrderBy = true;
        $queryOptionsSyntaxScope->showsExpand = true;
        $queryOptionsSyntaxScope->showsSelect = true;
        $queryOptionsSyntaxScope->showsFulltext = true;
        $queryOptionsSyntaxScope->showsDottedPaths = true;
        return $queryOptionsSyntaxScope;
    }

    /** A new scope that shows what this one or the other one shows (two tools, two packages). */
    public function mergedWith(QueryOptionsSyntaxScope $otherQueryOptionsSyntaxScope): static
    {
        $mergedQueryOptionsSyntaxScope = new static();
        $mergedQueryOptionsSyntaxScope->showsFilters = $this->showsFilters || $otherQueryOptionsSyntaxScope->showsFilters;
        $mergedQueryOptionsSyntaxScope->showsOrderBy = $this->showsOrderBy || $otherQueryOptionsSyntaxScope->showsOrderBy;
        $mergedQueryOptionsSyntaxScope->showsExpand = $this->showsExpand || $otherQueryOptionsSyntaxScope->showsExpand;
        $mergedQueryOptionsSyntaxScope->showsSelect = $this->showsSelect || $otherQueryOptionsSyntaxScope->showsSelect;
        $mergedQueryOptionsSyntaxScope->showsFulltext = $this->showsFulltext || $otherQueryOptionsSyntaxScope->showsFulltext;
        $mergedQueryOptionsSyntaxScope->showsDottedPaths = $this->showsDottedPaths || $otherQueryOptionsSyntaxScope->showsDottedPaths;
        return $mergedQueryOptionsSyntaxScope;
    }

    /** Whether everything the other scope shows is shown here too (its grammar is already covered by this one's). */
    public function covers(QueryOptionsSyntaxScope $otherQueryOptionsSyntaxScope): bool
    {
        return ($this->showsFilters || !$otherQueryOptionsSyntaxScope->showsFilters)
            && ($this->showsOrderBy || !$otherQueryOptionsSyntaxScope->showsOrderBy)
            && ($this->showsExpand || !$otherQueryOptionsSyntaxScope->showsExpand)
            && ($this->showsSelect || !$otherQueryOptionsSyntaxScope->showsSelect)
            && ($this->showsFulltext || !$otherQueryOptionsSyntaxScope->showsFulltext)
            && ($this->showsDottedPaths || !$otherQueryOptionsSyntaxScope->showsDottedPaths);
    }

    /** Whether any family is shown (no family: no grammar block at all). */
    public function showsAnyFamily(): bool
    {
        return $this->showsFilters || $this->showsOrderBy || $this->showsExpand || $this->showsSelect;
    }
}
