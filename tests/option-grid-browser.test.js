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
 *   J7 border(): answer null always (no lines around the boxes on a mid-gray page).
 *   J8 dress(): write over a theme's own --tq-input-border.
 *   J9 tackquotes.js: leave out the chosen options, or send a radio that is not checked.
 *   J10 tackquotes.js: do not start again after the theme has replaced the button.
 *   J11 tackquotes.js: do not listen for presses on the document (a quick view's button is dead).
 *   J12 tackquotes.js: look for the form's fields in the whole page, not in the button's widget.
 *   J13 tackquotes.js: read the options or the quantity of the page under a quick view.
 *   J14 tackquotes.js: let a quick view take the grid's form over.
 *   J15 tackquotes.js: take the page's quantity over the shopper's own, or never.
 *   J16 tackquotes.js: only hide the message before, not remove it.
 *   J17 tackquotes.js: show the dialog with `display` only (the dark layer stays in the quick view).
 *   J18 tackquotes.js: let Escape go on to the theme's quick view.
 *   J19 quote_button.tpl: give a field a fixed id.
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
  closest() {
    return null;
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

test("the boxes' lines can be seen on a mid-gray page and are today's anywhere else", () => {
  Object.assign(document, { querySelector: () => null, getElementById: () => null });
  // WCAG 2 contrast, worked out here on its own.
  const light = (c) => {
    const [r, g, b] = c.map((n) => (n / 255 <= 0.04045 ? n / 255 / 12.92 : ((n / 255 + 0.055) / 1.055) ** 2.4));
    return 0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05;
  };
  const ratio = (a, b) => Math.max(light(a), light(b)) / Math.min(light(a), light(b));
  const rgb = (c) => `rgb(${c.join(', ')})`;
  // What the page's script puts on the grid for the boxes; `own` is a theme's.
  const line = (page, text, own = '') => {
    const set = {};
    window.getComputedStyle = () => ({ backgroundColor: rgb(page), color: rgb(text), getPropertyValue: () => own });
    grid.dress({ parentElement: null, style: { setProperty: (name, value) => (set[name] = value) } });
    assert.ok(set['--tq-bg'], 'the page was read');
    return set['--tq-input-border'];
  };
  // The shared grid's own line on that page: gray at 40%.
  const sheet = fs.readFileSync(js('shared/option-grid.js'), 'utf8');
  assert.ok(sheet.includes("'var(--tq-input-border,rgba(127,127,127,.4))'"), 'the line this test is about');
  const today = (page) => ratio(page.map((n) => Math.round(127 * 0.4 + n * 0.6)), page);
  const check = (page, text) => {
    const now = line(page, text);
    if (today(page) >= 1.3) assert.equal(now, undefined, `${page} keeps today's line`);
    else assert.ok(now && ratio(now.match(/\d+/g).map(Number), page) >= 3, `${now} on ${page}`);
  };
  for (let gray = 0; gray <= 255; gray++) for (const text of [0, 51, 255]) check([gray, gray, gray], [text, text, text]);
  for (let n = 0; n < 216; n++) check([n % 6, Math.floor(n / 6) % 6, Math.floor(n / 36)].map((c) => c * 51), [34, 34, 34]);

  // White, light and dark pages are not touched; mid-gray ones are.
  for (const gray of [0, 17, 34, 51, 68, 204, 221, 238, 245, 255])
    assert.equal(line([gray, gray, gray], [0, 0, 0]), undefined, `gray ${gray}`);
  for (const gray of [96, 112, 128, 136, 153, 170]) assert.ok(line([gray, gray, gray], [0, 0, 0]), `gray ${gray}`);
  // A theme's own line stays.
  assert.equal(line([128, 128, 128], [0, 0, 0], ' #123456'), undefined);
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
  const quickView = { closest: () => ({}) };
  const option = (name, value, more) => ({ name, value, type: 'select-one', closest: () => null, ...more });
  const options = [
    option('group[1]', '2'),
    option('group[2]', '4', { type: 'radio', checked: true }),
    option('group[2]', '3', { type: 'radio', checked: false }),
    option('group[1]', '9', quickView),
  ];
  let redrawn;
  global.window.prestashop = { on: (name, fn) => { if (name === 'updatedProduct') redrawn = fn; } };
  global.document = {
    addEventListener: (name, fn) => { if (name === 'DOMContentLoaded') ready = fn; },
    querySelector: (id) => el[id.slice(1)] || null,
    createElement: () => new El(),
    querySelectorAll: (what) => (what.includes('group[') ? options : what === '.tackquotes-open-btn' ? [el['tackquotes-open-btn']] : []),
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
  assert.deepEqual([sent[0].getAll('group[1]'), sent[0].getAll('group[2]')], [['2'], ['4']]);
  assert.equal(submit.disabled, false);

  form.open();
  await press();
  assert.deepEqual(JSON.parse(sent[1].get('lines')), [{ id: '11', quantity: 3 }, { id: '12', quantity: 4 }]);
  assert.equal(submit.disabled, true);

  form.open();
  await press();
  assert.equal(sent[2].get('lines'), null);
  assert.equal(sent[1].get('group[1]'), null);

  // The theme draws the button anew after another choice; what the grid added stays.
  form.add([{ id: '12', name: 'M / Navy', quantity: 2 }], 'Remove');
  const attrs = el['tackquotes-open-btn'].attrs;
  for (const id of ['open-btn', 'modal', 'submit', 'lines']) el[`tackquotes-${id}`] = new El();
  el['tackquotes-open-btn'].attrs = attrs;
  redrawn();
  const handler = el['tackquotes-open-btn'].on.click;
  handler();
  assert.equal(el['tackquotes-modal'].style.display, 'flex');
  redrawn();
  assert.equal(el['tackquotes-open-btn'].on.click, handler, 'bound once');
  form.open(); // The grid keeps the object it was given first.
  assert.deepEqual([el['tackquotes-lines'].children.length, el['tackquotes-lines'].style.display], [1, '']);
});

/** One product as the theme draws it: a form with options and a quantity, and the button's widget. */
function productOnPage(productId, group, qty, quickView, inForm) {
  const parts = {};
  for (const id of ['open-btn', 'modal', 'close', 'submit', 'email', 'firstname', 'lastname', 'quantity', 'note', 'error', 'success', 'lines'])
    parts[id] = new El();
  parts.quantity.parentElement = new El();
  parts.quantity.value = '1';
  const field = (name, value) => ({ name, value, type: 'select-one', closest: (what) => (what.includes('quickview') ? quickView : null) });
  const fields = [field('group[1]', group), ...(qty === null ? [] : [field('qty', qty)])];
  const fieldsOf = { querySelectorAll: (what) => fields.filter((f) => what.includes('group[') ? f.name.startsWith('group[') : what === '[name="qty"]' && f.name === 'qty') };
  const widget = { querySelector: (what) => parts[(/^\[data-tackquotes="([\w-]+)"\]$/.exec(what) || [])[1]] || null };
  const button = parts['open-btn'];
  button.attrs = { 'data-product-id': productId, 'data-ajax-url': '/quote', 'data-msg-success': 'Sent', 'data-msg-network-error': 'No answer' };
  button.closest = (what) => {
    if (what === '.tackquotes-widget') return widget;
    if (what === '.tackquotes-open-btn') return button;
    if (what === 'form') return inForm ? fieldsOf : null;
    return quickView;
  };
  return { parts, fields, button, fieldsOf };
}

for (const inForm of [true, false]) {
  test(`a quick view's button works on a list and over a product page, ${inForm ? 'in' : 'outside'} the cart's form`, async () => {
    const view = {};
    const under = productOnPage('7', '2', '5', null, inForm);
    const quick = productOnPage('9', '4', '12', view, inForm);
    view.querySelectorAll = quick.fieldsOf.querySelectorAll;
    const on = {};
    let page = [];
    const sent = [];
    let answer = { success: true };
    const window = {};
    vm.runInNewContext(fs.readFileSync(js('tackquotes.js'), 'utf8'), {
      window,
      URLSearchParams,
      fetch: async (_, options) => {
        sent.push(new URLSearchParams(options.body));
        if (!answer) throw new Error('offline');
        return { ok: answer.success, json: async () => answer };
      },
      document: {
        addEventListener: (name, fn) => { on[name] = fn; },
        createElement: () => new El(),
        querySelector: () => assert.fail('looked in the whole page'),
        querySelectorAll: (what) => (what === '.tackquotes-open-btn' ? page.map((p) => p.button) : page.flatMap((p) => p.fieldsOf.querySelectorAll(what))),
      },
    });
    const wait = () => new Promise((resolve) => setImmediate(resolve));
    // The document hears the press first, then the button.
    const press = (button) => {
      on.click({ target: button });
      button.on.click();
    };

    on.DOMContentLoaded(); // A list: no product of its own.
    page = [quick];
    press(quick.button);
    assert.equal(quick.parts.modal.style.display, 'flex');
    assert.equal(window.TackQuotesForm, undefined, 'the grid form is the product page\'s');
    assert.equal(quick.parts.quantity.value, '12');
    quick.parts.submit.on.click();
    await wait();
    assert.deepEqual([sent[0].get('product_id'), sent[0].get('group[1]'), sent[0].get('quantity')], ['9', '4', '12']);

    // The same view over a product page that has its own button.
    quick.button.tackquotesReady = false;
    page = [quick, under]; // Whichever comes first.
    on.DOMContentLoaded();
    press(quick.button);
    quick.parts.submit.on.click();
    await wait();
    assert.deepEqual([sent[1].get('product_id'), sent[1].get('group[1]'), sent[1].get('quantity')], ['9', '4', '12']);
    window.TackQuotesForm.add([{ id: '1', name: 'S', quantity: 1 }], 'Remove');
    quick.parts.modal.style.display = under.parts.modal.style.display = 'none';
    window.TackQuotesForm.open();
    assert.deepEqual([under.parts.modal.style.display, quick.parts.modal.style.display], ['flex', 'none']);

    // The form follows the page's quantity until the shopper types one in it.
    press(under.button);
    assert.equal(under.parts.quantity.value, '5');
    under.fields[1].value = '8';
    press(under.button);
    assert.equal(under.parts.quantity.value, '8');
    under.parts.quantity.value = '3';
    under.parts.quantity.on.input();
    press(under.button);
    assert.equal(under.parts.quantity.value, '3');

    // Only the newest message is in the page.
    const { submit, error, success } = under.parts;
    const messages = () => [error.text, error.style.display, success.text, success.style.display];
    submit.on.click();
    await wait();
    assert.deepEqual(messages(), ['', 'none', 'Sent', 'block']);
    answer = { success: false, message: 'Email missing' };
    submit.on.click();
    await wait();
    assert.deepEqual(messages(), ['Email missing', 'block', '', 'none']);
    answer = null;
    submit.on.click();
    await wait();
    assert.deepEqual(messages(), ['No answer', 'block', '', 'none']);
  });
}

test('the form of a quick view is drawn above the whole window, and Escape closes only it', () => {
  const view = { querySelectorAll: () => [] };
  const { parts, button } = productOnPage('9', '4', null, view, true);
  const modal = parts.modal;
  const calls = [];
  Object.assign(modal, {
    open: false,
    showModal() { assert.equal(this.style.display, 'flex'); assert.equal(this.open, false); this.open = true; calls.push('show'); },
    close() { this.open = false; calls.push('close'); this.on.close(); },
  });
  const on = {};
  vm.runInNewContext(fs.readFileSync(js('tackquotes.js'), 'utf8'), {
    window: {},
    document: { addEventListener: (name, fn) => { on[name] = fn; }, createElement: () => new El(), querySelectorAll: () => [] },
  });
  const press = () => { on.click({ target: button }); button.on.click(); };
  press();
  press();
  assert.deepEqual(calls, ['show'], 'shown once');
  parts.close.on.click();
  assert.deepEqual([calls, modal.style.display], [['show', 'close'], 'none']);

  press();
  const stopped = [];
  for (const key of ['Escape', 'Tab']) modal.on.keydown({ key, stopPropagation: () => stopped.push(key) });
  assert.deepEqual(stopped, ['Escape'], 'the quick view behind stays open');
  modal.close(); // The browser's own answer to Escape.
  assert.equal(modal.style.display, 'none');
  press();
  assert.deepEqual([modal.open, modal.style.display], [true, 'flex']);
});

test('the template is a dialog, its ids are its own and every label names one of them', () => {
  const tpl = fs.readFileSync(path.join(__dirname, '../views/templates/hook/quote_button.tpl'), 'utf8').replace(/\{\*[\s\S]*?\*\}/g, '');
  assert.match(tpl, /<dialog class="tackquotes-modal" data-tackquotes="modal"[\s\S]*<\/dialog>/);
  const uid = "{$tackquotes_uid|escape:'html':'UTF-8'}-";
  const ids = [...tpl.matchAll(/\sid="([^"]+)"/g)].map((m) => m[1]);
  assert.equal(new Set(ids).size, 6);
  assert.deepEqual(ids.filter((id) => !id.startsWith(uid)), []);
  const named = [...tpl.matchAll(/\s(?:for|aria-labelledby|aria-describedby)="([^"]+)"/g)].map((m) => m[1]);
  assert.deepEqual(named.filter((id) => !ids.includes(id)), []);
  assert.equal(named.length, 6);
  // Every part the script looks for.
  const script = fs.readFileSync(js('tackquotes.js'), 'utf8');
  const wanted = [...new Set([...script.matchAll(/find\('(\w+)'\)/g)].map((m) => m[1]))];
  assert.ok(wanted.length > 10);
  assert.deepEqual(wanted.filter((name) => !tpl.includes(`data-tackquotes="${name}"`)), []);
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
    getComputedStyle: () => ({ backgroundColor: 'rgb(136, 136, 136)', color: 'rgb(0, 0, 0)', getPropertyValue: () => '' }),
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
