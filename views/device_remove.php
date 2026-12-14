<h1>Remove device</h1>
<div class="card danger-zone">
  <p>You are about to remove the terminal <strong><?= e($dev['name']) ?></strong> (<?= e($dev['model']) ?>, <?= e($dev['ip_address']) ?>:<?= (int) $dev['port'] ?>) from the system.</p>
  <ul>
    <li>It will no longer be a registered terminal: it disappears from the device list, "Sync all", and employee linking, and cannot be tested or synchronised.</li>
    <li>The terminal itself is <strong>not</strong> contacted and keeps its own users and records.</li>
    <li><strong><?= number_format($logs) ?></strong> attendance record(s) already downloaded from it are <strong>kept</strong> and still count in the DTRs they belong to.</li>
    <?php if ($linked): ?><li><?= (int) $linked ?> employee link(s) to this terminal stay on record so those punches stay with the right person.</li><?php endif; ?>
    <li>The saved Comm Key is erased. The same address can be registered again later.</li>
  </ul>
  <p><strong>This cannot be undone from the application.</strong></p>
  <form method="post" action="<?= u('device_delete') ?>"><?= csrf() ?><input type="hidden" name="id" value="<?= (int) $dev['id'] ?>">
    <label>Type the device name <strong><?= e($dev['name']) ?></strong> to confirm: <input name="confirm_name" autocomplete="off" required></label>
    <p><button class="danger" data-confirm="Permanently remove the device &quot;<?= e($dev['name']) ?>&quot;?">Remove device</button> <a href="<?= u('devices') ?>">Cancel</a></p>
  </form>
</div>
