<!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Clock in / out · <?= e(\App\Services\Branding::name()) ?></title>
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
  <section class="card timecard">
    <?php if ($org !== ''): ?><div class="org"><?= e($org) ?></div><?php endif; ?>
    <div id="clock" class="bigclock" data-server-ts="<?= (int) $serverTs ?>" data-tz="<?= e($tz) ?>">--:--:--</div>
    <div id="date" class="date">&nbsp;</div>
  </section>

  <section class="card">
    <h2>Clock in / out</h2>
    <?php foreach ($flash as $f): ?><div class="flash <?= e($f['type']) ?>" role="alert"><?= e($f['message']) ?></div><?php endforeach; ?>
    <form method="post" action="<?= u('clock_submit') ?>" autocomplete="off" class="clockform"><?= csrf() ?>
      <label for="employee_id">Employee Device ID <small class="muted">(your User ID on the terminal)</small>
        <input id="employee_id" name="employee_id" required maxlength="40" autocomplete="username" autocapitalize="off" autocorrect="off" spellcheck="false" autofocus></label>
      <label for="pin">PIN
        <input id="pin" name="pin" type="password" inputmode="numeric" pattern="[0-9]*" required maxlength="12" autocomplete="current-password"></label>
      <div class="btnrow">
        <button name="action" value="in" class="in">Time in</button>
        <button name="action" value="out" class="out">Time out</button>
      </div>
      <button name="action" value="view" class="view" formnovalidate>Show my punches today</button>
    </form>
  </section>
  <p class="small center"><a href="<?= u('clock_pin') ?>">Change my PIN</a> &middot; <a href="<?= u('login') ?>">Staff sign in</a></p>
  <p class="small muted center">Time is recorded by the server clock.</p>
</main>
<script src="assets/app.js"></script>
<script src="assets/clock.js"></script>
</body></html>
