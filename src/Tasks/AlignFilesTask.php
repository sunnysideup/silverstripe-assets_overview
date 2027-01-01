<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Tasks;

use Override;
use SilverStripe\Core\Environment;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Sunnysideup\AssetsOverview\Api\PathLinkConverter;
use Sunnysideup\AssetsOverview\Api\RecordAligner;
use Sunnysideup\AssetsOverview\Api\RecordRestorer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Lines up page text, file records and files on disk. First brings back deleted records for files
 * that text still uses (RecordRestorer), then makes records agree with the files on disk without
 * changing any address (RecordAligner), then turns hard-coded links and images into ID links
 * (PathLinkConverter). A dry run unless --apply.
 */
class AlignFilesTask extends BuildTask
{
    protected static string $commandName = 'assets-overview-align';

    protected string $title = 'Align page text, file records and files on disk';

    protected static string $description = 'Restores deleted records of files still in use, makes records match the files on disk and turns hard-coded links and images into ID links. Dry run unless --apply; --list shows the details. Back up the database first.';

    #[Override]
    public function getOptions(): array
    {
        return [
            new InputOption('apply', null, InputOption::VALUE_NONE, 'Make the changes (without this nothing is changed)'),
            new InputOption('list', null, InputOption::VALUE_NONE, 'List every file, link and image'),
        ];
    }

    #[Override]
    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        return $this->convert((bool) $input->getOption('apply'), (bool) $input->getOption('list'), $output);
    }

    protected function convert(bool $apply, bool $list, PolyOutput $output): int
    {
        Environment::increaseTimeLimitTo(3600);
        Environment::increaseMemoryLimitTo('1G');

        $restorer = RecordRestorer::singleton();
        $plan = $restorer->plan();
        $paths = array_map(static fn (array $item): string => $item['path'], $plan['restore']);
        $converter = PathLinkConverter::singleton();
        if ($apply) {
            $restorer->apply($plan['restore']);
        } else {
            $converter->setPlanned($paths);
        }

        $aligner = RecordAligner::singleton();
        $records = $aligner->plan();
        if ($apply) {
            $aligner->apply($records);
        }

        $report = $converter->run($apply);
        $word = $apply ? '' : 'would be ';
        if (! $apply) {
            $output->writeln('DRY RUN, nothing changed.');
        }

        $output->writeln('Deleted records that ' . $word . 'restored (file still used and on disk): ' . count($paths));
        $this->lines($output, $list ? $paths : []);
        $moves = array_map(static fn (array $move): string => $move['table'] . ' #' . $move['id'] . ': ' . $move['path'], $records['move']);
        $output->writeln('Records that ' . ($apply ? 'are now' : 'would be') . ' listed where their file is (no address changes), draft and live counted separately: ' . count($moves));
        $this->lines($output, $list ? $moves : []);
        $output->writeln('Missing files that ' . ($apply ? 'were' : 'would be') . ' copied back from an identical file: ' . count($records['copy']));
        $this->lines($output, $list ? array_column($records['copy'], 'path') : []);
        $output->writeln('Published files that ' . ($apply ? 'were' : 'would be') . ' made public: ' . count($records['publish']));
        $this->lines($output, $list ? array_column($records['publish'], 'path') : []);
        $output->writeln('Empty records (no file, not used) that ' . ($apply ? 'were' : 'would be') . ' archived: ' . count($records['remove']));
        $added = array_column($records['add'], 'path');
        $output->writeln('Files on disk without a record that ' . ($apply ? 'were' : 'would be') . ' added to the database: ' . count($added));
        $this->lines($output, $list ? $added : []);
        $output->writeln(
            'Links that ' . $word . 'changed to ID links: ' . $report['links'] . '. Images that ' . $word . 'changed to inserted images: ' . $report['images']
            . '. In ' . count($report['records']) . ' record(s), draft and live counted separately.'
        );
        $output->writeln('Left alone, or to check:');
        foreach ($plan['skipped'] + $records['skipped'] + $report['skipped'] as $reason => $lines) {
            $output->writeln('  ' . count($lines) . ' x ' . $reason);
            $this->lines($output, $list ? $lines : []);
        }

        return Command::SUCCESS;
    }

    /**
     * @param string[] $lines
     */
    protected function lines(PolyOutput $output, array $lines): void
    {
        foreach ($lines as $line) {
            // addresses come from page text: no console formatting tags
            $output->writeln('    ' . str_replace(['<', '>'], ['&lt;', '&gt;'], $line));
        }
    }
}
