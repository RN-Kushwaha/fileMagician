<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
?>
<section hidden class="drawer" id="hosting" aria-labelledby="hostingTitle">
    <header><h2 id="hostingTitle">Hosting tools</h2><button data-close aria-label="Close">×</button></header>
    <p>Save links in this browser. Use the regular sign-in URLs without passwords, session IDs or access tokens.</p>
    <form class="options">
        <label for="databaseUrl">Adminer or database panel</label>
        <input type="url" id="databaseUrl" placeholder="https://db.example.com/" autocomplete="off">
        <label for="terminalUrl">Hosting panel terminal</label>
        <input type="url" id="terminalUrl" placeholder="https://panel.example.com/terminal" autocomplete="off">
        <small>HTTPS or local HTTP. Leave a field empty to remove its link.</small>
        <span role="alert"></span>
        <button class="primary">Save links</button>
    </form>
</section>
