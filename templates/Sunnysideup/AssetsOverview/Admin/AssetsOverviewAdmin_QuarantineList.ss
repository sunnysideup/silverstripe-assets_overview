<div class="ao-form">
    <h3>Moved files</h3>
    <% if $Batches %>
        <ul>
            <% loop $Batches %>
                <li><button type="button" class="btn btn-link" data-ao-batch="$Name">$Name</button>: $Count file(s), $Size</li>
            <% end_loop %>
        </ul>
    <% else %>
        <p>Nothing has been moved.</p>
    <% end_if %>
</div>
