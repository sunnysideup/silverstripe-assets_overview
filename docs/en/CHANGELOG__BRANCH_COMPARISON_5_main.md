# Breaking changes: 5 -> main

Compared: `5` (cf3dc72) -> `main` (cb2d71c), generated 2026-12-07.

## Summary

`main` targets Silverstripe CMS 6 and PHP 8.4 only. The three build tasks were rewritten to the Silverstripe 6 command-line task API, which changes how you run them.

## Breaking changes

### PHP

- **Build tasks changed to the new `BuildTask` API.** This affects `AddAllFilesFromDiskToDB`, `ConvertLegacyFilesToAssets` and `DeleteFilesFromDiskNotFoundInDatabase`.
  - `run($request)` is replaced by `execute(InputInterface, PolyOutput): int`. Any code that calls or overrides `run()` will break.
  - `$segment` is replaced by `$commandName`. The tasks are now run as CLI commands (`sake tasks:<name>`), not through `/dev/tasks/<segment>`.
  - Query parameters `?forreal=1` and `?testonly=1` become the options `--forreal` / `-r` and `--testonly` / `-t`. Passing the old parameters no longer has any effect.
  - Output goes through `PolyOutput` and is plain text. `DB::alteration_message` styling and the `=== DONE ===` line are gone.
  - `$title` and `$description` are now typed (`string`, and `protected static string` for the description). Subclasses must redeclare them with the same types.
  - The tasks keep the namespace `Vendor\Sunnysideup\AssetsOverview\Tasks` (unconfirmed whether this is intended). This does not match the PSR-4 autoload path, so they may not be autoloaded.
- **`AddAndRemoveFromDb::run()`** now throws `InvalidArgumentException` for an invalid mode. Before, it called `user_error(E_USER_ERROR)`. Code that handled the old error needs updating.
- **Constructors use promoted properties.**
  - `AddAndRemoveFromDb::__construct(bool $dryRun = true)` no longer accepts `null`.
  - `AllFilesInfo::__construct(string $path = ASSETS_PATH)` no longer accepts `null`.
  - `OneFileInfo::__construct(string $path)`: the parameter was renamed from `$location`, which matters for named arguments.
  - In `AllFilesInfo` and `OneFileInfo`, `$path` is now declared by the constructor, so subclasses that redeclare it may conflict.
- **`View::SORTERS`, `FILTERS` and `DISPLAYERS`** are now typed constants (`const array`). This needs PHP 8.3 or later.
- **`View::runfix`-style actions** (`View` methods `deleteall`, `addtodb`, `removefromdb`) now explicitly return `null`. This is only a minor behaviour change.
- **Framework class moves.** `View`, `AllFilesInfo`, `OneFileInfo` and `ImagesPerFieldReport` now use `SilverStripe\Model\List\ArrayList`, `SilverStripe\Model\ArrayData` and similar classes. These are adaptations to CMS 6 and are not our own breaking change.
- **`OneFileInfo` now fetches its file with a cached `File::get()->filter()` query.** `OneFileInfo::inst()` now uses `::create()`, so it can be overridden through Injector.

### Composer

- Requires PHP `^8.4`. This is newly added.
- `silverstripe/cms` constraint changed from `^4 || ^5` to `^6.0`. SS4 and SS5 sites can no longer use this branch.
- `sunnysideup/flush` constraint changed from `5.x-dev` to `dev-main`.
