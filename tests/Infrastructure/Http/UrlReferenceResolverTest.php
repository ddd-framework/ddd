<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Http;

use DDD\Infrastructure\Http\UrlReferenceResolver;
use PHPUnit\Framework\TestCase;

/**
 * RFC 3986 section 5.2 reference resolution, checked against the examples of section 5.4.
 */
class UrlReferenceResolverTest extends TestCase
{
    protected const string RFC_BASE_URI = 'http://a/b/c/d;p?q';

    /** RFC 3986 5.4.1 */
    public const array NORMAL_EXAMPLES = [
        'g:h' => 'g:h',
        'g' => 'http://a/b/c/g',
        './g' => 'http://a/b/c/g',
        'g/' => 'http://a/b/c/g/',
        '/g' => 'http://a/g',
        '//g' => 'http://g',
        '?y' => 'http://a/b/c/d;p?y',
        'g?y' => 'http://a/b/c/g?y',
        '#s' => 'http://a/b/c/d;p?q#s',
        'g#s' => 'http://a/b/c/g#s',
        'g?y#s' => 'http://a/b/c/g?y#s',
        ';x' => 'http://a/b/c/;x',
        'g;x' => 'http://a/b/c/g;x',
        'g;x?y#s' => 'http://a/b/c/g;x?y#s',
        '' => 'http://a/b/c/d;p?q',
        '.' => 'http://a/b/c/',
        './' => 'http://a/b/c/',
        '..' => 'http://a/b/',
        '../' => 'http://a/b/',
        '../g' => 'http://a/b/g',
        '../..' => 'http://a/',
        '../../' => 'http://a/',
        '../../g' => 'http://a/g',
    ];

    /** RFC 3986 5.4.2 (strict parser) */
    public const array ABNORMAL_EXAMPLES = [
        '../../../g' => 'http://a/g',
        '../../../../g' => 'http://a/g',
        '/./g' => 'http://a/g',
        '/../g' => 'http://a/g',
        'g.' => 'http://a/b/c/g.',
        '.g' => 'http://a/b/c/.g',
        'g..' => 'http://a/b/c/g..',
        '..g' => 'http://a/b/c/..g',
        './../g' => 'http://a/b/g',
        './g/.' => 'http://a/b/c/g/',
        'g/./h' => 'http://a/b/c/g/h',
        'g/../h' => 'http://a/b/c/h',
        'g;x=1/./y' => 'http://a/b/c/g;x=1/y',
        'g;x=1/../y' => 'http://a/b/c/y',
        'g?y/./x' => 'http://a/b/c/g?y/./x',
        'g?y/../x' => 'http://a/b/c/g?y/../x',
        'g#s/./x' => 'http://a/b/c/g#s/./x',
        'g#s/../x' => 'http://a/b/c/g#s/../x',
        'http:g' => 'http:g',
    ];

    public function testTheNormalExamplesOfRfc3986Resolve(): void
    {
        foreach (static::NORMAL_EXAMPLES as $reference => $expectedTarget) {
            $this->assertSame($expectedTarget, UrlReferenceResolver::resolveReference(static::RFC_BASE_URI, (string)$reference), (string)$reference);
        }
    }

    public function testTheAbnormalExamplesOfRfc3986Resolve(): void
    {
        foreach (static::ABNORMAL_EXAMPLES as $reference => $expectedTarget) {
            $this->assertSame($expectedTarget, UrlReferenceResolver::resolveReference(static::RFC_BASE_URI, (string)$reference), (string)$reference);
        }
    }

    public function testAQueryOnlyReferenceKeepsThePathOfTheBase(): void
    {
        $this->assertSame('https://example.com/landing?page=2', UrlReferenceResolver::resolveReference('https://example.com/landing?page=1', '?page=2'));
        $this->assertSame('https://example.com/landing?page=1#top', UrlReferenceResolver::resolveReference('https://example.com/landing?page=1', '#top'));
        $this->assertSame('https://example.com/x', UrlReferenceResolver::resolveReference('https://example.com', 'x'));
        $this->assertSame('https://cdn.example.org/a', UrlReferenceResolver::resolveReference('https://example.com/b/c', '//cdn.example.org/a'));
    }

    public function testABaseWithoutSchemeResolvesNothing(): void
    {
        $this->assertNull(UrlReferenceResolver::resolveReference('/relative/base', 'g'));
        $this->assertSame('/a/g', UrlReferenceResolver::removeDotSegments('/a/b/../g'));
        $this->assertSame('mid/6', UrlReferenceResolver::removeDotSegments('mid/content=5/../6'));
    }
}
