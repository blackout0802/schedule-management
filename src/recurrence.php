<?php
// 繰り返しルール（series）から、各月の具体的な日付を求めて events に展開する。
//
// rule_type:
//   day           毎月 p_day 日。休日なら shift（prev=前営業日 / next=翌営業日 / none=そのまま）
//   weekday_nth   毎月 第 p_nth 週の p_weekday 曜日（p_nth = -1 で最終週）
//   first_bizdays 月初から p_count 営業日（1営業日目〜p_count営業日目の期間）
//   range         毎月 p_day 日〜p_day2 日の期間。bizonly=1 なら営業日だけに切り詰める
//   last_bizday   毎月の最終営業日
//   weekly        毎週・隔週など p_interval 週ごとの p_weekday 曜日（数え始めは p_anchor の週）。休日なら shift。
//                 1か月に何回もあるので、1回分を見分ける印（events.ym）は、月ではなく日付（YYYY-MM-DD）

require_once __DIR__ . '/holidays.php';

const RULE_TYPES = ['day', 'weekday_nth', 'first_bizdays', 'range', 'last_bizday', 'weekly'];

function clamp_day(int $y, int $m, int $d): string
{
    $last = (int)date('t', mktime(0, 0, 0, $m, 1, $y));
    return sprintf('%04d-%02d-%02d', $y, $m, max(1, min($d, $last)));
}

/**
 * 指定した月の発生日を返す。その月に発生しなければ null。
 * @return array{0:string,1:string}|null [開始日, 終了日]
 */
function rule_dates(array $s, int $y, int $m, BizCalendar $cal): ?array
{
    switch ($s['rule_type']) {
        case 'day':
            $d = clamp_day($y, $m, (int)$s['p_day']);
            if ($s['shift'] === 'prev') {
                $d = $cal->shiftBack($d);
            } elseif ($s['shift'] === 'next') {
                $d = $cal->shiftForward($d);
            }
            return [$d, $d];

        case 'weekday_nth':
            $wd = (int)$s['p_weekday'];
            $nth = (int)$s['p_nth'];
            if ($nth === -1) {
                $d = (int)date('t', mktime(0, 0, 0, $m, 1, $y));
                while ((int)date('w', mktime(0, 0, 0, $m, $d, $y)) !== $wd) {
                    $d--;
                }
            } else {
                $first = (int)date('w', mktime(0, 0, 0, $m, 1, $y));
                $d = 1 + (($wd - $first + 7) % 7) + 7 * ($nth - 1);
                if ($d > (int)date('t', mktime(0, 0, 0, $m, 1, $y))) {
                    return null;
                }
            }
            $date = sprintf('%04d-%02d-%02d', $y, $m, $d);
            return [$date, $date];

        case 'first_bizdays':
            $n = max(1, (int)$s['p_count']);
            $cur = sprintf('%04d-%02d-01', $y, $m);
            $start = $end = null;
            $count = 0;
            for ($i = 0; $i < 31; $i++) {
                if ((int)substr($cur, 5, 2) !== $m) {
                    break;
                }
                if ($cal->isBusinessDay($cur)) {
                    $count++;
                    if ($start === null) {
                        $start = $cur;
                    }
                    $end = $cur;
                    if ($count >= $n) {
                        break;
                    }
                }
                $cur = date('Y-m-d', strtotime($cur . ' +1 day'));
            }
            return $start === null ? null : [$start, $end];

        case 'range':
            $from = clamp_day($y, $m, (int)$s['p_day']);
            $to = clamp_day($y, $m, (int)$s['p_day2']);
            if ($to < $from) {
                return null;
            }
            if ((int)$s['bizonly'] === 1) {
                $from = $cal->shiftForward($from);
                $to = $cal->shiftBack($to);
                if ($from > $to || substr($from, 0, 7) !== substr($to, 0, 7)) {
                    return null;
                }
            }
            return [$from, $to];

        case 'last_bizday':
            $d = $cal->shiftBack(clamp_day($y, $m, 31));
            return [$d, $d];
    }
    return null;
}

const WEEKDAY_JA = ['日', '月', '火', '水', '木', '金', '土'];

function rule_label(array $s): string
{
    $shift = ['none' => '', 'prev' => '（休日なら前営業日）', 'next' => '（休日なら翌営業日）'];
    switch ($s['rule_type']) {
        case 'day':
            return '毎月' . (int)$s['p_day'] . '日' . ($shift[$s['shift']] ?? '');
        case 'weekday_nth':
            $n = (int)$s['p_nth'] === -1 ? '最終' : '第' . (int)$s['p_nth'];
            return '毎月 ' . $n . WEEKDAY_JA[(int)$s['p_weekday']] . '曜日';
        case 'first_bizdays':
            return '毎月初の ' . (int)$s['p_count'] . '営業日';
        case 'range':
            return '毎月' . (int)$s['p_day'] . '日〜' . (int)$s['p_day2'] . '日' . ((int)$s['bizonly'] === 1 ? '（営業日のみ）' : '');
        case 'last_bizday':
            return '毎月の最終営業日';
        case 'weekly':
            $iv = max(1, (int)($s['p_interval'] ?? 1));
            $head = $iv === 1 ? '毎週' : ($iv === 2 ? '隔週' : $iv . '週ごと');
            $anchor = ($s['p_anchor'] ?? null) ? '（' . (int)substr($s['p_anchor'], 5, 2) . '/' . (int)substr($s['p_anchor'], 8, 2) . ' の週から）' : '';
            return $head . ' ' . WEEKDAY_JA[(int)$s['p_weekday']] . '曜日' . ($iv > 1 ? $anchor : '') . ($shift[$s['shift']] ?? '');
    }
    return '';
}

/** 毎週・隔週: 今月の初めから $monthsAhead か月先の月末までの発生日 [['ym' => 日付, 'start' => 日付, 'end' => 日付]] */
function weekly_dates(array $s, int $monthsAhead, BizCalendar $cal): array
{
    $wd = (int)$s['p_weekday'];
    $iv = max(1, min(4, (int)($s['p_interval'] ?? 1)));
    $anchor = !empty($s['p_anchor']) ? $s['p_anchor'] : date('Y-m-d');
    $winStart = date('Y-m-01');
    $winEnd = (new DateTime('last day of this month'))->modify("+$monthsAhead month")->format('Y-m-d');
    $a = new DateTimeImmutable($anchor);
    $first = $a->modify('+' . (($wd - (int)$a->format('w') + 7) % 7) . ' day'); // 起点の日以降で、最初の指定の曜日
    $step = 7 * $iv;
    $d = $first;
    if ($d < new DateTimeImmutable($winStart)) { // 今月の初めに近い所まで、まとめて進める
        $skip = (int)floor(((int)$first->diff(new DateTimeImmutable($winStart))->days) / $step);
        $d = $first->modify('+' . ($skip * $step) . ' day');
    }
    $out = [];
    $guard = 0;
    for (; $d->format('Y-m-d') <= $winEnd && $guard < 400; $d = $d->modify("+$step day"), $guard++) {
        $key = $d->format('Y-m-d');
        if ($key < $winStart) {
            continue;
        }
        $date = $key;
        if (!$cal->isBusinessDay($date) && ($wd !== 0 && $wd !== 6)) { // 平日の指定が祝日・会社の休業日に当たったとき
            if ($s['shift'] === 'prev') {
                $date = $cal->shiftBack($date);
            } elseif ($s['shift'] === 'next') {
                $date = $cal->shiftForward($date);
            }
        }
        $out[] = ['ym' => $key, 'start' => $date, 'end' => $date];
    }
    return $out;
}

/** 今月から $monthsAhead か月先までの発生日を返す（保存はしない） */
function series_preview(array $s, int $monthsAhead, BizCalendar $cal): array
{
    if ($s['rule_type'] === 'weekly') {
        return weekly_dates($s, $monthsAhead, $cal);
    }
    $out = [];
    $base = new DateTime('first day of this month');
    for ($i = 0; $i <= $monthsAhead; $i++) {
        $dt = (clone $base)->modify("+$i month");
        $y = (int)$dt->format('Y');
        $m = (int)$dt->format('n');
        $r = rule_dates($s, $y, $m, $cal);
        $out[] = ['ym' => sprintf('%04d-%02d', $y, $m), 'start' => $r ? $r[0] : null, 'end' => $r ? $r[1] : null];
    }
    return $out;
}

/** 本人が丸1日休みの日（日付 => true）。午前・午後の半休は、その日も働くので含めない */
function owner_leave_days(int $ownerId): array
{
    $set = [];
    $from = date('Y-m-01', strtotime('-1 month'));
    foreach (rows("SELECT start_date, end_date FROM events WHERE kind = 'off' AND owner_id = ? AND tag NOT LIKE ? AND end_date >= ?", [$ownerId, '%半休%', $from]) as $e) {
        $n = 0;
        for ($t = strtotime($e['start_date']); $t <= strtotime($e['end_date']) && $n < 400; $t = strtotime('+1 day', $t), $n++) {
            $set[date('Y-m-d', $t)] = true;
        }
    }
    return $set;
}

/**
 * 繰り返し業務の日付から、本人が休みの日を除く（休みを優先）。
 * - 期間のある業務: 先頭・末尾の休みの日を削る。残る営業日が無ければ、その月は作らない（途中の休みの日は、画面で隠す）
 * - 1日だけの業務: 休みの日に当たったら、同じ月の中で、直前の「営業日で休みでない日」に移す。無ければ作らない
 * @return ?array{0:string,1:string}
 */
function apply_leave_priority(string $start, string $end, array $leave, BizCalendar $cal): ?array
{
    if (!$leave) {
        return [$start, $end];
    }
    if ($start === $end) {
        if (!isset($leave[$start])) {
            return [$start, $end];
        }
        $ym = substr($start, 0, 7);
        $d = $start;
        for ($i = 0; $i < 31; $i++) {
            $d = date('Y-m-d', strtotime($d . ' -1 day'));
            if (substr($d, 0, 7) !== $ym) {
                return null;
            }
            if ($cal->isBusinessDay($d) && !isset($leave[$d])) {
                return [$d, $d];
            }
        }
        return null;
    }
    while ($start <= $end && isset($leave[$start])) {
        $start = date('Y-m-d', strtotime($start . ' +1 day'));
    }
    while ($end >= $start && isset($leave[$end])) {
        $end = date('Y-m-d', strtotime($end . ' -1 day'));
    }
    if ($start > $end) {
        return null;
    }
    for ($d = $start; $d <= $end; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
        if ($cal->isBusinessDay($d) && !isset($leave[$d])) {
            return [$start, $end];
        }
    }
    return null;
}

/** その人の繰り返し業務を、休みを優先して組み直す */
function rematerialize_owner(int $ownerId): int
{
    $cal = BizCalendar::fromDb();
    $n = 0;
    foreach (rows('SELECT id FROM series WHERE owner_id = ?', [$ownerId]) as $r) {
        $n += materialize_series((int)$r['id'], $cal);
    }
    return $n;
}

/**
 * 1つのルールを今月から12か月先まで events に展開する（何度実行しても同じ結果になる）。
 * - 個別に編集した予定（detached=1）と、スキップ指定した月には触れない
 * - ルールを変更した場合は、未編集の予定が新しい日付に更新される
 */
function materialize_series(int $seriesId, ?BizCalendar $cal = null, int $monthsAhead = 12): int
{
    $s = row('SELECT * FROM series WHERE id = ?', [$seriesId]);
    if (!$s) {
        return 0;
    }
    $cal = $cal ?: BizCalendar::fromDb();
    $skips = array_column(rows('SELECT ym FROM series_skips WHERE series_id = ?', [$seriesId]), 'ym');
    $existing = [];
    foreach (rows('SELECT * FROM events WHERE series_id = ?', [$seriesId]) as $e) {
        $existing[$e['ym']] = $e;
    }
    $changed = 0;
    $thisMonth = date('Y-m');
    $leave = owner_leave_days((int)$s['owner_id']);
    $parts = (string)($s['participants'] ?? ''); // 一緒にやる社員（ルールで選んだ人を、各回の予定に写す）
    foreach (series_preview($s, $monthsAhead, $cal) as $p) {
        $ym = $p['ym'];
        if ($p['start'] !== null && $s['rule_type'] === 'weekly') { // 毎週・隔週は、本人が休みの日なら、その回だけ作らない（別の日へは動かさない）
            if (isset($leave[$p['start']])) {
                $p['start'] = $p['end'] = null;
            }
        } elseif ($p['start'] !== null) { // 本人が休みの日は、繰り返し業務の日にしない（休みを優先）
            $adj = apply_leave_priority($p['start'], $p['end'], $leave, $cal);
            $p['start'] = $adj ? $adj[0] : null;
            $p['end'] = $adj ? $adj[1] : null;
        }
        $ev = $existing[$ym] ?? null;
        if (in_array($ym, $skips, true) || ($ev && (int)$ev['detached'] === 1)) {
            continue;
        }
        if ($p['start'] === null) {
            if ($ev) {
                q('DELETE FROM events WHERE id = ?', [$ev['id']]);
                $changed++;
            }
            continue;
        }
        if ($ev) {
            if ($ev['start_date'] !== $p['start'] || $ev['end_date'] !== $p['end'] || $ev['title'] !== $s['title']
                || $ev['tag'] !== $s['tag'] || $ev['start_time'] !== $s['start_time'] || $ev['end_time'] !== $s['end_time']
                || (string)($ev['participants'] ?? '') !== $parts || (int)$ev['owner_id'] !== (int)$s['owner_id']) {
                q('UPDATE events SET owner_id=?, title=?, tag=?, start_date=?, end_date=?, start_time=?, end_time=?, participants=?, updated_at=? WHERE id=?', [
                    $s['owner_id'], $s['title'], $s['tag'], $p['start'], $p['end'], $s['start_time'], $s['end_time'], $parts, now_str(), $ev['id'],
                ]);
                if (($ev['todo_id'] ?? null) !== null) { // その回に結びついた ToDo の件名・分類も、ルールに合わせる（自動で作ったものは、期限日も、その回の日付に）
                    q('UPDATE todos SET title = ?, tag = ? WHERE id = ? AND owner_id = ?', [$s['title'], $s['tag'], $ev['todo_id'], $s['owner_id']]);
                    if ((int)($ev['todo_made'] ?? 0) === 1) {
                        q('UPDATE todos SET due_date = ? WHERE id = ? AND done_at IS NULL', [$p['end'], $ev['todo_id']]);
                    }
                }
                $changed++;
            }
        } elseif ($ym >= $thisMonth) {
            q('INSERT INTO events (owner_id,title,kind,tag,start_date,end_date,start_time,end_time,note,family_shared,participants,series_id,ym,detached,created_by,created_at,updated_at)
               VALUES (?,?,?,?,?,?,?,?,?,0,?,?,?,0,?,?,?)', [
                $s['owner_id'], $s['title'], 'work', $s['tag'], $p['start'], $p['end'], $s['start_time'], $s['end_time'], '',
                $parts, $seriesId, $ym, $s['owner_id'], now_str(), now_str(),
            ]);
            $changed++;
        }
    }
    if ($s['rule_type'] === 'weekly') { // ルールを変えて、新しい日付に無くなった今日以降の回（未編集）は、消す
        $keys = [];
        foreach (series_preview($s, $monthsAhead, $cal) as $pp) {
            $keys[$pp['ym']] = true;
        }
        foreach ($existing as $key => $ev) {
            if (isset($keys[$key]) || (int)$ev['detached'] === 1 || in_array($key, $skips, true) || $ev['start_date'] < date('Y-m-d')) {
                continue;
            }
            q('DELETE FROM events WHERE id = ?', [$ev['id']]);
            $changed++;
        }
    }
    if ((int)($s['todo_auto'] ?? 0) === 1) {
        series_make_todos($seriesId);
    }
    return $changed;
}

const SERIES_TODO_DAYS_AHEAD = 14; // 実施日の、この日数前から、ToDoリストに入れる

/**
 * 「毎回ToDoにも入れる」にした繰り返し業務の、各回のToDoを作る。
 * 作るのは、まだ終わっていない（今日以降の）回で、2週間以内に迫ったものだけ（12か月分や、過ぎた週の分が、リストへ並ばないように）。
 * ToDoは「未着手」で、期限日はその回の最終日。同じ回に2度は作らない（作ったあとにToDoを消しても、作り直さない）。
 * 画面を開いたとき・cron・ルールを保存したときに呼ばれる。作った数を返す
 */
function series_make_todos(?int $seriesId = null, ?int $ownerId = null): int
{
    $sql = 'SELECT * FROM series WHERE todo_auto = 1';
    $params = [];
    if ($seriesId !== null) {
        $sql .= ' AND id = ?';
        $params[] = $seriesId;
    }
    if ($ownerId !== null) {
        $sql .= ' AND owner_id = ?';
        $params[] = $ownerId;
    }
    $limit = date('Y-m-d', strtotime('+' . SERIES_TODO_DAYS_AHEAD . ' days'));
    $first = date('Y-m-d'); // 終わった回（きのうまで）には、作らない（毎週の定例で、過ぎた週の分が、まとめて並ばないように）
    $n = 0;
    foreach (rows($sql, $params) as $s) {
        foreach (rows("SELECT * FROM events WHERE series_id = ? AND todo_id IS NULL AND todo_made = 0 AND kind = 'work' AND start_date <= ? AND end_date >= ? ORDER BY start_date, id", [$s['id'], $limit, $first]) as $e) {
            $todo = save_todo(['kind' => 'work', 'title' => $e['title'], 'tag' => $e['tag'], 'note' => '', 'family_shared' => 0, 'due_date' => $e['end_date']], ['id' => (int)$e['owner_id']], null);
            q('UPDATE events SET todo_id = ?, todo_made = 1 WHERE id = ?', [$todo['id'], $e['id']]);
            $n++;
        }
    }
    return $n;
}

function materialize_all(int $monthsAhead = 12): int
{
    $cal = BizCalendar::fromDb();
    $n = 0;
    foreach (rows('SELECT id FROM series') as $r) {
        $n += materialize_series((int)$r['id'], $cal, $monthsAhead);
    }
    return $n;
}

/** ルールを削除する。今日以降の未編集の予定は消し、過去分は通常の予定として残す */
function delete_series(int $seriesId): void
{
    // 自動で作った ToDo のうち、まだ手を付けていない（未着手の）今日以降の回のものは、いっしょに消す
    $mine = "SELECT t.id FROM todos t JOIN events e ON e.todo_id = t.id WHERE e.series_id = ? AND e.detached = 0 AND e.end_date >= ? AND e.todo_made = 1 AND t.done_at IS NULL AND t.doing = 0";
    todo_comments_purge($mine, [$seriesId, date('Y-m-d')]);
    q("DELETE FROM todos WHERE id IN (SELECT id FROM ($mine) AS x)", [$seriesId, date('Y-m-d')]);
    q('DELETE FROM events WHERE series_id = ? AND detached = 0 AND end_date >= ?', [$seriesId, date('Y-m-d')]);
    q('UPDATE events SET series_id = NULL, ym = NULL WHERE series_id = ?', [$seriesId]);
    q('DELETE FROM series_skips WHERE series_id = ?', [$seriesId]);
    q('DELETE FROM series WHERE id = ?', [$seriesId]);
}
