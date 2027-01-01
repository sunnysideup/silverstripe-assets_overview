<form class="ao-form" data-ao-quarantine method="post" action="">
    <h3>$Heading</h3>
    <p><strong>$Count file(s), $Size.</strong> They are moved out of public view, so their web addresses stop working. You can put them back.</p>
    <p class="ao-warn">Only links in the database were checked. Links in templates, code, emails and other websites will break.</p>
    <% if $Count %>
        <details>
            <summary>Files to move</summary>
            <ul>
                <% loop $Files %><li>$Path <small>($Note)</small></li><% end_loop %>
                <% if $MoreFiles %><li>... and $MoreFiles more</li><% end_if %>
            </ul>
        </details>
    <% end_if %>
    <% if $SkippedCount %>
        <details>
            <summary>Staying where they are ($SkippedCount)</summary>
            <ul>
                <% loop $Skipped %><li>$Path <small>($Note)</small></li><% end_loop %>
                <% if $MoreSkipped %><li>... and $MoreSkipped more</li><% end_if %>
            </ul>
        </details>
    <% end_if %>
    <% if $OldVersions %><p>$OldVersions old version(s) of files are also left where they are.</p><% end_if %>
    <% if $Count %>
        <label class="ao-confirm"><input type="checkbox" name="Confirmed" value="1" required> Move these files</label>
        <input type="hidden" name="SecurityID" value="$SecurityID">
        <input type="hidden" name="Only" value="$Only">
        <div class="ao-form__buttons">
            <button type="submit" class="btn btn-danger">Move</button>
            <button type="button" class="btn btn-outline-secondary" data-ao-close>Cancel</button>
        </div>
    <% end_if %>
    <p class="ao-form__message" data-ao-message aria-live="polite"></p>
    <ul data-ao-failed></ul>
</form>
