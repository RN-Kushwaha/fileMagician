<?php
declare(strict_types=1);
if (!defined('FM_PUBLIC')) {
    http_response_code(404);
    exit;
}
?>
<section class="activityPage" id="activity" data-activity-view="<?= $escape($view) ?>" aria-label="<?= $escape($pageTitle) ?>">
    <?php if (!$indexed): ?>
        <p id="shortcutNotice" role="note" hidden>Bookmarks and recent files are saved only in this browser. Clearing site data removes both lists. Your files stay on the server.</p>
    <?php endif ?>
    <form id="activityFilters">
        <div class="activityField">
            <i data-lucide="search" aria-hidden="true"></i>
            <input type="search" name="q" maxlength="256" placeholder="<?= $escape('Search ' . strtolower($views[$view])) ?>" aria-label="Search records">
        </div>
        <button type="button" id="activityDateToggle" class="iconButton" title="Filter by date" aria-label="Filter by date" aria-controls="activityDates" aria-expanded="false"><i data-lucide="calendar-range"></i></button>
        <button class="iconButton" title="Search records" aria-label="Search records"><i data-lucide="search"></i></button>
        <button type="reset" class="iconButton" title="Reset filters" aria-label="Reset filters"><i data-lucide="rotate-ccw"></i></button>
        <div id="activityDates" hidden>
            <label>From <input type="date" name="from"></label>
            <label>To <input type="date" name="until"></label>
        </div>
    </form>
    <div id="activityResults" aria-live="polite"></div>
    <div id="activityPager"></div>
</section>
