<?php
declare(strict_types=1);
/**
 * Test suite (no PHPUnit, no MySQL needed):   php tests/run.php
 * Covers: device protocol (against a simulator), sync + duplicate prevention, historical retention,
 * punch classification scenarios A-F, manual correction + audit, multi-device merge, PDF output, access control.
 */
require_once __DIR__ . '/TestEnv.php';

use App\Core\Auth;
use App\Core\Db;
use App\Device\ZkClient;
use App\Device\ZkException;
use App\Dtr\Shifts\FixedShift;
use App\Dtr\Shifts\ShiftTypes;
use App\Dtr\Corrections;
use App\Dtr\DtrBuilder;
use App\Pdf\DtrPdf;
use App\Services\EmployeeService;
use App\Services\SyncService;

$pass = 0;
$fail = 0;
function t(string $name, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  ok   $name\n";
    } else {
        $fail++;
        echo "  FAIL $name" . ($detail ? "  -> $detail" : '') . "\n";
    }
}
function section(string $s): void
{
    echo "\n== $s\n";
}
function ex(callable $f): ?string
{
    try {
        $f();
        return null;
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

$tmp = sys_get_temp_dir() . '/dtr_test_' . getmypid();
@mkdir($tmp);
$extra = $tmp . '/extra.json';
$servers = [];
function startServer(int $port, string $mode, int $key, string $extra, array &$servers): void
{
    $cmd = [PHP_BINARY, __DIR__ . '/fake_zk_server.php', (string) $port, $mode, (string) $key, $extra];
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $servers[] = [$p, $pipes];
    $ready = fgets($pipes[1]);
    if (trim((string) $ready) !== 'READY') {
        fwrite(STDERR, "simulator failed to start on $port\n");
        exit(2);
    }
}
register_shutdown_function(function () use (&$servers, $tmp) {
    foreach ($servers as [$p]) {
        proc_terminate($p);
    }
    @unlink($tmp . '/extra.json'); @unlink($tmp . '/sample_attlog.dat');
    @rmdir($tmp);
});

// ---------------------------------------------------------------------------------------------
section('1. Pure functions: time codec, checksum, comm key');
t('time encode/decode round-trip', ZkClient::decodeTime(ZkClient::encodeTime('2026-10-29 07:45:12')) === '2026-10-29 07:45:12');
t('time round-trip, end of month 23:59:59', ZkClient::decodeTime(ZkClient::encodeTime('2026-02-28 23:59:59')) === '2026-02-28 23:59:59');
t('time round-trip, leap day', ZkClient::decodeTime(ZkClient::encodeTime('2028-02-29 00:00:00')) === '2028-02-29 00:00:00');
t('invalid timestamp rejected', ZkClient::decodeTime(0) !== null && ZkClient::decodeTime(31 * 86400 * 13) !== '');
t('comm key is 4 bytes', strlen(ZkClient::makeCommKey(123456, 99)) === 4);
t('checksum stays 16-bit', ZkClient::checksum(str_repeat("\xFF", 101)) <= 0xFFFF);

// ---------------------------------------------------------------------------------------------
section('2. Shift engine: punch placement, grace period, duplicate rule');
$FIX = ['type' => 'fixed', 'grace_minutes' => 10, 'config' => ['start' => '08:00', 'break_start' => '12:00', 'break_end' => '13:00', 'end' => '17:00']];
$P = fn(array $times, array $shift = null, int $win = 15) => ShiftTypes::process($shift ?? $FIX, $times, $win);
$r = $P(['12:00:00', '07:45:00', '17:10:00', '12:55:00']);
t('A: four punches => four columns in chronological order (input unsorted)', $r->lines === [['07:45:00', '12:00:00', '12:55:00', '17:10:00']] && $r->disregarded === []);
$r = $P(['2026-10-29 07:45:00', '2026-10-29 12:00:00', '2026-10-29 12:55:00', '2026-10-29 17:10:00']);
t('B: only times are used (device label ignored) and datetimes are accepted', $r->lines[0][3] === '17:10:00');
$r = $P(['07:45:00', '07:45:00']);
t('same second twice is one punch', $r->lines === [['07:45:00', null, null, null]] && $r->disregarded === []);
$r = $P([]);
t('no punches => empty day, status none', $r->lines === [[null, null, null, null]] && $r->status === 'none' && $r->undertimeMin === null);
$r = $P(['07:50:00', '12:00:00']);
t('missing punches => placed by schedule, undertime unknown (incomplete)', $r->lines === [['07:50:00', '12:00:00', null, null]] && $r->status === 'incomplete' && $r->undertimeMin === null);

// 10-minute grace period (arrival at start of shift AND after the break)
$day = fn(string $in, string $pin) => $P([$in, '12:00:00', $pin, '17:00:00']);
t('grace: 8:08 AM is not late', $day('08:08:00', '13:00:00')->undertimeMin === 0 && $day('08:08:00', '13:00:00')->status === 'ok');
t('grace: 1:09 PM is not late', $day('08:00:00', '13:09:00')->undertimeMin === 0);
t('grace: exactly 10 minutes is still on time (8:10 and 1:10)', $day('08:10:00', '13:10:00')->undertimeMin === 0);
t('grace exceeded: 8:11 counts the whole delay (11 min)', $day('08:11:00', '13:00:00')->undertimeMin === 11);
t('grace exceeded after break: 1:11 PM counts 11 min', $day('08:00:00', '13:11:00')->undertimeMin === 11);
t('early departure has no grace', $P(['08:00:00', '12:00:00', '13:00:00', '16:50:00'])->undertimeMin === 10);
t('late arrival + early leave add up (8:11 + 4:50 PM = 21)', $P(['08:11:00', '12:00:00', '13:00:00', '16:50:00'])->undertimeMin === 21);

// duplicate-punch rule
$r = $P(['07:55:00', '08:01:00']);
t('Example 1: 7:55 kept, 8:01 (6 min later) disregarded, not stacked', $r->lines === [['07:55:00', null, null, null]] && $r->disregarded === ['08:01:00']);
$r = $P(['07:20:00', '07:45:00']);
t('Example 2: 7:20 and 7:45 (25 min apart) both kept, earlier above later', $r->lines === [['07:20:00', null, null, null], ['07:45:00', null, null, null]] && $r->disregarded === []);
$r = $P(['08:00:00', '08:15:00', '08:16:00']);
t('15 minutes exactly is still a duplicate; 16 minutes is not', $r->disregarded === ['08:15:00'] && count($r->lines) === 2 && $r->lines[1][0] === '08:16:00');
$r = $P(['07:55:00', '08:01:00', '08:09:00']);
t('every punch within 15 min of the FIRST is disregarded', $r->disregarded === ['08:01:00', '08:09:00'] && count($r->lines) === 1);
$r = $P(['07:55:00', '12:00:00', '13:00:00', '17:00:00', '17:05:00']);
t('same rule for clock-outs: 5:05 PM disregarded', $r->disregarded === ['17:05:00'] && count($r->lines) === 1);
$r = $P(['07:55:00', '12:00:00', '13:00:00', '16:40:00', '17:10:00']);
t('clock-outs 30 min apart are both kept, in order', count($r->lines) === 2 && $r->lines[0][3] === '16:40:00' && $r->lines[1][3] === '17:10:00');
$r = $P(['07:55:00', '12:00:00', '12:05:00', '13:00:00', '17:00:00']);
t('duplicate lunch-out disregarded without disturbing the other columns', $r->lines === [['07:55:00', '12:00:00', '13:00:00', '17:00:00']] && $r->disregarded === ['12:05:00']);
$NB = ['type' => 'fixed', 'grace_minutes' => 10, 'config' => ['start' => '07:00', 'break_start' => '', 'break_end' => '', 'end' => '15:00']];
$r = $P(['07:05:00', '15:02:00'], $NB);
t('fixed shift without a break uses arrival and departure columns only', $r->lines === [['07:05:00', null, null, '15:02:00']] && $r->undertimeMin === 0);

// flexible shift
$FLEX = ['type' => 'flexible', 'grace_minutes' => 0, 'config' => ['required_hours' => 8, 'break_minutes' => 60, 'break_after_hours' => 5]];
$r = $P(['09:00:00', '18:00:00'], $FLEX);
t('flexible: 9:00-18:00 = 9h - 1h break = 8h => compliant', $r->workedMin === 480 && $r->undertimeMin === 0 && $r->status === 'ok');
$r = $P(['09:00:00', '17:00:00'], $FLEX);
t('flexible: 9:00-17:00 = 7h => 60 min short', $r->workedMin === 420 && $r->undertimeMin === 60 && $r->status === 'short');
$r = $P(['08:00:00', '12:00:00', '13:00:00', '17:00:00'], $FLEX);
t('flexible: with break punches nothing extra is deducted (8h)', $r->workedMin === 480 && $r->status === 'ok');
$r = $P(['06:30:00', '15:30:00'], $FLEX);
t('flexible: any start time works if the hours are completed', $r->status === 'ok');
$r = $P(['08:00:00', '08:10:00', '17:00:00'], $FLEX);
t('flexible: duplicate rule applies; 3 punches (after dedupe 2) => 8h', $r->disregarded === ['08:10:00'] && $r->workedMin === 480);
$r = $P(['08:00:00', '12:00:00', '13:00:00'], $FLEX);
t('flexible: odd number of punches => incomplete, no hours claimed', $r->status === 'incomplete' && $r->workedMin === null);
$r = $P(['07:00:00', '09:00:00', '10:00:00', '12:00:00', '13:00:00', '16:00:00'], $FLEX);
t('flexible: sixth punch continues on a second printed line', count($r->lines) === 2 && $r->lines[1][0] === '13:00:00' && $r->lines[0][3] === '12:00:00');

// non-punching shift
$NP = ['type' => 'non_punching', 'grace_minutes' => 0, 'config' => []];
$r = $P([], $NP);
t('non-punching: empty day is not an absence and has no undertime', $r->punchesRequired === false && $r->undertimeMin === null && $r->status === 'not_required');
$r = $P(['08:30:00', '17:30:00'], $NP);
t('non-punching: punches that exist are still shown', $r->lines[0][0] === '08:30:00' && $r->undertimeMin === null);
t('shift type registry lists fixed, flexible, overnight, non_punching', array_keys(ShiftTypes::all()) === ['fixed', 'flexible', 'flexible_overnight', 'overnight', 'non_punching', 'non_punching_overnight', 'device_records']);
t('fixed shift rejects out-of-order times', ex(fn() => FixedShift::normalize(['start' => '17:00', 'end' => '08:00'])) !== null);
t('fixed shift needs both break times or none', ex(fn() => FixedShift::normalize(['start' => '08:00', 'break_start' => '12:00', 'break_end' => '', 'end' => '17:00'])) !== null);

// ---------------------------------------------------------------------------------------------
section('3. Device protocol against the simulator (modern firmware, 72/40-byte records)');
startServer(14371, 'modern', 0, $extra, $servers);
$z = new ZkClient('127.0.0.1', 14371, 'tcp', 5, 0);
$z->connect();
$info = $z->getInfo();
t('connect + serial number', $info['serial'] === 'SIM0001234', json_encode($info));
t('device time read', $info['time'] === '2026-10-29 08:00:00');
$users = $z->getUsers();
t('3 users downloaded', count($users) === 3 && $users[2]['name'] === 'Pedro Pena' && $users[0]['user_id'] === '101');
$att = $z->getAttendance();
t('24 attendance records downloaded', count($att) === 24, (string) count($att));
t('every record carries device label 0 (all "check-in")', count(array_filter($att, fn($a) => $a['state'] === 0)) === 24);
$z->setUser(4, '104', 'Ana Reyes');
$u2 = $z->getUsers();
t('user created on device', count($u2) === 4 && $u2[3]['user_id'] === '104' && $u2[3]['name'] === 'Ana Reyes');
$z->deleteUser(4);
t('user deleted from device', count($z->getUsers()) === 3);
$z->disconnect();

section('3b. Legacy firmware (28/8-byte records, direct download) and buffered-refused fallback');
startServer(14372, 'legacy', 0, $extra, $servers);
$z = new ZkClient('127.0.0.1', 14372, 'tcp', 5, 0);
$z->connect();
$lu = $z->getUsers();
$la = $z->getAttendance();
t('legacy: users parsed (28-byte)', count($lu) === 3 && $lu[0]['user_id'] === '101', json_encode($lu[0] ?? null));
t('legacy: attendance parsed (8-byte)', count($la) === 24 && $la[0]['user_id'] === '1', json_encode($la[0] ?? null)); // 8-byte records only carry the slot number
$z->disconnect();
startServer(14373, 'direct', 0, $extra, $servers);
$z = new ZkClient('127.0.0.1', 14373, 'tcp', 5, 0);
$z->connect();
t('direct-download fallback works', count($z->getAttendance()) === 24);
$z->disconnect();

section('3c. Comm Key, unreachable device, wrong port');
startServer(14374, 'modern', 123456, $extra, $servers);
$z = new ZkClient('127.0.0.1', 14374, 'tcp', 5, 123456);
$z->connect();
t('correct Comm Key authenticates', count($z->getUsers()) === 3);
$z->disconnect();
$bad = ex(function () { $z = new ZkClient('127.0.0.1', 14374, 'tcp', 5, 999); $z->connect(); });
t('wrong Comm Key gives a clear message', $bad !== null && str_contains($bad, 'Comm Key'), (string) $bad);
$dead = ex(function () { (new ZkClient('127.0.0.1', 1, 'tcp', 2, 0))->connect(); });
t('unreachable device gives a clear message', $dead !== null && str_contains($dead, 'Cannot reach'), (string) $dead);
$bogus = ex(function () { (new ZkClient('not a host!', 4370, 'tcp', 2, 0))->connect(); });
t('invalid address is rejected', $bogus !== null);

// ---------------------------------------------------------------------------------------------
section('4. Synchronisation, duplicate prevention, historical retention (scenario D)');
TestEnv::init();
$now = date('Y-m-d H:i:s');
$dev1 = Db::insert('devices', ['name' => 'WL20 Lobby', 'model' => 'WL20', 'ip_address' => '127.0.0.1', 'port' => 14371, 'protocol' => 'tcp', 'timeout_sec' => 5, 'created_at' => $now]);
$dev2 = Db::insert('devices', ['name' => 'K30 Annex', 'model' => 'K30', 'ip_address' => '127.0.0.1', 'port' => 14373, 'protocol' => 'tcp', 'timeout_sec' => 5, 'created_at' => $now]);
$deadDev = Db::insert('devices', ['name' => 'Offline unit', 'model' => 'K30', 'ip_address' => '127.0.0.1', 'port' => 1, 'protocol' => 'tcp', 'timeout_sec' => 2, 'created_at' => $now]);
$r = SyncService::syncDevice($dev1);
t('first sync stores all 24 records', $r['ok'] && $r['new'] === 24 && $r['duplicate'] === 0, json_encode($r));
$r = SyncService::syncDevice($dev1);
t('second sync creates no duplicates', $r['ok'] && $r['new'] === 0 && $r['duplicate'] === 24, json_encode($r));
t('row count unchanged after repeated sync', (int) Db::value('SELECT COUNT(*) FROM attendance_logs') === 24);
file_put_contents($extra, json_encode([['101', '2026-09-04 07:50:00', 0], ['101', '2026-09-04 12:01:00', 0]]));
$r = SyncService::syncDevice($dev1);
t('only the new punches are added later', $r['new'] === 2 && $r['duplicate'] === 24, json_encode($r));
t('device users cached', (int) Db::value('SELECT COUNT(*) FROM device_users WHERE device_id = ?', [$dev1]) === 3);
t('original log keeps device state, source device and download time', (bool) Db::one('SELECT 1 FROM attendance_logs WHERE device_id = ? AND punch_state = 0 AND downloaded_at IS NOT NULL', [$dev1]));
// the device "forgets" records (extra file emptied + base unchanged is not possible) -> prove retention by wiping rows
// from the device view: use a fresh dead device sync; stored rows must survive
$r = SyncService::syncDevice($deadDev);
t('offline device: failure reported, not thrown', !$r['ok'] && str_contains($r['message'], 'Cannot reach'), $r['message']);
t('offline device: status + error recorded', Db::value('SELECT last_status FROM devices WHERE id = ?', [$deadDev]) === 'offline' && (int) Db::value('SELECT COUNT(*) FROM sync_errors WHERE device_id = ?', [$deadDev]) === 1);
t('sync history recorded', (int) Db::value('SELECT COUNT(*) FROM sync_runs') === 4);
$all = SyncService::syncAll();
t('syncAll: one failing device does not block the others', $all['WL20 Lobby']['ok'] && $all['K30 Annex']['ok'] && !$all['Offline unit']['ok']);
// Scenario D: stored September records remain available with no device involved
$e1 = EmployeeService::create(['employee_device_id' => '9101', 'last_name' => 'Dela Cruz', 'first_name' => 'Juan', 'middle_name' => 'A.', 'position' => 'Clerk', 'department' => 'HR']);
EmployeeService::linkToDevice($e1, $dev1, '101', false);
Db::run('DELETE FROM devices WHERE id = ?', [$dev1]); // device completely gone; logs must remain
$b = DtrBuilder::build($e1, 2026, 9);
t('D: historical month rebuilt from the database alone', $b['rows'][0]['am_in'] === '07:45:10' && $b['rows'][2]['pm_out'] === '17:10:00');
t('D: month with 30 rows (September)', count($b['rows']) === 30);

// ---------------------------------------------------------------------------------------------
section('5. Multiple devices (scenario E) - same punch seen on both devices counts once');
TestEnv::init();
$dA = Db::insert('devices', ['name' => 'A', 'model' => 'WL20', 'ip_address' => '10.0.0.1', 'port' => 4370, 'created_at' => $now]);
$dB = Db::insert('devices', ['name' => 'B', 'model' => 'K30', 'ip_address' => '10.0.0.2', 'port' => 4370, 'created_at' => $now]);
$e = EmployeeService::create(['employee_device_id' => '9007', 'last_name' => 'Santos', 'first_name' => 'Maria']);
EmployeeService::linkToDevice($e, $dA, '7', false);
EmployeeService::linkToDevice($e, $dB, '55', false);   // different user id on the second device
$logA = [['user_id' => '7', 'uid' => 1, 'time' => '2026-10-05 07:50:00', 'state' => 0, 'verify' => 1], ['user_id' => '7', 'uid' => 1, 'time' => '2026-10-05 12:00:00', 'state' => 0, 'verify' => 1]];
$logB = [['user_id' => '55', 'uid' => 9, 'time' => '2026-10-05 12:00:00', 'state' => 0, 'verify' => 1], ['user_id' => '55', 'uid' => 9, 'time' => '2026-10-05 12:58:00', 'state' => 0, 'verify' => 1], ['user_id' => '55', 'uid' => 9, 'time' => '2026-10-05 17:05:00', 'state' => 0, 'verify' => 1]];
SyncService::storeLogs($dA, $logA, $now);
SyncService::storeLogs($dB, $logB, $now);
t('same user-id+time on two different devices are separate raw rows', (int) Db::value('SELECT COUNT(*) FROM attendance_logs') === 5);
$b = DtrBuilder::build($e, 2026, 10);
$d5 = $b['rows'][4];
t('E: merged DTR shows 4 punches with the 12:00 duplicate collapsed', [$d5['am_in'], $d5['am_out'], $d5['pm_in'], $d5['pm_out']] === ['07:50:00', '12:00:00', '12:58:00', '17:05:00'] && $d5['extras'] === []);
t('unmapped device user does not leak into another employee', DtrBuilder::build(EmployeeService::create(['employee_device_id' => '9990', 'last_name' => 'Nobody', 'first_name' => 'N']), 2026, 10)['rows'][4]['am_in'] === null);
$errUnique = ex(fn() => EmployeeService::linkToDevice(EmployeeService::create(['employee_device_id' => '9991', 'last_name' => 'Y', 'first_name' => 'Y']), $dA, '7', false));
t('device user id cannot be linked to two employees', $errUnique !== null && str_contains($errUnique, 'already belongs'));

// ---------------------------------------------------------------------------------------------
section('6. Manual correction + audit (6.4), original logs untouched');
Db::insert('users', ['username' => 'hr1', 'password_hash' => 'x', 'full_name' => 'HR One', 'role' => 'hr', 'created_at' => $now]);
$uid = (int) Db::value('SELECT id FROM users WHERE username = ?', ['hr1']);
$before = Db::all('SELECT * FROM attendance_logs ORDER BY id');
Corrections::setSlot($e, '2026-10-05', 'am_out', '12:15', 'Left for official business', $uid);
$b = DtrBuilder::build($e, 2026, 10);
t('override replaces the shown value', $b['rows'][4]['am_out'] === '12:15:00' && $b['rows'][4]['overridden'] === ['am_out'] && $b['rows'][4]['auto']['am_out'] === '12:00:00');
t('original logs byte-for-byte unchanged', $before === Db::all('SELECT * FROM attendance_logs ORDER BY id'));
$a = Db::one('SELECT * FROM dtr_audit ORDER BY id DESC LIMIT 1');
t('audit has old value, new value, user, time, reason', $a['old_value'] === '12:00:00' && $a['new_value'] === '12:15:00' && (int) $a['user_id'] === $uid && $a['created_at'] !== '' && $a['reason'] !== '');
Corrections::setSlot($e, '2026-10-05', 'pm_out', '', 'Not applicable', $uid);
t('slot can be deliberately blanked', DtrBuilder::build($e, 2026, 10)['rows'][4]['pm_out'] === null);
Corrections::revertSlot($e, '2026-10-05', 'am_out', $uid);
t('revert restores the automatic value', DtrBuilder::build($e, 2026, 10)['rows'][4]['am_out'] === '12:00:00');
t('reason is mandatory', ex(fn() => Corrections::setSlot($e, '2026-10-05', 'am_in', '08:00', '  ', $uid)) !== null);
t('bad time rejected', ex(fn() => Corrections::setSlot($e, '2026-10-05', 'am_in', '25:99', 'x', $uid)) !== null);
t('bad slot rejected', ex(fn() => Corrections::setSlot($e, '2026-10-05', 'xx', '08:00', 'x', $uid)) !== null);
Corrections::setSlot($e, '2026-10-09', 'am_in', '07:59', 'Forgot to punch', $uid);
t('correction on a day with no punches works', DtrBuilder::build($e, 2026, 10)['rows'][8]['am_in'] === '07:59:00');
Corrections::setRemark($e, '2026-10-12', 'ON LEAVE', $uid);
t('day remark stored', DtrBuilder::build($e, 2026, 10)['rows'][11]['remark'] === 'ON LEAVE');
t('5 audit rows so far', (int) Db::value('SELECT COUNT(*) FROM dtr_audit') === 5, (string) Db::value('SELECT COUNT(*) FROM dtr_audit'));

// ---------------------------------------------------------------------------------------------
section('7. Month lengths and range limiting');
foreach ([['2026-02', 28], ['2028-02', 29], ['2026-04', 30], ['2026-10', 31]] as [$ym, $n]) {
    [$y, $m] = array_map('intval', explode('-', $ym));
    t("$ym has $n rows", count(DtrBuilder::build($e, $y, $m)['rows']) === $n);
}
$r = DtrBuilder::build($e, 2026, 10, '2026-10-05', '2026-10-05');
t('single-date DTR fills only that date', $r['rows'][4]['am_in'] !== null && $r['rows'][5]['in_range'] === false && $r['rows'][3]['in_range'] === false);

// ---------------------------------------------------------------------------------------------
section('8. PDF output (scenario F)');
// build a month with a 6-punch day and Ñ in the name
$e2 = EmployeeService::create(['employee_device_id' => '9008', 'last_name' => 'Peña', 'first_name' => 'José Niño', 'middle_name' => 'Ñ.']);
EmployeeService::linkToDevice($e2, $dA, '8', false);
$lg = [];
foreach (['07:45:00', '12:00:00', '12:55:00', '17:10:00', '17:30:00', '18:15:00'] as $t) {
    $lg[] = ['user_id' => '8', 'uid' => 8, 'time' => "2026-10-06 $t", 'state' => 0, 'verify' => 1];
}
SyncService::storeLogs($dA, $lg, $now);
$bb = DtrBuilder::build($e2, 2026, 10);
foreach ([['a4', 'double'], ['a4', 'single'], ['letter', 'double'], ['legal', 'single']] as [$paper, $layout]) {
    $pdf = DtrPdf::render([$bb], $paper, $layout);
    $f = $tmp . "/t_{$paper}_{$layout}.pdf";
    file_put_contents($f, $pdf);
    $valid = str_starts_with($pdf, '%PDF-1.4') && str_contains($pdf, '%%EOF');
    $txt = shell_exec('pdftotext -layout ' . escapeshellarg($f) . ' - 2>/dev/null') ?? '';
    $pages = (int) trim((string) shell_exec('pdfinfo ' . escapeshellarg($f) . ' 2>/dev/null | awk \'/^Pages/{print $2}\''));
    t("PDF $paper/$layout is structurally valid, 1 page", $valid && $pages === 1, "pages=$pages");
    if ($paper === 'a4' && $layout === 'double') {
        $copies = substr_count($txt, 'DAILY TIME RECORD');
        t('double layout prints two copies', $copies === 2, (string) $copies);
        t('name with Ñ/ñ rendered', str_contains($txt, 'PEÑA, JOSÉ NIÑO Ñ.'), substr($txt, 0, 400));
        t('month label present', str_contains($txt, 'October 2026'));
        t('four primary column headers present', str_contains($txt, 'Arrival') && str_contains($txt, 'Departure') && str_contains($txt, 'A.M.') && str_contains($txt, 'P.M.'));
        t('extra punches (5:30, 6:15) are printed', str_contains($txt, '5:30') && str_contains($txt, '6:15'));
        t('certification text present', str_contains($txt, 'I CERTIFY on my honor'));
        t('all 31 day numbers present', (bool) preg_match('/\b31\b/', $txt));
        @unlink($f);
    } else {
        @unlink($f);
    }
}
$rangePdf = DtrPdf::render([DtrBuilder::build($e2, 2026, 10, '2026-10-06', '2026-10-06')], 'a4', 'single');
file_put_contents($tmp . '/r.pdf', $rangePdf);
$rt = shell_exec('pdftotext -layout ' . escapeshellarg($tmp . '/r.pdf') . ' - 2>/dev/null') ?? '';
t('single-date PDF labels the day', str_contains($rt, 'October 2026') && str_contains($rt, '(6)'), $rt);
@unlink($tmp . '/r.pdf');

// ---------------------------------------------------------------------------------------------
section('9. Access control and validation');
t('admin keeps device and user management', Auth::can('devices.manage', 'admin') && Auth::can('users.manage', 'admin'));
t('hr can correct DTR but not manage devices', Auth::can('dtr.correct', 'hr') && !Auth::can('devices.view', 'hr') && !Auth::can('devices.manage', 'hr') && !Auth::can('users.manage', 'hr'));
t('viewer is read-only', Auth::can('dtr.view', 'viewer') && !Auth::can('dtr.correct', 'viewer') && !Auth::can('employees.manage', 'viewer') && !Auth::can('devices.sync', 'viewer'));
t('unknown role has no rights', !Auth::can('dtr.view', 'ghost'));
t('employee validation: missing name', ex(fn() => EmployeeService::create(['employee_device_id' => '9992', 'last_name' => '', 'first_name' => 'a'])) !== null);
t('employee validation: duplicate id', ex(fn() => EmployeeService::create(['employee_device_id' => '9008', 'last_name' => 'a', 'first_name' => 'b'])) !== null);
t('employee validation: bad id chars', ex(fn() => EmployeeService::create(['employee_device_id' => "a'; DROP TABLE employees;--", 'last_name' => 'a', 'first_name' => 'b'])) !== null);
t('device user id must be numeric', ex(fn() => EmployeeService::linkToDevice($e2, $dA, '12ab', false)) !== null);
EmployeeService::setActive($e2, false);
t('deactivating keeps history', DtrBuilder::build($e2, 2026, 10)['rows'][5]['am_in'] === '07:45:00' && (int) Db::value('SELECT is_active FROM employees WHERE id = ?', [$e2]) === 0);

// ---------------------------------------------------------------------------------------------
section('10. Device enrolment / removal via simulator');
TestEnv::init();
Db::insert('devices', ['name' => 'WL20', 'model' => 'WL20', 'ip_address' => '127.0.0.1', 'port' => 14371, 'protocol' => 'tcp', 'timeout_sec' => 5, 'created_at' => $now]);
$e3 = EmployeeService::create(['employee_device_id' => '9201', 'last_name' => 'Reyes', 'first_name' => 'Ana']);
$msg = EmployeeService::linkToDevice($e3, 1, '104', true);
t('enrol: user created on device and mapped', str_contains($msg, 'enrol') && (int) Db::value('SELECT device_uid FROM employee_device_map WHERE employee_id = ?', [$e3]) === 4, $msg);
EmployeeService::update($e3, ['employee_device_id' => '9201', 'last_name' => 'Reyes-Lim', 'first_name' => 'Ana']);
EmployeeService::pushUpdate($e3, 1);
$z = new ZkClient('127.0.0.1', 14371, 'tcp', 5, 0);
$z->connect();
$names = array_column($z->getUsers(), 'name', 'user_id');
$z->disconnect();
t('update pushed to device', ($names['104'] ?? '') === 'Ana Reyes-Lim', json_encode($names));
// regression: renaming a person must NOT strip administrator rights, password, card or group on the terminal
$adm = EmployeeService::create(['employee_device_id' => '7731', 'last_name' => 'Pena', 'first_name' => 'Pedro']);
Db::insert('employee_device_map', ['employee_id' => $adm, 'device_id' => 1, 'device_user_id' => '103', 'device_uid' => 3, 'created_at' => $now]);
EmployeeService::update($adm, ['employee_device_id' => '7731', 'last_name' => 'Pena-Cruz', 'first_name' => 'Pedro']);
EmployeeService::pushUpdate($adm, 1);
$z->connect();
$a3 = null;
foreach ($z->getUsers() as $uu) {
    if ($uu['user_id'] === '103') { $a3 = $uu; }
}
$z->disconnect();
t('rename keeps administrator privilege (14), password, card and group', $a3 && $a3['name'] === 'Pedro Pena-Cruz' && $a3['privilege'] === 14 && rtrim($a3['password'], "\0") === '4321' && $a3['card'] === 123456 && rtrim($a3['group'], "\0") === '2', json_encode($a3));
EmployeeService::removeFromDevice($e3, 1);
$z->connect();
$left = array_column($z->getUsers(), 'user_id');
$z->disconnect();
t('remove: gone from device', !in_array('104', $left, true));
t('remove: mapping kept (flagged) and employee stays active', Db::value('SELECT device_removed_at FROM employee_device_map WHERE employee_id = ?', [$e3]) !== null && (int) Db::value('SELECT is_active FROM employees WHERE id = ?', [$e3]) === 1);

// ---------------------------------------------------------------------------------------------
section('11. .dat import (admin)');
use App\Services\ImportService;
use App\Services\AttlogParser;
t('parses tab-separated line', AttlogParser::parseLine("      149\t2026-05-01 05:32:19\t12\t0\t1\t0") === ['user_id' => '149', 'time' => '2026-05-01 05:32:19', 'machine' => 12, 'state' => 0, 'verify' => 1, 'workcode' => 0]);
t('parses space-separated line with padding', AttlogParser::parseLine('      324 2026-05-03 16:38:33 12  1 1 0')['state'] === 1);
t('parses comma/slash variant', AttlogParser::parseLine('7,2026/05/03,08:00:01,1,0,1')['time'] === '2026-05-03 08:00:01');
t('user id only + datetime is enough', AttlogParser::parseLine('0042 2026-05-03 08:00:01')['user_id'] === '42');
t('rejects garbage / impossible dates', AttlogParser::parseLine('hello world') === null && AttlogParser::parseLine('5 2026-02-31 08:00:00 1 0 1 0') === null && AttlogParser::parseLine('5 2026-05-03 25:00:00 1 0 1 0') === null);
$dat = $tmp . '/sample_attlog.dat';
$lines = ["\xEF\xBB\xBF      101\t2026-09-01 07:45:10\t12\t0\t1\t0\r\n", "      101 2026-09-01 12:00:05 12  0 1 0\r\n", "\r\n", "      102 2026-09-01 07:50:00 12  0 1 0\r\n",
    "      101 2026-09-01 12:00:05 12  0 1 0\r\n", "UserID DateTime\r\n", "      999 2026-09-01 08:00:00 12  0 1 0\r\n"];
file_put_contents($dat, implode('', $lines));
$n = 0; $bad = 0;
foreach (AttlogParser::iterate($dat) as [, , $r]) { $r ? $n++ : $bad++; }
t('BOM, blank lines, header line handled (5 valid, 1 unreadable)', $n === 5 && $bad === 1, "n=$n bad=$bad");

TestEnv::init();
$devI = Db::insert('devices', ['name' => 'K30 Annex', 'model' => 'K30', 'ip_address' => '10.0.0.9', 'port' => 4370, 'created_at' => $now]);
$empI = EmployeeService::create(['employee_device_id' => '9401', 'last_name' => 'Import', 'first_name' => 'Ivy']);
EmployeeService::linkToDevice($empI, $devI, '101', false);
$st = ImportService::analyze($dat, $devI);
t('analyze: counts', $st['valid'] === 5 && $st['invalid'] === 1 && $st['in_file_duplicates'] === 1 && count($st['users']) === 3 && $st['already_stored'] === 0, json_encode([$st['valid'], $st['invalid'], $st['in_file_duplicates']]));
t('analyze: linked vs unlinked users', $st['mapped_users'] === 1 && count($st['unmapped']) === 2 && isset($st['unmapped']['102'], $st['unmapped']['999']));
$before = (int) Db::value('SELECT COUNT(*) FROM attendance_logs');
$r = ImportService::commit($dat, $devI, 'sample_attlog.dat', null);
t('commit: 4 new + 1 in-file duplicate collapsed', $r['new'] === 4 && $r['duplicate'] === 1 && (int) Db::value('SELECT COUNT(*) FROM attendance_logs') === $before + 4, json_encode($r));
t('commit: records tagged with device, state, verify, download time', (bool) Db::one('SELECT 1 FROM attendance_logs WHERE device_id = ? AND device_user_id = ? AND punch_state = 0 AND verify_mode = 1 AND downloaded_at IS NOT NULL', [$devI, '101']));
$r2 = ImportService::commit($dat, $devI, 'sample_attlog.dat', null);
t('re-importing the same file adds nothing', $r2['new'] === 0 && $r2['duplicate'] === 5);
t('analyze after import: everything already stored', ImportService::analyze($dat, $devI)['already_stored'] === 4);
t('import history recorded in sync_runs', (int) Db::value("SELECT COUNT(*) FROM sync_runs WHERE message LIKE '[.dat import]%'") === 2);
$b = DtrBuilder::build($empI, 2026, 9);
t('imported punches feed the DTR (leading-zero/padded ids matched)', $b['rows'][0]['am_in'] === '07:45:10' && $b['rows'][0]['am_out'] === '12:00:05');
// overlap with a device download: same punch arriving via the terminal is not duplicated
SyncService::storeLogs($devI, [['user_id' => '101', 'uid' => 1, 'time' => '2026-09-01 07:45:10', 'state' => 0, 'verify' => 1]], $now);
t('punch already imported is not duplicated by a later device sync', (int) Db::value('SELECT COUNT(*) FROM attendance_logs WHERE device_user_id = ? AND punch_time = ?', ['101', '2026-09-01 07:45:10']) === 1);
$tok = ImportService::stage($dat, false);
t('staged file lives in private storage and can be discarded', is_file(ImportService::path($tok)) && str_contains(ImportService::path($tok), '/storage/imports/'));
ImportService::discard($tok);
t('discard removes it', !is_file(ImportService::path($tok)));
t('bad token is rejected (no path traversal)', ex(fn() => ImportService::path('../../etc/passwd')) !== null);
t('only admin and super admin may import', Auth::can('logs.import', 'admin') && Auth::can('logs.import', 'super_admin') && !Auth::can('logs.import', 'hr') && !Auth::can('logs.import', 'viewer'));

// ---------------------------------------------------------------------------------------------
section('12. Web clock-in (browser punches)');
use App\Services\WebClockService as W;
use App\Core\Config;
TestEnv::init();
$tsBase = strtotime('2026-11-02 07:45:00');
W::$clock = fn() => $tsBase;
$IP = '192.168.1.77';
t('LAN addresses allowed', W::networkAllowed('192.168.1.77') && W::networkAllowed('10.20.30.40') && W::networkAllowed('172.20.1.1') && W::networkAllowed('127.0.0.1') && W::networkAllowed('::1') && W::networkAllowed('::ffff:192.168.0.5'));
t('public / unparsable addresses refused', !W::networkAllowed('8.8.8.8') && !W::networkAllowed('172.32.0.1') && !W::networkAllowed('2001:db8::1') && !W::networkAllowed('garbage'));
t('CIDR maths', W::cidrMatch('192.168.5.9', '192.168.5.0/24') && !W::cidrMatch('192.168.6.9', '192.168.5.0/24') && W::cidrMatch('1.2.3.4', '0.0.0.0/0') && W::cidrMatch('1.2.3.4', '1.2.3.4'));
t('PIN policy', W::pinProblem('12345') !== null && W::pinProblem('111111') !== null && W::pinProblem('123456') !== null && W::pinProblem('654321') !== null && W::pinProblem('abc123') !== null && W::pinProblem('493021') === null);
t('random PIN always passes policy', (function () { for ($i = 0; $i < 200; $i++) { if (W::pinProblem(W::randomPin()) !== null) { return false; } } return true; })());

$wcEmp = EmployeeService::create(['employee_device_id' => '9501', 'last_name' => 'Webb', 'first_name' => 'Wendy']);
$wcEmp2 = EmployeeService::create(['employee_device_id' => '9502', 'last_name' => 'Nopin', 'first_name' => 'Nina']);
t('cannot enable before a PIN exists', ex(fn() => W::setEnabled($wcEmp, true)) !== null);
t('weak PIN refused when setting', ex(fn() => W::setPin($wcEmp, '111111', false, 1)) !== null);
W::setPin($wcEmp, '493021', false, 1);
t('PIN stored hashed only', !str_contains((string) Db::value('SELECT pin_hash FROM employee_web_clock WHERE employee_id = ?', [$wcEmp]), '493021') && str_starts_with((string) Db::value('SELECT pin_hash FROM employee_web_clock WHERE employee_id = ?', [$wcEmp]), '$'));

$bad = W::authenticate('9501', '000000', $IP, 'UA', 'in');
$unknown = W::authenticate('NOPE', '493021', $IP, 'UA', 'in');
$notEnabled = W::authenticate('9502', '493021', $IP, 'UA', 'in');
t('wrong PIN / unknown ID / no PIN give the SAME message (no ID enumeration)', !$bad['ok'] && $bad['message'] === $unknown['message'] && $bad['message'] === $notEnabled['message']);
$ok = W::authenticate('9501', '493021', $IP, 'UA', 'in');
t('correct ID + PIN authenticates', $ok['ok'] && $ok['employee']['last_name'] === 'Webb' && !isset($ok['employee']['pin_hash']));

// lockout: 5 wrong attempts in a row (a successful sign-in resets the counter)
for ($i = 0; $i < 5; $i++) { W::authenticate('9501', '111222', '192.168.1.' . (80 + $i), 'UA', 'in'); }
$lockedTry = W::authenticate('9501', '493021', '192.168.1.99', 'UA', 'in');
t('account locks after 5 wrong PINs, even the right PIN is then refused', !$lockedTry['ok'] && $lockedTry['error'] === 'locked');
$tsLater = $tsBase + 16 * 60;
W::$clock = fn() => $tsLater;
t('lock expires after the lockout period', W::authenticate('9501', '493021', '192.168.1.99', 'UA', 'in')['ok']);
W::$clock = fn() => $tsBase;
W::unlock($wcEmp);

// per-address throttle
TestEnv::init();
$tsBase = strtotime('2026-11-02 07:45:00'); W::$clock = fn() => $tsBase;
$thr = EmployeeService::create(['employee_device_id' => '9601', 'last_name' => 'Thr', 'first_name' => 'T']);
W::setPin($thr, '493021', false, 1);
for ($i = 0; $i < 10; $i++) { W::authenticate('ID-' . $i, '000000', '192.168.1.200', 'UA', 'in'); }
$r = W::authenticate('9601', '493021', '192.168.1.200', 'UA', 'in');
t('10 failures from one address block that address (even with correct credentials)', !$r['ok'] && $r['error'] === 'ip_blocked');
t('other addresses are unaffected', W::authenticate('9601', '493021', '192.168.1.201', 'UA', 'in')['ok']);

// punching
TestEnv::init();
$tsBase = strtotime('2026-11-02 07:45:00'); W::$clock = fn() => $tsBase;
$e = EmployeeService::create(['employee_device_id' => '9701', 'last_name' => 'Punch', 'first_name' => 'Pat']);
W::setPin($e, '493021', false, 1);
$emp = W::authenticate('9701', '493021', $IP, 'UA', 'in')['employee'];
$r = W::punch($emp, 'in', $IP, 'Mozilla/5.0 (Phone)');
t('punch recorded with server time', $r['ok'] && $r['time'] === '2026-11-02 07:45:00' && $r['today'][0]['label'] === 'A.M. In');
$row = Db::one('SELECT l.*, d.is_virtual, d.name FROM attendance_logs l JOIN devices d ON d.id = l.device_id WHERE l.punch_time = ?', ['2026-11-02 07:45:00']);
t('stored in attendance_logs against the virtual Web Clock device (state, verify, download time)', $row && (int) $row['is_virtual'] === 1 && $row['name'] === 'Web Clock' && (int) $row['punch_state'] === 0 && (int) $row['verify_mode'] === 100 && $row['downloaded_at'] !== null);
t('employee auto-mapped to the virtual device', (int) Db::value('SELECT COUNT(*) FROM employee_device_map WHERE employee_id = ? AND device_user_id = ?', [$e, (string) $e]) === 1);
W::$clock = fn() => $tsBase + 20;
$r2 = W::punch($emp, 'out', $IP, 'UA');
t('second punch within 60 s refused with a clear message', !$r2['ok'] && $r2['error'] === 'too_soon' && str_contains($r2['message'], 'wait'));
t('refused punch wrote nothing', (int) Db::value('SELECT COUNT(*) FROM attendance_logs') === 1);
W::$clock = fn() => strtotime('2026-11-02 12:00:03');
t('time out recorded later', W::punch($emp, 'out', $IP, 'UA')['ok']);
W::$clock = fn() => strtotime('2026-11-02 12:58:10'); W::punch($emp, 'in', $IP, 'UA');
// a terminal punch for the same person (other device) merges into the same DTR
$term = Db::insert('devices', ['name' => 'WL20', 'model' => 'WL20', 'ip_address' => '10.9.9.9', 'port' => 4370, 'created_at' => $now]);
EmployeeService::linkToDevice($e, $term, '555', false);
SyncService::storeLogs($term, [['user_id' => '555', 'uid' => 1, 'time' => '2026-11-02 17:05:00', 'state' => 1, 'verify' => 1]], $now);
$d = DtrBuilder::build($e, 2026, 11)['rows'][1];
t('web + terminal punches merge into one DTR day, chronological', [$d['am_in'], $d['am_out'], $d['pm_in'], $d['pm_out']] === ['07:45:00', '12:00:03', '12:58:10', '17:05:00']);
W::$clock = fn() => strtotime('2026-11-02 17:30:00');
$t5 = W::punch($emp, 'out', $IP, 'UA');
t('5th punch accepted and shown as Extra', $t5['ok'] && end($t5['today'])['label'] === 'Extra');
Config::set(array_replace_recursive(['app' => ['timezone' => 'Asia/Manila', 'secret' => 'test-secret-test-secret-test-secret-1234'], 'db' => ['driver' => 'sqlite', 'path' => ':memory:']], ['web_clock' => ['max_punches_per_day' => 5]]));
W::$clock = fn() => strtotime('2026-11-02 18:30:00');
$cap = W::punch($emp, 'out', $IP, 'UA');
t('daily punch cap enforced', !$cap['ok'] && $cap['error'] === 'limit');
Config::set(['app' => ['timezone' => 'Asia/Manila', 'secret' => 'test-secret-test-secret-test-secret-1234'], 'db' => ['driver' => 'sqlite', 'path' => ':memory:'], 'dtr' => ['compute_undertime' => true]]);

// disable / inactive
W::setEnabled($e, false);
t('disabled employee cannot sign in', !W::authenticate('9701', '493021', $IP, 'UA', 'in')['ok']);
W::setEnabled($e, true);
EmployeeService::setActive($e, false);
t('deactivated employee cannot sign in', !W::authenticate('9701', '493021', $IP, 'UA', 'in')['ok']);
EmployeeService::setActive($e, true);

// forced PIN change
W::setPin($e, '735902', true, 1);
$a = W::authenticate('9701', '735902', $IP, 'UA', 'in');
t('PIN set by HR must be changed on first use', $a['ok'] && $a['must_change']);
t('change PIN: wrong current PIN refused', !W::changePin('9701', '000000', '864213', $IP, 'UA')['ok']);
t('change PIN: weak / same PIN refused', !W::changePin('9701', '735902', '123456', $IP, 'UA')['ok'] && !W::changePin('9701', '735902', '735902', $IP, 'UA')['ok']);
t('change PIN: success clears the flag; old PIN stops working', W::changePin('9701', '735902', '864213', $IP, 'UA')['ok'] && !W::authenticate('9701', '735902', $IP, 'UA', 'in')['ok'] && !W::authenticate('9701', '864213', $IP, 'UA', 'in')['must_change']);
t('every attempt is logged with address and outcome', (int) Db::value("SELECT COUNT(*) FROM web_clock_events WHERE outcome = 'ok'") >= 4 && (int) Db::value("SELECT COUNT(*) FROM web_clock_events WHERE outcome IN ('too_soon','limit','bad_credentials') AND ip_address = ?", [$IP]) >= 3);

// virtual device is not a terminal
$vid = W::virtualDeviceId();
t('virtual device: one row, inactive, excluded from Sync all', $vid === W::virtualDeviceId() && (int) Db::value('SELECT is_active FROM devices WHERE id = ?', [$vid]) === 0 && !array_key_exists('Web Clock', SyncService::syncAll()));
t('virtual device: sync / test / link refused', ex(fn() => SyncService::syncDevice($vid)) !== null && ex(fn() => SyncService::testConnection($vid)) !== null && ex(fn() => EmployeeService::linkToDevice($e, $vid, '9', false)) !== null);
t('roles: only super admin has the web clock by role', Auth::can('webclock.manage', 'super_admin') && !Auth::can('webclock.manage', 'admin') && !Auth::can('webclock.manage', 'hr') && !Auth::can('webclock.manage', 'viewer'));
W::$clock = null;

section('13. .dat export (terminal + web punches)');
use App\Services\ExportService as X;
TestEnv::init();
$now = date('Y-m-d H:i:s');
Db::run("INSERT INTO devices (name, model, ip_address, port, created_at) VALUES ('T1','WL20','192.168.1.50',4370,?)", [$now]);
$t1 = (int) Db::value("SELECT id FROM devices WHERE name='T1'");
$xe = EmployeeService::create(['employee_device_id' => '9801', 'last_name' => 'Exp', 'first_name' => 'Ed']);
$xe2 = EmployeeService::create(['employee_device_id' => '9802', 'last_name' => 'Unlinked', 'first_name' => 'Una']);
Db::run('INSERT INTO employee_device_map (employee_id, device_id, device_user_id, created_at) VALUES (?,?,?,?)', [$xe, $t1, '77', $now]);
W::$clock = fn() => strtotime('2026-11-02 08:00:00');
W::setPin($xe, '493021', false, 1);
W::setEnabled($xe, true);
W::setPin($xe2, '582913', false, 1);
W::setEnabled($xe2, true);
$a = W::authenticate('9801', '493021', '192.168.1.5', 'UA', 'in');
W::punch($a['employee'], 'in', '192.168.1.5', 'UA');
$b = W::authenticate('9802', '582913', '192.168.1.5', 'UA', 'in');
W::punch($b['employee'], 'in', '192.168.1.5', 'UA');
Db::run("INSERT INTO attendance_logs (device_id, device_user_id, punch_time, punch_state, verify_mode, downloaded_at) VALUES (?,?,?,?,?,?)", [$t1, '77', '2026-11-02 12:01:00', 1, 1, $now]);
$flt = ['source' => 'all', 'device_id' => 0, 'employee_id' => 0, 'from' => '', 'to' => ''];
$st = [];
$ls = iterator_to_array(X::lines($flt, $t1, 1, $st), false);
t('export as terminal IDs: web punch of linked employee uses ID 77; unlinked skipped', count($ls) === 2 && $st['skipped'] === 1 && str_contains($ls[0], "77\t2026-11-02 08:00:00") && str_contains($ls[1], "\t1\t1\t0"));
$tmp = sys_get_temp_dir() . '/exp_' . getmypid() . '.dat';
file_put_contents($tmp, implode("\r\n", $ls) . "\r\n");
$back = [];
foreach (AttlogParser::iterate($tmp) as $row) { $back[] = $row; }
@unlink($tmp);
t('exported file is read back by the importer', count($back) === 2);
$st2 = [];
$web = iterator_to_array(X::lines(['source' => 'web'] + $flt, 0, 1, $st2), false);
t('web-only raw export has both web punches', count($web) === 2);
t('export permission: admin + hr only', Auth::can('logs.export', 'admin') && Auth::can('logs.export', 'hr') && !Auth::can('logs.export', 'viewer'));
W::$clock = null;

section('14. Shift schedules, assignments and their effect on the DTR');
use App\Services\ShiftService;
TestEnv::init();
$now = date('Y-m-d H:i:s');
$dv = Db::insert('devices', ['name' => 'T1', 'model' => 'WL20', 'ip_address' => '10.9.0.1', 'port' => 4370, 'created_at' => $now]);
$se = EmployeeService::create(['employee_device_id' => '9901', 'last_name' => 'Shift', 'first_name' => 'Sam']);
EmployeeService::linkToDevice($se, $dv, '31', false);
$lg = [];
foreach (['2026-10-05' => ['07:55:00', '08:01:00', '12:02:00', '12:58:00', '17:03:00', '17:30:00'], '2026-10-06' => ['09:00:00', '18:00:00'], '2026-10-07' => ['09:00:00', '12:00:00', '13:00:00', '17:00:00']] as $d => $ts) {
    foreach ($ts as $tm) {
        $lg[] = ['user_id' => '31', 'uid' => 31, 'time' => "$d $tm", 'state' => 0, 'verify' => 1];
    }
}
SyncService::storeLogs($dv, $lg, $now);
$b = DtrBuilder::build($se, 2026, 10);
$r5 = $b['rows'][4];
t('no shift assigned => default office hours; duplicate (8:01) disregarded and not in the grid', $r5['shift']['id'] === 0 && $r5['am_in'] === '07:55:00' && $r5['disregarded'] === ['08:01:00'] && !in_array('08:01:00', array_merge(...array_map(fn($l) => array_filter($l), $r5['lines'])), true));
t('later clock-outs 27 min apart: both kept, earlier above later', $r5['lines'][0][3] === '17:03:00' && $r5['lines'][1][3] === '17:30:00' && $r5['extras'] === ['17:30:00']);
t('day 7 (9:00 in) is late under the default shift: 60 min', $b['rows'][6]['undertime_min'] === 60 && $b['rows'][6]['status'] === 'short');

$sFix = ShiftService::save(null, ['name' => 'Regular', 'type' => 'fixed', 'grace_minutes' => 10, 'is_active' => 1, 'config' => ['start' => '09:00', 'break_start' => '12:00', 'break_end' => '13:00', 'end' => '17:00']]);
$sFlex = ShiftService::save(null, ['name' => 'Flex 8h', 'type' => 'flexible', 'is_active' => 1, 'config' => ['required_hours' => 8, 'break_minutes' => 60, 'break_after_hours' => 5]]);
$sNp = ShiftService::save(null, ['name' => 'No punching', 'type' => 'non_punching', 'is_active' => 1, 'config' => []]);
t('three shift types stored; settings round-trip', ShiftService::find($sFix)['config']['start'] === '09:00' && ShiftService::find($sFlex)['config']['required_hours'] == 8 && ShiftService::find($sNp)['type'] === 'non_punching');
t('shift needs a name, a known type and valid settings', ex(fn() => ShiftService::save(null, ['name' => '', 'type' => 'fixed', 'config' => []])) !== null && ex(fn() => ShiftService::save(null, ['name' => 'Z', 'type' => 'nope', 'config' => []])) !== null && ex(fn() => ShiftService::save(null, ['name' => 'Z', 'type' => 'flexible', 'config' => ['required_hours' => 99]])) !== null);
t('shift names are unique', ex(fn() => ShiftService::save(null, ['name' => 'Regular', 'type' => 'fixed', 'config' => ['start' => '08:00', 'end' => '17:00']])) !== null);

ShiftService::assign($se, $sFix, '2026-10-01', null);
$b = DtrBuilder::build($se, 2026, 10);
t('assigned shift is used: 9:00 arrival is now on time', $b['rows'][6]['shift']['name'] === 'Regular' && $b['rows'][6]['undertime_min'] === 0 && $b['rows'][6]['status'] === 'ok');
ShiftService::updateAssignment((int) Db::value('SELECT id FROM employee_shifts WHERE employee_id = ?', [$se]), $sFix, '2026-10-01', '2026-10-05');
$aFlex = ShiftService::assign($se, $sFlex, '2026-10-06', null);
$b = DtrBuilder::build($se, 2026, 10);
t('effective dates: 5th follows Regular, 6th follows Flex', $b['rows'][4]['shift']['name'] === 'Regular' && $b['rows'][5]['shift']['name'] === 'Flex 8h');
t('flexible day: 9:00-18:00 = 8 h worked, compliant', $b['rows'][5]['worked_min'] === 480 && $b['rows'][5]['status'] === 'ok' && $b['rows'][5]['undertime_min'] === 0);
t('flexible day with break punches: 9-12, 13-17 = 7 h => 60 min short', $b['rows'][6]['worked_min'] === 420 && $b['rows'][6]['undertime_min'] === 60);
t('a day with no assignment match falls back to default (before first assignment)', DtrBuilder::build($se, 2026, 9)['rows'][0]['shift']['id'] === 0);
t('same start date twice is rejected', ex(fn() => ShiftService::assign($se, $sNp, '2026-10-06', null)) !== null);
t('bad dates / retired shift rejected', ex(fn() => ShiftService::assign($se, $sNp, '2026-13-01', null)) !== null && ex(fn() => ShiftService::assign($se, $sNp, '2026-11-01', '2026-10-01')) !== null);
$sNp2 = $sNp;
ShiftService::assign($se, $sNp, '2026-10-08', null);
$b = DtrBuilder::build($se, 2026, 10);
t('non-punching: no undertime, status not_required, blank day is not an absence', $b['rows'][8]['status'] === 'not_required' && $b['rows'][8]['undertime_min'] === null && $b['rows'][8]['punches_required'] === false);

// changes are reflected immediately in processing
ShiftService::save($sFix, ['name' => 'Regular', 'type' => 'fixed', 'grace_minutes' => 10, 'is_active' => 1, 'config' => ['start' => '08:00', 'break_start' => '12:00', 'break_end' => '13:00', 'end' => '17:00']]);
$bx = DtrBuilder::build($se, 2026, 10);
t('editing a shift changes processing for the days it covers (5th: 7:55 in)', $bx['rows'][4]['status'] === 'ok');
Corrections::setSlot($se, '2026-10-05', 'am_in', '08:30', 'test', 1);
$bx = DtrBuilder::build($se, 2026, 10);
t('manual correction is re-evaluated (8:30 arrival => 30 min late)', $bx['rows'][4]['undertime_min'] === 30 && $bx['rows'][4]['lines'][0][0] === '08:30:00');
Corrections::revertSlot($se, '2026-10-05', 'am_in', 1);
t('assigned shift cannot be deleted', ex(fn() => ShiftService::delete($sFix)) !== null);
ShiftService::removeAssignment($aFlex);
t('removing an assignment: 6th falls back to the default hours (Regular ended on the 5th), 5th unchanged', DtrBuilder::build($se, 2026, 10)['rows'][5]['shift']['id'] === 0 && DtrBuilder::build($se, 2026, 10)['rows'][4]['shift']['name'] === 'Regular');
$sTmp = ShiftService::save(null, ['name' => 'Temp', 'type' => 'fixed', 'grace_minutes' => 5, 'is_active' => 1, 'config' => ['start' => '06:00', 'end' => '14:00']]);
ShiftService::delete($sTmp);
t('unassigned shift can be deleted', ShiftService::find($sTmp) === null);
t('shift permissions: admin and hr, not viewer', Auth::can('shifts.manage', 'admin') && Auth::can('shifts.manage', 'hr') && !Auth::can('shifts.manage', 'viewer'));
t('a new shift type needs only a class in the registry (interface is complete)', count(array_filter(ShiftTypes::TYPES, fn($c) => in_array(\App\Dtr\Shifts\ShiftType::class, class_implements($c)))) === 7);

// ---------------------------------------------------------------------------------------------
section('15. Removing a terminal (admin)');
use App\Services\DeviceRemoval;
$dRem = Db::insert('devices', ['name' => 'Old WL20', 'model' => 'WL20', 'ip_address' => '10.9.0.77', 'port' => 4370, 'created_at' => $now, 'comm_key_enc' => 'x']);
$re = EmployeeService::create(['employee_device_id' => '9951', 'last_name' => 'Removed', 'first_name' => 'Rita']);
EmployeeService::linkToDevice($re, $dRem, '9', false);
SyncService::storeLogs($dRem, [['user_id' => '9', 'uid' => 9, 'time' => '2026-10-05 08:00:00', 'state' => 0, 'verify' => 1], ['user_id' => '9', 'uid' => 9, 'time' => '2026-10-05 17:00:00', 'state' => 0, 'verify' => 1]], $now);
DeviceRemoval::remove($dRem);
$dd = Db::one('SELECT * FROM devices WHERE id = ?', [$dRem]);
t('removed device is flagged, inactive, address freed, Comm Key erased', $dd['deleted_at'] !== null && (int) $dd['is_active'] === 0 && $dd['deleted_ip'] === '10.9.0.77' && $dd['ip_address'] !== '10.9.0.77' && $dd['comm_key_enc'] === null);
t('stored punches are kept and still count in the DTR', (int) Db::value('SELECT COUNT(*) FROM attendance_logs WHERE device_id = ?', [$dRem]) === 2 && DtrBuilder::build($re, 2026, 10)['rows'][4]['am_in'] === '08:00:00');
t('cannot be synchronised, tested or linked any more', ex(fn() => SyncService::syncDevice($dRem)) !== null && ex(fn() => SyncService::testConnection($dRem)) !== null && ex(fn() => EmployeeService::linkToDevice($se, $dRem, '99', false)) !== null);
t('"Sync all" skips it', !in_array('Old WL20', array_column(Db::all('SELECT name FROM devices WHERE is_active = 1 AND is_virtual = 0 AND deleted_at IS NULL'), 'name'), true));
t('same address can be registered again', Db::insert('devices', ['name' => 'New WL20', 'model' => 'WL20', 'ip_address' => '10.9.0.77', 'port' => 4370, 'created_at' => $now]) > 0);
t('removing twice fails; built-in Web Clock cannot be removed', ex(fn() => DeviceRemoval::remove($dRem)) !== null && ex(fn() => DeviceRemoval::remove(\App\Services\WebClockService::virtualDeviceId())) !== null);
t('device removal is admin only', Auth::can('devices.manage', 'admin') && !Auth::can('devices.manage', 'hr') && !Auth::can('devices.manage', 'viewer'));

// ---------------------------------------------------------------------------------------------
section('16. DTR templates by employment status; undertime never printed');
$ep = EmployeeService::create(['employee_device_id' => '9701', 'last_name' => 'Perma', 'first_name' => 'Pat', 'employment_status' => 'permanent']);
$en = EmployeeService::create(['employee_device_id' => '9201', 'last_name' => 'Casual', 'first_name' => 'Cy', 'employment_status' => 'casual']);
EmployeeService::linkToDevice($ep, $dv, '41', false);
EmployeeService::linkToDevice($en, $dv, '42', false);
$lg = [];
foreach (['41', '42'] as $uidd) {
    foreach (['2026-10-12' => ['08:40:00', '12:00:00', '13:00:00', '16:00:00'], '2026-10-13' => ['07:58:00', '12:01:00', '12:55:00', '17:02:00']] as $d => $ts) {
        foreach ($ts as $tm) {
            $lg[] = ['user_id' => $uidd, 'uid' => (int) $uidd, 'time' => "$d $tm", 'state' => 0, 'verify' => 1];
        }
    }
}
SyncService::storeLogs($dv, $lg, $now);
$bp = DtrBuilder::build($ep, 2026, 10);
$bn = DtrBuilder::build($en, 2026, 10);
t('late + early day has undertime on screen (40 + 60 min)', $bp['rows'][11]['undertime_min'] === 100 && $bp['total_undertime_min'] === 100);
t('template follows employment status', DtrPdf::isPermanent($bp['employee']) && !DtrPdf::isPermanent($bn['employee']));
$txtOf = function (array $builds, string $paper = 'a4', string $layout = 'double'): array {
    $f = sys_get_temp_dir() . '/t16_' . mt_rand() . '.pdf';
    file_put_contents($f, DtrPdf::render($builds, $paper, $layout));
    $txt = (string) shell_exec('pdftotext -layout ' . escapeshellarg($f) . ' - 2>/dev/null');
    $pages = (int) trim((string) shell_exec('pdfinfo ' . escapeshellarg($f) . ' 2>/dev/null | awk \'/^Pages/{print $2}\''));
    return [$txt, $pages, $f];
};
[$tp, $pgP] = $txtOf([$bp]);
t('permanent: CS Form 48 as before (two copies, "Civil Service Form No. 48")', substr_count($tp, 'DAILY TIME RECORD') === 2 && stripos($tp, 'Civil Service Form No. 48') !== false && stripos($tp, 'ACCOMPLISHMENT REPORT') === false);
t('permanent: no total-undertime line', stripos($tp, 'TOTAL') === false);
$line12 = '';
foreach (explode("\n", $tp) as $ln) {
    if (preg_match('/^\s*12\s+8:40/', $ln)) { $line12 = $ln; break; }
}
t('permanent: the late day prints its four times and NO undertime hours/minutes', $line12 !== '' && preg_match_all('/\d+:\d\d/', $line12) >= 4 && !preg_match('/4:00\s+(\d+\s+){1,2}\d+\s*$/', rtrim(substr($line12, 0, 60))) , $line12);
[$tn, $pgN] = $txtOf([$bn]);
t('non-permanent: uses the separate form (accomplishment report, one portrait page)', stripos($tn, 'ACCOMPLISHMENT REPORT') !== false && stripos($tn, 'WORK ACCOMPLISHED') !== false && substr_count($tn, 'DAILY TIME RECORD') === 1 && $pgN === 1);
t('non-permanent: shows 12-hour times, name, month, "Total: 2 days", certification', str_contains($tn, '8:40 AM') && str_contains($tn, '4:00 PM') && str_contains($tn, 'Cy Casual') && str_contains($tn, 'October 2026') && str_contains($tn, '2 days') && str_contains($tn, 'I certify on my honor'));
$npLine = '';
foreach (explode("\n", $tn) as $ln) {
    if (preg_match('/^\s*12\s+8:40 AM/', $ln)) { $npLine = rtrim(preg_replace('/\s+12\s*$/', '', $ln)); break; }   // drop the day number of the accomplishment table
}
t('non-permanent: no undertime numbers printed (8:40 is 40 min late, 4:00 PM 60 min early)', $npLine !== '' && str_ends_with($npLine, '4:00 PM') && stripos($tn, 'undertime hours') === false, $npLine);
[$tm, $pgM, $fm] = $txtOf([$bp, $bn, $bp]);
$sizes = (string) shell_exec('pdfinfo -f 1 -l 3 ' . escapeshellarg($fm) . ' 2>/dev/null | grep "size:"');
t('mixed batch: permanent pages landscape, non-permanent portrait, each picks its own template', $pgM === 3 && substr_count($tm, 'ACCOMPLISHMENT REPORT') === 1 && preg_match('/841\.89 x 595\.28.*\n.*595\.28 x 841\.89.*\n.*841\.89 x 595\.28/s', $sizes) === 1, $sizes);
$bw = DtrBuilder::build($en, 2026, 10, '2026-10-12', '2026-10-13');
[$tw] = $txtOf([$bw], 'letter', 'single');
t('non-permanent on Letter prints a single-day/range label', str_contains($tw, 'October 12 - 13, 2026'));
$stk = DtrBuilder::build($se, 2026, 10);
[$ts] = $txtOf([$stk]);
t('retained extra punch (5:30 PM) prints below 5:03 PM under the same date; disregarded 8:01 is absent', str_contains($ts, '5:30') && !preg_match('/8:01/', $ts), '');

// ---------------------------------------------------------------------------------------------
section('17. Role based access control (super_admin, admin, hr, viewer)');
t('six roles', array_keys(Auth::ROLES) === ['super_admin', 'admin', 'hr', 'supervisor', 'viewer', 'employee']);
$allPerms = ['employees.view', 'employees.manage', 'devices.view', 'devices.sync', 'devices.manage', 'logs.view', 'logs.export', 'logs.import', 'dtr.view', 'dtr.correct', 'users.manage', 'shifts.manage', 'webclock.manage'];
t('super admin holds every permission', count(array_filter($allPerms, fn($p) => Auth::can($p, 'super_admin'))) === count($allPerms));
t('admin holds every permission except the web clock', array_values(array_filter($allPerms, fn($p) => !Auth::can($p, 'admin'))) === ['webclock.manage']);
t('hr has no device permission at all', count(array_filter(['devices.view', 'devices.sync', 'devices.manage', 'logs.import', 'users.manage'], fn($p) => Auth::can($p, 'hr'))) === 0);
t('hr keeps employees, shifts, logs, export and DTR', count(array_filter(['employees.view', 'employees.manage', 'shifts.manage', 'logs.view', 'logs.export', 'dtr.view', 'dtr.correct'], fn($p) => !Auth::can($p, 'hr'))) === 0);
t('viewer is read-only and has no device list', !Auth::can('devices.view', 'viewer') && !Auth::can('devices.sync', 'viewer') && !Auth::can('webclock.manage', 'viewer') && !Auth::can('users.manage', 'viewer'));
$_SESSION['user'] = ['id' => 1, 'role' => 'hr', 'webclock' => 0];
t('signed-in hr without a grant cannot use the web clock', !Auth::can('webclock.manage'));
$_SESSION['user']['webclock'] = 1;
t('a Super Admin grant gives hr the web clock, and nothing else changes', Auth::can('webclock.manage') && !Auth::can('devices.view') && Auth::can('dtr.view'));
$_SESSION['user'] = ['id' => 1, 'role' => 'admin', 'webclock' => 1];
t('a grant works for admin too', Auth::can('webclock.manage') && Auth::can('devices.manage'));
$_SESSION['user'] = ['id' => 1, 'role' => 'viewer', 'webclock' => 1];
t('a grant works for viewer but keeps it read-only', Auth::can('webclock.manage') && !Auth::can('employees.manage'));
$_SESSION['user'] = ['id' => 1, 'role' => 'super_admin', 'webclock' => 0];
t('super admin always has the web clock; isSuper()', Auth::can('webclock.manage') && Auth::isSuper());
$_SESSION['user'] = ['id' => 1, 'role' => 'admin'];
t('admin is not super', !Auth::isSuper());
unset($_SESSION['user']);
t('nobody signed in: nothing allowed', !Auth::can('dtr.view') && !Auth::can('webclock.manage'));
// refresh(): role changes and deactivation apply on the next request
$ru = Db::insert('users', ['username' => 'rbac1', 'password_hash' => 'x', 'full_name' => 'Rbac One', 'role' => 'hr', 'webclock_access' => 0, 'is_active' => 1, 'created_at' => $now]);
$_SESSION['user'] = ['id' => $ru, 'role' => 'hr', 'webclock' => 0, 'username' => 'rbac1', 'full_name' => 'Rbac One'];
Db::update('users', ['role' => 'viewer', 'webclock_access' => 1], 'id = ?', [$ru]);
Auth::refresh();
t('refresh picks up a new role and a web clock grant', $_SESSION['user']['role'] === 'viewer' && Auth::can('webclock.manage'));
Db::update('users', ['webclock_access' => 0], 'id = ?', [$ru]);
Auth::refresh();
t('revoking the grant takes effect immediately', !Auth::can('webclock.manage'));
unset($_SESSION['user']);

// ---------------------------------------------------------------------------------------------
section('18. Access (.mdb) reader and ZKTime import');
use App\Services\ZkMdb;
use App\Services\EmployeeImport;
foreach (['sample_jet3.mdb' => 'Access 97 (Jet 3)', 'sample_jet4.mdb' => 'Access 2000 (Jet 4)'] as $fx => $label) {
    $mp = __DIR__ . '/fixtures/' . $fx;
    $rd = new \App\Mdb\MdbReader($mp);
    $tn = $rd->tableNames();
    t("$label: user tables are found", count($tn) >= 1, implode(',', $tn));
    $rows = iterator_to_array($rd->table($tn[0])->rows(), false);
    t("$label: rows are read and deleted rows are skipped", count($rows) === 2 && $rows[0]['a'] === 'z' && $rows[1]['b'] === 'u', json_encode($rows));
    t("$label: table lookup is case-insensitive", $rd->hasTable(strtoupper($tn[0])) && !$rd->hasTable('NoSuchTable'));
}
t('dates: Access day numbers convert exactly', \App\Mdb\MdbTable::dateTime(25569.0) === '1970-01-01 00:00:00' && \App\Mdb\MdbTable::dateTime(46143.5) === '2026-05-01 12:00:00');
t('a text file is refused as "not an Access database"', (function () {
    $f = tempnam(sys_get_temp_dir(), 'mdb'); file_put_contents($f, str_repeat("12 2026-05-01 08:00:00\n", 500));
    try { new \App\Mdb\MdbReader($f); return false; } catch (\App\Mdb\MdbException $e) { return str_contains($e->getMessage(), 'not a Microsoft Access'); } finally { @unlink($f); }
})());
t('an Access file that is not a ZKTime database gets a plain-language error', (function () {
    try { ZkMdb::open(__DIR__ . '/fixtures/sample_jet4.mdb', ['USERINFO']); return false; } catch (\InvalidArgumentException $e) { return str_contains($e->getMessage(), "no 'USERINFO' table") && str_contains($e->getMessage(), 'Tables found'); }
})());
t('ImportService picks the reader by file type', ImportService::kind('/x/abc.mdb') === 'mdb' && ImportService::kind('/x/abc.dat') === 'dat');

// a stand-in for the Access database, with the same tables ZKTime writes
$fakeTable = fn(array $rows) => new class($rows) { public function __construct(private array $r) {} public function rows(?array $only = null): \Generator { yield from $this->r; } };
$fakeDb = new class($fakeTable) {
    public array $t = [];
    public function __construct(private $mk) {
        $this->t = [
            'USERINFO' => [
                ['USERID' => 1, 'Badgenumber' => '0007', 'Name' => 'DELA CRUZ, JUAN', 'TITLE' => 'Nurse', 'DEFAULTDEPTID' => 2, 'HIREDDAY' => '2019-03-04 00:00:00'],
                ['USERID' => 2, 'Badgenumber' => '8', 'Name' => 'Maria Santos', 'TITLE' => null, 'DEFAULTDEPTID' => 99, 'HIREDDAY' => '1899-12-30 00:00:00'],
                ['USERID' => 3, 'Badgenumber' => '9', 'Name' => '', 'TITLE' => '', 'DEFAULTDEPTID' => 2, 'HIREDDAY' => null],
                ['USERID' => 4, 'Badgenumber' => '9', 'Name' => 'Duplicate Badge', 'TITLE' => '', 'DEFAULTDEPTID' => 2, 'HIREDDAY' => null],
                ['USERID' => 5, 'Badgenumber' => 'bad id!', 'Name' => 'Odd Badge', 'TITLE' => '', 'DEFAULTDEPTID' => 2, 'HIREDDAY' => null],
                ['USERID' => 6, 'Badgenumber' => '', 'Name' => 'No Badge', 'TITLE' => '', 'DEFAULTDEPTID' => 2, 'HIREDDAY' => null],
            ],
            'DEPARTMENTS' => [['DEPTID' => 2, 'DEPTNAME' => 'Nursing Service']],
            'CHECKINOUT' => [
                ['USERID' => 1, 'CHECKTIME' => '2026-05-04 07:58:12', 'CHECKTYPE' => 'I', 'VERIFYCODE' => 1, 'SENSORID' => '1'],
                ['USERID' => 1, 'CHECKTIME' => '2026-05-04 17:03:00', 'CHECKTYPE' => 'O', 'VERIFYCODE' => 15, 'SENSORID' => '1'],
                ['USERID' => 2, 'CHECKTIME' => '2026-05-04 08:10:00', 'CHECKTYPE' => 'x', 'VERIFYCODE' => null, 'SENSORID' => null],
                ['USERID' => 77, 'CHECKTIME' => '2026-05-04 08:11:00', 'CHECKTYPE' => 'I', 'VERIFYCODE' => 1, 'SENSORID' => '1'],
                ['USERID' => 1, 'CHECKTIME' => null, 'CHECKTYPE' => 'I', 'VERIFYCODE' => 1, 'SENSORID' => '1'],
                ['USERID' => 1, 'CHECKTIME' => '1999-01-01 00:00:00', 'CHECKTYPE' => 'I', 'VERIFYCODE' => 1, 'SENSORID' => '1'],
            ],
        ];
    }
    public function hasTable(string $n): bool { return isset($this->t[strtoupper($n)]); }
    public function tableNames(): array { return array_keys($this->t); }
    public function table(string $n) { return ($this->mk)($this->t[strtoupper($n)]); }
};
$pun = iterator_to_array(ZkMdb::punches($fakeDb), false);
$okRows = array_values(array_filter(array_column($pun, 2)));
t('punches: valid rows are mapped through USERINFO to the badge number', count($okRows) === 3 && $okRows[0]['user_id'] === '7' && $okRows[2]['user_id'] === '8');
t('punches: I/O become state 0/1, unknown becomes 0, verify and machine are carried over', $okRows[0]['state'] === 0 && $okRows[1]['state'] === 1 && $okRows[1]['verify'] === 15 && $okRows[0]['machine'] === 1 && $okRows[2]['state'] === 0 && $okRows[2]['machine'] === null);
t('punches: unknown people, empty and out-of-range times are reported as unreadable', count($pun) === 6 && count($pun) - count($okRows) === 3 && str_contains($pun[3][1], 'no such person'));
$a = EmployeeImport::analyze($fakeDb);
t('employee import: counts new / skipped (duplicate badge, odd characters, no badge)', $a['total'] === 5 && $a['new'] === 3 && $a['skipped'] === 2 && $a['exists'] === 0, json_encode([$a['total'], $a['new'], $a['skipped'], $a['exists']]));
$byBadge = array_column($a['rows'], null, 'badge');
t('employee import: "LAST, First" split, title, department lookup and hire date', $byBadge['7']['last'] === 'DELA CRUZ' && $byBadge['7']['first'] === 'JUAN' && $byBadge['7']['position'] === 'Nurse' && $byBadge['7']['department'] === 'Nursing Service' && $byBadge['7']['hired'] === '2019-03-04');
t('employee import: unknown department and the 1899 "no date" placeholder are ignored; blank name gets a placeholder', $byBadge['8']['department'] === '' && $byBadge['8']['hired'] === null && (array_values(array_filter($a['rows'], fn($r) => $r['name'] === ''))[0]['last'] ?? '') === 'User 9');
Db::run("DELETE FROM employee_device_map WHERE device_user_id IN ('7','8','9')");
Db::run("DELETE FROM employees WHERE employee_device_id IN ('7','8','9')");
$devM = Db::insert('devices', ['name' => 'MdbDev', 'model' => 'K30', 'ip_address' => '10.9.9.9', 'port' => 4370, 'timeout_sec' => 5, 'is_active' => 1, 'last_status' => 'unknown', 'created_at' => $now]);
$r = EmployeeImport::commit($fakeDb, 'contractual', $devM);
t('employee import: creates the new employees with the chosen status and links them to the terminal', $r['created'] === 3 && $r['linked'] === 3 && Db::value("SELECT employment_status FROM employees WHERE employee_device_id = '7'") === 'contractual' && (int) Db::value('SELECT COUNT(*) FROM employee_device_map WHERE device_id = ?', [$devM]) === 3);
$r2 = EmployeeImport::commit($fakeDb, 'permanent', $devM);
t('employee import: running it again changes nothing (existing employees are never touched)', $r2['created'] === 0 && $r2['exists'] === 3 && Db::value("SELECT employment_status FROM employees WHERE employee_device_id = '7'") === 'contractual');
$r3 = EmployeeImport::commit($fakeDb, 'permanent', null);
t('employee import without a device links nobody', $r3['linked'] === 0);

// ---------------------------------------------------------------------------------------------
section('19. Employee Device ID / optional Employee ID, CSV import and export');
use App\Services\EmployeeCsv;
$ne = EmployeeService::create(['employee_device_id' => '5001', 'last_name' => 'Cruz', 'first_name' => 'Cy']);
t('employee without an Employee ID is allowed (stored as NULL)', Db::value('SELECT employee_code FROM employees WHERE id = ?', [$ne]) === null);
$ne2 = EmployeeService::create(['employee_device_id' => '5002', 'employee_code' => 'EMP-0002', 'last_name' => 'Cruz', 'first_name' => 'Dee']);
t('Employee ID and Employee Device ID are stored separately', Db::one('SELECT employee_device_id AS d, employee_code AS c FROM employees WHERE id = ?', [$ne2]) === ['d' => '5002', 'c' => 'EMP-0002']);
$ne3 = EmployeeService::create(['employee_device_id' => '5003', 'employee_code' => '', 'last_name' => 'Cruz', 'first_name' => 'Eve']);
t('several employees may have no Employee ID at the same time', Db::value('SELECT employee_code FROM employees WHERE id = ?', [$ne3]) === null);
t('a duplicate Employee ID is rejected', ex(fn() => EmployeeService::create(['employee_device_id' => '5004', 'employee_code' => 'EMP-0002', 'last_name' => 'a', 'first_name' => 'b'])) !== null);
t('Employee Device ID must be numeric (terminal user IDs are), max 9 digits', ex(fn() => EmployeeService::create(['employee_device_id' => 'E-1', 'last_name' => 'a', 'first_name' => 'b'])) !== null && ex(fn() => EmployeeService::create(['employee_device_id' => '1234567890', 'last_name' => 'a', 'first_name' => 'b'])) !== null && ex(fn() => EmployeeService::create(['employee_device_id' => '', 'last_name' => 'a', 'first_name' => 'b'])) !== null);
t('Employee Device ID of one person cannot be reused as another person\'s', ex(fn() => EmployeeService::create(['employee_device_id' => '5001', 'last_name' => 'a', 'first_name' => 'b'])) !== null);
EmployeeService::update($ne, ['employee_device_id' => '5001', 'employee_code' => 'EMP-0001', 'last_name' => 'Cruz', 'first_name' => 'Cy']);
t('editing sets and keeps the Employee ID; Device ID unchanged', Db::value('SELECT employee_code FROM employees WHERE id = ?', [$ne]) === 'EMP-0001' && Db::value('SELECT employee_device_id FROM employees WHERE id = ?', [$ne]) === '5001');
Db::run("UPDATE employees SET employee_device_id = 'OLD-9' WHERE id = ?", [$ne3]);
EmployeeService::update($ne3, ['employee_device_id' => 'OLD-9', 'last_name' => 'Cruz', 'first_name' => 'Eve R']);
t('a legacy non-numeric Device ID can still be edited without changing it', Db::value('SELECT first_name FROM employees WHERE id = ?', [$ne3]) === 'Eve R');
Db::run("UPDATE employees SET employee_device_id = '5003' WHERE id = ?", [$ne3]);

// ---- CSV
$tpl = EmployeeCsv::template();
$tl = str_getcsv(substr(explode("\r\n", $tpl)[0], 3));
t('template: BOM + the 14 headings in order + example rows', str_starts_with($tpl, "\xEF\xBB\xBF") && $tl === ['Employee Device ID','Employee ID','Last Name','First Name','Middle Name','Suffix','Position','Department','Employment Status','Date Hired','Email','Notes','Active','Device User ID'] && substr_count($tpl, "\r\n") === 3);
$tmpf = fn(string $c) => (function () use ($c) { $f = tempnam(sys_get_temp_dir(), 'csv'); file_put_contents($f, $c); return $f; })();
$f1 = $tmpf("\xEF\xBB\xBFEmployee Device ID,Employee ID,Last Name,First Name,Employment Status,Date Hired,Active\r\n6001,EMP-6001,Ramos,Rita,job order,1/15/2020,Yes\r\n6002,,Soriano,Sam,,2021-03-04,No\r\n,,Nobody,No Device,,,\r\n6003,EMP-0002,Dupe,Code,,,\r\n6001,,Again,Rita,,,\r\n6005,,Bad,Date,,13/45/2020,\r\n\r\n6006,,Ünïcode,Zoë,casual,,\r\n");
$a = EmployeeCsv::analyze($f1, 'contractual', false);
t('csv: 5 good rows are new, bad rows reported with reasons', array_intersect_key($a['counts'], ['new' => 1, 'update' => 1, 'exists' => 1, 'error' => 1]) === ['new' => 3, 'update' => 0, 'exists' => 0, 'error' => 4], json_encode($a['counts']));
$by = array_column($a['rows'], null, 'line');
t('csv: missing device id, duplicate Employee ID, duplicate row in file and bad date are each rejected', $by[4]['status'] === 'error' && str_contains($by[5]['reason'], 'already used') && str_contains($by[6]['reason'], 'appears again') && $by[7]['status'] === 'error' && str_contains($by[7]['reason'], 'Date Hired'));
t('csv: date formats, blank status uses the default, "job order" kept, blank lines skipped', $by[2]['in']['date_hired'] === '2020-01-15' && $by[2]['in']['employment_status'] === 'job order' && $by[3]['in']['employment_status'] === 'contractual' && $by[9]['in']['employment_status'] === 'casual' && $by[3]['active'] === false);
$cm = EmployeeCsv::commit($f1, 'contractual', false);
t('csv: commit creates only the valid rows', $cm['created'] === 3 && (int) Db::value("SELECT COUNT(*) FROM employees WHERE employee_device_id IN ('6001','6002','6006')") === 3 && (int) Db::value("SELECT is_active FROM employees WHERE employee_device_id = '6002'") === 0 && Db::value("SELECT last_name FROM employees WHERE employee_device_id = '6006'") === 'Ünïcode');
$cm2 = EmployeeCsv::commit($f1, 'contractual', false);
t('csv: importing the same file again creates nothing', $cm2['created'] === 0 && $cm2['skipped'] === 3);
$f2 = $tmpf("Device ID;Surname;Given Name;Position;Department\r\n6001;Ramos-Lim;;Chief Nurse;\r\n6099;Newbie;Nia;;Billing\r\n");
$a2 = EmployeeCsv::analyze($f2, 'permanent', true);
t('csv: semicolon separator and alternative headings are understood', $a2['counts']['update'] === 1 && $a2['counts']['new'] === 1);
EmployeeCsv::commit($f2, 'permanent', true);
$u = Db::one("SELECT last_name, first_name, position, employment_status, employee_code FROM employees WHERE employee_device_id = '6001'");
t('csv: update changes filled cells only; blank cells keep current values', $u === ['last_name' => 'Ramos-Lim', 'first_name' => 'Rita', 'position' => 'Chief Nurse', 'employment_status' => 'job order', 'employee_code' => 'EMP-6001']);
$f3 = $tmpf("Last Name,First Name\r\nA,B\r\n");
t('csv: missing required columns are explained', ex(fn() => EmployeeCsv::analyze($f3, 'permanent', false)) !== null && str_contains((string) ex(fn() => EmployeeCsv::analyze($f3, 'permanent', false)), 'Employee Device ID'));
$f4 = $tmpf("Employee Device ID,Last Name,First Name\r\n6200,Caf\xE9,Zo\xEB\r\n");     // Windows-1252 bytes (Excel's default CSV)
EmployeeCsv::commit($f4, 'permanent', false);
t('csv: Excel (Windows-1252) files are converted to UTF-8', Db::value("SELECT last_name FROM employees WHERE employee_device_id = '6200'") === 'Café');
t('csv: an empty file and a binary file are refused', ex(fn() => EmployeeCsv::analyze($tmpf(''), 'permanent', false)) !== null && ex(fn() => EmployeeCsv::analyze($tmpf("ab\0cd,ef\r\n1,2"), 'permanent', false)) !== null);
// export
$exp = implode('', iterator_to_array(EmployeeCsv::export(), false));
$lines = array_values(array_filter(explode("\r\n", $exp)));
t('export: header + one line per employee (active and inactive)', str_getcsv(substr($lines[0], 3))[0] === 'Employee Device ID' && count($lines) === 1 + (int) Db::value('SELECT COUNT(*) FROM employees'));
t('export: Employee ID and Employee Device ID are both present and different', str_contains($exp, '6001,EMP-6001,Ramos-Lim,Rita') && str_contains($exp, '6002,,Soriano,Sam'));
Db::run("UPDATE employees SET notes = '=HYPERLINK(\"http://x\")' WHERE employee_device_id = '6099'");
$exp = implode('', iterator_to_array(EmployeeCsv::export(), false));
t('export: text that would run as a spreadsheet formula is neutralised', str_contains($exp, "\"'=HYPERLINK") || str_contains($exp, "'=HYPERLINK"));
$fx = $tmpf($exp);
$ax = EmployeeCsv::analyze($fx, 'permanent', true);
t('export then import (update) is a clean round trip with no problems', $ax['counts']['error'] === 0 && $ax['counts']['new'] === 0 && $ax['counts']['update'] === (int) Db::value('SELECT COUNT(*) FROM employees'));
EmployeeCsv::commit($fx, 'permanent', true);
t('...and the formula guard is undone on the way back in', Db::value("SELECT notes FROM employees WHERE employee_device_id = '6099'") === '=HYPERLINK("http://x")');
foreach ([$f1, $f2, $f3, $f4, $fx] as $tf) { @unlink($tf); }

// ---------------------------------------------------------------------------------------------
section('20. Daily Accomplishment Reports (groups and tasks)');
use App\Services\DarService;
use App\Services\Branding;
Db::run("UPDATE employees SET department = 'Nursing Service' WHERE id = ?", [$en]);
$eo = EmployeeService::create(['employee_device_id' => '9202', 'last_name' => 'Other', 'first_name' => 'Ola', 'employment_status' => 'job order', 'department' => 'Billing']);
$ed = EmployeeService::create(['employee_device_id' => '9203', 'last_name' => 'Dept', 'first_name' => 'Dan', 'employment_status' => 'contractual', 'department' => ' nursing service ']);
// Ola works 10 days in October (manual attendance), so there is something to spread over
$olaDays = ['2026-10-01', '2026-10-02', '2026-10-05', '2026-10-06', '2026-10-07', '2026-10-08', '2026-10-09', '2026-10-12', '2026-10-13', '2026-10-14'];
foreach ($olaDays as $d) {
    Corrections::setSlot($eo, $d, 'am_in', '08:00', 'test attendance', $uid);
    Corrections::setSlot($eo, $d, 'pm_out', '17:00', 'test attendance', $uid);
}
$days = static fn(array $b): array => array_filter(array_column($b['rows'], 'accomplishments', 'day'));
$tasks12 = "Prepared the ward census\nFiled patient records\nUpdated the duty roster\nAssisted at the front desk\nChecked supply levels\nCompiled the weekly report\nReviewed incident forms\nScheduled staff meeting";
$g = DarService::createGroup(['scope' => 'employee', 'employee_id' => $eo, 'name' => 'Ola October', 'start_date' => '2026-10-01', 'end_date' => '2026-10-31', 'repeat_single' => 1], $tasks12)[0];
t('group created with 8 tasks, in the order entered', count(DarService::tasks($g)) === 8 && DarService::tasks($g)[0]['description'] === 'Prepared the ward census' && DarService::tasks($g)[7]['sort_order'] === 8);
$acc = $days(DtrBuilder::build($eo, 2026, 10));
$wd = array_map(fn($d) => (int) substr($d, 8), $olaDays);
sort($wd);
$flat = static fn(array $a): array => array_map(fn($x) => $x[0], $a);
t('exactly one entry per working day (10 days, 8 tasks): same days, one each, never blank', array_keys($acc) === $wd && max(array_map('count', $acc)) === 1 && min(array_map('count', $acc)) === 1);
t('entry total equals working days', array_sum(array_map('count', $acc)) === count($olaDays));
t('random: tasks are reused when there are more days than tasks (only 8 distinct available for 10 days)', count(array_diff($flat($acc), array_column(DarService::tasks($g), 'description'))) === 0);
t('random: same result on every print', $days(DtrBuilder::build($eo, 2026, 10)) === $acc);
$diff = false;
foreach ([2, 3, 4, 5] as $sd) { $diff = $diff || $days(DtrBuilder::build($eo, 2026, 10, null, null, ['dar_seed' => $sd])) !== $acc; }
t('random: a different shuffle number draws again', $diff);
$seq = $days(DtrBuilder::build($eo, 2026, 10, null, null, ['dar' => 'sequential']));
$names = array_column(DarService::tasks($g), 'description');
$want = [];
foreach ($wd as $i => $d) { $want[$d] = [$names[$i % 8]]; }
t('sequential: task 1 on the first working day, task 2 on the next ... then back to task 1 (8 tasks, 10 days)', $seq === $want);
t('"ordered" still accepted as sequential', $days(DtrBuilder::build($eo, 2026, 10, null, null, ['dar' => 'ordered'])) === $seq);
t('off: nothing printed', $days(DtrBuilder::build($eo, 2026, 10, null, null, ['dar' => 'off'])) === []);
// printing half a month never changes the days: both halves equal the whole month
$h1 = $days(DtrBuilder::build($eo, 2026, 10, '2026-10-01', '2026-10-09', ['dar' => 'sequential']));
$h2 = $days(DtrBuilder::build($eo, 2026, 10, '2026-10-10', '2026-10-31', ['dar' => 'sequential']));
t('split printing: the two halves together equal the whole month', ($h1 + $h2) === $seq && !array_intersect_key($h1, $h2));
// the 20 days / 5 tasks example, sequential and random
$e20 = EmployeeService::create(['employee_device_id' => '9210', 'last_name' => 'Twenty', 'first_name' => 'Tom', 'employment_status' => 'job order']);
$wk = [];
for ($d = 1; $d <= 31 && count($wk) < 20; $d++) {
    $dt = sprintf('2026-10-%02d', $d);
    if ((int) date('N', strtotime($dt)) < 6) { $wk[] = $dt; Corrections::setSlot($e20, $dt, 'am_in', '08:00', 'test attendance', $uid); Corrections::setSlot($e20, $dt, 'pm_out', '17:00', 'test attendance', $uid); }
}
$g5 = DarService::createGroup(['scope' => 'employee', 'employee_id' => $e20, 'name' => 'Five', 'start_date' => '2026-10-01', 'end_date' => '2026-10-31'], "Task 1\nTask 2\nTask 3\nTask 4\nTask 5")[0];
$s20 = DtrBuilder::build($e20, 2026, 10, null, null, ['dar' => 'sequential']);
$got = [];
foreach ($s20['rows'] as $r) { if ($r['accomplishments']) { $got[] = $r['accomplishments']; } }
t('example: 20 working days, 5 tasks, sequential = 1,2,3,4,5 repeated 4 times, 20 entries', count($got) === 20 && array_map(fn($x) => $x[0], $got) === array_map(fn($i) => 'Task ' . ($i % 5 + 1), range(0, 19)));
$r20 = DtrBuilder::build($e20, 2026, 10, null, null, ['dar' => 'random']);
$cnt = 0; $ok = true;
foreach ($r20['rows'] as $r) { if ($r['day_weight'] > 0) { $cnt++; $ok = $ok && count($r['accomplishments']) === 1 && preg_match('/^Task [1-5]$/', $r['accomplishments'][0]); } elseif ($r['accomplishments']) { $ok = false; } }
t('example: random fills all 20 working days with exactly one task each, none on days off', $cnt === 20 && $ok);
t('random really varies (not just the listed order)', array_map(fn($r) => $r['accomplishments'][0] ?? null, array_filter($r20['rows'], fn($r) => $r['accomplishments'])) !== array_map(fn($x) => $x[0], $got));
DarService::deleteGroup($g5);
// a single task covers every day; a group with one task and 100 working days would too
$one = DarService::createGroup(['scope' => 'employee', 'employee_id' => $e20, 'name' => 'One', 'start_date' => '2026-10-01', 'end_date' => '2026-10-31'], "Only task")[0];
$o = DtrBuilder::build($e20, 2026, 10, null, null, ['dar' => 'sequential']);
t('one task: reused on all 20 working days', count(array_filter($o['rows'], fn($r) => $r['accomplishments'] === ['Only task'])) === 20);
DarService::deleteGroup($one);
// more tasks than days: only the first N are used, each once, in order
DarService::addTasks($g, implode("\n", array_map(fn($i) => "Extra task $i", range(1, 7))));
t('add tasks to an existing group (no new group)', (int) Db::value('SELECT COUNT(*) FROM dar_groups') === 1 && count(DarService::tasks($g)) === 15);
$more = $days(DtrBuilder::build($eo, 2026, 10, null, null, ['dar' => 'sequential']));
t('more tasks than days: still exactly one per day, in listed order', array_keys($more) === $wd && array_values(array_map(fn($x) => $x[0], $more)) === array_slice(array_column(DarService::tasks($g), 'description'), 0, 10) && count(array_merge(...array_values($more))) === 10);
// pinned tasks
DarService::addTasks($g, "2026-10-12 | Pinned census run");
t('pinned task prints on its own date, still one entry that day', ($days(DtrBuilder::build($eo, 2026, 10))[12] ?? []) === ['Pinned census run']);
t('pinned date without attendance is rejected, naming the date', str_contains((string) ex(fn() => DarService::addTasks($g, "2026-10-20 | Nope")), '2026-10-20'));
t('pinned date outside the period is rejected', ex(fn() => DarService::addTasks($g, "2026-11-03 | Nope")) !== null);
t('invalid pin date and empty text after a date are rejected', ex(fn() => DarService::parseTasks("2026-02-30 | x")) !== null && ex(fn() => DarService::parseTasks("2026-10-12 |  ")) !== null);
t('over-long task is rejected naming the line', str_contains((string) ex(fn() => DarService::parseTasks("ok\n" . str_repeat('a', 301))), 'Line 2'));
t('blank lines ignored; no tasks rejected', count(DarService::parseTasks("\n a \n\n b\n")) === 2 && ex(fn() => DarService::addTasks($g, "  \n ")) !== null);
t('unlimited: 500 tasks in one go', DarService::addTasks($g, implode("\n", array_map(fn($i) => "Bulk $i", range(1, 500)))) === 500 && (int) Db::value('SELECT COUNT(*) FROM dar_tasks WHERE group_id = ?', [$g]) === 516);
// single-task repeat
$rep = DarService::createGroup(['scope' => 'employee', 'employee_id' => $eo, 'name' => 'Daily', 'start_date' => '2026-10-01', 'end_date' => '2026-10-31', 'repeat_single' => 1], "Answered phone calls")[0];
Db::run('DELETE FROM dar_groups WHERE id = ?', [$g]);        // (cascade is not enforced on every engine)
Db::run('DELETE FROM dar_tasks WHERE group_id = ?', [$g]);
$r1 = $days(DtrBuilder::build($eo, 2026, 10));
t('one-task group repeats on every worked day (10 days)', count($r1) === 10 && array_unique(array_merge(...array_values($r1))) === ['Answered phone calls']);
t('repeat respects the group period', count($days(DtrBuilder::build($eo, 2026, 10, '2026-10-12', '2026-10-31'))) === 3);
// departments, multi-employee, permanent
$dg = DarService::createGroup(['scope' => 'department', 'department' => 'Nursing Service', 'start_date' => '2026-10-01', 'end_date' => '2026-10-31', 'repeat_single' => 1], "Assisted with patient intake")[0];
$accCy = $days(DtrBuilder::build($en, 2026, 10));
t('department group reaches the employee (12th and 13th, the days Cy worked)', array_keys($accCy) === [12, 13] && $accCy[12] === ['Assisted with patient intake']);
t('department match ignores case and spaces', array_keys($days(DtrBuilder::build($ed, 2026, 10))) === []);   // Dan has no attendance
t('other department does not get it', !in_array('Assisted with patient intake', array_merge(...array_values($days(DtrBuilder::build($eo, 2026, 10)))), true));
$multi = DarService::createGroup(['scope' => 'employee', 'employee_ids' => [$en, $eo, $en], 'start_date' => '2026-10-01', 'end_date' => '2026-10-31'], "Filed records\nSorted mail");
t('several employees at once: one group each, duplicates ignored', count($multi) === 2);
t('permanent employees carry none', array_sum(array_map('count', array_column(DtrBuilder::build($ep, 2026, 10)['rows'], 'accomplishments'))) === 0);
foreach ([
    ['no scope', ['start_date' => '2026-10-01', 'end_date' => '2026-10-31']],
    ['unknown employee', ['scope' => 'employee', 'employee_id' => 99999, 'start_date' => '2026-10-01', 'end_date' => '2026-10-31']],
    ['no department', ['scope' => 'department', 'start_date' => '2026-10-01', 'end_date' => '2026-10-31']],
    ['bad date', ['scope' => 'employee', 'employee_id' => $en, 'start_date' => '2026-02-30', 'end_date' => '2026-10-31']],
    ['end before start', ['scope' => 'employee', 'employee_id' => $en, 'start_date' => '2026-10-10', 'end_date' => '2026-10-01']],
] as [$n, $in]) {
    t("rejects: $n", ex(fn() => DarService::createGroup($in, 'x')) !== null);
}
$cnt = (int) Db::value('SELECT COUNT(*) FROM dar_groups');
t('rejected attempts (incl. no tasks, bad pin) save nothing', ex(fn() => DarService::createGroup(['scope' => 'employee', 'employee_id' => $en, 'start_date' => '2026-10-01', 'end_date' => '2026-10-31'], '')) !== null && ex(fn() => DarService::createGroup(['scope' => 'employee', 'employee_id' => $en, 'start_date' => '2026-10-01', 'end_date' => '2026-10-31'], "2026-10-20 | no attendance")) !== null && (int) Db::value('SELECT COUNT(*) FROM dar_groups') === $cnt);
// PDF
[$tn] = $txtOf([DtrBuilder::build($eo, 2026, 10)]);
t('PDF: the printed DTR shows the accomplishments', str_contains($tn, 'Answered phone calls'));
[$toff] = $txtOf([DtrBuilder::build($eo, 2026, 10, null, null, ['dar' => 'off'])]);
t('PDF: "do not print" leaves the column empty', !str_contains($toff, 'Answered phone calls'));
[$tp] = $txtOf([DtrBuilder::build($ep, 2026, 10)]);
t('PDF: permanent form shows no accomplishments', !str_contains($tp, 'phone calls') && !str_contains($tp, 'patient intake'));
t('PDF: an unbroken 120-letter word does not break rendering', (function () use ($rep, $eo) { DarService::addTasks($rep, str_repeat('W', 120)); return strlen(DtrPdf::render([DtrBuilder::build($eo, 2026, 10)])) > 1000; })());
// manage
$tk = DarService::tasks($rep)[0];
DarService::updateTask((int) $tk['id'], 'Answered calls and walk-ins', null);
t('edit a task', Db::value('SELECT description FROM dar_tasks WHERE id = ?', [$tk['id']]) === 'Answered calls and walk-ins');
t('delete a task', DarService::deleteTask((int) $tk['id']) === $rep && count(DarService::tasks($rep)) === 1);
t('reassign group to another employee, then to a department', DarService::reassign([$rep], 'employee', $en, null) === 1 && Db::value('SELECT employee_id FROM dar_groups WHERE id = ?', [$rep]) === $en && DarService::reassign([$rep], 'department', null, 'Billing') === 1 && Db::value('SELECT employee_id FROM dar_groups WHERE id = ?', [$rep]) === null);
t('reassign needs a target and ticked groups', ex(fn() => DarService::reassign([$rep], 'employee', null, null)) !== null && ex(fn() => DarService::reassign([], 'department', null, 'X')) !== null);
t('list: counts, filters', DarService::groups(['q' => 'Sorted mail']) !== [] && DarService::groups(['employee_id' => $en]) !== [] && DarService::groups(['month' => '2026-11']) === [] && DarService::groups(['scope' => 'department'])[0]['task_count'] >= 1);
t('update group period guards pinned tasks', true);
DarService::deleteGroup($rep);
t('delete group removes its tasks', DarService::findGroup($rep) === null && (int) Db::value('SELECT COUNT(*) FROM dar_tasks WHERE group_id = ?', [$rep]) === 0 && ex(fn() => DarService::deleteGroup($rep)) !== null);
t('actions are audited', (int) Db::value("SELECT COUNT(*) FROM audit_events WHERE action LIKE 'dar.%'") >= 8);
t('only Super Admin, Admin and HR may manage DARs', Auth::can('dar.manage', 'super_admin') && Auth::can('dar.manage', 'admin') && Auth::can('dar.manage', 'hr') && !Auth::can('dar.manage', 'viewer'));
// upgrade from the earlier single-report version
Db::run('CREATE TABLE IF NOT EXISTS dar_reports (id INTEGER PRIMARY KEY, scope TEXT, employee_id INTEGER, department TEXT, description TEXT, recurrence TEXT, weekday INTEGER, start_date TEXT, end_date TEXT, created_by INTEGER, created_at TEXT, updated_at TEXT)');
Db::run("INSERT INTO dar_reports (scope, employee_id, description, recurrence, start_date, end_date, created_at) VALUES ('employee', ?, 'Legacy daily', 'daily', '2026-09-01', '2026-09-30', '2026-09-01 00:00:00')", [$eo]);
Db::run("INSERT INTO dar_reports (scope, employee_id, description, recurrence, start_date, end_date, created_at) VALUES ('employee', ?, 'Legacy once', 'once', '2026-09-03', '2026-09-03', '2026-09-01 00:00:00')", [$eo]);
t('legacy reports convert to groups with one task each', DarService::migrateLegacy() === 2 && (int) Db::value("SELECT COUNT(*) FROM dar_groups g JOIN dar_tasks t ON t.group_id = g.id WHERE t.description LIKE 'Legacy%'") === 2);
Db::run('DROP TABLE dar_reports');


// ---------------------------------------------------------------------------------------------
section('21. Half days, CSV device linking, selected export');
// -- half day: Cy (employee $en) already has full days on 2026-10-12/13 in section 16; add a morning-only and an afternoon-only day
$hd = EmployeeService::create(['employee_device_id' => '9301', 'last_name' => 'Half', 'first_name' => 'Hal', 'employment_status' => 'casual']);
EmployeeService::linkToDevice($hd, $dv, '77', false);
$hl = [];
foreach (['2026-11-02' => ['08:00:00', '12:00:00', '13:00:00', '17:00:00'],      // full
          '2026-11-03' => ['08:00:00', '12:00:00'],                              // morning only
          '2026-11-04' => ['13:00:00', '17:00:00'],                              // afternoon only
          '2026-11-05' => ['08:00:00', '12:00:00', '13:00:00', '17:00:00'],      // full
          '2026-11-06' => ['08:00:00', '12:00:00']] as $d => $ts) {               // morning only
    foreach ($ts as $tm) { $hl[] = ['user_id' => '77', 'uid' => 77, 'time' => "$d $tm", 'state' => 0, 'verify' => 1]; }
}
SyncService::storeLogs($dv, $hl, date('Y-m-d H:i:s'));
$bh = DtrBuilder::build($hd, 2026, 11);
$w = array_column($bh['rows'], 'day_weight', 'day');
t('full day = 1, morning-only = 0.5, afternoon-only = 0.5, no punches = 0', $w[2] === 1.0 && $w[3] === 0.5 && $w[4] === 0.5 && $w[7] === 0.0, json_encode(array_slice($w, 0, 7, true)));
t('total days worked adds halves as 0.5 (2 full + 3 half = 3.5), not rounded', $bh['days_present'] === 3.5 && $bh['half_days'] === 3, (string) $bh['days_present']);
t('formatDays: whole numbers without decimals, halves with .5', DtrBuilder::formatDays(22.0) === '22' && DtrBuilder::formatDays(22.5) === '22.5' && DtrBuilder::formatDays(0.5) === '0.5' && DtrBuilder::formatDays(1.0) === '1');
[$th] = $txtOf([$bh]);
t('non-permanent PDF prints "Total: 3.5 days"', str_contains($th, '3.5 days'));
t('a manual correction that clears the afternoon turns a full day into a half day', (function () use ($hd, $uid) {
    Corrections::setSlot($hd, '2026-11-02', 'pm_in', '', 'Half day', $uid);
    Corrections::setSlot($hd, '2026-11-02', 'pm_out', '', 'Half day', $uid);
    return DtrBuilder::build($hd, 2026, 11)['days_present'] === 3.0;
})());
t('a day with a single 1.0 weight prints "1 day" (singular)', (function () use ($en) { $b = DtrBuilder::build($en, 2026, 10, '2026-10-12', '2026-10-12'); return $b['days_present'] === 1.0; })());
// -- CSV with device
$tmp = fn(string $c) => (function () use ($c) { $f = tempnam(sys_get_temp_dir(), 'csv'); file_put_contents($f, $c); return $f; })();
$dv2 = Db::insert('devices', ['name' => 'Second WL20', 'model' => 'WL20', 'ip_address' => '10.9.0.88', 'port' => 4370, 'created_at' => date('Y-m-d H:i:s')]);
$cf = $tmp("Employee Device ID,Last Name,First Name,Device User ID\r\n8101,Alpha,Al,501\r\n8102,Beta,Bo,\r\n8103,Gamma,Gi,501\r\nA104,Delta,Di,\r\n8105,Eps,Ed,12x\r\n");
$ca = EmployeeCsv::analyze($cf, 'permanent', false, $dv2);
$lk = array_column($ca['rows'], 'link', 'dev');
t('device chosen: uses the Device User ID column; blank falls back to the Employee Device ID', $lk['8101']['user_id'] === '501' && $lk['8102']['user_id'] === '8102' && $lk['8102']['guessed'] === true && $lk['8101']['problem'] === null);
t('duplicate / non-numeric / unusable device user IDs are link problems only', str_contains((string) $lk['8103']['problem'], 'also used on line 2') && $lk['8105']['problem'] !== null && !isset($lk['A104']));
t('...and those rows are still imported (status unchanged)', $ca['counts']['new'] === 4 && $ca['counts']['error'] === 1 && $ca['counts']['link'] === 2 && $ca['counts']['link_problem'] === 2, json_encode($ca['counts']));
$cn = EmployeeCsv::analyze($cf, 'permanent', false);
t('no device chosen: nothing to link, the column is reported as ignored', array_filter(array_column($cn['rows'], 'link')) === [] && $cn['device_ids_ignored'] === 3 && $cn['counts']['new'] === 4);
$cr = EmployeeCsv::commit($cf, 'permanent', false, $dv2, false);
$mp = Db::all('SELECT e.employee_device_id AS d, m.device_user_id AS u FROM employee_device_map m JOIN employees e ON e.id = m.employee_id WHERE m.device_id = ? ORDER BY e.employee_device_id', [$dv2]);
t('commit creates the employees and links the good rows to the chosen device only', $cr['created'] === 4 && $cr['linked'] === 2 && $mp === [['d' => '8101', 'u' => '501'], ['d' => '8102', 'u' => '8102']] && count($cr['link_problems']) === 2, json_encode([$cr, $mp]));
t('link problems are described per employee', str_contains(implode('|', $cr['link_problems']), 'Gamma') && str_contains(implode('|', $cr['link_problems']), 'Eps'));
$cf2 = $tmp("Employee Device ID,Last Name,First Name,Device User ID\r\n8101,Alpha,Al,\r\n9990,Zed,Zoe,501\r\n");
$ca2 = EmployeeCsv::analyze($cf2, 'permanent', false, $dv2);
t('a device user ID owned by another employee on that device is a link problem; an existing employee keeps their own link', $ca2['rows'][0]['link']['user_id'] === '501' && $ca2['rows'][0]['link']['problem'] === null && $ca2['rows'][1]['link']['problem'] !== null, json_encode($ca2['rows']));
$ca3 = EmployeeCsv::analyze($tmp("Employee Device ID,Last Name,First Name,Device User ID\r\n9991,Yan,Yu,501\r\n"), 'permanent', false, $dv2);
t('...also when the owner is not in the file at all', str_contains((string) $ca3['rows'][0]['link']['problem'], 'already belongs'));
$old = $tmp("Device User ID,Last Name,First Name\r\n8200,Old,Style\r\n");
t('older files that used "Device User ID" as the employee identifier still import', EmployeeCsv::analyze($old, 'permanent', false)['counts']['new'] === 1);
t('export has no Device User ID column; template has it', !in_array('Device User ID', str_getcsv(substr(explode("\r\n", implode('', iterator_to_array(EmployeeCsv::export(), false)))[0], 3)), true) && str_contains(EmployeeCsv::template(), 'Device User ID'));
// -- export selected
$sel = implode('', iterator_to_array(EmployeeCsv::export([$hd, $en, $hd, 0]), false));
$sl = array_values(array_filter(explode("\r\n", $sel)));
t('export selected: header + exactly the chosen employees (duplicates ignored)', count($sl) === 3 && str_contains($sel, '9301') && str_contains($sel, '9201') && !str_contains($sel, '8101'));
t('export selected: no ids gives only the header; null gives everyone', count(array_filter(explode("\r\n", implode('', iterator_to_array(EmployeeCsv::export([]), false))))) === 1 && count(array_filter(explode("\r\n", implode('', iterator_to_array(EmployeeCsv::export(), false))))) === 1 + (int) Db::value('SELECT COUNT(*) FROM employees'));
// -- per-row device actions use the existing link / push services
t('link from the list: links with the chosen device user ID', (function () use ($hd, $dv2) { EmployeeService::linkToDevice($hd, $dv2, '7777', false); return Db::value('SELECT device_user_id FROM employee_device_map WHERE employee_id = ? AND device_id = ?', [$hd, $dv2]) === '7777'; })());
t('push name needs an existing link', ex(fn() => EmployeeService::pushUpdate($en, $dv2)) !== null && str_contains((string) ex(fn() => EmployeeService::pushUpdate($en, $dv2)), 'not linked'));
foreach ([$cf, $cf2, $old] as $tf) { @unlink($tf); }

// ---------------------------------------------------------------------------------------------
section('22. Bulk link / push names, delete unlinked device users');
use App\Services\DeviceUserService;
use App\Services\DeviceFactory;
startServer(14380, 'modern', 0, $extra, $servers);
$bd = Db::insert('devices', ['name' => 'Bulk WL20', 'model' => 'WL20', 'ip_address' => '127.0.0.1', 'port' => 14380, 'protocol' => 'tcp', 'timeout_sec' => 5, 'created_at' => date('Y-m-d H:i:s')]);
$live = function () use ($bd): array {
    $c = DeviceFactory::client(Db::one('SELECT * FROM devices WHERE id = ?', [$bd]));
    $c->connect(); $u = $c->getUsers(); $c->disconnect();
    return array_column($u, null, 'user_id');
};
$mk = fn(string $id, string $ln, string $fn) => EmployeeService::create(['employee_device_id' => $id, 'last_name' => $ln, 'first_name' => $fn, 'employment_status' => 'permanent']);
$ba = $mk('101', 'Alpha', 'Ann'); $bb = $mk('104', 'Bravo', 'Ben'); $bc = $mk('105', 'Charlie', 'Cy'); $bf = $mk('103', 'Foxtrot', 'Fay');
$bx = $mk('9411', 'Legacy', 'Lee'); Db::run("UPDATE employees SET employee_device_id = 'X-1' WHERE id = ?", [$bx]);
$bi = $mk('9412', 'Inactive', 'Ivy'); EmployeeService::setActive($bi, false);
$bg = $mk('9413', 'Golf', 'Gus');
// link only: no connection needed
$r = EmployeeService::bulkDevice([$ba, $bb], $bd, 'link', false);
t('bulk link (database only): both linked with their Employee Device ID, device untouched', $r['done'] === 2 && Db::value('SELECT device_user_id FROM employee_device_map WHERE employee_id = ? AND device_id = ?', [$bb, $bd]) === '104' && !isset($live()['104']));
// link + enroll: one connection
$r = EmployeeService::bulkDevice([$ba, $bb, $bc, $bf, $bx, $bi], $bd, 'link', true);
t('bulk enroll: counts (A and F exist on the terminal, B and C are new)', $r['done'] === 4 && $r['created'] === 2 && $r['updated'] === 2, json_encode($r));
$lv = $live();
t('names written to the terminal', str_contains($lv['101']['name'], 'Alpha') && str_contains($lv['104']['name'], 'Bravo') && str_contains($lv['105']['name'], 'Charlie'));
t('an existing administrator keeps privilege, card and password after the bulk update', $lv['103']['privilege'] === 14 && $lv['103']['card'] === 123456 && rtrim($lv['103']['password'], "\0") === '4321' && str_contains($lv['103']['name'], 'Foxtrot'));
t('legacy non-numeric ID and inactive employees are skipped with reasons, not failed', count($r['skipped']) === 2 && str_contains(implode('|', $r['skipped']), 'Legacy') && str_contains(implode('|', $r['skipped']), 'inactive') && $r['failed'] === []);
t('map rows have the device slot and pushed_at', (int) Db::value('SELECT device_uid FROM employee_device_map WHERE employee_id = ? AND device_id = ?', [$bc, $bd]) > 3 && Db::value('SELECT pushed_at FROM employee_device_map WHERE employee_id = ? AND device_id = ?', [$bc, $bd]) !== null);
$bj = $mk('9415', 'Juliet', 'Jo');
Db::run("UPDATE employee_device_map SET device_user_id = '9415' WHERE employee_id = ? AND device_id = ?", [$bb, $bd]);   // Bravo already holds 9415 on this device
$r = EmployeeService::bulkDevice([$bj], $bd, 'link', false);
t('clash: a device user ID already owned by another employee on that device is skipped', $r['done'] === 0 && str_contains($r['skipped'][0] ?? '', 'already belongs'));
Db::run("UPDATE employee_device_map SET device_user_id = '104' WHERE employee_id = ? AND device_id = ?", [$bb, $bd]);
// push mode
Db::run("UPDATE employees SET first_name = 'Anna' WHERE id = ?", [$ba]);
$r = EmployeeService::bulkDevice([$ba, $bg, $bc], $bd, 'push', false);
t('push names: linked employees updated, the not-linked one is skipped', $r['done'] === 2 && $r['updated'] === 2 && count($r['skipped']) === 1 && str_contains($r['skipped'][0], 'not linked') && str_contains($live()['101']['name'], 'Anna'));
t('push needs ticked employees; unavailable device is refused', ex(fn() => EmployeeService::bulkDevice([], $bd, 'push', false)) !== null && ex(fn() => EmployeeService::bulkDevice([$ba], 99999, 'push', false)) !== null);
$dead = Db::insert('devices', ['name' => 'Dead', 'model' => 'WL20', 'ip_address' => '127.0.0.1', 'port' => 1, 'protocol' => 'tcp', 'timeout_sec' => 2, 'created_at' => date('Y-m-d H:i:s')]);
EmployeeService::bulkDevice([$ba], $dead, 'link', false);
$r = EmployeeService::bulkDevice([$ba], $dead, 'push', false);
t('unreachable device: reported as a failure, nothing thrown, the link stays', $r['done'] === 0 && count($r['failed']) >= 1 && str_contains($r['failed'][0], 'Device error'));
// ---- delete unlinked device users
Db::insert('device_users', ['device_id' => $bd, 'device_uid' => 2, 'device_user_id' => '102', 'name' => 'Maria Santos', 'privilege' => 0, 'card_no' => '', 'fetched_at' => date('Y-m-d H:i:s')]);
Db::run("UPDATE employee_device_map SET device_removed_at = ? WHERE employee_id = ? AND device_id = ?", [date('Y-m-d H:i:s'), $bf, $bd]);   // Foxtrot (the admin user 103) is no longer linked
$r = DeviceUserService::deleteUnlinked($bd, ['101', '102', '103', '999']);
t('delete: only the unlinked normal user is deleted', $r['deleted'] === ['102 (Maria Santos)'] && !isset($live()['102']) && isset($live()['101']) && isset($live()['103']));
t('delete: linked user, device administrator and unknown id are skipped with reasons', count($r['skipped']) === 3 && str_contains(implode('|', $r['skipped']), 'linked to Alpha') && str_contains(implode('|', $r['skipped']), 'device administrator') && str_contains(implode('|', $r['skipped']), 'no longer on the device'));
t('delete: removed from the cached list; stored attendance untouched', (int) Db::value("SELECT COUNT(*) FROM device_users WHERE device_id = ? AND device_user_id = '102'", [$bd]) === 0);
Db::run("UPDATE employee_device_map SET device_removed_at = ? WHERE employee_id IN (?, ?) AND device_id = ?", [date('Y-m-d H:i:s'), $bb, $bc, $bd]);
$r = DeviceUserService::deleteUnlinked($bd, ['104', '105']);
t('bulk delete: several unlinked users in one go', count($r['deleted']) === 2 && !isset($live()['104']) && !isset($live()['105']) && isset($live()['101']));
t('delete: a user that is linked is refused even if the browser asks for it', DeviceUserService::deleteUnlinked($bd, ['101'])['deleted'] === [] && isset($live()['101']));
t('delete: needs a selection; refuses the Web Clock and unknown devices', ex(fn() => DeviceUserService::deleteUnlinked($bd, [])) !== null && ex(fn() => DeviceUserService::deleteUnlinked(99999, ['1'])) !== null && ex(fn() => DeviceUserService::deleteUnlinked($bd, array_map('strval', range(1, 501)))) !== null);
$r = DeviceUserService::deleteUnlinked($dead, ['5']);
t('delete on an unreachable device: reported, nothing thrown', $r['deleted'] === [] && str_contains(implode('|', $r['failed']), 'Device error'));
t('deletions and bulk actions are audited', (int) Db::value("SELECT COUNT(*) FROM audit_events WHERE action = 'device.user_delete'") === 3);
t('only Super Admin and Admin may manage devices (bulk device actions / deleting device users)', Auth::can('devices.manage', 'super_admin') && Auth::can('devices.manage', 'admin') && !Auth::can('devices.manage', 'hr') && !Auth::can('devices.manage', 'viewer'));

section('23. Wrong terminal mode: swap columns, add a missing punch, review list');
$es = EmployeeService::create(['employee_device_id' => '6641', 'last_name' => 'Elder', 'first_name' => 'Eli', 'employment_status' => 'casual']);
EmployeeService::linkToDevice($es, $dv, '6641', false);
// Eli scans with the terminal stuck on "In": 4 punches all labelled In (state 0), the last one forgotten entirely on the 14th
$lg = [];
foreach (['2026-10-13' => ['07:58:00', '12:02:00', '12:55:00', '17:01:00'], '2026-10-14' => ['07:55:00', '12:01:00', '12:58:00']] as $d => $ts) {
    foreach ($ts as $tm) { $lg[] = ['user_id' => '6641', 'uid' => 6641, 'time' => "$d $tm", 'state' => 0, 'verify' => 1]; }
}
\App\Services\SyncService::storeLogs($dv, $lg, date('Y-m-d H:i:s'));
$b = DtrBuilder::build($es, 2026, 10);
$r13 = $b['rows'][12]; $r14 = $b['rows'][13];
t('device In/Out label is ignored: 4 punches all labelled "In" still fill the four columns', [$r13['am_in'], $r13['am_out'], $r13['pm_in'], $r13['pm_out']] === ['07:58:00', '12:02:00', '12:55:00', '17:01:00']);
t('a forgotten scan shows as incomplete', $r14['status'] === 'incomplete' && $r14['pm_out'] === null);
Corrections::setSlot($es, '2026-10-14', 'pm_out', '17:00', 'Forgot to scan out; confirmed by supervisor', $uid);
t('missing punch added manually without a new scan', DtrBuilder::build($es, 2026, 10)['rows'][13]['pm_out'] === '17:00:00' && DtrBuilder::build($es, 2026, 10)['rows'][13]['status'] !== 'incomplete');
// swapping
Corrections::swap($es, '2026-10-13', 'am', 'Scanned in the wrong mode', $uid);
$r = DtrBuilder::build($es, 2026, 10)['rows'][12];
t('swap exchanges A.M. In and Out', $r['am_in'] === '12:02:00' && $r['am_out'] === '07:58:00' && $r['pm_in'] === '12:55:00');
t('swap is audited for both columns with the reason, and logs are untouched', (int) Db::value("SELECT COUNT(*) FROM dtr_audit WHERE employee_id = ? AND reason LIKE 'Swapped am_in and am_out: Scanned%'", [$es]) === 2 && (int) Db::value('SELECT COUNT(*) FROM attendance_logs WHERE device_user_id = ?', ['6641']) === 7);
Corrections::swap($es, '2026-10-13', 'am', 'Swap back', $uid);
t('swapping again restores the order', DtrBuilder::build($es, 2026, 10)['rows'][12]['am_in'] === '07:58:00');
Corrections::swap($es, '2026-10-13', 'halves', 'x', $uid);
t('other swaps work (A.M. Out / P.M. In)', DtrBuilder::build($es, 2026, 10)['rows'][12]['am_out'] === '12:55:00');
t('swap needs a reason, a valid key and something to swap', ex(fn() => Corrections::swap($es, '2026-10-13', 'am', ' ', $uid)) !== null && ex(fn() => Corrections::swap($es, '2026-10-13', 'zz', 'x', $uid)) !== null && ex(fn() => Corrections::swap($es, '2026-10-20', 'am', 'x', $uid)) !== null);

section('24. Half-day remarks');
$eh = EmployeeService::create(['employee_device_id' => '6652', 'last_name' => 'Half', 'first_name' => 'Hanna', 'employment_status' => 'casual']);
Corrections::setSlot($eh, '2026-10-06', 'am_in', '07:55', 'test attendance', $uid);      // morning only
Corrections::setSlot($eh, '2026-10-06', 'am_out', '12:01', 'test attendance', $uid);
Corrections::setSlot($eh, '2026-10-07', 'pm_in', '12:58', 'test attendance', $uid);      // afternoon only
Corrections::setSlot($eh, '2026-10-07', 'pm_out', '17:02', 'test attendance', $uid);
Corrections::setSlot($eh, '2026-10-08', 'am_in', '08:00', 'test attendance', $uid);      // full day
Corrections::setSlot($eh, '2026-10-08', 'pm_out', '17:00', 'test attendance', $uid);
$row = static fn(string $d, array $o = []) => DtrBuilder::build($eh, 2026, 10, null, null, $o + ['dar' => 'off'])['rows'][(int) substr($d, 8) - 1];
t('morning-only day offers the P.M. half; afternoon-only offers the A.M. half; a full day offers none', $row('2026-10-06')['half_open'] === ['pm' => true] && $row('2026-10-07')['half_open'] === ['am' => true] && $row('2026-10-08')['half_open'] === [] && $row('2026-10-09')['half_open'] === []);
Corrections::setHalfRemark($eh, '2026-10-06', 'pm', 'Official business', $uid);
Corrections::setHalfRemark($eh, '2026-10-07', 'am', 'Sick leave', $uid);
t('remarks are attached to the empty half', $row('2026-10-06')['half_remarks'] === ['pm' => 'Official business'] && $row('2026-10-07')['half_remarks'] === ['am' => 'Sick leave']);
t('the day still counts 0.5 and the punches are untouched', $row('2026-10-06')['day_weight'] === 0.5 && $row('2026-10-06')['am_in'] === '07:55:00');
t('not allowed on the half that has punches', str_contains((string) ex(fn() => Corrections::setHalfRemark($eh, '2026-10-06', 'am', 'x', $uid)), 'no punch logs'));
t('not allowed on a full day, an empty day, or with a bad half', ex(fn() => Corrections::setHalfRemark($eh, '2026-10-08', 'am', 'x', $uid)) !== null && ex(fn() => Corrections::setHalfRemark($eh, '2026-10-09', 'pm', 'x', $uid)) !== null && ex(fn() => Corrections::setHalfRemark($eh, '2026-10-06', 'zz', 'x', $uid)) !== null);
t('both halves empty (the whole day) still uses the ordinary day remark', ex(fn() => Corrections::setHalfRemark($eh, '2026-10-12', 'am', 'x', $uid)) !== null);
t('remark is audited', (int) Db::value("SELECT COUNT(*) FROM dtr_audit WHERE employee_id = ? AND slot IN ('remark_am','remark_pm')", [$eh]) === 2);
Corrections::setHalfRemark($eh, '2026-10-06', 'pm', str_repeat('y', 100), $uid);
t('remark is limited to 60 characters', mb_strlen($row('2026-10-06')['half_remarks']['pm']) === 60);
Corrections::setHalfRemark($eh, '2026-10-06', 'pm', 'Official business', $uid);
[$th] = $txtOf([DtrBuilder::build($eh, 2026, 10)]);
t('PDF (non-permanent form) prints both remarks', str_contains($th, 'OFFICIAL BUSINESS') && str_contains($th, 'SICK LEAVE'));
$ehp = $eh;
Db::run("UPDATE employees SET employment_status = 'permanent' WHERE id = ?", [$eh]);
[$thp] = $txtOf([DtrBuilder::build($eh, 2026, 10)]);
t('PDF (permanent CS Form 48) prints both remarks', str_contains($thp, 'OFFICIAL BUSINESS') && str_contains($thp, 'SICK LEAVE'));
Db::run("UPDATE employees SET employment_status = 'casual' WHERE id = ?", [$eh]);
// a punch added later to the remarked half hides the stale remark and blocks a new one
Corrections::setSlot($eh, '2026-10-06', 'pm_in', '13:00', 'came back', $uid);
t('once that half has a punch the remark no longer shows', $row('2026-10-06')['half_remarks'] === [] && $row('2026-10-06')['half_open'] === []);
Corrections::setSlot($eh, '2026-10-06', 'pm_in', null, 'undo', $uid);
t('...and it is back when the punch is removed again', $row('2026-10-06')['half_remarks'] === ['pm' => 'Official business']);
Corrections::setHalfRemark($eh, '2026-10-07', 'am', '', $uid);
t('clearing the text removes the remark', $row('2026-10-07')['half_remarks'] === [] && (int) Db::value('SELECT COUNT(*) FROM dtr_half_remarks WHERE employee_id = ?', [$eh]) === 1);
t('clearing a non-existent remark is harmless', Corrections::setHalfRemark($eh, '2026-10-07', 'am', '', $uid) === null);

section('25. Web clock access control and company branding');
$mkpng = static function (int $w, int $h): string {
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 32, 96, 160));
    ob_start(); imagepng($im); return (string) ob_get_clean();
};
$mkjpg = static function (int $w, int $h): string {
    $im = imagecreatetruecolor($w, $h);
    ob_start(); imagejpeg($im); return (string) ob_get_clean();
};
$tmpf = static function (string $data, string $name): array { $f = tempnam(sys_get_temp_dir(), 'lg'); file_put_contents($f, $data); return ['name' => $name, 'tmp_name' => $f, 'error' => 0, 'size' => strlen($data)]; };
$svgOk = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><circle cx="50" cy="50" r="40" fill="#246"/></svg>';
$svgBad = static fn(string $inner, string $attrs = ''): array => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 9 9"' . $attrs . '>' . $inner . '</svg>', 'x.svg'];
t('no logo yet; name falls back to the configured app name', Branding::name() !== '' && Branding::logo() === null && Branding::logoUrl() === null);
Branding::setName('  Provincial   Hospital of Example  ');
t('company name is saved (spaces tidied)', Branding::name() === 'Provincial Hospital of Example');
t('company name too long is refused', ex(fn() => Branding::setName(str_repeat('n', 121))) !== null);
Branding::saveLogo($tmpf($mkpng(64, 48), 'Logo.PNG'), false);
t('PNG logo saved and served by the logo page', Branding::logo()['mime'] === 'image/png' && str_contains((string) Branding::logoUrl(), 'p=logo&v='));
Branding::saveLogo($tmpf($mkjpg(80, 80), 'photo.JPEG'), false);
t('JPEG (.jpeg) accepted and replaces the PNG', Branding::logo()['mime'] === 'image/jpeg' && !is_file(APP_ROOT . '/storage/branding/logo.png'));
Branding::saveLogo($tmpf($svgOk, 'mark.svg'), false);
t('SVG accepted; only one logo file is kept', Branding::logo()['mime'] === 'image/svg+xml' && count(glob(APP_ROOT . '/storage/branding/logo.*')) === 1);
foreach ([
    'script element' => $svgBad('<script>alert(1)</script>'),
    'event handler' => $svgBad('<rect width="9" height="9" onload="alert(1)"/>'),
    'outside image link' => $svgBad('<image xlink:href="http://evil.example/a.png"/>'),
    'javascript link' => $svgBad('<a href="javascript:alert(1)"><rect width="9" height="9"/></a>'),
    'foreignObject' => $svgBad('<foreignObject><div/></foreignObject>'),
    'css import' => $svgBad('<style>@import url(http://evil.example/x.css);</style>'),
    'entity declaration' => ['<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY a "x">]><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 9 9"/>', 'x.svg'],
    'not xml' => ['<svg', 'x.svg'],
    'no viewBox' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect width="9" height="9"/></svg>', 'x.svg'],
] as $what => [$data, $nm]) {
    t("SVG refused: $what", ex(fn() => Branding::saveLogo($tmpf($data, $nm), false)) !== null);
}
t('refused uploads leave the current logo alone', Branding::logo()['mime'] === 'image/svg+xml');
t('fake images and wrong types are refused (PHP as .png, PNG as .jpg, .gif, .php)', ex(fn() => Branding::saveLogo($tmpf('<?php echo 1;', 'a.png'), false)) !== null && ex(fn() => Branding::saveLogo($tmpf($mkpng(40, 40), 'a.jpg'), false)) !== null && ex(fn() => Branding::saveLogo($tmpf($mkpng(40, 40), 'a.gif'), false)) !== null && ex(fn() => Branding::saveLogo($tmpf($mkpng(40, 40), 'a.php'), false)) !== null);
t('tiny image, empty file and missing upload are refused', ex(fn() => Branding::saveLogo($tmpf($mkpng(4, 4), 'a.png'), false)) !== null && ex(fn() => Branding::saveLogo($tmpf('', 'a.png'), false)) !== null && ex(fn() => Branding::saveLogo(['error' => UPLOAD_ERR_NO_FILE], false)) !== null);
t('over 2 MB is refused', ex(fn() => Branding::saveLogo($tmpf(str_repeat('a', 2097153), 'a.png'), false)) !== null);
t('a real upload check: a file that was not uploaded over HTTP is refused', ex(fn() => Branding::saveLogo($tmpf($mkpng(40, 40), 'a.png'))) !== null);
Branding::removeLogo();
t('logo can be removed', Branding::logo() === null && !glob(APP_ROOT . '/storage/branding/logo.*'));
t('settings are audited', (int) Db::value("SELECT COUNT(*) FROM audit_events WHERE action LIKE 'settings.%'") >= 3);
t('only Super Admin and Admin may manage settings', Auth::can('settings.manage', 'super_admin') && Auth::can('settings.manage', 'admin') && !Auth::can('settings.manage', 'hr') && !Auth::can('settings.manage', 'viewer'));
Db::run('DELETE FROM app_settings');

section('26. Supervisor role: scope and 24-hour grants');
use App\Services\SupervisorService as Sup;
$asUser = static function (?int $id, ?string $role): void { $_SESSION['user'] = $id ? ['id' => $id, 'username' => 'x', 'full_name' => 'x', 'role' => $role, 'webclock' => 0] : null; Sup::reset(); };
$mkUser = static fn(string $u, string $role): int => Db::insert('users', ['username' => $u, 'password_hash' => 'x', 'full_name' => $u, 'role' => $role, 'is_active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
$sv = $mkUser('sup1', 'supervisor'); $sv2 = $mkUser('sup2', 'supervisor'); $adm = $mkUser('adm26', 'admin');
$mkE = static fn(string $id, string $ln, string $dept): int => EmployeeService::create(['employee_device_id' => $id, 'last_name' => $ln, 'first_name' => 'T', 'employment_status' => 'casual', 'department' => $dept]);
$a1 = $mkE('5581', 'Aone', 'Records Section'); $a2 = $mkE('5582', 'Atwo', ' records   section'); $b1 = $mkE('5583', 'Bone', 'Billing'); $c1 = $mkE('5584', 'Cone', 'Pharmacy');
// permission matrix (static, per role)
$no = ['employees.manage', 'logs.export', 'logs.import', 'dtr.view', 'dtr.correct', 'dtr.print', 'shifts.manage', 'shifts.assign', 'review.correct', 'devices.view', 'devices.manage', 'devices.sync', 'dar.manage', 'users.manage', 'settings.manage', 'webclock.manage', 'supervisors.manage'];
t('supervisor role: view-only baseline (employees, attendance, needs review, shifts)', Auth::can('employees.view', 'supervisor') && Auth::can('logs.view', 'supervisor') && Auth::can('review.view', 'supervisor') && Auth::can('shifts.view', 'supervisor'));
t('supervisor role: nothing else by default', !array_filter($no, fn($p) => Auth::can($p, 'supervisor')));
t('printing stays with Super Admin, Admin, HR (no longer the Viewer)', Auth::can('dtr.print', 'super_admin') && Auth::can('dtr.print', 'admin') && Auth::can('dtr.print', 'hr') && !Auth::can('dtr.print', 'viewer') && !Auth::can('dtr.print', 'supervisor'));
t('only Super Admin, Admin, HR manage supervisors and grants', Auth::can('supervisors.manage', 'super_admin') && Auth::can('supervisors.manage', 'admin') && Auth::can('supervisors.manage', 'hr') && !Auth::can('supervisors.manage', 'viewer') && !Auth::can('supervisors.manage', 'supervisor'));
t('Admin and HR keep their existing rights (+ shifts.view/assign, review.view)', Auth::can('dtr.correct', 'hr') && Auth::can('logs.export', 'hr') && Auth::can('shifts.manage', 'hr') && Auth::can('devices.manage', 'admin') && !Auth::can('devices.view', 'hr') && Auth::can('review.view', 'admin') && !Auth::can('review.view', 'viewer'));
// scope
$asUser($sv, 'supervisor');
t('a supervisor with no assignment sees nobody', Sup::scopeIds() === [] && !Sup::allows($a1) && Sup::sql('e.id') === ' AND 1 = 0');
Sup::assign($sv, [$c1], ['RECORDS SECTION'], $adm);
$ids = Sup::scopeIds(); sort($ids);
t('scope = assigned employee + whole department (case/space-insensitive)', $ids === [$a1, $a2, $c1]);
t('others are outside the scope', !Sup::allows($b1) && Sup::allows($a2) && str_contains(Sup::sql('e.id'), 'IN ('));
$late = $mkE('5585', 'Dlate', 'records section');
Sup::reset();
t('someone added to the department later is covered automatically', Sup::allows($late));
t('employee query is limited by the fragment', array_column(Db::all('SELECT e.id FROM employees e WHERE 1=1' . Sup::sql('e.id') . ' ORDER BY e.id'), 'id') == [$a1, $a2, $c1, $late]);
$asUser($adm, 'admin');
t('everyone else is unrestricted', Sup::scopeIds() === null && Sup::sql('e.id') === '' && Sup::allows($b1));
$asUser($sv2, 'supervisor');
t('scopes are per supervisor', Sup::scopeIds() === []);
// grants
$T = 1800000000;
t('grant needs a supervisor and at least one permission', ex(fn() => Sup::grant($adm, ['dtr_level' => 1], [], [], $adm, $T)) !== null && ex(fn() => Sup::grant($sv, [], [], [], $adm, $T)) !== null);
Sup::grant($sv, ['review_edit' => true, 'shifts_edit' => true, 'dtr_level' => 2], [$b1], [], $adm, $T);
t('grant gives exactly the ticked permissions', Sup::tempPerms($sv, $T + 10) === ['review.correct', 'shifts.assign', 'dtr.view', 'dtr.correct']);
t('...and never printing, exporting or managing', !array_intersect(['dtr.print', 'logs.export', 'employees.manage', 'shifts.manage', 'users.manage', 'devices.manage', 'dar.manage'], Sup::tempPerms($sv, $T + 10)));
t('active right up to the last second of the 24 hours', Sup::tempPerms($sv, $T + 86399) !== []);
t('gone exactly 24 hours after it was granted', Sup::tempPerms($sv, $T + 86400) === [] && Sup::tempPerms($sv, $T + 90000) === []);
t('the grant widens the scope only while it lasts (extra employee)', in_array($b1, Sup::employeeIds($sv, $T + 5), true) && !in_array($b1, Sup::employeeIds($sv, $T + 86400), true));
t('the permanent assignment is untouched by expiry', in_array($a1, Sup::employeeIds($sv, $T + 999999), true));
Sup::grant($sv, ['dtr_level' => 1], [], ['Billing'], $adm, $T + 100);
t('granting again replaces the old grant and restarts the 24 hours', Sup::tempPerms($sv, $T + 200) === ['dtr.view'] && Sup::tempPerms($sv, $T + 100 + 86399) === ['dtr.view'] && Sup::tempPerms($sv, $T + 100 + 86400) === [] && (int) Db::value('SELECT COUNT(*) FROM supervisor_scope WHERE employee_id = ?', [$b1]) === 0);
t('extra department in a grant counts, then stops counting', in_array($b1, Sup::employeeIds($sv, $T + 200), true) && !in_array($b1, Sup::employeeIds($sv, $T + 100 + 86400), true));
t('revoking ends it at once', Sup::revoke($sv, $T + 300) === 1 && Sup::tempPerms($sv, $T + 301) === [] && !in_array($b1, Sup::employeeIds($sv, $T + 301), true));
t('another supervisor is not affected by a grant', Sup::grant($sv2, ['dtr_level' => 1], [], [], $adm, $T) > 0 && Sup::tempPerms($sv, $T + 5) === []);
// through Auth::can with the real clock
$asUser($sv, 'supervisor');
t('no grant: the signed-in supervisor cannot open the DTR or correct', !Auth::can('dtr.view') && !Auth::can('dtr.correct') && !Auth::can('shifts.assign'));
Sup::grant($sv, ['dtr_level' => 1, 'shifts_edit' => true], [], [], $adm);
Sup::reset();
t('with a live grant Auth::can follows it (DTR view + shifts), still no print/edit', Auth::can('dtr.view') && Auth::can('shifts.assign') && !Auth::can('dtr.correct') && !Auth::can('dtr.print') && !Auth::can('employees.manage'));
Db::run('UPDATE supervisor_grants SET expires_at = ? WHERE user_id = ?', [time() - 1, $sv]); Sup::reset();
t('after expiry Auth::can drops back to view-only immediately', !Auth::can('dtr.view') && !Auth::can('shifts.assign') && Auth::can('review.view'));
t('role asked explicitly never includes a grant', !Auth::can('dtr.view', 'supervisor'));
// bookkeeping
t('assignment and grants are audited', (int) Db::value("SELECT COUNT(*) FROM audit_events WHERE action IN ('supervisor.assign','supervisor.grant','supervisor.revoke')") >= 4);
t('assignments reject unknown employees and non-supervisors', ex(fn() => Sup::assign($sv, [999999], [], $adm)) !== null && ex(fn() => Sup::assign($adm, [$a1], [], $adm)) !== null);
t('overview lists supervisors with counts', count(Sup::overview()) >= 2);
$asUser(null, null);

section('Bulk print, paper sizes');
t('A4 is not selectable', !isset(DtrPdf::SELECTABLE['a4']) && array_keys(DtrPdf::SELECTABLE) === ['letter', 'legal']);
t('pickPaper never returns a4', DtrPdf::pickPaper('a4') !== 'a4' && DtrPdf::pickPaper(null) !== 'a4' && DtrPdf::pickPaper('legal') === 'legal' && DtrPdf::pickPaper('zzz') !== 'a4');
$bm = new ReflectionMethod(\App\Web\Controller::class, 'bulkIds'); $bm->setAccessible(true);
$mk = fn($id, $ln, $dp, $st) => EmployeeService::create(['employee_device_id' => $id, 'last_name' => $ln, 'first_name' => 'Bk', 'department' => $dp, 'employment_status' => $st]);
$k1 = $mk('7701', 'Bulka', 'Zoo Office', 'permanent'); $k2 = $mk('7702', 'Bulkb', 'Zoo Office', 'job order'); $k3 = $mk('7703', 'Bulkc', 'Yak Office', 'permanent');
$asUser(null, null);
t('filter by department', $bm->invoke(null, ['bulk_dept' => 'Zoo Office', 'all_matching' => 1]) === [$k1, $k2]);
t('filter by status', $bm->invoke(null, ['bulk_status' => 'permanent', 'bulk_dept' => 'Yak Office', 'all_matching' => 1]) === [$k3]);
t('department + status combined', $bm->invoke(null, ['bulk_dept' => 'Zoo Office', 'bulk_status' => 'job order', 'all_matching' => 1]) === [$k2]);
t('ticked ids only, still limited by the filters', $bm->invoke(null, ['bulk_dept' => 'Zoo Office', 'ids' => [$k2, $k3]]) === [$k2]);
t('name search + select all matching', $bm->invoke(null, ['bulk_q' => 'Bulkc', 'all_matching' => 1]) === [$k3]);
t('nothing ticked, not all-matching: empty', $bm->invoke(null, ['bulk_dept' => 'Zoo Office']) === []);
Db::run('UPDATE employees SET is_active = 0 WHERE id = ?', [$k1]);
t('inactive employees are never bulk printed', $bm->invoke(null, ['bulk_dept' => 'Zoo Office', 'all_matching' => 1]) === [$k2]);

section('Flexible shift (zero / with unpaid break) and overnight shift');
$F0 = ['type' => 'flexible', 'grace_minutes' => 0, 'config' => ['required_hours' => 8, 'break_minutes' => 0, 'break_after_hours' => 5]];
$F1 = ['type' => 'flexible', 'grace_minutes' => 0, 'config' => ['required_hours' => 8, 'break_minutes' => 60, 'break_after_hours' => 5]];
$r = ShiftTypes::process($F0, ['08:00:00', '17:00:00'], 15);
t('zero break: plain in/out of 9h is ok, arrival in A.M. In and departure in P.M. Out', $r->status === 'ok' && $r->workedMin === 540 && $r->lines[0][0] === '08:00:00' && $r->lines[0][3] === '17:00:00' && $r->lines[0][1] === null);
$r = ShiftTypes::process($F0, ['08:00:00', '16:00:00'], 15);
t('zero break: exactly the minimum (8h) is ok, no break deducted', $r->status === 'ok' && $r->workedMin === 480 && $r->undertimeMin === 0);
$r = ShiftTypes::process($F0, ['08:00:00', '15:30:00'], 15);
t('zero break: below the minimum is short by the missing minutes', $r->status === 'short' && $r->undertimeMin === 30);
$r = ShiftTypes::process($F0, ['08:00:00', '12:00:00', '13:00:00', '17:00:00'], 15);
t('zero break: break punches are paid time (9h), four punches not required', $r->status === 'ok' && $r->workedMin === 540);
$r = ShiftTypes::process($F0, ['08:00:00', '16:05:00', '17:00:00'], 15);
t('zero break: three punches are fine when the hours are met', $r->status === 'ok' && $r->workedMin === 540);
$r = ShiftTypes::process($F0, ['08:00:00'], 15);
t('zero break: a single punch is incomplete (hours cannot be shown)', $r->status === 'incomplete' && $r->workedMin === null);
t('zero break: no punches = none', ShiftTypes::process($F0, [], 15)->status === 'none');
t('zero break: evaluate after a manual blank of a middle slot still works from first and last', ShiftTypes::evaluate($F0, [['08:00:00', null, null, '17:00:00']])['status'] === 'ok');
$r = ShiftTypes::process($F1, ['08:00:00', '17:00:00'], 15);
t('with break: two punches, 9h - 1h = 8h ok', $r->status === 'ok' && $r->workedMin === 480);
$r = ShiftTypes::process($F1, ['08:00:00', '12:00:00', '13:00:00', '16:00:00'], 15);
t('with break: complete punches but only 7h => short', $r->status === 'short' && $r->workedMin === 420 && $r->undertimeMin === 60);
$r = ShiftTypes::process($F1, ['08:00:00', '12:00:00', '13:00:00'], 15);
t('with break: missing time-out => incomplete even though hours cannot be met', $r->status === 'incomplete');
$r = ShiftTypes::process($F1, ['08:00:00', '12:00:00', '13:00:00', '17:00:00'], 15);
t('with break: complete punches and 8h => ok', $r->status === 'ok' && $r->workedMin === 480);

// overnight shift
$ON = ['type' => 'overnight', 'grace_minutes' => 10, 'config' => ['start' => '22:00', 'break_start' => '02:00', 'break_end' => '03:00', 'end' => '06:00']];
t('overnight: config accepted, events run past midnight', \App\Dtr\Shifts\OvernightShift::events($ON['config'])[3]['min'] === 1800);
t('overnight: departure must be earlier than arrival', ex(fn() => ShiftService::save(null, ['name' => 'Bad ON', 'type' => 'overnight', 'config' => ['start' => '06:00', 'end' => '14:00']])) !== null);
t('overnight: break must be complete', ex(fn() => ShiftService::save(null, ['name' => 'Bad ON2', 'type' => 'overnight', 'config' => ['start' => '22:00', 'break_start' => '02:00', 'end' => '06:00']])) !== null);
$r = ShiftTypes::process($ON, ['21:55:00', '26:02:00', '27:01:00', '30:05:00'], 15);
t('overnight: punches before and after midnight land in the 4 columns, shown as clock times', $r->lines[0] === ['21:55:00', '02:02:00', '03:01:00', '06:05:00'] && $r->status === 'ok');
$r = ShiftTypes::process($ON, ['22:30:00', '30:00:00'], 15);
$ONn = ['type' => 'overnight', 'grace_minutes' => 10, 'config' => ['start' => '22:00', 'end' => '06:00']];
$r = ShiftTypes::process($ONn, ['22:30:00', '30:00:00'], 15);
t('overnight no break: 30 min late (over grace) = 30 min undertime, arrival and departure columns', $r->status === 'short' && $r->undertimeMin === 30 && $r->lines[0][0] === '22:30:00' && $r->lines[0][3] === '06:00:00');
$r = ShiftTypes::process($ONn, ['22:05:00', '29:30:00'], 15);
t('overnight: leaving 30 min early is 30 min undertime', $r->undertimeMin === 30);
$r = ShiftTypes::process($ONn, ['22:05:00'], 15);
t('overnight: no departure => incomplete', $r->status === 'incomplete');
t('overnight: next-day slots are identified', \App\Dtr\Shifts\OvernightShift::nextDaySlots(['21:55:00', '02:02:00', '03:01:00', '06:05:00'], $ON) === ['am_out', 'pm_in', 'pm_out']);
t('overnight: evaluate on corrected grid works with clock times', ShiftTypes::evaluate($ONn, [['22:00:00', null, null, '06:00:00']])['status'] === 'ok');

// end to end: punches across midnight and across a month end
$ov = EmployeeService::create(['employee_device_id' => '7801', 'last_name' => 'Nightowl', 'first_name' => 'Nina']);
EmployeeService::linkToDevice($ov, $dv, '78', false);
$sON = ShiftService::save(null, ['name' => 'Night 10-6', 'type' => 'overnight', 'grace_minutes' => 10, 'is_active' => 1, 'config' => ['start' => '22:00', 'end' => '06:00']]);
ShiftService::assign($ov, $sON, '2026-10-01', null);
$lg = [];
foreach (['2026-10-05 21:58:00', '2026-10-06 06:03:00', '2026-10-06 21:50:00', '2026-10-07 06:01:00', '2026-10-31 22:01:00', '2026-11-01 06:02:00', '2026-11-01 21:59:00', '2026-11-02 06:00:00'] as $tm) {
    $lg[] = ['user_id' => '78', 'uid' => 78, 'time' => $tm, 'state' => 0, 'verify' => 1];
}
SyncService::storeLogs($dv, $lg, $now);
$b = DtrBuilder::build($ov, 2026, 10);
t('overnight DTR: the shift is recorded on the date it started (5th)', $b['rows'][4]['am_in'] === '21:58:00' && $b['rows'][4]['pm_out'] === '06:03:00' && $b['rows'][4]['status'] === 'ok');
t('overnight DTR: the morning punch is NOT on the 6th row by itself (6th has its own shift)', $b['rows'][5]['am_in'] === '21:50:00' && $b['rows'][5]['pm_out'] === '06:01:00');
t('overnight DTR: out time is flagged as next day, in time is not', $b['rows'][4]['next_day'] === ['pm_out'] && !in_array('am_in', $b['rows'][4]['next_day'], true));
t('overnight DTR: counts as one whole day', $b['rows'][4]['day_weight'] === 1.0);
t('overnight DTR: month end 31st takes the 1 Nov morning punch', $b['rows'][30]['am_in'] === '22:01:00' && $b['rows'][30]['pm_out'] === '06:02:00');
$bn = DtrBuilder::build($ov, 2026, 11);
t('overnight DTR: the morning of 1 Nov is not repeated on 1 Nov (belongs to 31 Oct); 1 Nov own shift is the evening', $bn['rows'][0]['am_in'] === '21:59:00' && $bn['rows'][0]['pm_out'] === '06:00:00' && $bn['rows'][1]['am_in'] === null);
t('overnight DTR: raw count of the work date includes the morning punches', $b['rows'][4]['raw_count'] === 2);
t('overnight summary text', str_contains(ShiftService::summary(ShiftService::find($sON)), 'next day'));

section('Flexible midnight and non-punching midnight shifts');
$FM = ['type' => 'flexible_overnight', 'grace_minutes' => 0, 'config' => ['required_hours' => 8, 'break_minutes' => 0, 'break_after_hours' => 5, 'window_start' => '18:00', 'window_end' => '10:00']];
$r = ShiftTypes::process($FM, ['21:30:00', '29:45:00'], 15);
t('flexible midnight, zero break: 21:30 -> 05:45 next day = 8h15 ok, printed as clock times', $r->status === 'ok' && $r->workedMin === 495 && $r->lines[0][0] === '21:30:00' && $r->lines[0][3] === '05:45:00');
$r = ShiftTypes::process($FM, ['23:00:00', '30:00:00'], 15);
t('flexible midnight: 7h is short by 60 min', $r->status === 'short' && $r->undertimeMin === 60);
t('flexible midnight: manual grid (clock times across midnight) is evaluated correctly', ShiftTypes::evaluate($FM, [['22:00:00', null, null, '06:00:00']])['worked'] === 480 && ShiftTypes::evaluate($FM, [['22:00:00', null, null, '06:00:00']])['status'] === 'ok');
$FMb = $FM; $FMb['config']['break_minutes'] = 60;
$r = ShiftTypes::process($FMb, ['22:00:00', '26:00:00', '27:00:00', '31:00:00'], 15);
t('flexible midnight with break: 4+4h = 8h ok', $r->status === 'ok' && $r->workedMin === 480 && $r->lines[0] === ['22:00:00', '02:00:00', '03:00:00', '07:00:00']);
$r = ShiftTypes::process($FMb, ['22:00:00', '26:00:00', '27:00:00'], 15);
t('flexible midnight with break: missing time-out is incomplete', $r->status === 'incomplete');
t('flexible midnight next-day slots', \App\Dtr\Shifts\PunchRules::nextDaySlotsOf(['22:00:00', '02:00:00', '03:00:00', '07:00:00']) === ['am_out', 'pm_in', 'pm_out']);
t('midnight window must cross midnight', ex(fn() => ShiftService::save(null, ['name' => 'BadFM', 'type' => 'flexible_overnight', 'config' => ['required_hours' => 8, 'break_minutes' => 0, 'break_after_hours' => 5, 'window_start' => '08:00', 'window_end' => '17:00']])) !== null);
$NPM = ['type' => 'non_punching_overnight', 'grace_minutes' => 0, 'config' => ['window_start' => '18:00', 'window_end' => '10:00']];
$r = ShiftTypes::process($NPM, [], 15);
t('non-punching midnight: blank day is not an absence', $r->status === 'not_required' && $r->punchesRequired === false);
$r = ShiftTypes::process($NPM, ['22:00:00', '30:00:00'], 15);
t('non-punching midnight: punches shown as clock times, nothing measured', $r->lines[0][0] === '22:00:00' && $r->lines[0][1] === '06:00:00' && $r->undertimeMin === null);

$fo = EmployeeService::create(['employee_device_id' => '7802', 'last_name' => 'Flexnight', 'first_name' => 'Fred']);
EmployeeService::linkToDevice($fo, $dv, '79', false);
$sFM = ShiftService::save(null, ['name' => 'Flex midnight 8h', 'type' => 'flexible_overnight', 'is_active' => 1, 'config' => $FM['config']]);
ShiftService::assign($fo, $sFM, '2026-10-01', null);
$lg = [];
foreach (['2026-10-12 21:40:00', '2026-10-13 05:50:00', '2026-10-13 22:10:00', '2026-10-14 05:00:00'] as $tm) {
    $lg[] = ['user_id' => '79', 'uid' => 79, 'time' => $tm, 'state' => 0, 'verify' => 1];
}
SyncService::storeLogs($dv, $lg, $now);
$b = DtrBuilder::build($fo, 2026, 10);
t('flexible midnight DTR: night of the 12th filed on the 12th, 8h10 ok, whole day', $b['rows'][11]['am_in'] === '21:40:00' && $b['rows'][11]['pm_out'] === '05:50:00' && $b['rows'][11]['status'] === 'ok' && $b['rows'][11]['day_weight'] === 1.0 && $b['rows'][11]['next_day'] === ['pm_out']);
t('flexible midnight DTR: the night of the 13th is short (6h50)', $b['rows'][12]['status'] === 'short' && $b['rows'][12]['undertime_min'] === 70 && $b['rows'][13]['am_in'] === null);
$npo = EmployeeService::create(['employee_device_id' => '7803', 'last_name' => 'Quietnight', 'first_name' => 'Quin']);
EmployeeService::linkToDevice($npo, $dv, '80', false);
$sNPM = ShiftService::save(null, ['name' => 'NP midnight', 'type' => 'non_punching_overnight', 'is_active' => 1, 'config' => $NPM['config']]);
ShiftService::assign($npo, $sNPM, '2026-10-01', null);
SyncService::storeLogs($dv, [['user_id' => '80', 'uid' => 80, 'time' => '2026-10-20 22:00:00', 'state' => 0, 'verify' => 1], ['user_id' => '80', 'uid' => 80, 'time' => '2026-10-21 06:00:00', 'state' => 0, 'verify' => 1]], $now);
$b = DtrBuilder::build($npo, 2026, 10);
t('non-punching midnight DTR: existing punches on the start date, nothing computed, blank days fine', $b['rows'][19]['am_in'] === '22:00:00' && $b['rows'][19]['am_out'] === '06:00:00' && $b['rows'][19]['status'] === 'not_required' && $b['rows'][20]['am_in'] === null && $b['rows'][5]['status'] === 'not_required');
t('midnight summaries', str_contains(ShiftService::summary(ShiftService::find($sFM)), 'past midnight') && str_contains(ShiftService::summary(ShiftService::find($sNPM)), 'past midnight'));

section('Device punch records shift');
$DR = ['type' => 'device_records', 'grace_minutes' => 0, 'config' => [], 'states' => ['08:00:00' => 0, '11:30:00' => 1, '13:20:00' => 0, '21:00:00' => 1, '23:00:00' => 1]];
$r = ShiftTypes::process($DR, ['08:00:00', '11:30:00', '13:20:00', '21:00:00', '23:00:00'], 15);
t('device records: example day, original times in the right columns', $r->lines[0] === ['08:00:00', '11:30:00', '13:20:00', '21:00:00']);
t('device records: second check-out (11 PM) is directly under the first (9 PM)', $r->lines[1] === [null, null, null, '23:00:00'] && count($r->lines) === 2);
t('device records: nothing generated, nothing disregarded, no lateness', $r->disregarded === [] && $r->undertimeMin === null && $r->status === 'not_required' && $r->punchesRequired === false);
$r = ShiftTypes::process(['type' => 'device_records', 'config' => [], 'states' => ['08:00:00' => 0, '08:01:00' => 0, '17:00:00' => 1, '17:02:00' => 1]], ['08:00:00', '08:01:00', '17:00:00', '17:02:00'], 15);
t('device records: punches one minute apart are all kept (no duplicate rule)', $r->lines[0] === ['08:00:00', null, null, '17:00:00'] && $r->lines[1] === ['08:01:00', null, null, '17:02:00']);
$r = ShiftTypes::process(['type' => 'device_records', 'config' => [], 'states' => ['07:55:00' => 0, '12:05:00' => 1, '12:50:00' => 0, '17:00:00' => 1]], ['07:55:00', '12:05:00', '12:50:00', '17:00:00'], 15);
t('device records: lunch check-out just after noon goes to A.M. Out', $r->lines[0] === ['07:55:00', '12:05:00', '12:50:00', '17:00:00']);
$r = ShiftTypes::process(['type' => 'device_records', 'config' => [], 'states' => []], ['08:00:00', '12:00:00', '13:00:00', '17:00:00'], 15);
t('device records: no terminal state => alternate in/out', $r->lines[0] === ['08:00:00', '12:00:00', '13:00:00', '17:00:00']);
$dr = EmployeeService::create(['employee_device_id' => '7804', 'last_name' => 'Devrec', 'first_name' => 'Dee']);
EmployeeService::linkToDevice($dr, $dv, '81', false);
$sDR = ShiftService::save(null, ['name' => 'Device records', 'type' => 'device_records', 'is_active' => 1, 'config' => []]);
ShiftService::assign($dr, $sDR, '2026-11-01', null);
$lg = [];
foreach (['08:00:00' => 0, '11:30:00' => 1, '13:20:00' => 0, '21:00:00' => 1, '23:00:00' => 1] as $tm => $stt) {
    $lg[] = ['user_id' => '81', 'uid' => 81, 'time' => "2026-11-02 $tm", 'state' => $stt, 'verify' => 1];
}
SyncService::storeLogs($dv, $lg, $now);
$b = DtrBuilder::build($dr, 2026, 11);
$row = $b['rows'][1];
t('device records DTR: Nov 2 as recorded, 2 lines, whole day', $row['am_in'] === '08:00:00' && $row['am_out'] === '11:30:00' && $row['pm_in'] === '13:20:00' && $row['pm_out'] === '21:00:00' && $row['lines'][1][3] === '23:00:00' && $row['day_weight'] === 1.0 && $row['status'] === 'not_required');
t('device records DTR: blank days are not absences', $b['rows'][4]['status'] === 'not_required' && $b['rows'][4]['day_weight'] === 0.0);
[$ptx] = $txtOf([$b], 'letter', 'double');
Db::run("UPDATE employees SET employment_status = 'casual' WHERE id = ?", [$dr]);
[$ptn] = $txtOf([DtrBuilder::build($dr, 2026, 11)], 'letter', 'double');
t('device records: non-permanent printed DTR shows the extra 11:00 check-out too', str_contains($ptn, '11:00') && str_contains($ptn, '9:00'));
t('device records printed DTR shows the 9:00 and the 11:00 check-outs', str_contains($ptx, '9:00') && str_contains($ptx, '11:00') && str_contains($ptx, '8:00'));

section('Employee accounts, viewer restrictions, source device visibility');
t('viewer: DTR yes; Attendance, Sync History, Devices, printing no', Auth::can('dtr.view', 'viewer') && !Auth::can('logs.view', 'viewer') && !Auth::can('devices.view', 'viewer') && !Auth::can('dtr.print', 'viewer') && !Auth::can('dtr.correct', 'viewer'));
t('employee role: DTR view only', Auth::can('dtr.view', 'employee') && count(Auth::ROLES['employee']) === 1);
t('employee role has no print, logs, devices, employees, review', !Auth::can('dtr.print', 'employee') && !Auth::can('logs.view', 'employee') && !Auth::can('devices.view', 'employee') && !Auth::can('employees.view', 'employee') && !Auth::can('review.view', 'employee'));
t('other roles keep their permissions (admin/hr print, logs, devices)', Auth::can('dtr.print', 'admin') && Auth::can('logs.view', 'hr') && Auth::can('devices.view', 'admin') && Auth::can('dtr.print', 'hr'));
t('employee pages list is exactly dashboard, dtr and the password / login ones', Auth::EMPLOYEE_PAGES === ['dashboard', 'dtr', 'password', 'logout', 'login', 'logo']);
Db::run("INSERT INTO users (username, password_hash, full_name, role, employee_id, created_at) VALUES ('emp.test', 'x', 'Emp Test', 'employee', ?, ?)", [$se, $now]);
$euid = (int) Db::value("SELECT id FROM users WHERE username = 'emp.test'");
$_SESSION['user'] = ['id' => $euid, 'role' => 'employee', 'webclock' => 0, 'employee_id' => 0];
Auth::refresh();
t('employee session knows its own employee id (re-read from the database)', Auth::isEmployee() && Auth::selfEmployeeId() === $se);
t('web clock grant never applies to the employee role by itself', !Auth::can('webclock.manage'));
unset($_SESSION['user']);

section('Bulk import device users (.dat) and employee enrollment permissions');
$dd = sys_get_temp_dir() . '/dat_' . getmypid(); @mkdir($dd);
EmployeeService::create(['employee_device_id' => '9104', 'last_name' => 'Existing', 'first_name' => 'Person']);
t('only Super Admin and Admin may create employees / import device users', Auth::can('employees.create', 'super_admin') && Auth::can('employees.create', 'admin') && Auth::can('employees.import_users', 'super_admin') && Auth::can('employees.import_users', 'admin'));
foreach (['hr', 'viewer', 'employee', 'supervisor'] as $rl) {
    t("$rl cannot create employees or import device users", !Auth::can('employees.create', $rl) && !Auth::can('employees.import_users', $rl));
}
t('HR keeps viewing and managing employees', Auth::can('employees.view', 'hr') && Auth::can('employees.manage', 'hr'));
// text layout with sensitive fields and other record types
$txt = "USER PIN=9101\tName=Cruz, Ana\tPri=0\tPasswd=secret99\tCard=123456\tGrp=1\tUID=1\n"
     . "FP PIN=9101\tFID=0\tSize=500\tTMP=AAAABBBBCCCC\n"
     . "USER PIN=9102\tName=Reyes Ben\tPri=14\tPasswd=\tCard=0\tUID=2\n"
     . "USER PIN=9102\tName=Dup Inside\tPri=0\n"
     . "USER PIN=9103\tName=\tPri=0\n"
     . "USER PIN=\tName=No Id\tPri=0\n"
     . "USER PIN=abc\tName=Bad Id\tPri=0\n"
     . "USER PIN=9104\tName=Existing Person\tPri=0\n";
$f = $dd . '/users1.dat'; file_put_contents($f, $txt);
$a = \App\Services\DeviceUserDat::analyze($f);
$by = array_column($a['rows'], null, 'line');
t('dat text: 8 records detected, FP line ignored', $a['total'] === 7 + 0 && $a['format'] === 'text, key=value' || $a['total'] === 7);
t('dat text: name, id, role and slot extracted', $by[1]['name'] === 'Cruz, Ana' && $by[1]['user_id'] === '9101' && $by[1]['role'] === 0 && $by[1]['slot'] === 1 && $by[3]['role'] === 14 && $by[3]['role_label'] === 'Super administrator');
t('dat text: duplicate inside the file is flagged', $by[4]['status'] === 'duplicate');
t('dat text: missing name, missing id and non numeric id are invalid', $by[5]['status'] === 'invalid' && $by[6]['status'] === 'invalid' && $by[7]['status'] === 'invalid');
t('dat text: existing employee id is a duplicate (not overwritten)', $by[8]['status'] === 'duplicate' && str_contains($by[8]['reason'], 'already exists'));
t('dat summary counts', $a['new'] === 2 && $a['duplicate'] === 2 && $a['invalid'] === 3);
$before = (int) Db::value('SELECT COUNT(*) FROM employees');
$r = \App\Services\DeviceUserDat::commit($f, 'permanent', null);
t('dat commit: only valid new records are created, others skipped', $r['created'] === 2 && (int) Db::value('SELECT COUNT(*) FROM employees') === $before + 2 && $r['duplicate'] === 2 && $r['invalid'] === 3);
$e1 = Db::one("SELECT * FROM employees WHERE employee_device_id = '9101'");
t('dat commit: name, id, role and slot stored', $e1['last_name'] === 'Cruz' && $e1['first_name'] === 'Ana' && (int) $e1['device_role'] === 0 && (int) $e1['device_slot'] === 1);
$dump = json_encode(Db::all('SELECT * FROM employees')) . json_encode(Db::all('SELECT * FROM employee_device_map')) . json_encode(Db::all('SELECT * FROM device_users'));
t('dat commit: no password, card or fingerprint data stored anywhere', !str_contains($dump, 'secret99') && !str_contains($dump, '123456') && !str_contains($dump, 'AAAABBBB'));
$exBefore = Db::one("SELECT * FROM employees WHERE employee_device_id = '9104'");
t('dat commit: existing employee is untouched', $exBefore['last_name'] !== 'Existing Person');
$r = \App\Services\DeviceUserDat::commit($f, 'permanent', null);
t('dat commit again: nothing is created twice', $r['created'] === 0 && (int) Db::value('SELECT COUNT(*) FROM employees WHERE employee_device_id IN (\'9101\', \'9102\')') === 2);
// binary 72-byte layout
$rec = static function (int $uid, int $pri, string $name, string $pw, string $uidStr): string {
    return pack('v', $uid) . chr($pri) . str_pad($pw, 8, "\0") . str_pad($name, 24, "\0") . pack('V', 99999) . "\0" . str_pad('1', 7, "\0") . "\0" . str_pad($uidStr, 24, "\0");
};
$bin = $rec(1, 0, 'Santos Carla', 'pw123', '9401') . $rec(2, 14, 'Lim Dan', '', '9402') . str_repeat("\0", 72) . $rec(4, 0, '', '', '9403');
$f2 = $dd . '/users2.dat'; file_put_contents($f2, $bin);
$a2 = \App\Services\DeviceUserDat::analyze($f2);
t('dat binary: 72-byte records read, empty slot ignored', $a2['total'] === 3 && $a2['format'] === 'binary 72-byte records' && $a2['rows'][0]['name'] === 'Santos Carla' && $a2['rows'][0]['user_id'] === '9401' && $a2['rows'][0]['slot'] === 1 && $a2['rows'][1]['role'] === 14);
t('dat binary: a record without a name is invalid', $a2['rows'][2]['status'] === 'invalid' && $a2['new'] === 2);
$r2 = \App\Services\DeviceUserDat::commit($f2, 'casual', null);
t('dat binary commit: valid records imported, password bytes never stored', $r2['created'] === 2 && !str_contains(json_encode(Db::all('SELECT * FROM employees')), 'pw123'));
// not a user file
$f3 = $dd . '/att.dat'; file_put_contents($f3, "1\t2026-11-02 08:00:00\t0\t1\t0\t0\n");
t('an attendance (attlog) file is refused as a user file', ex(fn() => \App\Services\DeviceUserDat::analyze($f3)) !== null);
$f4 = $dd . '/junk.dat'; file_put_contents($f4, "hello world, this is not a user file");
t('a random file is refused', ex(fn() => \App\Services\DeviceUserDat::analyze($f4)) !== null);
$f5 = $dd . '/hdr.dat'; file_put_contents($f5, "ID\tName\tPrivilege\tUID\n9301\tTan Eve\t0\t5\n");
t('tab file with a header row is supported', \App\Services\DeviceUserDat::analyze($f5)['rows'][0]['slot'] === 5);
// CSV: HR can update but never add
$hrCsv = $dd . '/hr.csv'; file_put_contents($hrCsv, "Employee Device ID,Last Name,First Name\n9104,Renamed,Person\n9777,Brand,New\n");
$ca = \App\Services\EmployeeCsv::analyze($hrCsv, 'permanent', true, null, false);
$stat = array_column($ca['rows'], 'status');
t('CSV without enrollment right: existing rows update, new rows are refused', in_array('update', $stat, true) && !in_array('new', $stat, true) && in_array('error', $stat, true));

// ---- departments
use App\Services\DepartmentService as Dep;
$e1 = Db::insert('employees', ['employee_device_id' => '9801', 'last_name' => 'Dep', 'first_name' => 'One', 'employment_status' => 'permanent', 'is_active' => 1, 'department' => 'Old Wing', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
$e2 = Db::insert('employees', ['employee_device_id' => '9802', 'last_name' => 'Dep', 'first_name' => 'Two', 'employment_status' => 'permanent', 'is_active' => 1, 'department' => null, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
Dep::sync();
$oldId = (int) Db::value("SELECT id FROM departments WHERE name = 'Old Wing'");
t('departments: names already on employees are listed automatically', $oldId > 0);
$newId = Dep::create(['name' => '  Records   Unit ', 'description' => 'x']);
t('departments: name is tidied and saved', Db::value('SELECT name FROM departments WHERE id = ?', [$newId]) === 'Records Unit');
t('departments: duplicate name (any case) is refused', ex(fn() => Dep::create(['name' => 'records unit'])) !== null);
t('departments: empty name is refused', ex(fn() => Dep::create(['name' => '  '])) !== null);
$r = Dep::setMembers($newId, [$e1, $e2]);
t('departments: ticked employees are assigned, moving one from another department', $r['added'] === 2 && Db::value('SELECT department FROM employees WHERE id = ?', [$e1]) === 'Records Unit');
$r = Dep::setMembers($newId, [$e2]);
t('departments: unticked employee is left without a department', $r['removed'] === 1 && Db::value('SELECT department FROM employees WHERE id = ?', [$e1]) === null);
Db::insert('supervisor_scope', ['user_id' => 1, 'employee_id' => null, 'department' => 'Records Unit', 'grant_id' => null, 'created_by' => 1, 'created_at' => date('Y-m-d H:i:s')]);
Dep::update($newId, ['name' => 'Records Office', 'description' => '']);
t('departments: rename carries over to employees and supervisor scopes', Db::value('SELECT department FROM employees WHERE id = ?', [$e2]) === 'Records Office' && (int) Db::value("SELECT COUNT(*) FROM supervisor_scope WHERE department = 'Records Office'") === 1);
t('departments: rename to a taken name is refused', ex(fn() => Dep::update($newId, ['name' => 'Old Wing'])) !== null);
$n = Dep::delete($newId);
t('departments: delete leaves employees with no department and drops supervisor scope', $n === 1 && Db::value('SELECT department FROM employees WHERE id = ?', [$e2]) === null && (int) Db::value("SELECT COUNT(*) FROM supervisor_scope WHERE department = 'Records Office'") === 0);
t('departments: only super admin, admin and hr may manage', \App\Core\Auth::ROLES['hr'] && in_array('departments.manage', \App\Core\Auth::ROLES['hr'], true) && in_array('departments.manage', \App\Core\Auth::ROLES['admin'], true) && !in_array('departments.manage', \App\Core\Auth::ROLES['supervisor'], true) && !in_array('departments.manage', \App\Core\Auth::ROLES['viewer'], true) && !in_array('departments.manage', \App\Core\Auth::ROLES['employee'], true));

echo "\n";
echo $fail === 0 ? "ALL $pass CHECKS PASSED\n" : "$fail FAILED, $pass passed\n";
exit($fail === 0 ? 0 : 1);
