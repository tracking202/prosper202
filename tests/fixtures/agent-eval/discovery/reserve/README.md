# Reserve sets

Tasks kept out of the development sets beside this directory, for a second
look at a change to the help. **They are not sealed.** A sealed set is written
and hashed before the tuning and read by nobody until the result is in;
`reserve-1` was opened twice to correct it, and whoever did so was changing
the grader, the other cases and `p202 commands --json` at the time. A result on
it says how one more set did, not that a change helped agents in general. That
claim needs a new set, written by someone who touches none of those, hashed
first and opened by nobody.

`tests/model-eval` measures the set as its held-out split. Only figures come
out of it: no task, answer or note reaches the summary, the log or the
artifact.

What still holds: no run on `reserve-1` is recorded here, none of its asks is
in a development set, and its files are compressed, so a grep, an editor or an
agent reading the directory does not show a task by accident. `eval run` on
the directory above does not load it. `HASHES` holds the SHA-256 of each
file's uncompressed JSON, and a test compares it.

| Set | Tasks | Written | Opened |
| --- | --- | --- | --- |
| `reserve-1.json.gz` | 24, four of them things p202 cannot do | 2026-12-22, from the command catalog (`p202 commands`), in the commit that added the development cases | twice that day |

Its author says it was written before the development cases and the discovery
modes; the repository cannot show that. It was called `heldout-1` until the
name claimed too much.

| Version | SHA-256 of the JSON | What changed |
| --- | --- | --- |
| first | `54e9804ef4b383ba267a885ab764bd3fc75e9b49b28aed7c1570790c2b3fa12a` | |
| second | `2f2ae34ea0a007f7d44191f0a63d23fd066d24aad0842f941788103ec4162b5f` | the wording of one ask, and the answer keys of six tasks (`never` of two) |
| third | `b0ce3e90e2405ea1bf6eada03dc35b266947467500556d472843fdb25a049b8a` | the answer keys of four tasks |

The grader has become stricter since the third version: a command that writes
may carry only the flags the key names. The keys were not read again for it,
so a failure can be the key's.

To run it, from the root of the checkout. It prints the summary figures and
nothing else:

```bash
dir=$(mktemp -d)   # outside the checkout
gunzip -c tests/fixtures/agent-eval/discovery/reserve/reserve-1.json.gz > "$dir/set.json"
go-cli/p202 eval run --mode help-only --cases "$dir/set.json" \
  --agent-cmd '/path/to/your-agent "$P202_EVAL_PROMPT"' --json 2>"$dir/run.log" | jq .summary
rm -r "$dir"
```

**Do not read `set.json` or `run.log`, or run it without `jq .summary`:** the
log names every task, and the full output quotes the answers. If no figures
come out, find the mistake by running the same command on
`tests/fixtures/agent-eval/discovery/smoke.json`.

Once somebody has read which tasks failed, move the set to the development
cases.
