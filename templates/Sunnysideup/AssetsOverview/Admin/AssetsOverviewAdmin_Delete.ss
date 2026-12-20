<form class="ao-form" data-ao-post="deletefile" method="post" action="">
    <h3>Delete $Name?</h3>
    <% if $CanDelete %>
        <% if $UsageCount %>
            <p class="ao-warn"><strong>This file is used in $UsageCount place(s).</strong> Deleting it will leave broken images or links there.</p>
            <ul class="ao-usage">
                <% loop $Usage %>
                    <li><span class="ao-badge">$Type</span> <% if $Link %><a href="$Link" target="_blank" rel="noopener">$Title</a><% else %>$Title<% end_if %> <small>($Via; $Stage)</small></li>
                <% end_loop %>
            </ul>
            <label class="ao-confirm"><input type="checkbox" name="Confirmed" value="1" required> I understand, delete it anyway</label>
        <% else %>
            <p>We could not find this file used anywhere.</p>
        <% end_if %>
        <p>It is unpublished and removed from the file list. <a href="$DownloadLink">Download a copy first</a> if you might need it again.</p>
        <input type="hidden" name="ID" value="$ID">
        <input type="hidden" name="SecurityID" value="$SecurityID">
        <div class="ao-form__buttons">
            <button type="submit" class="btn btn-danger">Delete</button>
            <button type="button" class="btn btn-outline-secondary" data-ao-close>Cancel</button>
        </div>
        <p class="ao-form__message" data-ao-message aria-live="polite"></p>
    <% else %>
        <p>You are not allowed to delete this file.</p>
        <button type="button" class="btn btn-outline-secondary" data-ao-close>Close</button>
    <% end_if %>
</form>
