<?php
declare(strict_types=1);

/** Render a local page-level 404 without exposing the requested path or starting a session. */
header_remove('X-Powered-By');
http_response_code(404);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$accept = $_SERVER['HTTP_ACCEPT'] ?? '*/*';
$destination = $_SERVER['HTTP_SEC_FETCH_DEST'] ?? '';
if (!defined('FM_PRETTY_AUTH_ROUTES') || defined('FM_PACKAGED')
    || !in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)
    || (!str_contains($accept, 'text/html') && !str_contains($accept, '*/*'))
    || !in_array($destination, ['', 'document', 'iframe', 'frame'], true)) {
    header('Content-Type: text/plain; charset=UTF-8');
    exit;
}

header('Content-Type: text/html; charset=UTF-8');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; base-uri 'none'; frame-ancestors 'self'");
if ($_SERVER['REQUEST_METHOD'] === 'HEAD') exit;
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Page not found · fileMagician</title>
    <link rel="icon" type="image/png" sizes="32x32" href="<?= htmlspecialchars(publicAssetUrl('favicon-32x32.png')) ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= htmlspecialchars(publicAssetUrl('apple-touch-icon.png')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(publicAssetUrl('assets/css/style.css')) ?>">
    <script type="module" src="<?= htmlspecialchars(publicAssetUrl('assets/js/not-found.js')) ?>"></script>
</head>
<body class="notFound">
    <main>
        <p class="notFoundCode">404</p>
        <h1>Page not found</h1>
        <p>The page may have moved, or the address may be incorrect.</p>
        <div class="notFoundActions">
            <button type="button" id="notFoundBack" disabled>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7M5 12h14"/></svg>
                Go back
            </button>
            <a class="primary" href="/">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 10 9-7 9 7v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M9 21v-7h6v7"/></svg>
                Home
            </a>
        </div>
    </main>
</body>
</html>
<?php exit; ?>
