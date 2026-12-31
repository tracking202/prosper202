# The pilot prompts

What the first two hand-run discovery pilots told their agents, kept so a
re-run uses the same words. `eval run --mode` replaces them for measuring; it
has instructions of its own.

- `wrapper.sh`: the logging `p202` each agent was given, one copy per agent.
  Unlike the runner's shim it refuses nothing, so the agent has no configured
  instance and is told not to run anything but help.
- `memory-only.txt`: the probe with no tools, seven tasks in one prompt.
- `single-task.txt`: one agent per task. `<task>` is the `ask` of a case in
  `../single-tasks.json`.
- `multi-step.txt`: one agent per prompt, for tasks that take a plan.
  `<ASK>` is the prompt and `<CONTEXT>` what the agent is told about the
  setup. The two marked lines go in only for the prompt that sets the CLI up
  and the one that loops over conversions.

Four of the multi-step prompts carried a hint after "WHAT THE HELP DID NOT
TELL YOU", naming what the agent might find missing. The template leaves those
out, so numbers from a re-run are not exactly comparable with the pilots' on
those four. The two marked lines are still there, and they still say something
about the answer: that a plan may need a loop, and which commands set the CLI
up.
