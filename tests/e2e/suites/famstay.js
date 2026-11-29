// 家族のアカウント: 一度ログインした端末では、ログインなしで開ける（v1.123.0）。家族は Hub のアカウントを持たないので、ログインの画面から Hub へ移らない
// Hub の仕組みを使うには確かめる鍵が要るので、このテストのあいだだけ、設定に仮の鍵を書く（終わったら元に戻す）。Hub（https://…skym.ink）は、ブラウザの中で受け止める
const { chromium } = require(process.env.NODE_PATH + '/playwright');
const fs = require('fs');
const { CONFIG } = require('../lib/env');
let fails = 0; const ok = (n, c, x) => { console.log((c ? 'OK  ' : 'NG  ') + n + (!c && x !== undefined ? '  → ' + JSON.stringify(x).slice(0, 300) : '')); if (!c) fails++; };
const BASE = 'http://127.0.0.1:8099/';
const orig = fs.readFileSync(CONFIG, 'utf8');
(async () => {
  let b;
  try {
    fs.writeFileSync(CONFIG, orig.replace("'portal_pubkey' => ''", "'portal_pubkey' => '" + Buffer.alloc(32, 7).toString('base64') + "'"));
    await new Promise(r => setTimeout(r, 3000)); // PHP の opcache は、ファイルの変更を最大2秒見ない（revalidate_freq）ので、待ってから使う
    b = await chromium.launch();
    const mk = async () => {
      const c = await b.newContext({ viewport: { width: 1280, height: 900 } });
      await c.route(/^https:\/\/([a-z-]+\.)?skym\.ink\//, r => r.fulfill({ status: 200, contentType: 'text/html', body: '<!doctype html><title>hub-stub</title><p>hub-stub</p>' }));
      const p = await c.newPage(); p.on('pageerror', e => { if (!/skym\.ink/.test(p.url())) console.log('PAGEERR', e.message); }); p.on('dialog', d => d.accept()); return [c, p]; // Hub の代わりの画面（ブラウザの中で受け止めたもの）のエラーは、このアプリのものではないので出さない
    };
    const api = (p, action, body) => p.evaluate(async ([action, body]) => { const me = await (await fetch('api.php?action=me')).json(); const r = await fetch('api.php?action=' + action, body === undefined ? {} : { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': me.csrf }, body: JSON.stringify(body) }); let j = null; try { j = await r.json(); } catch (e) { } return { status: r.status, j }; }, [action, body]);
    const formLogin = async (p, url, em, pw) => {
      await p.goto(BASE + url); await p.fill('input[name=email]', em); await p.fill('input[name=password]', pw);
      await Promise.all([p.waitForLoadState('load'), p.click('button[type=submit]')]);
    };

    // 持ち主（山田。まだ Hub から入っていない社員）が、家族を招待する
    const [, y] = await mk();
    await formLogin(y, 'login.php?sso=out', 'yamada@example.com', 'yamadapass1');
    const add = await api(y, 'family_add', { name: '山田 妻', email: 'stay@example.com', send_mail: true });
    const tmpPw = add.j && add.j.password;
    ok('家族を招待できる', add.status === 200 && !!tmpPw, add);
    const mail = fs.readFileSync(process.env.E2E_MAIL_LOG, 'utf8');
    ok('招待のメールのログインのページは、Hub へ移らない形（?sso=family）', mail.includes('https://example.com/schedule/login.php?sso=family'), mail.slice(-600));

    // 社員の端末（何もない端末）: ログインの画面は、これまでどおり Hub へ移る
    const [, e] = await mk();
    await e.goto(BASE + 'login.php'); await e.waitForTimeout(500);
    ok('何もない端末では、ログインの画面から Hub へ移る（社員は、これまでどおり）', /skym\.ink/.test(e.url()), e.url());

    // 家族の端末: 招待のメールのリンクから入る → 最初のパスワードの変更
    const [fc, f] = await mk();
    await formLogin(f, 'login.php?sso=family', 'stay@example.com', tmpPw);
    ok('招待のメールのリンクから、家族がログインできる', f.url().includes('index.php'), f.url());
    const ch = await api(f, 'password_change', { current_password: tmpPw, new_password: 'family-pass-1' });
    ok('家族が、最初のパスワードを変えられる', ch.status === 200, ch);
    const ck = await fc.cookies();
    const fam = ck.find(c => c.name === 'sched_fam');
    ok('家族の端末には、ログインしたままにするクッキー（HttpOnly・1年ほど）', !!fam && fam.httpOnly && fam.expires * 1000 - Date.now() > 360 * 86400 * 1000, ck.map(c => [c.name, c.httpOnly, c.expires]));

    // ブラウザを閉じた（セッションが切れた）ことにする → ログインなしで、カレンダーが出る
    await fc.clearCookies({ name: 'schedsess' });
    await f.goto(BASE + 'index.php'); await f.waitForSelector('.cal', { timeout: 15000 }).catch(() => null);
    ok('セッションが切れても、家族の端末ではログインなしでカレンダーが出る', f.url().includes('index.php') && (await f.locator('.cal').count()) > 0 && (await f.locator('.fam-pill').count()) === 1, f.url());
    await f.goto(BASE); await f.waitForTimeout(300);
    ok('アプリの一番上の URL からも、そのまま入れる', !/skym\.ink|login\.php/.test(f.url()), f.url());

    // ログアウト → 次にログインの画面を開いても、Hub へ移らない（家族は Hub のアカウントを持たない）
    await f.goto(BASE + 'index.php'); await f.waitForSelector('.cal');
    await f.evaluate(async () => { const me = await (await fetch('api.php?action=me')).json(); const fd = new FormData(); fd.append('csrf', me.csrf); await fetch('logout.php', { method: 'POST', body: fd }); });
    await f.goto(BASE + 'index.php'); await f.waitForTimeout(500);
    ok('ログアウトしたあとは、ログインなしでは入れない', f.url().includes('login.php'), f.url());
    ok('ログアウトしたあとも、家族の端末では、ログインの画面から Hub へ移らない', f.url().includes('login.php') && (await f.locator('input[name=password]').count()) === 1, f.url());
    await formLogin(f, 'login.php', 'stay@example.com', 'family-pass-1');
    ok('家族の端末では、ふつうのログインで入り直せる', f.url().includes('index.php'), f.url());
  } catch (err) {
    console.log('NG  例外', err && err.message); fails++;
  } finally {
    fs.writeFileSync(CONFIG, orig);
    await new Promise(r => setTimeout(r, 3000)); // 次のテストが、元に戻した設定を読めるように（待たないと、次の fldel のログインが Hub へ移って落ちた）
    if (b) await b.close();
    process.exit(fails ? 1 : 0);
  }
})();
