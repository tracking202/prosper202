#!/bin/sh
# p202 for one pilot agent: every call is logged, nothing is refused. Copy it
# per agent, set both paths, and give the agent the copy's path.
printf 'p202 %s\n' "$*" >> "/path/to/this-agent/calls.log"
exec "/path/to/p202" "$@"
