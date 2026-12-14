<?php
declare(strict_types=1);

namespace App\Device;

/**
 * Pure-PHP client for the ZKTeco "ZK" binary protocol (TCP or UDP, default port 4370), the protocol
 * spoken by the standalone attendance terminals in the ZKTeco/ZEM family, which includes the WL20 and K30.
 *
 * Based on the publicly documented protocol as implemented by the pyzk / ZKLib community libraries.
 * No PHP extension other than "sockets"-free stream functions is needed.
 *
 * IMPORTANT: firmware varies. This client auto-detects the record layouts (8/16/40-byte attendance
 * records, 28/72-byte user records) and falls back from "buffered" to "direct" downloads, but it has
 * been exercised in this repository only against a protocol simulator (tests/FakeZkServer.php).
 * Use the "Test connection" button on the Devices page against the real WL20 / K30 before going live.
 */
final class ZkClient
{
    public const CMD_CONNECT = 1000, CMD_EXIT = 1001, CMD_ENABLEDEVICE = 1002, CMD_DISABLEDEVICE = 1003;
    public const CMD_USER_WRQ = 8, CMD_USERTEMP_RRQ = 9, CMD_OPTIONS_RRQ = 11, CMD_ATTLOG_RRQ = 13;
    public const CMD_DELETE_USER = 18, CMD_GET_FREE_SIZES = 50, CMD_GET_TIME = 201;
    public const CMD_VERSION = 1100, CMD_AUTH = 1102, CMD_REFRESHDATA = 1013;
    public const CMD_PREPARE_DATA = 1500, CMD_DATA = 1501, CMD_FREE_DATA = 1502, CMD_PREPARE_BUFFER = 1503, CMD_READ_BUFFER = 1504;
    public const ACK_OK = 2000, ACK_ERROR = 2001, ACK_DATA = 2002, ACK_UNAUTH = 2005;
    public const FCT_USER = 5;

    /** @var resource|null */
    private $sock = null;
    private int $session = 0;
    private int $reply = 65534;
    private ?array $sizes = null;

    public function __construct(
        private readonly string $host,
        private readonly int $port = 4370,
        private readonly string $protocol = 'tcp',
        private readonly int $timeout = 10,
        private readonly int $commKey = 0,
    ) {
        $this->tcp = $this->protocol !== 'udp';
    }

    private readonly bool $tcp;

    // ------------------------------------------------------------------ connection

    public function connect(): void
    {
        if (!filter_var($this->host, FILTER_VALIDATE_IP) && !preg_match('/^[a-z0-9.-]+$/i', $this->host)) {
            throw new ZkException('Invalid device address.', 'connect');
        }
        $errno = 0;
        $errstr = '';
        $uri = ($this->tcp ? 'tcp' : 'udp') . "://{$this->host}:{$this->port}";
        $s = @stream_socket_client($uri, $errno, $errstr, $this->timeout);
        if (!$s) {
            throw new ZkException("Cannot reach {$this->host}:{$this->port} ({$errstr}). Check the IP address, that the device is powered on and on the same subnet, and that nothing blocks port {$this->port}.", 'connect');
        }
        stream_set_timeout($s, $this->timeout);
        $this->sock = $s;
        $this->session = 0;
        $this->reply = 65534;

        $r = $this->command(self::CMD_CONNECT);
        $this->session = $r['session'];
        if ($r['code'] === self::ACK_UNAUTH) {
            $r = $this->command(self::CMD_AUTH, self::makeCommKey($this->commKey, $this->session));
            if ($r['code'] !== self::ACK_OK) {
                $this->close();
                throw new ZkException('The device rejected the Comm Key (password). Set the same Comm Key that is configured on the device (Menu > Comm > Security).', 'auth');
            }
        } elseif ($r['code'] !== self::ACK_OK) {
            $this->close();
            throw new ZkException('The device refused the connection (reply code ' . $r['code'] . ').', 'connect');
        }
    }

    public function disconnect(): void
    {
        if ($this->sock) {
            try {
                $this->command(self::CMD_EXIT);
            } catch (\Throwable) {
            }
            $this->close();
        }
    }

    private function close(): void
    {
        if (is_resource($this->sock)) {
            fclose($this->sock);
        }
        $this->sock = null;
    }

    // ------------------------------------------------------------------ high-level API

    /** @return array{serial:?string,firmware:?string,platform:?string,device_name:?string,time:?string} */
    public function getInfo(): array
    {
        return [
            'serial'      => $this->option('~SerialNumber'),
            'firmware'    => $this->versionString(),
            'platform'    => $this->option('~Platform'),
            'device_name' => $this->option('~DeviceName'),
            'time'        => $this->getTime(),
        ];
    }

    public function getTime(): ?string
    {
        $r = $this->command(self::CMD_GET_TIME);
        if ($r['code'] !== self::ACK_OK || strlen($r['data']) < 4) {
            return null;
        }
        return self::decodeTime((int) unpack('V', $r['data'])[1]);
    }

    /** @return array{users:int,fingers:int,records:int} */
    public function getSizes(): array
    {
        if ($this->sizes !== null) {
            return $this->sizes;
        }
        $r = $this->command(self::CMD_GET_FREE_SIZES);
        $f = strlen($r['data']) >= 80 ? array_values(unpack('V20', substr($r['data'], 0, 80))) : [];
        return $this->sizes = [
            'users'   => (int) ($f[4] ?? 0),
            'fingers' => (int) ($f[6] ?? 0),
            'records' => (int) ($f[8] ?? 0),
        ];
    }

    public function disableDevice(): void
    {
        $this->command(self::CMD_DISABLEDEVICE, "\x00\x00");
    }

    public function enableDevice(): void
    {
        $this->command(self::CMD_ENABLEDEVICE);
    }

    /** @return list<array{uid:int,user_id:string,name:string,privilege:int,card:int,password:string,group:string,tz:int}> */
    public function getUsers(): array
    {
        $this->sizes = null;
        $count = $this->getSizes()['users'];
        if ($count === 0) {
            return [];
        }
        try {
            $raw = $this->readBuffered(self::CMD_USERTEMP_RRQ, self::FCT_USER);
        } catch (ZkException $e) {
            throw new ZkException('Could not read users: ' . $e->getMessage(), 'read_users', $e);
        }
        return self::parseUsers($raw, $count);
    }

    /** @return list<array{user_id:string,uid:int,time:string,state:int,verify:int}> */
    public function getAttendance(): array
    {
        $this->sizes = null;
        $count = $this->getSizes()['records'];
        if ($count === 0) {
            return [];
        }
        try {
            $raw = $this->readBuffered(self::CMD_ATTLOG_RRQ);
        } catch (ZkException $e) {
            throw new ZkException('Could not read attendance logs: ' . $e->getMessage(), 'read_logs', $e);
        }
        return self::parseAttendance($raw, $count);
    }

    /** Create or overwrite a user on the device. $uid is the internal slot number (1..N). */
    public function setUser(int $uid, string $userId, string $name, int $privilege = 0, string $password = '', int $card = 0, string $group = '1', int $tz = 0): void
    {
        if ($uid < 1 || $uid > 65535) {
            throw new ZkException('Invalid device slot number.', 'push_user');
        }
        if (!preg_match('/^\d{1,9}$/', $userId)) {
            throw new ZkException('Device user ID must be 1 to 9 digits.', 'push_user');
        }
        $userSize = $this->detectUserRecordSize();
        $name = self::asciiName($name);
        if ($userSize === 28) {
            $payload = pack('vca5a8VxcvV', $uid, $privilege, $password, substr($name, 0, 8), $card, (int) $group, $tz, (int) $userId);
        } else {
            $payload = pack('vca8a24Vxa7xa24', $uid, $privilege, $password, substr($name, 0, 24), $card, $group, $userId);
        }
        $r = $this->command(self::CMD_USER_WRQ, $payload);
        if ($r['code'] !== self::ACK_OK) {
            throw new ZkException('The device refused to save the user (it may be full, or the ID is in use by another slot).', 'push_user');
        }
        $this->command(self::CMD_REFRESHDATA);
    }

    public function deleteUser(int $uid): void
    {
        $r = $this->command(self::CMD_DELETE_USER, pack('v', $uid));
        if ($r['code'] !== self::ACK_OK) {
            throw new ZkException('The device refused to delete the user (slot not found?).', 'delete_user');
        }
        $this->command(self::CMD_REFRESHDATA);
    }

    // ------------------------------------------------------------------ parsing (public static => unit-testable)

    /** @return list<array{uid:int,user_id:string,name:string,privilege:int,card:int,password:string,group:string,tz:int}> */
    public static function parseUsers(string $raw, int $expected): array
    {
        $data = self::stripSizePrefix($raw);
        $len = strlen($data);
        if ($len === 0) {
            return [];
        }
        $size = self::pickRecordSize($len, $expected, [72, 28]);
        $out = [];
        for ($o = 0; $o + $size <= $len; $o += $size) {
            $rec = substr($data, $o, $size);
            if ($size === 72) {
                $u = unpack('vuid/cpriv/a8pass/a24name/Vcard/x/a7grp/x/a24uid2', $rec);
                $userId = self::cstr($u['uid2']);
            } else {
                $u = unpack('vuid/cpriv/a5pass/a8name/Vcard/x/cgrp/vtz/Vuid2', $rec);
                $userId = (string) $u['uid2'];
            }
            $uid = (int) $u['uid'];
            $out[] = [
                'uid'       => $uid,
                'user_id'   => $userId !== '' ? $userId : (string) $uid,
                'name'      => self::cstr($u['name']),
                'privilege' => (int) $u['priv'] & 0xFF,
                'card'      => (int) $u['card'],
                // raw fields, kept so an update can write the record back unchanged
                'password'  => (string) $u['pass'],
                'group'     => $size === 72 ? (string) $u['grp'] : (string) ((int) $u['grp']),
                'tz'        => $size === 72 ? 0 : (int) $u['tz'],
            ];
        }
        return $out;
    }

    /** @return list<array{user_id:string,uid:int,time:string,state:int,verify:int}> */
    public static function parseAttendance(string $raw, int $expected): array
    {
        $data = self::stripSizePrefix($raw);
        $len = strlen($data);
        if ($len === 0) {
            return [];
        }
        $size = self::pickRecordSize($len, $expected, [40, 16, 8]);
        $out = [];
        for ($o = 0; $o + $size <= $len; $o += $size) {
            $rec = substr($data, $o, $size);
            if ($size === 8) {
                $u = unpack('vuid/cverify/Vtime/cstate', $rec);
                $userId = (string) $u['uid'];
            } elseif ($size === 16) {
                $u = unpack('Vuid/Vtime/cverify/cstate', $rec);
                $userId = (string) $u['uid'];
            } else {
                $u = unpack('vuid/a24user/cverify/Vtime/cstate', $rec);
                $userId = self::cstr($u['user']);
                if ($userId === '') {
                    $userId = (string) $u['uid'];
                }
            }
            $time = self::decodeTime((int) $u['time']);
            if ($time === null) {
                continue; // corrupt / empty record
            }
            $out[] = ['user_id' => $userId, 'uid' => (int) $u['uid'], 'time' => $time, 'state' => (int) $u['state'] & 0xFF, 'verify' => (int) $u['verify'] & 0xFF];
        }
        return $out;
    }

    public static function decodeTime(int $t): ?string
    {
        $sec = $t % 60; $t = intdiv($t, 60);
        $min = $t % 60; $t = intdiv($t, 60);
        $hour = $t % 24; $t = intdiv($t, 24);
        $day = $t % 31 + 1; $t = intdiv($t, 31);
        $mon = $t % 12 + 1; $t = intdiv($t, 12);
        $year = $t + 2000;
        if (!checkdate($mon, $day, $year)) {
            return null;
        }
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $mon, $day, $hour, $min, $sec);
    }

    public static function encodeTime(string $datetime): int
    {
        $d = new \DateTimeImmutable($datetime);
        return (((int) $d->format('y')) * 12 * 31 + (((int) $d->format('n')) - 1) * 31 + ((int) $d->format('j')) - 1) * 86400
            + (((int) $d->format('G')) * 60 + (int) $d->format('i')) * 60 + (int) $d->format('s');
    }

    /** Comm Key hash used by CMD_AUTH (algorithm from the ZK protocol). */
    public static function makeCommKey(int $key, int $sessionId, int $ticks = 50): string
    {
        $k = 0;
        for ($i = 0; $i < 32; $i++) {
            $k = ($key & (1 << $i)) ? (($k << 1) | 1) : ($k << 1);
        }
        $k = ($k + $sessionId) & 0xFFFFFFFF;
        $b = array_values(unpack('C4', pack('V', $k)));
        $b = [$b[0] ^ ord('Z'), $b[1] ^ ord('K'), $b[2] ^ ord('S'), $b[3] ^ ord('O')];
        $h = array_values(unpack('v2', pack('C4', ...$b)));
        $b = array_values(unpack('C4', pack('v2', $h[1], $h[0])));
        $t = $ticks & 0xFF;
        return pack('C4', $b[0] ^ $t, $b[1] ^ $t, $t, $b[3] ^ $t);
    }

    // ------------------------------------------------------------------ protocol internals

    private function option(string $name): ?string
    {
        try {
            $r = $this->command(self::CMD_OPTIONS_RRQ, $name . "\x00");
        } catch (ZkException) {
            return null;
        }
        if ($r['code'] !== self::ACK_OK && $r['code'] !== self::ACK_DATA) {
            return null;
        }
        $s = self::cstr($r['data']);
        $pos = strpos($s, '=');
        return $pos === false ? ($s !== '' ? $s : null) : substr($s, $pos + 1);
    }

    private function versionString(): ?string
    {
        try {
            $r = $this->command(self::CMD_VERSION);
        } catch (ZkException) {
            return null;
        }
        $v = self::cstr($r['data']);
        return $v !== '' ? $v : null;
    }

    private function detectUserRecordSize(): int
    {
        $count = $this->getSizes()['users'];
        if ($count === 0) {
            return 72;
        }
        $raw = $this->readBuffered(self::CMD_USERTEMP_RRQ, self::FCT_USER);
        $len = strlen(self::stripSizePrefix($raw));
        return self::pickRecordSize($len, $count, [72, 28]);
    }

    /** Download a table: tries the buffered protocol (newer firmware) then the direct protocol (older firmware). */
    private function readBuffered(int $cmd, int $fct = 0): string
    {
        $maxChunk = $this->tcp ? 0xFFC0 : 16 * 1024;
        $r = $this->command(self::CMD_PREPARE_BUFFER, pack('cvVV', 1, $cmd, $fct, 0));
        if ($r['code'] === self::CMD_DATA) {
            return $this->collect($r, 0);
        }
        if ($r['code'] === self::ACK_OK && strlen($r['data']) >= 5) {
            $total = (int) unpack('V', substr($r['data'], 1, 4))[1];
            $buf = '';
            for ($start = 0; $start < $total; $start += $maxChunk) {
                $want = min($maxChunk, $total - $start);
                $buf .= $this->readChunk($start, $want);
            }
            $this->command(self::CMD_FREE_DATA);
            return $buf;
        }
        // direct mode (older firmware)
        $r = $this->command($cmd, $fct ? pack('cvVV', 1, $cmd, $fct, 0) : '');
        if ($r['code'] === self::ACK_ERROR || $r['code'] === self::ACK_UNAUTH) {
            throw new ZkException('The device refused the download request (reply ' . $r['code'] . ').', 'read');
        }
        $buf = $this->collect($r, 0);
        $this->command(self::CMD_FREE_DATA);
        return $buf;
    }

    private function readChunk(int $start, int $size): string
    {
        $last = null;
        for ($try = 0; $try < 3; $try++) {
            try {
                $r = $this->command(self::CMD_READ_BUFFER, pack('VV', $start, $size));
                $d = $this->collect($r, $size);
                if (strlen($d) >= $size) {
                    return substr($d, 0, $size);
                }
                $last = new ZkException('Short read from device.', 'read');
            } catch (ZkException $e) {
                $last = $e;
            }
        }
        throw $last ?? new ZkException('Chunk read failed.', 'read');
    }

    /** Given the first reply, gather the full payload (single DATA frame, or PREPARE_DATA + DATA... + ACK). */
    private function collect(array $first, int $expected): string
    {
        if ($first['code'] === self::CMD_DATA) {
            return $first['data'];
        }
        if ($first['code'] !== self::CMD_PREPARE_DATA) {
            if ($first['code'] === self::ACK_OK || $first['code'] === self::ACK_DATA) {
                return $first['data'];
            }
            throw new ZkException('Unexpected device reply ' . $first['code'] . ' while downloading.', 'read');
        }
        $size = (int) unpack('V', substr($first['data'], 0, 4))[1];
        $buf = '';
        $guard = 0;
        while (strlen($buf) < $size && $guard++ < 100000) {
            $f = $this->readFrame();
            if ($f['code'] === self::CMD_DATA) {
                $buf .= $f['data'];
            } elseif ($f['code'] === self::ACK_ERROR) {
                throw new ZkException('Device aborted the transfer.', 'read');
            } elseif (!$this->tcp && $f['code'] === self::ACK_OK) {
                break;
            }
        }
        if (strlen($buf) < $size) {
            throw new ZkException('Incomplete transfer from device (' . strlen($buf) . " of {$size} bytes).", 'read');
        }
        try {
            $this->readFrame(); // trailing ACK_OK
        } catch (ZkException) {
        }
        return $buf;
    }

    /** @return array{code:int,data:string,session:int,reply:int} */
    private function command(int $cmd, string $data = ''): array
    {
        if (!is_resource($this->sock)) {
            throw new ZkException('Not connected.', 'connect');
        }
        $pkt = $this->build($cmd, $data);
        if ($this->tcp) {
            $pkt = pack('vvV', 0x5050, 0x7d82, strlen($pkt)) . $pkt;
        }
        $off = 0;
        $n = strlen($pkt);
        while ($off < $n) {
            $w = @fwrite($this->sock, substr($pkt, $off));
            if ($w === false || $w === 0) {
                throw new ZkException('Connection to the device was lost while sending.', 'connect');
            }
            $off += $w;
        }
        return $this->readFrame();
    }

    private function build(int $cmd, string $data): string
    {
        // Wire format used by ZKTeco's own tools (and pyzk): the checksum is computed with the CURRENT counter,
        // then the counter is advanced and the ADVANCED value is what is sent. Newer firmware (e.g. K30 8.0.4.x)
        // ignores packets built any other way.
        $ck = self::checksum(pack('vvvv', $cmd, 0, $this->session, $this->reply) . $data);
        $this->reply = $this->reply + 1 > 65535 ? $this->reply + 1 - 65535 : $this->reply + 1;   // 65535 -> 1 (confirmed on a K30: 0 is ignored)
        return pack('vvvv', $cmd, $ck, $this->session, $this->reply) . $data;
    }

    public static function checksum(string $p): int
    {
        $sum = 0;
        $n = strlen($p);
        for ($i = 0; $i + 1 < $n; $i += 2) {
            $sum += ord($p[$i]) | (ord($p[$i + 1]) << 8);
            if ($sum > 65535) {
                $sum -= 65535;
            }
        }
        if ($n % 2) {
            $sum += ord($p[$n - 1]);
        }
        while ($sum > 65535) {
            $sum -= 65535;
        }
        $sum = -$sum - 1;
        while ($sum < 0) {
            $sum += 65535;
        }
        return $sum & 0xFFFF;
    }

    /** @return array{code:int,data:string,session:int,reply:int} */
    private function readFrame(): array
    {
        if ($this->tcp) {
            $h = $this->readExact(8);
            $m = unpack('vm1/vm2/Vlen', $h);
            if ($m['m1'] !== 0x5050 || $m['m2'] !== 0x7d82) {
                throw new ZkException('Unexpected data from device (not a ZKTeco TCP frame). Is the port correct?', 'connect');
            }
            $payload = $this->readExact((int) $m['len']);
        } else {
            $payload = @fread($this->sock, 65535);
            if ($payload === false || $payload === '') {
                throw new ZkException('The device did not answer (timeout).', 'connect');
            }
        }
        if (strlen($payload) < 8) {
            throw new ZkException('Truncated reply from device.', 'connect');
        }
        $h = unpack('vcode/vck/vsession/vreply', $payload);
        return ['code' => $h['code'], 'data' => substr($payload, 8), 'session' => $h['session'], 'reply' => $h['reply']];
    }

    private function readExact(int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = @fread($this->sock, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->sock);
                throw new ZkException(!empty($meta['timed_out']) ? 'The device did not answer (timeout).' : 'The device closed the connection.', 'connect');
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    // ------------------------------------------------------------------ helpers

    private static function stripSizePrefix(string $raw): string
    {
        if (strlen($raw) >= 4 && (int) unpack('V', substr($raw, 0, 4))[1] === strlen($raw) - 4) {
            return substr($raw, 4);
        }
        return $raw;
    }

    private static function pickRecordSize(int $len, int $expected, array $candidates): int
    {
        if ($expected > 0 && $len % $expected === 0 && in_array(intdiv($len, $expected), $candidates, true)) {
            return intdiv($len, $expected);
        }
        foreach ($candidates as $c) {
            if ($len % $c === 0) {
                return $c;
            }
        }
        return $candidates[0];
    }

    private static function cstr(string $s): string
    {
        $p = strpos($s, "\x00");
        $s = $p === false ? $s : substr($s, 0, $p);
        return trim(mb_convert_encoding($s, 'UTF-8', 'UTF-8'));
    }

    /** Device firmware fonts are ASCII/GBK: strip accents so names stay readable on the device display. */
    private static function asciiName(string $name): string
    {
        $t = \Normalizer::normalize($name, \Normalizer::FORM_D) ?: $name;
        $t = preg_replace('/\p{Mn}+/u', '', $t) ?? $t;
        return preg_replace('/[^\x20-\x7E]/', '', $t) ?? '';
    }
}
