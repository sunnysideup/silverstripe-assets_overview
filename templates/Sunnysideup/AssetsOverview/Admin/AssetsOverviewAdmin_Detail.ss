<div class="ao-detail" data-ao-id="$ID" data-ao-name="$Name">
    <div class="ao-actions">
        <% if $PreviewURL %><button type="button" class="btn btn-outline-secondary btn-sm" data-ao-preview="$PreviewURL" data-ao-kind="$PreviewKind" data-ao-name="$Name">Large preview</button><% end_if %>
        <a class="btn btn-outline-secondary btn-sm" href="$EditLink">Edit in Files</a>
        <% if $PreviewURL %>
            <a class="btn btn-outline-secondary btn-sm" href="$DownloadLink">Download</a>
            <button type="button" class="btn btn-outline-secondary btn-sm" data-ao-copy="$PreviewURL">Copy URL</button>
        <% end_if %>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-ao-refresh title="Scan the file again and check where it is used">Refresh details</button>
        <% if $CanEdit %><button type="button" class="btn btn-outline-secondary btn-sm" data-ao-dialog="moveform">Move to another folder</button><% end_if %>
        <% if $CanEdit %><button type="button" class="btn btn-outline-primary btn-sm" data-ao-dialog="mergeform">Merge with another file</button><% end_if %>
        <% if $CanDelete %><button type="button" class="btn btn-outline-danger btn-sm" data-ao-dialog="confirmdelete">Delete</button><% end_if %>
        <% if $CanEdit %>
            <label class="ao-sourcepicker"><span>Source:</span>
                <select data-ao-source aria-label="Source of this file">
                    <option value="0">(not set)</option>
                    <% loop $Sources %><option value="$ID"<% if $Selected %> selected<% end_if %>>$Title</option><% end_loop %>
                </select>
            </label>
            <span class="ao-saved" data-ao-source-message aria-live="polite"></span>
        <% end_if %>
    </div>
    <small class="ao-corner">$ScannedInfo</small>

    <div class="ao-detail__lists">
        <section class="ao-section">
            <h3 class="ao-section__title">Used in ($UsageCount)</h3>
            <div class="ao-section__body">
            <% if $OnlyInOrphans %><p class="ao-warn"><strong>Not really in use.</strong> Every place that uses this file is a block that is not on any page.</p><% end_if %>
            <% if $Usage %>
                <table class="ao-table">
                    <thead><tr><th>Used in</th><th>How</th><th>Stage</th><th>On page</th></tr></thead>
                    <tbody>
                        <% loop $Usage %>
                            <tr<% if $Orphan %> class="ao-orphan"<% end_if %>>
                                <td><% if $Link %><a href="$Link">$Title</a><% else %>$Title<% end_if %> <small class="ao-muted">($Type, #$RecordID)</small></td>
                                <td>$Via</td>
                                <td>$Stage</td>
                                <td><% if $PageTitle %><% if $PageLink %><a href="$PageLink">$PageTitle</a><% else %>$PageTitle<% end_if %><% end_if %></td>
                            </tr>
                        <% end_loop %>
                    </tbody>
                </table>
                <% if $UsageCount > 100 %><p><small>Only the first 100 are listed.</small></p><% end_if %>
            <% else %>
                <p class="ao-muted">Not used in any relation, shortcode or link that we could find.</p>
            <% end_if %>
            <p><small class="ao-muted">Checked $UsageChecked. Kept until the file changes or the site is flushed.</small></p>
            </div>
        </section>

        <% if $SameName %>
        <section class="ao-section">
            <h3 class="ao-section__title">Files with the same name</h3>
            <div class="ao-section__body">
                <ul class="ao-others"><% loop $SameName %><% include Sunnysideup\AssetsOverview\Admin\AssetsOverviewAdmin_Mini %><% end_loop %></ul>
            </div>
        </section>
        <% end_if %>

        <% if $LooksSame %>
        <section class="ao-section">
            <h3 class="ao-section__title">Identical or look-alike images</h3>
            <div class="ao-section__body">
                <ul class="ao-others"><% loop $LooksSame %><% include Sunnysideup\AssetsOverview\Admin\AssetsOverviewAdmin_Mini %><% end_loop %></ul>
            </div>
        </section>
        <% end_if %>
    </div>

    <div class="ao-detail__main">
    <div class="ao-detail__preview">
        <% if $PreviewURL %>
            <button type="button" class="ao-previewbtn" data-ao-preview="$PreviewURL" data-ao-kind="$PreviewKind" data-ao-name="$Name" title="Show large preview">
                $PreviewImage
                <span>Large preview</span>
            </button>
        <% else %>
            $PreviewImage
        <% end_if %>
    </div>

    <div class="ao-detail__info">
        <dl class="ao-info">
            <% loop $Info %><dt>$Label</dt><dd>$Value</dd><% end_loop %>
        </dl>
        <% if $DraftChanges %>
            <div class="ao-warn">
                <strong>Unpublished changes.</strong> The published (live) version is not the same as the draft:
                <ul><% loop $DraftChanges %><li>$Text</li><% end_loop %></ul>
            </div>
        <% end_if %>
    </div>
    </div>
</div>
