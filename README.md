# Silverstripe assets_overview module
[![Build Status](https://travis-ci.org/sunnysideup/silverstripe-assets_overview.svg?branch=master)](https://travis-ci.org/sunnysideup/silverstripe-assets_overview)
[![Scrutinizer Code Quality](https://scrutinizer-ci.com/g/sunnysideup/silverstripe-assets_overview/badges/quality-score.png?b=master)](https://scrutinizer-ci.com/g/sunnysideup/silverstripe-assets_overview/?branch=master)
[![codecov.io](https://codecov.io/github/sunnysideup/silverstripe-assets_overview/coverage.svg?branch=master)](https://codecov.io/github/sunnysideup/silverstripe-assets_overview?branch=master)

[![Latest Stable Version](https://poser.pugx.org/sunnysideup/assets_overview/version)](https://packagist.org/packages/sunnysideup/assets_overview)
[![License](https://poser.pugx.org/sunnysideup/assets_overview/license)](https://packagist.org/packages/sunnysideup/assets_overview)
[![Monthly Downloads](https://poser.pugx.org/sunnysideup/assets_overview/d/monthly)](https://packagist.org/packages/sunnysideup/assets_overview)


## TL;DR

### how to use:

To use this module, install it and browse to:

 * /admin/files-review/ - **File Review** (CMS menu: "File Review"), see below OR
 * /admin/assets-overview/ - the older front-end list of all images OR
 * /admin/reports/show/Sunnysideup-AssetsOverview-Reports-ImagesPerFieldReport - images per field

## File Review (admin/files-review)

A standard GridField (a ModelAdmin) with one row for every file: files in the database, **files that only have a live record**, **and files that are on disk but not in the database**. Click a row to expand it. Sort on any column, filter with the **Filter** button, export the list as CSV, 25 rows per page (`AssetsOverviewAdmin.page_size`). An **Update file details** button, next to **Export to CSV**, does all the background work (see below). It is shown when files still need their details worked out, or the last update finished more than 15 minutes ago (`FileDetail.update_stale_seconds`). A file that can not be read (e.g. permissions) does not stop the update: it is logged as a warning, stays listed as on disk, and its contents are skipped. While the list is empty, that button is green, on its own line with a short instruction, and the other buttons are hidden.

**Each row:** thumbnail, title and path (with a padlock before the title when a visitor who is not logged in can not open the file), folder, flag icons (not in the database, missing from disk, only on blocks without page, hard-coded link in text, used / not used, same name, identical copy, looks the same, large image, XL, XXL, not published, has a source; each problem has its own icon; colours say how bad it is: red (missing from disk, not in the database, may be the only version left, hard-coded link, XL and XXL, modified, live site only), orange (not used, only on blocks without page, leftover resized copy, same name, identical, look-alike, large image, draft), green (used, has a source)), size and dimensions, number of uses ("not checked" until usage has been looked up, "Not in use" when only blocks on no page use it), publish status (plus "Missing from disk" when the file is gone), and the source as a list that saves when you pick one (inline edit; see "Publishing changes" below).

**Expanded row:** the actions across the full width, then two columns. Left: the details (no picture, to save space: use the "Preview" action). Right: three boxes with their own headings, one under the other ("Used in", "Files with the same name", "Identical or look-alike images"; the last two are left out when there is nothing to show). Contents: the actions first (preview, edit in Files in a new tab, download, copy link: the address on the website, only for a file anyone can open; Share Review Link: the address of this file in File Review; refresh, move to another folder, merge, delete), then details (path with the file name in bold, status, who can view it when that is not everyone: groups, users, or "anyone who is logged in", and the folder it is set on; a warning with the file's date when the content on disk differs from the record; "created", "last changed" and "scanned" as a date and "x days ago"), a table of where it is used ("Title (Type, #ID)", linked to the CMS edit link of the record, or of the block / page it belongs to; "On page" says which page, or "No page found (orphaned block)"), files with the same name (with thumbnail, folder and file name on separate lines, size), identical / look-alike images (each with an "Open in File Review" link that opens that file in a new tab). A file that has the same name and is also identical or looks the same is listed once, under "Files with the same name", with the note "Same name, and identical file" (or "... looks the same"); the look-alike list only holds files with a different name. In both lists, and in the merge dialog, the folder and the file name are shown separately and the characters that differ from the file you are looking at are marked in red (only the part that differs, so "Star-reviews/" next to "Star-ratings/" marks "ating"), with a line saying what differs ("Different folder, same file name", "Same folder, different file name", etc.). When the file has unpublished changes, a box says what differs between the draft and the published version (moved to another folder, folder renamed, renamed, title, replaced file, permissions). For a file that is on disk but not in the database: details, preview, download, the files in the database with identical content (and whether their own copy is missing), and "Add to the database as a draft". A draft is private, so direct links to the file stop working until it is published. To publish straight away instead, set `Sunnysideup\AssetsOverview\Api\AddAndRemoveFromDb.publish_added_files: true`.

**Filters (all can be combined), in this order:** keyword (file name and title only), kind of file, file type (extension), folder (A to Z list of folders, with the number of files directly in each in brackets); in the database yes / no, on disk yes / no (so you can find files that are missing from disk or missing from the database), publish status (shown with the CMS's own status badges, "Draft" and "Modified": the markup core builds with `getStatusFlagMarkup()` from `FileDetail::getStatusFlags()`, using the wording of the versioned module and styled by the CMS stylesheet; the CMS has no badge for a published file, so "Published" is the same badge in the CMS's "live" green (`.badge.status-published` in this module's CSS, copied from the versioned-admin rules), and "Not in the database" uses the CMS grey (`status-archived`); "Live site only" marks a file that has a live record but no draft record); has a source yes / no, which source; used / not used, only on blocks without page, hard-coded link in text; same name, identical file, look-alike; large, scanned; file ID last (what the "Open in File Review" links use: `admin/files-review/?FileID=123` opens the browser showing just that file, with its row open). The order is the order of `FileDetail.searchable_fields`, and each label says what the filter matches (e.g. "Large (images from 488 KB, other files from 1.9 MB)", the limits come from `FileIndexer.warn_size_bytes` and `bad_size_bytes`).
The **Restricted access** button (with the other status buttons) lists files that only some people can view: logged in users, chosen groups or chosen users, set on the file or inherited from a folder. The published version counts.

**Sort:** name, size, colour, number of uses, status, source.

All yes / no filters (and the other lists) start on "(Any)", which means the filter is not used. The yes / no lists come from `sunnysideup/yes-no-any-filter`.

### Resized copies left behind

Resized copies (`photo__FitMax....jpg`) are not listed while their original is fine. A copy whose original has no record is listed as **Resized copy left behind**. A copy whose original has a record but is not on disk is listed as **Resized copy: original missing**: it may be the only version left. A file that is not in the database (or is live site only) lists its resized copies when you open it.

### Issue buttons

Below the list there is one button for each problem, with the number of files that have it, in rows: **Errors**, **Visibility**, **Usage**, **Doubles** and **Size** (`FileDetail::issues()`). The same choices are in the "Issue" filter. **No Source** (in the Visibility row) lists the files in the database without a source.

The **Visibility** row includes the publish state: **Draft only**, **Published with draft changes** and **Published** (a file is in one of the three).

The **Size** row is about file size (not pixels): **Large images** (500,000 bytes or more), **XL images** (2,000,000 or more), **XXL images** (10,000,000 or more), and for everything else (PDF, video, audio, etc.) **XL files** and **XXL files** with the same limits; each file is counted once. Files that are not images are not flagged as large below the XL size. Change the limits with `FileIndexer.warn_size_bytes`, `bad_size_bytes` and `huge_size_bytes`.

### FIX - where possible

Select one of the issue buttons and, when something can be done about it, a **FIX - where possible** button appears above the list. It only deals with that issue, shows what would change first, and asks for confirmation.

| List | What FIX does |
|---|---|
| Hard-coded link | Uses ID links (the "Align files" step). Only offered when at least one address can be converted |
| Missing from disk | Copies back an identical file, corrects the folder of the record, or archives an empty record |
| Not in the database | Adds the files to the database; those that can not be added can be moved instead |
| Resized copy left behind | Moves the copies out of public view (default admin) |
| Draft only (button: **Publish**) | Publishes them, after showing the list with thumbnails |
| Published with draft changes (button: **Publish draft changes**) | Publishes the changes, after showing per file what they are. Hard-coded links follow when a path changes |
| XL images, XXL images | Makes them smaller with the resizer of `sunnysideup/resize-all-images` / `silverstripe-scaled-uploads` (its `max_width` and `max_height`) |

Making images smaller replaces the original files (back up first). Name, type, web address and draft / published state stay; nothing is converted to webp. Left alone: GIF and other types, images with unpublished changes, images that text links to by address, records sharing one file, and files that saving would move. Some images stay over the XL size. The other lists need a person to decide, so they have no FIX. There is on purpose no way to unpublish everything in the **Published** list.

### Actions

The last row below the list, each button with a short explanation, and only shown when it has something to do:

 * **Align files**: there are hard-coded links (known once usage has been worked out), files missing from disk, files not in the database, records listed in the wrong folder or under the wrong name, published files that visitors can not open, or empty records.
 * **Move files not in the database** (default admin): there are files not in the database or resized copies left behind.
 * **Review moved files** (default admin): something has been moved.
 * **Clear saved file details**: empties the table behind the list (after a confirmation). No files or records change; run **Update file details** to fill it again.

Each action has a plain sentence saying what it is for, with the details under it.

### Thumbnails and previews

Every file has a thumbnail if it is a picture, also when it is protected or only on disk. "Preview" also shows PDF, video, sound and text files.

 * Pictures: JPG, PNG, GIF, WebP, AVIF, BMP, ICO and SVG. TIFF, HEIC and PSD are converted with ImageMagick (needs `ext-imagick`; without it they show an icon).
 * Office documents, zips and other types have no preview: download them.
 * Previews come from the `preview` action of File Review, for people who may open it. It takes the number of a row, never a path. What a picture is, is read from its content; images over `Preview.max_pixels` are not opened; SVG and text are sent with scripts blocked; text is only ever sent as plain text, and only the first `Preview.max_text_bytes`.

### Move files that are not in the database

For the **default admin only** (the one in `.env`; checked on every action). Two buttons in the **Actions** row:

**Move files not in the database** rebuilds the list and shows a dry run: the files and their total size, and what stays and why. Tick the box to move them. They go a few at a time (`Quarantine.move_batch_size`), each checked again just before it moves, to `assets/.protected/_not-in-database/<date-time>/`. It is safe to start again after stopping.

 * Moved: files on disk that are not in the database, and resized copies left behind.
 * Stay: live site only files; resized copies whose original is missing; files linked by their path from any text column, draft or live (also URL-encoded and JSON-escaped links); webp versions of a file in the database; files with the same content as a record whose own file is missing; old versions; and files that can not be read or moved. A file and its resized copies stay together.
 * **Links in templates, code, emails that have been sent and other websites are not checked** and will break until the file is put back.

**Review moved files** lists each run: download it as a zip (with `manifest.jsonl`, which says where each file came from, its size, hash, who moved it and when), put the files back (nothing is overwritten) or delete them for good.

The folder gets its own `.htaccess` and `web.config` that refuse every request. **Other web servers (e.g. nginx) need their own rule** that refuses `/assets/.protected/`. After a move, check that neither the old address of a file nor its new one returns it.

### Live site only files

A file with a `File_Live` record but no `File` record does not show in Files, but it is in the database and the website may still use it. It is listed as "In the database: yes" with the status **Live site only**. You can preview and download it; it can not be added, moved, merged or deleted from here, and its usage is not looked up.

### How disk files are matched to records

Paths are compared without doubled slashes. A file is matched by its path, or by its path with the hash folder (protected files).

### One table behind the list

The list reads one throw-away table, `AssetsOverview_FileDetail`, with one row per file (`FileID` links to the `File`; it is 0 for a file that is only on disk). Name, title, path, folder, extension, status, source, on disk, size, dimensions, colour, usage and the same-name / identical / look-alike counts are all columns in it, so every one of them can be filtered and sorted without limit. It is a cache: not versioned, safe to empty, rebuilt by the task below (or by the "Update file details" button).

 * Saving, publishing or deleting a file updates its row straight away (`FileExtension`).
 * "Update file details" (and the task) walks the assets folder. It leaves out resized copies, `.htaccess` and similar (`AllFilesInfo.not_real_file_substrings`), system files (TinyMCE's `_tinymce` folder and `web.config`; `FileIndexer.extra_ignored_substrings`), error pages, and files whose path is in the version history of a file that still exists (old versions; `FileIndexer.ignore_files_in_version_history`). Files whose record was deleted are listed, so they can be restored; "Move files not in the database" leaves them. Files in `.protected` are matched by their normal path.

### Where is a file used?

Looked up for the file when you open it, by the "Update file details" button (a hundred files at a time, `AssetsOverviewAdmin.usage_batch_size`), or by the task, and then kept (in `AssetsOverview_FileDetail`) until the file changes (`FileDetail.clear_usage_on_flush` can also drop it on every flush; it is off by default). It checks:

 * every has_one and many_many to a File or Image (draft and live tables),
 * every HTMLText / HTMLVarchar field: `[image id=..]` and `[file_link id=..]` shortcodes, and hard-coded `/assets/...` paths (including resized variants such as `photo__ScaleWidth100.jpg` and hashed paths).

Records that no longer exist (e.g. leftover join rows) are ignored. Blocks that no page owns are still listed (as orphaned) because they do use the file. Use the "Refresh details" button after you change content and want to see it straight away.

### Look-alike images

`jenssegers/imagehash` makes a 64-bit difference hash of a small version of every raster image, so the same picture is found at any size. Images up to `similar_distance` bits apart (default 5) are listed as "looks the same". The hash, size, dimensions and average colour (in the CSV export) are stored in `AssetsOverview_FileDetail`. This table is only a cache: it is safe to empty, it is not versioned, and it needs no migration.

### Publishing changes

Changes made in File Review do not leave files "Modified".

* **Source** (and a project's own inline lists that use `FilePublisher::writeColumns()`): the columns are written straight to the draft and published tables. This is **not a save on purpose**: saving also moves a file whose stored path does not match its folder, and links to its old address from other sites then stop working. No new version is made and nothing else that is waiting gets published.
* **Move to another folder:** saves and publishes, which **publishes everything waiting** on the file (rename, replaced file, permissions). Hard-coded links to the old paths are changed to the new one. A file that was never published stays a draft, so nothing becomes public by accident.

The standard Files section still has its own Save and Publish.

### File names that a save would change

Silverstripe cleans a file's name on every save, so saving an older file such as `māori.pdf` renames it and its old address stops working. To keep existing names (new uploads are still cleaned):

```yml
SilverStripe\Core\Injector\Injector:
  SilverStripe\Assets\FileNameFilter:
    class: Sunnysideup\AssetsOverview\Api\KeepExistingNamesFilter
```

### Where a file counts as used

`UsageFinder` searches has_one / many_many relations, every HTML field and the fields in `extra_fields` (e.g. URL or JSON fields of your own), in draft and live, also when an address is URL encoded. A block that no page owns counts as not in use, unless a virtual (reused) block shows it on a page. Results are stored: editing a page does not clear them. Delete and merge always search again. For an up to date list, run `sake tasks:assets-overview-scan-files --refresh-usage` from a nightly cron job.

### Hard-coded links

Turns `<a href="/assets/...">` into `<a href="[file_link,id=..]">` in every HTML field. **Back up the database first:** the text is written straight to the draft and live tables, each on their own, so nothing is published, no record becomes "Modified", and there is no new version to roll back to. Only addresses that belong to exactly one published file, on disk, that anyone can view are changed. Resized copies, unknown addresses and restricted files are reported and left alone. Add old domains of the site to `Sunnysideup\AssetsOverview\Api\PathLinkConverter.own_hosts`. A project can wrap the task in an atomic migration so it runs on release.

The "Move files not in the database" tool keeps files whose address appears in any text, including the `src` of an `[image]` whose record has been deleted.

### Aligning page text, records and files

```
sake tasks:assets-overview-align --list    # dry run
sake tasks:assets-overview-align --apply
```

A file that the current user may not read (e.g. the command line runs as another user than the web server) does not stop it: the file and its record are left as they are, and listed. Fix the permissions and run it again.

Back up the database first. In this order:

1. **Restore records** (`RecordRestorer`): a file that page text still uses, that is on disk and public, but whose record was deleted, gets its record back with the same ID (from the version history), published. No file is moved or changed.
2. **Match records with the files on disk** (`RecordAligner`), without changing any address: a record listed in another folder (or with another name) than where its file is gets corrected (otherwise the next save moves the file and its old address stops working), a missing file with an identical copy on disk is copied back, a published file that anyone may view but that is still protected is made public, empty records (no file, not used) are archived, and a file on disk without a record gets one (published when anyone can open it already, otherwise a draft; only rows are written, so nothing moves; older versions of a file that has a record are left alone).
3. **ID links and images** (`PathLinkConverter`): see below. An `<img>` becomes an `[image]` only when it will look the same (standard attributes, a width, the same shape as the picture).

Safe to run again. What can not be done is listed (e.g. the file is no longer on disk).

The same is in File Review:

* **Align files** (in the Actions row below the list): step 1 restores records, step 2 uses ID links. Each shows a dry run and asks for confirmation.
* **Restore record**: on a file that is only on disk and had a record before.
* **Use ID links**: on a file that some text links to by its address. Changes only that file's links and images.

Projects that want it done on release run `sake tasks:assets-overview-align --apply` from a migration.

### Move to another folder

**Move to another folder** (in the actions of an expanded row) opens a dialog: pick "top level" or type part of a folder's name and pick one of the matching folders. A published file is moved and published straight away (see "Publishing changes"), and text that links to it by its path (a hard-coded `/assets/Folder/file.jpg` link; shown as "hard-coded link" in the Used in table) is changed to the new path, republishing the records that were published and clean (like a merge). Links that use the file itself (images and files added in the editor, `[image id=..]`) keep working. A file that was never published stays a draft. It is refused when the folder already has a file with that name, or when you may not edit the file or the folder.

### Delete and merge

 * **Delete** always asks first, lists everywhere the file is used, offers a download first, and needs a tick box when the file is in use. The file is unpublished and removed (`doArchive`).
 * **Merge** lets you pick another file (same name, look-alike, or by ID) and which of the two to keep. You see a dry run of every record that will change. Then all has_one / many_many links, shortcodes and hard-coded paths are pointed at the kept file (draft is updated and republished if it had no unpublished changes; live-only versions are updated directly), and the other file is deleted. Nothing is deleted if any place could not be updated. A merge is refused when the file to keep is not published but the other one is, or when you may not edit something that uses the file. It warns about different shape, smaller size or a different file type. If the file to keep has no source, it gets the source of the deleted file.

### Source

`File` gets a `Source` has_one (`FileSource`, table `AssetsOverview_FileSource`). Edit the list of sources on the **Sources** tab of File Review (a starter list is added on dev/build when the table is empty; see `FileSource.default_sources`). The source of a file is picked in the **Source** column of the main list (it saves when you pick one); the expanded row does not show it. The list of sources shows the number of linked files and the start of the source's note (`FileSource.Note`, a free text field for licence details, who to credit, etc.). Each source shows a list of the files that have it, with thumbnails: find an existing file by name or title to link it, or unlink it (which only clears its source). Upload new files in the Files section first.

**Merging two sources:** `FileSource::mergeInto($keep)` moves every file of a source to another source and deletes the first. It only changes the source column (draft, live, versions and File Review's cache), so no file becomes "modified"; the kept source takes the website and note of the deleted one when it has none. From the command line: `vendor/bin/sake tasks:assets-overview-merge-sources --from="Short name" --into="Long name"` is a dry run that says how many files would move; add `--apply` to do it.
**Merge in the CMS:** open a source on the **Sources** tab, go to the **Merge** tab, choose the source to merge into, tick "I understand that this can not be undone" (a red warning says how many files move and that the source is deleted), then use the red "Merge into the selected source" button (`FileSourceItemRequestExtension`). Nothing happens without the choice and the tick. It needs the same permission as deleting a source (administrators only), checked again when the button is used.

**The "used" / "not used" filter only knows the files whose usage has been looked up.** A file is checked when you open its row, with the **Update file details** button, or by the overnight task; until then its "Used in" column says "not checked". A file only used in blocks that are on no page counts as not used.

**Update file details** (ADMIN and CSRF token) does, one after the other: brings the row of every database file up to date (`syncbatch`; finds new and missing files), looks for files that are only on disk (`scandisk`, one request), reads new and changed files (`scanbatch`), looks up usage (`usagebatch`) and recounts same-name, identical and look-alike files (`finishupdate`). The per-file steps work in small rounds, each carrying on after the last file of the one before, so the server time limit is not hit and a file that can not be read or checked can not make it loop. The page shows the step, how many files are left and an estimate of the time left for that step, and reloads the list when done; keep the page open. Usage is only looked up for unchecked files; once every file is checked, the button checks them all again (for after many page edits). Files that are only used in blocks that no page owns are flagged (and can be filtered with "Only used in blocks not on any page").

### Scanning (sites with thousands of files: run it overnight)

The slow work (size, dimensions, image hash, colour, and where each file is used) is stored in `AssetsOverview_FileDetail`. The "Update file details" button does the same from the browser in small rounds, so the server's time limit is not hit, however many files there are (looking up usage for about 8,300 files takes about 8 minutes this way). The task does it unattended, ideally every night on a big site. It (1) adds / refreshes a row for every database file, (2) finds files on disk that are not in the database, (3) reads new and changed files, (4) with `--usage` looks up usage, and (5) recounts same-name, identical and look-alike files. It works in rounds of 200 files, can be stopped and started again, and prints progress.

```
# nightly cron: scan new / changed files and look up usage for files not known to be used
# (new files, unused files, files only used in orphaned blocks). Files known to be used are left alone.
vendor/bin/sake tasks:assets-overview-scan-files --usage

# now and then: look up usage again for every file
vendor/bin/sake tasks:assets-overview-scan-files --usage --refresh-usage

vendor/bin/sake tasks:assets-overview-scan-files --force   # rescan every image too
vendor/bin/sake tasks:assets-overview-scan-files --limit=500  # stop after scanning 500 files
vendor/bin/sake tasks:assets-overview-scan-files --skip-disk # do not walk the assets folder
```

The task empties the ORM cache after every round (`batch_size` files), so memory stays flat however many files there are (locally about 75 MB with `--refresh-usage` over 8,000 files; it used to climb past 500 MB). Each round prints the memory in use.

Rough numbers (one local test): hashing a 4000 x 3000 JPEG took about 0.1 seconds and 40 MB of memory, and looking up usage for about 8,300 files took about 5 minutes. Sorting by size, the "used" filter and look-alike matching are only complete once the files have been scanned and usage has been looked up. The disk walk reads the whole assets folder (about 46,000 files locally) and takes a few seconds.

### Permissions

**Default admin only, out of the box.** Nothing needs to be set up for the default admin to see everything. File Review (`/admin/files-review/`), every action in it, the **Sources** tab, the `FileSource` records, the older `/assets-overview` page and the images per field report are limited to the default admin (the one set in `.env` with `SS_DEFAULT_ADMIN_USERNAME`). Without a default admin nobody can open them. To let every member with the `ADMIN` permission in:

```yml
Sunnysideup\AssetsOverview\Admin\AssetsOverviewAdmin:
  default_admin_only: false
```

Put that in your project's YAML config and flush. The default admin keeps access; other members with `ADMIN` gain it. Moving files that are not in the database stays default admin only.

Every action has the `ADMIN` code in `$allowed_actions` and checks `canView` again. The `FileDetail` cache rows themselves can not be created, edited or deleted by anyone (`canEdit` / `canCreate` / `canDelete` are false). The scan task is command line only (`can_run_in_browser` is false: a web request would hit the time limit); core still lets every task run in the browser in dev mode.

The endpoints that show or work things out (details and dialogs) only answer requests that carry `X-Requested-With` (set by the page's JavaScript), so another website can not make an administrator's browser trigger them. The CSV export puts a `'` in front of file names, titles and paths that start with `=`, `+`, `-` or `@` (spreadsheet formula injection). The older overview (`/assets-overview`, `Control/View.php`, `Control/Fix.php`) only uses `filter`, `sorter`, `displayer`, `extensions`, `limit` and `page` from the address after checking them against what the page offers, `ImagesPerFieldReport` only accepts a class / relation the dropdown lists, the cache is read back without letting it create objects, and the legacy convert, add-from-disk and delete-from-disk tasks only change anything for real on the command line. Everything shown is escaped (templates, `Convert::raw2xml` / `raw2att` in the cells), the JavaScript builds anything from data with `textContent`, the only `innerHTML` is server-built, escaped HTML, SQL values are bound parameters (identifiers come from the schema and config, never from the request), and "download" / "add to the database" for files on disk only accept paths that resolve to a file inside the assets folder.

Every action that changes something is a POST that needs the CMS security token, and also checks the permissions on the records it changes: delete needs `canDelete` of the file, move needs `canEdit` of the file and of the folder, merge needs `canDelete` of the file to remove, `canEdit` of the file to keep and `canEdit` of every record that uses the file, source needs `canEdit` of the file, "add to the database" needs `canCreate` of files. Actions that only fill the cache table (refresh, update file details) need the token and ADMIN, nothing more.

### Missing files and wrong hashes

A file that is in the database but not found on disk is often just a file with a wrong hash (copied, migrated or overwritten outside of Silverstripe). While a row is built or refreshed (the scan task, the browser's "Add them now", a file written or published, the row's refresh), a missing file with a filename is passed to the central `FileHasher` of `sunnysideup/resize-all-images`. If the file is on disk under another hash, the hash is fixed in `File`, `File_Live` and `File_Versions`, and the row shows the file as on disk. Files that are found are never touched. The scan task prints how many hashes it fixed. Switch off with `Sunnysideup\AssetsOverview\Api\FileIndexer.fix_hashes_of_missing_files: false`. Files that are not on disk at all stay "missing from disk".

### Adding your own columns (extension hooks)

| Extend | Hook | Use |
| --- | --- | --- |
| `Model\FileDetail` | `$db`, `$searchable_fields` | keep and filter your own data |
| `Model\FileDetail` | `updateFileSearchFields(FieldList $fields)` | turn your filters into lists |
| `Api\FileIndexer` | `updateFileDetail(FileDetail $detail, File $file)` | copy your file data into the row |
| `Admin\AssetsOverviewAdmin` | `updateFileColumns(array &$columns, array &$sorting, array &$exportColumns)` | list and CSV columns |
| `Api\FileMerger` | `updateMergedFile(File $remove, File $keep)` | carry data over when files are merged |
| `Model\FileSource` | `onBeforeMergeInto($keep)`, `onAfterMergeInto($keep)` | carry data over when sources are merged |

A list in a row can save itself: give the `<select>` `data-ao-inline-action` (your action), `data-ao-inline-field` (posted name) and `data-ao-file` (file ID), next to an element with `data-ao-inline-message`; a `note` in the JSON response is shown in `data-ao-inline-note`. Save with `FilePublisher::singleton()->saveAndPublish($file, ['YourColumn'])` (columns of the `File` table). Add lines to a file's details with `updateFileInfo(array &$info, File $file)`. Declare the action's `url_handlers` in YAML (on an extension they are ignored).

### Configuration

See `_config/config.yml` (`FileIndexer`) for the size and dimension warnings, the look-alike distance, and the classes excluded from the usage check.

If `sunnysideup/site-wide-search` is installed, the index records (`FileDetail`, `FileSource`) are added to its `default_exclude_classes`. Without this, a search across everything lists them as dead "File" results next to the real files.

### Tests

`tests/` holds PHPUnit tests for the parts that need no database (HTML link matching, paths of moved files, hash distance, colour sorting).


## Requirements



See [composer.json](composer.json) for details


### Suggested Modules



See [composer.json](composer.json) for details


## Installation


```
composer require sunnysideup/assets_overview
```

### Configuration



In the `_config` folder you will find the `assets_overview.yml.example`
file that shows options for the configuration of this module.

We recommend that you:

  1. copy these `assets_overview.yml.example` files into your
`app/_config` folder (where available - otherwise search for `private static $` in the module to see what can be configured)
  2. remove the .example extension,
  3. delete the lines you do not care about, and
  4. adjust the configurations that you would like to use.


## Contributing



We welcome any contributions. See [CONTRIBUTING.md](CONTRIBUTING.md) for more details.

## Paid assistance



You can pay us to create an improved / adapted version of this module for your own projects.  Please contact us if you like to find out more: [www.sunnysideup.co.nz](http://www.sunnysideup.co.nz).  For exmaple, we can write tests for this module.  

## Author



Sunny Side Up Ltd.


## Care to see more modules?

To find other modules, please visit [ssmods.com](http://ssmods.com/).
