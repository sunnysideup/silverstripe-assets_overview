<li class="ao-mini">
    <span class="ao-mini__thumb">$File.CMSThumbnail</span>
    <span class="ao-mini__text">
        <% include Sunnysideup\AssetsOverview\Admin\AssetsOverviewAdmin_PathDiff %>
        <small>$SizeHuman<% if $Dimensions %>, $Dimensions<% end_if %>, $UsageText, $Status</small>
        <% if $Reason %><small class="ao-mini__reason">$Reason</small><% end_if %>
    </span>
    <a class="btn btn-outline-secondary btn-sm" href="$BrowserLink" target="_blank" rel="noopener" title="Open this file in the file browser (new tab)">Open in file browser</a>
    <% if $PreviewURL %><button type="button" class="btn btn-outline-secondary btn-sm" data-ao-preview="$PreviewURL" data-ao-kind="image" data-ao-name="$Name">Preview</button><% end_if %>
</li>
