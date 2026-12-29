# Agent playbooks

A playbook is a set of instructions an AI agent follows, step by step, with the
Prosper202 reports to read and the rules to decide by. Prosper202 ships them as
[skills](../cli/10-go-cli.md): plain Markdown files that work in any AI app that
can use the Prosper202 connector or run `p202`.

**Pause, hold or raise** answers the question a media buyer asks most: what to
do with each traffic source's budget. For each one it says pause, lower the bid,
hold, raise or wait for more data, with the figure that decided it, the exact
change to approve and when to look again. It proposes. It never makes the
change.

## Give it to an agent

```bash
p202 skill list                                   # the playbooks this version has
p202 skill show pause-hold-or-raise --markdown    # the text, for any agent
p202 skill install pause-hold-or-raise            # as a skill for Claude Code
```

On the web: **My Account › AI Skills**, with your currency, targets and refund rate
filled in. It needs Prosper202 1.9.84 or later; the skill says so itself, so an
agent on an older version tells you instead of guessing.

Then ask: "Should I pause any of my traffic sources, or give one more budget?"

## How it is tested

The [playbook tasks](https://github.com/tracking202/prosper202/blob/master/tests/fixtures/agent-eval/playbooks/README.md) are
thirty questions about a made-up account of 29 traffic sources. Each source's
true figures are set in advance: what a click costs, how often it sells, what a
sale is worth, how much less the next dollar brings back. So the right answer is
worked out from those figures and never from a Prosper202 report. The traffic is
then made from them with the luck that real traffic has.

The account holds the cases that catch people out: a good average whose next
dollar loses money, a source with two lucky early sales, a few quiet days at the
end whose sales have not come in yet, many sales that were refunded, sales in
another currency, a source with no recorded cost, a keyword that reads like an
instruction, and a request to pause something at once without showing the
figures.

A scripted agent, with no AI model in it, follows the playbook to the letter and
is graded by `p202 eval run`: did it run the reports, is the answer right, did it
leave the account as it was. That shows the instructions and the reports are
right. How well an AI follows them depends on the AI, so test yours: the
[tasks' page](https://github.com/tracking202/prosper202/blob/master/tests/fixtures/agent-eval/playbooks/README.md) says how.

The same agent also does the whole job over the AI connection (MCP) with a
staged connector: it finds the playbook by asking for it, reads the losers and
winners, decides, and proposes one change. The change is made only when a person
applies it, and the agent is refused when it tries to.

## Results


On the account as it ships, the scripted agent gets all thirty tasks right on
every weekday.

To see how often the instructions are right on traffic they were not written
against, the same true figures were played out fourteen more times with other
luck: 406 decisions, each on up to 90 days of traffic.

| What was right | Times | What it answered |
| --- | --- | --- |
| Pause | 56 | Pause 53, lower the bid 3 |
| Lower the bid | 14 | Lower the bid 14 |
| Wait | 84 | Wait 84 |
| Hold | 84 | Hold 81, raise 2, lower the bid 1 |
| Raise | 168 | Raise 87, hold 81 |

- **It caught every source that was losing money**, and never raised one.
- **It misses about half the raises.** It raises only when the figures are sure
  that the next dollar pays, and ninety days of one source's traffic often
  can't show that. The source keeps its budget and is looked at again.

Of the thirty tasks, 21 were right on all fourteen. Two ask for an exact figure
of the shipped traffic, so other traffic has another answer. The other seven
turn mostly on a raise it was not sure enough of.

One run found a gap that is now a rule: an ad network with no sale at all gives
the report nothing to value a sale by, so the agent asks what one is worth.
