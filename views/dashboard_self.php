<?php
$ic = static fn(string $n): string => '<svg class="ic" aria-hidden="true"><use href="#i-' . $n . '"/></svg>';
$hm = static fn(?int $min): string => $min === null ? '-' : intdiv($min, 60) . ' h ' . ($min % 60) . ' m';
$states = [0 => 'Check-In', 1 => 'Check-Out', 2 => 'Break-Out', 3 => 'Break-In', 4 => 'OT-In', 5 => 'OT-Out'];
$max = max(1, ...array_column($daily, 'count'));
?>
<h1>My dashboard</h1>
<p class="muted"><?= e(\App\Services\EmployeeService::displayName($emp)) ?> &middot; Employee ID <?= e($emp['employee_device_id']) ?><?= $emp['department'] ? ' &middot; ' . e($emp['department']) : '' ?></p>
<section class="stats" aria-label="My summary">
  <div class="stat"><span class="ic-top"><?= $ic('activity') ?></span><span class="lbl">Punches today</span><span class="val"><?= (int) $stats['today'] ?></span><span class="sub"><?= e(date('l')) ?></span></div>
  <div class="stat"><span class="ic-top"><?= $ic('file') ?></span><span class="lbl">Days present (<?= e(date('F', mktime(0, 0, 0, $m, 1, $y))) ?>)</span><span class="val"><?= rtrim(rtrim(number_format((float) $stats['present'], 1), '0'), '.') ?></span><span class="sub"><?= (int) $stats['half'] ?> half-day(s)</span></div>
  <div class="stat"><span class="ic-top"><?= $ic('list') ?></span><span class="lbl">Days with punches</span><span class="val"><?= (int) $stats['punch_days'] ?></span><span class="sub">this month</span></div>
  <div class="stat <?= $stats['undertime'] > 0 ? 'err' : '' ?>"><span class="ic-top"><?= $ic('clock') ?></span><span class="lbl">Undertime this month</span><span class="val"><?= e($hm((int) $stats['undertime'])) ?></span><span class="sub"><?= (int) $stats['late_days'] ?> day(s)</span></div>
</section>
<h2>Punches, last 14 days</h2>
<table><tr><?php foreach ($daily as $d): ?><th class="nowrap"><?= e(date('M j', strtotime($d['date']))) ?></th><?php endforeach; ?></tr><tr><?php foreach ($daily as $d): ?><td><?= (int) $d['count'] ?></td><?php endforeach; ?></tr></table>
<h2>My latest punch records</h2>
<table><tr><th>Date</th><th>Time</th><th>Type</th></tr>
<?php foreach ($punches as $p): ?><tr><td><?= e(substr($p['punch_time'], 0, 10)) ?></td><td><?= e(substr($p['punch_time'], 11, 8)) ?></td><td><?= e($states[$p['punch_state']] ?? $p['punch_state']) ?></td></tr>
<?php endforeach; if (!$punches): ?><tr><td colspan="3" class="muted">No punches recorded yet.</td></tr><?php endif; ?></table>
<p><a class="btn primary" href="<?= u('dtr') ?>">Open my Daily Time Record</a></p>
