<form class="ao-form" data-ao-post="movefile" data-ao-folders="$FoldersLink" method="post" action="" data-ao-id="$ID">
    <h3>Move $Name to another folder</h3>
    <% if $CanEdit %>
        <p>Now in: <strong>$CurrentFolder</strong></p>
        <% if $IsPublished %>
            <p>The file is published, so it is moved and published straight away.
                <% if $PathLinkCount %>
                    <strong>$PathLinkCount</strong> place(s) link to it by its path (a hard-coded link in text): those links are changed to the new path.
                <% else %>
                    No text links to it by its path. Links that use the file itself (images and files added in the editor) keep working.
                <% end_if %>
            </p>
            <% if $IsModified %>
                <p class="ao-warn">This file has unpublished changes. They are published too.</p>
            <% end_if %>
        <% else %>
            <p>This file is not published, so it stays a draft.</p>
        <% end_if %>

        <fieldset>
            <legend>Move to</legend>
            <label class="ao-candidate"><input type="radio" name="FolderID" value="0" required> (top level, no folder)</label>
            <label class="ao-folder-search">Find a folder: <input type="search" data-ao-folder-search placeholder="Type part of the folder name" autocomplete="off"></label>
            <div class="ao-folder-results" data-ao-folder-results aria-live="polite"></div>
        </fieldset>

        <input type="hidden" name="ID" value="$ID">
        <input type="hidden" name="SecurityID" value="$SecurityID">
        <div class="ao-form__buttons">
            <button type="submit" class="btn btn-primary">Move</button>
            <button type="button" class="btn btn-outline-secondary" data-ao-close>Cancel</button>
        </div>
        <p class="ao-form__message" data-ao-message aria-live="polite"></p>
    <% else %>
        <p>You are not allowed to change this file.</p>
        <button type="button" class="btn btn-outline-secondary" data-ao-close>Close</button>
    <% end_if %>
</form>
