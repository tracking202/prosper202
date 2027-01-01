# Move from RedTrack to Prosper202

`p202 migrate redtrack` reads the lists you save from RedTrack and makes the same setup in Prosper202:
categories, traffic sources, campaigns, landing pages, redirectors and tracking links.

The command never asks for your RedTrack password or key. You save RedTrack's lists as files, and it
reads the files. Nothing in RedTrack changes.

## What comes over

| In RedTrack | In Prosper202 |
| --- | --- |
| Offer source | A category, and a command that prints the network's new postback URL |
| Traffic source | A traffic source with its variables, and an account on it |
| Offer | A campaign. Its payout comes over, and RedTrack's tokens in its link become Prosper202's |
| Landing | A landing page, and a command that prints the code for it |
| Campaign | A tracking link. One that splits its visitors, or has funnels by country or device, gets a redirector as well |

These do **not** come over, and the command names each record they touch:

- **Funnels filtered by anything but country and device type** (system, browser, a sub, time of day).
  Their visitors go where the rest go until you add the rule here.
- **Prelandings, and filters on a single landing or offer.** Their campaigns are left out.
- **Clicks and sales so far.** They stay in RedTrack. Keep your RedTrack account, or export its reports,
  for as long as you need them.
- **Caps**, and weights RedTrack moves by itself. The weights in the files come over and stay as they are.

## 1. Install the command line

`p202 migrate` is in the [Go command line](../cli/10-go-cli.md), needs Prosper202 1.9.80 or later, and is
part of the free version. Check that it reaches your install, as the user the campaigns should belong to:

```bash
p202 whoami
```

## 2. Save RedTrack's lists

Make a directory and save each list in it under the name shown.

```bash
mkdir redtrack && cd redtrack
KEY='<your RedTrack API key>'
curl -s "https://api.redtrack.io/offers?api_key=$KEY&status=1,2&total=true&per=1000"    > offers.json
curl -s "https://api.redtrack.io/landings?api_key=$KEY&total=true&per=1000"             > landings.json
curl -s "https://api.redtrack.io/networks?api_key=$KEY&total=true&per=1000"             > networks.json
curl -s "https://api.redtrack.io/sources?api_key=$KEY&total=true&per=1000"              > sources.json
curl -s "https://api.redtrack.io/campaigns?api_key=$KEY&status=1,2&total=true&per=1000" > campaigns.json
cd ..
```

With more than 1000 of one, ask again with `&page=2` and save it as `offers-2.json`, and so on. The
command compares what the files hold with the total RedTrack gives and says when a page is missing.

## 3. Look before you move

```bash
p202 migrate redtrack ./redtrack --dry-run
```

This makes nothing. It prints how many records of each kind it would make, what it would leave out and
why, and what to know or to do by hand. Read those two lists before you go on.

It asks for two things the files do not say:

- **What a currency is worth**, when an offer source pays in another one than your account's:
  `--rate EUR=1.08`.
- **Your fallback page**, when every funnel of a campaign has a filter. RedTrack sends the visitors none
  of them takes to its fallback URL: `--fallback-url https://example.com/`. Without it those campaigns
  are left out.

## 4. Move

```bash
p202 migrate redtrack ./redtrack
```

It asks once, then makes everything in order. Records of yours are not changed. A category with the same
name is used again; anything else whose name you already have is made with " (RedTrack)" after its name.

What was made is kept in `p202-migrate.json` beside the files. If the run stops halfway, or you fix a
record it refused, run the same command again: it goes on where it stopped and makes nothing twice. Keep
that file until you are done.

It does not follow later changes. Edit an offer in RedTrack after the move and you edit it here too.

## 5. Switch over

The command ends with three lists. Work through them in this order, one campaign at a time, starting with
a small one:

1. **Landing pages.** Put the code from `p202 landing-page code <id>` on the page and point its button at
   the link that command prints, in place of RedTrack's.
2. **Postbacks.** Give each network the URL its `p202 conversion postback-url` command prints. Keep RedTrack's
   postback there as well if the network allows two: sales of clicks made before the switch still belong
   to RedTrack.
3. **Links in your ads.** Replace RedTrack's campaign link with the new tracking link. Until you do, no visitor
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
- **Conversions reported to your traffic source.** The command prints RedTrack's postback written with
  Prosper202's [tokens](999-prosper202-tokens.md); add it to the account with `p202 ppc-account pixel`.
- **A landing page several campaigns share.** Its code leads to one place whoever sent the visitor. When
  the campaigns lead to different offers, give each its own copy of the page.
- **Funnels with filters.** RedTrack picks by weight among all the funnels a visitor matches. Here that is
  one rule for each combination, so a campaign with two overlapping filters has a rule for the visitors
  who match both. Up to six filtered funnels in a campaign come over.
- **Paused offers** are made as campaigns and get no visitors.
