# Breaking changes: 5 -> main

Compared: `5` (cf3dc72) -> `main` (ee948ae), generated 2026-12-07.

## Summary

`main` targets Silverstripe CMS 6 and PHP 8.4 only. The three build tasks were rewritten for the new CLI-based task API, so their options and output behave differently. Several constructors and error handling also changed.

## Breaking changes

### PHP

- `Tasks\AddAllFilesFromDiskToDB`, `Tasks\ConvertLegacyFilesToAssets` and `Tasks\DeleteFilesFromDiskNotFoundInDatabase`: `run($request)` is replaced by `execute(InputInterface, PolyOutput): int`. Anything that calls `run()` directly, or subclasses and overrides it, will break. Move that logic to `execute()`.
- The same three tasks: the `$segment` config static is replaced by `protected static string $commandName`. The old `dev/tasks/<segment>` URL no longer applies. Run them from the CLI instead, for example `sake tasks:add-all-files-from-disk-to-db`. Check the exact command name in each class.
- The same three tasks: `$title` is now typed `protected string`, and `$description` is now `protected static string`. Subclasses that declare these without the types will fail.
- The same three tasks: the `forreal` and `testonly` URL parameters (`?forreal=1`) are replaced by the CLI options `--forreal` / `-r` and `--testonly` / `-t`.
- The same three tasks: output now goes through `PolyOutput` instead of `echo` and `DB::alteration_message`, so the HTML formatting is gone.
- `Control\View`: the `@property`, `@method` and `@mixin` docblocks changed. This is not a runtime break.
- `Control\View`: the private constants `SORTERS`, `FILTERS` and `DISPLAYERS` are now typed `const array`. This is not a runtime break.
- `Api\AddAndRemoveFromDb::run()` now throws `InvalidArgumentException` for an invalid mode. Before, it called `user_error(E_USER_ERROR)`. Code that relied on the old error handling must catch the exception.
- `Api\AddAndRemoveFromDb`: the `$dryRun` property is now declared through constructor promotion and is still `protected`. The constructor parameter is now non-nullable `bool`, so `new AddAndRemoveFromDb(null)` will throw a TypeError.
- `Files\AllFilesInfo::__construct(string $path = ASSETS_PATH)` no longer accepts `null`. Passing `null` throws a TypeError.
- `Files\OneFileInfo::__construct(string $path)`: the parameter was renamed from `$location` to `$path`. This only matters if you use named arguments.
- `Files\OneFileInfo::inst()` now builds instances with `::create()`, so injector overrides now apply.
- `Control\View::scan` and similar actions now return `null` explicitly. This is not a break.
- `Reports\ImagesPerFieldReport` and `Control\View`: the code now uses the CMS 6 classes `SilverStripe\Model\List\ArrayList`, `SilverStripe\Model\ArrayData` and `SilverStripe\Model\List\SS_List`. This is an adaptation to the framework, not our own break.

### Configuration

- The config key `Sunnysideup\AssetsOverview\...\$segment` for the tasks is gone. See the PHP section for `$commandName`.

### Composer

- PHP is now required at `^8.4`. It was previously unspecified.
- `silverstripe/cms` is now `^6.0`. It was `^4 || ^5`, so CMS 4 and 5 sites can no longer install this branch.
- `sunnysideup/flush` is now `dev-main`. It was `5.x-dev`.
