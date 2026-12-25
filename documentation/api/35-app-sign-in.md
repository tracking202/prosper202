# Signing an app in

From 1.9.82 an app on a person's computer can go from the address of their
Prosper202 to an API key of theirs with one approval in the browser. The
person never copies a key. This page is for whoever builds the app.

It is the authorization-code flow of
[RFC 8252](https://www.rfc-editor.org/rfc/rfc8252) (a native app and the
system browser) with PKCE, `S256` only
([RFC 7636](https://www.rfc-editor.org/rfc/rfc7636)). There is no client id
and no client secret: a secret shipped inside an app is not one.

1. The person types the server's address. The app asks `GET /connect/app`.
2. The app starts listening on a loopback address, then opens the approval
   page in the person's browser.
3. The person signs in if they are not, reads what is asked, chooses **Read
   only** or **Full access**, and allows it.
4. The browser goes to the app's loopback address with a one-time code.
5. The app sends the code to `POST /connect/app/token` and gets the key.

AI apps connect another way, through Tracking202's MCP server and
`202-account/connect-ai.php`. The two do not accept each other's codes.

## 1. Find the install

People type `track.example.com`, or an address with a folder. Try `https`
first, and read `api/v3/connect/app` under it:

```
GET https://track.example.com/p202/api/v3/connect/app
```

```json
{ "data": { "app_sign_in": 1, "approval_path": "202-account/connect-app.php" } }
```

It needs no key. Follow redirects, and from then on use the address you ended
at, without `api/v3/connect/app`: that is the **install address**. It ends in
`/`. A `404` or anything else is an older Prosper202 or no Prosper202.

Over `http` the code, the key and everything read with it can be read on the
way. Refuse it, or say so and ask, for anything but a loopback address.

## 2. Open the approval page

Make these new for every attempt, from a cryptographic random source:

- `state`: 22 to 128 characters of `A-Z a-z 0-9 . _ ~ -`
- `code_verifier`: 43 to 128 of the same characters

Listen first, on `127.0.0.1` or `::1` and a port the system picks, so the
browser never arrives before the app. Bind that address only, never
`0.0.0.0`. Then open the **system browser**, not a web view inside the app, at
the install address plus `approval_path`, with:

| Parameter | Value |
| --------- | ----- |
| `redirect_uri` | `http://127.0.0.1:<port>/callback` or `http://[::1]:<port>/callback`, exactly |
| `state` | Your `state` |
| `code_challenge` | base64url, unpadded, of the SHA-256 of the `code_verifier` |
| `code_challenge_method` | `S256` |
| `client_name` | The app's name, up to 32 characters. Not starting with "AI:" |
| `device_name` | What the person calls this device, up to 64 characters |
| `install` | The install address |

No other callback is accepted: not `localhost`, which a hosts file can point
elsewhere, not a private scheme such as `p202://`, which any app on the
computer can register, and no web address except
[Tracking202's own](#the-one-web-address). A link that gets one of these wrong
shows the person what is wrong and sends the browser nowhere.

The names are shown as what the link says, in quotation marks, and the page
tells the person it cannot check them. Characters that draw as nothing or turn
the text around are written out (`[U+202E]`), and the limits count the name as
written out. The link cannot ask for an access or preselect one: `access`,
`scope` and any other parameter are ignored.

The person needs the permission that shows API keys in Personal Settings
(`access_to_personal_settings`: Admins and Super users). Anyone else is told
so on the page, and the app hears nothing: let the person cancel in the app,
and give up after a few minutes.

## 3. Take the answer

The browser asks your listener for `GET /callback?…`:

- allowed: `code`, `state`, `iss`
- cancelled: `error=access_denied`, `state`, `iss`

Before anything else:

1. Compare `state` with yours, in constant time. Answer anything without it
   `404` and keep waiting: any program or web page on the computer can call
   the port.
2. Compare `iss` with the install address you opened, ignoring only the
   scheme and letter case of the host. If it differs, stop, and send the code
   nowhere: another server answered
   ([RFC 9207](https://www.rfc-editor.org/rfc/rfc9207)).

Answer with a short page that says to go back to the app, and stop listening.

## 4. Exchange the code

Within two minutes, once:

```
POST https://track.example.com/p202/api/v3/connect/app/token
Content-Type: application/json
```

```json
{
  "code": "<the code>",
  "code_verifier": "<your code_verifier>",
  "redirect_uri": "<the same redirect_uri>"
}
```

```json
{
  "data": {
    "api_key": "<64 characters>",
    "access": "full",
    "scope": "*",
    "device_name": "Dan's MacBook",
    "user": { "user_id": 1, "user_name": "dan" },
    "version": "1.9.82"
  }
}
```

`device_name` is the name as the install stored it. Where its database
connection cannot carry a character (an emoji, on some servers), that
character is stored as `?`.

The key is shown this once. Put it in the system's keychain, with the install
address beside it, and never in a file, a log or a URL.

| Status | `code` | Meaning |
| ------ | ------ | ------- |
| `400` | `invalid_request` | A field is missing or malformed. The code is still good |
| `400` | `invalid_grant` | The code was used, expired or never given; the verifier or `redirect_uri` is another; or the person was switched off, signed out by a new password, or lost the permission since. Start again |
| `409` | | The install's database upgrade has not run. The message names it, for the person's administrator. The code is still good |
| `422` | | An unknown field, or `?dry_run` or `?staged`, which this route refuses |
| `429` | | Too many failed exchanges from this address. Wait `Retry-After` seconds |
| `5xx` | | The key was not handed over. Start again: the code may be used up |

A code tried with a wrong verifier or `redirect_uri` is used up.

## 5. Use the key

Send `Authorization: Bearer <key>`. [`GET /me`](30-me.md) says who is signed
in and what they may do.

| Access | The key |
| ------ | ------- |
| `read` | Scope `read`: every read the person's role allows, customer records included, and no change. The v1 and v2 APIs refuse it, as they refuse any scoped key |
| `full` | No scope: everything the person's role allows, as a key made in Personal Settings |

Either way the key acts with the person's role as it is at each request. It is
refused while the person is switched off. A new password does not end it, as
it ends no other API key.

- `401`: the device was signed out, or the person was switched off. Forget
  the key and offer to sign in.
- `403` naming a scope: the person chose read only. To do more, sign in again;
  a key's access cannot be changed.

## The one web address

In preparation for a Prosper202 app that Tracking202 hosts, an install also
accepts sign-ins that go to exactly `https://app.tracking202.com/callback`. No
setting changes that address or adds another; an app of your own listens on a
loopback address, as above.

Everything on this page holds for it, with these differences:

- The approval page says that access goes to `app.tracking202.com`, and that
  Tracking202's servers will hold the key.
- `install` has to be an `https` address. A link with an `http` one is refused:
  the key would cross the internet in the clear. A sign-in on a loopback
  address takes either.
- `device_name` is up to 40 characters. The key is listed as
  `<app> on <device> via app.tracking202.com`.
- One server takes the answers of many people, so `state` has to belong to the
  browser that brings it: compare it with what that browser's own session
  holds, before the code is used.

A code approved for one address is refused with any other, this one included.

## Signing out

- **In the app**: `POST /connect/revoke` with the key removes that key. Then
  delete it from the keychain. If the server cannot be reached, say that the
  device is still listed there.
- **In Prosper202**: My Account › Personal Settings › API keys lists the
  device as `<app> on <device>` with **Sign out this device**. The app's next
  request is a `401`.

Signing in again makes another key and leaves the old one: a device's name is
only its claim, so it never removes a key. Revoke the old key first. A
device's key is not replaced with `POST /users/{id}/api-keys/replace` (`409`);
sign in again. An app with full access can make other API keys, and those stay
until they are removed, as with any full-access key.

`GET /users/{id}/api-keys` answers `device_name` for each key: `null` for one
no app signed in for.

## An app to copy from

`tests/fixtures/app-sign-in/stand-in-app.php` is a whole app in one file. It
is what the tests sign in with.
