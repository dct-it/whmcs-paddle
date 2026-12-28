{if $notice}<div class="alert alert-success">{$notice|escape}</div>{/if}
{if $error}<div class="alert alert-danger">{$error|escape}</div>{/if}

<div data-dctitpaddle="{$data|escape}">
    <div class="alert alert-danger dctitpaddle-message" role="alert" hidden></div>

    <h3>{$text.autopay_title|escape}</h3>
    {foreach $subscriptions as $one}
        <div class="card panel panel-default mb-3">
            <div class="card-body panel-body">
                <p><strong>{foreach $one.covers as $name}{$name|escape}{if !$name@last}<br>{/if}{/foreach}</strong></p>
                {if $one.overdue}
                    <p class="text-danger">{$text.autopay_overdue|escape}</p>
                {else}
                    <p>{$text.autopay_next|escape}: {$one.next|escape}, {$one.amount|escape} {$text.plus_vat|escape}</p>
                {/if}
                {if $one.card}<p>{$text.autopay_card|escape}: {$one.card|escape}</p>{/if}
                <form method="post" action="{$action|escape}" data-card style="display: inline-block">
                    {* not "token": WHMCS sets that one itself *}{$formToken nofilter}
                    <input type="hidden" name="id" value="{$one.id|escape}">
                    <button type="submit" class="btn btn-primary">{if $one.overdue}{$text.pay_now|escape}{else}{$text.card_change|escape}{/if}</button>
                </form>
                <a class="btn btn-default" href="{$action|escape}?off={$one.id|escape}">{$text.off_button|escape}</a>
            </div>
        </div>
    {foreachelse}
        <p>{$text.autopay_none|escape}</p>
    {/foreach}

    {if $cards}
        <h3>{$text.cards_title|escape}</h3>
        <p>{$text.cards_text|escape}</p>
        {foreach $cards as $card}
            <form method="post" action="{$action|escape}" class="mb-2">
                {* not "token": WHMCS sets that one itself *}{$formToken nofilter}
                <input type="hidden" name="action" value="remove">
                <input type="hidden" name="id" value="{$card.id|escape}">
                <strong>{$card.name|escape}</strong>
                {if $card.expires}{$text.card_expires|escape} {$card.expires|escape}{/if}
                <button type="submit" class="btn btn-default btn-sm">{$text.card_remove|escape}</button>
            </form>
        {/foreach}
    {/if}
</div>
{$scripts nofilter}
