<?php
/** @var list<array> $rows @var int $unassigned */
?>
<div class="pagehead"><div><h1>Departments</h1><p>Departments / offices and who belongs to each</p></div>
  <a class="btn primary" href="<?= u('department_form') ?>">+ Add department</a></div>
<p class="muted">Each employee belongs to one department. Open a department to rename it, change its employees or delete it. Departments already typed on employee records are listed automatically. <?php if ($unassigned): ?><b><?= (int) $unassigned ?></b> active employee(s) have no department yet.<?php endif; ?></p>
<div class="dirgrid">
<?php foreach ($rows as $r): ?>
  <div class="dircard">
    <div class="head"><?= avatar($r['name']) ?><div><h3><?= e($r['name']) ?></h3><small class="muted"><?= e($r['description'] ?? '') ?: 'No description' ?></small></div></div>
    <div class="meta"><span><b><?= (int) $r['active'] ?></b> active employee(s)</span><?php if ($r['members'] > $r['active']): ?><span><b><?= (int) ($r['members'] - $r['active']) ?></b> inactive</span><?php endif; ?></div>
    <div class="muted"><small><?= $r['preview'] ? e(implode(' · ', $r['preview'])) . ($r['active'] > count($r['preview']) ? ' …' : '') : 'No employees yet' ?></small></div>
    <div class="foot"><small class="muted">Department</small><a class="btn" href="<?= u('department_form', ['id' => $r['id']]) ?>">Manage</a></div>
  </div>
<?php endforeach; if (!$rows): ?><div class="card muted">No departments yet. Use “Add department” to create the first one.</div><?php endif; ?>
</div>
