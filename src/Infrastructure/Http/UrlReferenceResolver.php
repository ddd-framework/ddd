<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Http;

/**
 * Resolves a URI reference against a base URI exactly as RFC 3986 section 5.2 says: query-only (`?page=2`) and
 * fragment-only (`#top`) references keep the base path, network-path references (`//host/x`) keep the base scheme,
 * relative paths merge with the base path, and dot segments are removed (5.2.4). Used for HTTP `Location` headers,
 * HTML meta refreshes and links of foreign pages; the caller decides which schemes it accepts.
 *
 * Pure string work: nothing is resolved in DNS, nothing is fetched, nothing is percent-decoded.
 */
class UrlReferenceResolver
{
    /** @var string RFC 3986 Appendix B: the components of a URI reference (groups 2 scheme, 4 authority, 5 path, 7 query, 9 fragment) */
    public const string URI_REFERENCE_PATTERN = '~^(([^:/?#]+):)?(//([^/?#]*))?([^?#]*)(\?([^#]*))?(#(.*))?$~s';

    /**
     * The target URI of `$reference` against `$baseUrl` (RFC 3986 5.2.2, strict: a reference with a scheme keeps it,
     * `http:g` stays `http:g`).
     *
     * @param string $baseUrl an absolute URI (with a scheme)
     * @param string $reference the reference as written (relative or absolute)
     * @return string|null null when the base has no scheme
     */
    public static function resolveReference(string $baseUrl, string $reference): ?string
    {
        if (preg_match(static::URI_REFERENCE_PATTERN, $baseUrl, $baseMatches, PREG_UNMATCHED_AS_NULL) !== 1
            || $baseMatches[2] === null
            || preg_match(static::URI_REFERENCE_PATTERN, $reference, $referenceMatches, PREG_UNMATCHED_AS_NULL) !== 1
        ) {
            return null;
        }
        [$baseScheme, $baseAuthority, $basePath, $baseQuery] = [$baseMatches[2], $baseMatches[4] ?? null, $baseMatches[5] ?? '', $baseMatches[7] ?? null];
        [$referenceScheme, $referenceAuthority, $referencePath, $referenceQuery, $referenceFragment]
            = [$referenceMatches[2] ?? null, $referenceMatches[4] ?? null, $referenceMatches[5] ?? '', $referenceMatches[7] ?? null, $referenceMatches[9] ?? null];
        if ($referenceScheme !== null) {
            $targetScheme = $referenceScheme;
            $targetAuthority = $referenceAuthority;
            $targetPath = static::removeDotSegments($referencePath);
            $targetQuery = $referenceQuery;
        } else {
            if ($referenceAuthority !== null) {
                $targetAuthority = $referenceAuthority;
                $targetPath = static::removeDotSegments($referencePath);
                $targetQuery = $referenceQuery;
            } else {
                if ($referencePath === '') {
                    $targetPath = $basePath;
                    $targetQuery = $referenceQuery ?? $baseQuery;
                } else {
                    $targetPath = str_starts_with($referencePath, '/')
                        ? static::removeDotSegments($referencePath)
                        : static::removeDotSegments(static::mergePaths($baseAuthority, $basePath, $referencePath));
                    $targetQuery = $referenceQuery;
                }
                $targetAuthority = $baseAuthority;
            }
            $targetScheme = $baseScheme;
        }
        return $targetScheme . ':'
            . ($targetAuthority !== null ? '//' . $targetAuthority : '')
            . $targetPath
            . ($targetQuery !== null ? '?' . $targetQuery : '')
            . ($referenceFragment !== null ? '#' . $referenceFragment : '');
    }

    /**
     * Removes the `.` and `..` segments of a path (RFC 3986 5.2.4); a `..` above the root is dropped.
     *
     * @param string $path a path without query and fragment
     * @return string
     */
    public static function removeDotSegments(string $path): string
    {
        $remainingInput = $path;
        $output = '';
        while ($remainingInput !== '') {
            if (str_starts_with($remainingInput, '../')) {
                $remainingInput = substr($remainingInput, 3);
            } elseif (str_starts_with($remainingInput, './')) {
                $remainingInput = substr($remainingInput, 2);
            } elseif (str_starts_with($remainingInput, '/./')) {
                $remainingInput = substr($remainingInput, 2);
            } elseif ($remainingInput === '/.') {
                $remainingInput = '/';
            } elseif (str_starts_with($remainingInput, '/../')) {
                $remainingInput = substr($remainingInput, 3);
                $output = static::removeLastSegment($output);
            } elseif ($remainingInput === '/..') {
                $remainingInput = '/';
                $output = static::removeLastSegment($output);
            } elseif ($remainingInput === '.' || $remainingInput === '..') {
                $remainingInput = '';
            } else {
                $segmentEnd = strpos($remainingInput, '/', 1);
                if ($segmentEnd === false) {
                    $output .= $remainingInput;
                    $remainingInput = '';
                } else {
                    $output .= substr($remainingInput, 0, $segmentEnd);
                    $remainingInput = substr($remainingInput, $segmentEnd);
                }
            }
        }
        return $output;
    }

    /**
     * RFC 3986 5.2.3: a relative path appended to the base path without its last segment.
     *
     * @param string|null $baseAuthority
     * @param string $basePath
     * @param string $referencePath
     * @return string
     */
    protected static function mergePaths(?string $baseAuthority, string $basePath, string $referencePath): string
    {
        if ($baseAuthority !== null && $basePath === '') {
            return '/' . $referencePath;
        }
        $lastSlashPosition = strrpos($basePath, '/');
        return $lastSlashPosition === false ? $referencePath : substr($basePath, 0, $lastSlashPosition + 1) . $referencePath;
    }

    protected static function removeLastSegment(string $output): string
    {
        $lastSlashPosition = strrpos($output, '/');
        return $lastSlashPosition === false ? '' : substr($output, 0, $lastSlashPosition);
    }
}
