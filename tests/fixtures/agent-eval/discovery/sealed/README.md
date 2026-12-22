# Sealed sets

Tasks nobody tunes against. Editing help text or search phrases until the
cases beside this directory pass says how well the edits fit those cases; a
sealed set says whether they helped.

**Do not open one while working on help, search or the cases.** It is
compressed so that a grep, an editor or an agent reading the directory does
not show it by accident, and `eval run` on the directory above does not load
it. `HASHES` holds the SHA-256 of each file's uncompressed JSON.

`heldout-1` was committed on 2026-12-22 with the first development cases, just
after the discovery modes. Its author says it was written before both; the
repository cannot show that. Its answer keys were corrected twice, against the
commands' help and code, and no run on it is recorded:

| Version | SHA-256 of the JSON | What changed |
| --- | --- | --- |
| first | `54e9804ef4b383ba267a885ab764bd3fc75e9b49b28aed7c1570790c2b3fa12a` | |
| second | `2f2ae34ea0a007f7d44191f0a63d23fd066d24aad0842f941788103ec4162b5f` | keys that took a command that does not do the task |
| third | the one in `HASHES` | three keys that refused a right answer, and one with alternatives the grader now reads as the same |

The second correction was made in a review of the cases, by someone who read
every task, together with changes to the grader that apply to every set. The
asks have not changed since the second version.

| Set | Tasks | Written | Opened |
| --- | --- | --- | --- |
| `heldout-1.json.gz` | 24, four of them things p202 cannot do | 2026-12-22, from the command catalog (`p202 commands`); corrected twice the same day | twice, to correct it |

To report a result, once the tuning is finished, run this from the root of the
checkout. It prints the summary figures and nothing else:

```bash
dir=$(mktemp -d)   # outside the checkout
gunzip -c tests/fixtures/agent-eval/discovery/sealed/heldout-1.json.gz > "$dir/set.json"
go-cli/p202 eval run --mode help-only --cases "$dir/set.json" \
  --agent-cmd '/path/to/your-agent "$P202_EVAL_PROMPT"' --json 2>"$dir/run.log" | jq .summary
rm -r "$dir"
```

**Do not read `set.json` or `run.log`, or run it without `jq .summary`:** the
log names every task, and the full output quotes the answers. If no figures
come out, find the mistake by running the same command on
`tests/fixtures/agent-eval/discovery/smoke.json`.

Report the summary figures. Reading which tasks failed opens the set: from
then on it is a development set, the table says so, and the next claim needs
a new one, written and hashed first.
