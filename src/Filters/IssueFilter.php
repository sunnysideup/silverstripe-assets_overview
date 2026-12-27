<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Filters;

use Override;
use SilverStripe\ORM\DataQuery;
use SilverStripe\ORM\Filters\SearchFilter;
use Sunnysideup\AssetsOverview\Model\FileDetail;

/**
 * Filters the file browser on one of the problems in FileDetail::issues(). The value is only used to
 * pick a condition, it never ends up in the SQL.
 */
class IssueFilter extends SearchFilter
{
    #[Override]
    protected function applyOne(DataQuery $query)
    {
        $issue = FileDetail::issues()[(string) $this->getValue()] ?? null;

        return $issue ? $query->where($issue['where']) : $query;
    }

    #[Override]
    protected function excludeOne(DataQuery $query)
    {
        $issue = FileDetail::issues()[(string) $this->getValue()] ?? null;

        return $issue ? $query->where('NOT (' . $issue['where'] . ')') : $query;
    }
}
