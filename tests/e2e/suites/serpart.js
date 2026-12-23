// 繰り返し業務の「一緒にやる人」: ルールで選ぶと、毎回の予定に入る・外すと外れる・予定の入力画面から引き継ぐ・管理者が他の人のルールを直しても持ち主は選べない
const { chromium } = require(process.env.NODE_PATH + '/playwright');
const openSeries = require('../lib/series');
const BASE = 'http://127.0.0.1:8099/';
let fails = 0;
const ok = (n, c, x) => { console.log((c ? 'OK  ' : 'NG  ') + n, c ? '' : JSON.stringify(x === undefined ? '' : x).slice(0, 300)); if (!c) fails++; };
(async () => {
  const b = await chromium.launch();
  const login = async (mail, pass, vp) => {
    const p = await (await b.newContext({ viewport: vp || { width: 1280, height: 900 } })).newPage();
    p.on('dialog', d => d.accept()); p.on('pageerror', e => { console.log('PAGEERR ' + e.message); fails++; });
    await p.goto(BASE + 'login.php'); await p.fill('input[name=email]', mail); await p.fill('input[name=password]', pass);
    await Promise.all([p.waitForURL('**/index.php'), p.click('button[type=submit]')]); await p.waitForSelector('.cal');
    return p;
  };
  const p = await login('yamada@example.com', 'yamadapass1');
  const T = '一緒にやる棚卸し', day = String(new Date().getDate());
  const card = pg => pg.locator('.modal .card:has-text("' + T + '")');
  const names = pg => pg.locator('.modal .ev-parts label').allInnerTexts().then(a => a.map(s => s.trim()));
  const save = async pg => { await pg.click('.modal button[type=submit]'); await pg.waitForFunction(() => !document.querySelector('.modal select[name=rule_type]')); await pg.waitForTimeout(600); };
  const close = async pg => { while (await pg.locator('.modal:visible').count()) { await pg.keyboard.press('Escape'); await pg.waitForTimeout(250); } };
  // 予定の入力画面で選んだ人を、「繰り返し業務」として登録 に引き継ぐ
  await p.keyboard.press('n'); await p.waitForSelector('.modal input[name=title]');
  await p.fill('.modal input[name=title]', T); await p.locator('.modal .ev-parts label:has-text("鈴木") input').check();
  await p.click('.modal a:has-text("「繰り返し業務」として登録")'); await p.waitForSelector('.modal select[name=rule_type]');
  ok('ルールの画面に、一緒にやる人の欄がある（自分は出ない）', JSON.stringify((await names(p)).sort()) === JSON.stringify(['管理者 太郎', '鈴木 一郎'].sort()), await names(p));
  ok('予定の入力画面で選んだ人が、引き継がれる', await p.locator('.modal .ev-parts label:has-text("鈴木") input').isChecked());
  await p.selectOption('.modal select[name=rule_type]', 'day'); await p.fill('.modal input[name=p_day]', day); await p.selectOption('.modal select[name=shift]', 'none');
  await save(p); await close(p);
  await openSeries(p); await card(p).waitFor();
  ok('ルールの一覧に、一緒にやる人が出る', (await card(p).innerText()).includes('一緒にやる人: 鈴木 一郎'), await card(p).innerText());
  await p.screenshot({ path: 'serpart-list.png' });
  await card(p).locator('button:has-text("編集")').click(); await p.waitForSelector('.modal select[name=rule_type]');
  ok('編集を開くと、選んだ人にチェックが付いている', await p.locator('.modal .ev-parts label:has-text("鈴木") input').isChecked());
  await p.screenshot({ path: 'serpart-form.png' });
  await close(p);
  // 選ばれた人の「自分」の表示にも出る
  const s = await login('suzuki@example.com', 'suzukipass1');
  const sBar = await s.locator('.bar:has-text("' + T + '")').first().innerText().catch(() => '');
  ok('選ばれた人のカレンダーにも出る。帯の先頭に、二人の名前', sBar.includes('山田・鈴木｜'), sBar);
  await openSeries(s); await card(s).waitFor();
  ok('選ばれた人は、ルールを編集できない（登録した人と管理者だけ）', (await card(s).locator('button').count()) === 0);
  // 管理者が、他の人のルールを直す（スマホの幅・ダーク）
  const a = await login('admin@example.com', 'adminpass1', { width: 375, height: 800 }); await a.emulateMedia({ colorScheme: 'dark' });
  await a.keyboard.press('n'); await a.waitForSelector('.modal input[name=title]'); await a.click('.modal a:has-text("登録済みの繰り返しを見る・変える")'); await card(a).waitFor();
  await card(a).locator('button:has-text("編集")').click(); await a.waitForSelector('.modal select[name=rule_type]');
  ok('管理者が直すとき、持ち主は選択肢に出ない', JSON.stringify((await names(a)).sort()) === JSON.stringify(['管理者 太郎', '鈴木 一郎'].sort()), await names(a));
  ok('スマホの幅で、横にはみ出さない', await a.evaluate(() => { const m = document.querySelector('.modal .ev-parts'); return m.scrollWidth <= m.clientWidth + 1 && m.getBoundingClientRect().right <= innerWidth; }));
  await a.locator('.modal .ev-parts').scrollIntoViewIfNeeded(); await a.screenshot({ path: 'serpart-mobile-dark.png' });
  await a.locator('.modal .ev-parts label:has-text("鈴木") input').uncheck(); await save(a); await card(a).waitFor();
  ok('外すと、一覧からも消える', !(await card(a).innerText()).includes('一緒にやる人'), await card(a).innerText());
  await s.reload(); await s.waitForSelector('.cal'); await s.waitForTimeout(600); await p.reload(); await p.waitForSelector('.cal'); await p.waitForTimeout(600);
  ok('ルールで外すと、外した人のカレンダーから消え、持ち主の予定は残る', (await s.locator('.bar:has-text("' + T + '")').count()) === 0 && (await p.locator('.bar:has-text("' + T + '")').count()) >= 1);
  await b.close(); console.log(fails ? fails + ' 件失敗' : 'すべて成功'); process.exit(fails ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
