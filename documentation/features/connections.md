# Connections

Account › API integrations opens with **Your connections**: everything this
install receives sales from or sends to, and whether it works. The same list is
`p202 integration list` and `GET /api/v3/integrations`.

| Connection | Key | Direction |
|---|---|---|
| A provider set up on this page | its id, for example `shopify` | in, or out for a chat webhook or a scoring service |
| Your postback and pixel URLs | `postbacks` | in |
| Postbacks to your traffic sources | `traffic-sources` | out |
| A destination | `destination-2` | out |
| A webhook | `webhook-3` | out |
| An ad platform account | `ad-1` | out |
| A mobile app | `app-4` | in |
| A direct network | `network-5` | out |

A user sees the connections whose own pages their role may open. One with
access to Setup but not to API integrations finds the list under Account ›
Integration Status.

## Status

| On the page | Meaning |
|---|---|
| Working | The newest event went through |
| Newest failed | The newest event failed, and most before it went through |
| Failing | At least half of the recent events failed, or nothing can get through as it is set up |
| Waiting for its first | It is set up and nothing has come or gone yet |
| Paused | It is switched off |
| Set up | It is set up, and no log is kept of it, or the log no longer holds any of its events (Slack's and Telegram's keep 30 days) |
| Not set up | Its key is not saved |

In the API and the CLI these are `working`, `some_failed`, `failing`, `waiting`,
`off`, `no_history` and `not_set_up`.

Failures are counted over its newest 100 events, as its log keeps them. Tests
are not counted, nor is a delivery that still waits for its first try. A
connection that needs a look is listed first.

## One connection

Its page has the URLs to give the provider, whether its secret is saved and
when it was replaced, its newest 10 events with why each failed, and a link to
its whole log. The secret itself is never shown.

**Test** walks a sample through it and says how each step went. Nothing is
recorded: no click, no conversion, no sale. The page says beforehand whether
something is sent:

- A provider that notifies this install, and postbacks: nothing. The sample is
  made and read on your server.
- A webhook: one signed `webhook.test` event to its address.
- A destination: one made-up conversion, marked as a test, which the platform
  does not count.
- An ad platform account: one read of the account.
- A chat webhook: one message that says it is a test.
- A click scoring service: one lookup, which uses one of your credits.

An attribution export's webhook belongs to that one export, so it is in the
[Outbound Log](outbound-deliveries.md) and is not a connection.

Traffic source postbacks, apps and direct networks have no test: a made-up
postback would count as a sale at the traffic source.

**Disconnect**, under Advanced, removes a provider's saved secret. Its log
stays.

## API keys

A key with scopes needs `integrations:read` to list and `integrations:write`
to test. Testing a destination also needs `destinations:write`, and an ad
account `ad-connections:write`.
