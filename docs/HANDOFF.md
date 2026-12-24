# 引き継ぎメモ（スケジュール管理アプリ）

作業を始めるときに読む（質問に答えるだけの回では読まない）。最終更新: 2026-12-24。

**このメモの決まり**: ここには「今」だけを書く（上書きする）。各版で入れたものの中身・確かめたこと・テストの落ち方の経緯は `docs/history/年-月.md` に足す（今は `2026-12.md`。12/2 の slim 化までの分は `2026-11.md`）。毎回の約束は CLAUDE.md、反映・CI の注意は `docs/WORKFLOW.md` の 7、PC ごとの事情は同じく 6 に置く。このメモは 8,000字まで（`php tests/run.php` の最後が見る）。超えそうなら、済んだものを記録へ移す。

## 1. アプリと今の版

- PHP + MariaDB/SQLite の、小さな会社向けのスケジュール管理。画面は日本語。本番 `https://schedule-management.skym.ink/public/index.php`。
- **v1.127.1**（12/24。休みの最初の選択を調整休にした）。v1.127.0 は（12/23。繰り返し業務のルールに「一緒にやる人」を足した。SCHEMA_VERSION 39。`docs/history/2026-12.md`）。v1.126.2 は「アプリ ▾」に注文書・契約書を足した。v1.126.1 は（Slack の夕方の通知を連休でまとめる: 金曜・連休の前の日に連休明けの分を前倒し（見出しは【月曜のお休み】のように曜日）・休みの日には送らない・3日以上続く休みに「〜まで休み・残りN日」。12/8。`docs/history/2026-12.md`）。本番ブランチ `claude/intelligent-brahmagupta-qhk963`。
- 日報の「カレンダーに入れる」「過去の日報」のボタンは一旦隠している（`app.js` の `MEMO_MORE`。戻すときは画面テストも戻す）。
- Hub からの一括ログイン（`public/sso.php`）・段階6（Hub から入った社員はふつうのログインを使えない。管理者・家族は使える）・共通の上の帯（`hub-bar.*`）・家族は一度ログインした端末でログインしたまま（v1.123.0）・**アカウントの Hub への一本化（v1.125.x。12/3 本番）**まで入っている。一本化: いない人は Hub から初めて入ったときに作る・役割（Hub の管理者→管理者、ほか→一般）と名前を入るたびに Hub にそろえる（社員の管理では権限を変えられない）・家族のメールは結びつけない・5分ごとに Hub に聞き直す（`current_user` → `sso_hub_revoked`）。

## 2. 間違えやすいこと

- `public/assets/app.js` 1本（ES5 の IIFE。**アロー関数・テンプレートリテラルは使わない**）。補助は `el()` `api()` `store()` `openModal`。外の部品は `public/assets/vendor/` だけ（PDF.js 4.10.38）。
- 家族のアカウント: `users.role = 'family'`・`family_of`。使える API は `FAMILY_ALLOWED_ACTIONS` だけ。家族には Hub のメニューを出さない。家族の招待のログインは `login.php?sso=family`（Hub へ移らない）。
- **受け取り口 `public/sso.php` は bootstrap・auth・sso だけを読む**。`src/sso.php` で使う関数が別のファイルにあるときは、`src/sso.php` の頭で読む（v1.125.0 で `audit.php` が無く、Hub から入れなくなった。`tests/run.php` の「受け取り口と同じ読み込み」が見る）。
- 上の帯の部品 `public/assets/hub-bar.js`・`hub-bar.css` は **Hub が元**（写して置く。直すときは Hub を直して写す）。「アプリ ▾」の並びは `src/bootstrap.php` の `portal_apps`（Hub の `default_apps` と同じに保つ）。名前は Hub になったが、`portal_*` の設定・表・関数の名前は変えていない。Hub の鍵を作り直したら `portal_pubkey` も直す。
- テスト: PHP 単体は SQLite で 961件（MariaDB の手順は `docs/history/2026-11.md` の 5）。画面テストは `bash tests/e2e/run.sh appnav fam` のように指定でき、`E2E_SHOW=1` で `PAGEERR` も見る。メニューは閉じても DOM に残る（`:visible` で見る）。
- 日付で落ちるテストに注意（月末・12月・土日・UTC と JST の境目）。日付を決め打ちせず、その月の平日を探す・今日から数える。テストで作った予定は後始末する。

## 3. 残っていること

- ユーザーの実機確認待ち: v1.126.x の連休の通知（次は 12/11（金）20:00 に 12/14（月）の分が「【月曜のお休み】」で届き、12/12・12/13 の夕方には届かない）・段階6（Hub から入った社員がログインの画面から入れない）・v1.123.0（家族の端末で、一度 `login.php?sso=family` から入れば、そのあとログインなしで開ける）・年間計画の PDF 取り込み（v1.115.0）・v1.103.0〜v1.108.0 の一部（`docs/history/2026-11.md` の 6）。
- Playwright を Ubuntu 26.04 に対応した版へ上げるときは、CI の e2e の `runs-on: ubuntu-24.04` を見直す。PHP 8.5 への対応（`$http_response_header`）はまだ。
- 家族のアカウントの範囲（入力は自分の予定だけ・最大5人・再発行は持ち主）が足りるかは、使ってみてから。
