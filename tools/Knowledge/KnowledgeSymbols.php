<?php

declare(strict_types=1);

namespace DDD\Tools\Knowledge;

/**
 * A set of symbol names (class names, command names, exported names), each with where it came from.
 */
class KnowledgeSymbols
{
    /** @var string[] The origin of each symbol (a file, `public-api.json ./admin`), by symbol */
    protected array $originsBySymbol = [];

    public function addSymbol(string $symbol, string $origin = ''): void
    {
        if ($symbol !== '' && !isset($this->originsBySymbol[$symbol])) {
            $this->originsBySymbol[$symbol] = $origin;
        }
    }

    public function hasSymbol(string $symbol): bool
    {
        return isset($this->originsBySymbol[$symbol]);
    }

    public function findOriginOfSymbol(string $symbol): ?string
    {
        return $this->originsBySymbol[$symbol] ?? null;
    }

    /** @return string[] The symbols, sorted */
    public function getSymbols(): array
    {
        $symbols = array_map('strval', array_keys($this->originsBySymbol));
        sort($symbols, SORT_STRING);
        return $symbols;
    }

    public function count(): int
    {
        return count($this->originsBySymbol);
    }
}
