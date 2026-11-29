<?php

declare(strict_types=1);

namespace DDD\Tools\Knowledge;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The knowledge of a package: its Markdown files below the knowledge paths (skills, references, READMEs), read once.
 */
class KnowledgeText
{
    /** Extensions of the knowledge files */
    public const array KNOWLEDGE_FILE_EXTENSIONS = ['md', 'mdx'];

    /** @var string[] The text of each knowledge file, by its path relative to the package root */
    protected array $textsByRelativePath = [];

    public static function fromPackageRoot(string $packageRoot, KnowledgeSettings $knowledgeSettings): static
    {
        $knowledgeText = new static();
        $packageRoot = rtrim($packageRoot, '/');
        foreach ($knowledgeSettings->knowledgePaths as $knowledgePath) {
            $absolutePath = $packageRoot . '/' . trim($knowledgePath, '/');
            if (is_file($absolutePath)) {
                $knowledgeText->addFile($packageRoot, $absolutePath);
            } elseif (is_dir($absolutePath)) {
                $directoryIterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($absolutePath, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS)
                );
                /** @var SplFileInfo $fileInfo */
                foreach ($directoryIterator as $fileInfo) {
                    if ($fileInfo->isFile() && in_array(strtolower($fileInfo->getExtension()), self::KNOWLEDGE_FILE_EXTENSIONS, true)) {
                        $knowledgeText->addFile($packageRoot, $fileInfo->getPathname());
                    }
                }
            }
        }
        ksort($knowledgeText->textsByRelativePath, SORT_STRING);
        return $knowledgeText;
    }

    public function addFile(string $packageRoot, string $absolutePath): void
    {
        $relativePath = ltrim(substr($absolutePath, strlen($packageRoot)), '/');
        $this->textsByRelativePath[$relativePath] = (string)file_get_contents($absolutePath);
    }

    /** @return string[] The relative paths of the knowledge files */
    public function getRelativePaths(): array
    {
        return array_map('strval', array_keys($this->textsByRelativePath));
    }

    public function getTextOfFile(string $relativePath): string
    {
        return $this->textsByRelativePath[$relativePath] ?? '';
    }

    /** The first knowledge file that names the symbol as a word, or null */
    public function findFileMentioningSymbol(string $symbol): ?string
    {
        $symbolPattern = '/(?<![A-Za-z0-9_$])' . preg_quote($symbol, '/') . '(?![A-Za-z0-9_])/';
        foreach ($this->textsByRelativePath as $relativePath => $text) {
            if (str_contains($text, $symbol) && preg_match($symbolPattern, $text) === 1) {
                return (string)$relativePath;
            }
        }
        return null;
    }

    /**
     * The text of a knowledge file outside fenced code blocks: inline code spans and links in prose are claims about
     * the code, a fenced block is often an example of an application's own classes.
     */
    public static function removeFencedCodeBlocks(string $text): string
    {
        return (string)preg_replace('/^(```|~~~)[^\n]*\n.*?^\1[^\n]*$/ms', '', $text);
    }

    /** @return string[] The inline code spans of a text outside fenced code blocks, in order, each once */
    public static function findInlineCodeSpans(string $text): array
    {
        preg_match_all('/(?<!`)`([^`\n]+)`(?!`)/', self::removeFencedCodeBlocks($text), $matches);
        return array_values(array_unique($matches[1]));
    }

    /** @return string[] The relative link targets of a text outside fenced code blocks (no URL, no anchor-only link) */
    public static function findRelativeLinkTargets(string $text): array
    {
        preg_match_all('/\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', self::removeFencedCodeBlocks($text), $matches);
        $linkTargets = [];
        foreach ($matches[1] as $linkTarget) {
            if (preg_match('#^([a-z][a-z0-9+.-]*:|//|\#|mailto:)#i', $linkTarget) === 1) {
                continue;
            }
            $linkTargets[] = (string)preg_replace('/#.*$/', '', $linkTarget);
        }
        return array_values(array_unique($linkTargets));
    }
}
