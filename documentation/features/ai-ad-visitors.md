# A question and matching wording for AI ad visitors

OpenAI does not tell you what a visitor asked ChatGPT, or which context hint
showed them your ad. A landing page can fill that gap for visitors who come
from an AI ad, and for no one else:

- it **asks** up to three short questions, and records each answer in the
  click's C1, C2, C3 or C4, so any report grouped by that variable shows the
  answers with their conversions and revenue;
- it **words** the page for the ad's theme, from wording you wrote.

It is off for every page until you turn it on. It runs on simple and advanced
pages, wherever the page loads the landing page script.

## Setting it up

In **Setup › Landing Pages**, edit the page and open **ChatGPT and AI ad
visitors**:

1. Write a question, and 2 to 6 answers, one a line. A second and a third
   question are optional; each is recorded in a variable of its own. While the
   page's [split test](split-tests.md) is on it uses C4, so no question can.
2. Write the page's wording for each theme your ad groups use (below), or
   leave it empty.
3. Turn on **Show these to AI ad visitors on this page**.

To see it, open your page with
`?utm_source=chatgpt&utm_medium=paid&p202_theme=<theme>` on its URL. That view
is recorded as a click, as any view is.

## Who sees it

A visitor whose page URL shows one of these:

- a `t202id` of a tracker on your ChatGPT Ads traffic source;
- OpenAI's click id, `oppref`;
- `utm_source` naming an AI assistant (`chatgpt`, `openai`, `copilot`,
  `perplexity`, `gemini`, `grok`, or its domain) **and** a paid `utm_medium`
  (`paid…`, `cpc`, `cpm`, `cpa`, `ppc`, `ad`, `ads`). ChatGPT puts
  `utm_source=chatgpt.com` on links in its ordinary answers too, so the source
  alone is not an ad.

OpenAI's ad reviewer (`OAI-AdsBot`) sees what those visitors see, whichever URL
it opens. Everyone else sees the page as it is, and so does everyone when the
script does not load, or the settings cannot be read.

A rotator that sends the visit to your page does not
pass `t202id` or the `utm_` values on, so behind one the page can recognize the
visitor only by `oppref`, which the rotator passes on while the page's
[ChatGPT Ads pixel](chatgpt-ads.md#4-put-openais-pixel-on-your-landing-page) is
on.

## Wording by theme

Give each ad group one theme of hints, and name the theme on its link with
`p202_theme`, added to the ad group's tracking template:

```
…&p202_theme=gifts
```

Mark the elements whose wording may change, and write each theme's wording in
the form:

```html
<h1 data-p202-theme-text>Find the right present</h1>
<a href="…" data-p202-theme-text="button">Start</a>
```

```
gifts: Gifts that arrive by Friday
gifts.button: See the gifts
```

A theme is 1 to 40 lowercase letters, digits, `-` or `_`. The URL only names
one: its text is never put on the page, and a theme you wrote nothing for leaves
the page's own wording. The wording replaces everything inside the element, so
mark the element that holds the text and not one with an image in it. Keep the
wording and the page's offer in line with the ad: OpenAI's ad policies ask that
the landing page match the ad.

The wording changes when the script runs, so load it in the page's `<head>` to
have it changed as early as possible.

## The question

It appears in a card over the bottom of the page and moves nothing else. It
takes no focus until the visitor uses it, works from the keyboard (Escape closes
it), and follows the device's light or dark setting. A visitor who answers or
closes it is not asked again in that tab. A visit that already has a value in a
question's variable is not asked that question.

The answers are recorded on the click of that page view, and only an answer you
wrote for the page is accepted; nothing the visitor types is stored.

**Consent.** A visitor the account's privacy setting holds back is asked only
after their yes, and one who refused, or whose browser sends Global Privacy
Control, never is ([Visitor consent](consent.md)). Do not ask for anything your
privacy notice does not cover, and nothing about health, religion or the like.
The wording needs no consent: it is read from the page's own URL and kept
nowhere.

**A Content-Security-Policy** on the page must allow your Prosper202 domain in
`script-src` and `connect-src`, and the card's styles in `style-src`
(`'unsafe-inline'`), as the built-in consent banner does.
