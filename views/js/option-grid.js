/**
 * The size and color grid on a PrestaShop product page.
 *
 * The grid itself is views/js/shared/option-grid.js, the same file TackQuote's other
 * storefronts use, loaded only when it is needed. This one gives it the shop's side: what
 * to show (classes/TackOptionGrid.php), the cart, the quote form and the theme's colors.
 * Nothing is asked before the shopper is about to see the grid; if anything is missing, the
 * page stays as it was.
 *
 * Written without newer syntax on purpose: PrestaShop's "Smart cache for JavaScript" joins
 * and minifies this file with the theme's.
 *
 * @author    TackQuote
 * @copyright Since 2026 TackQuote
 * @license   https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GPL-2.0-or-later
 */
(function () {
  'use strict';

  /**
   * POST to the module's own address. Resolves with the data; rejects with the server's
   * `{code}`, or null when there was no answer.
   */
  function post(url, fields) {
    var body = new URLSearchParams();
    Object.keys(fields).forEach(function (name) {
      body.set(name, fields[name]);
    });
    return fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString(),
    }).then(
      function (res) {
        return res.json().then(
          function (got) {
            return got && got.success ? got.data : Promise.reject(got && got.code ? got : null);
          },
          function () {
            return Promise.reject(null);
          }
        );
      },
      function () {
        return Promise.reject(null);
      }
    );
  }

  /**
   * The shop's cart as the grid uses it. `ask(what, lines)` is one request.
   */
  function cartOf(url, ask, changed) {
    return {
      url: url,
      read: function () {
        return ask('check', []).then(
          function (got) {
            return (got && got.cart) || null;
          },
          function () {
            return null;
          }
        );
      },
      add: function (lines) {
        return ask('add', lines).then(
          function (got) {
            if (got.added.length) changed();
            return Object.assign({ unsure: false }, got);
          },
          function (error) {
            // The shop said why it did not even try: nothing went in.
            if (error && error.code) {
              return {
                added: [],
                refused: lines.map(function (line) {
                  return line.id;
                }),
                reasons: {},
                unsure: false,
                cart: null,
              };
            }
            // No answer: some may be in the cart. Only the cart can tell.
            changed();
            return { added: [], refused: [], reasons: {}, unsure: true, cart: null };
          }
        );
      },
    };
  }

  /**
   * Tell the theme its cart changed. core.js puts `resp.cart` back on `prestashop.cart` and
   * ps_shoppingcart reads its header block again; any action but "add-to-cart" keeps its
   * "Product successfully added" window closed, which is about one product only.
   */
  function cartChanged() {
    var shop = window.prestashop;
    if (!shop || typeof shop.emit !== 'function') return;
    shop.emit('updateCart', {
      reason: { linkAction: 'refresh', cart: shop.cart },
      resp: { success: true, hasError: false, errors: '', cart: shop.cart },
    });
  }

  /** The grid's `t(key, params)` over the text the shop sent. */
  function translator(text) {
    return function (key, params) {
      return String(text[key] || '').replace(/\{(\w+)\}/g, function (whole, name) {
        return params && params[name] !== undefined && params[name] !== null
          ? String(params[name])
          : whole;
      });
    };
  }

  /** Money without a price of the shop to copy. */
  function plainMoney(amount, currency) {
    try {
      return new Intl.NumberFormat(document.documentElement.lang || undefined, {
        style: 'currency',
        currency: currency,
      }).format(amount);
    } catch (_) {
      return currency + ' ' + Number(amount).toFixed(2);
    }
  }

  // The theme's colors

  /** A computed color as [r, g, b, alpha], or null for a notation this does not read. */
  function color(value) {
    var m = /^rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)(?:[\s,/]+([\d.]+))?\s*\)$/.exec(value || '');
    return m ? [+m[1], +m[2], +m[3], m[4] === undefined ? 1 : +m[4]] : null;
  }

  function luminance(c) {
    var v = [c[0], c[1], c[2]].map(function (n) {
      var s = n / 255;
      return s <= 0.04045 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
    });
    return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2];
  }

  /** WCAG contrast of two opaque colors; 0 when either cannot be told. */
  function contrast(a, b) {
    if (!a || !b || a[3] < 1 || b[3] < 1) return 0;
    var x = luminance(a);
    var y = luminance(b);
    return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
  }

  /** The shared grid's message colors, on a light and on a dark page. */
  var MESSAGES = {
    good: [[27, 110, 60, 1], [143, 216, 168, 1]],
    bad: [[179, 38, 30, 1], [255, 180, 171, 1]],
    warn: [[138, 75, 0, 1], [255, 204, 128, 1]],
  };

  /**
   * The line around the boxes. The shared grid's own, gray at 40%, is 1.6:1 on a white page and
   * vanishes on a mid-gray one. Under 1.3:1 it is the text's color, as light as 3:1 allows
   * (WCAG 1.4.11); anywhere else null, and the grid's own line stays.
   */
  function border(text, page) {
    function over(c, strength) {
      return [0, 1, 2]
        .map(function (i) {
          return Math.round(c[i] * strength + page[i] * (1 - strength));
        })
        .concat(1);
    }
    if (contrast(over([127, 127, 127], 0.4), page) >= 1.3) return null;
    var twentieths = 8;
    while (twentieths < 20 && contrast(over(text, twentieths / 20), page) < 3) twentieths += 1;
    return over(text, twentieths / 20);
  }

  /** The theme's colors where they can be read, black or white where not. */
  function palette(theme) {
    var page = theme.page || [255, 255, 255, 1];
    var black = [0, 0, 0, 1];
    var white = [255, 255, 255, 1];
    var ink = contrast(white, page) > contrast(black, page) ? white : black;
    var text = contrast(theme.text, page) >= 4.5 ? theme.text : ink;
    var usable = contrast(theme.words, theme.fill) >= 4.5 && contrast(theme.fill, page) >= 3;
    // On a mid-gray page green, red and amber cannot be read: the message is in the text's color.
    function message(name) {
      var own = MESSAGES[name][ink === white ? 1 : 0];
      return contrast(own, page) >= 4.5 ? own : ink;
    }
    return {
      page: page,
      good: message('good'),
      bad: message('bad'),
      warn: message('warn'),
      line: border(text, page),
      text: text,
      accent: usable ? theme.fill : ink,
      onAccent: usable ? theme.words : page,
      dark: ink === white,
    };
  }

  function css(c) {
    return 'rgb(' + c[0] + ', ' + c[1] + ', ' + c[2] + ')';
  }

  /** Put the theme's colors, corners and font on the element; true when the page is dark. */
  function dress(host) {
    var page = null;
    for (var n = host; n && !page; n = n.parentElement) {
      var c = color(window.getComputedStyle(n).backgroundColor);
      page = c && c[3] === 1 ? c : null;
    }
    var button =
      document.querySelector('.add-to-cart') || document.getElementById('tackquotes-open-btn');
    var own = window.getComputedStyle(host);
    var look = button ? window.getComputedStyle(button) : null;
    var p = palette({
      page: page,
      text: color(own.color),
      fill: look ? color(look.backgroundColor) : null,
      words: look ? color(look.color) : null,
    });
    var vars = {
      '--tq-bg': css(p.page),
      '--tq-color': css(p.text),
      '--tq-good': css(p.good),
      '--tq-bad': css(p.bad),
      '--tq-warn': css(p.warn),
      // A theme that sets its own keeps it.
      '--tq-input-border':
        p.line && !own.getPropertyValue('--tq-input-border').trim() ? css(p.line) : '',
      '--tq-accent': css(p.accent),
      '--tq-accent-text': css(p.onAccent),
      '--tq-btn-radius': look ? look.borderTopLeftRadius : '',
      '--tq-btn-font': look ? look.fontFamily : '',
    };
    Object.keys(vars).forEach(function (name) {
      if (vars[name]) host.style.setProperty(name, vars[name]);
    });
    return p.dark;
  }

  // Drawing

  function loadLibrary(url) {
    if (window.TackQuoteOptionGrid) return Promise.resolve(window.TackQuoteOptionGrid);
    return new Promise(function (resolve) {
      var script = document.createElement('script');
      script.src = url;
      script.async = true;
      script.onload = function () {
        resolve(window.TackQuoteOptionGrid || null);
      };
      script.onerror = function () {
        resolve(null);
      };
      document.head.appendChild(script);
    });
  }

  function draw(host) {
    var productId = host.getAttribute('data-tackquotes-grid');
    var token = '';
    function ask(what, lines) {
      return post(host.getAttribute('data-url'), {
        ajax: '1',
        do: what,
        product_id: productId,
        lines: JSON.stringify(lines),
        token: token,
      });
    }
    return Promise.all([ask('grid', []), loadLibrary(host.getAttribute('data-script'))])
      .then(function (got) {
        var answer = got[0];
        var library = got[1];
        var form = window.TackQuotesForm;
        if (!library || !form || !answer || answer.status !== 'ok') {
          host.remove();
          return;
        }
        token = answer.token;
        library.mount(host, {
          answer: answer,
          productId: productId,
          productName: answer.name,
          t: translator(answer.text),
          money: library.moneyLike(answer.money, plainMoney),
          dark: dress(host),
          inColumn: true,
          swatchOf: function (name) {
            return Object.prototype.hasOwnProperty.call(answer.swatches, name)
              ? answer.swatches[name]
              : '';
          },
          canCart: function () {
            return answer.cart === true;
          },
          cart: cartOf(host.getAttribute('data-cart-url'), ask, cartChanged),
          themeButton: function (button, second) {
            button.classList.add('btn', second ? 'btn-secondary' : 'btn-primary');
          },
          price: function (lines) {
            return ask('check', lines).catch(function () {
              return null;
            });
          },
          quote: function (lines) {
            form.add(
              lines.map(function (line) {
                return { id: line.cell.id, name: line.cell.label, quantity: line.quantity };
              }),
              answer.text['tackquote.widget.grid_remove']
            );
            form.open();
          },
          openQuote: function () {
            form.open();
          },
        });
      })
      .catch(function () {
        host.remove();
      });
  }

  function start() {
    var hosts = Array.prototype.slice.call(document.querySelectorAll('[data-tackquotes-grid]'));
    if (typeof window.IntersectionObserver !== 'function') {
      hosts.forEach(draw);
      return;
    }
    var near = new window.IntersectionObserver(
      function (entries) {
        entries.forEach(function (entry) {
          if (!entry.isIntersecting) return;
          near.unobserve(entry.target);
          draw(entry.target);
        });
      },
      { rootMargin: '400px' }
    );
    hosts.forEach(function (host) {
      near.observe(host);
    });
  }

  // The node test loads this file; browsers have no `module`.
  if (typeof module === 'object' && module && module.exports) {
    module.exports = { cartOf: cartOf, dress: dress, palette: palette, post: post, translator: translator };
    return;
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
