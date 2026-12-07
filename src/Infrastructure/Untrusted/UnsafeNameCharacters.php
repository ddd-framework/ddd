<?php

declare(strict_types=1);

namespace DDD\Infrastructure\Untrusted;

/**
 * The character rule of names people read: file, folder, drive and connection names, paths. A name from outside (a
 * drive's item, a model's argument) may hold characters that make `Invoice<U+202E>fdp.exe` show as `Invoiceexe.pdf`,
 * render blank or carry invisible text for a model. Two uses:
 *
 * - **refuse** a new or changed name that holds one ({@see findUnsafeNameCharactersReason()}, reason code
 *   {@see REASON_CODE}); a stored name that holds one stays usable;
 * - **escape** a name, or a line built from names, before people read it (consent cards, refusals, lists):
 *   {@see escapeUnsafeNameCharacters()} writes each such character visibly as `<U+202E>`. A line without one is
 *   returned byte-identical, so its hash does not change.
 *
 * The rule is the one of the drive packages (their `DriveNode`): same patterns, same texts, byte-identical results.
 * Pure functions, no state.
 */
class UnsafeNameCharacters
{
    /**
     * @var string Characters a new or changed name never takes: C0 and C1 controls and DEL, the text-direction
     *     controls (U+200E, U+200F, U+061C, U+202A–U+202E, U+2066–U+2069), the line and paragraph separators (U+2028,
     *     U+2029), the invisible characters (U+200B, U+2060, U+FEFF, U+180E) and the tag characters (U+E0000–U+E007F,
     *     invisible ASCII for a model). Allowed: the joiners U+200C and U+200D (Persian and Indic names, emoji
     *     sequences) and the emoji variation selectors U+FE0E and U+FE0F.
     */
    public const string UNSAFE_NAME_CHARACTERS_PATTERN = '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{180E}\x{200B}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}\x{E0000}-\x{E007F}]/u';

    /** @var string The reason code of a new name refused by {@see UNSAFE_NAME_CHARACTERS_PATTERN} or {@see JOINERS_ONLY_NAME_PATTERN} */
    public const string REASON_CODE = 'NAME_UNSAFE_CHARACTERS';

    /** @var string A name of nothing but the joiners U+200C / U+200D and whitespace (one joiner at least): it shows blank */
    public const string JOINERS_ONLY_NAME_PATTERN = '/^[\x{200C}\x{200D}\s\p{Z}]*[\x{200C}\x{200D}][\x{200C}\x{200D}\s\p{Z}]*$/u';

    /**
     * @var string Characters {@see escapeUnsafeNameCharacters()} writes visibly as `<U+200D>`: those of
     *     {@see UNSAFE_NAME_CHARACTERS_PATTERN} and the joiners U+200C and U+200D. The joiners are allowed in a name but
     *     stay escaped, so a joiners-only name never shows blank and a line reads as the drive packages write it.
     */
    public const string ESCAPED_NAME_CHARACTERS_PATTERN = '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{180E}\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}\x{E0000}-\x{E007F}]/u';

    /**
     * Why a new or changed name is refused for its characters ({@see UNSAFE_NAME_CHARACTERS_PATTERN}, or a name of
     * joiners and whitespace only, {@see JOINERS_ONLY_NAME_PATTERN}), the name and the characters shown as `<U+202E>`;
     * null when it holds none. A name that is no valid UTF-8 is refused as well.
     */
    public static function findUnsafeNameCharactersReason(string $name): ?string
    {
        $matchResult = preg_match_all(static::UNSAFE_NAME_CHARACTERS_PATTERN, $name, $unsafeCharacterMatches);
        if ($matchResult === false) {
            return 'a name must be valid UTF-8';
        }
        if ($matchResult === 0) {
            if (preg_match(static::JOINERS_ONLY_NAME_PATTERN, $name) === 1) {
                return sprintf('"%s": a name cannot consist of joiners (U+200C, U+200D) and blanks only', static::escapeUnsafeNameCharacters($name));
            }
            return null;
        }
        $unsafeCharacters = array_values(array_unique($unsafeCharacterMatches[0]));
        return sprintf(
            '"%s": a name cannot contain control, text-direction or invisible characters (%s)',
            static::escapeUnsafeNameCharacters($name),
            implode(', ', array_map(static fn (string $unsafeCharacter): string => sprintf('U+%04X', mb_ord($unsafeCharacter, 'UTF-8')), $unsafeCharacters))
        );
    }

    /**
     * The text with every character of {@see ESCAPED_NAME_CHARACTERS_PATTERN} (the refused ones and the joiners)
     * written visibly as `<U+202E>`, for lines people read (consent cards, refusals): a stored name never renders
     * invisibly or reversed there. Text that is no valid UTF-8 comes back with its invalid bytes replaced.
     */
    public static function escapeUnsafeNameCharacters(string $text): string
    {
        $escapedText = preg_replace_callback(
            static::ESCAPED_NAME_CHARACTERS_PATTERN,
            static fn (array $characterMatch): string => sprintf('<U+%04X>', mb_ord($characterMatch[0], 'UTF-8')),
            $text
        );
        return is_string($escapedText) ? $escapedText : (string)mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }
}
