"""Clicks and postbacks at a fixed rate, whatever the server does, and what became of each.

Open loop: an event is sent at its own time even while earlier ones wait, and
its latency counts from that time, so a server that stalls is charged for the
visitors it kept waiting. Runs in a process of its own (the tap's thread
would otherwise slow the clock it is measured by).
"""
import asyncio
import json
import multiprocessing
import re
import time
from collections import Counter

from .seed import CAMPAIGNS, TRACKER, foreign, payout

CLICK_ID = re.compile(r"[?&]sub=(\d+)(?:&|$)")
AGENT = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36"
TIMEOUT = 60
CONVERT_EVERY = 5
CONVERT_AFTER = 2.0
# A campaign paid in another currency takes its rate from a service that is not here.
LIVE = [n for n in range(1, CAMPAIGNS + 1) if not foreign(n)]


def click_event(n):
    campaign = LIVE[n % len(LIVE)]
    return {"id": f"ub-{n:07d}", "kind": "click", "campaign": campaign, "payout": payout(campaign),
            "path": f"/tracking202/redirect/dl.php?t202id={TRACKER + campaign}&t202kw=live&c1=ub-{n:07d}",
            "address": f"203.0.{n // 250 % 250}.{1 + n % 250}"}


def conversion_event(click):
    n = int(click["id"][3:])
    amount = f"{1 + n % 9000 / 100:.2f}"
    return {"id": click["id"], "kind": "conversion", "click_id": click["click_id"], "amount": amount,
            "path": f"/tracking202/static/gpb.php?subid={click['click_id']}&amount={amount}&t202txid={click['id']}",
            "address": "192.0.2.10"}


def accepted(event):
    """What a visitor or a network takes as done: an offer URL with a click id in it, or a 2xx."""
    if event["kind"] == "click":
        return event.get("click_id") is not None
    return 200 <= (event.get("status") or 0) < 300


async def send(port, event, started):
    event["at"] = time.time()
    try:
        async with asyncio.timeout(TIMEOUT):
            reader, writer = await asyncio.open_connection("127.0.0.1", port)
            try:
                writer.write((f"GET {event['path']} HTTP/1.1\r\nHost: 127.0.0.1:{port}\r\nUser-Agent: {AGENT}\r\n"
                              f"X-Forwarded-For: {event['address']}\r\nAccept: text/html\r\nConnection: close\r\n\r\n").encode())
                await writer.drain()
                head = (await reader.readuntil(b"\r\n\r\n")).decode("latin-1")
                event["status"] = int(head.split(" ", 2)[1])
                where = re.search(r"^location:\s*(\S+)", head, re.I | re.M)
                found = CLICK_ID.search(where.group(1)) if where else None
                if event["kind"] == "click" and event["status"] in (301, 302, 303, 307) and found:
                    event["click_id"] = int(found.group(1))
                event["body"] = (await reader.read()).decode("utf-8", "replace")[:200] if not accepted(event) else ""
            finally:
                writer.close()
    except (OSError, asyncio.TimeoutError, asyncio.IncompleteReadError, asyncio.LimitOverrunError) as e:
        event["error"] = type(e).__name__
    event["ms"] = (time.monotonic() - started) * 1000
    return event


async def run(rate, orders, port):
    done, tasks, n = [], set(), 0
    begun = time.monotonic()
    stopping = False

    async def visitor(number, due, to):
        click = await send(to, click_event(number), due)
        done.append(click)
        if number % CONVERT_EVERY == 0 and accepted(click):
            due = time.monotonic() + CONVERT_AFTER
            await asyncio.sleep(CONVERT_AFTER)
            done.append(await send(port, conversion_event(click), due))

    while not stopping:
        due = begun + n / rate
        await asyncio.sleep(max(0, due - time.monotonic()))
        while orders.poll():
            order = orders.recv()
            if order[0] == "port":
                port = order[1]
            else:
                stopping = True
        if stopping:
            break
        n += 1
        task = asyncio.create_task(visitor(n, due, port))
        tasks.add(task)
        task.add_done_callback(tasks.discard)
    if tasks:
        await asyncio.wait(tasks)
    return done


def _process(rate, orders, port, path):
    events = asyncio.run(run(rate, orders, port))
    with open(path, "w") as out:
        json.dump(events, out)


class Traffic:
    def __init__(self, rate, port, path):
        self.path, self.marks = path, []
        self.orders, far = multiprocessing.Pipe()
        self.process = multiprocessing.get_context("fork").Process(target=_process, args=(rate, far, port, str(path)), daemon=True)

    def start(self):
        self.process.start()
        return self

    def mark(self, phase):
        self.marks.append((time.time(), phase))

    def port(self, port):
        self.orders.send(("port", port))

    def stop(self):
        """Every event, each with the phase it was sent in."""
        self.orders.send(("stop",))
        self.process.join(TIMEOUT * 3)
        if self.process.exitcode != 0:
            raise RuntimeError(f"the traffic process ended with {self.process.exitcode}")
        with open(self.path) as f:
            events = json.load(f)
        for event in events:
            event["phase"] = phase_at(self.marks, event["at"])
        return sorted(events, key=lambda e: e["at"])


def phase_at(marks, at):
    phase = None
    for when, name in marks:
        if at >= when:
            phase = name
    return phase


def percentile(values, p):
    """Nearest rank: a value that was measured, never one between two."""
    ordered = sorted(values)
    if not ordered:
        return None
    return ordered[max(0, -(-len(ordered) * p // 100) - 1)]


def by_phase(events):
    """Per phase and kind: how many, how they were answered, how long they took."""
    found = {}
    for event in events:
        found.setdefault((event["phase"], event["kind"]), []).append(event)
    table = []
    for (phase, kind), group in found.items():
        times = [e["ms"] for e in group]
        table.append({"phase": phase, "kind": kind, "sent": len(group), "accepted": sum(map(accepted, group)),
                      "answers": dict(Counter(str(e.get("status") or e.get("error")) for e in group)),
                      "p50_ms": round(percentile(times, 50), 1), "p95_ms": round(percentile(times, 95), 1),
                      "p99_ms": round(percentile(times, 99), 1), "max_ms": round(max(times), 1)})
    return table


def longest_gap(events):
    """Seconds of visitors in a row whose click was not taken."""
    longest, since = 0.0, None
    for event in sorted((e for e in events if e["kind"] == "click"), key=lambda e: e["at"]):
        if accepted(event):
            since = None
            continue
        since = event["at"] if since is None else since
        longest = max(longest, event["at"] - since)
    return longest


def reconcile(events, stored_clicks, stored_conversions):
    """Every accepted event against what the database holds.

    stored_clicks: [(event id, click id, campaign, payout, lead)], one per row of 202_clicks.
    stored_conversions: [(click id, amount)], one per row of 202_conversion_logs.
    """
    clicks, conversions = {}, {}
    for event_id, click_id, campaign, paid, lead in stored_clicks:
        clicks.setdefault(event_id, []).append((int(click_id), int(campaign), float(paid), int(lead)))
    for click_id, amount in stored_conversions:
        conversions.setdefault(int(click_id), []).append(float(amount))
    converted = {e["click_id"]: float(e["amount"]) for e in events if e["kind"] == "conversion" and accepted(e)}
    # Not answered is not refused: such a postback may have been recorded, so its click's value proves nothing.
    unsure = {e["click_id"] for e in events if e["kind"] == "conversion" and not accepted(e)}

    found = {"accepted": Counter(), "stored": Counter(), "lost": [], "duplicated": [], "changed": [],
             "log_amount_differs": 0, "stored_though_not_accepted": 0}
    for event in events:
        kind, phase = event["kind"], event.get("phase")
        rows = clicks.get(event["id"], []) if kind == "click" else conversions.get(event["click_id"], [])
        if not accepted(event):
            found["stored_though_not_accepted"] += bool(rows)
            continue
        found["accepted"][kind] += 1
        label = {"event": event["id"], "kind": kind, "phase": phase}
        if not rows:
            found["lost"].append(label)
            continue
        found["stored"][kind] += 1
        if len(rows) > 1:
            found["duplicated"].append({**label, "rows": len(rows)})
            continue
        if kind == "click":
            click_id, campaign, paid, lead = rows[0]
            amount = converted.get(click_id)
            wanted = (event["click_id"], event["campaign"], float(event["payout"]) if amount is None else amount, int(amount is not None))
            if click_id in unsure:
                wanted = (*wanted[:2], paid, lead)
            if rows[0] != wanted:
                found["changed"].append({**label, "wanted": wanted, "stored": rows[0]})
        elif rows[0] != float(event["amount"]):
            found["log_amount_differs"] += 1
    found["accepted"], found["stored"] = dict(found["accepted"]), dict(found["stored"])
    return found


STORED_CLICKS = ("SELECT v.c1, c.click_id, c.aff_campaign_id, c.click_payout, c.click_lead FROM 202_tracking_c1 v"
                 " JOIN 202_clicks_tracking t ON t.c1_id = v.c1_id JOIN 202_clicks c ON c.click_id = t.click_id WHERE v.c1 LIKE 'ub-%'")


def stored(server, database, events):
    """What reconcile() compares with, for these events."""
    ids = sorted({e["click_id"] for e in events if e.get("click_id")})
    rows = server.run(f"SELECT click_id, click_payout FROM 202_conversion_logs WHERE click_id BETWEEN {ids[0]} AND {ids[-1]}", database) if ids else []
    return server.run(STORED_CLICKS, database), rows
