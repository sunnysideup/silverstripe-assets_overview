<div class="ao-detail ao-detail--disk" data-ao-detail-id="$ID" data-ao-name="$Name">
    <div class="ao-actions">
        <a class="btn btn-outline-secondary btn-sm" href="$DownloadLink">Download</a>
        <button type="button" class="btn btn-outline-primary btn-sm" data-ao-addtodb data-ao-detail-id="$ID">Add to the database and publish it</button>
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
        <p class="ao-warn">This file is on disk, but there is no record of it in the database, so it can not be used on the website through the CMS.</p>
        <dl class="ao-info">
            <% loop $Info %><dt>$Label</dt><dd>$Value</dd><% end_loop %>
        </dl>
    </div>
</div>
