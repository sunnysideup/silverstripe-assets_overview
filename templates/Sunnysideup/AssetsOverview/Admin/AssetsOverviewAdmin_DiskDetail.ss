<div class="ao-detail ao-detail--disk" data-ao-detail-id="$ID" data-ao-name="$Name">
    <div class="ao-actions">
        <% if $IsOnDisk %>
            <a class="btn btn-outline-secondary btn-sm" href="$DownloadLink">Download</a>
        <% end_if %>
        <% if $CanRestore %>
            <button type="button" class="btn btn-primary btn-sm" data-ao-restore data-ao-detail-id="$ID">Restore record</button>
        <% end_if %>
        <% if not $IsLiveOnly && not $IsLeftoverCopy && not $IsOnlyVersion %>
            <button type="button" class="btn btn-outline-primary btn-sm" data-ao-addtodb data-ao-detail-id="$ID">Add to the database as a draft</button>
        <% end_if %>
        <span class="ao-saved" data-ao-message aria-live="polite"></span>
    </div>

    <div class="ao-detail__preview">
        <% if $PreviewURL %>
            <button type="button" class="ao-previewbtn" data-ao-preview="$PreviewURL" data-ao-kind="$PreviewKind" data-ao-name="$Name" title="Show large preview">
                <% if $PreviewKind == 'image' %><img src="$PreviewURL" alt="" loading="lazy"><% end_if %>
                <% if $PreviewKind != 'image' %><span>Large preview</span><% end_if %>
            </button>
        <% end_if %>
    </div>

    <div class="ao-detail__info">
        <% if $CanRestore %>
            <p class="ao-warn">This file had a record that was deleted. <strong>Restore record</strong> brings it back with the same ID, published, so inserted images and links work again.</p>
        <% end_if %>
        <% if $IsLeftoverCopy %>
            <p class="ao-warn">This is a resized copy left behind: there is no record of the file it was made from. Check for direct links to it before you move or delete it.</p>
        <% else_if $IsOnlyVersion %>
            <p class="ao-warn"><strong>Keep this file.</strong> The file it was made from is in the database but missing from disk, so this may be the only version left.</p>
        <% else_if $IsLiveOnly %>
            <p class="ao-warn">This file has a live record but no draft record, so it does not show in Files. The website may still be using it.</p>
        <% else %>
            <p class="ao-warn">This file is on disk, but there is no record of it in the database, so it can not be used on the website through the CMS. Adding it as a draft makes it private: direct links to it stop working until you publish it.</p>
        <% end_if %>
        <% if $Identical %>
            <p>Identical to:</p>
            <ul>
                <% loop $Identical %>
                    <li><a href="$BrowserLink" target="_blank" rel="noopener">$Path</a><% if $IsMissing %> (missing from disk, so this may be the only copy)<% end_if %></li>
                <% end_loop %>
            </ul>
        <% end_if %>
        <dl class="ao-info">
            <% loop $Info %><dt>$Label</dt><dd>$Value</dd><% end_loop %>
        </dl>
        <% if $Copies %>
            <p>Resized copies of this file ($Copies.Count). Move or delete them together with it, or they stay behind:</p>
            <ul>
                <% loop $Copies %><li>$Path</li><% end_loop %>
            </ul>
        <% end_if %>
    </div>
</div>
