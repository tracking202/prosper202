# Google Ads and Prosper202 in one AI app

Google has a connector (an MCP server) that lets an AI app read your Google
Ads account. Prosper202 has one too. With both connected, one question gets
both sides' numbers: what Google charged, and what your sales say it was
worth. The app can then act on part of the answer in Google Ads, one change at
a time, after you say yes to it.

## What it can do

| Ask | What happens |
| --- | --- |
| "What is my real return by Google Ads campaign?" | Google's cost beside the income Prosper202 tracked |
| "Which searches waste my money? Block them." | Prosper202 finds the keywords that lose money, Google shows what people typed, and the app proposes negative keywords. After your yes it adds them, and reads them back |
| "Mark the campaigns I should pause." | Prosper202 judges each campaign; the app proposes a label such as `P202 pause` on them. You filter by it in Google Ads and pause them yourself |
| "Raise this campaign's budget." | You get the campaign, its budget now and the one to set. Google's connector cannot change a budget, a bid or whether a campaign runs |

## Set it up

1. **Connect Prosper202.** Either add the Tracking202 connector to your AI app
   or run `p202 mcp` on your computer ([how](../cli/10-go-cli.md)).
2. **Connect Google's server**, version 0.0.7 or later, on your computer. It
   needs Python 3.11, [pipx](https://pipx.pypa.io/stable/) and a Google Cloud
   project with the Google Ads API turned on. Sign in once as
   [Google's guide](https://developers.google.com/google-ads/api/docs/developer-toolkit/mcp-server)
   says, then add this to your AI app's MCP settings:

   ```json
   {
     "mcpServers": {
       "google-ads-mcp": {
         "command": "pipx",
         "args": ["run", "--spec", "google-ads-mcp==0.0.7", "google-ads-mcp"],
         "env": {
           "GOOGLE_APPLICATION_CREDENTIALS": "PATH_TO_CREDENTIALS_JSON",
           "GOOGLE_CLOUD_PROJECT": "YOUR_PROJECT_ID"
         }
       }
     }
   }
   ```

3. **Give the app the instructions** that tie the two together: the
   `google-ads-with-prosper202` skill in the Prosper202 source,
   [`.claude/skills/google-ads-with-prosper202/`](../../.claude/skills/google-ads-with-prosper202/SKILL.md).
   Copy the folder to `~/.claude/skills/` for Claude Code, or paste the file
   into another app's instructions.
4. **Make your links say which campaign a click came from.** On the traffic
   source, add the variable `c1` with the placeholder `{campaignid}`. The app
   checks this and offers to add it; ads that already run need their tracking
   template pasted again.

## Keeping it safe

- Google's server tries a change first and makes none. It makes the change
  only when the app sends the same request again with the code the first try
  gave it. It does not check that you agreed: the skill tells the app to wait
  for your yes, and your AI app's own permission setting for that tool is the
  lock. Leave it on "ask every time".
- To allow reading only, turn Google's writing tools off. Save this as a file
  and name it in `GOOGLE_ADS_MCP_TOOLS_CONFIG`:

  ```yaml
  namespaces:
    customers: true
    search: true
    metadata: true
  ```

- A negative keyword can be taken out again: the app gives you its id, and
  "remove it" does so after another yes.
- Prosper202's connector never changes anything in Google Ads by itself here.

## Other ways to act in Google Ads

- **Analyze › Wasted Spend** gives lists to paste into Google Ads yourself.
- **Analyze › Geo Confidence** can send location bid changes to Google Ads
  when you press *Apply to Google Ads* there.
- [Destinations](destinations.md) send your sales to Google Ads, so its own
  bidding learns from them.
