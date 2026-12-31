<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Api;

use SilverStripe\Assets\File;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\DataList;
use SilverStripe\Security\InheritedPermissions;
use SilverStripe\Versioned\Versioned;

/**
 * Who can view a file, when that is not everyone. The published version counts; a file that was
 * never published is judged on its draft. A file set to "inherit" follows its folder.
 */
class ViewAccess
{
    use Injectable;

    private const RESTRICTED = [
        InheritedPermissions::LOGGED_IN_USERS,
        InheritedPermissions::ONLY_THESE_USERS,
        InheritedPermissions::ONLY_THESE_MEMBERS,
    ];

    /**
     * @var int[]|null
     */
    private ?array $restrictedIDs = null;

    /**
     * IDs of all files (and folders) with limited viewers, set on them or inherited.
     *
     * @return int[]
     */
    public function restrictedIDs(): array
    {
        if ($this->restrictedIDs === null) {
            $live = $this->onStage(Versioned::LIVE, fn (): array => $this->restrictedOnCurrentStage());
            $draft = $this->onStage(Versioned::DRAFT, fn (): array => $this->restrictedOnCurrentStage());
            $published = $draft === [] ? [] : $this->onStage(Versioned::LIVE, fn (): array => $this->allFiles()->filter('ID', $draft)->column('ID'));
            $this->restrictedIDs = array_map('intval', array_values(array_unique(array_merge($live, array_diff($draft, $published)))));
        }

        return $this->restrictedIDs;
    }

    /**
     * In plain words, for the details of a file. Empty when anyone can view it.
     */
    public function describe(File $file): string
    {
        $live = Versioned::get_by_stage(File::class, Versioned::LIVE)->byID((int) $file->ID);
        $stage = $live instanceof File ? Versioned::LIVE : Versioned::DRAFT;
        $text = $this->onStage($stage, fn (): string => $this->describeRule($live instanceof File ? $live : $file));
        if (! $live instanceof File) {
            $text = trim('Not published, so it is not public. ' . ($text ?: 'People who use the CMS can view it.'));
        }

        return $text;
    }

    protected function describeRule(File $file): string
    {
        $rule = $file;
        while ($rule->CanViewType === InheritedPermissions::INHERIT && $rule->ParentID) {
            $parent = File::get()->byID((int) $rule->ParentID);
            if (! $parent instanceof File) {
                break;
            }

            $rule = $parent;
        }

        if (! in_array($rule->CanViewType, self::RESTRICTED, true)) {
            return '';
        }

        $text = match ($rule->CanViewType) {
            InheritedPermissions::ONLY_THESE_USERS => 'Only these groups: ' . $this->names($rule->ViewerGroups()->setDataQueryParam('Subsite.filter', false), 'Title'),
            InheritedPermissions::ONLY_THESE_MEMBERS => 'Only these users: ' . $this->names($rule->ViewerMembers(), 'Name'),
            default => 'Anyone who is logged in',
        };
        if ((int) $rule->ID !== (int) $file->ID) {
            $text .= ' (set on the folder "' . trim((string) $rule->getFilename(), '/') . '")';
        }

        return $text . '. Administrators can always view it.';
    }

    protected function names(iterable $records, string $field): string
    {
        $names = [];
        foreach ($records as $record) {
            $names[] = trim((string) $record->{$field}) ?: '#' . (int) $record->ID;
        }

        return $names === [] ? '(none chosen)' : implode(', ', $names);
    }

    /**
     * Files and folders with their own limit, then everything below them that inherits it.
     *
     * @return int[]
     */
    protected function restrictedOnCurrentStage(): array
    {
        $found = [];
        $ids = $this->allFiles()->filter('CanViewType', self::RESTRICTED)->column('ID');
        while ($ids !== []) {
            $found = array_merge($found, $ids);
            $children = $this->allFiles()->filter(['ParentID' => $ids, 'CanViewType' => InheritedPermissions::INHERIT]);
            $ids = array_diff($children->column('ID'), $found);
        }

        return $found;
    }

    /**
     * Files of every subsite (the setting does nothing without the subsites module).
     */
    protected function allFiles(): DataList
    {
        return File::get()->setDataQueryParam('Subsite.filter', false);
    }

    protected function onStage(string $stage, callable $callback): mixed
    {
        return Versioned::withVersionedMode(static function () use ($stage, $callback): mixed {
            Versioned::set_stage($stage);

            return $callback();
        });
    }
}
