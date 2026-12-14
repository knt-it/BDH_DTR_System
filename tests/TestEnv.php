<?php
declare(strict_types=1);
// Test helper: in-memory SQLite database loaded from database/schema.sqlite.sql
require_once __DIR__ . '/../src/bootstrap.php';

use App\Core\Config;
use App\Core\Db;

final class TestEnv
{
    public static function init(): void
    {
        Config::set(['app' => ['timezone' => 'Asia/Manila', 'secret' => 'test-secret-test-secret-test-secret-1234'],
            'db' => ['driver' => 'sqlite', 'path' => ':memory:'],
            'dtr' => ['compute_undertime' => true, 'am_start' => '08:00', 'am_end' => '12:00', 'pm_start' => '13:00', 'pm_end' => '17:00',
                'regular_hours' => '8:00 AM - 5:00 PM', 'agency_name' => 'SAMPLE AGENCY', 'punch_debounce_seconds' => 0]]);
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec(file_get_contents(__DIR__ . '/../database/schema.sqlite.sql'));
        Db::use($pdo);
    }
}
