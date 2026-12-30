# Move from Binom to Prosper202

`p202 migrate binom` reads the lists you save from Binom and makes the same setup in Prosper202:
categories, traffic sources, campaigns, landing pages, redirectors and tracking links.

The command never asks for your Binom password or key. You save Binom's lists as files, and it
reads the files. Nothing in Binom changes.

## What comes over

| In Binom | In Prosper202 |
| --- | --- |
| Affiliate network | A category, and a command that prints the network's new postback URL |
| Traffic source | A traffic source with its variables, and an account on it |
| Offer | A campaign. Its payout comes over, and Binom's tokens in its link become Prosper202's |
| Landing | A landing page, and a command that prints the code for it |
| Campaign | A tracking link. One that splits its visitors gets a redirector as well |

These do **not** come over, and the command names each record they touch:

- **Rules.** Binom numbers a rule's conditions and does not publish what the numbers mean. Each rule is
  listed by name; its visitors go where the rest go until you add it here with
  `p202 rotator set-rules`.
- **Clicks and sales so far.** They stay in Binom. Keep your Binom account, or export its reports,
  for as long as you need them.
- **Caps**, and weights Binom moves by itself. The weights in the files come over and stay as they are.

## 1. Install the command line

`p202 migrate` is in the [Go command line](../cli/10-go-cli.md), needs Prosper202 1.9.84 or later, and is
part of the free version. Check that it reaches your install, as the user the campaigns should belong to:

```bash
p202 whoami
```

## 2. Save Binom's lists

Make a directory and save each list in it under the name shown.

Binom runs on your own server, so the address is your tracker's. Put its API address and key in first:

```bash
mkdir binom && cd binom
API='https://<your tracker>/<its API file>'
KEY='<its API key>'
curl -s "$API?api_key=$KEY&action=offer@get_all"                          > offers.json
curl -s "$API?api_key=$KEY&action=landing@get_all"                        > landings.json
curl -s "$API?api_key=$KEY&action=affiliate_network@get_all"              > networks.json
curl -s "$API?api_key=$KEY&action=traffic_source@get_all&tokensInclude=1" > sources.json
```

Campaigns are asked for one at a time, by the id Binom shows beside each:

```bash
for id in 12 15 31; do
  curl -s "$API?api_key=$KEY&action=campaign@get_full&id=$id" > campaigns-$id.json
done
cd ..
```

## 3. Look before you move

```bash
p202 migrate binom ./binom --dry-run
```

This makes nothing. It prints how many records of each kind it would make, what it would leave out and
why, and what to know or to do by hand. Read those two lists before you go on.

**If it says a record has no field of some name**, your version of Binom calls it something else. Binom
publishes what its API takes and not what it answers, so the command looks for the names it takes, and
otherwise lists the fields the file does have instead of guessing. Say which one it is, or `none` to go
without:

```bash
p202 migrate binom ./binom --field offers.network=affiliate_network_id --dry-run
```

Binom's offers name no currency, so their payouts are read in your account's. Change the ones that are
paid in another with `p202 campaign update`.

## 4. Move

```bash
p202 migrate binom ./binom
```

It asks once, then makes everything in order. Records of yours are not changed. A category with the same
name is used again; anything else whose name you already have is made with " (Binom)" after its name.

What was made is kept in `p202-migrate.json` beside the files. If the run stops halfway, or you fix a
record it refused, run the same command again: it goes on where it stopped and makes nothing twice. Keep
that file until you are done.

It does not follow later changes. Edit an offer in Binom after the move and you edit it here too.

## 5. Switch over

The command ends with three lists. Work through them in this order, one campaign at a time, starting with
a small one:

1. **Landing pages.** Put the code from `p202 landing-page code <id>` on the page and point its button at
   the link that command prints, in place of Binom's.
2. **Postbacks.** Give each network the URL its `p202 conversion postback-url` command prints. Keep Binom's
   postback there as well if the network allows two: sales of clicks made before the switch still belong
   to Binom.
3. **Links in your ads.** Replace Binom's campaign link with the new tracking link. Until you do, no visitor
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
- **Conversions reported to your traffic source.** The command prints Binom's postback written with
  Prosper202's [tokens](999-prosper202-tokens.md); add it to the account with `p202 ppc-account pixel`.
- **A landing page several campaigns share.** Its code leads to one place whoever sent the visitor. When
  the campaigns lead to different offers, give each its own copy of the page.
