# Attribution troubleshooting

| Symptom | Check | Fix |
| ------- | ----- | --- |
| Reports are empty | `p202 attribution queue` — is `pending` growing? | The worker is not running: schedule `202-cronjobs/index.php` (or `attribution-worker.php`) every minute and run it once by hand to see its output |
| Some conversions never get credits | Account › Attribution lists them under **What failed and why**, with each one's tries and reason (`p202 attribution queue` shows the same `attempts` and `last_error`) | Fix what the reason names, then press **Try again now** on the page, or run `p202 attribution retry` (`POST /attribution/queue/retry`): it makes your account's failed rows due and runs the worker once. `php 202-cronjobs/attribution-worker.php --retry-now` does the same for every account |
| The worker exits with a database error | Its output names the table or connection | Every row stays queued; once the database is fixed the next run processes them — nothing is lost |
| Journeys do not join visitors the tracker found to be one person | `p202 attribution queue` — `merges_failing`, and `merge_rows` with each merge's `last_error`; the Attribution page lists the same under **What failed and why** | A failing merge is tried again by itself (a minute, doubling to an hour) while the rest carry on; `last_error` names the database's error. **Try again now** on the Attribution page (or `php 202-cronjobs/attribution-worker.php --retry-now`) makes failed merges due again at once. A merge 1.9.79 retired (`merges_retired`, a person with more visitor keys than one statement can name) is taken again by the worker's next run from 1.9.80 on |
| A model change never reaches the reports | `p202 attribution queue` — `models_failing`, and `model_rows` with each model's `last_error`; the Attribution page lists the same under **What failed and why** | A model whose recompute fails is tried again by itself (a minute, doubling to an hour) while the other models, the merges and the backlog carry on; `last_error` names the database's error. **Try again now** on the Attribution page (or `php 202-cronjobs/attribution-worker.php --retry-now`) makes failed recomputes due again at once, and an edit that changes what the model computes starts its recompute over at once |
| A model shows `status: invalid` | `p202 attribution model get <id>` shows `status_reason` | Send a corrected `--weighting-config` with `p202 attribution model update`; the other models keep computing meanwhile |
| Every journey is one touch | `p202 attribution journeys` — look at `unidentified` and `one_touch_by_browser` | Clicks without a visitor key cannot be joined: check the campaign's identity setting, that landing pages load the tracking script, and that clicks go through your tracking domain. Some browsers clear redirect-domain cookies; the by-browser share shows how much |
| A report answers 409 | The message names the model and its status | Report on an active model, or activate/fix it |
| Credits under a model do not match the conversion value | They always do for counted conversions; a conversion that was superseded, deleted or fully reversed has none | `p202 attribution journey <conv_id>` shows the conversion's journey, its credits, and whether it is still queued |
| An export stays `pending` | `p202 attribution export get <id>` — is `run_at` in the future? | The minutely cron runs due exports; run `php 202-cronjobs/attribution-exports.php` by hand to see its output |
| An export `failed` | Its file was not made; `last_error` names the reason (a model switched off, a run that stopped three times) | Fix it, then `p202 attribution export retry <id>` |
| An export is `completed` but its webhook did not get the file | `webhook_delivery` in `p202 attribution export get <id>` (or Setup › Outbound Log) has its `status`, tries and reason: the status the receiver answered, never its text, which is in the receiver's own log | A `pending` one is tried again by itself for about three days. Fix what a `failed` one names, then `p202 attribution export retry <id>` sends the same file again; the file can be downloaded either way |
| A webhook URL is refused | The error names the address the host resolved to and why | Use the receiver's public https address. A receiver on your own network needs `P202_WEBHOOK_ALLOW_NETWORKS` in `202-config.php`; metadata and link-local addresses are never allowed |
| Every webhook fails with "P202_WEBHOOK_ALLOW_NETWORKS entry … is not a network" | `202-config.php` | Write each entry in CIDR form (`10.20.0.0/16`); until then no webhook, and no traffic-source postback, is sent, on purpose (postbacks wait and are retried) |
| Every webhook fails with "P202_EGRESS_PROXY in 202-config.php is … which is not a proxy URL" (or "The egress proxy saved on Account › Settings is …") | `202-config.php`, or Account › Settings › Egress proxy | Write it as `http://host:port` (or `https://`; in 202-config.php `user:password@` percent-encoded, on the page in their own boxes); until then nothing this server sends out is sent, on purpose (postbacks and webhooks wait and are retried) |
| Behind an egress proxy, deliveries fail with "CONNECT tunnel failed, response 403" | Account › Settings › Egress proxy › Test connection, and the proxy's access log | Allow CONNECT to the receiver's port (443; 80 and any other a network's postback URL names). The proxy is asked for the checked address, never the host name, and the TLS inside the tunnel is verified against the real host, so a proxy that replaces certificates cannot carry these requests |

The worker's output line (cron log) reads, for example:

```
attribution-worker: processed 42 (cleared=2, credited=40); merges re-queued 1; model changes fanned out 0; still due 0
```

A run in which a merge failed says so after the count:
`merges re-queued 1 (1 failed)`, and a run in which a model's recompute
failed the same way: `model changes fanned out 1 (1 failed)`.
