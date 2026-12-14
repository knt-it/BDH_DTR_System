<?php
declare(strict_types=1);
/**
 * Connection diagnostic for a ZKTeco terminal. Sends the first "hello" (CMD_CONNECT) over TCP and over UDP and
 * prints exactly what the terminal answers, so you can see which protocol/port/Comm Key it needs.
 *
 *   php bin/diagnose.php 192.168.102.65            (port 4370, Comm Key 0)
 *   php bin/diagnose.php 192.168.102.65 4370 123456
 */
require __DIR__ . '/../src/bootstrap.php';

use App\Device\ZkClient;

$host = $argv[1] ?? null;
$port = (int) ($argv[2] ?? 4370);
$key  = (int) ($argv[3] ?? 0);
if (!$host) {
    fwrite(STDERR, "Usage: php bin/diagnose.php <ip> [port] [commkey]\n");
    exit(2);
}

function hexd(string $b): string
{
    return $b === '' ? '(nothing)' : trim(chunk_split(bin2hex($b), 2, ' '));
}
function packet(int $cmd, int $session, int $reply, string $data = ''): string
{
    $hdr = pack('vvvv', $cmd, 0, $session, $reply) . $data;
    $ck = ZkClient::checksum($hdr);
    return pack('vvvv', $cmd, $ck, $session, $reply) . $data;
}
function tcpTry(string $host, int $port, string $pkt, int $wait = 6): string
{
    $s = @stream_socket_client("tcp://$host:$port", $en, $es, 5);
    if (!$s) {
        echo "  TCP: cannot connect ($es)\n";
        return '';
    }
    stream_set_timeout($s, $wait);
    fwrite($s, "\x50\x50\x82\x7d" . pack('V', strlen($pkt)) . $pkt);
    $got = (string) @fread($s, 4096);
    fclose($s);
    return $got;
}
function udpTry(string $host, int $port, string $pkt, int $wait = 6): string
{
    $s = @stream_socket_client("udp://$host:$port", $en, $es, 5);
    if (!$s) {
        echo "  UDP: cannot open socket ($es)\n";
        return '';
    }
    stream_set_timeout($s, $wait);
    fwrite($s, $pkt);
    $got = (string) @fread($s, 4096);
    fclose($s);
    return $got;
}
function explain(string $got, bool $tcp): string
{
    if ($got === '') {
        return 'NO ANSWER';
    }
    $p = $tcp ? substr($got, 8) : $got;
    if (strlen($p) < 8) {
        return 'answer too short';
    }
    $c = unpack('vcode', $p)['code'];
    return match ($c) {
        2000 => 'OK (device accepted the connection)',
        2005 => 'device says "unauthorised": it has a Comm Key set - run again with the Comm Key as 3rd argument',
        2001 => 'device replied "error"',
        default => "device replied with code $c",
    };
}

echo "Target $host:$port  (Comm Key $key)\n\n";
echo "[0] Full handshake with the application's own client:\n";
try {
    $z = new ZkClient($host, $port, 'tcp', 8, $key);
    $z->connect();
    $i = $z->getInfo();
    echo "  CONNECTED. serial=" . ($i['serial'] ?? '?') . " firmware=" . ($i['firmware'] ?? '?') . " time=" . ($i['time'] ?? '?') . "\n";
    $sz = $z->getSizes();
    echo "  users={$sz['users']} records={$sz['records']}\n";
    $z->disconnect();
} catch (Throwable $e) {
    echo "  FAILED: " . $e->getMessage() . "\n";
}
echo "\n";

$hello = hex2bin('e80317fc0000ffff');   // exact bytes used by ZKTeco tools

echo "[1] TCP:\n";
$t = tcpTry($host, $port, $hello);
echo '  answer: ' . hexd($t) . "\n  meaning: " . explain($t, true) . "\n\n";

echo "[2] UDP:\n";
$u = udpTry($host, $port, $hello);
echo '  answer: ' . hexd($u) . "\n  meaning: " . explain($u, false) . "\n\n";

echo "Result: ";
if (str_contains(explain($t, true), 'OK') || str_contains(explain($t, true), 'unauthorised')) {
    echo "use protocol TCP.\n";
} elseif (str_contains(explain($u, false), 'OK') || str_contains(explain($u, false), 'unauthorised')) {
    echo "use protocol UDP (Devices -> Edit -> Protocol).\n";
} else {
    echo "the terminal answered neither. Check: Comm port on the terminal (Menu > Comm > Ethernet / Comm Key), a Windows or antivirus firewall on this PC, another program already connected to the terminal (ZKTime / BioTime allow only one connection), and that the terminal is not in ADMS/cloud-only mode.\n";
}

if (!str_contains(explain($t, true), 'OK') && !str_contains(explain($u, false), 'OK') && !str_contains(explain($t, true), 'unauthorised')) {
    echo "\n[3] Extra probing (this takes about a minute)\n";
    echo "  Open ports on $host: ";
    $open = [];
    foreach ([21, 22, 23, 80, 443, 4370, 4371, 5005, 8000, 8080, 8081, 9000] as $pt) {
        $c = @stream_socket_client("tcp://$host:$pt", $en, $es, 2);
        if ($c) {
            $open[] = $pt;
            fclose($c);
        }
    }
    echo $open ? implode(', ', $open) : '(none of the common ports)', "\n";
    foreach ([[0, 0, 'reply id 0'], [0, 1, 'reply id 1'], [0, 65535, 'reply id 65535']] as [$ses, $rep, $label]) {
        $a = tcpTry($host, $port, packet(1000, $ses, $rep), 4);
        echo "  TCP hello with $label: " . hexd($a) . "\n";
    }
    foreach ([21, 80, 8080] as $pt) {
        if (in_array($pt, $open, true)) {
            $c = @stream_socket_client("tcp://$host:$pt", $en, $es, 3);
            if ($c) {
                stream_set_timeout($c, 3);
                fwrite($c, "GET / HTTP/1.0\r\n\r\n");
                $banner = (string) @fread($c, 300);
                fclose($c);
                echo "  What answers on port $pt: " . substr(preg_replace('/\s+/', ' ', $banner), 0, 200) . "\n";
            }
        }
    }
    echo "\nSend this whole output back. Also tell us the MAC address from:  arp -a $host\n";
}

// ---- [4] The hello works; find out which form of the Comm Key (AUTH) packet the terminal accepts
if (str_contains(explain($t, true), 'unauthorised')) {
    echo "\n[4] Comm Key step (the terminal wants a login after the hello)\n";
    $variants = [
        // label => [counter used for checksum, counter sent]
        'checksum over ffff, send 0001' => [65535, 1],
        'checksum over ffff, send 0000' => [65535, 0],
        'checksum over ffff, send ffff' => [65535, 65535],
        'checksum over fffe, send ffff' => [65534, 65535],
        'checksum over 0000, send 0001' => [0, 1],
        'consistent: ck+send 0001'      => [1, 1],
        'consistent: ck+send 0000'      => [0, 0],
    ];
    foreach ($variants as $label => [$ckCtr, $sendCtr]) {
        $c = @stream_socket_client("tcp://$host:$port", $en, $es, 5);
        if (!$c) {
            echo "  $label: cannot connect\n";
            continue;
        }
        stream_set_timeout($c, 5);
        fwrite($c, "\x50\x50\x82\x7d" . pack('V', 8) . $hello);
        $h = (string) @fread($c, 64);
        if (strlen($h) < 16) {
            echo "  $label: no answer to hello\n";
            fclose($c);
            usleep(800000);
            continue;
        }
        $sess = unpack('vsess', substr($h, 12, 2))['sess'];
        $data = ZkClient::makeCommKey($key, $sess);
        $ck = ZkClient::checksum(pack('vvvv', 1102, 0, $sess, $ckCtr) . $data);
        $pkt = pack('vvvv', 1102, $ck, $sess, $sendCtr) . $data;
        fwrite($c, "\x50\x50\x82\x7d" . pack('V', strlen($pkt)) . $pkt);
        $a = (string) @fread($c, 64);
        $code = strlen($a) >= 10 ? unpack('vcode', substr($a, 8, 2))['code'] : null;
        echo "  $label: " . ($code === null ? 'no answer' : ($code === 2000 ? 'ACCEPTED  <-- this one works' : "code $code")) . "\n";
        fclose($c);
        usleep(800000);
    }
}
