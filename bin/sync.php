<?php
declare(strict_types=1);
/**
 * Scheduled synchronisation of all active devices (cron / Windows Task Scheduler).
 *   php bin/sync.php            # every active device
 *   php bin/sync.php 2          # only device id 2
 * Exit code 0 = every device synced, 1 = at least one failed.
 * Example cron (every 30 minutes):   *\/30 * * * * php /var/www/dtr/bin/sync.php >> /var/log/dtr-sync.log 2>&1
 */
require __DIR__ . '/../src/bootstrap.php';

use App\Core\Config;
use App\Services\SyncService;

if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line.\n");
}
Config::load();
$results = isset($argv[1]) ? ['device ' . (int) $argv[1] => SyncService::syncDevice((int) $argv[1], 'cron')] : SyncService::syncAll('cron');
$bad = 0;
foreach ($results as $name => $r) {
    printf("[%s] %s: %s %s\n", date('Y-m-d H:i:s'), $name, $r['ok'] ? 'OK' : 'FAILED', $r['message']);
    $bad += $r['ok'] ? 0 : 1;
}
exit($bad ? 1 : 0);
