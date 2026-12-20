<li class="ao-mini">
    <span class="ao-mini__thumb">$File.CMSThumbnail</span>
    <span class="ao-mini__text">
        <strong>$Name</strong>
        <small>$FolderPath, $SizeHuman<% if $Dimensions %>, $Dimensions<% end_if %>, $UsageText, $Status</small>
        <% if $Reason %><small class="ao-mini__reason">$Reason</small><% end_if %>
    </span>
    <% if $PreviewURL %><button type="button" class="btn btn-outline-secondary btn-sm" data-ao-preview="$PreviewURL" data-ao-kind="image" data-ao-name="$Name">Preview</button><% end_if %>
</li>
