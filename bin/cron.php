<?php
// サーバーの cron から毎日実行するスクリプト。
//
//   php bin/cron.php nightly   繰り返し業務を12か月先まで作る（notify が1日1回行うので、登録しなくてよい。今すぐ作りたいときに）
//   php bin/cron.php notify    Slack の朝・夕方の通知（10分おきに実行。送る時刻は、画面の「Slack通知の時間・文面」で決める）。
//                              次の cron までに送る予定があれば、その時刻まで待ってから送る（時刻ちょうどに届く）。
//                              待つ長さは config.php の notify_wait（分。初期値10・0 なら待たない）。--wait=分 で、その回だけ変えられる。
//                              1日1回、自動バックアップと、繰り返し業務を12か月先まで作る処理（nightly と同じ）も行う。cron は、これ1つで足りる
//   php bin/cron.php backup    暗号化した自動バックアップを今すぐ作る（data/backups/）。notify の中でも、毎日3時以降に1回、自動で作る
//   php bin/cron.php morning   今日の休みを Slack へ今すぐ通知（時刻を cron で決める従来の方法。notify を使うなら不要）
//   php bin/cron.php evening   明日の休みを Slack へ今すぐ通知（同上）
//
// cron が使えない場合は、config.php に cron_token を設定し、
//   https://…/bin/cron.php?mode=nightly&token=合言葉
// のように Web から呼ぶこともできます（bin フォルダを公開している場合のみ）。

require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/events.php';
require_once __DIR__ . '/../src/slack.php';
require_once __DIR__ . '/../src/backup.php';
require_once __DIR__ . '/../src/usage.php';

$isCli = PHP_SAPI === 'cli';
if (!$isCli) {
    $token = (string)cfg('cron_token', '');
    if ($token === '' || !hash_equals($token, (string)($_GET['token'] ?? ''))) {
        http_response_code(403);
        exit('forbidden');
    }
    header('Content-Type: text/plain; charset=utf-8');
}
$mode = $isCli ? ($argv[1] ?? 'nightly') : (string)($_GET['mode'] ?? 'nightly');
ensure_schema();
$cal = BizCalendar::fromDb();
$today = date('Y-m-d');

try {
    switch ($mode) {
        case 'nightly':
            echo '繰り返し予定: ' . materialize_all() . " 件を更新しました\n";
            usage_cron_mark('nightly');
            break;
        case 'notify':
            echo implode("\n", array_merge(notify_due(), backup_cron_tasks(), nightly_due()) ?: ['送る通知はありません']) . "\n"; // nightly_due: 1日1回、繰り返し業務を先の月まで作る（nightly の cron は不要）
            usage_cron_mark('notify');
            $wait = (int)cfg('notify_wait', 10); // 分
            foreach ($isCli ? array_slice($argv, 2) : [] as $a) {
                if (preg_match('/^--wait=(\d+)$/', $a, $m)) {
                    $wait = (int)$m[1];
                }
            }
            $wait = max(0, min(15, $wait));
            if ($isCli && $wait > 0) { // Web から呼ぶときは、待たない（タイムアウトするため）
                $out = notify_wait(time(), $wait * 60, function (int $t): int {
                    while (($d = $t - time()) > 0) {
                        sleep(min($d, 30));
                    }
                    db(true); // 長く待つと、データベースの接続が切れていることがあるので、つなぎ直す
                    return time();
                });
                if ($out) {
                    echo implode("\n", $out) . "\n";
                }
            }
            break;
        case 'backup':
            echo '自動バックアップを作成しました: ' . backup_auto_run() . "\n";
            break;
        case 'morning':
            materialize_all();
            if (!$cal->isBusinessDay($today)) {
                echo "営業日ではないため通知しません\n";
                break;
            }
            echo '本日の休み: ' . notify_offs_for_day($today, '本日') . " 件\n";
            break;
        case 'evening':
            $target = evening_target($cal, $today); // 次の営業日（連休の前は前倒し）。今日が休みの日なら送らない
            if ($target === null) {
                echo "今日は営業日ではないため通知しません\n";
                break;
            }
            echo md_ja($target) . 'の休み: ' . notify_offs_for_day($target, '明日', $sent, $today) . " 件\n";
            break;
        default:
            fwrite(STDERR, "mode は nightly / notify / backup / morning / evening のいずれかです\n");
            exit(1);
    }
} catch (Throwable $e) {
    error_log('[schedule cron] ' . $e->getMessage());
    echo 'エラー: ' . $e->getMessage() . "\n";
    exit(1);
}
