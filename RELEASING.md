# Releasing Prosper202

This guide is for **maintainers** cutting a new Prosper202 release. End users
never run any of this — they download the finished zip from the
[Releases page](https://github.com/tracking202/prosper202/releases) (see the
"Download & Upload" track in the [README](README.md)).

> Audience note: this is the engineering release process. The commercial
> upgrade *policy* (pricing, free-after-six-months) lives in
> [`documentation/setting-up-prosper202-pro/999-prosper202-release-cycle.md`](documentation/setting-up-prosper202-pro/999-prosper202-release-cycle.md).

## What a release is

A release is a single self-contained zip, `prosper202-<version>.zip`, that
bundles everything a server needs to run with **no terminal, no Composer, and
no Go toolchain**:

- The application source from a clean `git archive` of the tag, minus
  everything only developers or CI need (see below).
- `vendor/` installed with `composer install --no-dev --optimize-autoloader`
  **from the committed `composer.lock`**, so the zip carries exactly the
  dependency set CI tested.
- Pre-built Go CLI binaries for all six targets (linux/darwin/windows ×
  amd64/arm64) under `go-cli/dist/`.

The CLI is also published on its own: `p202_<version>_<os>_<arch>.tar.gz` (`.zip`
for Windows) for the same six targets, with `checksums.txt` over them
(`build/scripts/package-cli.sh`, from the same binaries the zip carries).

That is the "download the release, not the git clone" promise: shared-hosting
users upload the zip and the browser wizard does the rest.

## What goes in the zip: `build/release-manifest.php`

The zip is extracted straight into a web root, so everything in it is deployed
and usually reachable over HTTP. [`build/release-manifest.php`](build/release-manifest.php)
decides what ships, and it is **fail-closed**. Every top-level path must be
listed under either `ship` or `exclude`, and an unlisted one stops the build.
`keep_only` reduces a shipped directory to named children: only
`go-cli/dist`, two skills under `.claude/` (onboarding, and the eval case
format `p202 eval run` names), and two fixtures under `tests/` (the SDK
contract vectors and the eval cases the bundled SDKs and CLI point at) ship.
`exclude_nested` removes dev files inside shipped directories, such as
`202-config/PHPStan` and the portal's analytics contract.

`build/scripts/release-tree.php` enforces it at three points:

- **Every pull request** runs `release-tree.php check-manifest` against the
  tracked files (the `release-manifest` job in `pr-checks.yml`), together with
  `composer validate`, which fails when `composer.lock` has drifted from
  `composer.json`. It then installs with `--no-dev` and runs
  `release-tree.php check-refs`, verify's class check below on the tracked
  files that ship, so a wrong class name fails there and not at the tag.
- **`prune`** removes the excluded paths from the staged tree. It refuses,
  before deleting anything, if a path is unclassified.
- **`verify`** checks the pruned tree before it is zipped:
  - nothing excluded remains;
  - `vendor/` is exactly the locked runtime set, with no dev packages;
  - every namespaced class the shipped PHP imports or names qualified
    (`Commands\Foo`, `\Full\Name`) is declared in the shipped code or found by
    the shipped autoloader (case-exactly, as on Linux), so a missing vendor
    package or a dev-only class fails the build. Unqualified names and class
    names in strings are not seen;
  - every tracked file that ships is in the tree at exactly its tracked path
    (see "Building locally" for why case matters);
  - all six Go binaries are present;
  - no file is group- or world-writable (suPHP hosts answer 500 for those).

The container image installs the same locked set: the Dockerfile copies
`composer.lock` with `composer.json` and runs `composer validate` before
`composer install --no-dev`, and the Docker Image workflow runs verify's vendor
check on its own (`release-tree.php vendor`) in the built image, against the
checkout's lock.

Adding a file at the repository root? Put it under `ship` if a server needs it
at runtime, under `exclude` if only contributors do. Adding a Composer package?
Run `composer require` (or `composer update <pkg>`) and commit `composer.lock`;
the platform is pinned to PHP 8.3 in `composer.json`, so the lock resolves for
the oldest PHP the app supports, whatever PHP you run locally.

## Upgrades are one-way: a database backup is required

Upgrading an install changes its database in place, and there is no
downgrade. **Restoring a backup taken before the upgrade is the only way
back.** Putting the old files back is not a rollback: from 1.9.76 the upgrade
makes `202_conversion_logs.dedupe_key` `NOT NULL` with no default (and drops
`uniq_click_transaction`), so 1.9.55 code redeployed on an upgraded database
inserts conversions that strict mode refuses or that collide on
`uniq_click_dedupe` — it can no longer record conversions at all.

Every release's notes, and anyone walking an operator through an upgrade,
must say so before the upgrade is started. The Release workflow refuses to
publish notes that do not (see "Write the release notes" below). The upgrade page
(`202-config/upgrade.php`) says it above its button on every upgrade
(`#upgrade-backup-warning`). A backup means a full `mysqldump` (or the
host's snapshot) of the Prosper202 database, taken after the site stops
taking traffic and before the upgrade page is opened; see
`documentation/features/measurement-rewrite-plan.md` §7.5a.

## Signed releases: the 1-click upgraders install nothing else

The Release workflow publishes two zips and a detached Ed25519 signature of
each: `prosper202-<version>.zip` (the files under `prosper202/`, for a manual
upload) and `prosper202-<version>-upgrade.zip` (the same tree at the zip's
root, the layout the 1-click upgraders extract), each with a `.sig` beside it
(the base64 signature on one line). The build job runs Composer and never
sees the key; on a `v*` tag the `publish` job signs the zips and publishes the
Release. It uses the secret `P202_RELEASE_SIGNING_KEY` (a base64 Ed25519 secret
key) of the `release` environment, which only `v*` tags may use and which waits
for its required reviewer, and it fails the release when the secret is missing or its public half is not
`ReleaseSignature::PUBLIC_KEY` in `202-config/Update/ReleaseSignature.php`.

An install's 1-click upgrader (`202-account/auto-upgrade.php` and
`202-account/auto-upgrade-premium.php`) downloads over HTTPS from
`my.prosper202.com` only (or its former name, `my.tracking202.com`, which the
feed may still give), follows a redirect only to those over HTTPS, and checks the downloaded bytes against that key before it writes anything.
It then extracts the zip only when its `202-config/version.php` names the
version the feed offered and that version is newer than the install's, so an
older signed release cannot be passed off as the latest. The signature
comes in the update feed the upgrader already reads: `signature` in
`/api/v2/premium-p202/version`'s JSON, or a `<signature>` element in the
current-version feed's item. Without a valid one the upgrade is refused and the
page says why. The key in the code is a placeholder until it is set, and with
the placeholder every 1-click upgrade is refused and every release fails to
sign. A manual `workflow_dispatch` run from a branch builds and summarizes
only: the `publish` job runs on `v*` tags, so a branch's code never runs with
the key.

Anyone who can push a `v*` tag chooses the commit whose code runs with the
key, so the environment's tag rule alone is not enough. Before the real key is
set, the environment gets a required reviewer (the owner, who approves each
release run) and a tag ruleset lets only admins create, move or delete `v*`
tags. Setting it up, once, on a trusted machine (the secret key never goes
into the repository, an issue or a chat):

```bash
umask 077
php build/scripts/sign-release.php keygen ~/p202-release-signing.key   # prints the public key
owner_id="$(gh api users/tracking202 --jq .id)"
gh api -X PUT repos/tracking202/prosper202/environments/release --input - <<JSON
{"reviewers":[{"type":"User","id":${owner_id}}],"prevent_self_review":false,
 "deployment_branch_policy":{"protected_branches":false,"custom_branch_policies":true}}
JSON
gh api -X POST repos/tracking202/prosper202/environments/release/deployment-branch-policies \
  -f name='v*' -f type=tag
gh api -X POST repos/tracking202/prosper202/rulesets --input - <<'JSON'
{"name":"release tags","target":"tag","enforcement":"active",
 "conditions":{"ref_name":{"include":["refs/tags/v*"],"exclude":[]}},
 "rules":[{"type":"creation"},{"type":"update"},{"type":"deletion"}],
 "bypass_actors":[{"actor_id":5,"actor_type":"RepositoryRole","bypass_mode":"always"}]}
JSON
gh secret set P202_RELEASE_SIGNING_KEY -R tracking202/prosper202 --env release < ~/p202-release-signing.key
```

(`actor_id` 5 is the repository Admin role.)

Put the printed public key in `ReleaseSignature::PUBLIC_KEY` in a pull request,
and keep an offline copy of the key file (a lost key means every install needs
a manual upgrade to learn a new one). The portal must serve each install the
`-upgrade.zip` byte for byte, with its `.sig` in the feed: a rebuilt zip,
however identical its files, does not verify.

### The public signatures (Sigstore), the checksums and the SBOM

The Ed25519 `.sig` files are for the 1-click upgraders. For everyone else the
`publish` job also signs both zips, the SBOM, `SHA256SUMS` and the CLI's
`checksums.txt` with Sigstore and attaches each signature as
`<file>.sigstore.json`; the `docker-image` job signs the image by digest. There is no key to keep: Sigstore certifies the workflow's
own GitHub identity
(`https://github.com/tracking202/prosper202/.github/workflows/release.yml@refs/tags/v<version>`)
and records the signature in its public log. Renaming `release.yml` or moving
the repository changes that identity, so change the command in the README
("Verify a download") with it; `ReleaseWorkflowTest` compares the two. The job
runs that same command on every file before it publishes.

`package-release.sh` writes `dist/SHA256SUMS` over the two zips and the SBOM,
and the publish job checks the files against it before signing.

**The SBOM** (`prosper202-<version>.cdx.json`, CycloneDX 1.6) is written by
`build/scripts/release-sbom.php` from what the zip carries: the packages in
`vendor/composer/installed.json`, the modules recorded in the Go binaries, the
assets in `202-config/assets.php`, and the fonts and geo databases listed in
`Sbom::BUNDLED`. A third-party file that none of these name stops the build:
add a front-end asset to `assets.php`, anything else to `Sbom::BUNDLED`. It
recognises such files by their place (`vendor/`) and extension, so third-party
code pasted into a file of ours is not seen. The mobile SDKs ship as source
and their build dependencies are not listed.

## Signed skill updates: a playbook can change between releases

A skill in `202-config/Skills/skills.json` that carries a `version` (today
`chatgpt-ads`) takes signed updates, so its steps can follow an ad platform's
changes without a release. An install's hourly cron asks
`https://my.prosper202.com/api/v3/skill-updates/<skill>?after=<version>&prosper202=<version>`
once a day and expects `{"data": {"envelope": "…"}}`. Return HTTP 200 with
`{"data": {"envelope": null}}` when there is no newer version. A missing
endpoint (HTTP 404) records a failed check in `last_problem` and leaves
the served version unchanged. `Prosper202\Skills\SkillUpdate` checks the
envelope as follows.

- The envelope is `{"format": "p202-skill-update/1", "key_id", "payload",
  "signature"}`. `payload` is base64 of the payload's JSON bytes; `signature`
  is a detached Ed25519 signature of `p202-skill-update/1`, a newline and
  those bytes, by the key `key_id` names in `SkillUpdate::TRUSTED_KEYS`.
- The payload is `{"format", "skill", "text", "min_prosper202",
  "published_at", "notes"}`: the skill's `skills.json` entry, its
  `skill-text/<id>.md`, the oldest Prosper202 it is for, when and what
  changed.
- It is installed only when the signature verifies, the entry's id is the
  skill asked for, the release ships that skill with a version, the update's
  version is newer than the one served, the running Prosper202 is at least
  `min_prosper202`, the text holds each placeholder once and the rendered
  `SKILL.md` passes the skill format. It is checked again each time it is
  served, so a key retired in a later release stops an update already stored.
  A skill whose update fails is served as shipped.

`SkillUpdate::TRUSTED_KEYS` holds the public half of `skill-2027a`, made as
below; the owner keeps the secret half offline. With no key that decodes,
nothing is fetched or used, and the skills are served as shipped. The skill
key is not the release key, so a leak of one does not sign the other.

Creating the key, once, on a trusted machine (the secret key never goes into
a repository, an issue or a chat):

```bash
umask 077
php build/scripts/sign-skill-update.php keygen ~/p202-skill-signing-2027a.key   # prints the public key
```

Put the public key in `SkillUpdate::TRUSTED_KEYS` under an id that names it
(`'skill-2027a' => '…'`) in a release, and keep an offline copy of the key
file. Publishing an update, after the skill's text and a higher `version`
are merged:

```bash
skills_dir="$(mktemp -d)"
git archive v1.9.80 202-config/Skills | tar -x -C "$skills_dir"
P202_SKILL_SIGNING_KEY="$(cat ~/p202-skill-signing-2027a.key)" P202_SKILL_SIGNING_KEY_ID=skill-2027a \
  php build/scripts/sign-skill-update.php sign chatgpt-ads \
  --against "$skills_dir/202-config/Skills" --min-prosper202 1.9.80 \
  --notes "Step 7: OpenAI's new hint limit" --out chatgpt-ads-1.1.0.json
```

`--against` is the skills folder of the oldest release the update is for: the
script refuses to write an envelope that release would refuse. The portal
stores the file byte for byte and serves it to installs that ask after an
older version.

Rotating: add the new key's id to `TRUSTED_KEYS` beside the old one in a
release, sign new updates with the new key once that release is out, and drop
the old id in a later release. A key that leaked is dropped in the next
release: installs on that release stop serving updates it signed, and older
releases keep trusting it until they upgrade, so a leak also means pulling
its updates from the portal.

## The single source of truth: `202-config/version.php`

The version lives in **one** place — the `$version_string` in
[`202-config/version.php`](202-config/version.php). Everything downstream reads
from it:

- `build/scripts/package-release.sh` reads it to name the zip.
- It passes that version into the Go build (`make ... VERSION=<version>`), so
  the CLI's `--version` matches the zip.
- It defines `PROSPER202_VERSION` used throughout the app and the upgrade check.

The format is validated (`MAJOR.MINOR.PATCH` with an optional `-suffix`); an
invalid string throws on load. **Always bump this file first** — never tag a
release without bumping it, or the zip name and the in-app version will disagree.

## Standard release flow (automated)

This is the normal path. CI builds and publishes; you only tag.

1. **Bump the version, on the version's branch.** Each version is developed
   on a branch named for it (`1.9.77`, no `v`), cut from master once the
   previous version is merged and tagged; its first commit edits
   `$version_string` in `202-config/version.php` (e.g. `chore: release
   vX.Y.Z`), and every pull request for that version targets that branch.
   When the version is done, merge the version branch into master in one
   pull request. See CLAUDE.md, "Branches". Before opening it, fetch and run
   `scripts/check-release-merge.sh <version>`: the merge must give exactly
   the version branch's tree. It would not if master holds a revert of the
   version's own commits (as it did of 1.9.78's, #218 and #219): git counts
   those commits as merged and keeps the revert, with nothing in the pull
   request to show it. Bring master into the version branch with the revert
   reverted, and run the check again.

2. **Fold the changelog fragments in, then write the release notes, on the
   version branch.** Pull requests add their entries as fragments
   (`changelogs.d/<version>/`, see `changelogs.d/README.md`). Run
   `python3 scripts/changelog.py assemble <version>`: it appends them to the
   version's block in `changelogs.txt` and its list in
   `202-config/changelogs.json`, in the order they were merged, and deletes
   them. Commit the result before the release notes, which quote that block.
   The release notes are
   `.github/release-notes/<version>.md`, and the Release workflow publishes
   that file as the release's notes. It refuses to publish without it, or
   with notes that do not say an upgrade needs a database backup (the check
   looks for "there is no downgrade"). Follow the last release's notes:
   what an upgrader must do first (security, backup, a setting to check),
   the download and requirements, a short "What's new and what changed",
   and the version's `changelogs.txt` block under "Full changelog (for
   developers)". GitHub takes at most 125,000 characters, and the workflow
   refuses longer notes: where the block does not fit, link
   `changelogs.txt` at the tag and list the short `changelogs.json` lines
   (1.9.80 does). `.github/` is not in the zip, so the file can land after
   the release checks without changing the tested tree.

3. **Check that the privacy page is still true, before tagging.** The policy
   at `prosper202.com/privacy` (`privacy.html` in
   `tracking202/prosper202-marketing`) says what an install sends to
   Tracking202 and to others, what it loads from other hosts, what Prosper202
   does with a visitor's consent, and how long things are kept. Each release
   can make a sentence there untrue, and nothing else checks it. Read the
   version's changelog block and its diff for every change to what leaves an
   install, what an install keeps, or a consent default or switch, and hold
   the page to them:
   - **What the install sends.** Every outbound call in the shipped tree, not
     only the new ones: `grep -rlE "curl_init|getData\(|(tracking|prosper)202\.com"`
     over the served PHP, plus the `<script>`, `<img>` and `<iframe>` tags
     that load another host (`ShellIsolationTest` lists the ones allowed). For
     each, the page names the purpose, the fields sent, when, and to whom. The
     product analytics queue (`202_messaging_events`,
     `202_messaging_attributes`, `202-config/Messaging/CENTRAL-API.md`) counts,
     with the events recorded, the profile sent, and the consent block sent
     for every user.
   - **The version it names.** A sentence such as "in the current release
     (x.y.z) …" is either still true of this version or rewritten.
   - **Consent.** The account holder's switches (Personal Settings › Data &
     communication: defaults, the EU/UK prompt, what switching off deletes)
     and everything a visitor's refusal (`p202_consent=0`) holds back, such
     as cookies, ad-platform destinations and offline conversion files. The
     install's own disclosure (`202-account/disclosure.php`)
     and the Settings labels must say the same as the policy.
   - **Third-party content.** A script or service the page lists that the
     release removed comes off the page, and one it added goes on.
   - **Retention.** A period the release adds or changes, on the install or on
     a hosted service it talks to (the Landing Page Optimizer edge, the AI
     connector, the chat), is stated.

   The test is the spirit of the law, not its letter: someone who read the
   page should not be surprised by anything this version sends, keeps or
   loads. Fix what is untrue or missing on a branch of the marketing repo,
   change "Last updated", and get the owner's yes before merging it; merge it
   when the release goes live, with the docs pass (step 7). When nothing
   changed, say so in the version branch's pull request to master.

   Then run `scripts/check-service-addresses.sh`. It asks each Tracking202
   address the version names (my., mcp., ads. and support.prosper202.com, and
   the site) whether it answers; the Release workflow runs it on the tag and
   stops when one does not. From 1.9.80 those are the prosper202.com names.
   The tracking202.com ones have to keep answering too: installs up to 1.9.79
   know no others.

4. **Tag and push the tag.** The tag must be `v` + the exact version you set:

   ```bash
   git checkout master && git pull   # after the version branch is merged
   git tag v1.9.59          # must match version.php (currently 1.9.59)
   git push origin v1.9.59
   ```

5. **Let CI do the rest.** The [`Release` workflow](.github/workflows/release.yml)
   fires on `v*` tags. It:
   - runs on `ubuntu-24.04`, using the image's own PHP 8.3 and Composer
     (checked, with the extensions the build needs, before anything else) and
     Go 1.27.5 via `setup-go` (matching `composer.json` and `go-cli/go.mod`). No
     third-party action touches the release job's PHP, and every action is
     pinned to a commit SHA; Dependabot proposes the updates,
   - runs `build/scripts/package-release.sh` (no build logic is duplicated in
     YAML),
   - writes a job summary with the artifact name, size, and SHA256s,
   - signs the files (see "Signed releases"), and
   - publishes a GitHub Release for the tag with the zips, their signatures,
     the SBOM and `SHA256SUMS`, and the six CLI archives with `checksums.txt`,
     attached and `.github/release-notes/<version>.md` as its notes. A manual
     run from a branch stops before signing and keeps the same files as the
     run's `release-zips` artifact for a day.

6. **Verify on the Releases page.** Confirm `prosper202-<version>.zip` is
   attached and the version in the filename matches the tag, and run the
   README's "Verify a download" on the downloaded zip and on the image. The build has
   already run `release-tree.php verify` on its contents; a spot check that
   `vendor/autoload.php` and `go-cli/dist/linux-amd64/p202` exist, and that
   `tests/` holds only `fixtures/agent-eval` and `fixtures/app-sdk-contract`
   (the two the bundled CLI and SDKs point at), confirms you downloaded the
   release asset rather than GitHub's auto-generated "Source code" archive,
   which has no `vendor/` and the whole test suite.

> The only secret to set is `P202_RELEASE_SIGNING_KEY` ("Signed releases").
> The workflow creates the release with the auto-provided `GITHUB_TOKEN`, and
> Sigstore needs no secret.

7. **Do a full docs pass when the release goes live.** Going live is the
   GitHub Release being published (for a security release, once the owner has
   said it may be), not the tag or the version branch merging. Prepare the
   changes on branches before, and merge them when it goes live, not earlier:
   a merge to the site's `main` deploys at once. The docs readers find first
   still describe the previous version until someone changes them. Read the new
   version's changelog, then check **every** guide on the site and **every**
   page on ReadMe against it, not only the pages below, and fix whatever the
   release made wrong or out of date. At a minimum, that covers:
   - **prosper202.com** (repo `tracking202/prosper202-marketing`):
     - `documentation/tutorials-and-guides/upgrading.html`: the "Upgrading to
       <version>" section, covering requirements, what changes for an
       upgrader, the one-way backup note, and the changelog link at the new
       tag.
     - The "current release" in `partnering-with-us/partner-program.html`,
       and "Latest release <version> (<date, PT>)" on `pro/index.html`.
     - `documentation/cli/data/` (`commands.json` and examples) from the
       release binary, then run `python3 documentation/build.py`.
     - Every other guide under `documentation/` (setup steps, tutorials,
       API, partner pages, runbooks), plus the release facts on the home and
       Pro pages. Each guide's meta description is in `GUIDE_DESCRIPTIONS` in
       `build.py`. Then run `build.py --check` and `check-links.py`.
   - **prosper202.readme.io:** every release has its own ReadMe version, and
     the newest is the one readers land on. In this order:
     1. In the ReadMe dashboard, Settings › Versions › New Version: fork from
        the version marked Default (the previous release) and name the new one
        `<version>`. Fork before publishing anything, or the previous
        version's pages get this release's text.
     2. Set `<version>`'s visibility to Default, then the previous version's
        to Hidden. Check both: exactly one version is Default.
     3. Check the summaries in `marketing202/scripts/readme-io/pages/`, each
        kept in line with its site page, with `check_pages.py`, then publish
        them with `readme_io.py push`.
     4. Open `https://prosper202.readme.io` signed out. It names `<version>`,
        a page changed for this release shows its new text, and the version
        menu does not offer the previous version.
   - **The portal download** updates itself: `p202:sync-release` in
     backend-api picks up the release within 10 minutes. Confirm
     `browser-latest.txt` names the new zip. It does not touch the installs'
     update feed (`/api/v2/premium-p202/version`), so no install is prompted
     to upgrade yet: see "Offering a release through 1-Click" below.
   - **For a security release,** the docs describe how the new version
     behaves. They never say what earlier versions allowed.

8. **Publish a launch post on the blog when the release goes live**, at
   `prosper202.com/blog/` (repo `prosper202-marketing`, `blog/`; see
   the Blog section of `documentation/build.py`). Draft it on a branch, check
   it in the branch's Cloudflare preview, and merge it with the docs.
   - **No fixed formula.** Each post gets its own title and shape, written for
     that release. Say which version it covers, and what a reader can now do.
   - **Lead with the benefit, not the feature.** Open with the one thing the
     reader can do now that they could not before, in their words. Pick the
     new and interesting features; leave fixes and internals to the changelog.
   - **Two readers.** Write for marketers and end users first: the outcome,
     the time or money it saves, how it looks in the app. Then give
     developers and self-hosters their own section: the CLI, API and MCP
     details, requirements, and the upgrade (backup first, no downgrade),
     with links to the docs.
   - **Show it.** Real screenshots from an install of the release with demo
     data (no real keys or customer data), one per feature that has a screen,
     with alt text and a caption that says what to notice. Where it fits, an
     interactive demo that lets a reader try the feature before installing or
     upgrading is better still.
   - **What good SaaS release posts do:** a specific, varied headline; short
     sections that scan; one idea per section; plain words; a clear next step
     (upgrade, try it, read the guide).
   - **Dedicated posts.** A feature that needs a walkthrough to be understood
     also gets a post of its own. The launch post keeps a short version and
     links to it.
   - **For a security release,** the post says to update and describes the
     new behaviour only, as the docs do.

### Offering a release through 1-Click

A new release is a download first. Installs are offered it through 1-Click
Upgrade about two weeks after its GitHub Release is published, if no serious
bug has been reported in it by then. The upgrade cannot be undone without a
backup, so the first two weeks belong to people who chose to install it.

**The owner decides**, on each release, and a person then moves the update
feed. Nothing moves it on a timer or when a release is published. Put a
reminder in the calendar on publication day.

**Check before asking the owner:**

1. **Two weeks have passed** since the date on the Releases page.
2. **No serious bug is open.** Read the GitHub issues, the support messages and
   the next version's changelog fragments since that date. Serious means: an
   upgrade that fails or stops half way; tracking links, clicks, conversions,
   revenue or cost lost or wrong; people locked out; anything a stranger could
   exploit. If there is one, do not offer this release. Fix it in a new
   version, whose own two weeks start when that is published.
3. **The signed upgrade is the published one.** Both
   `prosper202-<version>-upgrade.zip` and its `.sig` are on the Releases page,
   and the zip the portal will serve is that file byte for byte (compare the
   SHA-256).

Give the owner the three answers and what was reported, serious or not.

**After the owner says yes:**

1. Note the version and signature the feed names now, and keep the upgrade zip
   served with them. They are what a withdrawal puts back.
2. Move the feed to the new version, with its signature, and have the portal
   serve that release's upgrade zip. In backend-api: put the zip on the server
   under its own name, with its `.sig` file beside it as `<zip name>.sig`,
   which the feed sends as `signature`. Then change the version in
   `ApiController::getVersion()` and `P202Release::INSTALLS_ZIP` in one pull
   request, because a zip that does not match the feed is refused. 1.9.79 does
   not ask for a signature; every later version refuses a release without one.
3. Read `https://my.prosper202.com/api/v2/premium-p202/version` and compare
   both values with the release.
4. On a test install of the version offered until now, with its database
   backed up, sign in, take the offer, and finish the upgrade. The install
   names the new version and records a test click and conversion. If this
   fails, withdraw the offer.

**To withdraw an offer**, put back the version, signature and zip noted in
step 1, then read the feed again to confirm. Do it as soon as a serious bug is
reported, and tell the owner. An install reads the feed again when its upgrade
page opens and when the upgrade starts, so one that has not started is no
longer offered the release (a notice already on someone's screen may stay until
they sign in again). An install that has already upgraded stays on it: nothing
here takes it back, and the upgrader never installs an older version. Those
installs need the fix as a new release, so say in the release's notes on GitHub
what is wrong and what to do until then.

### Re-running a release

You can also trigger the workflow manually from the Actions tab
(`workflow_dispatch`) — useful for testing the build without cutting a tag,
though a manual run won't create a Release unless it was started from a tag ref.
To redo a botched release, delete the GitHub Release and the tag, fix the issue,
and re-tag.

## The CLI's install paths

- **Archives**: attached by the release, above.
- **`go install`: not supported** (decided for 1.9.80). The module is named
  `p202`, so `go install` has no address to fetch. Supporting it means renaming
  the module and every import and moving `main.go`, for people who already have
  a Go toolchain; the archives serve everyone.
- **Homebrew**: built, and off. There is no tap repository yet.
  `build/scripts/homebrew-formula.py <version> dist/checksums.txt` prints the
  formula, and the Release workflow's `homebrew` job writes it to a tap after a
  stable release is published. To turn it on, make the tap repository
  (`owner/homebrew-<name>`), set the repository variable `P202_HOMEBREW_TAP` to
  it, and put a token that may push to it in the `release` environment as
  `P202_HOMEBREW_TAP_TOKEN`. Then test `brew install` before documenting it.

## Building locally (fallback / testing)

To produce the exact same artifact on your own machine — for testing, or if CI
is unavailable:

```bash
build/scripts/package-release.sh
# -> dist/prosper202-<version>.zip, dist/prosper202-<version>-upgrade.zip,
#    dist/prosper202-<version>.cdx.json (SBOM) and dist/SHA256SUMS
```

Prerequisites (the script preflights for these and fails loudly if any is
missing): `php`, `composer`, `go`, `git`, `zip`. The script exports the current
`HEAD`, so commit your changes first — uncommitted edits won't be included.

**The build needs a case-sensitive filesystem, so it refuses to run on a Mac's
default disk.** Git tracks `tracking202/Redirect/` (`RedirectHelper.php`) beside
`tracking202/redirect/` (the click endpoints). A case-insensitive filesystem
merges the two, and the zip then carries `dl.php`, `go.php` and `rtr.php` under
`Redirect/`, which a Linux host serves as 404s: every tracking link breaks. The
script checks with a probe file before starting, and `release-tree.php verify`
checks every shipped file's exact path afterwards. On macOS, build in a Linux
container:

```bash
mkdir -p dist   # or the daemon creates it root-owned
docker run --rm -v "$PWD":/src:ro -v "$PWD/dist":/out ubuntu:24.04 bash -c '
  apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq \
    php8.3-cli php8.3-curl php8.3-xml php8.3-mbstring composer git zip unzip golang-go make ca-certificates
  git config --global --add safe.directory /src   # the mount is owned by another uid
  git clone -q /src /work && cd /work && bash build/scripts/package-release.sh && cp dist/* /out/'
```

## Troubleshooting

- **`required tool(s) not installed: …`** — install the named tool. Locally you
  need the full set above; in CI this means a `setup-*` step is missing or
  failed.
- **`composer.lock is not committed at HEAD`** — the build never resolves
  dependencies itself. Run `composer update` and commit `composer.lock`.
- **`composer validate` reports "The lock file is not up to date"** —
  `composer.json` changed without the lock. Run `composer update <package>` (or
  `composer update --lock` for a change that adds no package) and commit the lock.
- **`composer install did not produce vendor/autoload.php`** — a dependency or
  platform constraint failed. Run the `composer install --no-dev` line by hand
  to see the real error.
- **`... is on a case-insensitive filesystem`** or **`release-tree verify:
  tracked file '...' is not in the release tree at that exact path`** — you
  are building on macOS's default disk. Use the Linux container above, or point
  `TMPDIR` at a case-sensitive volume.
- **`release-tree prune: '<path>' is not classified`** — a new top-level path
  is in the tree. Add it to `ship` or `exclude` in `build/release-manifest.php`.
  The PR check normally catches this first. If it appears only here, the path
  was created by the build rather than tracked (the ax `go` wrapper, for
  instance, writes `.ax-session/` into the directory it runs in).
- **`release-tree verify: '<Name>' ... does not resolve through the shipped
  vendor/autoload.php`** — shipped code uses a class that a `--no-dev` install
  does not provide. Correct the name, move the package from `require-dev` to
  `require`, or stop the runtime code depending on it. The PR check
  (`release-tree check-refs`) normally catches this first. The `known_unresolved` list in the
  manifest is for dead references only, each with the reason. It should
  shrink, never grow.
- **Go build fails** — confirm `go version` is ≥ 1.27.5 and that
  `make -C go-cli all` succeeds on its own. Cross-compiles use
  `CGO_ENABLED=0`, so no C toolchain is needed.
- **Zip name doesn't match the tag** — you tagged without bumping
  `202-config/version.php`. Delete the tag, bump the file, re-tag.
- **A branch deployment's schema is behind the code** — databases above 1.9.55
  from before the app-core reshape are reinstalled, not repaired: no release
  ever carried their intermediate schema, so the upgrade path has none to
  convert (see `documentation/features/measurement-rewrite-plan.md`,
  Constraints).

- **An upgrade on a large install answers 504 (or another timeout).** The page
  renders only when the upgrade finishes. At 1M conversions that takes 57 s on
  MariaDB 10.11 and 91 s on MySQL 8.0 (plan §7.5a), which is more than a 60 s
  proxy read timeout. The upgrade keeps running on the server:
  `UPGRADE::upgrade_databases()` ignores the client going away and has no time
  limit. Tell the operator to wait a few minutes and reload `upgrade.php`;
  there is nothing to redo. If they reload while it is still running, the page
  says "An upgrade is already running" and changes nothing, because a named
  lock allows one upgrade per database. Once it has finished, the page sends
  them to the login page. A process killed mid-upgrade leaves the stored
  version where the last completed step put it, and the next run resumes
  from there.
- **`fail_on_unmatched_files`** trips when the build produced no zip — read the
  "Build release artifact" step log; the publish step is working as intended by
  refusing to create an empty release.
