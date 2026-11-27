{*
 * One TackQuote General form (1.5.0), framed from the TackQuote website, which submits it.
 * Every value is checked in TackGeneralForms (findSaved() + frameVariables()); the listener
 * is built there from JSON-encoded values with HTML-significant characters escaped.
 *
 * @license GPL-2.0-or-later
 *}
<div class="tackquote-general-form-wrap">
  <iframe src="{$tq_form.embed_url|escape:'html':'UTF-8'}"
          id="{$tq_form.frame_id|escape:'html':'UTF-8'}"
          title="{$tq_form.title|escape:'html':'UTF-8'}"
          class="tackquote-general-form"
          style="width:100%;border:0;min-height:{$tq_form.min_height|intval}px"
          loading="lazy"
          referrerpolicy="strict-origin-when-cross-origin"
          sandbox="allow-scripts allow-forms allow-same-origin allow-popups"></iframe>
  <script>{$tq_form.listener nofilter}</script>
</div>
