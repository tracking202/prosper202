"""The JSON of one or more runs as the tables of README.md."""
from statistics import median

PHASES = ("before", "files", "new files, old schema", "upgrade", "after")


def spread(values, digits=2):
    """The middle run, and the lowest and highest beside it: one figure alone says nothing about the next run."""
    low, middle, high = min(values), median(values), max(values)
    return f"{middle:.{digits}f} ({low:.{digits}f} to {high:.{digits}f})"


def table(head, rows):
    lines = [head, ["---"] * len(head), *rows]
    return "\n".join("| " + " | ".join(str(c).replace("|", "\\|") for c in line) + " |" for line in lines)


WORDS = ("commit", "logged", "refused", "next_page")
LISTS = ("problems", "schema_unexpected", "schema_expected_and_missing", "values_changed", "rows_added")


def without_private(result):
    """A result of a release whose source is not public: its figures, and none of that release's own words."""
    kept = {k: ["not listed"] * len(v) if k in LISTS else v for k, v in result.items() if k not in WORDS}
    for key in ("runs", "lost_connections"):
        if key in kept:
            kept[key] = [without_private(one) for one in kept[key]]
    return kept


def public(run, private):
    """A run's JSON as it may be committed; `private` names the origins whose source is not public."""
    return {**run, "origins": [without_private(o) if o["origin"] in private else o for o in run["origins"]]}


def about(run):
    server = run["server"] if "MariaDB" in run["server"] else "MySQL " + run["server"]
    parts = [f"target {run['target']}", f"commit {run['commit'][:9]}", server, f"PHP {run['php']}", f"{run['cores']} cores",
             f"{run['workers']} PHP workers", f"{run['clicks']:,} clicks in each fixture"]
    if "rate_per_second" in run:
        parts.append(f"{run['rate_per_second']} clicks a second")
    return ", ".join(parts) + "."


def same(o):
    """How an upgraded schema compares: a difference that is known is still one."""
    found = [f"{n} {what}" for n, what in ((len(o["schema_unexpected"]), "unexplained"), (o["schema_differences_listed"], "listed")) if n]
    return " and ".join(found) + " lines differ" if found else "the same"


def checked(run):
    rows = []
    for o in run["origins"]:
        if "not_run" in o:
            rows.append([o["origin"], "not run", *[""] * 7])
            continue
        up, again, lost = o["upgrade"], o.get("ladder_again", {}), o.get("lost_connections", [])
        rows.append([f"{o['origin']} ({o['version']})", up["statements"], up["writes"], up["schema_changes"],
                     same(o),
                     f"{o['values_compared']} columns, {len(o['values_changed'])} changed unasked",
                     f"{sum(p['finished'] for p in lost)} of {len(lost)}", f"{again.get('writes')} of {again.get('statements')}",
                     len(o["problems"])])
    return table(["From", "Statements", "Writes", "Of them schema changes", "Schema beside a fresh install", "Values kept",
                  "Lost connections finished by a second run", "Writes of an upgrade run on an upgraded database", "Problems"], rows)


def phase_rows(runs, kind):
    for phase in PHASES:
        found = [p for r in runs for p in r["phases"] if p["phase"] == phase and p["kind"] == kind]
        if found:
            yield phase, found


def measured(run):
    times, latency = [], []
    for o in run["origins"]:
        if "not_run" in o:
            continue
        for path in ("zip", "one-click"):
            runs = [r for r in o["runs"] if r["path"] == path]
            if not runs:
                continue
            name = f"{o['origin']} ({o['version']}), {path}"
            accepted = sum(sum(r["events"]["accepted"].values()) for r in runs)
            sales = [p for r in runs for p in r["phases"] if p["kind"] == "conversion"]
            times.append([name, len(runs), spread([r["upgrade_seconds"] for r in runs]), spread([r["files_seconds"] for r in runs]),
                          spread([r["longest_without_a_click_seconds"] for r in runs]),
                          f"{sum(p['sent'] - p['accepted'] for p in sales)} of {sum(p['sent'] for p in sales)}", accepted,
                          "/".join(str(sum(r["events"][k] for r in runs)) for k in ("lost_count", "duplicated_count", "changed_count")),
                          spread([r["locks"]["row_lock_waits"] for r in runs], 0), spread([r["locks"]["metadata_lock_waited_seconds"] for r in runs])])
            for phase, found in phase_rows(runs, "click"):
                latency.append([name, phase, sum(p["sent"] for p in found), sum(p["sent"] - p["accepted"] for p in found),
                                *(spread([p[k] for p in found], 0) for k in ("p50_ms", "p95_ms", "p99_ms"))])
    return (table(["From, path", "Runs", "Upgrade page, s", "Files, s", "Longest run of refused clicks, s", "Sales not taken",
                   "Accepted events",
                   "Of them lost/twice/changed", "Row-lock waits", "Waited for a table's lock, s (sampled)"], times)
            + "\n\n" + table(["From, path", "While", "Clicks sent", "Not taken", "p50, ms", "p95, ms", "p99, ms"], latency))


def slowest(run):
    rows = [[o["origin"], s["ms"], s["sql"]] for o in run["origins"] if "quiet" in o for s in o["quiet"]["slowest"][:5]]
    return table(["From", "ms", "Statement"], rows)


def tables(runs):
    text = []
    for run in runs:
        text.append(about(run))
        text.append(checked(run) if run["command"] == "check" else measured(run) + "\n\n" + slowest(run))
    return "\n\n".join(text)
