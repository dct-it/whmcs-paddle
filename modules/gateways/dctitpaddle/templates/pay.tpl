<div class="text-center" style="padding: 3rem 0">
    <p>{$text|escape}</p>
    <noscript><p>JavaScript is needed to open the payment window.</p></noscript>
</div>
<script src="https://cdn.paddle.com/paddle/v2/paddle.js"></script>
<script>
    {if $sandbox}Paddle.Environment.set('sandbox');{/if}
    {* Paddle opens the window by itself, because the payment is in the address. *}
    Paddle.Initialize({ldelim}
        token: {$clientToken nofilter},
        checkout: {ldelim} settings: {ldelim} allowLogout: false, variant: 'one-page', successUrl: {$home nofilter} {rdelim} {rdelim}
    {rdelim});
</script>
