<?php

declare(strict_types=1);

namespace DDD\Tools\Knowledge;

/**
 * A class, interface, trait or enum as its source declares it: its parents and the members its body declares itself
 * (inherited members are not part of it). A member key is `name()` for a method, `$name` for a property (promoted
 * constructor properties included) and `NAME` for a constant or an enum case.
 */
class KnowledgePhpClass
{
    /** @var string[] The short names of the class it extends, the interfaces it implements and the traits it uses */
    public array $parentNames = [];

    /** @var bool[] Whether each declared member is public, by member key */
    protected array $publicFlagsByMemberKey = [];

    public function __construct(public string $name)
    {
    }

    public function addParentName(string $parentName): void
    {
        $shortName = (string)preg_replace('/^.*\\\\/', '', $parentName);
        if ($shortName !== '' && !in_array($shortName, $this->parentNames, true)) {
            $this->parentNames[] = $shortName;
        }
    }

    public function addMember(string $memberKey, bool $isPublic): void
    {
        $this->publicFlagsByMemberKey[$memberKey] = $isPublic || ($this->publicFlagsByMemberKey[$memberKey] ?? false);
    }

    /** @return string[] The keys of the public members, in declaration order */
    public function getPublicMemberKeys(): array
    {
        return array_map('strval', array_keys(array_filter($this->publicFlagsByMemberKey)));
    }

    /** Whether the body declares the member, of any visibility (method names compare case-insensitively, as PHP does) */
    public function declaresMember(string $memberKey): bool
    {
        if (isset($this->publicFlagsByMemberKey[$memberKey])) {
            return true;
        }
        if (!str_ends_with($memberKey, '()')) {
            return false;
        }
        foreach (array_keys($this->publicFlagsByMemberKey) as $declaredMemberKey) {
            if (strcasecmp((string)$declaredMemberKey, $memberKey) === 0) {
                return true;
            }
        }
        return false;
    }

    /** The symbol of a member as the knowledge names it: `Class::method()`, `Class::$property`, `Class::CONSTANT` */
    public function buildMemberSymbol(string $memberKey): string
    {
        return $this->name . '::' . $memberKey;
    }
}
