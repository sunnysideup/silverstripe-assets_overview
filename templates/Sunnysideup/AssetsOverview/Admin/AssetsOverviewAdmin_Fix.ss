<div>
    <h3>$Heading</h3>
    <p>$Intro</p>
    <% if $Count %>
        <p class="ao-warn">$Warning</p>
        <ul class="ao-fixlist">
            <% loop $Files %>
                <li>
                    <span class="ao-fixlist__thumb"><% if $Thumb %><img class="ao-thumb" loading="lazy" src="$Thumb" alt=""><% end_if %></span>
                    <span>$Path <small class="ao-muted">$Note</small></span>
                </li>
            <% end_loop %>
        </ul>
    <% end_if %>
    <% loop $Skipped %>
        <details>
            <summary>Left alone: $Reason ($Count)</summary>
            <ul><% loop $Lines %><li>$Text</li><% end_loop %></ul>
        </details>
    <% end_loop %>
    <% if $Count %>
        <form class="ao-form" data-ao-rounds="fixapply" data-ao-per-request="$PerRequest" data-ao-done="$Done" method="post" action="">
            <label class="ao-confirm"><input type="checkbox" name="Confirmed" value="1" required> $Confirm</label>
            <input type="hidden" name="SecurityID" value="$SecurityID">
            <input type="hidden" name="Issue" value="$Issue">
            <input type="hidden" name="IDs" value="$IDs">
            <div class="ao-form__buttons">
                <button type="submit" class="btn btn-primary">$Button</button>
                <button type="button" class="btn btn-outline-secondary" data-ao-close>Cancel</button>
            </div>
            <p class="ao-form__message" data-ao-message aria-live="polite"></p>
            <ul data-ao-failed></ul>
        </form>
    <% end_if %>
</div>
