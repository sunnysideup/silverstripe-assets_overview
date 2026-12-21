<div class="ao-form" data-ao-merge data-ao-plan-url="$PlanLink" data-ao-id="$ID">
    <h3>Merge $Name with another file</h3>
    <p>Everything that uses one of the two files (pages, blocks, links in text) is changed to use the other one. Then the unwanted file is deleted. You will see exactly what changes before anything happens.</p>

    <% if $Candidates %>
        <fieldset>
            <legend>Pick the other file</legend>
            <% loop $Candidates %>
                <label class="ao-candidate">
                    <input type="radio" name="Other" value="$ID">
                    <span class="ao-mini">
                        <span class="ao-mini__thumb">$File.CMSThumbnail</span>
                        <span class="ao-mini__text"><% include Sunnysideup\AssetsOverview\Admin\AssetsOverviewAdmin_PathDiff %><small>$SizeHuman<% if $Dimensions %>, $Dimensions<% end_if %>, $UsageText</small><small class="ao-mini__reason">$Reason</small></span>
                    </span>
                </label>
            <% end_loop %>
        </fieldset>
    <% else %>
        <p class="ao-muted">No files with the same name or look found.</p>
    <% end_if %>

    <label class="ao-other-id">Or use a file ID: <input type="number" min="1" name="OtherID" placeholder="e.g. 1234"></label>

    <fieldset>
        <legend>Which file do you want to keep?</legend>
        <label><input type="radio" name="Direction" value="keep-other" checked> Keep the file I picked, delete <strong>$Name</strong></label>
        <label><input type="radio" name="Direction" value="keep-this"> Keep <strong>$Name</strong>, delete the file I picked</label>
    </fieldset>

    <div class="ao-form__buttons">
        <button type="button" class="btn btn-primary" data-ao-plan>Show what would change</button>
        <button type="button" class="btn btn-outline-secondary" data-ao-close>Cancel</button>
    </div>
    <div class="ao-plan" data-ao-plan-result aria-live="polite"></div>
</div>
