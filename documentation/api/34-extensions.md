# Extensions API

Install, run and remove extensions: services on their publishers' own
servers that get a narrow API key, signed events and pages in fixed places.
What they are, how to write one and what each state means is in
[Extensions](../features/extensions.md). The same acts are on **My Account ›
Extensions** and in `p202 extension`.

Every route but `/extensions/self` needs the Admin or Super user role and
`access_to_api_integrations`. They sit under the `extensions` scope area
(`extensions:read` to list, read and check; `extensions:write` for the rest),
which no extension and no AI connection is given.

## Endpoints

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/extensions` | The account's extensions |
| `POST` | `/extensions` | Install one. It starts off. Answers 201 |
| `POST` | `/extensions/validate` | Read and check a manifest. Stores nothing |
| `GET` | `/extensions/self` | What an extension reads with its own key: its grant, settings and secrets |
| `GET` | `/extensions/{id}` | One, with its versions and its log |
| `POST` | `/extensions/{id}/activate` | Turn it on. Its `credentials` are in this answer only |
| `POST` | `/extensions/{id}/deactivate` | Turn it off and delete its credentials |
| `PUT` | `/extensions/{id}/settings` | Change settings and secrets |
| `POST` | `/extensions/{id}/health-check` | Ask its service whether it is well, now |
| `POST` | `/extensions/{id}/rotate-credentials` | New credentials; the old ones stop at once |
| `POST` | `/extensions/{id}/upgrade` | A newer version |
| `POST` | `/extensions/{id}/rollback` | Back to the version before |
| `DELETE` | `/extensions/{id}` | Uninstall. `?dry_run=1` previews it |

`{id}` is the extension's id from its manifest, such as
`com.example.analytics`.

## Installing and upgrading

| Field | |
| --- | --- |
| `manifest` | The manifest file's exact text, as a string. Not an object: the signature is over the bytes |
| `signature`, `public_key` | Base64, from the publisher's `.sig` file. An upgrade may leave out the key |
| `trust_publisher_key` | The key's fingerprint, `ed25519:…`: you compared it with the publisher's. Needed the first time |
| `acknowledge_unsigned` | `true` to install a manifest with no signature |
| `grant` | The permissions to give, from those the manifest asks for and you hold |

```bash
jq -n --rawfile manifest manifest.json --slurpfile sig manifest.json.sig \
  '{manifest: $manifest, signature: $sig[0].signature, public_key: $sig[0].public_key,
    trust_publisher_key: "ed25519:...", grant: ["conversions:read"]}' |
curl -X POST "https://track.example.com/api/v3/extensions" \
  -H "Authorization: Bearer $P202_API_KEY" -H "Content-Type: application/json" -d @-
```

Settings are sent as `{"settings": {"region": "eu", "token": "…"}}`. A `null`
puts a setting back to its default or removes a secret. Secrets are never
answered; `secrets` says which are set.

`DELETE` takes `{"force": true}` to go on when the service does not confirm.

## Refusals

| Status | When |
| --- | --- |
| 401 | An extension's key while it is off, quarantined or uninstalled |
| 403 | The role or key may not, or `/extensions/self` was asked with a key that is not an extension's |
| 404 | The account has no such extension |
| 409 | It does not fit this version or the state it is in: already installed, not active, settings missing, nothing to go back to, a change that cannot be reversed |
| 422 | The manifest, signature, grant or settings are wrong. `field_errors` names each |
| 503 | The extension's service did not confirm a migration or an uninstall. Nothing was changed |

Install, upgrade, rollback, deactivate and uninstall can be proposed for
approval with `?staged=1`. The proposal shows what the manifest asks for, and
Account › Proposed changes shows how the extension would stand: its version,
what it may do, and why it would be refused as things are.
Activate, `rotate-credentials` and settings cannot, because a proposal keeps
neither credentials nor secrets.
