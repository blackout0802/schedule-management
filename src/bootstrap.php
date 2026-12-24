<?php
// 共通の読み込み・設定・DB・小さな便利関数。PHP 7.4 以上で動くように書いています。
define('APP_ROOT', dirname(__DIR__));
require_once __DIR__ . '/version.php';
require_once __DIR__ . '/rooms.php';
require_once __DIR__ . '/inspect.php';

/** 設定ファイル(config.php)の場所 */
function config_file_path(): string
{
    return getenv('SCHEDULE_CONFIG') ?: APP_ROOT . '/config.php';
}

function app_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $file = config_file_path();
        if (!is_file($file)) {
            throw new RuntimeException('config.php が見つかりません。config.sample.php をコピーして作成してください。');
        }
        $defaults = [
            'app_name' => 'スケジュール管理',
            'timezone' => 'Asia/Tokyo',
            'slack_webhook' => '',
            'base_url' => '',
            'mail_from' => '',
            'mail_file' => '',
            'cron_token' => '',
            'poll_seconds' => 20,
            'work_tags' => ['全体会議', '打ち合わせ', '定例業務', '個人作業', 'その他'],
            'off_tags' => ['調整休', '有給', '欠勤', '午前半休', '午後半休'],
            // Hub から自動で入る（src/sso.php）。portal_pubkey が空なら使わない（ふつうのログインだけ）
            'portal_url' => 'https://portal.skym.ink/public/',
            'portal_app_id' => 'schedule',  // Hub のアプリの一覧の id（チケットの aud）
            // Hub の段階6（2026-11-24 ユーザーの選択「B・人ごとに自動で」）: Hub から一度でも入った人は、ふつうのログイン（パスワード）を止める（管理者は除く）。false にすると、全員ふつうのログインもできる（今までどおり）
            'portal_only' => true,
            'portal_pubkey' => 'laBBM9qZRu4Qa2ZefnZYpHzHJShKKEk6N/VSqDkdA9s=', // Hub の「確かめる鍵」（公開鍵。Hub の status の sso_key。2026-11-19 の本番のもの）。秘密ではないので、ここに書いてよい。空にすると使わない
            // 上の帯の「アプリ」（Hub へ戻る・ほかのアプリへ移る。src/sso.php の portal_nav）。Hub の default_apps と同じもの・同じ順にする（全員のアプリを上、経理のアプリを下）。
            // リンク先は sso（受け取り口）があればそれ、なければ url。for = accounting は、Hub で経理か管理者の人だけに出す
            'portal_apps' => [
                ['id' => 'schedule', 'name' => 'スケジュール管理', 'url' => 'https://schedule-management.skym.ink/public/index.php', 'for' => 'all', 'sso' => 'https://schedule-management.skym.ink/public/sso.php'],
                ['id' => 'kinmuhyo', 'name' => '勤務表ツクール', 'url' => 'https://kinmuhyo-auto.skym.ink/', 'for' => 'all', 'sso' => 'https://kinmuhyo-auto.skym.ink/sso.php'], // 2026-11-24 Hub v0.4.1・v0.4.2 で追加。2026-12-01 Hub v0.8.2 にそろえて2番目に
                ['id' => 'password', 'name' => 'パスワード管理', 'url' => 'https://password-manager.skym.ink/public/', 'for' => 'all', 'sso' => 'https://password-manager.skym.ink/public/sso.php'],
                ['id' => 'payroll', 'name' => '給与計算', 'url' => 'https://payroll.skym.ink/', 'for' => 'accounting'],
                ['id' => 'invoice', 'name' => '請求書', 'url' => 'https://skym.ink/invoice/', 'for' => 'accounting'],
                ['id' => 'paperwork', 'name' => '注文書・契約書', 'url' => 'https://skym.ink/paperwork/', 'for' => 'accounting', 'sso' => 'https://skym.ink/paperwork/public/sso.php'], // 2026-12-23 Hub v0.14.0 で追加
            ],
        ];
        $cfg = array_merge($defaults, require $file);
        // 古い版の config.sample.php からコピーした設定に残っている、昔の初期値のままの分類は、新しい初期値に置き換える
        // （自分で変えた分類は、そのまま使う）
        if (in_array($cfg['off_tags'], [['有給', '午前半休', '午後半休', 'その他の休み'], ['有給', '調整休', '午前半休', '午後半休'], ['有給', '調整休', '欠勤', '午前半休', '午後半休']], true)) {
            $cfg['off_tags'] = $defaults['off_tags'];
        }
    }
    return $cfg;
}

/** いま動いているアプリの版（更新のたびに変わる）。開いたままの画面が、更新に気づいて自動で開き直すために使う */
function app_build(): string
{
    return APP_VERSION . '.' . (@filemtime(__DIR__ . '/version.php') ?: 0);
}

/** 画面の自動更新の間隔（ミリ秒）。0 なら自動更新しない */
function poll_ms(): int
{
    $s = (int)cfg('poll_seconds', 20);
    return $s <= 0 ? 0 : max(5, min(600, $s)) * 1000;
}

function cfg(string $key, $default = null)
{
    $c = app_config();
    return array_key_exists($key, $c) ? $c[$key] : $default;
}

date_default_timezone_set((string)(is_file(config_file_path()) ? cfg('timezone', 'Asia/Tokyo') : 'Asia/Tokyo'));

/** データベースの接続。$fresh = true なら、つなぎ直す（cron で長く待ったあと、接続が切れていることがあるため） */
function db(bool $fresh = false): PDO
{
    static $pdo = null;
    if ($fresh) {
        $pdo = null;
    }
    if ($pdo === null) {
        $c = cfg('db');
        $pdo = new PDO($c['dsn'], $c['user'] ?? null, $c['pass'] ?? null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        if (strpos($c['dsn'], 'sqlite') === 0) {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    // 画面に出るデータ（予定・ToDo・繰り返し・休業日・社員）を書き換えたら、更新番号を進める。
    // 開いている画面は、この番号が変わったときだけ、自動で表示を更新する。書き込み処理を足しても入れ忘れが出ないよう、ここで一括して行う
    if (preg_match('/^\s*(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+(?:events|todos|todo_comments|series|series_skips|company_holidays|users|rooms|room_bookings|inspection_items|inspection_runs|inspection_docs)\b/i', $sql)) {
        rev_mark_dirty();
    }
    return $st;
}

/**
 * 更新番号を進めるのは、書き込みのたびではなく、リクエストの最後（応答を返す直前）に1回だけ。
 * ・MySQL は、直前の INSERT のあとに別の文を実行すると lastInsertId() が 0 に戻るため、途中では実行しない
 * ・cron のように書き込みが多い処理でも、増やすのは1回で済む
 */
function rev_mark_dirty(): void
{
    static $registered = false;
    $GLOBALS['schedule_rev_dirty'] = true;
    if (!$registered) {
        $registered = true;
        register_shutdown_function('flush_rev'); // 応答を返す前に flush されなかった場合の保険
    }
}

function flush_rev(): void
{
    if (empty($GLOBALS['schedule_rev_dirty'])) {
        return;
    }
    $GLOBALS['schedule_rev_dirty'] = false;
    bump_rev();
}

/** いまの更新番号（このリクエストで書き込んだ分は、先に反映してから返す） */
function data_rev(): int
{
    flush_rev();
    $st = db()->prepare('SELECT meta_value FROM app_meta WHERE meta_key = ?');
    $st->execute(['rev']);
    $r = $st->fetch();
    return $r ? (int)$r['meta_value'] : 0;
}

function bump_rev(): void
{
    static $busy = false;
    if ($busy) {
        return;
    }
    $busy = true;
    try {
        $st = db()->prepare("UPDATE app_meta SET meta_value = meta_value + 1 WHERE meta_key = 'rev'");
        $st->execute();
        if ($st->rowCount() === 0) {
            try {
                db()->prepare("INSERT INTO app_meta (meta_key, meta_value) VALUES ('rev', '1')")->execute();
            } catch (PDOException $e) {
                // 同時に作られた。そのままで良い
            }
        }
    } catch (PDOException $e) {
        // app_meta がまだ無い古い版からの更新の途中。更新番号は、なくても動く
    } finally {
        $busy = false;
    }
}

function rows(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function row(string $sql, array $params = []): ?array
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}

function now_str(): string
{
    return date('Y-m-d H:i:s');
}

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function valid_date(string $s): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
        return false;
    }
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

function valid_time(string $s): bool
{
    return $s === '' || (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s);
}

function dow_ja(string $date): string
{
    $w = ['日', '月', '火', '水', '木', '金', '土'];
    return $w[(int)date('w', strtotime($date))];
}

/** "2026-10-08" → "10/8（木）" */
function md_ja(string $date): string
{
    $t = strtotime($date);
    return (int)date('n', $t) . '/' . (int)date('j', $t) . '（' . dow_ja($date) . '）';
}

/** schema.*.sql を実行してテーブルを作る（何度実行しても安全） */
function run_schema(): void
{
    $dsn = cfg('db')['dsn'];
    $file = APP_ROOT . '/sql/schema.' . (strpos($dsn, 'sqlite') === 0 ? 'sqlite' : 'mysql') . '.sql';
    $sql = file_get_contents($file);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        db()->exec($stmt);
    }
    migrate_schema();
    migrate_data();
    rooms_seed_defaults(); // 会議室（会議室・応接室）。部屋がまだ1つもないときだけ入れる
}

/**
 * データベースの構造が古ければ、足りないテーブル・列を自動で作る（画面を開いたときと cron の開始時に呼ぶ）。
 * アプリのファイルだけを差し替えて更新しても、データベースの手作業が要らないようにするための仕組み。
 */
function ensure_schema(): void
{
    try {
        $r = row('SELECT meta_value FROM app_meta WHERE meta_key = ?', ['schema_version']);
        $cur = $r ? (int)$r['meta_value'] : 0;
    } catch (PDOException $e) {
        $cur = 0; // app_meta がまだ無い（古い版からの更新）
    }
    if ($cur >= SCHEMA_VERSION) {
        return;
    }
    run_schema();
    if ($cur < 7) {
        // 家族への共有が「プライベート」だけだった版では、業務・休みの共有指定が初期値(1)のまま入っている。
        // 業務・休みは「自分で選んだものだけ共有」にするので、一度だけ全て「共有しない」に戻す（プライベートは触らない）
        q("UPDATE events SET family_shared = 0 WHERE kind IN ('work', 'off')");
        q("UPDATE todos SET family_shared = 0 WHERE kind = 'work'");
    }
    if ($cur < 25) {
        rooms_migrate_v25(); // 小会議室 → 応接室（4名）、大会議室 → 8名
    }
    if ($cur < 26) {
        rooms_migrate_v26(); // 大会議室 → 会議室（6名）、応接室 → 3名。設備の初期値は消す
    }
    q('DELETE FROM app_meta WHERE meta_key = ?', ['schema_version']);
    q('INSERT INTO app_meta (meta_key, meta_value) VALUES (?, ?)', ['schema_version', (string)SCHEMA_VERSION]);
}

/** 休みの分類の名称変更（その他の休み → 調整休）を、登録済みの予定にも反映する。何度実行しても安全 */
function migrate_data(): void
{
    q("UPDATE events SET tag = '調整休' WHERE kind = 'off' AND tag = 'その他の休み'");
}

/** 古いバージョンで作ったテーブルに、後から増えた列を足す（何度実行しても安全） */
function migrate_schema(): void
{
    try {
        db()->query('SELECT must_change_password FROM users LIMIT 1')->fetchAll();
    } catch (PDOException $e) {
        db()->exec('ALTER TABLE users ADD COLUMN must_change_password INTEGER NOT NULL DEFAULT 0');
    }
    foreach (['family_share_off' => 'INTEGER NOT NULL DEFAULT 0', 'family_share_tags' => "VARCHAR(500) NOT NULL DEFAULT ''", 'prefs' => "VARCHAR(500) NOT NULL DEFAULT ''", 'last_login_at' => 'DATETIME NULL', 'last_seen_at' => 'DATETIME NULL', 'family_of' => 'INTEGER NULL', 'private_name' => "VARCHAR(60) NOT NULL DEFAULT ''", 'portal_acc' => 'INTEGER NOT NULL DEFAULT 0', 'portal_linked_at' => 'DATETIME NULL'] as $col => $def) { // portal_linked_at: Hub から初めて入った日時（Hub の段階6。src/sso.php の portal_only）／family_of: 家族のアカウントの持ち主（family.php）／private_name: プライベート版・家族用の画面で使う、自分の名前／portal_acc: Hub で経理か管理者か（上の帯の「アプリ」で経理のアプリを出す。src/sso.php）
        try {
            db()->query("SELECT $col FROM users LIMIT 1")->fetchAll();
        } catch (PDOException $e) {
            db()->exec("ALTER TABLE users ADD COLUMN $col $def");
        }
    }
    foreach ([['series', 'todo_auto'], ['events', 'todo_made']] as $c) { // 繰り返し業務の「毎回ToDoにも入れる」と、自動で作ったToDoの印
        try {
            db()->query("SELECT {$c[1]} FROM {$c[0]} LIMIT 1")->fetchAll();
        } catch (PDOException $e) {
            db()->exec("ALTER TABLE {$c[0]} ADD COLUMN {$c[1]} " . (db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'TINYINT' : 'INTEGER') . ' NOT NULL DEFAULT 0');
        }
    }
    foreach ([['series', 'p_interval', 'INTEGER NOT NULL DEFAULT 1'], ['series', 'p_anchor', 'TEXT NULL']] as $c) { // 毎週・隔週の繰り返し（何週ごと・数え始める日）
        try {
            db()->query("SELECT {$c[1]} FROM {$c[0]} LIMIT 1")->fetchAll();
        } catch (PDOException $e) {
            db()->exec("ALTER TABLE {$c[0]} ADD COLUMN {$c[1]} " . ($c[1] === 'p_anchor' && db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'DATE NULL' : $c[2]));
        }
    }
    if (db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') { // 繰り返しの1回分を見分ける印（ym）は、毎週の繰り返しでは、日付（10文字）
        try {
            db()->exec('ALTER TABLE events MODIFY ym CHAR(10) NULL');
            db()->exec('ALTER TABLE series_skips MODIFY ym CHAR(10) NOT NULL');
        } catch (PDOException $e) {
            error_log('[schedule] ym の拡張に失敗しました: ' . $e->getMessage());
        }
    }
    try { // ToDoの期限日
        db()->query('SELECT due_date FROM todos LIMIT 1')->fetchAll();
    } catch (PDOException $e) {
        db()->exec('ALTER TABLE todos ADD COLUMN due_date ' . (db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'DATE' : 'TEXT') . ' NULL');
    }
    foreach (['events', 'todos'] as $t) {
        try {
            db()->query("SELECT family_shared FROM $t LIMIT 1")->fetchAll();
        } catch (PDOException $e) {
            // 既存のプライベート予定・ToDoは「家族に共有する」(1)が初期値
            db()->exec("ALTER TABLE $t ADD COLUMN family_shared INTEGER NOT NULL DEFAULT 1");
        }
    }
    try {
        db()->query('SELECT done_at FROM todos LIMIT 1')->fetchAll();
    } catch (PDOException $e) {
        db()->exec('ALTER TABLE todos ADD COLUMN done_at DATETIME NULL');
    }
    try {
        db()->query('SELECT important FROM events LIMIT 1')->fetchAll();
    } catch (PDOException $e) {
        db()->exec('ALTER TABLE events ADD COLUMN important INTEGER NOT NULL DEFAULT 0');
    }
    try { // 一緒にやる社員（業務の予定を、社員どうしで共有する。番号をカンマでつなぐ。会議室の予約の参加者と同じ形）
        db()->query('SELECT participants FROM events LIMIT 1')->fetchAll();
    } catch (PDOException $e) {
        db()->exec("ALTER TABLE events ADD COLUMN participants VARCHAR(500) NOT NULL DEFAULT ''");
    }
    try { // 繰り返し業務のルールの「一緒にやる社員」（作られる各回の予定に写す。events.participants と同じ形）。SCHEMA_VERSION 39
        db()->query('SELECT participants FROM series LIMIT 1')->fetchAll();
    } catch (PDOException $e) {
        db()->exec("ALTER TABLE series ADD COLUMN participants VARCHAR(500) NOT NULL DEFAULT ''");
    }
    try { // ToDo を早めに完了して、終了日を完了日に縮めたときの、元の終了日（完了を取り消したら戻す）。SCHEMA_VERSION 31
        db()->query('SELECT end_before_done FROM events LIMIT 1')->fetchAll();
    } catch (PDOException $e) {
        db()->exec('ALTER TABLE events ADD COLUMN end_before_done ' . (db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'DATE NULL' : 'TEXT NULL'));
    }
    try { // 点検項目を登録した人（一般の社員も、年間計画の画面から追加できる。変更・削除は、登録した人と管理者）。SCHEMA_VERSION 33
        db()->query('SELECT created_by FROM inspection_items LIMIT 1')->fetchAll();
    } catch (PDOException $e) {
        db()->exec('ALTER TABLE inspection_items ADD COLUMN created_by ' . (db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INT UNSIGNED' : 'INTEGER') . ' NULL');
    }
    foreach (['doc_id', 'doc_page'] as $col) { // 点検項目を取り込んだ元の資料（inspection_docs）と、そのページ。SCHEMA_VERSION 35
        try {
            db()->query("SELECT $col FROM inspection_items LIMIT 1")->fetchAll();
        } catch (PDOException $e) {
            db()->exec("ALTER TABLE inspection_items ADD COLUMN $col " . ($col === 'doc_id' && db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INT UNSIGNED' : 'INTEGER') . ' NULL');
        }
    }
    try { // プライベートの予定の帯の色（'' = 標準。EVENT_BANDS のどれか）。SCHEMA_VERSION 34
        db()->query('SELECT band FROM events LIMIT 1')->fetchAll();
    } catch (PDOException $e) {
        db()->exec("ALTER TABLE events ADD COLUMN band VARCHAR(10) NOT NULL DEFAULT ''");
    }
    try {
        db()->query('SELECT doing FROM todos LIMIT 1')->fetchAll();
    } catch (PDOException $e) {
        db()->exec('ALTER TABLE todos ADD COLUMN doing INTEGER NOT NULL DEFAULT 0');
    }
    try {
        db()->query('SELECT sort_order FROM todos LIMIT 1')->fetchAll();
    } catch (PDOException $e) {
        db()->exec('ALTER TABLE todos ADD COLUMN sort_order INTEGER NOT NULL DEFAULT 0');
    }
    // ToDoをカレンダーに置いた予定は、元のToDoと結びつける（完了にすると、カレンダー上で取り消し線になる）
    try {
        db()->query('SELECT todo_id FROM events LIMIT 1')->fetchAll();
    } catch (PDOException $e) {
        db()->exec('ALTER TABLE events ADD COLUMN todo_id INTEGER NULL');
    }
    try {
        if (db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $has = db()->query("SHOW INDEX FROM events WHERE Key_name = 'ix_events_todo'")->fetchAll();
            if (!$has) {
                db()->exec('ALTER TABLE events ADD KEY ix_events_todo (todo_id)');
            }
        } else {
            db()->exec('CREATE INDEX IF NOT EXISTS ix_events_todo ON events (todo_id)');
        }
    } catch (PDOException $e) {
        error_log('[schedule] events.todo_id の索引を作れませんでした: ' . $e->getMessage());
    }
    // 会議室の予約: 参加者（社員番号をカンマで並べたもの）と、開始の1時間前の Slack 通知（1=送る）
    foreach (['participants' => "VARCHAR(300) NOT NULL DEFAULT ''", 'notify_pre' => 'TINYINT NOT NULL DEFAULT 1'] as $col => $type) {
        try {
            db()->query("SELECT $col FROM room_bookings LIMIT 1")->fetchAll();
        } catch (PDOException $e) {
            db()->exec('ALTER TABLE room_bookings ADD COLUMN ' . $col . ' ' . (db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? $type : ($col === 'participants' ? "TEXT NOT NULL DEFAULT ''" : 'INTEGER NOT NULL DEFAULT 1')));
        }
    }
    // 家族用の更新履歴に、削除された予定を「取消線」で見せるための、予定の種類と時刻
    foreach (['kind' => 'VARCHAR(10)', 'start_time' => 'VARCHAR(5)', 'end_time' => 'VARCHAR(5)'] as $col => $type) {
        try {
            db()->query("SELECT $col FROM event_log LIMIT 1")->fetchAll();
        } catch (PDOException $e) {
            db()->exec("ALTER TABLE event_log ADD COLUMN $col $type NOT NULL DEFAULT ''");
        }
    }
    // app_meta の値の欄が 100 文字だった版（Slack の送り先を複数登録するには足りない）。MySQL/MariaDB だけ広げる（SQLite の TEXT は制限なし）
    if (db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        try { // 日報は、日付・転記の印がつくので、TEXT(64KB)では足りなくなることがある
            db()->exec('ALTER TABLE memos MODIFY body MEDIUMTEXT NOT NULL');
            db()->exec('ALTER TABLE memo_days MODIFY body MEDIUMTEXT NOT NULL');
        } catch (PDOException $e) {
            error_log('[schedule] 日報の欄の拡張に失敗しました: ' . $e->getMessage());
        }
        try {
            db()->exec('ALTER TABLE app_meta MODIFY meta_value VARCHAR(2000) NOT NULL');
        } catch (PDOException $e) {
            error_log('[schedule] app_meta の拡張に失敗しました: ' . $e->getMessage());
        }
    }
}

/** 画面ごとに作る使い捨ての印。これを付けた <script> だけが動く（外から差し込まれた文字列は動かない） */
function csp_nonce(): string
{
    static $n = null;
    if ($n === null) {
        $n = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    }
    return $n;
}

if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    // 外部のスクリプト・画像・通信・フォーム送信を許さない（画面に紛れ込んだ文字列が悪さをしにくくなる）
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-" . csp_nonce() . "'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
    if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) {
        header('Strict-Transport-Security: max-age=15552000'); // 以後、ブラウザは https でしか開かない（約半年）
    }
}
