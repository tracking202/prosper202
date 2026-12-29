# Weekly brief

Account › **Weekly brief** puts your last whole week in one page: Monday to
Sunday in your account's time zone, against the week before. Turn on **Send me
the brief every Monday morning** to get the same thing by email, Slack or
Telegram. It is off until you turn it on.

## What it says

| Part | What is in it |
| ---- | ------------- |
| Cost and revenue | What you spent, earned and made, your conversions, and your return on ad spend or cost per conversion, each with the week before |
| Made the most, Lost the most | Up to three campaigns each, by profit |
| Needs a look | What is worth knowing about the week (days with spend and no conversions, a weaker second half) and what Home lists under Needs attention |
| Waiting for your approval | Split tests with a winner, and changes an AI assistant or a script with a propose-only key asked for |
| What to do next | Campaigns to cut or grow, when the numbers are strong enough to say so |

The figures are the [client report's](../api/11-reports.md#client-report) for
that week. A change that could be chance is marked as one, and while late sales
are still to come the figures that rest on them say so. Profit is left out when
part of the revenue is in a currency other than your account's.

The sentences come from fixed rules over your own reports. No AI writes them,
and nothing leaves your server but the message itself.

## Approving a change

Each item under **Waiting for your approval** has a link. It only opens a page:

- a split test's link opens the test, with the button that sends every visitor
  to the winner. The test is read again when you press it, and refused if it
  changed since.
- a proposed change's link opens that one change on Account › Proposed
  changes. It works for you alone, once you are signed in, until the change
  expires.

The brief itself proposes and changes nothing.

Proposed changes are kept in files only the web server's user can read. If your
cron job runs as another user, the brief says they could not be read and points
to the page that lists them. Run the cron job as the web server's user to have
them in it.

## When it is sent

The hourly cron job sends it on Mondays from 06:00 in your account's time zone,
to the channels that are on under Account › Personal Settings › Money-loss
alerts. Nothing is sent when neither week recorded anything, or when your role
may not see campaign figures.

One that cannot be put together, or that the server's mail program refuses with
no other channel on, is tried again within the hour, three times in all. After
that it waits for the next Monday, and the page says why.

## API and command line

| What | API | CLI |
| ---- | --- | --- |
| Read it now | `GET /reports/weekly-brief` | `p202 brief show` |
| See whether it is sent, when and where to | `GET /users/{id}/weekly-brief` | `p202 brief status` |
| Turn it on or off | `PUT /users/{id}/weekly-brief` | `p202 brief set --enabled 1` |
