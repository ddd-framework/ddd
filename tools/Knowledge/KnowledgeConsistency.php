<?php

declare(strict_types=1);

namespace DDD\Tools\Knowledge;

/**
 * Whether what the knowledge names still exists: every inline code span of a knowledge file outside fenced blocks
 * that names a class-like symbol (`DriveBlobsService`, `DDD\…\DriveBlob`), a member (`DriveBlob::isBlockedByScanLimit()`,
 * `DriveBlob::$scanLimitBytes`, `DriveBlob::STATE_BLOCKED`) or an `app:` console command, and every relative link.
 *
 * Class-like: an identifier in PascalCase with at least two humps (`ObjectSet`, not `Entity`), optionally namespaced.
 * A symbol that only an application has (an example of a template) is listed in `consistencyExceptions`.
 */
class KnowledgeConsistency
{
    public const string CLASS_LIKE_PATTERN = '/^\\\\?(?:[A-Z][A-Za-z0-9]*\\\\)*([A-Z][a-z0-9]+[A-Z][A-Za-z0-9]*)$/';

    public const string MEMBER_PATTERN = '/^\\\\?(?:[A-Z][A-Za-z0-9]*\\\\)*([A-Z][A-Za-z0-9]*)::(\$?[A-Za-z_][A-Za-z0-9_]*)(\(.*\))?$/';

    public const string CONSOLE_COMMAND_PATTERN = '/^(app:[a-z0-9][a-z0-9:._-]*)(?:\s.*)?$/i';

    /** @var string[] Each finding as `<file>: <what>` */
    public array $findings = [];

    public int $checkedSymbolCount = 0;

    public int $checkedLinkCount = 0;

    public KnowledgeSymbols $usedExceptionPatterns;

    public function __construct()
    {
        $this->usedExceptionPatterns = new KnowledgeSymbols();
    }

    public static function fromPackage(string $packageRoot, KnowledgeSettings $knowledgeSettings, KnowledgeText $knowledgeText, KnowledgeCodeIndex $knowledgeCodeIndex): static
    {
        $knowledgeConsistency = new static();
        foreach ($knowledgeText->getRelativePaths() as $relativePath) {
            $text = $knowledgeText->getTextOfFile($relativePath);
            foreach (KnowledgeText::findInlineCodeSpans($text) as $codeSpan) {
                $knowledgeConsistency->checkCodeSpan($relativePath, trim($codeSpan), $knowledgeSettings, $knowledgeCodeIndex);
            }
            foreach (KnowledgeText::findRelativeLinkTargets($text) as $linkTarget) {
                $knowledgeConsistency->checkLinkTarget($packageRoot, $relativePath, $linkTarget);
            }
        }
        return $knowledgeConsistency;
    }

    public function isConsistent(): bool
    {
        return $this->findings === [];
    }

    protected function checkCodeSpan(string $relativePath, string $codeSpan, KnowledgeSettings $knowledgeSettings, KnowledgeCodeIndex $knowledgeCodeIndex): void
    {
        if ($this->isLeftOut($codeSpan, $knowledgeSettings)) {
            return;
        }
        if (preg_match(self::MEMBER_PATTERN, $codeSpan, $memberMatch) === 1) {
            $this->checkedSymbolCount++;
            $className = $memberMatch[1];
            if (strlen($className) < 2 || $this->isLeftOut($className, $knowledgeSettings)) {
                return;
            }
            if (!$knowledgeCodeIndex->hasName($className)) {
                $this->findings[] = "{$relativePath}: `{$codeSpan}` names the class {$className}, which no code declares";
            } elseif ($memberMatch[2] !== 'class' && !$knowledgeCodeIndex->hasMemberOfName($className, $memberMatch[2] . (isset($memberMatch[3]) ? '()' : ''))) {
                $this->findings[] = "{$relativePath}: `{$codeSpan}`: {$className} has no " . $memberMatch[2] . (isset($memberMatch[3]) ? '()' : '');
            }
            return;
        }
        if (preg_match(self::CLASS_LIKE_PATTERN, $codeSpan, $classMatch) === 1) {
            $this->checkedSymbolCount++;
            $isNamespace = str_contains($codeSpan, '\\') && $knowledgeCodeIndex->hasNamespace(ltrim($codeSpan, '\\'));
            if (!$isNamespace && !$this->isLeftOut($classMatch[1], $knowledgeSettings) && !$knowledgeCodeIndex->hasName($classMatch[1])) {
                $this->findings[] = "{$relativePath}: `{$codeSpan}` is declared by no code";
            }
            return;
        }
        if (preg_match(self::CONSOLE_COMMAND_PATTERN, $codeSpan, $commandMatch) === 1 && !str_ends_with($commandMatch[1], ':')) {
            $this->checkedSymbolCount++;
            $commandName = rtrim($commandMatch[1], '.:');
            if (!str_contains($commandName, '*') && !$this->isLeftOut($commandName, $knowledgeSettings) && !$knowledgeCodeIndex->hasConsoleCommand($commandName)) {
                $this->findings[] = "{$relativePath}: `{$codeSpan}`: no console command {$commandName}";
            }
        }
    }

    protected function checkLinkTarget(string $packageRoot, string $relativePath, string $linkTarget): void
    {
        if ($linkTarget === '') {
            return;
        }
        $this->checkedLinkCount++;
        $targetPath = str_starts_with($linkTarget, '/')
            ? rtrim($packageRoot, '/') . $linkTarget
            : rtrim($packageRoot, '/') . '/' . (dirname($relativePath) === '.' ? '' : dirname($relativePath) . '/') . rawurldecode($linkTarget);
        if (!file_exists($targetPath)) {
            $this->findings[] = "{$relativePath}: the link ({$linkTarget}) leads nowhere";
        }
    }

    protected function isLeftOut(string $symbol, KnowledgeSettings $knowledgeSettings): bool
    {
        $exceptionPattern = $knowledgeSettings->consistencyExceptions->findPatternOfSymbol($symbol);
        if ($exceptionPattern === null) {
            return false;
        }
        $this->usedExceptionPatterns->addSymbol($exceptionPattern);
        return true;
    }
}
