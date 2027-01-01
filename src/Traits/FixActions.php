<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Traits;

use SilverStripe\Assets\File;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Security\SecurityToken;
use Sunnysideup\AssetsOverview\Api\ListFixer;
use Sunnysideup\AssetsOverview\Api\Preview;
use Sunnysideup\AssetsOverview\Api\ViewAccess;
use Sunnysideup\ScaledUploads\Api\Resizer;

/**
 * "FIX - where possible" for the lists that are fixed file by file (see ListFixer): first a list of
 * what will change, then, once confirmed, a few files per request.
 */
trait FixActions
{
    public function fixplan(HTTPRequest $request): HTTPResponse
    {
        $issue = (string) $request->postVar('Issue');
        if (! $this->postIsAllowed($request) || ! ListFixer::handles($issue)) {
            return $this->notFound();
        }

        $this->alignLimits();
        $plan = ListFixer::singleton()->plan($issue);
        $shrink = in_array($issue, ListFixer::SHRINK, true);
        $restricted = array_flip(ViewAccess::singleton()->restrictedIDs());

        $files = ArrayList::create();
        foreach ($plan['files'] as $id => ['file' => $file, 'row' => $row]) {
            $notes = [File::format_size((int) $row->SizeBytes)];
            if ($shrink && $row->Width) {
                $notes[] = $row->Width . ' x ' . $row->Height . ' pixels';
            }

            // what publishing would change, in plain words
            if ($issue === 'modified') {
                foreach ($this->draftChanges($file, true) as $change) {
                    $notes[] = $change->Text;
                }
            }

            if (isset($restricted[$id])) {
                $notes[] = 'stays limited to certain people';
            }

            $files->push(ArrayData::create([
                'Path' => (string) $file->getFilename(),
                'Note' => implode(', ', $notes),
                'Thumb' => Preview::kindFor((string) $file->getExtension()) === 'image' ? static::previewLink($row, true) : '',
            ]));
        }

        $count = count($plan['files']);
        $resizer = Resizer::config();
        [$publishHeading, $publishIntro, $publishWarning] = $issue === 'modified'
            ? ['Publish draft changes', $count . ' live file(s) have changes that visitors do not see yet. Publishing makes those changes live.', 'Check what changes for each file before you go on.']
            : ['Publish', $count . ' draft file(s) go live, so visitors can open them.', 'Some may be drafts on purpose. Check the list before you go on.'];

        return $this->html('Fix', [
            'Heading' => $shrink ? 'Make large images smaller' : $publishHeading,
            'Intro' => $shrink
                ? $count . ' image(s) are scaled to fit ' . $resizer->get('max_width') . ' x ' . $resizer->get('max_height') . ' pixels and saved again, aiming for under the XL size. Their names and web addresses stay the same. Some may stay large.'
                : $publishIntro,
            'Warning' => $shrink
                ? 'The original images are replaced. There is no undo without a backup.'
                : $publishWarning,
            'Confirm' => $shrink ? 'I have a backup: replace these ' . $count . ' original(s)' : 'Yes, I am sure: publish ' . ($issue === 'modified' ? 'the changes to these ' : 'these ') . $count . ' file(s)',
            'Button' => $shrink ? 'Make smaller' : $publishHeading,
            'Done' => $shrink ? 'made smaller' : 'published',
            // one image at a time: each can take a while
            'PerRequest' => $shrink ? 1 : 10,
            'Issue' => $issue,
            'Count' => $count,
            'IDs' => implode(',', array_keys($plan['files'])),
            'Files' => $files,
            'Skipped' => $this->alignGroups($plan['skipped']),
            'SecurityID' => SecurityToken::inst()->getValue(),
        ]);
    }

    public function fixapply(HTTPRequest $request): HTTPResponse
    {
        $issue = (string) $request->postVar('Issue');
        if (! $this->postIsAllowed($request) || ! $request->postVar('Confirmed') || ! ListFixer::handles($issue)) {
            return $this->alignRefused();
        }

        $this->alignLimits();
        $ids = array_filter(array_map('intval', explode(',', (string) $request->postVar('IDs'))));

        return $this->json(['ok' => true] + ListFixer::singleton()->apply($issue, array_slice($ids, 0, 20)));
    }
}
