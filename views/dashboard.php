<?php
/** @var array $devices @var array $stats @var array $runs @var array $daily @var array $perDevice */
$showDevices = $showDevices ?? true;
$ic = static fn(string $n): string => '<svg class="ic" aria-hidden="true"><use href="#i-' . $n . '"/></svg>';
$online = 0;
foreach ($devices as $d) { if ($d['last_status'] === 'online' || $d['last_status'] === 'success') { $online++; } }
$nDev = count($devices);

// ---- SVG helpers (attributes only, so they work under the strict CSP) ----
$max = max(1, ...array_column($daily, 'count'));
$top = (int) (ceil($max / 4) * 4) ?: 4;
$W = 640; $H = 270; $L = 40; $R = 14; $T = 14; $B = 30;
$pw = $W - $L - $R; $ph = $H - $T - $B; $n = count($daily);
$pt = static function (int $i, int $v) use ($L, $T, $pw, $ph, $n, $top): array {
    return [round($L + ($n > 1 ? $i * $pw / ($n - 1) : 0), 1), round($T + $ph - ($v / $top) * $ph, 1)];
};
$pts = [];
foreach ($daily as $i => $r) { $pts[] = $pt($i, $r['count']); }
$line = implode(' ', array_map(static fn($p) => $p[0] . ',' . $p[1], $pts));
$area = $L . ',' . ($T + $ph) . ' ' . $line . ' ' . ($L + $pw) . ',' . ($T + $ph);
// small sparkline for the stat cards
$spark = static function (array $vals): string {
    $w = 120; $h = 40; $m = max(1, ...$vals); $c = count($vals);
    $p = [];
    foreach ($vals as $i => $v) { $p[] = round(4 + $i * ($w - 8) / max(1, $c - 1), 1) . ',' . round($h - 5 - ($v / $m) * ($h - 10), 1); }
    $dots = '';
    foreach ($p as $i => $xy) { if ($i % 3 === 0 || $i === $c - 1) { [$x, $y] = explode(',', $xy); $dots .= '<circle class="ch-dot" cx="' . $x . '" cy="' . $y . '" r="2.5"/>'; } }
    return '<svg class="spark" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" aria-hidden="true"><polyline class="ch-line" points="' . implode(' ', $p) . '"/>' . $dots . '</svg>';
};
$counts = array_column($daily, 'count');
$maxDev = max(1, ...array_merge([1], array_map(static fn($r) => (int) $r['c'], $perDevice)));
?>
<div class="pagehead"><div><h1>Dashboard</h1><p><?= e(date('l, F j, Y')) ?> · attendance overview</p></div></div>

<section class="stats" aria-label="Summary">
  <div class="stat hl"><span class="ic-top"><?= $ic('users') ?></span><span class="lbl">Active employees</span><span class="val"><?= (int) $stats['employees'] ?></span><span class="sub">enrolled</span></div>
  <div class="stat dark"><span class="ic-top"><?= $ic('activity') ?></span><span class="lbl">Punches today</span><span class="val"><?= number_format((int) $stats['today']) ?></span><span class="sub"><?= e(date('l')) ?></span><?= $spark($counts) ?></div>
  <div class="stat"><span class="ic-top"><?= $ic('list') ?></span><span class="lbl">Stored records</span><span class="val"><?= number_format((int) $stats['logs']) ?></span><span class="sub">all time</span></div>
  <?php if ($showDevices): ?>
  <div class="stat <?= $nDev && $online < $nDev ? 'err' : '' ?>"><span class="ic-top"><?= $ic('server') ?></span><span class="lbl">Devices online</span><span class="val"><?= $online ?> / <?= $nDev ?></span><span class="sub">last sync status</span></div>
  <div class="stat <?= $stats['unmapped'] ? 'warn' : '' ?>"><span class="ic-top"><?= $ic('alert') ?></span><span class="lbl">Unlinked IDs</span><span class="val"><?= (int) $stats['unmapped'] ?></span><span class="sub">punches, no employee</span></div>
  <?php endif; ?>
</section>

<section class="dash-row<?= $showDevices ? ' wide' : '' ?>">
  <div class="card">
    <h2>Punches per day <small class="muted">· last 14 days</small></h2>
    <svg class="chart" viewBox="0 0 <?= $W ?> <?= $H ?>" role="img" aria-label="Line chart of attendance punches per day for the last 14 days">
      <?php for ($g = 0; $g <= 4; $g++): $v = (int) ($top * $g / 4); $y = round($T + $ph - ($g / 4) * $ph, 1); ?>
        <line class="ch-grid" x1="<?= $L ?>" x2="<?= $W - $R ?>" y1="<?= $y ?>" y2="<?= $y ?>"/>
        <text class="ch-txt" x="<?= $L - 8 ?>" y="<?= $y + 4 ?>" text-anchor="end"><?= $v ?></text>
      <?php endfor; ?>
      <polygon class="ch-area" points="<?= $area ?>"/>
      <polyline class="ch-line" points="<?= $line ?>"/>
      <?php foreach ($daily as $i => $r): ?>
        <circle class="ch-dot" cx="<?= $pts[$i][0] ?>" cy="<?= $pts[$i][1] ?>" r="3.5"><title><?= e($r['date']) ?>: <?= (int) $r['count'] ?> punches</title></circle>
        <?php if ($i % 2 === ($n - 1) % 2): ?><text class="ch-txt" x="<?= $pts[$i][0] ?>" y="<?= $H - 8 ?>" text-anchor="middle"><?= e(date('M j', strtotime($r['date']))) ?></text><?php endif; ?>
      <?php endforeach; ?>
    </svg>
  </div>

  <?php if ($showDevices): ?>
  <div class="card">
    <h2>Devices</h2>
    <?php foreach ($devices as $d): ?>
      <div class="devrow">
        <span class="dot <?= e($d['last_status']) ?>"></span>
        <div class="nm"><b><?= e($d['name']) ?></b><small class="muted"><?= e($d['ip_address']) ?>:<?= (int) $d['port'] ?> · <?= e($d['last_sync_at'] ?? 'never synced') ?></small>
          <?php if ($d['last_error']): ?><small class="muted"><?= e($d['last_error']) ?></small><?php endif; ?></div>
        <?php if (can('devices.sync') && $d['is_active']): ?>
          <form method="post" action="<?= u('device_sync') ?>" class="inline"><?= csrf() ?><input type="hidden" name="id" value="<?= (int) $d['id'] ?>"><input type="hidden" name="back" value="dashboard"><button type="submit">Sync</button></form>
        <?php endif; ?>
      </div>
    <?php endforeach; if (!$devices): ?>
      <p class="muted">No devices yet. <?php if (can('devices.manage')): ?><a href="<?= u('device_form') ?>">Add the WL20 / K30</a>.<?php endif; ?></p>
    <?php endif; ?>
    <?php if (can('devices.sync') && $devices): ?>
      <form method="post" action="<?= u('sync_all') ?>" class="toolbar"><?= csrf() ?><input type="hidden" name="back" value="dashboard"><button class="primary" type="submit"><?= $ic('sync') ?>Sync all devices</button></form>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</section>

<section class="dash-row">
  <?php if ($showDevices): ?>
  <div class="card">
    <h2>Recent synchronisations</h2>
    <table>
      <thead><tr><th>When</th><th>Device</th><th>Status</th><th>Result</th></tr></thead>
      <tbody>
      <?php foreach ($runs as $r): ?>
        <tr><td class="nowrap"><?= e($r['started_at']) ?></td><td><?= e($r['device_name']) ?></td><td><span class="badge <?= e($r['status']) ?>"><?= e($r['status']) ?></span></td><td><?= e($r['message']) ?></td></tr>
      <?php endforeach; if (!$runs): ?><tr><td colspan="4" class="muted">No synchronisation yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
    <?php if (can('devices.view')): ?><p><a class="btn primary" href="<?= u('sync_history') ?>">Show all</a></p><?php endif; ?>
  </div>

  <?php endif; ?>
  <div class="card">
    <?php if ($showDevices): ?><h2>Records by device</h2>
    <?php if ($perDevice): ?>
      <svg class="chart" viewBox="0 0 560 <?= 20 + count($perDevice) * 44 ?>" role="img" aria-label="Stored attendance records per device">
        <?php foreach ($perDevice as $i => $r): $y = 10 + $i * 44; $bw = max(2, round(((int) $r['c'] / $maxDev) * 380)); ?>
          <text class="ch-txt" x="0" y="<?= $y + 11 ?>"><?= e($r['name']) ?></text>
          <rect class="ch-bar2" x="0" y="<?= $y + 18 ?>" width="500" height="12" rx="6"/>
          <rect class="ch-bar" x="0" y="<?= $y + 18 ?>" width="<?= round($bw * 500 / 380) ?>" height="12" rx="6"/>
          <text class="ch-txt" x="560" y="<?= $y + 11 ?>" text-anchor="end"><?= number_format((int) $r['c']) ?></text>
        <?php endforeach; ?>
      </svg>
    <?php else: ?><p class="muted">Nothing to show yet.</p><?php endif; ?>
    <h2 class="mt">Quick actions</h2><?php else: ?><h2>Quick actions</h2><?php endif; ?>
    <div class="quick">
      <?php if (can('employees.view')): ?><a class="btn" href="<?= u('employee_form') ?>"><?= $ic('plus') ?>Add employee</a><?php endif; ?>
      <?php if (can('dtr.view')): ?><a class="btn" href="<?= u('dtr') ?>"><?= $ic('file') ?>Print DTR</a><?php endif; ?>
      <?php if (can('logs.import')): ?><a class="btn" href="<?= u('log_import') ?>"><?= $ic('upload') ?>Import .dat</a><?php endif; ?>
      <?php if (can('logs.export')): ?><a class="btn" href="<?= u('log_export') ?>"><?= $ic('download') ?>Export .dat</a><?php endif; ?>
    </div>
  </div>
</section>
