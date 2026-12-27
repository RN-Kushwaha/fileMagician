<?php
declare(strict_types=1);

/** Settings slide panel shared by the workspace and Server. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function settingsDrawer(): void
{
    ?>
<section id="settingsDrawer" class="drawer" aria-labelledby="settingsDrawerTitle" hidden>
    <header>
        <h2 id="settingsDrawerTitle">Settings</h2>
        <button type="button" data-close aria-label="Close settings"><i data-lucide="x"></i></button>
    </header>
    <div id="settingsDrawerContent"></div>
</section>
    <?php
}
