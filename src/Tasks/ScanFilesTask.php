<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Tasks;

use Override;
use SilverStripe\Assets\File;
use SilverStripe\Core\Environment;
use SilverStripe\Dev\BuildTask;
use SilverStripe\ORM\DataObject;
use SilverStripe\PolyExecution\PolyOutput;
use Sunnysideup\AssetsOverview\Api\FileIndexer;
use Sunnysideup\AssetsOverview\Api\FileScanner;
use Sunnysideup\AssetsOverview\Api\UsageFinder;
use Sunnysideup\AssetsOverview\Model\FileDetail;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Builds and refreshes the table behind the file browser (admin/assets-browser), one row for
 * every file. Made for a nightly cron job on sites with thousands of files. In order:
 *
 *  1. a row for every file in the database (name, path, status, source, on disk or not). A file that is
 *     not found on disk may just have a wrong hash: that is fixed (FileHasher in resize-all-images)
 *  2. rows for files that are on disk but not in the database
 *  3. reading new and changed files: size, dimensions, image hash, colour
 *  4. (with --usage) where each file is used
 *  5. counts of same-name, identical and look-alike files
 *
 * It works in rounds, only reads new and changed files unless --force is used, and is safe to
 * stop and run again.
 */
class ScanFilesTask extends BuildTask
{
    protected string $title = 'Scan files for the file browser';

    protected static string $description = 'Builds the table behind the file browser: every file in the database and on disk, with size, image hash, colour, same-name / identical / look-alike counts, and (with --usage) where each file is used. Only new and changed files are read.';

    protected static string $commandName = 'assets-overview-scan-files';

    /**
     * Command line only: a web request would run into the time limit and crash the browser.
     * (Core still lets every task run in the browser in dev mode.)
     */
    private static bool $can_run_in_browser = false;

    /**
     * Files per round. Usage is looked up for a whole round at once, which is much cheaper
     * than file by file (every HTML field is read once per round).
     */
    private static int $batch_size = 200;

    #[Override]
    public function getOptions(): array
    {
        return [
            new InputOption('usage', null, InputOption::VALUE_NONE, 'Also look up where files are used, for files not known to be used (new files, unused files, files only used in orphaned blocks)'),
            new InputOption('refresh-usage', null, InputOption::VALUE_NONE, 'Look up usage again for every file, including files known to be used (implies --usage). Does not reread images.'),
            new InputOption('force', null, InputOption::VALUE_NONE, 'Read every file again, not just new and changed ones'),
            new InputOption('skip-disk', null, InputOption::VALUE_NONE, 'Do not look for files that are on disk but not in the database'),
            new InputOption('limit', null, InputOption::VALUE_REQUIRED, 'Stop reading files after this many (0 = no limit)', '0'),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        Environment::increaseTimeLimitTo(0);
        Environment::increaseMemoryLimitTo('1024M');

        $force = (bool) $input->getOption('force');
        $refreshUsage = (bool) $input->getOption('refresh-usage');
        $withUsage = $refreshUsage || (bool) $input->getOption('usage');
        $limit = max(0, (int) $input->getOption('limit'));
        $size = max(1, (int) $this->config()->get('batch_size'));
        $indexer = FileIndexer::singleton();
        $started = time();
        $elapsed = static fn (): string => (time() - $started) . ' seconds';

        $output->writeln('1. Files in the database...');
        $last = 0;
        $total = 0;
        while (($last = $indexer->syncDatabaseChunk($last, $size)) > 0) {
            $total += $size;
            $output->writeln('   ' . $total . ' (' . $elapsed() . ')');
        }

        $removed = $indexer->removeRowsForDeletedFiles();
        $output->writeln('   done, ' . $removed . ' rows of deleted files removed, ' . $indexer->getHashesFixed() . ' hashes of missing files fixed.');

        if (! $input->getOption('skip-disk')) {
            $output->writeln('2. Files on disk that are not in the database...');
            $disk = $indexer->syncDisk();
            $output->writeln(sprintf('   %d files only have a live record, %d resized copies are left behind', $disk['liveOnly'], $disk['copies']));
            $output->writeln(sprintf('   %d found (%d new, %d no longer there), %d ignored because they are old versions (%s)', $disk['found'], $disk['added'], $disk['removed'], $disk['skippedOldVersions'], $elapsed()));
        }

        $output->writeln('3. Reading files' . ($withUsage ? ' and looking up usage' : '') . '...');
        $scanner = FileScanner::singleton();
        $read = 0;
        $usageDone = 0;
        $ids = FileDetail::get()->filter('FileID:GreaterThan', 0)->sort('FileID')->column('FileID');
        foreach (array_chunk($ids, $size) as $chunk) {
            $details = [];
            foreach (FileDetail::get()->filter('FileID', $chunk) as $detail) {
                $details[(int) $detail->FileID] = $detail;
            }

            $needUsage = [];
            foreach (File::get()->filter('ID', $chunk) as $file) {
                $detail = $details[(int) $file->ID] ?? null;
                if ($force || $scanner->isStale($file, $detail)) {
                    $detail = $scanner->scan($file, $detail);
                    ++$read;
                }

                // files known to be used are left alone (--refresh-usage checks everything): a file that is
                // not known to be used, or only used in orphaned blocks, is worth looking at again
                if ($withUsage && ($refreshUsage || $force || ! $detail instanceof FileDetail || ! $detail->UsageChecked || $detail->UsageState !== 'used' || $detail->OnlyInOrphans)) {
                    $needUsage[] = $file;
                }
            }

            if ($needUsage !== []) {
                UsageFinder::singleton()->forFiles($needUsage, true);
                $usageDone += count($needUsage);
            }

            // every record looked at (owners of usage, files, details) stays in the ORM cache, so memory
            // and time would grow with every round until a site with thousands of files runs out
            unset($details, $needUsage);
            DataObject::flush_and_destroy_cache();
            gc_collect_cycles();

            $output->writeln(sprintf('   %d files read, usage checked for %d (%s, %d MB memory)', $read, $usageDone, $elapsed(), (int) round(memory_get_usage() / 1048576)));
            if ($limit > 0 && $read >= $limit) {
                $output->writeln('   stopping: limit reached.');
                break;
            }
        }

        $output->writeln('4. Same-name, identical and look-alike counts...');
        $indexer->updateNameAndDuplicateCounts();
        $looks = $indexer->updateLookalikeCounts();
        $output->writeln('   ' . $looks . ' images have look-alikes (' . $elapsed() . ')');

        $output->writeln('Done in ' . $elapsed() . '.');

        return Command::SUCCESS;
    }
}
