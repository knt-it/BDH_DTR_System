<?php
/** @var list<array> $rows @var array $f @var list<array> $employees @var list<string> $departments */
use App\Services\DarService;
use App\Services\EmployeeService;
?>
<h1>Daily Accomplishment Reports</h1>
<p class="muted">A <b>group</b> holds any number of tasks for an employee or a department. When a <b>non-permanent</b> employee's DTR is generated or printed, every day the employee actually worked gets exactly one task from the group. Choose <b>Sequential</b> (listed order, starting again after the last task) or <b>Random</b> on the DTR page. Tasks are reused as often as needed, so no working day is left blank.</p>
<form method="get" class="filters"><input type="hidden" name="p" value="dar">
  <input name="q" value="<?= e($f['q']) ?>" placeholder="Search group or task text">
  <select name="scope"><option value="">All groups</option><option value="employee" <?= $f['scope'] === 'employee' ? 'selected' : '' ?>>Employee groups</option><option value="department" <?= $f['scope'] === 'department' ? 'selected' : '' ?>>Department groups</option></select>
  <select name="department"><option value="">Any department</option><?php foreach ($departments as $d): ?><option <?= $f['department'] === $d ? 'selected' : '' ?>><?= e($d) ?></option><?php endforeach; ?></select>
  <select name="employee_id"><option value="">Any employee</option><?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>" <?= (int) $f['employee_id'] === (int) $emp['id'] ? 'selected' : '' ?>><?= e(EmployeeService::displayName($emp)) ?></option><?php endforeach; ?></select>
  <label>Month <input type="month" name="month" value="<?= e($f['month']) ?>"></label>
  <button>Filter</button>
  <a class="btn primary" href="<?= u('dar_form') ?>">+ New group</a>
  <a class="btn" href="<?= u('dar_form', ['scope' => 'department']) ?>">+ For a department</a>
</form>
<?php if (!$rows): ?><div class="card"><p class="muted">No groups<?= array_filter($f) ? ' match the filter' : ' yet' ?>. Use <b>+ New group</b> to write the tasks.</p></div><?php else: ?>
<div class="card"><table class="dartable">
<tr><th></th><th>Group</th><th>For</th><th>Period</th><th>Tasks</th><th></th></tr>
<?php foreach ($rows as $r): ?>
<tr>
  <td><input type="checkbox" name="ids[]" value="<?= (int) $r['id'] ?>" form="darbulk" aria-label="Select"></td>
  <td><a href="<?= u('dar_group', ['id' => $r['id']]) ?>"><?= e($r['name']) ?></a></td>
  <td><?= $r['scope'] === 'employee' ? e(EmployeeService::displayName($r)) . ' <small class="muted">' . e($r['employment_status']) . '</small>' : 'Department: ' . e($r['department']) ?></td>
  <td class="nowrap"><?= e(DarService::describePeriod($r)) ?></td>
  <td><?= (int) $r['task_count'] ?><?= $r['pinned_count'] ? ' <small class="muted">(' . (int) $r['pinned_count'] . ' on fixed dates)</small>' : '' ?></td>
  <td class="nowrap"><a class="btn sm primary" href="<?= u('dar_group', ['id' => $r['id']]) ?>">Open / add tasks</a></td>
</tr>
<?php endforeach; ?></table></div>
<form method="post" action="<?= u('dar_reassign') ?>" id="darbulk" class="card form2"><?= csrf() ?>
  <h3 class="wide">With the ticked groups <label class="inline"><input type="checkbox" data-checkall="ids[]"> tick all</label></h3>
  <label>Reassign to <select name="scope" data-dar-scope><option value="employee">An employee</option><option value="department">A whole department</option></select></label>
  <label data-for-scope="employee">Employee <select name="employee_id"><option value="">Choose...</option><?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>"><?= e(EmployeeService::displayName($emp)) ?> (<?= e($emp['employment_status']) ?>)</option><?php endforeach; ?></select></label>
  <label data-for-scope="department" class="hidden">Department <select name="department"><option value="">Choose...</option><?php foreach ($departments as $d): ?><option><?= e($d) ?></option><?php endforeach; ?></select></label>
  <div class="wide"><button class="primary">Reassign ticked</button> <button name="delete_selected" value="1" data-confirm="Delete all ticked groups and their tasks?">Delete ticked</button></div>
</form>
<?php endif; ?>
