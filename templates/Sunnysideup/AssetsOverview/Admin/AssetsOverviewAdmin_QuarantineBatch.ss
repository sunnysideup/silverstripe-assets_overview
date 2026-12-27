<div class="ao-form">
    <p><button type="button" class="btn btn-link" data-ao-quarantine-list>&larr; All moved files</button></p>
    <h3>Moved on $Batch</h3>
    <% if $HeldCount %>
        <form method="post" action="$ZipLink">
            <input type="hidden" name="Batch" value="$Batch">
            <input type="hidden" name="SecurityID" value="$SecurityID">
            <button type="submit" class="btn btn-outline-primary">Download zip</button>
        </form>
        <form data-ao-post="quarantinerestore" method="post" action="">
            <input type="hidden" name="Batch" value="$Batch">
            <input type="hidden" name="SecurityID" value="$SecurityID">
            <button type="submit" class="btn btn-outline-secondary">Put back ($HeldCount)</button>
            <p class="ao-form__message" data-ao-message aria-live="polite"></p>
        </form>
    <% end_if %>
    <ul>
        <% loop $Files %>
            <li>$Path <small>($Size, $At<% if $By %>, $By<% end_if %>)<% if not $IsHeld %> - no longer in this folder<% end_if %></small></li>
        <% end_loop %>
    </ul>
    <form data-ao-post="quarantinedelete" method="post" action="">
        <input type="hidden" name="Batch" value="$Batch">
        <input type="hidden" name="SecurityID" value="$SecurityID">
        <p class="ao-warn">Deleting can not be undone. Download the zip first.</p>
        <label class="ao-confirm"><input type="checkbox" name="Confirmed" value="1" required> Delete these files for good</label>
        <div class="ao-form__buttons">
            <button type="submit" class="btn btn-danger">Delete</button>
        </div>
        <p class="ao-form__message" data-ao-message aria-live="polite"></p>
    </form>
</div>
