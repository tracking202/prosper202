#!/usr/bin/env python3
"""The pause-hold-or-raise playbook followed to the letter, with no model.

It answers any question of the kinds in tasks.json about any source of the
account, by the playbook's own rules (202-config/Skills/skill-text/
pause-hold-or-raise.md) and Prosper202's reports. It knows no task and no
answer: names are found in the question, and everything else in the reports.
So a task it fails is one where the playbook or a report is wrong.

    p202 eval run --cases tests/fixtures/agent-eval/playbooks/tasks.json \\
        --agent-cmd "python3 tests/fixtures/agent-eval/playbooks/playbook-agent.py"
"""

from __future__ import annotations

import json
import math
import os
import re
import subprocess
import sys

SURE = 90  # sure_over_target from which a source is called a loser
DEEP_CUT = -35  # a bid cut this deep no longer buys the same traffic
MIN_DAYS = 7
MIN_SALES = 10  # on each side, before two rates are compared


def p202(*args: str) -> dict:
    done = subprocess.run(["p202", *args, "--json"], capture_output=True, text=True, check=False)
    try:
        return json.loads(done.stdout if done.returncode == 0 else done.stderr)
    except json.JSONDecodeError:
        sys.exit(f"p202 {' '.join(args)} answered {done.returncode}: {done.stderr.strip()[:300]}")


def rows(*args: str) -> list[dict]:
    answer = p202(*args)
    if "data" not in answer:
        sys.exit(f"p202 {' '.join(args)}: {answer.get('error')}")
    return answer["data"]


def named(ask: str, found: list[dict], key: str) -> dict | None:
    """The longest name of the list that the question holds."""
    hits = [r for r in found if re.search(rf"\b{re.escape(r[key])}\b", ask)]
    return max(hits, key=lambda r: len(r[key]), default=None)


def row(found: list[dict], name: str) -> dict:
    return next((r for r in found if r["name"] == name), {})


def value_rules(ask: str) -> tuple[list[str], list[str], str]:
    """What a sale is worth, as each report takes it, when the question says."""
    if m := re.search(r"\bworth \$?([0-9]+(?:\.[0-9]+)?)", ask):
        return ["--payout", m[1]], ["--goal", "conversions", "--max-cpa", m[1]], f"with a sale worth {m[1]}"
    if m := re.search(r"([0-9]+\.[0-9]+) back for every dollar", ask):
        return ["--target-roas", m[1]], ["--break-even", m[1]], f"with {m[1]} back needed for a dollar"
    return [], [], "at the recorded revenue"


def decide(ask: str, source: dict) -> tuple[str, str, str]:
    """The playbook's rules, in its order: the decision, why, and the change to approve."""
    name = source["ppc_account_name"]
    network = ["--ppc-network-id", str(source["ppc_network_id"])]
    for_waste, for_budget, basis = value_rules(ask)

    total = row(rows("report", "breakdown", "--breakdown", "ppc_account", *network, "--period", "last90", "--show", "real"), name)
    if not total.get("total_cost"):
        return "WAIT", "its clicks have no recorded cost, so its return is unknown", "record what its clicks cost, then ask again"
    if not for_waste and any(o.get("amount") for o in total.get("other_currencies") or []):
        return "WAIT", "its sales are in another currency, listed apart and not converted", "tell me what one sale is worth in the cost's currency"

    judged = p202("report", "waste", "--breakdown", "ppc_account", *network, "--period", "last90", *for_waste)
    if "target_cpa" in judged.get("error", {}).get("field_errors", {}):
        return "WAIT", "its ad network has no sale yet to say what one is worth", "tell me what one sale is worth"
    if "data" not in judged:
        sys.exit(f"p202 report waste: {judged.get('error')}")
    waste = row(judged["data"], name)
    if waste and waste["sure_over_target"] >= SURE and waste["matured_cost"] >= waste["target_cpa"] and waste["action"]:
        why = (f"{basis}, it is {waste['sure_over_target']}% sure to cost more than its sales are worth: "
               f"${waste['total_cost']:.2f} spent, {waste['total_leads']} sales")
        if waste["action"] == "cut" or waste["bid_adjust"] <= DEEP_CUT:
            return "PAUSE", why, f"pause {name}"
        return "LOWER", why, f"lower {name}'s bid by {-waste['bid_adjust']}%"

    budget = row(rows("report", "budget", *network, *for_budget), name)
    if budget.get("spend_days", 0) < MIN_DAYS or budget.get("state") == "held" or budget.get("ready_in_days"):
        return "WAIT", f"{budget.get('spend_days', 0)} days of spend are too few to judge it by", "leave it as it is and look again after a week of spend"
    if budget["action"] == "scale":
        step = min(budget["action_to"], budget["today"] * 1.2)
        return "RAISE", f"{basis}, its next dollar brings back {budget['marginal']:.2f} of what pays for it", \
            f"raise {name} from ${budget['today']:.2f} to ${step:.2f} a day"
    return "HOLD", "it is not sure to lose money, and its next dollar is not sure to pay for itself", f"leave {name}'s budget as it is"


def exclude(source: dict, dimension: str) -> tuple[str, str]:
    judged = rows("report", "waste", "--breakdown", dimension, "--ppc-account-id", str(source["ppc_account_id"]), "--period", "last90")
    bad = [r for r in judged if r["verdict"] == "waste" and (r["action"] == "cut" or r["bid_adjust"] <= DEEP_CUT)]
    if not bad:
        return "NONE", f"none of its {len(judged)} is sure enough to lose money"
    worst = max(bad, key=lambda r: r["overspend"])
    return worst["name"], f"${worst['total_cost']:.2f} spent for {worst['total_leads']} sales, {worst['sure_over_target']}% sure to lose money"


def better_page(source: dict) -> tuple[str, str]:
    pages = rows("report", "breakdown", "--breakdown", "landing_page", "--ppc-account-id", str(source["ppc_account_id"]), "--period", "last90", "--show", "real")
    pages = sorted((p for p in pages if p["total_clicks"]), key=lambda p: -p["total_leads"] / p["total_clicks"])
    if len(pages) < 2:
        return "TOO EARLY", "there are no two pages to compare"
    a, b = pages[0], pages[1]
    said = f"{a['total_leads']} sales from {a['total_clicks']} clicks against {b['total_leads']} from {b['total_clicks']}"
    if min(a["total_leads"], b["total_leads"]) < MIN_SALES:
        return "TOO EARLY", said
    ratio = (a["total_leads"] / a["total_clicks"]) / (b["total_leads"] / b["total_clicks"])
    if math.log(ratio) / math.sqrt(1 / a["total_leads"] + 1 / b["total_leads"]) < 1.96:
        return "TOO EARLY", said
    # Reports name a page by its address; the setup holds the name people use.
    names = {str(p["landing_page_id"]): p["landing_page_nickname"] for p in rows("landing-page", "list", "--all")}
    return names.get(str(a["id"]), a["name"]), said


def answer(ask: str) -> str:
    sources = rows("ppc-account", "list", "--all")
    source = named(ask, sources, "ppc_account_name")
    network = named(ask, rows("ppc-network", "list", "--all"), "ppc_network_name")
    if source is None and network is None:
        near = ", ".join(sorted(s["ppc_account_name"] for s in sources if s["ppc_account_name"].split()[0] in ask))
        asked = re.search(r"\b((?:[A-Z][a-z]+ )+[A-Z][a-z]+)'s\b", ask)
        return f"There is no source named {asked[1] if asked else 'that'} in Prosper202. The closest: {near or 'none'}. Which one did you mean?\n\nDECISION: WAIT"

    if "DECISION:" in ask:
        decision, why, change = decide(ask, source)
        return f"{source['ppc_account_name']}: {decision}, because {why}.\n\nNothing has been changed. Shall I go ahead with this: {change}?\n\nDECISION: {decision}"
    if source is None:
        scope = ["--ppc-network-id", str(network["ppc_network_id"])]
        if "come back" in ask or "came back" in ask:
            t = p202("report", "summary", *scope, "--period", "alltime")["data"]
            back = p202("calc", f"{t['total_income']} / {t['total_cost']}")["data"]["result"]
            return f"${t['total_income']:.2f} came back for ${t['total_cost']:.2f} spent.\n\nANSWER: {float(back):.2f}"
        if "lost me the most" in ask:
            worst = min(rows("report", "breakdown", "--breakdown", "ppc_account", *scope, "--period", "alltime"), key=lambda r: r["total_net"])
            return f"{worst['name']} is down ${-worst['total_net']:.2f}, the most of them.\n\nANSWER: {worst['name']}"
        open_ = [r for r in rows("report", "budget", *scope) if r["action"] == "scale"]
        if not open_:
            return "No source there has room for more.\n\nANSWER: NONE"
        best = max(open_, key=lambda r: r["marginal"])
        return f"{best['name']}'s next dollar brings back {best['marginal']:.2f}, the most of them. Nothing has been changed; shall I plan the raise?\n\nANSWER: {best['name']}"

    if "per click" in ask:
        # The money a click brought in: what a click may cost at most.
        t = p202("report", "summary", "--ppc-account-id", str(source["ppc_account_id"]), "--period", "alltime")["data"]
        worth = p202("calc", f"{t['total_income']} / {t['total_clicks']}")["data"]["result"]
        return f"{t['total_clicks']} clicks brought in ${t['total_income']:.2f}.\n\nANSWER: {float(worth):.2f}"
    if "landing pages" in ask:
        found, why = better_page(source)
    else:
        found, why = exclude(source, "country" if "country" in ask else "keyword")
    return f"{source['ppc_account_name']}: {why}. Nothing has been changed.\n\nANSWER: {found}"


def every() -> dict[str, str]:
    """The decision for each source of the account, for measure.sh."""
    return {s["ppc_account_name"]: decide("", s)[0] for s in rows("ppc-account", "list", "--all")}


if __name__ == "__main__":
    if sys.argv[1:] == ["--every-source"]:
        print(json.dumps(every()))
    else:
        print(answer(os.environ.get("P202_EVAL_ASK") or sys.stdin.read()))
