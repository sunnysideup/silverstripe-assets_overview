<div>
    <h3>$Heading</h3>
    <% if $Only == 'links' %>
        <p>A typed file address breaks when the file is moved or renamed. This swaps it for a link that keeps working.</p>
    <% else_if $Only == 'add' %>
        <p>Some files on the server are not in the website's list. This adds them, so you can manage them in Files.</p>
    <% else_if $Only == 'missing' %>
        <p>The website lists some files that are not where it expects them. This gets back the ones it can.</p>
    <% else_if not $FileID %>
        <p>Fix up any data mismatches, in three steps.</p>
    <% end_if %>
    <p class="ao-warn">Changes go straight into the database, without new versions. Back up the database first. No file address changes.</p>

    <% if $ShowTextSteps %>
        <h4>Step 1: restore deleted records</h4>
        <p><strong>$RestoreCount file(s)</strong> are still used in text and on disk, but their record was deleted. They come back with the same ID, published.</p>
        <% if $RestoreCount %>
            <details>
                <summary>Files to restore</summary>
                <ul><% loop $RestoreFiles %><li>$Text</li><% end_loop %></ul>
                <% if $RestoreCount > 200 %><p><small>Only the first 200 are listed.</small></p><% end_if %>
            </details>
        <% end_if %>
        <% loop $RestoreSkipped %>
            <details>
                <summary>Can not be restored: $Reason ($Count)</summary>
                <ul><% loop $Lines %><li>$Text</li><% end_loop %></ul>
            </details>
        <% end_loop %>
        <% if $RestoreCount %>
            <form class="ao-form" data-ao-post="alignrestore" data-ao-only="$Only" method="post" action="">
                <label class="ao-confirm"><input type="checkbox" name="Confirmed" value="1" required> I have a backup: restore these records</label>
                <input type="hidden" name="SecurityID" value="$SecurityID">
                <div class="ao-form__buttons"><button type="submit" class="btn btn-primary">Restore records</button></div>
                <p class="ao-form__message" data-ao-message aria-live="polite"></p>
            </form>
        <% end_if %>
        <h4>Step 2: use ID links</h4>
    <% end_if %>

    <% if $ShowTextSteps && not $ShowLinks %>
        <p class="ao-muted">Do step 1 first.</p>
    <% end_if %>
    <% if $ShowLinks %>
        <p><strong>$Links link(s) and $Images image(s)</strong> typed as addresses become ID links, in $Records record(s), with draft and live counted separately. They then keep working when a file is moved or renamed.</p>
        <% loop $LinkSkipped %>
            <details>
                <summary>Left alone: $Reason ($Count)</summary>
                <ul><% loop $Lines %><li>$Text</li><% end_loop %></ul>
            </details>
        <% end_loop %>
        <% if $Links || $Images %>
            <form class="ao-form" data-ao-post="alignlinks" method="post" action="">
                <label class="ao-confirm"><input type="checkbox" name="Confirmed" value="1" required> I have a backup: change these</label>
                <input type="hidden" name="SecurityID" value="$SecurityID">
                <% if $FileID %><input type="hidden" name="ID" value="$FileID"><% end_if %>
                <div class="ao-form__buttons"><button type="submit" class="btn btn-primary">Use ID links</button></div>
                <p class="ao-form__message" data-ao-message aria-live="polite"></p>
            </form>
        <% end_if %>
    <% end_if %>

    <% if $ShowRecordSteps %>
        <% if not $Only %><h4>Step 3: match records with the files on disk</h4><% end_if %>
        <ul>
            <% if $Only != 'add' %>
            <li>$MoveCount record(s) are listed in another folder than where the file is. The record changes, the file and its address do not.</li>
            <li>$CopyCount missing file(s) have an identical copy on disk, which is copied back.</li>
            <li>$PublishCount published file(s) are still protected and are made public.</li>
            <li>$RemoveCount empty record(s), without a file and not used, are archived.</li>
            <% end_if %>
            <% if $Only != 'missing' %>
            <li>$AddCount file(s) on disk that are not in the database are added: published when anyone can open them already, otherwise as a draft. Deleted files that are still on disk show up again.</li>
            <% end_if %>
        </ul>
        <% loop $RecordSkipped %>
            <details>
                <summary>To check: $Reason ($Count)</summary>
                <ul><% loop $Lines %><li>$Text</li><% end_loop %></ul>
            </details>
        <% end_loop %>
        <% if $RecordChanges %>
            <form class="ao-form" data-ao-post="alignrecords" method="post" action="">
                <label class="ao-confirm"><input type="checkbox" name="Confirmed" value="1" required> I have a backup: fix these</label>
                <input type="hidden" name="SecurityID" value="$SecurityID">
                <input type="hidden" name="Only" value="$Only">
                <div class="ao-form__buttons"><button type="submit" class="btn btn-primary"><% if $Only == 'add' %>Add to the database<% else %>Match records<% end_if %></button></div>
                <p class="ao-form__message" data-ao-message aria-live="polite"></p>
            </form>
        <% end_if %>
        <% if $CanMoveInstead %>
            <p>Files that can not be added can be moved out of public view instead.</p>
            <button type="button" class="btn btn-outline-secondary" data-ao-quarantine-plan data-ao-only="notindb">Move them instead</button>
        <% end_if %>
    <% end_if %>
</div>
