<?php
require_once __DIR__ . '/app_path.php';
require_once SCHEDULE_APP_DIR . '/src/bootstrap.php';
require_once SCHEDULE_APP_DIR . '/src/auth.php';

if (!current_user()) {
    header('Location: login.php');
    exit;
}
$app = cfg('app_name');
$v = @filemtime(__DIR__ . '/assets/app.js') ?: 1; // 更新時にブラウザのキャッシュを避ける
?>
<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
<meta name="robots" content="noindex">
<title><?= h($app) ?></title>
<link rel="stylesheet" href="assets/app.css?v=<?= $v ?>">
<link rel="stylesheet" href="assets/hub-bar.css?v=<?= $v ?>">
<meta name="theme-color" content="#2155d6">
<link rel="manifest" href="manifest.php">
<link rel="icon" type="image/png" href="assets/icons/icon-192.png">
<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="<?= h(mb_substr($app, 0, 12)) ?>">
<script nonce="<?= csp_nonce() ?>">try{localStorage.removeItem('sched.theme')}catch(e){}</script><?php /* 画面の色は端末の設定に合わせる。前に選んだ固定は消す（v1.121.2） */ ?>
</head>
<body>
<script nonce="<?= csp_nonce() ?>">window.SCHEDULE_POLL_MS = <?= (int)poll_ms() ?>; window.SCHEDULE_BUILD = <?= json_encode(app_build()) ?>;</script>
<div id="app" data-csrf="<?= h(csrf_token()) ?>"><p class="muted boot-wait" style="padding:24px">読み込み中…</p></div>
<script src="assets/hub-bar.js?v=<?= $v ?>"></script>
<script src="assets/app.js?v=<?= $v ?>"></script>
</body>
</html>
