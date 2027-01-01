/**
 * The grid's browser side: views/js/option-grid.js (cart answers, colors, text) and the
 * quote form's list in views/js/tackquotes.js, with a few stand-ins for the page.
 *
 * Mutations, each turns a check here red:
 *   J1 cartOf().add(): treat "no answer" as refused (the shopper would add twice).
 *   J2 tackquotes.js: send the grid's lines for the product's own button too.
 *   J3 tackquotes.js: keep the lines after they were sent.
 *   J4 option-grid.js: leave out `themeButton` (the shared grid stops, no grid at all).
 *   J5 palette(): keep green, red and amber whatever the page's color is.
 *   J6 dress(): do not pass --tq-good, --tq-bad and --tq-warn on.
 *
 * Run: node tests/option-grid-browser.test.js   (exit 0 = all passed)
 */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

class El {
  constructor() {
    this.style = {};
    this.attrs = {};
    this.children = [];
    this.on = {};
    this.value = '';
    this.disabled = false;
    this.parentElement = null;
  }
  set textContent(text) {
    this.text = text;
    this.children = [];
  }
  get textContent() {
    return this.text;
  }
  setAttribute(name, value) {
    this.attrs[name] = value;
  }
  getAttribute(name) {
    return this.attrs[name] || null;
  }
  appendChild(child) {
    this.children.push(child);
  }
  addEventListener(name, fn) {
    this.on[name] = fn;
  }
}

const js = (file) => path.join(__dirname, '../views/js', file);
global.window = {};
global.document = { addEventListener() {}, readyState: 'loading' };
const grid = require(js('option-grid.js'));

test('the cart says what went in, what did not, and when it cannot tell', async () => {
  let changed = 0;
  const cart = (answer) => grid.cartOf('/cart', () => answer, () => { changed += 1; });
  const lines = [{ id: '11', quantity: 2 }];

  const added = await cart(Promise.resolve({ added: ['11'], refused: [], reasons: {} })).add(lines);
  assert.deepEqual([added.added, added.unsure, changed], [['11'], false, 1]);

  const refused = await cart(Promise.reject({ code: 'token' })).add(lines);
  assert.deepEqual([refused.refused, refused.unsure, changed], [['11'], false, 1]);

  const lost = await cart(Promise.reject(null)).add(lines);
  assert.deepEqual([lost.refused, lost.unsure, changed], [[], true, 2]);

  assert.equal(await cart(Promise.reject(null)).read(), null);
});

test('a page that is not the module\'s answer is no answer', async () => {
  global.fetch = () => Promise.resolve({ json: () => Promise.reject(new Error('<html>')) });
  await assert.rejects(grid.post('/x', {}), (error) => error === null);
  global.fetch = () => Promise.resolve({ json: () => Promise.resolve({ success: false, code: 'token' }) });
  await assert.rejects(grid.post('/x', {}), (error) => error.code === 'token');
});

test('text and colors', () => {
  const t = grid.translator({ a: 'Use {count} of {other}' });
  assert.equal(t('a', { count: 0 }), 'Use 0 of {other}');
  assert.equal(t('missing'), '');
  const dark = grid.palette({ page: [10, 10, 10, 1], text: [12, 12, 12, 1], fill: null, words: null });
  assert.deepEqual([dark.dark, dark.text, dark.accent], [true, [255, 255, 255, 1], [255, 255, 255, 1]]);
});

test('green, red and amber are used only where they can be read', () => {
  // WCAG 2 contrast, worked out here on its own.
  const light = (c) => {
    const [r, g, b] = c.map((n) => (n / 255 <= 0.04045 ? n / 255 / 12.92 : ((n / 255 + 0.055) / 1.055) ** 2.4));
    return 0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05;
  };
  const on = (gray) => {
    const p = grid.palette({ page: [gray, gray, gray, 1], text: null, fill: null, words: null });
    return [p.good, p.bad, p.warn].map((c) => c.slice(0, 3));
  };
  for (let gray = 0; gray <= 255; gray++) {
    for (const c of on(gray)) {
      const pair = [light(c), light([gray, gray, gray])];
      const ratio = Math.max(...pair) / Math.min(...pair);
      assert.ok(ratio >= 4.5, `${c} on gray ${gray} is ${ratio.toFixed(2)}:1`);
    }
  }

  // On a white and on a black page they are the shared grid's own.
  const sheet = fs.readFileSync(js('shared/option-grid.js'), 'utf8');
  ['good', 'bad', 'warn'].forEach((name, i) => {
    const own = [...sheet.matchAll(new RegExp(`var\\(--tq-${name},#(\\w{6})\\)`, 'g'))].map((m) =>
      m[1].match(/../g).map((hex) => parseInt(hex, 16))
    );
    assert.deepEqual(own, [on(255)[i], on(0)[i]], name);
  });
});

test('the quote form lists the grid\'s lines and sends them once', async () => {
  const el = {};
  for (const id of ['open-btn', 'modal', 'close', 'submit', 'error', 'success', 'email', 'quantity', 'note', 'lines'])
    el[`tackquotes-${id}`] = new El();
  const field = new El();
  el['tackquotes-quantity'].parentElement = field;
  el['tackquotes-quantity'].value = '1';
  el['tackquotes-open-btn'].attrs = { 'data-product-id': '7', 'data-ajax-url': '/quote', 'data-msg-success': 'Sent' };
  let ready;
  global.document = {
    addEventListener: (_, fn) => { ready = fn; },
    getElementById: (id) => el[id] || null,
    createElement: () => new El(),
    querySelectorAll: () => [],
  };
  const sent = [];
  global.fetch = (_, options) => {
    sent.push(new URLSearchParams(options.body));
    return Promise.resolve({ ok: true, json: () => Promise.resolve({ success: true }) });
  };
  require(js('tackquotes.js'));
  ready();
  const form = window.TackQuotesForm;
  const submit = el['tackquotes-submit'];
  const press = async () => {
    submit.on.click();
    await new Promise((resolve) => setImmediate(resolve));
  };

  form.add([{ id: '11', name: 'S / Navy', quantity: 2 }], 'Remove');
  form.add([{ id: '11', name: 'S / Navy', quantity: 1 }, { id: '12', name: 'M / Navy', quantity: 4 }], 'Remove');
  form.open();
  const rows = el['tackquotes-lines'].children;
  assert.deepEqual(rows.map((row) => row.children[0].text), ['3 \u00d7 S / Navy', '4 \u00d7 M / Navy']);
  assert.equal(field.style.display, 'none');

  // The product's own button is still about one product.
  el['tackquotes-open-btn'].on.click();
  assert.equal(field.style.display, '');
  await press();
  assert.equal(sent[0].get('lines'), null);
  assert.equal(submit.disabled, false);

  form.open();
  await press();
  assert.deepEqual(JSON.parse(sent[1].get('lines')), [{ id: '11', quantity: 3 }, { id: '12', quantity: 4 }]);
  assert.equal(submit.disabled, true);

  form.open();
  await press();
  assert.equal(sent[2].get('lines'), null);
});

test('the page gives the shared grid everything it calls', async () => {
  const shared = fs.readFileSync(js('shared/option-grid.js'), 'utf8');
  const called = [...new Set([...shared.matchAll(/\bctx\.(\w+)\(/g)].map((m) => m[1]))];
  assert.ok(called.includes('canCart') && called.includes('quote'), 'the names were read');

  let given = null;
  const set = {};
  const attributes = { 'data-tackquotes-grid': '7', 'data-url': '/grid', 'data-script': 's.js' };
  const host = {
    getAttribute: (name) => attributes[name] || '',
    style: { setProperty: (name, value) => (set[name] = value) },
    parentElement: null,
    remove() {
      throw new Error('the grid was taken off the page');
    },
  };
  const window = {
    TackQuotesForm: { add() {}, open() {} },
    TackQuoteOptionGrid: { moneyLike: () => String, mount: (_, ctx) => (given = ctx) },
    getComputedStyle: () => ({ backgroundColor: 'rgb(136, 136, 136)', color: 'rgb(0, 0, 0)' }),
  };
  const document = {
    readyState: 'complete',
    querySelectorAll: () => [host],
    querySelector: () => null,
    getElementById: () => null,
  };
  const data = { status: 'ok', token: 't', name: 'Tee', text: {}, money: '$1.00', cart: true, swatches: {} };
  const fetch = async () => ({ json: async () => ({ success: true, data }) });
  vm.runInNewContext(fs.readFileSync(js('option-grid.js'), 'utf8'), {
    window,
    document,
    fetch,
    URLSearchParams,
    Intl,
  });
  for (let i = 0; i < 20 && !given; i++) await new Promise((done) => setTimeout(done, 5));
  assert.ok(given, 'the grid was drawn');
  assert.deepEqual([...called, 'openQuote'].filter((name) => typeof given[name] !== 'function'), []);
  for (const name of ['--tq-good', '--tq-bad', '--tq-warn']) assert.equal(set[name], 'rgb(0, 0, 0)', name);
});
