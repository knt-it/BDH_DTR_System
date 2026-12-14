<!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Change PIN · <?= e(\App\Services\Branding::name()) ?></title>
<script src="assets/theme.js"></script>
<link rel="stylesheet" href="assets/app.css">
<link rel="stylesheet" href="assets/clock.css">
</head>
<body class="clockpage">
<?php require APP_ROOT . '/views/_icons.php'; ?>
<header class="ckbar">
  <span class="brand"><?= e(\App\Services\Branding::name()) ?></span>
  <button class="iconbtn" type="button" data-theme-toggle aria-label="Toggle dark mode"><span class="theme-moon"><svg class="ic" aria-hidden="true"><use href="#i-moon"/></svg></span><span class="theme-sun"><svg class="ic" aria-hidden="true"><use href="#i-sun"/></svg></span></button>
</header>
<main class="kiosk">
  <section class="card">
    <h2>Change my PIN</h2>
    <?php foreach ($flash as $f): ?><div class="flash <?= e($f['type']) ?>"><?= e($f['message']) ?></div><?php endforeach; ?>
    <?php if ($msg): ?><div class="flash err" role="alert"><?= e($msg) ?></div><?php endif; ?>
    <form method="post" action="<?= u('clock_pin') ?>" autocomplete="off" class="clockform"><?= csrf() ?>
      <label for="employee_id">Employee Device ID
        <input id="employee_id" name="employee_id" required maxlength="40" autocapitalize="off" autocorrect="off" spellcheck="false"></label>
      <label for="pin">Current PIN
        <input id="pin" name="pin" type="password" inputmode="numeric" pattern="[0-9]*" required maxlength="12" autocomplete="current-password"></label>
      <label for="new">New PIN (<?= (int) $minLen ?> to 12 digits)
        <input id="new" name="new" type="password" inputmode="numeric" pattern="[0-9]*" required minlength="<?= (int) $minLen ?>" maxlength="12" autocomplete="new-password"></label>
      <label for="confirm">Repeat new PIN
        <input id="confirm" name="confirm" type="password" inputmode="numeric" pattern="[0-9]*" required maxlength="12" autocomplete="new-password"></label>
      <button class="primary" type="submit">Save PIN</button>
    </form>
  </section>
  <p class="small center"><a href="<?= u('clock') ?>">Back to clock in / out</a></p>
</main>
<script src="assets/app.js"></script>
<script src="assets/clock.js"></script>
</body></html>
