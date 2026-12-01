// 自分の休みの出し方（版ごと）: 初めは、どちらも帯（プライベート版の帯は「プライベート版の名前｜休み」。v1.94.0 から）。
// 設定の「休みの出し方」で、版ごとに変えられる。家族用リンク・家族の画面は、持ち主のプライベート版の設定に従う
const { chromium } = require(process.env.NODE_PATH + '/playwright');
const env = require('../lib/env');
const BASE = env.BASE;
let fails = 0; const ok = (n, c, x) => { console.log((c ? 'OK  ' : 'NG  ') + n + (!c && x !== undefined ? '  → ' + JSON.stringify(x).slice(0, 300) : '')); if (!c) fails++; };
const pad = n => String(n).padStart(2, '0');
const ymd = d => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
async function login(b, email, pw) {
  const p = await (await b.newContext({ viewport: { width: 1280, height: 1000 } })).newPage();
  p.on('pageerror', e => console.log('PAGEERR', e.message)); p.on('dialog', d => d.accept());
  await p.goto(BASE + 'login.php'); await p.fill('input[name=email]', email); await p.fill('input[name=password]', pw);
  await Promise.all([p.waitForURL('**/index.php'), p.click('button[type=submit]')]); await p.waitForSelector('.cal');
  return p;
}
const api = (p, a, body) => p.evaluate(async ([a, body]) => { const t = document.getElementById('app').dataset.csrf; const r = await fetch('api.php?action=' + a, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': t }, body: JSON.stringify(body) }); return r.json(); }, [a, body]);
(async () => {
  const b = await chromium.launch();
  const now = new Date(); const day = ymd(new Date(now.getFullYear(), now.getMonth(), 15)); const half = ymd(new Date(now.getFullYear(), now.getMonth(), 16));
  const y = await login(b, 'yamada@example.com', 'yamadapass1'); const s = await login(b, 'suzuki@example.com', 'suzukipass1');
  await api(y, 'event_save', { kind: 'off', title: '', tag: '有給', start: day, end: day, family_shared: 1 });
  await api(y, 'event_save', { kind: 'off', title: '', tag: '午後半休', start: half, end: half, family_shared: 1 });
  await api(s, 'event_save', { kind: 'off', title: '', tag: '有給', start: day, end: day });
  const cell = (p, d) => p.locator('.cell[data-date="' + d + '"]');
  // プライベート版（初期値: 帯。「プライベート版の名前｜休み」。決めていなければ下の名前）
  await y.click('.hb-tab[data-view=me]'); await y.waitForSelector('.bar.off');
  const meBars = await y.locator('.bar.off').allInnerTexts();
  ok('プライベート版: 自分の休みは「下の名前｜休み」の帯（休みの種類は出ない・アイコンは出ない）', meBars.includes('花子｜休み') && !meBars.some(t => t.includes('有給')) && (await y.locator('.offmark').count()) === 0, meBars);
  ok('プライベート版: 半休は「名前｜半休」', meBars.includes('花子｜半休'), meBars);
  await y.screenshot({ path: 'offmark-me.png' });
  // プライベート版の名前を決める（設定の「休みの出し方」）
  ok('名前のメニューには、「プライベート版の名前」は無い（設定の「休みの出し方」にある）', await (async () => { await y.click('#btn-user'); const n = await y.locator('button:has-text("プライベート版の名前")').count(); await y.keyboard.press('Escape'); await y.mouse.click(5, 300); return n === 0; })());
  await y.click('#btn-user'); await y.click('#btn-settings'); await y.waitForSelector('#set-offmark input[name=private_name]');
  ok('設定の「休みの出し方」に「プライベート版の名前」の欄がある（空のときは、下の名前が薄く出る）', (await y.getAttribute('#set-offmark input[name=private_name]', 'placeholder')) === '花子');
  await y.fill('#set-offmark input[name=private_name]', 'はなママ'); await y.locator('#set-offmark').screenshot({ path: 'offmark-set.png' }); await y.click('#set-offmark button:has-text("保存")'); await y.waitForSelector('.toast:has-text("休みの出し方を保存しました")');
  await y.click('button:has-text("カレンダーに戻る")'); await y.waitForSelector('.cal');
  await y.waitForFunction(() => [...document.querySelectorAll('.bar.off')].some(b => b.textContent === 'はなママ｜休み'));
  ok('プライベート版の名前を決めると、「その名前｜休み」になる（会社の名前は変わらない）', (await y.locator('#btn-user').filter({ hasText: '山田 花子' }).count()) === 1);
  // 業務版（初期値: 帯）
  await y.click('.hb-tab[data-view=team]'); await y.waitForSelector('#who-sel'); await y.selectOption('#who-sel', 'all'); await y.waitForFunction(() => document.querySelectorAll('.bar.off').length >= 3).catch(() => {}); // 全社の表示に描き直すのを待つ（前の「自分」の帯が残っていて、早く見てしまうことがある）
  ok('業務版: 初めは、これまでどおり帯（アイコンは出ない）', (await y.locator('.offmark').count()) === 0 && (await y.locator('.bar.off').count()) >= 3);
  // 設定で、版ごとに変える
  await y.click('#btn-user'); await y.click('#btn-settings'); await y.waitForSelector('#set-offmark select[name=offmark_team]');
  ok('設定に「休みの出し方」があり、初めは、どちらも帯が選ばれている', (await y.inputValue('#set-offmark select[name=offmark_team]')) === 'bar' && (await y.inputValue('#set-offmark select[name=offmark_me]')) === 'bar');
  await y.selectOption('#set-offmark select[name=offmark_team]', 'icon'); await y.selectOption('#set-offmark select[name=offmark_me]', 'icon');
  await y.click('#set-offmark button:has-text("保存")'); await y.waitForSelector('.toast:has-text("休みの出し方を保存しました")');
  await y.click('button:has-text("カレンダーに戻る")'); await y.waitForSelector('.cal'); await y.selectOption('#who-sel', 'all'); await y.waitForSelector('.cell[data-date="' + day + '"] .offmark');
  const teamBars = await y.locator('.bar.off').allInnerTexts();
  ok('業務版をアイコンにすると、自分の休みはアイコン、ほかの人の休みは帯のまま', (await cell(y, day).locator('.offmark').count()) === 1 && teamBars.some(t => t.includes('鈴木')) && !teamBars.some(t => t.includes('山田')), teamBars);
  await y.click('.hb-tab[data-view=me]'); await y.waitForSelector('.cell[data-date="' + day + '"] .offmark');
  ok('プライベート版をアイコンにすると、日付の横に「休」のアイコンだけ（休みの帯は出ない）', (await cell(y, day).locator('.offmark').innerText()) === '休' && (await y.locator('.bar.off').count()) === 0);
  ok('プライベート版: 半休は「半休」のアイコン', (await cell(y, half).locator('.offmark').innerText()) === '半休');
  ok('アイコンに、休みの内容の説明（ホバー）が付く', (await cell(y, day).locator('.offmark').getAttribute('title')).includes('有給'));
  await cell(y, day).locator('.offmark').click(); await y.waitForSelector('.modal');
  ok('アイコンを押すと、その休みが開く', (await y.locator('.modal').innerText()).includes('有給'));
  await y.keyboard.press('Escape'); await y.waitForFunction(() => !document.querySelector('.modal'));
  await api(y, 'offmark_save', { offmark: { team: 'bar', me: 'bar' } });
  // 家族用リンク: 持ち主のプライベート版の設定に従う
  const path = (await api(y, 'share_create', { kind: 'family' })).path;
  const g = await (await b.newContext({ viewport: { width: 1280, height: 1000 } })).newPage(); g.on('pageerror', e => console.log('PAGEERR', e.message));
  await g.goto(BASE + path); await g.waitForSelector('.cal'); await g.waitForSelector('.bar.off');
  ok('家族用リンク: 持ち主のプライベート版が帯なら、帯。名前を決めていれば「その名前｜休み」', (await g.locator('.offmark').count()) === 0 && (await g.locator('.bar.off').allInnerTexts()).includes('はなママ｜休み'), await g.locator('.bar.off').allInnerTexts());
  await api(y, 'offmark_save', { offmark: { team: 'bar', me: 'icon' } });
  await g.reload(); await g.waitForSelector('.cell[data-date="' + day + '"] .offmark');
  ok('家族用リンク: 持ち主のプライベート版がアイコンなら、休みは「休」のアイコンだけ', (await g.locator('.bar.off').count()) === 0 && (await cell(g, day).locator('.offmark').innerText()) === '休');
  // 家族の画面: 持ち主のプライベート版の設定に従う
  const inv = await api(y, 'family_add', { name: '山田 妻', email: 'wife-om@example.com' });
  const f = await (await b.newContext({ viewport: { width: 1280, height: 1000 } })).newPage(); f.on('pageerror', e => console.log('PAGEERR', e.message));
  await f.goto(BASE + 'login.php'); await f.fill('input[name=email]', 'wife-om@example.com'); await f.fill('input[name=password]', inv.password);
  await Promise.all([f.waitForURL('**/index.php'), f.click('button[type=submit]')]); await f.waitForSelector('.modal');
  await f.fill('.modal input[autocomplete=current-password]', inv.password); await f.fill('.modal input[autocomplete=new-password]', 'familypass99'); await f.click('.modal button[type=submit]');
  await f.waitForSelector('.cell[data-date="' + day + '"] .offmark');
  ok('家族の画面: 持ち主の休みは、「休」のアイコンだけ', (await f.locator('.bar.off').count()) === 0 && (await cell(f, day).locator('.offmark').count()) === 1);
  const denied = await f.evaluate(async () => { const t = document.getElementById('app').dataset.csrf; return (await fetch('api.php?action=offmark_save', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': t }, body: JSON.stringify({ offmark: { me: 'bar' } }) })).status; });
  ok('家族のアカウントは、休みの出し方を変えられない（403）', denied === 403, denied);
  // スマホ幅: アイコンを押すと、その日の一覧
  const m = await (await b.newContext({ viewport: { width: 390, height: 800 }, isMobile: true, hasTouch: true })).newPage();
  await m.goto(BASE + path); await m.waitForSelector('.cell[data-date="' + day + '"] .offmark');
  await m.screenshot({ path: 'offmark-mobile.png' });
  // スマホの幅でも、「休」のアイコン（と、今日の日付の丸）が、その日のマスの中に収まる（v1.113.0。15日が今日のとき、アイコンが隣のマスの下に隠れて押せなかった）
  const fitIn = await m.evaluate(() => [...document.querySelectorAll('.cell .offmark')].map(o => { const c = o.closest('.cell').getBoundingClientRect(), r = o.getBoundingClientRect(); return { d: o.closest('.cell').dataset.date, t: o.textContent, out: Math.round(r.right - c.right) }; }));
  ok('スマホ: 休みのアイコンが、その日のマスからはみ出さない', fitIn.length > 0 && fitIn.every(x => x.out <= 0), fitIn);
  const todayFit = await m.evaluate(() => { const c = document.querySelector('.cell.today'), o = [...document.querySelectorAll('.cell .offmark')].find(x => x.textContent === '休'); if (!c || !o) return null; const d = c.querySelector('.num .d').getBoundingClientRect(), r = c.getBoundingClientRect(); return { room: Math.round(r.right - d.right), need: Math.ceil(o.getBoundingClientRect().width) + 2 }; });
  ok('スマホ: 今日の日付の丸のあとに、休みのアイコン（休）が入る余白がある（どの日が今日でも。端末の字の幅の違いに備えて、3px 以上の余裕）', !todayFit || todayFit.room >= todayFit.need + 3, todayFit);
  ok('スマホ: 半休のアイコンは「半」の1文字（1日のマスに収まるように）', await m.evaluate(() => [...document.querySelectorAll('.cell .offmark')].every(o => o.textContent === '休' || o.textContent === '半')));
  // v1.112.0 から、スマホではポップアップの代わりに、カレンダーの下の「予定の一覧」のその日の行に色が付く（仕様を変えたため）
  await m.locator('.cell[data-date="' + day + '"] .offmark').tap(); await m.waitForSelector('#agenda .ag-item.hl');
  const mt = (await m.locator('#agenda .ag-item.hl').allInnerTexts()).join(' / ');
  ok('スマホ: アイコンを押すと、予定の一覧のその日に休みが出る', mt.includes('休み'), mt);
  await b.close(); console.log(fails ? fails + ' 件失敗' : 'すべて成功'); process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
