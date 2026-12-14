<?php
/** @var array $dev @var list<array> $rows */
$canImport = can('employees.create');
$canDelete = can('devices.manage') && empty($dev['is_virtual']);
$sel = $canImport || $canDelete;
$unlinked = count(array_filter($rows, static fn($r) => !$r['employee_id']));
?>
<h1>Users on <?= e($dev['name']) ?></h1>
<p class="muted">Snapshot taken at the last sync. Run "Sync logs" on the Devices page to refresh. <?= $unlinked ?> of <?= count($rows) ?> user(s) are not linked to any employee.</p>
<?php if ($sel): ?><form method="post" action="<?= u('device_import') ?>"><?= csrf() ?><input type="hidden" name="device_id" value="<?= (int) $dev['id'] ?>">
<?php if ($unlinked): ?><p class="toolbar"><label class="inline"><input type="checkbox" data-checkall="uids[]"> Select all not linked</label>
  <?php if ($canImport): ?><button class="primary">Create employees from the selected device users</button><?php endif; ?>
  <?php if ($canDelete): ?><button class="danger" formaction="<?= u('device_user_delete') ?>" data-confirm="Delete the ticked users from the terminal? Their fingerprints, cards and passwords on the device are removed too. Attendance already stored here is kept. This cannot be undone.">Delete selected from device</button><?php endif; ?></p><?php endif; ?>
<?php endif; ?>
<div class="table-wrap"><table><tr><?php if ($sel): ?><th></th><?php endif; ?><th>Device user ID</th><th>Slot</th><th>Name on device</th><th>Privilege</th><th>Linked employee</th><?php if ($canDelete): ?><th></th><?php endif; ?></tr>
<?php foreach ($rows as $r): ?><tr>
  <?php if ($sel): ?><td><?php if (!$r['employee_id']): ?><input type="checkbox" name="uids[]" value="<?= e($r['device_user_id']) ?>" aria-label="Select <?= e($r['device_user_id']) ?>"><?php endif; ?></td><?php endif; ?>
  <td><?= e($r['device_user_id']) ?></td><td><?= (int) $r['device_uid'] ?></td><td><?= e($r['name']) ?></td><td><?= (int) $r['privilege'] === 14 ? 'Admin' : 'User' ?></td>
  <td><?= $r['employee_id'] ? '<a href="' . u('employee_form', ['id' => $r['employee_id']]) . '">' . e($r['last_name'] . ', ' . $r['first_name']) . '</a>' : '<span class="muted">not linked</span>' ?></td>
  <?php if ($canDelete): ?><td class="rowacts"><?php if (!$r['employee_id'] && (int) $r['privilege'] !== 14): ?><button class="danger" name="one" value="<?= e($r['device_user_id']) ?>" formaction="<?= u('device_user_delete') ?>" data-confirm="Delete user <?= e($r['device_user_id']) ?><?= $r['name'] !== '' ? ' (' . e($r['name']) . ')' : '' ?> from the terminal? Their fingerprints and card on the device are removed too. This cannot be undone.">Delete</button><?php elseif (!$r['employee_id']): ?><small class="muted">device admin</small><?php endif; ?></td><?php endif; ?></tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="7" class="muted">No users cached. Sync this device first.</td></tr><?php endif; ?></table></div>
<?php if ($sel): ?></form><?php endif; ?>
