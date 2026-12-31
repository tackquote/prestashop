{*
 * The empty element views/js/option-grid.js fills with the size and color grid. If the grid
 * cannot be drawn the script removes it, and the product's own form is as it was.
 *}
<div class="tackquotes-option-grid"
     data-tackquotes-grid="{$tackquotes_grid_product|intval}"
     data-url="{$tackquotes_grid_url|escape:'html':'UTF-8'}"
     data-cart-url="{$tackquotes_grid_cart_url|escape:'html':'UTF-8'}"
     data-script="{$tackquotes_grid_script|escape:'html':'UTF-8'}"></div>
