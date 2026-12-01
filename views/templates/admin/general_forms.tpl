{*
 * "TackQuote forms" panel on the Configure page (1.5.0): the seller's General forms and the
 * snippet that places each one. Everything is escaped here, except the list error, which
 * TackQuotes::generalFormsErrorMessage() returns already escaped once.
 *
 * @license GPL-2.0-or-later
 *}
<div class="panel">
    <div class="panel-heading">
        <i class="icon-list-alt"></i> {l s='TackQuote forms on your pages' d='Modules.Tackquotes.Admin'}
    </div>
    <p class="help-block">
        {l s='Show a form you built in TackQuote (Forms) on your store. The form opens from TackQuote inside the page, and TackQuote checks and receives every submission.' d='Modules.Tackquotes.Admin'}
    </p>
    {if $tq_forms_error}
        {* Escaped once in TackQuotes::generalFormsErrorMessage() (Module::trans() escapes the wording). *}
        <div class="alert alert-warning">{$tq_forms_error nofilter}</div>
    {/if}
    {if $tq_forms}
        <table class="table">
            <thead>
                <tr>
                    <th>{l s='Form' d='Modules.Tackquotes.Admin'}</th>
                    <th>{l s='In a CMS page' d='Modules.Tackquotes.Admin'}</th>
                    <th>{l s='In a theme template' d='Modules.Tackquotes.Admin'}</th>
                </tr>
            </thead>
            <tbody>
            {foreach from=$tq_forms item=tq_form_row}
                <tr>
                    <td>{$tq_form_row.name|escape:'html':'UTF-8'}</td>
                    <td><code>[tackquote_form slug="{$tq_form_row.slug|escape:'html':'UTF-8'}"]</code></td>
                    <td><code>{literal}{{/literal}widget name='tackquotes' form='{$tq_form_row.slug|escape:'html':'UTF-8'}'{literal}}{/literal}</code></td>
                </tr>
            {/foreach}
            </tbody>
        </table>
    {elseif !$tq_forms_error}
        <p><em>{l s='TackQuote lists no General forms for this store yet. Build one in TackQuote under Forms, then press Refresh.' d='Modules.Tackquotes.Admin'}</em></p>
    {/if}
    <form method="post" action="{$tq_forms_refresh_url|escape:'html':'UTF-8'}">
        <input type="hidden" name="submitTackQuotesRefreshForms" value="1">
        <button type="submit" class="btn btn-default">
            {l s='Refresh the form list' d='Modules.Tackquotes.Admin'}
        </button>
    </form>
</div>
