<?php

declare(strict_types=1);

namespace DDD\Tools\Knowledge;

use RuntimeException;

/**
 * The few git reads of the knowledge check, run as an argument list (no shell) in the package root.
 */
class KnowledgeGit
{
    public function __construct(protected string $packageRoot)
    {
    }

    /** The newest `v*` tag reachable from HEAD, or null in a repository without one */
    public function findLastReleaseTag(): ?string
    {
        $tagName = trim($this->runGit(['describe', '--tags', '--abbrev=0', '--match', 'v*'], true));
        return $tagName !== '' ? $tagName : null;
    }

    /** @return string[] Files below `$directory` that are new since `$sinceRef` (committed, staged, or untracked) */
    public function findFilesAddedSince(string $sinceRef, string $directory): array
    {
        $addedFiles = array_merge(
            $this->splitLines($this->runGit(['diff', '--name-only', '--diff-filter=A', $sinceRef, '--', $directory])),
            $this->splitLines($this->runGit(['ls-files', '--others', '--exclude-standard', '--', $directory]))
        );
        return array_values(array_unique($addedFiles));
    }

    /** The content of a file at a ref; null when the file did not exist there */
    public function findFileContentAt(string $ref, string $relativePath): ?string
    {
        $fileContent = $this->runGit(['show', $ref . ':' . $relativePath], true);
        return $fileContent !== '' ? $fileContent : null;
    }

    /** @return string[] The files of the repository at a ref below `$directory` */
    public function findFilesAt(string $ref, string $directory): array
    {
        return $this->splitLines($this->runGit(['ls-tree', '-r', '--name-only', $ref, '--', $directory], true));
    }

    /**
     * @param string[] $arguments
     * @throws RuntimeException When git fails and the failure is not allowed
     */
    protected function runGit(array $arguments, bool $isFailureAllowed = false): string
    {
        $process = proc_open(array_merge(['git'], $arguments), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->packageRoot);
        if (!is_resource($process)) {
            throw new RuntimeException('git could not be started');
        }
        $output = (string)stream_get_contents($pipes[1]);
        $errorOutput = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            if ($isFailureAllowed) {
                return '';
            }
            throw new RuntimeException('git ' . implode(' ', $arguments) . ' failed: ' . trim($errorOutput));
        }
        return $output;
    }

    /** @return string[] */
    protected function splitLines(string $output): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $output)), 'strlen'));
    }
}
