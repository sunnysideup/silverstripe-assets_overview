<?php

namespace Vendor\Sunnysideup\AssetsOverview\Tasks;

use Override;
use Exception;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Sunnysideup\AssetsOverview\Files\AllFilesInfo;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use SilverStripe\Control\Director;

class DeleteFilesFromDiskNotFoundInDatabase extends BuildTask
{
    protected string $title = 'Delete files from disk not found in database';

    protected static string $description = 'This task will go through all files in assets and delete ones that are not in the database.';

    protected static string $commandName = 'delete-files-from-disk-not-found-in-database';

    protected bool $dryRun = true;

    #[Override]
    public function getOptions(): array
    {
        return [
            new InputOption(
                'forreal',
                'r',
                InputOption::VALUE_NONE,
                'Execute the task for real (not a dry run)'
            ),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $this->dryRun = !$input->getOption('forreal');
        if (! $this->dryRun && ! Director::is_cli()) {
            $output->writeln('This task can only be run on the command line.');

            return Command::FAILURE;
        }

        $this->dryRunMessage($output);
        $files = AllFilesInfo::inst()->getAllFiles();
        $output->writeln('=== START ===');
        foreach ($files as $file) {
            $array = $file->toMap();
            if (! empty($array['ErrorDBNotPresent'])) {
                if ($this->isProtectedOrHidden((string) ($array['Path'] ?? ''))) {
                    $output->writeln('--- Skipping protected / hidden file: ' . ($array['Path'] ?? ''));

                    continue;
                }

                $output->writeln('--- Deleting from disk: ' . $array['Path']);
                if ($this->dryRun) {
                    $output->writeln('--- --- DRY RUN ONLY ---');
                } else {
                    try {
                        // only ever delete a real file that is inside the assets folder.
                        $base = realpath(ASSETS_PATH);
                        $real = realpath((string) $array['AbsolutePath']);
                        if (false === $base || false === $real || !str_starts_with($real, $base . DIRECTORY_SEPARATOR) || ! is_file($real)) {
                            $output->writeln('Error: not a file inside the assets folder, not deleting');
                        } else {
                            unlink($real);
                        }
                    } catch (Exception $e) {
                        $output->writeln('Error: ' . $e->getMessage());
                    }
                }
            } else {
                $output->write('✓');
            }
        }

        $output->writeln('');
        $output->writeln('=== END ===');

        $this->dryRunMessage($output);

        return Command::SUCCESS;
    }

    /**
     * dotfiles (e.g. .htaccess) and anything in a folder that starts with a dot (e.g. .protected) are never deleted.
     */
    protected function isProtectedOrHidden(string $path): bool
    {
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ('' !== $segment && '.' === $segment[0]) {
                return true;
            }
        }

        return false;
    }

    protected function dryRunMessage(PolyOutput $output): void
    {
        if ($this->dryRun) {
            $output->writeln('Please set --forreal to actually do this');
        } else {
            $output->writeln('Doing it for real!');
        }
    }
}
