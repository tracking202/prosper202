# What needs attention

One list of what needs attention on your account, for a dashboard to show and
dismiss: the alerts and notices Home shows, in the same words, and the
campaigns that lose money. The CLI is `p202 attention`.

| Method | Path | Auth | Description |
| ------ | ---- | ---- | ----------- |
| `GET` | `/dashboard/attention` | Bearer | The list (`include_dismissed=1` adds what was dismissed) |
| `POST` | `/dashboard/attention/{item}/dismiss` | Bearer | Hide an item, here and on Home |
| `POST` | `/dashboard/attention/{item}/restore` | Bearer | Show it again |

The list is always your own account's. Reading it needs the key scope
`dashboard:read`, dismissing `dashboard:write`.

## The signals

| `signal` | What it finds | Who sees it |
| -------- | ------------- | ----------- |
| `alerts` | [Money-loss alerts](../features/money-loss-alerts.md) seen in the last 7 days | every role |
| `postbacks_unsent` | Conversion postbacks to your traffic sources that the cron job has left unsent | every role |
| `postback_token` | Postbacks and pixels accepted without your postback token, or refused for want of it since it became required | `access_to_api_integrations` |
| `google_feed` | Google Ads still fetching a conversion feed that no longer sends any | `access_to_setup_section` and `access_to_campaign_data` |
| `losing_campaigns` | Campaigns [`GET /reports/waste`](11-reports.md) is sure lose money (its `waste` verdict), over the last 7 days | `access_to_campaign_data`, and a key with `reports:read` |

Up to 10 of each are listed: what is still going on first, then the alerts
that have ended.

## Nothing wrong, or not read

`signals` says what became of each one, so an empty `data` is not taken for
"all is well" when a read failed:

| `status` | Meaning |
| -------- | ------- |
| `read` | Read; `items` were listed, and `truncated` says there are more |
| `failed` | Could not be read just now; the server's error log says why |
| `not_judged` | The campaigns cannot be judged: no revenue is recorded, or some is in another currency. `reason` says what `GET /reports/waste` needs |
| `not_permitted` | Your role or key may not see it; `reason` says what it needs |

`complete` is true when every signal you may see was read and judged. When
none at all could be read, the answer is an error.

```json
{
  "data": [
    {
      "id": "alert-12",
      "signal": "alerts",
      "kind": "conversions_stopped",
      "title": "Conversions stopped",
      "message": "Spring Sale (campaign #7) has had no conversion for 11 hours.",
      "active": true,
      "campaign_id": 7,
      "first_seen_at": 1790000000,
      "last_seen_at": 1790003600,
      "page": "tracking202/setup/inbound_log.php",
      "page_label": "See what its postbacks and pixels last sent (Setup › Inbound Log)",
      "actions": [],
      "figures": null,
      "dismissed": false,
      "dismissed_at": null,
      "dismissed_until": null
    }
  ],
  "signals": {
    "alerts": { "status": "read", "items": 1, "truncated": false, "reason": null },
    "losing_campaigns": { "status": "not_permitted", "items": 0, "truncated": false, "reason": "Needs the access_to_campaign_data permission" }
  },
  "complete": true,
  "alert_days": 7,
  "losing_days": 7,
  "dismissed_for_days": 7
}
```

`page` is a path from the install's root. A losing campaign's `figures` are
`total_cost`, `total_income`, `total_leads`, `overspend`, `sure` (percent),
`currency` and `days`.

## Dismissing

A dismissal is the account's: Home leaves the item out too. It changes
nothing about the problem.

- **An alert** stays dismissed, with that campaign's earlier alerts of the
  same kind. The next incident is a new alert and is shown.
- **Anything else** is hidden for 7 days (`dismissed_until`), or until it is a
  new incident (the cron job ran and stopped again), then shown again if it is
  still there.

An `id` names the incident it was read for. Read it from the list: an id whose
problem has ended, or another account's, is a 404. An item your role may not
see is a 403.

```bash
curl -s -X POST "$P202/api/v3/dashboard/attention/alert-12/dismiss" -H "Authorization: Bearer $KEY"
```

The alerts' settings are
[`/users/{id}/alert-settings`](14-users.md#money-loss-alert-endpoints).
