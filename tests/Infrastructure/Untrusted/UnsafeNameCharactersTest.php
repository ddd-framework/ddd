<?php

declare(strict_types=1);

namespace DDD\Tests\Infrastructure\Untrusted;

use DDD\Infrastructure\Untrusted\UnsafeNameCharacters;
use PHPUnit\Framework\TestCase;

/**
 * The character rule of names people read: control, text-direction, line-separator, tag and invisible characters are
 * refused and written as `<U+XXXX>`; the joiners U+200C and U+200D are allowed inside a name (still escaped on
 * display), a name of joiners and blanks only is refused. The parity fixture holds the inputs and results of the drive
 * packages' `DriveNode` (generated from it): the helper must answer byte-identically.
 */
class UnsafeNameCharactersTest extends TestCase
{
    public const string PARITY_FIXTURE_FILE = __DIR__ . '/Fixtures/unsafe-name-characters-parity.json';

    /** @return array<string, array{0: string, 1: ?string, 2: string}> */
    public static function provideParityCases(): array
    {
        $parityCases = json_decode((string)file_get_contents(static::PARITY_FIXTURE_FILE), true, 512, JSON_THROW_ON_ERROR);
        $cases = [];
        foreach ($parityCases as $parityCase) {
            $cases[$parityCase['inputHex'] === '' ? '(empty)' : $parityCase['inputHex']] = [(string)hex2bin($parityCase['inputHex']), $parityCase['reason'], $parityCase['escaped']];
        }
        return $cases;
    }

    /** @dataProvider provideParityCases */
    public function testAnswersAsTheDrivePackages(string $input, ?string $expectedReason, string $expectedEscape): void
    {
        self::assertSame($expectedReason, UnsafeNameCharacters::findUnsafeNameCharactersReason($input));
        self::assertSame($expectedEscape, UnsafeNameCharacters::escapeUnsafeNameCharacters($input));
    }

    public function testTheParityFixtureCoversTheWholeRule(): void
    {
        self::assertGreaterThanOrEqual(80, count(static::provideParityCases()));
    }

    /** @return array<string, array{0: int}> */
    public static function provideUnsafeCodePoints(): array
    {
        $codePoints = [0x0000, 0x0009, 0x001F, 0x007F, 0x0080, 0x0085, 0x009F, 0x061C, 0x180E, 0x200B, 0x200E, 0x200F,
            0x2028, 0x2029, 0x202A, 0x202B, 0x202C, 0x202D, 0x202E, 0x2060, 0x2066, 0x2067, 0x2068, 0x2069, 0xFEFF,
            0xE0000, 0xE0001, 0xE0041, 0xE007F];
        $cases = [];
        foreach ($codePoints as $codePoint) {
            $cases[sprintf('U+%04X', $codePoint)] = [$codePoint];
        }
        return $cases;
    }

    /** @dataProvider provideUnsafeCodePoints */
    public function testEveryListedCharacterIsRefusedAndNamedVisibly(int $codePoint): void
    {
        $reason = UnsafeNameCharacters::findUnsafeNameCharactersReason('Invoice' . mb_chr($codePoint, 'UTF-8') . 'fdp.exe');
        $codePointText = sprintf('U+%04X', $codePoint);
        self::assertNotNull($reason);
        self::assertStringContainsString('"Invoice<' . $codePointText . '>fdp.exe"', $reason);
        self::assertStringContainsString('(' . $codePointText . ')', $reason);
        self::assertSame(0, preg_match(UnsafeNameCharacters::UNSAFE_NAME_CHARACTERS_PATTERN, $reason), 'the reason itself shows no unsafe character');
    }

    public function testOrdinaryNamesAndJoinersInsideNamesPass(): void
    {
        foreach (['Invoice.pdf', 'Rechnung März (2).pdf', 'عربي.txt', '日本語 ファイル.xlsx', 'emoji 🎉.png',
            "\u{0645}\u{06CC}\u{200C}\u{062E}\u{0648}\u{0627}\u{0647}\u{0645}.txt",
            "family \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}.png", "heart \u{2764}\u{FE0F}\u{2764}\u{FE0E}.png"] as $name) {
            self::assertNull(UnsafeNameCharacters::findUnsafeNameCharactersReason($name), bin2hex($name));
        }
    }

    public function testANameOfJoinersAndBlanksOnlyIsRefusedAndShownVisibly(): void
    {
        foreach (["\u{200D}", "\u{200C}\u{200D}", " \u{200D} ", "\u{200C}\u{3000}"] as $name) {
            $reason = (string)UnsafeNameCharacters::findUnsafeNameCharactersReason($name);
            self::assertStringContainsString('joiners', $reason, bin2hex($name));
            self::assertSame(0, preg_match('/[\x{200C}\x{200D}]/u', $reason), 'the reason writes the joiners visibly');
        }
        self::assertSame(' <U+200D> ', UnsafeNameCharacters::escapeUnsafeNameCharacters(" \u{200D} "));
    }

    public function testACleanLineIsReturnedByteIdentical(): void
    {
        foreach (['Where: account anna@example.org · connection Anna (Google) · drive My Drive · target Sales/Kickoff.txt', 'Rechnung März – 🎉', "heart \u{2764}\u{FE0F}", ''] as $cleanLine) {
            self::assertSame($cleanLine, UnsafeNameCharacters::escapeUnsafeNameCharacters($cleanLine));
        }
    }

    public function testInvalidUtf8IsRefusedAndEscapedToValidText(): void
    {
        self::assertSame('a name must be valid UTF-8', UnsafeNameCharacters::findUnsafeNameCharactersReason("bad\xC3\x28.txt"));
        self::assertTrue(mb_check_encoding(UnsafeNameCharacters::escapeUnsafeNameCharacters("bad\xC3\x28.txt"), 'UTF-8'));
    }

    public function testSeveralCharactersAreNamedOnceEach(): void
    {
        $reason = (string)UnsafeNameCharacters::findUnsafeNameCharactersReason("a\u{202E}b\u{202E}c\u{200B}.txt");
        self::assertStringContainsString('(U+202E, U+200B)', $reason);
        self::assertStringContainsString('"a<U+202E>b<U+202E>c<U+200B>.txt"', $reason);
        self::assertSame('NAME_UNSAFE_CHARACTERS', UnsafeNameCharacters::REASON_CODE);
    }
}
