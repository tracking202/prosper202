#!/usr/bin/env python3
"""The whole job over the AI connection: read the playbook, find what loses
money, decide, and propose one change that only a person can apply.

It speaks MCP to `p202 --staged mcp`, as an AI app does, and uses no other way
in until the person's own `p202 change apply`. Run it after seed.sh, with the
eval-playbooks profile active; P202_BIN names the binary.
"""

from __future__ import annotations

import importlib.util
import json
import os
import pathlib
import re
import subprocess
import sys

P202 = os.environ.get("P202_BIN", "p202")
TASK = "decide which ad accounts to pause, hold or raise"


def check(ok: bool, what: str, seen: object = "") -> None:
    print(("ok   " if ok else "FAIL ") + what)
    if not ok:
        sys.exit(f"     {str(seen)[:1500]}")


class Connection:
    def __init__(self) -> None:
        self.server = subprocess.Popen([P202, "--staged", "mcp"], stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
        self.last = 0
        self.ask("initialize", {"protocolVersion": "2025-06-18", "capabilities": {}, "clientInfo": {"name": "playbook", "version": "1"}})
        self.send({"method": "notifications/initialized"})
        self.tools = {t["name"]: t for t in self.ask("tools/list")["tools"]}

    def send(self, message: dict) -> None:
        self.server.stdin.write(json.dumps({"jsonrpc": "2.0", **message}) + "\n")
        self.server.stdin.flush()

    def ask(self, method: str, params: dict | None = None) -> dict:
        self.last += 1
        self.send({"id": self.last, "method": method, "params": params or {}})
        for line in self.server.stdout:
            answer = json.loads(line)
            if answer.get("id") == self.last:
                return answer.get("result") or {"isError": True, "content": [{"text": json.dumps(answer.get("error"))}]}
        sys.exit("the MCP server stopped")

    def call(self, tool: str, **arguments: object) -> tuple[bool, str]:
        result = self.ask("tools/call", {"name": tool, "arguments": arguments})
        return not result.get("isError"), "\n".join(c.get("text", "") for c in result["content"])

    def data(self, tool: str, **arguments: object) -> dict:
        """The answer's first block; a command's notes come in a second."""
        result = self.ask("tools/call", {"name": tool, "arguments": arguments})
        if result.get("isError"):
            check(False, f"{tool} answers", result)
        return json.loads(result["content"][0]["text"])

    def find(self, task: str) -> str:
        text = self.call("get_more_tools", task=task)[1]
        self.tools = {t["name"]: t for t in self.ask("tools/list")["tools"]}
        return text

    def command(self, *words: str) -> dict:
        """A `p202 …` command line as the call of its tool, for playbook-agent.py."""
        at = next((i for i, w in enumerate(words) if w.startswith("--")), len(words))
        line = " ".join(words[:at])
        found = [t for t in self.tools.values() if f"(CLI: p202 {line})" in t["description"]]
        check(len(found) == 1, f"one tool runs `p202 {line}`", [t["name"] for t in found])
        arguments: dict[str, object] = {}
        flags = list(words[at:])
        while flags:
            flag = flags.pop(0)[2:].replace("-", "_")
            kind = found[0]["inputSchema"]["properties"].get(flag, {}).get("type")
            check(kind is not None, f"{found[0]['name']} takes {flag}", found[0]["inputSchema"]["properties"].keys())
            arguments[flag] = True if kind == "boolean" else (json.loads if kind in ("integer", "number") else str)(flags.pop(0))
        return self.data(found[0]["name"], **arguments)


def main() -> None:
    spec = importlib.util.spec_from_file_location("playbook_agent", pathlib.Path(__file__).with_name("playbook-agent.py"))
    agent = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(agent)
    app = Connection()

    # Writes name the account whoami answered for, as the server asks.
    whoami = app.data("whoami")["data"]
    check(bool(whoami.get("task_target")), "whoami names the account", whoami)
    app.find(TASK)
    check("skill_show" in app.tools, f"asking for a tool to {TASK} brings skill_show", app.tools.keys())
    ok, playbook = app.call("skill_show", skill="pause-hold-or-raise")
    check(ok and "report_waste" in playbook, "the playbook is read over the connection", playbook)
    for name in ("report_waste", "report_budget_curves"):
        if name not in app.tools:
            app.find(name.replace("_", " "))
    check({"report_waste", "report_budget_curves"} <= app.tools.keys(), "the reports the playbook names can be called", app.tools.keys())

    losers, winners = (app.data(f"report_{which}", breakdown="ppc_account", period="last90")["data"] for which in ("losers", "winners"))
    check(bool(losers) and bool(winners), f"losers and winners are read: {len(losers)} and {len(winners)}", (losers, winners))

    agent.p202 = app.command
    sources = agent.rows("ppc-account", "list", "--all")
    source = agent.named(losers[0]["name"], sources, "ppc_account_name")
    decision, why, _ = agent.decide("", source)
    name, ident = source["ppc_account_name"], str(source["ppc_account_id"])
    check(decision == "PAUSE", f"the worst loser, {name}, is to be paused: {why}", decision)

    # Pausing is done on the ad platform; Prosper202's part is a name the team sees it by.
    marked = f"{name} (paused)"
    ok, said = app.call("ppc_account_update", id=ident, ppc_account_name=marked, task_target=whoami["task_target"])
    found = re.search(r"\"?(?:id|change_id)\"?:\s*\"?([0-9A-Za-z_-]+)", said)
    check(ok and found is not None, "the change is proposed", said)
    change = found[1]
    check(marked in app.call("change_show", change_id=change)[1], "the proposal says what it would do", app.call("change_show", change_id=change)[1])

    def names() -> list[str]:
        return [s["ppc_account_name"] for s in agent.rows("ppc-account", "list", "--all")]

    check(name in names() and marked not in names(), "nothing has changed yet", names())
    check("change_apply" not in app.tools, "the agent is not offered change_apply")
    ok, said = app.call("change_apply", change_id=change)
    check(not ok and name in names(), "and cannot call it", said)

    subprocess.run([P202, "change", "apply", change, "--force", "--json"], check=True, stdout=subprocess.DEVNULL)
    check(marked in names(), "the person's own `p202 change apply` makes it", names())
    subprocess.run([P202, "ppc-account", "update", ident, "--ppc-account-name", name, "--json"], check=True, stdout=subprocess.DEVNULL)
    app.server.stdin.close()


main()
