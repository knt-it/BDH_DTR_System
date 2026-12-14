<?php
/** @var array $g @var list<array> $employees @var list<string> $departments */
use App\Services\DarService;
use App\Services\EmployeeService;
?>
<h1>New accomplishment group</h1>
<p class="muted">A group is a list of accomplishments for one employee (or several) or a department. Write one task per line, as many as you need. Each task is one day's accomplishment: when the DTR is printed, every day the employee actually worked gets exactly one task (listed order repeating, or random), reusing tasks when there are more days than tasks.</p>
<form method="post" action="<?= u('dar_save') ?>" class="card form2"><?= csrf() ?>
  <label class="wide">Group name <small class="muted">(optional)</small><input name="name" maxlength="120" value="<?= e($g['name']) ?>" placeholder="e.g. October records work"></label>
  <label class="wide">Assign to
    <select name="scope" data-dar-scope>
      <option value="employee" <?= $g['scope'] === 'employee' ? 'selected' : '' ?>>One or more employees</option>
      <option value="department" <?= $g['scope'] === 'department' ? 'selected' : '' ?>>All employees of a department</option>
    </select></label>
  <label data-for-scope="employee" class="wide">Employees <small class="muted">(hold Ctrl / Shift to pick several; one group is created for each)</small>
    <select name="employee_ids[]" multiple size="9"><?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>" <?= (int) $g['employee_id'] === (int) $emp['id'] ? 'selected' : '' ?>><?= e(EmployeeService::displayName($emp)) ?> &middot; <?= e($emp['employment_status']) ?><?= $emp['department'] ? ' &middot; ' . e($emp['department']) : '' ?></option><?php endforeach; ?></select></label>
  <label data-for-scope="department" class="wide hidden">Department
    <select name="department"><option value="">Choose...</option><?php foreach ($departments as $d): ?><option <?= (string) $g['department'] === $d ? 'selected' : '' ?>><?= e($d) ?></option><?php endforeach; ?></select></label>
  <label>First date of the period <input type="date" name="start_date" required value="<?= e($g['start_date']) ?>"></label>
  <label>Last date of the period <input type="date" name="end_date" required value="<?= e($g['end_date']) ?>"></label>
  <label class="wide">Tasks * <small class="muted">(one per line, up to <?= DarService::MAX_LEN ?> characters each. To fix a task to a day, start the line with the date and a bar: <code>2026-10-12 | Filed the census forms</code>)</small>
    <textarea name="tasks" rows="10" required></textarea></label>
  <p class="wide muted">Only the DTR of <b>non-permanent</b> employees has an accomplishment column. Every working day gets exactly one task and never stays blank; you can add more tasks to the group later.</p>
  <div class="wide"><button class="primary">Create group</button> <a href="<?= u('dar') ?>">Cancel</a></div>
</form>
