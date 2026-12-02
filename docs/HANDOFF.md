# 引き継ぎメモ（スケジュール管理アプリ）

新しいセッションの最初に、これを読む（CLAUDE.md の `@` で取り込まれる）。最終更新: 2026-12-02。

**このメモの決まり**: ここには「今」だけを書く（上書きする）。各版で入れたものの中身・確かめたこと・テストの落ち方の経緯は `docs/history/年-月.md` に足す（今は `2026-12.md`。12/2 の slim 化までの分は `2026-11.md`）。このメモは 8,000字・CLAUDE.md は 3,000字まで（`php tests/run.php` の最後が見る）。超えそうなら、済んだものを記録へ移す。

## 1. アプリと今の版

- PHP + MariaDB/SQLite の、小さな会社向けのスケジュール管理。画面は日本語。本番 `https://schedule-management.skym.ink/public/index.php`。
- **v1.124.1**（SCHEMA_VERSION 38）。本番ブランチ `claude/intelligent-brahmagupta-qhk963`（GitHub の既定のブランチ。main は無い）。v1.124.x は作業ブランチ `claude/todo-owner-memo-buttons`・`claude/todo-who-tab` から push（`docs/history/2026-12.md`）。
- 日報の「カレンダーに入れる」「過去の日報」のボタンは一旦隠している（`app.js` の `MEMO_MORE`。戻すときは画面テストも戻す）。
- Hub からの一括ログイン（`public/sso.php`）・段階6（Hub から入った社員はふつうのログインを使えない。管理者・家族は使える）・共通の上の帯（`hub-bar.*`）・家族は一度ログインした端末でログインしたまま（v1.123.0）まで入っている。

## 2. 毎回の進め方（ユーザーとの約束）

- 作業は手元の clone で（`docs/WORKFLOW.md`）。始めに `git fetch` し、本番ブランチの最新から作業ブランチ `claude/<内容>` を作る。1つの作業ブランチは1台の PC だけで触る。SessionStart フック（`tools/git-sync-check.sh`）の知らせが出たら、作業の前に片付ける。
- **作業ブランチ（`claude/**`）に push すると、自動で PR（`auto-pr`）→ push 側のテスト成功で自動マージ（`auto-merge`）→ 本番ブランチのテストと反映まで進む。手でマージしない。** まだ出したくないときは、手元でコミットだけにするか、PR を下書きにする。細かいものはためて、区切りごとにまとめて push する（push のたびに約15分の CI）。
- 出す前の確認（2026-10-22 の約束）: ①変えた関数・CSS・API の使い道を `grep` で洗い出し、業務版・プライベート版・共有ページ（会社用／家族用）・家族のアカウント・スマホ幅・ダーク・リスト表示を確かめる ②既存のテストを飛ばしたり弱めたりしない（仕様の変更ならテストを直して理由を書く）③新しい動きには新しいテスト ④反映（`deploy`）の成功まで見る。時々落ちるテストと言えるときだけ、落ちたジョブを1回だけやり直す。
- 手元では関係するテストだけ流し、全部の画面テストは更新が3回ほどたまったらユーザーに聞いて流す。待つときは、こまめに見ない（終わるころに1回）。
- **Slack のテストは、本当に必要なとき以外は流さない**（2026-11-09）。手元で全部を流すときは `sl` を外す: `bash tests/e2e/run.sh $(bash tests/e2e/run.sh --list | tr ' ' '\n' | grep -v -x sl)`。本番の Slack にテスト送信を頼まない。
- `src/version.php` の `APP_VERSION` を上げる。表を変えたら `SCHEMA_VERSION` も（`migrate_schema`）。返事は日本語で「変えたこと／確かめたこと／確かめていないこと」。

## 3. 自動デプロイで間違えやすいこと

- `.github/workflows/test.yml`: unit（PHP 7.4/8.1/8.3）・mariadb・compat・e2e がすべて通ったときだけ `deploy`（FTPS）。`pull_request` では流さない。作業ブランチで文書だけを変えたときは e2e を飛ばす（本番ブランチではいつも流す）。
- `GITHUB_TOKEN` でのマージでは本番ブランチのワークフローが動かないので、`auto-merge` が `gh workflow run tests --ref <本番ブランチ>` で始める。
- 反映するのは一番上の `.htaccess` と `public/ src/ sql/ bin/`（`tools/stage_deploy.py`）。**一番上の `.htaccess` を反映から外さない**（サーバーから消えて `config.php` が見える）。サーバーの `.ftp-deploy-sync-state-schedule.json` は消さない。
- 本番の cron は notify（10分おき）の1つだけ（Slack の朝・夕方・自動バックアップ・繰り返し業務の作成）。FTP やサーバーのパスワードを変えたら、GitHub の Secrets もユーザーが直す。

## 4. 技術メモ

- `public/assets/app.js` 1本（ES5 の IIFE。**アロー関数・テンプレートリテラルは使わない**）。補助は `el()` `api()` `store()` `openModal`。外の部品は `public/assets/vendor/` だけ（PDF.js 4.10.38）。
- 家族のアカウント: `users.role = 'family'`・`family_of`。使える API は `FAMILY_ALLOWED_ACTIONS` だけ。家族には Hub のメニューを出さない。家族の招待のログインは `login.php?sso=family`（Hub へ移らない）。
- 上の帯の部品 `public/assets/hub-bar.js`・`hub-bar.css` は **Hub が元**（写して置く。直すときは Hub を直して写す）。「アプリ ▾」の並びは `src/bootstrap.php` の `portal_apps`（Hub の `default_apps` と同じに保つ）。名前は Hub になったが、`portal_*` の設定・表・関数の名前は変えていない。Hub の鍵を作り直したら `portal_pubkey` も直す。

## 5. テスト

- PHP 単体: `php tests/run.php`（SQLite。925件）。MariaDB の手順は `docs/history/2026-11.md` の 5。
- 画面: `bash tests/e2e/run.sh`（全部 約11分）／`bash tests/e2e/run.sh appnav fam`（指定）。`E2E_SHOW=1` で `PAGEERR` も見る。メニューは閉じても DOM に残る（`:visible` で見る）。
- **この Mac**: 作業の場所は `~/Documents/hub/apps/schedule-management`。PHP は 8.3 で流す（`export PATH=/opt/homebrew/opt/php@8.3/bin:$PATH`。8.5 だと `src/slack.php` の非推奨警告が API の返事に混ざって落ちる）。その回で最初にログインする画面テストが `.cal` 待ちで落ちることがある（2本目から通る）。`add`・`lk`・`sc`・`sl`・`memo5`・`tdimg`・`adm-mobile` は、変更の前の版でも落ちる（この Mac の都合・日付）。
- 日付で落ちるテストに注意（月末・12月・土日・UTC と JST の境目）。日付を決め打ちせず、その月の平日を探す・今日から数える。テストで作った予定は後始末する。
- 会社用 Windows の PC: セキュリティのソフトが `tests/e2e/lib/seed.php` を消すので、`%TEMP%` の下の `git worktree` か、seed の写しで流す（`seed.php` をコミットに入れない）。

## 6. 残っていること

- **v1.125.0（アカウントを Hub に一本化。Hub の `docs/DESIGN.md` の 12）は、手元の `claude/hub-account` にコミットしただけ（12/2。push すると本番まで進む）**。いない人は Hub から初めて入ったときに作る・役割（Hub の管理者→管理者、ほか→一般）と名前を入るたびに Hub にそろえる・家族のメールは結びつけない（`family`）・止めた人は `stopped`・5分ごとに Hub に聞き直す（`current_user` → `sso_hub_revoked`）。本番に出すと、Hub で社員の人が1人、管理者から一般に下がり、Hub の名前には姓と名の間の空白が無いので、名前の空白が消える。どうするかをユーザーに聞いてから push する（`docs/history/2026-12.md`）。
- ユーザーの実機確認待ち: 段階6（Hub から入った社員がログインの画面から入れない）・v1.123.0（家族の端末で、一度 `login.php?sso=family` から入れば、そのあとログインなしで開ける）・年間計画の PDF 取り込み（v1.115.0）・v1.103.0〜v1.108.0 の一部（`docs/history/2026-11.md` の 6）。
- Playwright を Ubuntu 26.04 に対応した版へ上げるときは、CI の e2e の `runs-on: ubuntu-24.04` を見直す。PHP 8.5 への対応（`$http_response_header`）はまだ。
- 家族のアカウントの範囲（入力は自分の予定だけ・最大5人・再発行は持ち主）が足りるかは、使ってみてから。
