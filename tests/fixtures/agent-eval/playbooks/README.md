# Playbook tasks

Thirty questions a media buyer asks about their budgets, with answers that are
known to be right. They test the `pause-hold-or-raise` skill
(`202-config/Skills/skill-text/pause-hold-or-raise.md`), the reports it reads,
and any agent you give it to. What they measured is in
[Agent playbooks](../../../../documentation/features/agent-playbooks.md).

| File | What it is |
| --- | --- |
| `world.json` | 29 made-up traffic sources with their true figures: what a click costs, how often it sells, what a sale is worth, how fast returns fall off |
| `World.php` | Makes the clicks and sales from those figures, the same ones every time, and works out what is right to do |
| `tasks.json` | The questions, in the shape `p202 eval run` reads. `truth` says what each answer is worked out from |
| `playbook-agent.py` | The skill's rules followed to the letter with no model. It knows no source and no answer |
| `seed.sh`, `seed.php` | Make the account `eval-playbooks` on a throwaway install and write its traffic |
| `over-mcp.py` | The whole job over MCP: read the playbook, find the worst loser, decide, propose a change, and see that only a person can apply it |
| `measure.sh` | Runs everything again on other random traffic from the same true figures |

`tests/AgentEval/PlaybookTasksTest.php` works every answer out from the world
and compares it with `tasks.json`, so no answer rests on a Prosper202 report.

## Run them

On a throwaway install at `http://127.0.0.1:<port>`, with an admin's key in the
CLI's active profile and `P202_API_KEY` not set (it would rank above the
profile):

```bash
export P202_EVAL_PLAYBOOK_DB_NAME=p202_eval_test P202_EVAL_PLAYBOOK_DB_USER=… P202_EVAL_PLAYBOOK_DB_PASS=…
tests/fixtures/agent-eval/playbooks/seed.sh       # a few minutes: 80,000 clicks
p202 config use eval-playbooks
p202 eval run --cases tests/fixtures/agent-eval/playbooks/tasks.json \
  --agent-cmd "python3 $PWD/tests/fixtures/agent-eval/playbooks/playbook-agent.py" --json
```

Put your own agent in `--agent-cmd`: it reads the question from
`$P202_EVAL_ASK`, runs `p202`, and prints its answer. Give it the skill first
(`p202 skill show pause-hold-or-raise --markdown`), and don't let it read this
folder. Seed again before a run on another day: the traffic ends yesterday.

`python3 tests/fixtures/agent-eval/playbooks/over-mcp.py` does the job through
`p202 --staged mcp` with the same profile active. It prints a line per check and
leaves the account as it was.

## Change them

A new source goes in `world.json` with figures at least 15% away from the line
where another answer would be right; the test refuses a task closer than that.
Write the question and its `truth`, then run the test: it says what the answer
is.
