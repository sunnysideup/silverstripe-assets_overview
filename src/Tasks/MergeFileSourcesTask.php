<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Tasks;

use Override;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Sunnysideup\AssetsOverview\Model\FileSource;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Merges one file source into another: all files of --from get the source --into, then --from
 * is deleted. A dry run unless --apply is used.
 *
 * Usage: vendor/bin/sake tasks:assets-overview-merge-sources --from="HNCT" --into="Healthify" [--apply]
 */
class MergeFileSourcesTask extends BuildTask
{
    protected string $title = 'Merge two file sources';

    protected static string $description = 'Moves all files of one file source to another and deletes the first. Params: from=title, into=title, apply (otherwise a dry run).';

    protected static string $commandName = 'assets-overview-merge-sources';

    private static bool $can_run_in_browser = false;

    #[Override]
    public function getOptions(): array
    {
        return [
            new InputOption('from', null, InputOption::VALUE_REQUIRED, 'Title of the source to merge (it is deleted afterwards)'),
            new InputOption('into', null, InputOption::VALUE_REQUIRED, 'Title of the source to keep'),
            new InputOption('apply', null, InputOption::VALUE_NONE, 'Do the merge (without this it is a dry run)'),
        ];
    }

    #[Override]
    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $from = $this->findSource((string) $input->getOption('from'));
        $into = $this->findSource((string) $input->getOption('into'));

        if (! $from instanceof FileSource || ! $into instanceof FileSource) {
            $output->writeln('Could not find both sources: use from="Title" and into="Title" (exact titles, case-insensitive).');
            return Command::FAILURE;
        }

        if ((int) $from->ID === (int) $into->ID) {
            $output->writeln('from and into are the same source.');
            return Command::FAILURE;
        }

        $apply = (bool) $input->getOption('apply');
        $count = $from->mergeInto($into, ! $apply);
        $output->writeln(sprintf(
            '%s %d file(s) from "%s" into "%s"%s',
            $apply ? 'Moved' : 'Would move',
            $count,
            $from->Title,
            $into->Title,
            $apply ? ', and deleted "' . $from->Title . '".' : ' (dry run: add --apply to merge).'
        ));

        return Command::SUCCESS;
    }

    private function findSource(string $title): ?FileSource
    {
        $title = trim($title);
        if ($title === '') {
            return null;
        }

        foreach (FileSource::get() as $source) {
            if (mb_strtolower((string) $source->Title) === mb_strtolower($title)) {
                return $source;
            }
        }

        return null;
    }
}
