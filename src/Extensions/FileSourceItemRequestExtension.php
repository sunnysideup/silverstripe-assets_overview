<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Extensions;

use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\FormAction;
use SilverStripe\Forms\GridField\GridFieldDetailForm_ItemRequest;
use SilverStripe\Forms\Form;
use SilverStripe\Core\Validation\ValidationResult;
use Sunnysideup\AssetsOverview\Admin\AssetsOverviewAdmin;
use Sunnysideup\AssetsOverview\Model\FileSource;

/**
 * Adds a "Merge into another source" button to the edit form of a file source (Sources tab of the
 * file browser). The source to merge into and the confirmation tick box are fields on the form, see
 * FileSource::getCMSFields(). The merge itself is FileSource::mergeInto().
 *
 * @property GridFieldDetailForm_ItemRequest|FileSourceItemRequestExtension $owner
 */
class FileSourceItemRequestExtension extends Extension
{
    private static array $allowed_actions = [
        'doMergeSource',
    ];

    public function updateFormActions(FieldList $actions): void
    {
        $record = $this->owner->getRecord();
        if ($record instanceof FileSource && $record->isInDB() && $record->canDelete()) {
            $actions->insertAfter(
                'MajorActions',
                FormAction::create('doMergeSource', 'Merge into the selected source')
                    ->setUseButtonTag(true)
                    ->setValidationExempt(true)
                    ->addExtraClass('btn-outline-danger')
            );
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function doMergeSource(array $data, Form $form): ?HTTPResponse
    {
        $record = $this->owner->getRecord();
        $keepID = (int) ($data['MergeIntoID'] ?? 0);
        $keep = $keepID > 0 ? FileSource::get()->byID($keepID) : null;

        // checked here again: the button is only a convenience, the permissions are the real rule
        if (! $record instanceof FileSource || ! $record->canDelete() || ! $keep instanceof FileSource || ! $keep->canEdit()) {
            $form->sessionMessage('Choose the source to merge into. Nothing was changed.', 'bad');
            return $this->owner->getController()->redirectBack();
        }

        if (empty($data['ConfirmMerge']) || (int) $keep->ID === (int) $record->ID) {
            $form->sessionMessage('Tick the box to confirm the merge. Nothing was changed.', 'bad');
            return $this->owner->getController()->redirectBack();
        }

        $title = (string) $record->Title;
        $count = $record->mergeInto($keep);
        $message = Convert::raw2xml(sprintf('Merged "%s" into "%s": %d file(s) moved and "%s" deleted.', $title, $keep->Title, $count, $title));

        $controller = Controller::curr();
        if ($controller->hasMethod('getEditForm')) {
            $controller->getEditForm()->sessionMessage($message, 'good', ValidationResult::CAST_HTML);
        }

        // the source is gone, so go back to the list of sources
        $controller->getRequest()->addHeader('X-Pjax', 'Content');
        $controller->getResponse()->addHeader('X-Status', rawurlencode($message));

        return $controller->redirect(AssetsOverviewAdmin::singleton()->getLinkForModelClass(FileSource::class), 302);
    }
}
