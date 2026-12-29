# The WHMCS module

Sells Prosper202 as a **product add-on** of a cPanel product. WHMCS and its own cPanel module make the hosting account; this
asks Prosper202's Partner Platform to put a Prosper202 on it, and suspends, resumes and ends it with the add-on. It is for
hosting partners: it needs a partner credential, and the server's agent paired with `--whm`
([`agent/PROTOCOL.md`](../../agent/PROTOCOL.md), "cPanel servers").

## Set up

It needs WHMCS 8 on PHP 7.4 or newer, with its cron job running.

1. Copy `modules/servers/prosper202` into `modules/servers/` of WHMCS.
2. **Configuration > System Settings > Servers:** add a server of the module Prosper202. Hostname: the partner API's address,
   without `https://`. Password: the partner credential (`p202p_...`). Secure: on. "Test Connection" then says it works.
3. Give your cPanel server in WHMCS and its Prosper202 host the same name: the host's label is the hostname (or the name) WHMCS
   has for the server. Or write the host's id into the add-on's "Prosper202 host".
4. **Product Addons:** make an add-on, choose this module and server under Module Settings, enter the plan code from your
   agreement, and offer it with your cPanel products. Module set-up "when the first payment is received" fits.
5. Order one for a test account of your own first, and end it again.

## What happens

| In WHMCS | At Prosper202 |
|---|---|
| Create, on payment or by hand | Asks for the install as soon as the cPanel account has a user name and domain and its service is Active. The add-on stays Pending, with a "Not finished yet" message, in the Module Queue too |
| Each cron run | Reads those on their way. When one runs, WHMCS marks the add-on Active and sends its welcome e-mail |
| Create again, or "Try again" | Has the server repeat a step that stopped. An answer that was lost is asked for again under the same key, so nothing is installed twice |
| Suspend, Unsuspend, Terminate | The same there. What the server then could not do is in the Activity Log |
| The cPanel service is suspended, cancelled or marked as fraud | Suspended, and resumed when the service is active again |
| The cPanel service or the add-on is terminated | Ended |
| The add-on is cancelled, or deleted from WHMCS | Suspended if it ever ran, since its data is the customer's: terminate it to end it. Ended if it never ran |

The customer's page has one button: to make the first account, later to open Prosper202. That link gives the install to whoever
has it, so it is read when the page is opened and is not stored or logged. Whoever may read this WHMCS's servers can use the
credential: revoke it at Prosper202 if WHMCS is ever broken into.

**The credential replaces itself.** It is good for 90 days unless your agreement says otherwise. In its last third the cron job asks for a
new one, sees that it works, and stores it as the server's password; the old one works on for a day. The Activity Log says so. If the
cron job was off until it ended, ask Prosper202 for a new one and enter it by hand; the Activity Log says that once a day.

One table, `mod_prosper202_installs`, says which add-on has which deployment. Keep it when you change the module.

## What it does not do

- Move an install to another server: ask for the move at the partner API. The add-on goes on with the same deployment.
- Upgrade Prosper202, or install on anything but cPanel.
- Stand as a product of its own: the account under it has to be there first.

## Not yet seen in a real WHMCS

WHMCS is closed and licensed, so this is built from its published references. `tests/Install/WhmcsModuleTest.php` runs every
entry point with stand-ins for WHMCS and for the partner API. By hand, in a WHMCS with one partner, look at:

1. the add-on becoming Active from the cron job, with one welcome e-mail (`Addon::legacyProvision()` does both);
2. the server's password being read and replaced by the cron job (`DecryptPassword`, `EncryptPassword`): a replaced one still passes
   "Test Connection";
3. the customer's page in your theme, and its "New set-up link" button;
4. a cPanel account terminated by WHMCS taking the install with it, whichever of the two WHMCS ends first.
