# Move from Voluum to Prosper202

`p202 migrate voluum` reads the lists you save from Voluum and makes the same setup in Prosper202:
categories, traffic sources, campaigns, landing pages, redirectors and tracking links.

The command never asks for your Voluum password or key. You save Voluum's lists as files, and it
reads the files. Nothing in Voluum changes.

## What comes over

| In Voluum | In Prosper202 |
| --- | --- |
| Affiliate network | A category, and a command that prints the network's new postback URL |
| Traffic source | A traffic source with its variables, and an account on it |
| Offer | A campaign. Its payout comes over, and Voluum's tokens in its link become Prosper202's |
| Lander | A landing page, and a command that prints the code for it |
| Campaign | A tracking link. One that splits its visitors, or has rules by country or device, gets a redirector as well |

These do **not** come over, and the command names each record they touch:

- **Rules by anything but country and device type** (system, browser, connection, a variable). Their
  visitors go where the rest go until you add the rule here.
- **Listicles, and paths through more than one page.** Their campaigns are left out.
- **Clicks and sales so far.** They stay in Voluum. Keep your Voluum account, or export its reports,
  for as long as you need them.
- **Caps**, and weights Voluum moves by itself. The weights in the files come over and stay as they are.

## 1. Install the command line

`p202 migrate` is in the [Go command line](../cli/10-go-cli.md), needs Prosper202 1.9.84 or later, and is
part of the free version. Check that it reaches your install, as the user the campaigns should belong to:

```bash
p202 whoami
```

## 2. Save Voluum's lists

Make a directory and save each list in it under the name shown.

Create an access key in Voluum and exchange it for a session token:

```bash
mkdir voluum && cd voluum
curl -s -X POST https://api.voluum.com/auth/access/session \
  -H 'Content-Type: application/json' -d '{"accessId":"<id>","accessKey":"<key>"}'
```

Send the token it answers with each of these:

```bash
TOKEN='<token>'
curl -s -H "cwauth-token: $TOKEN" https://api.voluum.com/offer             > offers.json
curl -s -H "cwauth-token: $TOKEN" https://api.voluum.com/lander            > landers.json
curl -s -H "cwauth-token: $TOKEN" https://api.voluum.com/campaign          > campaigns.json
curl -s -H "cwauth-token: $TOKEN" https://api.voluum.com/flow              > flows.json
curl -s -H "cwauth-token: $TOKEN" https://api.voluum.com/affiliate-network > affiliate-networks.json
curl -s -H "cwauth-token: $TOKEN" https://api.voluum.com/traffic-source    > traffic-sources.json
cd ..
```

Delete the access key in Voluum afterwards.

**Without API access**, the CSV files of Voluum's bulk edit do for offers and landers: save them as
`offers.csv` and `landers.csv`. They hold the networks' ids and not their names. `campaigns.csv` is read
too, but it does not say where a campaign sends its visitors, so its campaigns are left out unless they
use a flow and `flows.json` is there.

## 3. Look before you move

```bash
p202 migrate voluum ./voluum --dry-run
```

This makes nothing. It prints how many records of each kind it would make, what it would leave out and
why, and what to know or to do by hand. Read those two lists before you go on.

If offers are paid in another currency than your account's, it asks what one unit is worth:

```bash
p202 migrate voluum ./voluum --rate EUR=1.08 --dry-run
```

## 4. Move

```bash
p202 migrate voluum ./voluum
```

It asks once, then makes everything in order. Records of yours are not changed. A category with the same
name is used again; anything else whose name you already have is made with " (Voluum)" after its name.

What was made is kept in `p202-migrate.json` beside the files. If the run stops halfway, or you fix a
record it refused, run the same command again: it goes on where it stopped and makes nothing twice. Keep
that file until you are done.

It does not follow later changes. Edit an offer in Voluum after the move and you edit it here too.

## 5. Switch over

The command ends with three lists. Work through them in this order, one campaign at a time, starting with
a small one:

1. **Landing pages.** Put the code from `p202 landing-page code <id>` on the page and point its button at
   the link that command prints, in place of Voluum's.
2. **Postbacks.** Give each network the URL its `p202 conversion postback-url` command prints. Keep Voluum's
   postback there as well if the network allows two: sales of clicks made before the switch still belong
   to Voluum.
3. **Links in your ads.** Replace Voluum's campaign link with the new tracking link. Until you do, no visitor
   goes through Prosper202.

Then click the new link yourself, go through to the offer, and look for the click:

```bash
p202 click list --limit 1
```

## Check these by hand

- **Cost.** A cost per click comes over. When the traffic source sends the cost of each click, the links
  carry it as `t202b`, which counts once you turn it on: the command prints how
  ([dynamic bids](999-dynamic-cpc-bids.md)).
- **Offers whose payout comes from the postback** have a payout of 0 here. Their network's postback has to
  carry the amount.
- **Conversions reported to your traffic source.** The command prints Voluum's postback written with
  Prosper202's [tokens](999-prosper202-tokens.md); add it to the account with `p202 ppc-account pixel`.
- **A landing page several campaigns share.** Its code leads to one place whoever sent the visitor. When
  the campaigns lead to different offers, give each its own copy of the page.
