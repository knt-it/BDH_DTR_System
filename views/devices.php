<h1>Biometric devices</h1>
<p>
<?php if (can('devices.manage')): ?><a class="btn primary" href="<?= u('device_form') ?>">+ Add device</a><?php endif; ?>
<?php if (can('devices.sync') && $rows): ?>
<form method="post" action="<?= u('sync_all') ?>" class="inline"><?= csrf() ?><input type="hidden" name="back" value="devices"><button class="primary">Sync all devices</button></form>
<?php endif; ?></p>
<table>
<tr><th>Name</th><th>Model</th><th>Address</th><th>Status</th><th>Serial / firmware</th><th>Stored logs</th><th>Last sync</th><th></th></tr>
<?php foreach ($rows as $d): ?>
<tr class="<?= $d['is_active'] ? '' : 'dim' ?>">
  <td><?= e($d['name']) ?></td><td><?= $d['is_virtual'] ? 'WEB' : e($d['model']) ?></td><td><?= $d['is_virtual'] ? '-' : e($d['ip_address']) . ':' . (int) $d['port'] . ' <small>(' . e($d['protocol']) . ')</small>' ?></td>
  <td><?= $d['is_virtual'] ? '' : '<span class="badge ' . e($d['last_status']) . '">' . e($d['last_status']) . '</span>' ?><?php if ($d['last_error']): ?><br><small class="muted"><?= e($d['last_error']) ?></small><?php endif; ?></td>
  <td><?= e($d['serial_number']) ?><br><small><?= e($d['firmware_version']) ?></small></td>
  <td><?= number_format((int) $d['stored']) ?><?php if ($d['last_record_count'] !== null): ?><br><small class="muted"><?= number_format((int) $d['last_record_count']) ?> on device</small><?php endif; ?></td>
  <td><?= e($d['last_sync_at'] ?? 'never') ?></td>
  <td><div class="acts">
 <?php if ($d['is_virtual']): ?><em class="muted">Built in (browser clock-in). No terminal to sync.</em>
    <?php else: ?>
    <?php if (can('devices.sync')): ?>
    <form method="post" action="<?= u('device_test') ?>" class="inline"><?= csrf() ?><input type="hidden" name="id" value="<?= (int) $d['id'] ?>"><button class="btn sm">Test connection</button></form>
    <form method="post" action="<?= u('device_sync') ?>" class="inline"><?= csrf() ?><input type="hidden" name="id" value="<?= (int) $d['id'] ?>"><button class="btn sm primary">Sync logs</button></form>
    <?php endif; ?>
    <a class="btn sm" href="<?= u('device_users', ['id' => $d['id']]) ?>">Users</a>
    <?php if (can('devices.manage')): ?><a class="btn sm primary" href="<?= u('device_form', ['id' => $d['id']]) ?>">Edit</a><a class="btn sm danger" href="<?= u('device_remove', ['id' => $d['id']]) ?>">Remove</a><?php endif; ?>
    <?php endif; ?>
  </div></td>
</tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="8" class="muted">No devices configured.</td></tr><?php endif; ?>
</table>
<h2>Recent device errors</h2>
<table><tr><th>When</th><th>Device</th><th>Stage</th><th>Message</th></tr>
<?php foreach ($errors as $x): ?><tr><td><?= e($x['occurred_at']) ?></td><td><?= e($x['device_name']) ?></td><td><?= e($x['stage']) ?></td><td><?= e($x['message']) ?></td></tr>
<?php endforeach; if (!$errors): ?><tr><td colspan="4" class="muted">No errors recorded.</td></tr><?php endif; ?></table>
