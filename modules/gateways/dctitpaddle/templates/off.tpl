<h3>{$text.off_title|escape}</h3>
<p><strong>{foreach $one.covers as $name}{$name|escape}{if !$name@last}<br>{/if}{/foreach}</strong></p>
<p>{$text.off_text|escape}</p>
<form method="post" action="{$action|escape}">
    {* not "token": WHMCS sets that one itself *}{$formToken nofilter}
    <input type="hidden" name="action" value="off">
    <input type="hidden" name="id" value="{$one.id|escape}">
    <button type="submit" class="btn btn-danger">{$text.off_button|escape}</button>
    <a class="btn btn-default" href="{$action|escape}">{$text.off_keep|escape}</a>
</form>
