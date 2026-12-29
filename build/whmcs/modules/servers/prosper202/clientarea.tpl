{if $prosper202.state eq 'ready'}
    <p>Your Prosper202 is ready. Make its first account to start. This link works once.</p>
    <p><a class="btn btn-primary" href="{$prosper202.link|escape}" target="_blank" rel="noopener noreferrer">Set up Prosper202</a></p>
{elseif $prosper202.state eq 'linkcoming'}
    <p>Your set-up link is being made. Reload this page in a minute.</p>
{elseif $prosper202.state eq 'expired'}
    <p>Your Prosper202 is ready, but its set-up link has run out. Choose "New set-up link", then reload this page in a minute.</p>
{elseif $prosper202.state eq 'runs'}
    <p>Your Prosper202 is running.</p>
    {if $prosper202.url}<p><a class="btn btn-primary" href="{$prosper202.url|escape}" target="_blank" rel="noopener noreferrer">Open Prosper202</a></p>{/if}
{elseif $prosper202.state eq 'off'}
    <p>Your Prosper202 is switched off. Contact us if you did not expect this.</p>
{elseif $prosper202.state eq 'unknown'}
    <p>We could not check your Prosper202 just now. Try again in a few minutes.</p>
{else}
    <p>Your Prosper202 is being installed. This usually takes a few minutes.</p>
{/if}
