<form class="ao-form" data-ao-post="mergefiles" method="post" action="">
    <% if $Problems %>
        <div class="ao-warn"><strong>This merge can not go ahead:</strong>
            <ul><% loop $Problems %><li>$Text</li><% end_loop %></ul>
        </div>
    <% end_if %>

    <% if $Remove %>
        <p>
            Delete <strong>$Remove.Name</strong> ($Remove.FolderPath, $Remove.SizeHuman<% if $Remove.Dimensions %>, $Remove.Dimensions<% end_if %>)<br>
            Keep <strong>$Keep.Name</strong> ($Keep.FolderPath, $Keep.SizeHuman<% if $Keep.Dimensions %>, $Keep.Dimensions<% end_if %>)
        </p>
    <% end_if %>

    <% if $Warnings %>
        <div class="ao-warn"><strong>Please check:</strong>
            <ul><% loop $Warnings %><li>$Text</li><% end_loop %></ul>
        </div>
    <% end_if %>

    <% if $CanMerge %>
        <h4>$ChangeCount record(s) will point at $Keep.Name</h4>
        <% if $Changes %>
            <ul class="ao-usage">
                <% loop $Changes %>
                    <li><span class="ao-badge">$Type</span> $Title <small>($Via; $Stage)</small></li>
                <% end_loop %>
            </ul>
        <% else %>
            <p class="ao-muted">Nothing uses $Remove.Name, so it will just be deleted.</p>
        <% end_if %>
        <p><a href="$DownloadLink">Download a copy of $Remove.Name first</a></p>
        <label class="ao-confirm"><input type="checkbox" name="Confirmed" value="1" required> I have checked the changes above</label>
        <input type="hidden" name="RemoveID" value="$RemoveID">
        <input type="hidden" name="KeepID" value="$KeepID">
        <input type="hidden" name="SecurityID" value="$SecurityID">
        <div class="ao-form__buttons">
            <button type="submit" class="btn btn-danger">Merge now</button>
        </div>
        <p class="ao-form__message" data-ao-message aria-live="polite"></p>
    <% end_if %>
</form>
