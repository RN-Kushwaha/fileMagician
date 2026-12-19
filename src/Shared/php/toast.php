<?php
declare(strict_types=1);

/** Keep the notification text separate from its controls and live announcements. */
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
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
