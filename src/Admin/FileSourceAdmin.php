<?php

declare(strict_types=1);

namespace Sunnysideup\AssetsOverview\Admin;

use Override;
use SilverStripe\Admin\ModelAdmin;
use Sunnysideup\AssetsOverview\Model\FileSource;

/**
 * Edit the list of file sources (stock sites, own photography, etc.).
 */
class FileSourceAdmin extends ModelAdmin
{
    private static string $url_segment = 'file-sources';

    private static string $menu_title = 'File sources';

    private static string $menu_icon_class = 'font-icon-link';

    private static int $menu_priority = -1;

    private static array $managed_models = [
        FileSource::class,
    ];

    private static array $required_permission_codes = [
        'ADMIN',
    ];

    /**
     * Access is "ADMIN" (below), so do not also list a separate "Access to File sources"
     * permission under the ADMIN code in the permission list.
     */
    private static bool $skip_permission_generation = true;

    /**
     * Core also lets in everyone with "Access to all CMS sections". Sources are for administrators only (default admin only if AssetsOverviewAdmin.default_admin_only is on).
     */
    #[Override]
    public function canView($member = null)
    {
        return AssetsOverviewAdmin::isAllowed($member);
    }
}
