<?php
$q = ['employee_id' => $empId, 'year' => $year, 'month' => $month, 'from_day' => $fromDay, 'to_day' => $toDay];
$qp = $q + ['dar_seed' => (int) $darOpts['dar_seed']];   // the PDF forms also carry the shuffle number
$slots = ['am_in' => 'A.M. In', 'am_out' => 'A.M. Out', 'pm_in' => 'P.M. In', 'pm_out' => 'P.M. Out'];
$states = [0 => 'In', 1 => 'Out', 2 => 'Break-Out', 3 => 'Break-In', 4 => 'OT-In', 5 => 'OT-Out'];
?>
<h1>Daily Time Record</h1>
<form method="get" class="filters"><input type="hidden" name="p" value="dtr">
  <?php if (\App\Core\Auth::isEmployee()): ?><input type="hidden" name="employee_id" value="<?= (int) $empId ?>"><?php else: ?>
  <select name="employee_id" required><option value="">Select employee...</option>
  <?php foreach ($employees as $e_): ?><option value="<?= (int) $e_['id'] ?>" <?= $empId === (int) $e_['id'] ? 'selected' : '' ?>><?= e(\App\Services\EmployeeService::displayName($e_)) ?> (<?= e($e_['employee_device_id']) ?>)<?= $e_['is_active'] ? '' : ' - inactive' ?></option><?php endforeach; ?></select><?php endif; ?>
  <select name="month"><?php for ($m = 1; $m <= 12; $m++): ?><option value="<?= $m ?>" <?= $month === $m ? 'selected' : '' ?>><?= date('F', mktime(0, 0, 0, $m, 1)) ?></option><?php endfor; ?></select>
  <input type="number" name="year" min="2000" max="2100" value="<?= $year ?>" class="short">
  <label>Days <input type="number" name="from_day" min="1" max="<?= $dim ?>" value="<?= $fromDay ?>" class="short"> to <input type="number" name="to_day" min="1" max="<?= $dim ?>" value="<?= $toDay ?>" class="short"></label>
  <?php if (can('dtr.print')): ?>
  <label title="Non-permanent DTRs only: where the accomplishments of the employee's DAR groups are printed">Accomplishments
    <select name="dar"><?php foreach (\App\Services\DarService::ARRANGE as $k => $v): ?><option value="<?= $k ?>" <?= $darOpts['dar'] === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select></label>
  <label title="Change this number to shuffle the random assignment again">Shuffle # <input type="number" name="dar_seed" min="1" max="999999" value="<?= (int) $darOpts['dar_seed'] ?>" class="short"></label>
  <?php endif; ?>
  <button class="primary">Show</button>
</form>
<?php if (!empty($bulk)): $bst = \App\Services\EmployeeService::STATUSES; ?>
<details class="bulkprint" <?= $bulk['open'] ? 'open' : '' ?>>
  <summary><strong>Bulk print &mdash; several employees at once</strong></summary>
  <form method="get" class="filters"><input type="hidden" name="p" value="dtr"><input type="hidden" name="bulk_open" value="1">
    <?php foreach (['employee_id' => $empId, 'year' => $year, 'month' => $month, 'from_day' => $fromDay, 'to_day' => $toDay, 'dar_seed' => (int) $darOpts['dar_seed']] as $k => $v): if ($v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= (int) $v ?>"><?php endif; endforeach; ?>
    <input type="hidden" name="dar" value="<?= e($darOpts['dar']) ?>">
    <select name="bulk_dept"><option value="">All departments / offices</option>
      <?php foreach ($bulk['departments'] as $d_): ?><option value="<?= e($d_) ?>" <?= $bulk['dept'] === $d_ ? 'selected' : '' ?>><?= e($d_) ?></option><?php endforeach; ?>
      <option value="__none" <?= $bulk['dept'] === '__none' ? 'selected' : '' ?>>(no department set)</option></select>
    <select name="bulk_status"><option value="">All employment statuses</option>
      <?php foreach ($bst as $st_): ?><option value="<?= e($st_) ?>" <?= $bulk['status'] === $st_ ? 'selected' : '' ?>><?= e(ucfirst($st_)) ?></option><?php endforeach; ?></select>
    <input type="search" name="bulk_q" value="<?= e($bulk['q']) ?>" placeholder="Name or device ID">
    <button class="primary">Apply filters</button>
  </form>
  <?php if ($bulk['open']): ?>
  <form method="get" action="index.php" target="_blank" class="bulkform"><input type="hidden" name="p" value="dtr_pdf"><input type="hidden" name="bulk" value="1">
    <input type="hidden" name="bulk_dept" value="<?= e($bulk['dept']) ?>"><input type="hidden" name="bulk_status" value="<?= e($bulk['status']) ?>"><input type="hidden" name="bulk_q" value="<?= e($bulk['q']) ?>">
    <input type="hidden" name="year" value="<?= $year ?>"><input type="hidden" name="month" value="<?= $month ?>"><input type="hidden" name="from_day" value="<?= $fromDay ?>"><input type="hidden" name="to_day" value="<?= $toDay ?>">
    <input type="hidden" name="dar" value="<?= e($darOpts['dar']) ?>"><input type="hidden" name="dar_seed" value="<?= (int) $darOpts['dar_seed'] ?>">
    <p class="muted"><?= count($bulk['rows']) ?> active employee(s) match &middot; <?= e(date('F Y', mktime(0, 0, 0, $month, 1, $year))) ?>, days <?= $fromDay ?>-<?= $toDay ?></p>
    <?php if ($bulk['rows']): ?>
    <div class="bulklist">
      <label class="inline"><input type="checkbox" data-checkall="ids[]"> Tick all shown</label>
      <?php foreach ($bulk['rows'] as $b_): ?>
      <label class="inline bulkrow"><input type="checkbox" name="ids[]" value="<?= (int) $b_['id'] ?>"> <?= e(\App\Services\EmployeeService::displayName($b_)) ?> <small class="muted">(<?= e($b_['employee_device_id']) ?><?= $b_['department'] ? ' &middot; ' . e($b_['department']) : '' ?> &middot; <?= e($b_['employment_status']) ?>)</small></label>
      <?php endforeach; ?>
    </div>
    <div class="toolbar">
      <label class="inline"><input type="checkbox" name="all_matching" value="1"> Print <strong>all <?= count($bulk['rows']) ?></strong> matching the filters (ignores the ticks)</label>
      <select name="paper"><?php foreach (\App\Pdf\DtrPdf::SELECTABLE as $k => $v): ?><option value="<?= $k ?>" <?= \App\Pdf\DtrPdf::pickPaper(null) === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select>
      <select name="layout"><option value="double" <?= \App\Core\Config::get('dtr.default_layout', 'double') === 'double' ? 'selected' : '' ?>>2 copies / sheet (landscape)</option><option value="single" <?= \App\Core\Config::get('dtr.default_layout', 'double') === 'single' ? 'selected' : '' ?>>1 copy / sheet</option></select>
      <button class="primary">PDF / Print</button> <button name="download" value="1">Download</button>
    </div>
    <?php endif; ?>
  </form>
  <?php endif; ?>
</details>
<?php endif; ?>
<?php if ($empId && !$hasMap): ?><div class="flash err">This employee is not linked to any device user ID, so no punches can be shown. Link them on the employee page.</div><?php endif; ?>

<?php if ($built): $emp = $built['employee']; ?>
<div class="toolbar">
  <strong><?= e(\App\Services\EmployeeService::displayName($emp)) ?></strong> &middot; <?= e(date('F Y', mktime(0, 0, 0, $month, 1, $year))) ?><?= ($fromDay !== 1 || $toDay !== $dim) ? ' &middot; days ' . $fromDay . '-' . $toDay : '' ?>
  <span class="spacer"></span>
  <?php if (can('devices.sync')): ?>
  <form method="post" action="<?= u('sync_all') ?>" class="inline"><?= csrf() ?><input type="hidden" name="back" value="dtr"><?php foreach ($q as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= (int) $v ?>"><?php endforeach; ?><button title="Download any new punches from the devices first">Sync devices now</button></form>
  <?php endif; ?>
  <?php if (can('dtr.print')): ?>
  <form method="get" action="index.php" target="_blank" class="inline"><input type="hidden" name="p" value="dtr_pdf"><?php foreach ($qp as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= (int) $v ?>"><?php endforeach; ?>
    <select name="paper"><?php foreach (\App\Pdf\DtrPdf::SELECTABLE as $k => $v): ?><option value="<?= $k ?>" <?= \App\Pdf\DtrPdf::pickPaper(null) === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select>
    <select name="layout"><option value="double" <?= \App\Core\Config::get('dtr.default_layout', 'double') === 'double' ? 'selected' : '' ?>>2 copies / sheet (landscape)</option><option value="single" <?= \App\Core\Config::get('dtr.default_layout', 'double') === 'single' ? 'selected' : '' ?>>1 copy / sheet</option></select>
    <input type="hidden" name="dar" value="<?= e($darOpts['dar']) ?>"><button class="primary">PDF / Print</button> <button name="download" value="1">Download</button></form><?php endif; ?>
  <?php if (can('dtr.print')): ?>
  <form method="get" action="index.php" target="_blank" class="inline"><input type="hidden" name="p" value="dtr_pdf"><input type="hidden" name="employee_id" value="all"><input type="hidden" name="year" value="<?= $year ?>"><input type="hidden" name="month" value="<?= $month ?>"><input type="hidden" name="dar" value="<?= e($darOpts['dar']) ?>"><input type="hidden" name="dar_seed" value="<?= (int) $darOpts['dar_seed'] ?>"><button title="One DTR per active employee for this month">All employees</button></form><?php endif; ?>
</div>
<table class="dtrtable">
<tr><th>Day</th><?php foreach ($slots as $lbl): ?><th><?= e($lbl) ?></th><?php endforeach; ?><th>Status</th><th>Undertime <small>(screen only)</small></th><th>Remark</th><th></th></tr>
<?php foreach ($built['rows'] as $r):
    $wk = $r['dow'] >= 6; $date = $r['date'];
    $has = $r['am_in'] || $r['am_out'] || $r['pm_in'] || $r['pm_out'];
?>
<tr class="<?= $wk ? 'weekend' : '' ?> <?= $r['in_range'] ? '' : 'dim' ?> <?= $r['overridden'] ? 'edited' : '' ?>">
  <td><?= $r['day'] ?> <small><?= date('D', strtotime($date)) ?></small><?php if ($r['in_range'] && $r['shift']['id']): ?><br><small class="muted"><?= e($r['shift']['name']) ?></small><?php endif; ?></td>
  <?php foreach (array_keys($slots) as $ci => $s):
      $hf = $ci < 2 ? 'am' : 'pm';
      if (isset($r['half_remarks'][$hf]) && $r['in_range']) { if ($ci % 2 === 1) { continue; } ?>
    <td colspan="2" class="halfrk" title="Remark for the <?= $hf === 'am' ? 'first' : 'second' ?> half"><?= e(mb_strtoupper($r['half_remarks'][$hf], 'UTF-8')) ?></td>
  <?php continue; } ?><td class="stack <?= in_array($s, $r['overridden'], true) ? 'ov' : '' ?>"><?php foreach ($r['lines'] as $ln): ?><span><?= e(fmt_time($ln[$ci])) ?: '&nbsp;' ?></span><?php endforeach; ?><?= in_array($s, $r['next_day'], true) ? '<small class="muted" title="This time is on the morning after (overnight shift)"> +1</small>' : '' ?><?= in_array($s, $r['overridden'], true) ? '<abbr title="manually corrected">*</abbr>' : '' ?></td><?php endforeach; ?>
  <td><?php if ($r['day_weight'] > 0 && $r['day_weight'] < 1): ?><span class="badge incomplete" title="Attendance in only one half of the day (morning or afternoon): counted as 0.5 day">half day</span><br><?php endif; ?><?php if ($r['in_range'] && $r['status'] !== 'none'): ?><span class="badge <?= e($r['status']) ?>"><?= e(['ok' => 'on time', 'short' => in_array($r['shift']['type'], ['flexible', 'flexible_overnight'], true) ? 'short' : 'late / undertime', 'incomplete' => 'incomplete', 'not_required' => 'no punch needed'][$r['status']] ?? $r['status']) ?></span><?php if ($r['worked_min'] !== null): ?><br><small><?= intdiv($r['worked_min'], 60) ?>h <?= $r['worked_min'] % 60 ?>m worked</small><?php endif; ?><?php endif; ?></td>
  <td><?php if ($r['undertime_min']): ?><?= intdiv($r['undertime_min'], 60) ?>h <?= $r['undertime_min'] % 60 ?>m<?php endif; ?></td>
  <td><?= e($r['remark']) ?><?php foreach ($r['accomplishments'] as $acc): ?><div class="acc"><small>&#9998; <?= e($acc) ?></small></div><?php endforeach; ?></td>
  <td><?php if ($r['in_range'] && can('dtr.correct')): ?><button type="button" class="link" data-toggle="edit-<?= $r['day'] ?>">Review / correct</button><?php endif; ?></td>
</tr>
<?php if ($r['in_range'] && can('dtr.correct')): ?>
<tr class="editrow hidden" id="edit-<?= $r['day'] ?>"><td colspan="9">
  <form method="post" action="<?= u('dtr_correct') ?>" class="editform"><?= csrf() ?>
    <input type="hidden" name="employee_id" value="<?= $empId ?>"><input type="hidden" name="date" value="<?= e($date) ?>"><input type="hidden" name="from_day" value="<?= $fromDay ?>"><input type="hidden" name="to_day" value="<?= $toDay ?>">
    <div><strong><?= e($date) ?></strong> &mdash; original punches from the devices (read-only):
      <?php foreach ($raw[$date] ?? [] as $p): $hm = substr($p['punch_time'], 11, 8); ?><span class="chip<?= in_array($hm, $r['disregarded'], true) ? ' dup' : '' ?>"><?= e($hm) ?> <small><?= $p['device_name'] !== '' ? e($p['device_name']) . ' / ' : '' ?><?= e($states[$p['punch_state']] ?? '?') ?><?= in_array($hm, $r['disregarded'], true) ? ' - disregarded (repeat within ' . (int) \App\Core\Config::get('dtr.duplicate_window_minutes', 15) . ' min)' : '' ?></small></span><?php endforeach; if (empty($raw[$date])): ?><em class="muted">none</em><?php endif; ?></div>
    <div class="slots">
    <?php foreach ($slots as $s => $lbl): $cur = $r[$s] ? substr($r[$s], 0, 5) : ''; ?>
      <label><?= e($lbl) ?> <input type="time" name="t[<?= $s ?>]" value="<?= e($cur) ?>"><input type="hidden" name="cur[<?= $s ?>]" value="<?= e($cur) ?>">
        <?php if (in_array($s, $r['overridden'], true)): ?><small><input type="checkbox" name="revert[<?= $s ?>]" value="1"> revert to auto (<?= e(fmt_time($r['auto'][$s])) ?: 'blank' ?>)</small><?php endif; ?></label>
    <?php endforeach; ?>
      <label>Remark (e.g. LEAVE, OB) <input name="remark" maxlength="60" value="<?= e($r['remark']) ?>"><input type="hidden" name="remark_cur" value="<?= e($r['remark']) ?>"></label>
      <?php foreach (['am' => 'A.M. (first half)', 'pm' => 'P.M. (second half)'] as $hf => $hl): if (!empty($r['half_open'][$hf])): $hv = $r['half_remarks'][$hf] ?? ''; ?>
        <label title="Half day: this half has no punch logs. The remark prints in that half of the DTR.">Remark for <?= e($hl) ?> <input name="half_remark[<?= $hf ?>]" maxlength="60" value="<?= e($hv) ?>" placeholder="e.g. Official business, Sick leave"><input type="hidden" name="half_remark_cur[<?= $hf ?>]" value="<?= e($hv) ?>"></label>
      <?php endif; endforeach; ?>
      <label class="grow">Reason for correction * <input name="reason" maxlength="255" placeholder="Required when changing a time"></label>
      <button class="primary">Save correction</button>
    </div>
    <div class="slots"><span>Punched in the wrong mode or the wrong column? Swap (needs the reason above):</span>
      <?php foreach (\App\Dtr\Corrections::SWAPS as $k => $sw): ?><button name="swap" value="<?= e($k) ?>" data-confirm="Swap <?= e($sw[2]) ?> on <?= e($date) ?>?">&#8644; <?= e($sw[2]) ?></button><?php endforeach; ?>
    </div>
    <small class="muted">Clearing a time leaves that column blank on the DTR. A correction replaces everything shown in that column for the day. Punches are placed by the employee's shift (shown under the day), whatever In/Out label the device used; a repeat punch within <?= (int) \App\Core\Config::get('dtr.duplicate_window_minutes', 15) ?> minutes of the first is disregarded and never printed.</small>
  </form></td></tr>
<?php endif; endforeach; ?>
<tr class="total"><td colspan="6"><strong>Total days worked</strong> <small class="muted">(a half day counts as 0.5; printed on the non-permanent DTR)</small></td><td colspan="3"><?= e(\App\Dtr\DtrBuilder::formatDays((float) $built['days_present'])) ?><?= $built['half_days'] ? ' <small class="muted">(' . (int) $built['half_days'] . ' half day' . ($built['half_days'] === 1 ? '' : 's') . ')</small>' : '' ?></td></tr>
<?php $nAcc = 0; $nWork = 0; foreach ($built['rows'] as $r_) { $nAcc += count($r_['accomplishments']); $nWork += ($r_['in_range'] && $r_['day_weight'] > 0) ? 1 : 0; } if ($nAcc): ?>
<tr class="total"><td colspan="6"><strong>Accomplishment entries</strong> <small class="muted">(exactly one for each working day)</small></td><td colspan="3"><?= $nAcc ?> for <?= $nWork ?> working day<?= $nWork === 1 ? '' : 's' ?><?= $nAcc === $nWork ? '' : ' (days outside any group period have none)' ?></td></tr>
<?php endif; ?>
<tr class="total"><td colspan="6"><strong>Total undertime</strong> <small class="muted">(for HR review - never printed on the DTR)</small></td><td colspan="3"><?= intdiv($built['total_undertime_min'], 60) ?>h <?= $built['total_undertime_min'] % 60 ?>m</td></tr>
</table>
<p class="muted">* = manually corrected. Undertime is calculated against each day's shift (arrivals up to the grace period are on time) and only for days where every scheduled punch exists. It is shown here for review and is <strong>not</strong> printed on the DTR. Non-permanent employees print on their own form (one portrait page, see the PDF).</p>

<?php if ($audit): ?>
<h2>Corrections made this month</h2>
<table><tr><th>When</th><th>By</th><th>Date</th><th>Column</th><th>Action</th><th>Old</th><th>New</th><th>Reason</th></tr>
<?php foreach ($audit as $a): ?><tr><td><?= e($a['created_at']) ?></td><td><?= e($a['username']) ?></td><td><?= e($a['work_date']) ?></td><td><?= e($a['slot']) ?></td><td><?= e($a['action']) ?></td><td><?= e($a['old_value']) ?></td><td><?= e($a['new_value']) ?></td><td><?= e($a['reason']) ?></td></tr><?php endforeach; ?></table>
<?php endif; endif; ?>
