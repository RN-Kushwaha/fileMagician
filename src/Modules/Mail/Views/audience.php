<?php if (!defined('FM_PUBLIC')) { http_response_code(404); exit; } ?>
<section id="mailAudience" hidden>
    <form id="audienceSearch" class="toolbar listTools" role="search">
        <input name="q" type="search" aria-label="Search subscribers" maxlength="256" placeholder="Search email, list or tag">
        <input name="list" aria-label="Exact list" maxlength="40" placeholder="Exact list name">
        <select name="status" aria-label="Filter by status">
            <option value="">All statuses</option><option value="pending">Pending</option><option value="active">Active</option>
            <option value="unsubscribed">Unsubscribed</option><option value="bounced">Bounced</option>
            <option value="complained">Complained</option><option value="blocked">Blocked</option>
        </select>
        <button class="iconButton" aria-label="Search" title="Search"><i data-lucide="search"></i></button>
        <button class="iconButton" type="reset" aria-label="Clear filters" title="Clear filters"><i data-lucide="rotate-ccw"></i></button>
    </form>
    <table id="audienceTable"><tbody id="audienceRows"></tbody></table>
    <div class="toolbar">
        <small id="audienceStatus" role="status"></small>
        <div class="compactToolbar" hidden>
            <button type="button" id="audiencePrev" disabled>Previous</button>
            <button type="button" id="audienceNext" disabled>Next</button>
        </div>
    </div>
    <dialog class="drawer" id="audienceDialog" aria-labelledby="audienceTitle">
        <header>
            <h2 id="audienceTitle"></h2>
            <button type="button" class="iconButton" aria-label="Close" title="Close"><i data-lucide="x"></i></button>
        </header>
        <p role="alert" id="audienceError"></p>
        <form method="post" enctype="multipart/form-data" hidden id="audienceImport" class="mailFields">
            <label>Import into list <input name="list" required maxlength="40" placeholder="newsletter"></label>
            <label>CSV with email in the first column <input name="csv" type="file" accept=".csv,text/csv" required></label>
            <div><button class="primary">Import as pending</button></div>
        </form>
        <div id="audienceDetails"></div>
    </dialog>
</section>
