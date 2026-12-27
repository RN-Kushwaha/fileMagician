<?php
declare(strict_types=1);

/** Keep the notification text separate from its controls and live announcements. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function renderToast(): void
{
    $sessionWindow = fileMagicianSessionWindow();
    ?>
<section id="sessionNotice" class="toast" popover="manual" data-tone="warning" aria-label="Session notice"
    data-expires-in="<?= max(0, $sessionWindow['deadline'] - time()) ?>"
    data-renewable="<?= $sessionWindow['renewable'] ? '1' : '0' ?>"
    data-scope="<?= h(fileMagicianSessionScope(loginCredentials())) ?>">
    <p role="status"></p>
    <button type="button" class="primary">Keep me logged in</button>
    <a href="<?= h(routeUrl('login', ['reauth'=>'1'])) ?>" target="_blank" rel="noopener noreferrer" hidden>Sign in again</a>
</section>
<div id="msg" role="region" aria-label="Notifications" hidden></div>
<template id="toastTemplate">
    <div class="toast">
        <span class="toastIcon" aria-hidden="true"></span>
        <span class="toastMessage"></span>
        <button type="button" class="dismissToast" title="Dismiss notification" aria-label="Dismiss notification"></button>
        <span class="toastTrack" aria-hidden="true"><span></span></span>
    </div>
</template>
<div id="toastStatus" class="visuallyHidden" role="status" aria-atomic="false" aria-relevant="additions"></div>
<div id="toastAlert" class="visuallyHidden" role="alert" aria-atomic="false" aria-relevant="additions"></div>
    <?php
}
