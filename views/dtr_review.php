<?php
/** @var list<array> $items @var int $year @var int $month @var string $dept @var list<string> $departments */
use App\Services\EmployeeService;
?>
<h1>DTR days needing review</h1>
<?php if (!can('review.correct') && !can('dtr.correct')): ?><p class="muted"><b>View only.</b> Ask an Admin or HR for temporary (24-hour) access if you need to fix a punch.</p><?php endif; ?>
<p class="muted">Days with a missing or doubtful punch (for example someone forgot to scan, or scanned twice in the wrong mode). The terminal's In/Out setting is ignored: times are placed by the employee's shift. Open a day, then fill in the time, or use <b>Swap</b> if two columns are the wrong way round. Nobody has to punch again, and the original device logs are never changed.</p>
<form method="get" class="filters"><input type="hidden" name="p" value="dtr_review">
  <select name="month"><?php for ($m = 1; $m <= 12; $m++): ?><option value="<?= $m ?>" <?= $month === $m ? 'selected' : '' ?>><?= date('F', mktime(0, 0, 0, $m, 1)) ?></option><?php endfor; ?></select>
  <input type="number" name="year" min="2000" max="2100" value="<?= $year ?>" class="short">
  <select name="department"><option value="">All departments</option><?php foreach ($departments as $d): ?><option <?= $dept === $d ? 'selected' : '' ?>><?= e($d) ?></option><?php endforeach; ?></select>
  <button class="primary">Show</button>
</form>
<?php if (!$items): ?><div class="card"><p class="muted">Nothing to review for this period.</p></div><?php else: ?>
<div class="card"><table>
<tr><th>Employee</th><th>Date</th><th>A.M. In</th><th>A.M. Out</th><th>P.M. In</th><th>P.M. Out</th><th></th></tr>
<?php foreach ($items as $it): $r = $it['row']; $e_ = $it['employee']; ?>
<tr><td><?= e(EmployeeService::displayName($e_)) ?></td><td class="nowrap"><?= e($r['date']) ?> <small><?= date('D', strtotime($r['date'])) ?></small></td>
  <?php foreach (['am_in', 'am_out', 'pm_in', 'pm_out'] as $s): ?><td><?= e(fmt_time($r[$s])) ?: '<span class="muted">missing</span>' ?></td><?php endforeach; ?>
  <td>
    <?php if (can('review.correct')): ?>
    <form method="post" action="<?= u('dtr_correct') ?>" class="inline revfix"><?= csrf() ?><input type="hidden" name="employee_id" value="<?= (int) $e_['id'] ?>"><input type="hidden" name="date" value="<?= e($r['date']) ?>"><input type="hidden" name="back" value="review">
      <?php $missing = array_filter(['am_in' => 'A.M. In', 'am_out' => 'A.M. Out', 'pm_in' => 'P.M. In', 'pm_out' => 'P.M. Out'], static fn($k) => $r[$k] === null, ARRAY_FILTER_USE_KEY); ?>
      <select name="slot" aria-label="Column"><?php foreach ($missing as $k => $lbl): ?><option value="<?= e($k) ?>"><?= e($lbl) ?></option><?php endforeach; ?></select>
      <input type="time" name="slot_time" required aria-label="Time"><input name="reason" required maxlength="255" placeholder="Reason" aria-label="Reason"><button>Fill in</button>
    </form>
    <?php endif; ?>
    <?php if (can('dtr.view')): ?><a class="btn sm primary" href="<?= u('dtr', ['employee_id' => $e_['id'], 'year' => $year, 'month' => $month, 'from_day' => 1, 'to_day' => 31]) ?>">Open &amp; correct</a><?php elseif (!can('review.correct')): ?><span class="muted">view only</span><?php endif; ?>
  </td></tr>
<?php endforeach; ?></table></div>
<?php endif; ?>
