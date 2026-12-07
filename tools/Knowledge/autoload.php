<?php

declare(strict_types=1);

/*
 * Loads the classes of ddd-knowledge-check without Composer's autoloader (the bin runs without the application's code).
 */

foreach ([
    'KnowledgeSymbols', 'KnowledgeExceptions', 'KnowledgeSettings', 'KnowledgeDirectoryFilter', 'KnowledgeText',
    'KnowledgeGit', 'KnowledgePhpClass', 'KnowledgePhpClasses', 'KnowledgePhpReader',
    'KnowledgeCoverage', 'KnowledgeCodeIndex', 'KnowledgeConsistency', 'KnowledgeCheckCommandLine',
] as $knowledgeClassName) {
    require_once __DIR__ . '/' . $knowledgeClassName . '.php';
}
