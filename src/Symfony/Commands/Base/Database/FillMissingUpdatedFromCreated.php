<?php

declare(strict_types=1);

namespace DDD\Symfony\Commands\Base\Database;

use DDD\Domain\Common\Entities\ChangeHistoryBackfill\UpdatedTimeBackfillTableResult;
use DDD\Domain\Common\Services\ChangeHistoryUpdatedTimeBackfillService;
use DDD\Infrastructure\Services\DDDService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Sets the ChangeHistory `updated` column to `created` on every row where `updated` is NULL and `created` is set —
 * rows inserted by framework releases that wrote `updated` only on an update. MariaDB and PostgreSQL, idempotent,
 * in id windows (`--batch-size`); `--dry-run` counts only; `--table` limits the run to named tables (repeatable).
 * Tables and columns the live database does not have are skipped.
 */
#[AsCommand(
    name: self::COMMAND_NAME,
    description: 'Sets updated = created on rows of ChangeHistory tables whose updated is NULL (MariaDB and PostgreSQL, idempotent, --dry-run counts only)',
)]
class FillMissingUpdatedFromCreated extends Command
{
    public const string COMMAND_NAME = 'app:db:fill-missing-updated-from-created';

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count the rows per table, write nothing')
            ->addOption('table', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only this table (repeatable)')
            ->addOption(
                'batch-size',
                null,
                InputOption::VALUE_REQUIRED,
                'Width of one id window (one UPDATE statement)',
                (string)ChangeHistoryUpdatedTimeBackfillService::DEFAULT_BATCH_SIZE
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        set_time_limit(0);
        $symfonyStyle = new SymfonyStyle($input, $output);
        $dryRun = (bool)$input->getOption('dry-run');
        $sqlTableNames = $input->getOption('table');
        $sqlTableNames = is_array($sqlTableNames) && $sqlTableNames !== [] ? array_values(array_map('strval', $sqlTableNames)) : null;
        $batchSize = (int)$input->getOption('batch-size');
        if ($batchSize < 1) {
            $symfonyStyle->error('--batch-size must be a positive integer');
            return Command::INVALID;
        }
        /** @var ChangeHistoryUpdatedTimeBackfillService $changeHistoryUpdatedTimeBackfillService */
        $changeHistoryUpdatedTimeBackfillService = DDDService::instance()->getService(ChangeHistoryUpdatedTimeBackfillService::class);
        $tableRows = [];
        try {
            $tableResults = $changeHistoryUpdatedTimeBackfillService->fillMissingUpdatedFromCreated(
                $sqlTableNames,
                $dryRun,
                $batchSize,
                static function (UpdatedTimeBackfillTableResult $tableResult) use (&$tableRows, $output): void {
                    $tableRows[] = [
                        $tableResult->sqlTableName,
                        $tableResult->rowsMissingUpdated,
                        $tableResult->rowsFilled,
                        $tableResult->skippedReason ?? '',
                    ];
                    $output->writeln(
                        $tableResult->sqlTableName . ': ' . ($tableResult->skippedReason !== null
                            ? 'skipped (' . $tableResult->skippedReason . ')'
                            : $tableResult->rowsMissingUpdated . ' missing, ' . $tableResult->rowsFilled . ' filled'),
                        OutputInterface::VERBOSITY_VERBOSE
                    );
                }
            );
        } catch (Throwable $throwable) {
            $symfonyStyle->error($throwable->getMessage());
            return Command::FAILURE;
        }
        $tableRows = array_values(array_filter(
            $tableRows,
            static fn(array $tableRow): bool => $tableRow[1] > 0 || $tableRow[3] !== '' || $output->isVerbose()
        ));
        if ($tableRows !== []) {
            $symfonyStyle->table(['Table', 'Rows missing updated', 'Rows filled', 'Skipped'], $tableRows);
        }
        $summary = $tableResults->count() . ' tables, ' . $tableResults->getTotalRowsMissingUpdated()
            . ' rows with updated NULL, ' . $tableResults->getTotalRowsFilled() . ' filled';
        if ($dryRun) {
            $symfonyStyle->note('Dry run: ' . $summary);
        } else {
            $symfonyStyle->success($summary);
        }
        return Command::SUCCESS;
    }
}
