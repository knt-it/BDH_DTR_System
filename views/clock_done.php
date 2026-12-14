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
<main class="kiosk" id="done" data-return="<?= u('clock') ?>">
<?php if ($r['ok'] && $r['type'] !== 'view'): ?>
  <div class="result ok"><div class="tick">&#10003;</div>
    <div class="what"><?= $r['type'] === 'in' ? 'Time in' : 'Time out' ?> recorded</div>
    <div class="when"><?= e(fmt_time($r['time'] ? substr($r['time'], 11, 8) : '')) ?></div>
    <div class="who"><?= e($r['name']) ?></div></div>
<?php elseif ($r['ok']): ?>
  <div class="result view"><div class="who"><?= e($r['name']) ?></div><div>Your punches today</div></div>
<?php else: ?>
  <div class="result bad"><div class="tick">!</div><div class="what"><?= e($r['message'] ?? 'Not recorded.') ?></div><div class="who"><?= e($r['name']) ?></div></div>
<?php endif; ?>
  <section class="card">
    <h2>Today</h2>
    <table class="today">
      <?php foreach ($r['today'] as $p): ?><tr><td><?= e($p['label']) ?></td><td><?= e(fmt_time($p['time'])) ?></td></tr>
      <?php endforeach; if (!$r['today']): ?><tr><td colspan="2" class="muted">No punches yet today.</td></tr><?php endif; ?>
    </table>
  </section>
  <a class="btn primary done" href="<?= u('clock') ?>">Done</a>
  <p class="small muted center">Returning to the start in <span id="count">20</span> seconds.</p>
</main>
<script src="assets/app.js"></script>
<script src="assets/clock.js"></script>
</body></html>
