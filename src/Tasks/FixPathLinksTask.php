<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Tasks;

use Override;
use SilverStripe\Core\Environment;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Sunnysideup\AssetsOverview\Api\PathLinkConverter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Turns hard-coded file links into ID links (see PathLinkConverter). A dry run unless --apply.
 */
class FixPathLinksTask extends BuildTask
{
    protected static string $commandName = 'assets-overview-fix-path-links';

    protected string $title = 'Change hard-coded file links into ID links';

    protected static string $description = 'Changes <a href="/assets/..."> links into [file_link] links. Dry run unless --apply; --list shows what is left alone. Back up the database first.';

    #[Override]
    public function getOptions(): array
    {
        return [
            new InputOption('apply', null, InputOption::VALUE_NONE, 'Change the links (without this nothing is changed)'),
            new InputOption('list', null, InputOption::VALUE_NONE, 'List every link and image that is left alone'),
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
        $report = PathLinkConverter::singleton()->run($apply);

        $output->writeln(
            ($apply ? 'Changed ' : 'DRY RUN, nothing changed. Would change ') . $report['links'] . ' link(s) to '
            . count($report['files']) . ' file(s) in ' . count($report['records']) . ' record(s) (draft and live counted separately).'
        );
        $output->writeln('Left alone (draft and live counted separately):');
        foreach ($report['skipped'] as $reason => $lines) {
            $output->writeln('  ' . count($lines) . ' x ' . $reason);
            foreach ($list ? $lines : [] as $line) {
                // the address comes from page text: no console formatting tags
                $output->writeln('    ' . str_replace(['<', '>'], ['&lt;', '&gt;'], $line));
            }
        }

        return Command::SUCCESS;
    }
}
