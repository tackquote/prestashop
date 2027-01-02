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

  /** The options chosen in the theme's own product form, by field name (`group[3]`). */
  function chosenOptions(button) {
    var form = button.closest('form');
    var fields = (form || document).querySelectorAll('[name^="group["]');
    return Array.prototype.filter.call(fields, function (field) {
      // A quick view of another product has the same fields.
      return (form || !field.closest('.quickview')) && (field.type !== 'radio' || field.checked);
    });
  }

  function start() {
    var openBtn = document.getElementById('tackquotes-open-btn');
    var modal = document.getElementById('tackquotes-modal');
    var closeBtn = document.getElementById('tackquotes-close');
    var submitBtn = document.getElementById('tackquotes-submit');
    var errorEl = document.getElementById('tackquotes-error');
    var successEl = document.getElementById('tackquotes-success');

    if (!openBtn || !modal || openBtn.tackquotesReady) {
      return;
    }
    openBtn.tackquotesReady = true;

    // What the form is about: this product and its quantity box, or the combinations the
    // size and color grid (option-grid.js) added.
    var aboutGrid = false;
    var linesEl = document.getElementById('tackquotes-lines');
    var quantityEl = document.getElementById('tackquotes-quantity');

    function showForm(withGrid) {
      aboutGrid = withGrid && gridLines.length > 0;
      if (quantityEl && quantityEl.parentElement) {
        quantityEl.parentElement.style.display = aboutGrid ? 'none' : '';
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
            else modal.style.display = 'none';
          });
          item.appendChild(name);
          item.appendChild(remove);
          linesEl.appendChild(item);
        });
      }
      if (submitBtn) submitBtn.disabled = false;
      if (errorEl) errorEl.style.display = 'none';
      if (successEl) successEl.style.display = 'none';
      modal.style.display = 'flex';
    }

    // Without the list in the template the shopper could not see what is asked, so a theme
    // that overrides quote_button.tpl with an older copy gets no grid.
    openForm = showForm;
    if (linesEl && !window.TackQuotesForm) {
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
      closeBtn.addEventListener('click', function () {
        modal.style.display = 'none';
      });
    }

    if (submitBtn) {
      submitBtn.addEventListener('click', function () {
        var email = document.getElementById('tackquotes-email').value;
        var firstName = document.getElementById('tackquotes-firstname');
        var lastName = document.getElementById('tackquotes-lastname');
        var quantity = document.getElementById('tackquotes-quantity').value;
        var note = document.getElementById('tackquotes-note').value;
        var ajaxUrl = openBtn.getAttribute('data-ajax-url');
        var productId = openBtn.getAttribute('data-product-id');

        errorEl.style.display = 'none';
        successEl.style.display = 'none';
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
        var regFields = document.querySelectorAll('#tackquotes-registration input, #tackquotes-registration select, #tackquotes-registration textarea');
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
              errorEl.textContent =
                (result.data && result.data.message) ||
                'Could not create the quote. Please try again.';
              errorEl.style.display = 'block';
              return;
            }
            if (sentLines) {
              // Sent once: another press must not ask for the same lines again.
              gridLines = [];
              submitBtn.disabled = true;
            }
            successEl.textContent = openBtn.getAttribute('data-msg-success');
            successEl.style.display = 'block';
          })
          .catch(function () {
            submitBtn.disabled = false;
            errorEl.textContent = openBtn.getAttribute('data-msg-network-error');
            errorEl.style.display = 'block';
          });
      });
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    start();
    // In quote-only mode the button stands in `.product-additional-info`, which the theme
    // replaces each time another option is chosen (themes/_core/js/product.js).
    if (window.prestashop && window.prestashop.on) {
      window.prestashop.on('updatedProduct', start);
    }
  });
})();
