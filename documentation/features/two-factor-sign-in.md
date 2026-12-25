# Two-factor sign-in

From 1.9.84 a user can sign in with a code from an app on their phone as well
as their password, so a stolen password is not enough. An admin can require it
of everyone.

## Turn it on

Account › Personal settings › Two-factor sign-in › **Set up**:

1. Enter your password.
2. Scan the QR code with an authenticator app (Google Authenticator, Microsoft
   Authenticator, 1Password, Authy and any other that shows 6-digit codes), or
   type the key into it.
3. Enter the 6 digits the app shows.
4. Save the 10 recovery codes somewhere other than the phone. They are shown
   for ten minutes at most, and never again.

Every other browser signed in as you is signed out, and remembered browsers
are forgotten.

From then on the sign-in page asks for a code after the password. With *Keep
me signed in on this browser* ticked, that browser is not asked again for 14
days.

The same page moves two-factor to another phone, makes new recovery codes and
turns it off. Each asks for your password and a code.

## If you lose your phone

On the code page, open **Lost your phone?** and enter a recovery code. Each
works once. Then set up the new phone on the page you land on, with another
recovery code.

With no recovery codes left, an admin opens you under Account › User
management › **edit** and turns two-factor off for you, with their own
password. You are signed out everywhere and sign in with your password. Only
the Super user may do this for an Admin.

Nobody can do that for the Super user account the installer created. If that
user has neither the phone nor a code, run this on the database, with that
account's id (1):

```sql
UPDATE 202_two_factor_policy SET required = 0;
DELETE FROM 202_user_two_factor WHERE user_id = 1;
```

Then sign in with the password and set it up again. Resetting the password by
email does not turn two-factor off.

## Require it

Account › Settings › Two-factor sign-in › **Required for everyone**. Turn it
on for yourself first; the setting is refused until you have. Users without it
are signed out at once and set it up at their next sign-in, before they can
open any page. While it is required nobody can turn their own off.

Account › User management marks the users who have it on, and `GET /users`
answers it as `two_factor` (1 or 0). The API and the CLI cannot change it.

## What it does not cover

- **API keys**, the CLI, connected AI apps and signed-in phone apps are not
  asked for a code, and keep working when two-factor is turned on. Remove the
  ones you do not know under Account › Personal settings.
- The license key page takes a password from somebody who is not signed in. A
  user with two-factor on is told to sign in first instead.

## How it is checked

- Codes are the standard kind (RFC 6238: SHA-1, 6 digits, 30 seconds). One
  from the step before or after is taken, so the phone and the server may
  differ by about half a minute. A setup that fails says what the server's
  clock reads.
- A code signs in once. Sent twice, even at the same moment, the second is
  refused.
- Five wrong codes in a row stop codes from the app for 15 minutes, and each
  wrong one after that for twice as long, up to a day. Recovery codes still
  work. Each wrong code also counts as a failed sign-in: 10 in 15 minutes
  stop every sign-in of that user, as wrong passwords do.
- Account › Settings lists a sign-in that stopped at the code page as *Not
  completed*, and each wrong code as *Failed*. The Slack notice for a failed
  sign-in is sent for a wrong code too.
- The key is sealed in the [integration secrets](integration-secrets.md)
  store and recovery codes are stored hashed. If the sealing key is lost, codes
  from the app cannot be checked and the page says so; recovery codes still
  work.
- The sealing key is in the same database unless you set
  [`P202_SECRETS_KEY_FILE`](integration-secrets.md#the-secrets-key), so until
  then somebody with a full copy of the database and a user's password can
  work out their codes. Set it if copies leave the server.
- "Keep me signed in" skips the code on that browser for 14 days. The database
  holds only a hash of the browser's key, and of a password reset link's, so a
  copy of it stands in for neither.
