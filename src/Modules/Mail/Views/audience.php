<?php if (!defined('FM_PUBLIC')) { http_response_code(404); exit; } ?>
<details id="mailAudience">
    <summary>Newsletter subscribers</summary>
    <form id="audienceSearch" class="compactToolbar">
        <label>Search <input name="q" type="search" maxlength="256" placeholder="Email, list or tag"></label>
        <label>Exact list <input name="list" maxlength="40" placeholder="All lists"></label>
        <label>Status <select name="status">
            <option value="">All statuses</option><option value="pending">Pending</option><option value="active">Active</option>
            <option value="unsubscribed">Unsubscribed</option><option value="bounced">Bounced</option>
            <option value="complained">Complained</option><option value="blocked">Blocked</option>
        </select></label>
        <button>Search</button>
        <button id="audienceExport" type="button">Export matching CSV</button>
    </form>
    <form method="post" enctype="multipart/form-data" hidden id="audienceImport" class="mailFields">
        <label>Import into list <input name="list" required maxlength="40" placeholder="newsletter"></label>
        <label>CSV with email in the first column <input name="csv" type="file" accept=".csv,text/csv" required></label>
        <div><button>Import as pending</button></div>
    </form>
    <p id="audienceStatus" role="status"></p>
    <ul id="audienceRows"></ul>
    <div class="compactToolbar">
        <button type="button" id="audiencePrev" disabled>Previous</button>
        <button type="button" id="audienceNext" disabled>Next</button>
    </div>
</details>
