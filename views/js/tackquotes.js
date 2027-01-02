/**
 * TackQuote for PrestaShop
 *
 * Adds a "Request a Quote" button to product pages and connects this store to a
 * TackQuote B2B quoting account.
 *
 * This program is free software: you can redistribute it and/or modify it under
 * the terms of the GNU General Public License as published by the Free Software
 * Foundation, either version 2 of the License, or (at your option) any later
 * version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT ANY
 * WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A
 * PARTICULAR PURPOSE. See the GNU General Public License for more details.
 *
 * @author    TackQuote
 * @copyright Since 2026 TackQuote
 * @license   https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GPL-2.0-or-later
 */
(function () {
  'use strict';

  // What the grid added outlives start(), which runs again when the theme draws the button anew.
  var gridLines = [];
  var removeLabel = '';
  var openForm;

  // A quick view of a product has the same fields as the page it is opened on.
  var BUTTON = '.tackquotes-open-btn';
  var QUICK_VIEW = '.quickview, [id^="quickview-modal"]';

  /** The fields with this name in the product the button stands in. */
  function productFields(button, selector) {
    var form = button.closest('form');
    var quickView = button.closest(QUICK_VIEW);
    var fields = form ? form.querySelectorAll(selector) : [];
    if (!fields.length) fields = (quickView || document).querySelectorAll(selector);
    return Array.prototype.filter.call(fields, function (field) {
      return field.closest(QUICK_VIEW) === quickView;
    });
  }

  /** The options chosen in the theme's own product form, by field name (`group[3]`). */
  function chosenOptions(button) {
    return productFields(button, '[name^="group["]').filter(function (field) {
      return field.type !== 'radio' || field.checked;
    });
  }

  /** The product page's own button; the one in a quick view starts when it is pressed. */
  function pageButton() {
    return Array.prototype.filter.call(document.querySelectorAll(BUTTON), function (button) {
      return !button.closest(QUICK_VIEW);
    })[0];
  }

  function start(openBtn) {
    if (!openBtn || openBtn.tackquotesReady) {
      return;
    }
    var widget = openBtn.closest('.tackquotes-widget') || document;
    // The ids are those of a theme's own copy of the template from before 1.8.1.
    function find(name) {
      return widget.querySelector('[data-tackquotes="' + name + '"]') || widget.querySelector('#tackquotes-' + name);
    }
    var modal = find('modal');
    var closeBtn = find('close');
    var submitBtn = find('submit');
    var errorEl = find('error');
    var successEl = find('success');

    if (!modal) {
      return;
    }
    openBtn.tackquotesReady = true;

    // A quick view stands in a box the theme moves with `transform`, and such a box is the window
    // to everything `position: fixed` in it. showModal() draws a <dialog> above the page instead,
    // wherever it stands. A browser without it, or a theme's older copy, shows the box as before.
    var isDialog = typeof modal.showModal === 'function';

    function openModal() {
      modal.style.display = 'flex';
      if (isDialog && !modal.open) modal.showModal();
    }

    // close() gives the focus back to what had it before.
    function closeModal() {
      if (isDialog && modal.open) modal.close();
      modal.style.display = 'none';
    }

    if (isDialog) {
      // Escape, which the browser answers itself.
      modal.addEventListener('close', function () {
        modal.style.display = 'none';
      });
      // The theme closes its quick view on Escape too; the first one is for this form only.
      modal.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') event.stopPropagation();
      });
    }

    // What the form is about: this product and its quantity box, or the combinations the
    // size and color grid (option-grid.js) added.
    var aboutGrid = false;
    var linesEl = find('lines');
    var quantityEl = find('quantity');
    var ownQuantity = false;
    if (quantityEl) {
      quantityEl.addEventListener('input', function () {
        ownQuantity = true;
      });
    }

    /** One message at a time: the one before it leaves the page, not only the eye. */
    function say(el, text) {
      [errorEl, successEl].forEach(function (one) {
        if (!one) return;
        one.textContent = one === el ? text : '';
        one.style.display = one === el ? 'block' : 'none';
      });
    }

    function showForm(withGrid) {
      aboutGrid = withGrid && gridLines.length > 0;
      if (quantityEl && quantityEl.parentElement) {
        quantityEl.parentElement.style.display = aboutGrid ? 'none' : '';
      }
      // As many as the shopper set beside "Add to cart", until they change it in this form.
      if (quantityEl && !ownQuantity) {
        var box = productFields(openBtn, '[name="qty"]')[0];
        var wanted = box ? parseInt(box.value, 10) : 0;
        if (wanted > 0) quantityEl.value = String(wanted);
      }
      if (linesEl) {
        linesEl.style.display = aboutGrid ? '' : 'none';
        linesEl.textContent = '';
        gridLines.forEach(function (line) {
          var item = document.createElement('li');
          var name = document.createElement('span');
          name.textContent = line.quantity + ' \u00d7 ' + line.name;
          var remove = document.createElement('button');
          remove.type = 'button';
          remove.textContent = removeLabel;
          remove.setAttribute('aria-label', removeLabel + ' ' + line.name);
          remove.addEventListener('click', function () {
            gridLines.splice(gridLines.indexOf(line), 1);
            if (gridLines.length) showForm(true);
            else closeModal();
          });
          item.appendChild(name);
          item.appendChild(remove);
          linesEl.appendChild(item);
        });
      }
      if (submitBtn) submitBtn.disabled = false;
      say(null);
      openModal();
    }

    // Without the list in the template the shopper could not see what is asked, so a theme
    // that overrides quote_button.tpl with an older copy gets no grid.
    var onPage = !openBtn.closest(QUICK_VIEW);
    if (onPage) openForm = showForm;
    if (onPage && linesEl && !window.TackQuotesForm) {
      window.TackQuotesForm = {
        /** Lines `{id, name, quantity}`; the same combination again adds up. */
        add: function (lines, remove) {
          removeLabel = remove;
          lines.forEach(function (line) {
            var same = gridLines.filter(function (kept) {
              return kept.id === line.id;
            })[0];
            if (same) same.quantity += line.quantity;
            else gridLines.push({ id: line.id, name: line.name, quantity: line.quantity });
          });
        },
        open: function () {
          openForm(true);
        },
      };
    }

    openBtn.addEventListener('click', function () {
      showForm(false);
    });

    if (closeBtn) {
      closeBtn.addEventListener('click', closeModal);
    }

    if (submitBtn) {
      submitBtn.addEventListener('click', function () {
        var email = find('email').value;
        var firstName = find('firstname');
        var lastName = find('lastname');
        var quantity = find('quantity').value;
        var note = find('note').value;
        var ajaxUrl = openBtn.getAttribute('data-ajax-url');
        var productId = openBtn.getAttribute('data-product-id');

        say(null);
        submitBtn.disabled = true;

        var body = new URLSearchParams();
        body.set('ajax', '1');
        body.set('action', 'quoterequest');
        body.set('email', email);
        body.set('note', note);
        body.set('quantity', quantity);
        body.set('product_id', productId);
        var sentLines = aboutGrid;
        if (sentLines) {
          body.set(
            'lines',
            JSON.stringify(
              gridLines.map(function (line) {
                return { id: line.id, quantity: line.quantity };
              })
            )
          );
        } else {
          chosenOptions(openBtn).forEach(function (field) {
            body.set(field.name, field.value);
          });
        }
        // Read defensively: a merchant override of quote_button.tpl may not carry the name
        // inputs, and reading .value off null would throw and take the whole submission
        // with it. Sent even when blank — the front controller is what decides that a
        // blank means "not supplied" and drops it from the payload, so that rule lives in
        // one place rather than being duplicated here.
        body.set('firstName', firstName ? firstName.value : '');
        body.set('lastName', lastName ? lastName.value : '');
        // Lane n10 G3: the seller's own questions, if the form shows any. The module reads
        // only the keys the seller's policy names.
        var registration = find('registration');
        var regFields = registration ? registration.querySelectorAll('input, select, textarea') : [];
        for (var i = 0; i < regFields.length; i++) {
          var field = regFields[i];
          if (!field.name) {
            continue;
          }
          body.set(field.name, field.type === 'checkbox' ? (field.checked ? '1' : '') : field.value.trim());
        }

        fetch(ajaxUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: body.toString(),
        })
          .then(function (res) {
            return res.json().then(function (data) {
              return { ok: res.ok, data: data };
            });
          })
          .then(function (result) {
            submitBtn.disabled = false;
            if (!result.ok || !result.data.success) {
              say(
                errorEl,
                (result.data && result.data.message) ||
                  'Could not create the quote. Please try again.'
              );
              return;
            }
            if (sentLines) {
              // Sent once: another press must not ask for the same lines again.
              gridLines = [];
              submitBtn.disabled = true;
            }
            say(successEl, openBtn.getAttribute('data-msg-success'));
          })
          .catch(function () {
            submitBtn.disabled = false;
            say(errorEl, openBtn.getAttribute('data-msg-network-error'));
          });
      });
    }
  }

  // A quick view arrives in the page when a shopper opens it, and the theme tells nobody.
  // Its button is made ready by the press itself, before the press reaches it.
  document.addEventListener(
    'click',
    function (event) {
      var button = event.target && event.target.closest && event.target.closest(BUTTON);
      if (button) start(button);
    },
    true
  );

  document.addEventListener('DOMContentLoaded', function () {
    start(pageButton());
    // In quote-only mode the button stands in `.product-additional-info`, which the theme
    // replaces each time another option is chosen (themes/_core/js/product.js).
    if (window.prestashop && window.prestashop.on) {
      window.prestashop.on('updatedProduct', function () {
        start(pageButton());
      });
    }
  });
})();
