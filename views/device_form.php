<?php $id = (int) ($dev['id'] ?? 0); ?>
<h1><?= $id ? 'Edit device' : 'Add device' ?></h1>
<form method="post" action="<?= u('device_save') ?>" class="card form2" autocomplete="off"><?= csrf() ?><input type="hidden" name="id" value="<?= $id ?>">
  <label>Name * <input name="name" required maxlength="80" value="<?= e($dev['name']) ?>" placeholder="Main entrance"></label>
  <label>Model <select name="model"><?php foreach (['WL20', 'K30', 'OTHER'] as $m): ?><option <?= $dev['model'] === $m ? 'selected' : '' ?>><?= $m ?></option><?php endforeach; ?></select></label>
  <label>IP address * <input name="ip_address" required value="<?= e($dev['ip_address']) ?>" placeholder="192.168.1.201" inputmode="decimal"></label>
  <label>Port <input type="number" name="port" min="1" max="65535" value="<?= (int) $dev['port'] ?>"></label>
  <label>Protocol <select name="protocol"><option value="tcp" <?= $dev['protocol'] === 'tcp' ? 'selected' : '' ?>>TCP (recommended)</option><option value="udp" <?= $dev['protocol'] === 'udp' ? 'selected' : '' ?>>UDP (older firmware)</option></select></label>
  <label>Timeout (seconds) <input type="number" name="timeout_sec" min="2" max="60" value="<?= (int) $dev['timeout_sec'] ?>"></label>
  <label>Comm Key (device password, 0 / blank = none) <input type="password" name="comm_key" inputmode="numeric" placeholder="<?= $dev['comm_key_enc'] ? '(stored - leave blank to keep)' : '' ?>"></label>
  <?php if ($dev['comm_key_enc']): ?><label><input type="checkbox" name="clear_key" value="1"> Remove stored Comm Key</label><?php endif; ?>
  <label><input type="checkbox" name="is_active" value="1" <?= $dev['is_active'] ? 'checked' : '' ?>> Active (included in "Sync all")</label>
  <div class="wide"><button class="primary">Save</button> <a href="<?= u('devices') ?>">Cancel</a></div>
</form>
<p class="muted">The Comm Key is stored encrypted. On the terminal it is under Menu &rarr; Comm. &rarr; Security (Comm Key). Make sure the terminal's date and time are correct: punches are stored exactly as the device recorded them.</p>
