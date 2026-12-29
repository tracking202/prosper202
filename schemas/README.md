# Interface schemas

JSON Schemas (draft 2020-12) of what the API and the tracking links take and
answer. For developers; the release zip carries only the extension manifest's
(`extension-manifest.v1.schema.json`, `documentation/features/extensions.md`).

`current/` is what the code takes and answers today. The tests ask the code and
the schema the same questions and fail where they differ. `docs/openapi.yaml`
stays the reference for the API as a whole.

Each `<name>.schema.json` has a `<name>.cases.json`: examples that pass, and
counter-examples that each make one change and name where (`at`), by which
keyword (`keyword`) and why (`because`) they are refused. `routes.json` says
which route takes which format and under which scope area. Patterns are
ECMA-262: `$` is the end of the text. Python's `$` also matches before a last
newline, so a Python reader uses `\Z`.

## Formats

| Format | Where |
| --- | --- |
| [click-subid](current/click-subid.schema.json) | the SubID of a postback, pixel or uploaded report |
| [click-public-id](current/click-public-id.schema.json) | the id in cloaked links |
| [spend-ledger-write](current/spend-ledger-write.schema.json), [answer](current/spend-ledger-write-answer.schema.json) | `POST /spend-ledger` |
| [conversion-create](current/conversion-create.schema.json) | `POST /conversions`, `POST /conversions/signed` |
| [conversion-upload](current/conversion-upload.schema.json) | `POST /conversions/uploads` |
| [staged-change](current/staged-change.schema.json) | `/staged-changes`, writes to external systems included |
| [webhook-event](current/webhook-event.schema.json) | every webhook an account subscribes to |
| [platform-claims-query](current/platform-claims-query.schema.json) | `GET /reports/claims` |

Extensions are promised more than a schema's shape: every field of every
message, by name and type, in
[extension-api.v1.json](../go-cli/internal/extensioncheck/extension-api.v1.json).

What a schema cannot say (the account's currency, an hour that has not
started, a row sent twice) is in its description. The spend ledger is kept per
ad and UTC **hour**, not per day; a day is a range of hours in a named zone.
