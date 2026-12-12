<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted\Fixtures;

/**
 * A simplified CommonMark + GFM reader of the markdown {@see \DDD\Infrastructure\Untrusted\HtmlMarkdownConverter}
 * writes, for tests. It reads the containers (quote markers, list markers and their indentation), fenced code blocks
 * (backtick and tilde fences), tables, headings, rules and inline text with backslash escapes, and answers every place
 * where a CommonMark or GFM renderer could make something else than text of it:
 *
 * - raw HTML or an autolink: a `<` outside code, also a backslash-escaped one (a GFM autolink swallows the backslash);
 * - an `&` that is not one of the converter's entities (`&lt;`, `&gt;`, `&amp;`, `&#46;`, `&#58;`, `&#8203;`): text
 *   that a renderer would decode into other characters;
 * - a GFM extended autolink (cmark-gfm, pandoc's gfm): `www.` and `http(s)://` run to the next white space or `<` and
 *   must not end at a `<`; any other `scheme://` (`ftp://`) and an e-mail address (found after entities and escapes are
 *   decoded, as cmark-gfm does; also `mailto:` and `xmpp:`) is a link to a target that is not http(s);
 * - a link or an image: an unescaped `[` or `]` other than a link `[…](http(s)://…)` with a target of URL characters
 *   only, an unescaped `!`;
 * - a code span or a fence the converter did not write: an unescaped backtick or tilde in a text line;
 * - a table row the converter did not write: an unescaped `|` outside a table line, a line that follows a table row
 *   without a blank line, a delimiter row (`:--`, `--- | ---`) that is not the converter's under its header row;
 * - a fence that a renderer would not close where the converter did (content holding a run as long as the fence,
 *   content lines leaving the container, no blank line around it);
 * - a block opened by text: a line of text starting with `#`, `-`, `+`, `=`, `>`, `1.` or `1)`.
 *
 * Everything it accepts is text, the converter's emphasis, a link to an http(s) target, a heading, a rule, a list or
 * quote marker, a table or a fenced block; so markdown it accepts renders no link or image to another target and no
 * raw HTML in any CommonMark or GFM renderer (GFM autolinks included; linkify plugins that find more than GFM aside).
 */
class ConverterMarkdownChecker
{
    /** @var string A link target as the converter writes it */
    public const string LINK_TARGET_PATTERN = '#^https?://(?:[A-Za-z0-9\-._~:/?\#\[\]@!$*+,;=%]|&amp;)+$#';

    /** @var string[] The entities the converter writes in text */
    public const array CONVERTER_ENTITIES = ['&lt;', '&gt;', '&amp;', '&#46;', '&#58;', '&#8203;'];

    /** @var string A GFM table delimiter row */
    public const string DELIMITER_ROW_PATTERN = '/^\|?[ \t]*:?-+:?[ \t]*(\|[ \t]*:?-+:?[ \t]*)*\|?[ \t]*$/';

    /** @var string ASCII punctuation: what a backslash escapes */
    protected const string ASCII_PUNCTUATION = '!"#$%&\'()*+,-./:;<=>?@[\]^_`{|}~';

    /** @var string[] The violations found by the current reading */
    protected array $violations = [];

    /**
     * The places where a renderer could read the markdown as something other than text, links to http(s) targets and
     * the converter's blocks; empty when there are none.
     *
     * @param string $markdown
     * @return string[]
     */
    public static function findViolations(string $markdown): array
    {
        $converterMarkdownChecker = new static();
        $violations = [];
        $markdownLines = explode("\n", $markdown);
        $openFence = null;
        $openFenceContinuationPrefix = '';
        $previousStrippedLine = '';
        $previousLineWasTableRow = false;
        foreach ($markdownLines as $lineIndex => $markdownLine) {
            $lineName = 'line ' . ($lineIndex + 1) . ' ' . json_encode($markdownLine);
            if ($openFence !== null) {
                $closingLine = $openFenceContinuationPrefix . $openFence;
                if ($markdownLine === $closingLine || rtrim($markdownLine) === rtrim($closingLine)) {
                    $openFence = null;
                    $nextLine = $markdownLines[$lineIndex + 1] ?? null;
                    if ($nextLine !== null && static::stripContainerPrefix($nextLine) !== '') {
                        $violations[] = $lineName . ': no blank line after a fence';
                    }
                    $previousStrippedLine = '';
                    continue;
                }
                if (!str_starts_with($markdownLine, $openFenceContinuationPrefix)
                    && $markdownLine !== rtrim($openFenceContinuationPrefix)
                    && !($markdownLine === '' && trim($openFenceContinuationPrefix) === '')
                ) {
                    $violations[] = $lineName . ': a line of fenced code leaves its container';
                }
                preg_match_all('/`+|~+/', $markdownLine, $runMatches);
                foreach ($runMatches[0] as $runMatch) {
                    if ($runMatch[0] === $openFence[0] && strlen($runMatch) >= strlen($openFence)) {
                        $violations[] = $lineName . ': fenced code holds a run as long as its fence';
                    }
                }
                continue;
            }
            $prefixLength = static::findContainerPrefixLength($markdownLine);
            $containerPrefix = substr($markdownLine, 0, $prefixLength);
            $strippedLine = substr($markdownLine, $prefixLength);
            if (preg_match('/^(`{3,}|~{3,})(.*)$/', $strippedLine, $fenceMatches) === 1) {
                if ($fenceMatches[2] !== '') {
                    $violations[] = $lineName . ': a fence with an info string';
                }
                if ($fenceMatches[1][0] === '~') {
                    // the converter writes backtick fences only: a tilde fence came out of the page's text
                    $violations[] = $lineName . ': a tilde fence';
                }
                $opensItem = preg_match('/(^|\s)(-|\d{1,9}\.)\s$/', $containerPrefix) === 1;
                if ($previousStrippedLine !== '' && !$opensItem) {
                    $violations[] = $lineName . ': no blank line before a fence';
                }
                $openFence = $fenceMatches[1];
                $openFenceContinuationPrefix = (string)preg_replace('/[^\s>]/', ' ', $containerPrefix);
                $previousLineWasTableRow = false;
                continue;
            }
            $isTableRow = str_starts_with($strippedLine, '|');
            if ($previousLineWasTableRow && $strippedLine !== '' && !$isTableRow) {
                $violations[] = $lineName . ': a line runs into the table above it';
            }
            // the converter's delimiter row (`| --- |`, maybe cut by the cap) under its header row; text never starts with `|`
            $isConverterDelimiterRow = $previousLineWasTableRow && $isTableRow;
            if (!$isConverterDelimiterRow && preg_match(static::DELIMITER_ROW_PATTERN, $strippedLine) === 1) {
                $violations[] = $lineName . ': a delimiter row the converter did not write (a forged table)';
            }
            foreach (static::findAutolinkViolations($strippedLine) as $autolinkViolation) {
                $violations[] = $lineName . ': ' . $autolinkViolation;
            }
            foreach ($converterMarkdownChecker->findViolationsOfTextLine($strippedLine, $isTableRow) as $textViolation) {
                $violations[] = $lineName . ': ' . $textViolation;
            }
            $previousLineWasTableRow = $isTableRow;
            $previousStrippedLine = $strippedLine;
        }
        if ($openFence !== null) {
            $violations[] = 'a fence is never closed';
        }
        return $violations;
    }

    /**
     * The violations of one line of text (container prefix removed): a heading or rule, else text, links, emphasis
     * and in a table line the cell separators.
     *
     * @param string $line
     * @param bool $isTableRow
     * @return string[]
     */
    public function findViolationsOfTextLine(string $line, bool $isTableRow): array
    {
        $this->violations = [];
        if ($line === '' || $line === '***' || preg_match('/^\|( --- \|)+$/', $line) === 1) {
            return [];
        }
        $headingLength = preg_match('/^#{1,6} /', $line, $headingMatches) === 1 ? strlen($headingMatches[0]) : 0;
        $text = substr($line, $headingLength);
        if (!$isTableRow && $text !== '' && (str_contains('#-+=>', $text[0]) || preg_match('/^\d{1,9}[.)]/', $text) === 1)) {
            $this->violations[] = 'text opens a block';
        }
        $textLength = strlen($text);
        $position = 0;
        while ($position < $textLength) {
            $position = $this->readInline($text, $position, $isTableRow, false);
        }
        return $this->violations;
    }

    /**
     * Reads one inline piece at $position and answers the position after it; a violation is added to the reading's.
     */
    protected function readInline(string $text, int $position, bool $isTableRow, bool $isLinkText): int
    {
        $character = $text[$position];
        if ($character === '\\') {
            if ($position + 1 >= strlen($text)) {
                $this->violations[] = 'a backslash ends the line (a hard line break)';
                return $position + 1;
            }
            if ($text[$position + 1] === '<' || $text[$position + 1] === '>') {
                $this->violations[] = 'a backslash-escaped ' . $text[$position + 1] . ' at ' . $position . ' (a GFM autolink swallows the backslash)';
            }
            return str_contains(static::ASCII_PUNCTUATION, $text[$position + 1]) ? $position + 2 : $position + 1;
        }
        if ($character === '&') {
            foreach (static::CONVERTER_ENTITIES as $converterEntity) {
                if (substr_compare($text, $converterEntity, $position, strlen($converterEntity)) === 0) {
                    return $position + strlen($converterEntity);
                }
            }
        }
        if ($character === '[' && !$isLinkText) {
            return $this->readLink($text, $position, $isTableRow);
        }
        if ($character === '|' && $isTableRow && !$isLinkText) {
            return $position + 1;
        }
        if (str_contains('<>`~!&_()[]|', $character)) {
            $this->violations[] = 'unescaped ' . $character . ' at ' . $position;
        }
        return $position + 1;
    }

    /**
     * Reads a link `[text](target)` at $position: its text is read like any text (no link inside), its target must
     * be an http(s) URL of URL characters only.
     */
    protected function readLink(string $text, int $position, bool $isTableRow): int
    {
        $textLength = strlen($text);
        $linkTextPosition = $position + 1;
        while ($linkTextPosition < $textLength && $text[$linkTextPosition] !== ']') {
            $linkTextPosition = $this->readInline($text, $linkTextPosition, $isTableRow, true);
        }
        if ($linkTextPosition >= $textLength || ($text[$linkTextPosition + 1] ?? '') !== '(') {
            $this->violations[] = 'a [ that is no link at ' . $position;
            return $linkTextPosition + 1;
        }
        $targetEnd = strpos($text, ')', $linkTextPosition + 2);
        if ($targetEnd === false) {
            $this->violations[] = 'a link without the end of its target at ' . $position;
            return $textLength;
        }
        $linkTarget = substr($text, $linkTextPosition + 2, $targetEnd - $linkTextPosition - 2);
        if (preg_match(static::LINK_TARGET_PATTERN, $linkTarget) !== 1) {
            $this->violations[] = 'a link target that is no encoded http(s) URL: ' . $linkTarget;
        }
        return $targetEnd + 1;
    }

    /**
     * The GFM extended autolinks of a line of text (the converter's link targets left out) that a renderer would make
     * a link to a target other than http(s), or that end at a `<` (whose escape they swallowed).
     *
     * @param string $line
     * @return string[]
     */
    public static function findAutolinkViolations(string $line): array
    {
        $violations = [];
        $text = static::removeConverterLinkTargets($line);
        // `www.` and http(s):// run to the next white space or `<`; cmark-gfm and pandoc read them in the source
        preg_match_all('#www\.|https?://#i', $text, $autolinkMatches, PREG_OFFSET_CAPTURE);
        foreach ($autolinkMatches[0] as [$autolinkStart, $autolinkOffset]) {
            $autolinkLength = strcspn($text, " \t<", $autolinkOffset);
            if (($text[$autolinkOffset + $autolinkLength] ?? '') === '<') {
                $violations[] = 'an autolink at ' . $autolinkOffset . ' runs into a <';
            }
        }
        // cmark-gfm takes the letters before `://` as the scheme, other readers may take digits, `+`, `.`, `-` too
        preg_match_all('#(?<![a-z0-9+.\-])([a-z0-9+.\-]*)://#i', $text, $schemeMatches);
        foreach ($schemeMatches[1] as $scheme) {
            preg_match('/[a-z]*$/i', $scheme, $letterSchemeMatches);
            if (!in_array(strtolower($scheme), ['http', 'https'], true) || !in_array(strtolower($letterSchemeMatches[0]), ['http', 'https'], true)) {
                $violations[] = 'a ' . $scheme . ':// autolink';
            }
        }
        // cmark-gfm finds e-mail addresses (and `mailto:`, `xmpp:`) in the text after escapes and entities are decoded
        $decodedText = html_entity_decode(
            (string)preg_replace('/\\\\([!-\/:-@\[-`{-~])/', '$1', $text),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );
        if (preg_match('/[A-Za-z0-9._+\-]@[A-Za-z0-9_\-]/', $decodedText) === 1) {
            $violations[] = 'an e-mail autolink (mailto:)';
        }
        return $violations;
    }

    /**
     * A line without the converter's link targets (`](…)` after an unescaped `]`): their characters are no text.
     */
    public static function removeConverterLinkTargets(string $line): string
    {
        $text = '';
        $offset = 0;
        $lineLength = strlen($line);
        while ($offset < $lineLength) {
            $targetStart = strpos($line, '](', $offset);
            while ($targetStart !== false && strspn(strrev(substr($line, 0, $targetStart)), '\\') % 2 === 1) {
                $targetStart = strpos($line, '](', $targetStart + 1);
            }
            if ($targetStart === false) {
                return $text . substr($line, $offset);
            }
            $text .= substr($line, $offset, $targetStart - $offset) . '] ';
            $targetEnd = strpos($line, ')', $targetStart);
            $offset = $targetEnd === false ? $lineLength : $targetEnd + 1;
        }
        return $text;
    }

    /**
     * The length of the container prefix of a line as the converter writes it: quote markers (`> `, or `>` alone),
     * list markers (`- `, `1. `) and the indentation of item content.
     */
    public static function findContainerPrefixLength(string $line): int
    {
        preg_match('/^(?:> ?|>$| +|- |\d{1,9}\. )*/', $line, $prefixMatches);
        return strlen($prefixMatches[0]);
    }

    public static function stripContainerPrefix(string $line): string
    {
        return substr($line, static::findContainerPrefixLength($line));
    }
}
