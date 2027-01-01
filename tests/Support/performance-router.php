<?php
declare(strict_types=1);

// Loopback test router only. Collect metrics outside the response and the release.
if (PHP_SAPI !== 'cli-server' || !isset($_SERVER['HTTP_X_BENCHMARK'])) return false;
$start = hrtime(true);
register_shutdown_function(static function () use ($start): void {
    $sample = ['ms'=>(hrtime(true)-$start)/1e6, 'peak'=>memory_get_peak_usage(),
        'php'=>PHP_VERSION, 'os'=>PHP_OS_FAMILY, 'opcache'=>ini_get('opcache.enable_cli') && ini_get('opcache.enable')];
    file_put_contents(getenv('FM_STATE') . '/benchmark.json', json_encode($sample, JSON_THROW_ON_ERROR));
});
return false;
