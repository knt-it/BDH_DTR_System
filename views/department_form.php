<?php
/** @var array $d @var list<array> $employees @var list<int> $members */
use App\Services\EmployeeService;
$id = (int) $d['id'];
?>
<div class="crumbs"><a href="<?= u('departments') ?>">Departments</a><svg class="ic" aria-hidden="true"><use href="#i-chev"/></svg><span><?= $id ? e($d['name']) : 'New' ?></span></div>
<div class="pagehead"><div><h1><?= $id ? e($d['name']) : 'Add department' ?></h1><?php if ($id): ?><p><?= count($members) ?> employee(s) assigned</p><?php endif; ?></div></div>

<form method="post" action="<?= u('department_save') ?>" class="card form2"><?= csrf() ?><input type="hidden" name="id" value="<?= $id ?>">
  <label>Department / office name * <input name="name" required maxlength="120" value="<?= e($d['name']) ?>">
    <?php if ($id): ?><small class="muted">Renaming also updates the employees, accomplishment report groups and supervisor assignments that use this name.</small><?php endif; ?></label>
  <label>Description <input name="description" maxlength="255" value="<?= e($d['description'] ?? '') ?>"></label>
  <div class="wide"><button class="primary"><?= $id ? 'Save changes' : 'Add department' ?></button> <a href="<?= u('departments') ?>">Back</a></div>
</form>

<?php if ($id): ?>
<form method="post" action="<?= u('department_members') ?>" class="card"><?= csrf() ?><input type="hidden" name="id" value="<?= $id ?>">
  <h2>Employees in this department</h2>
  <p class="muted">Tick the employees who belong here. Ticking someone who is in another department moves them; unticking removes them from this one.</p>
  <label><span><input type="checkbox" data-checkall="employee_ids[]"> Select all</span></label>
  <div class="bulklist">
  <?php foreach ($employees as $e): $nm = EmployeeService::displayName($e); $in = in_array((int) $e['id'], $members, true); $other = !$in && trim((string) ($e['department'] ?? '')) !== ''; ?>
    <label><span><input type="checkbox" name="employee_ids[]" value="<?= (int) $e['id'] ?>" <?= $in ? 'checked' : '' ?>> <?= e($nm) ?> <small class="muted">· ID <?= e($e['employee_device_id']) ?><?= $other ? ' · now in ' . e($e['department']) : '' ?><?= empty($e['is_active']) ? ' · inactive' : '' ?></small></span></label>
  <?php endforeach; if (!$employees): ?><p class="muted">No employees yet.</p><?php endif; ?>
  </div>
  <button class="primary">Save employees</button>
</form>

<form method="post" action="<?= u('department_delete') ?>" class="card danger-zone"><?= csrf() ?><input type="hidden" name="id" value="<?= $id ?>">
  <h2>Delete department</h2>
  <p class="muted">Removes this department from the list. Its employees are kept but left without a department, and supervisor assignments to it are removed.</p>
  <button class="danger" data-confirm="Delete the department &quot;<?= e($d['name']) ?>&quot;? Its employees will have no department.">Delete department</button>
</form>
<?php endif; ?>
