<?php
declare(strict_types=1);
/**
 * Protocol SIMULATOR of a ZKTeco terminal (TCP) used by the automated tests. It is NOT a real device and only
 * proves that ZkClient and the simulator agree with each other. Always confirm against the real WL20 / K30.
 *
 * php tests/fake_zk_server.php <port> <mode> <commkey> <extra_logs.json>
 *   mode: modern  (72-byte users, 40-byte attendance records, buffered download)
 *         legacy  (28-byte users,  8-byte attendance records, direct download, older firmware)
 *         direct  (72/40 byte records but PREPARE_BUFFER refused -> client must fall back to direct download)
 */
require_once __DIR__ . '/../src/bootstrap.php';

use App\Device\ZkClient as Z;

[$script, $port, $mode, $commKey, $extraFile] = $argv + [null, 14370, 'modern', '0', ''];
$commKey = (int) $commKey;

$users = [
    1 => ['uid' => 1, 'user_id' => '101', 'name' => 'Juan Dela Cruz', 'priv' => 0],
    2 => ['uid' => 2, 'user_id' => '102', 'name' => 'Maria Santos', 'priv' => 0],
    3 => ['uid' => 3, 'user_id' => '103', 'name' => 'Pedro Pena', 'priv' => 14, 'pass' => '4321', 'card' => 123456, 'grp' => '2'],   // an administrator
];
$base = [];
foreach (['2026-09-01', '2026-09-02', '2026-09-03'] as $d) {
    foreach (['101', '102'] as $u) {
        foreach (['07:45:10', '12:00:05', '12:55:30', '17:10:00'] as $t) {
            $base[] = [$u, "$d $t", 0];     // every punch labelled "check-in" (state 0) on purpose
        }
    }
}

$srv = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
if (!$srv) {
    fwrite(STDERR, "listen failed: $errstr\n");
    exit(1);
}
fwrite(STDOUT, "READY\n");
fflush(STDOUT);

function frame(int $cmd, int $session, int $reply, string $data = ''): string
{
    $hdr = pack('vvvv', $cmd, 0, $session, $reply);
    $ck = Z::checksum($hdr . $data);
    $pkt = pack('vvvv', $cmd, $ck, $session, $reply) . $data;
    return pack('vvV', 0x5050, 0x7d82, strlen($pkt)) . $pkt;
}

function logsNow(array $base, string $extraFile): array
{
    $l = $base;
    if ($extraFile !== '' && is_file($extraFile)) {
        foreach (json_decode((string) file_get_contents($extraFile), true) ?: [] as $e) {
            $l[] = [$e[0], $e[1], $e[2] ?? 0];
        }
    }
    return $l;
}

function userTable(array $users, string $mode): string
{
    $b = '';
    foreach ($users as $u) {
        $b .= $mode === 'legacy'
            ? pack('vca5a8VxcvV', $u['uid'], $u['priv'], $u['pass'] ?? '', substr($u['name'], 0, 8), $u['card'] ?? 0, (int) ($u['grp'] ?? 0), 0, (int) $u['user_id'])
            : pack('vca8a24Vxa7xa24', $u['uid'], $u['priv'], $u['pass'] ?? '', $u['name'], $u['card'] ?? 0, $u['grp'] ?? '1', $u['user_id']);
    }
    return pack('V', strlen($b)) . $b;
}

function attTable(array $logs, array $users, string $mode): string
{
    $b = '';
    foreach ($logs as [$uid, $time, $state]) {
        $slot = 0;
        foreach ($users as $u) {
            if ($u['user_id'] === $uid) {
                $slot = $u['uid'];
            }
        }
        $t = Z::encodeTime($time);
        $b .= $mode === 'legacy'
            ? pack('vcVc', $slot, 1, $t, $state)
            : pack('va24cVc', $slot, $uid, 1, $t, $state) . str_repeat("\0", 8);
    }
    return pack('V', strlen($b)) . $b;
}

while (true) {
    $c = @stream_socket_accept($srv, 60);
    if (!$c) {
        continue;
    }
    stream_set_timeout($c, 5);
    $session = 4242;
    $authed = $commKey === 0;
    $stash = '';
    while (true) {
        $h = '';
        while (strlen($h) < 8) {
            $x = fread($c, 8 - strlen($h));
            if ($x === false || $x === '') {
                break 2;
            }
            $h .= $x;
        }
        $len = unpack('V', substr($h, 4, 4))[1];
        $p = '';
        while (strlen($p) < $len) {
            $x = fread($c, $len - strlen($p));
            if ($x === false || $x === '') {
                break 2;
            }
            $p .= $x;
        }
        $m = unpack('vcmd/vck/vsess/vreply', $p);
        $cmd = $m['cmd'];
        $data = substr($p, 8);
        $reply = $m['reply'];
        $ok = static fn(string $d = '') => frame(Z::ACK_OK, $session, $reply, $d);

        if ($cmd === Z::CMD_CONNECT) {
            fwrite($c, $authed ? $ok() : frame(Z::ACK_UNAUTH, $session, $reply));
            continue;
        }
        if ($cmd === Z::CMD_AUTH) {
            if ($data === Z::makeCommKey($commKey, $session)) {
                $authed = true;
                fwrite($c, $ok());
            } else {
                fwrite($c, frame(Z::ACK_UNAUTH, $session, $reply));
            }
            continue;
        }
        if (!$authed) {
            fwrite($c, frame(Z::ACK_UNAUTH, $session, $reply));
            continue;
        }
        $logs = logsNow($base, $extraFile);
        switch ($cmd) {
            case Z::CMD_EXIT:
                fwrite($c, $ok());
                break 2;
            case Z::CMD_GET_FREE_SIZES:
                $f = array_fill(0, 20, 0);
                $f[4] = count($users);
                $f[8] = count($logs);
                fwrite($c, $ok(pack('V20', ...$f)));
                break;
            case Z::CMD_OPTIONS_RRQ:
                $k = rtrim($data, "\0");
                $v = ['~SerialNumber' => 'SIM0001234', '~Platform' => 'ZEM560_TFT', '~DeviceName' => $mode === 'legacy' ? 'K30' : 'WL20'][$k] ?? '';
                fwrite($c, $ok("$k=$v\0"));
                break;
            case Z::CMD_VERSION:
                fwrite($c, $ok("Ver 6.60 Simulated\0"));
                break;
            case Z::CMD_GET_TIME:
                fwrite($c, $ok(pack('V', Z::encodeTime('2026-10-29 08:00:00'))));
                break;
            case Z::CMD_PREPARE_BUFFER:
                if ($mode === 'direct' || $mode === 'legacy') {
                    fwrite($c, frame(Z::ACK_ERROR, $session, $reply));
                    break;
                }
                $w = unpack('cflag/vcmd', $data);
                $stash = $w['cmd'] === Z::CMD_ATTLOG_RRQ ? attTable($logs, $users, $mode) : userTable($users, $mode);
                fwrite($c, $ok(pack('cV', 1, strlen($stash))));
                break;
            case Z::CMD_READ_BUFFER:
                $r = unpack('Vstart/Vsize', $data);
                $chunk = substr($stash, $r['start'], $r['size']);
                $half = intdiv(strlen($chunk), 2);
                fwrite($c, frame(Z::CMD_PREPARE_DATA, $session, $reply, pack('V', strlen($chunk))));
                fwrite($c, frame(Z::CMD_DATA, $session, $reply, substr($chunk, 0, $half)));
                fwrite($c, frame(Z::CMD_DATA, $session, $reply, substr($chunk, $half)));
                fwrite($c, $ok());
                break;
            case Z::CMD_ATTLOG_RRQ:
            case Z::CMD_USERTEMP_RRQ:
                $t = $cmd === Z::CMD_ATTLOG_RRQ ? attTable($logs, $users, $mode) : userTable($users, $mode);
                fwrite($c, frame(Z::CMD_PREPARE_DATA, $session, $reply, pack('V', strlen($t))));
                foreach (str_split($t, 1000) as $part) {
                    fwrite($c, frame(Z::CMD_DATA, $session, $reply, $part));
                }
                fwrite($c, $ok());
                break;
            case Z::CMD_USER_WRQ:
                if ($mode === 'legacy') {
                    $u = unpack('vuid/cpriv/a5pass/a8name/Vcard/x/cgrp/vtz/Vuid2', $data);
                    $uid2 = (string) $u['uid2'];
                } else {
                    $u = unpack('vuid/cpriv/a8pass/a24name/Vcard/x/a7grp/x/a24uid2', $data);
                    $uid2 = rtrim($u['uid2'], "\0");
                }
                if (count($users) >= 5 && !isset($users[$u['uid']])) {
                    fwrite($c, frame(Z::ACK_ERROR, $session, $reply));
                    break;
                }
                $users[$u['uid']] = ['uid' => $u['uid'], 'user_id' => $uid2, 'name' => rtrim($u['name'], "\0"), 'priv' => $u['priv'], 'pass' => rtrim($u['pass'], "\0"), 'card' => $u['card'], 'grp' => rtrim((string) $u['grp'], "\0")];
                fwrite($c, $ok());
                break;
            case Z::CMD_DELETE_USER:
                $uid = unpack('v', $data)[1];
                if (isset($users[$uid])) {
                    unset($users[$uid]);
                    fwrite($c, $ok());
                } else {
                    fwrite($c, frame(Z::ACK_ERROR, $session, $reply));
                }
                break;
            default:
                fwrite($c, $ok());   // ENABLE/DISABLE/FREE_DATA/REFRESH ...
        }
    }
    fclose($c);
}
