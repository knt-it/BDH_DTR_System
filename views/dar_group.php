<?php
/** @var array $g @var ?array $emp @var list<array> $tasks @var list<array> $employees @var list<string> $departments */
use App\Services\DarService;
use App\Services\EmployeeService;
$np = $emp ? strtolower((string) $emp['employment_status']) !== 'permanent' : true;
?>
<h1><?= e($g['name']) ?></h1>
<p class="muted"><?= $g['scope'] === 'employee' ? e($emp ? EmployeeService::displayName($emp) : '?') : 'Department: ' . e($g['department']) ?> &middot; <?= e(DarService::describePeriod($g)) ?> &middot; <?= count($tasks) ?> task<?= count($tasks) === 1 ? '' : 's' ?>
  <?php if ($emp && !$np): ?><br><b>Permanent employee:</b> the CS Form 48 has no accomplishment column, so nothing is printed.<?php endif; ?>
  &middot; <a href="<?= u('dar') ?>">All groups</a></p>

<div class="card"><h3>Tasks</h3>
<?php if (!$tasks): ?><p class="muted">No tasks yet.</p><?php endif; ?>
<?php foreach ($tasks as $t): ?>
  <div class="taskrow">
    <form method="post" action="<?= u('dar_task') ?>" class="edit"><?= csrf() ?><input type="hidden" name="act" value="save"><input type="hidden" name="group_id" value="<?= (int) $g['id'] ?>"><input type="hidden" name="task_id" value="<?= (int) $t['id'] ?>">
      <input name="description" value="<?= e($t['description']) ?>" maxlength="<?= DarService::MAX_LEN ?>" required aria-label="Task">
      <input type="date" name="work_date" value="<?= e((string) $t['work_date']) ?>" min="<?= e($g['start_date']) ?>" max="<?= e($g['end_date']) ?>" aria-label="Fixed date (blank = assigned automatically)" title="Blank = placed automatically on a worked day">
      <button>Save</button></form>
    <form method="post" action="<?= u('dar_task') ?>" class="inline"><?= csrf() ?><input type="hidden" name="act" value="delete"><input type="hidden" name="group_id" value="<?= (int) $g['id'] ?>"><input type="hidden" name="task_id" value="<?= (int) $t['id'] ?>"><button class="link" data-confirm="Delete this task?">Delete</button></form>
  </div>
<?php endforeach; ?>
</div>

<form method="post" action="<?= u('dar_task') ?>" class="card form2"><?= csrf() ?><input type="hidden" name="act" value="add"><input type="hidden" name="group_id" value="<?= (int) $g['id'] ?>">
  <h3 class="wide">Add tasks to this group</h3>
  <label class="wide">One per line <small class="muted">(optionally <code>YYYY-MM-DD | text</code> to fix the day)</small><textarea name="tasks" rows="5" required></textarea></label>
  <div class="wide"><button class="primary">Add to group</button></div>
</form>

<form method="post" action="<?= u('dar_group_save') ?>" class="card form2"><?= csrf() ?><input type="hidden" name="id" value="<?= (int) $g['id'] ?>">
  <h3 class="wide">Group settings</h3>
  <label class="wide">Name <input name="name" maxlength="120" value="<?= e($g['name']) ?>"></label>
  <label class="wide">Assign to <select name="scope" data-dar-scope><option value="employee" <?= $g['scope'] === 'employee' ? 'selected' : '' ?>>One employee</option><option value="department" <?= $g['scope'] === 'department' ? 'selected' : '' ?>>A department</option></select></label>
  <label data-for-scope="employee" class="wide">Employee <select name="employee_id"><option value="">Choose...</option><?php foreach ($employees as $x): ?><option value="<?= (int) $x['id'] ?>" <?= (int) $g['employee_id'] === (int) $x['id'] ? 'selected' : '' ?>><?= e(EmployeeService::displayName($x)) ?></option><?php endforeach; ?></select></label>
  <label data-for-scope="department" class="wide hidden">Department <select name="department"><option value="">Choose...</option><?php foreach ($departments as $d): ?><option <?= (string) $g['department'] === $d ? 'selected' : '' ?>><?= e($d) ?></option><?php endforeach; ?></select></label>
  <label>First date <input type="date" name="start_date" required value="<?= e($g['start_date']) ?>"></label>
  <label>Last date <input type="date" name="end_date" required value="<?= e($g['end_date']) ?>"></label>
  <div class="wide"><button class="primary">Save settings</button></div>
</form>
<form method="post" action="<?= u('dar_delete') ?>"><?= csrf() ?><input type="hidden" name="id" value="<?= (int) $g['id'] ?>"><button data-confirm="Delete this group and all its tasks?">Delete group</button></form>
