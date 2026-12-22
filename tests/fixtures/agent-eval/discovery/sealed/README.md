# Sealed sets

Tasks nobody tunes against. Editing help text or search phrases until the
cases beside this directory pass says how well the edits fit those cases; a
sealed set says whether they helped.

**Do not open one while working on help, search or the cases.** It is
compressed so that a grep, an editor or an agent reading the directory does
not show it by accident, and `eval run` on the directory above does not load
it. `HASHES` holds the SHA-256 of each file's uncompressed JSON, recorded
before any discovery case or mode existed.

| Set | Tasks | Written | Opened |
| --- | --- | --- | --- |
| `heldout-1.json.gz` | 24, four of them things p202 cannot do | 2026-12-22, from the command catalog (`p202 commands`), before any run | no |

To report a result, once the tuning is finished:

```bash
gunzip -c heldout-1.json.gz > "$(mktemp -d)/heldout-1.json"   # outside the checkout
p202 eval run --mode help-only --cases <that file> --agent-cmd '…' --json
```

Report the summary figures. Reading which tasks failed opens the set: from
then on it is a development set, the table says so, and the next claim needs
a new one, written and hashed first.
