#!/usr/bin/env python3
"""Build release fixtures, check every upgrade path on them, and measure it. README.md says how.

  baseline.py build   [--origin ID]... [--clicks N]
  baseline.py check   [--origin ID]... [--clicks N]   correctness: schema, values, lost connections, second runs
  baseline.py measure [--origin ID]... [--clicks N] [--runs N] [--rate N]   the same upgrades under traffic
  baseline.py report  FILE... [--out DIR]   the tables of README.md; the JSON as it may be committed goes to DIR

It needs the release ZIPs of this checkout (build/scripts/package-release.sh)
and a database server whose user may create and drop p202_ub_*_test.
"""
import argparse
import datetime
import json
import os
import re
import subprocess
import sys
import time
from pathlib import Path

from ub import compare, db, fixture, origins, portal, report, site, tap, traffic

PHP = "php"
SETTLE = 4


def say(line):
    print(f"[{time.strftime('%H:%M:%S')}] {line}", file=sys.stderr, flush=True)


def database_for(origin, use):
    return f"p202_ub_{re.sub('[^a-z0-9]', '', origin['id'])}_{use}_test"


def zips():
    """This checkout's two ZIPs, which must be of this commit: an old build would be measured as the new one."""
    version = origins.version_of_tree(origins.REPO)
    found = [origins.REPO / f"dist/prosper202-{version}{kind}.zip" for kind in ("", "-upgrade")]
    for path in found:
        if not path.is_file():
            raise SystemExit(f"{path} is not there: run build/scripts/package-release.sh")
    committed = float(origins.git("log", "-1", "--format=%ct", "--", *shipped()))
    if min(p.stat().st_mtime for p in found) < committed and os.environ.get("GITHUB_ACTIONS") != "true":
        raise SystemExit("the ZIPs in dist/ are older than the last change to what they ship: run build/scripts/package-release.sh")
    return version, *found


def shipped():
    return ["202-config", "202-account", "tracking202", "api", "composer.lock", "build"]


def replace_files(target, tree):
    """What unpacking the ZIP over an install does: its files are replaced, no old one is removed."""
    subprocess.run(["cp", "-a", f"{target}/.", str(tree)], check=True)


def upgrade(running, before_submit=None, patience=60):
    """The upgrade page, pressed again while it says another upgrade is running."""
    waited = 0
    while True:
        result = running.upgrade_page(before_submit)
        if "An upgrade is already running" not in result["page"] or waited >= patience:
            return {**result, "waited_for_another_run": waited}
        waited += 1
        time.sleep(1)


def partition_as_told(shop, tree, database):
    """On MySQL 8 the releases before 1.9.80 left their weekly tables in one piece. The upgrade says so and gives
    the SQL; an operator runs it, and the comparison holds it to a fresh install (upgrade-equals-install.sh)."""
    server = shop.server
    done = subprocess.run([PHP, "-r", """require $argv[1] . "/vendor/autoload.php";
        $db = new mysqli($argv[2], $argv[4], $argv[5], $argv[6], (int) $argv[3]);
        $read = Prosper202\\Database\\TablePartitions::read($db);
        echo $read["state"] === "unpartitioned" ? Prosper202\\Database\\TablePartitions::sql($read, time()) : "";""",
                           str(tree), server.host, str(server.port), server.user, server.password, database], capture_output=True, text=True)
    if done.returncode != 0:
        raise RuntimeError(f"whether {database} is partitioned was not read: {done.stderr.strip()}")
    if done.stdout.strip():
        server.run(done.stdout, database)
        return True
    return False


def one_visit(running):
    """A click and its sale after the upgrade, as a visitor and a network send them."""
    browser = running.browser()
    event = traffic.click_event(1)
    status, headers, body = browser.request(event["path"])
    found = traffic.CLICK_ID.search(headers.get("Location") or "")
    if status not in (301, 302, 303, 307) or not found:
        return {"click": status, "said": site.text_of(body)[:200]}
    status, _, _ = browser.request(traffic.conversion_event({"id": event["id"], "click_id": found.group(1)})["path"])
    return {"click": "recorded", "conversion": status}


def ladder_again(shop, database, watched):
    """UPGRADE::upgrade_databases() on a database that has had it: what a second run sends."""
    watched.reset()
    done = subprocess.run([PHP, str(origins.REPO / "tests/Upgrade/fixtures/ladder-runner.php")], capture_output=True, text=True, env={
        **shop.env, "P202_TEST_DB_HOST": "127.0.0.1", "P202_TEST_DB_PORT": str(watched.port), "P202_TEST_DB_USER": shop.server.user,
        "P202_TEST_DB_PASS": shop.server.password, "P202_TEST_DB_NAME": database})
    sent = watched.report(0)
    writes = [tap.brief(s["sql"], 110) for s in watched.statements if tap.is_write(s["sql"])]
    return {"answered": done.stdout.strip(), "statements": sent["statements"], "writes": sent["writes"],
            "schema_changes": sent["schema_changes"], "rows_changed": sent["rows_changed"], "sent": writes}


def verdict(shop, origin, tree, database, before, fresh):
    """The schema and the values of an upgraded database: what is there that nothing explains."""
    told = partition_as_told(shop, tree, database)
    after = compare.snapshot(shop.server, database, before, origins.changes())
    changed, explained, added = compare.changed_values(before, after, origins.changes())
    on_mysql = [] if "MariaDB" in shop.server_version else origin.get("differences_on_mysql", [])
    known = origin.get("differences", []) + on_mysql + (fixture.customizations(origin) or {"differences": []})["differences"]
    found = compare.schema_differences(shop.server, database, fresh)
    unexpected, missing = compare.against(found, known)
    return {"schema_unexpected": unexpected, "schema_differences_listed": len(found) - len(unexpected), "schema_expected_and_missing": missing, "ran_partition_sql": told,
            "values_changed": changed, "values_changed_as_documented": explained, "rows_added": added,
            "values_compared": sum(len(t["columns"]) for t in before.values() if t["rows"])}


def cut_points(statements):
    """Where connections are lost: along the whole upgrade, and through the newest version's own step."""
    total = len(statements)
    stamps = [(m.group(1), s["n"]) for s in statements if (m := re.match(r"\s*UPDATE\s+202_version\s+SET\s+version\s*=\s*'([0-9.]+)'", s["sql"]))]
    own = max([n for version, n in stamps if version != stamps[-1][0]], default=1)
    points = {round(total * part) for part in (0.1, 0.4, 0.7, 0.95)} | {own + round((total - own) * part) for part in (0.15, 0.5, 0.85)}
    # Every other one is lost after the server has the statement.
    return [(n, i % 2 == 1) for i, n in enumerate(sorted(points))]


def check(shop, origin, clicks, target, fresh, watched):
    directory, manifest, _ = shop.fixture(origin, clicks)
    database = database_for(origin, "check")
    dump = directory / "database.sql.gz"
    shop.server.restore(database, dump)
    before = compare.snapshot(shop.server, database, changes=origins.changes())
    tree = shop.copy(shop.source(origin), origin["id"], database, watched.port)
    replace_files(target, tree)
    result = {"origin": origin["id"], "version": origin["version"], "commit": origin["commit"], "fixture_sha256": manifest["sha256"], "clicks": clicks}
    problems = []
    with site.Site(tree, PHP, shop.port, shop.work, shop.env) as running:
        done = upgrade(running, watched.reset)
        result["upgrade"] = {**watched.report(), "seconds_through_the_tap": round(done["seconds"], 2), "success": done.get("success", False)}
        statements = list(watched.statements)
        if not done.get("success"):
            return {**result, "problems": ["the upgrade did not finish: " + site.text_of(done["page"])[:600]]}
        result["logged"] = running.errors()
        result.update(verdict(shop, origin, tree, database, before, fresh))
        watched.reset()
        again = running.upgrade_page()
        result["page_again"] = {"needed": again["needed"], **{k: watched.report(0)[k] for k in ("statements", "writes")}}
        result["ladder_again"] = ladder_again(shop, database, watched)
        result["next_visit"] = one_visit(running)

        result["lost_connections"] = []
        for n, after in cut_points(statements):
            shop.server.restore(database, dump)
            running.log.write_text("")
            stopped = running.upgrade_page(lambda: watched.reset(cut_at=n, after=after))
            at = tap.brief(watched.cut_statement or "", 120)
            watched.reset()
            # The server may still be at the last statement, holding the lock.
            left = shop.server.one("SELECT version FROM 202_version", database)
            done = upgrade(running, watched.reset)
            partial = {"statement": n, "of": len(statements), "lost": "after" if after else "before", "sql": at, "left_at": left,
                       "said_success": bool(stopped.get("success")), "statements_to_finish": watched.report(0)["statements"],
                       "finished": bool(done.get("success")) or not done["needed"], "waited_for_another_run": done["waited_for_another_run"],
                       **verdict(shop, origin, tree, database, before, fresh)}
            result["lost_connections"].append(partial)
            say(f"{origin['id']}: lost at {n}/{len(statements)} ({partial['lost']}), left at {left}, finished {partial['finished']}")
    shop.server.drop(database)

    if result["logged"]:
        problems.append(f"the upgrade logged {len(result['logged'])} errors or warnings")
    if result["next_visit"].get("conversion") not in (200, 202):
        problems.append(f"the first visit after it: {result['next_visit']}")
    if result["page_again"]["needed"] or result["page_again"]["writes"]:
        problems.append(f"the page asks for the upgrade again, or writes: {result['page_again']}")
    for name, run in [("the upgrade", result)] + [(f"the upgrade lost at statement {p['statement']}", p) for p in result["lost_connections"]]:
        if run.get("finished") is False:
            problems.append(f"{name} did not finish when run again")
        if run.get("said_success"):
            problems.append(f"{name} said Success!")
        for key in ("schema_unexpected", "schema_expected_and_missing", "values_changed"):
            if run[key]:
                problems.append(f"{name}: {key}: " + "; ".join(run[key][:8]))
    return {**result, "problems": problems}


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("command", choices=("build", "check", "measure", "report"))
    parser.add_argument("files", nargs="*")
    parser.add_argument("--origin", action="append", default=[])
    parser.add_argument("--clicks", type=int, default=fixture.CLICKS)
    parser.add_argument("--runs", type=int, default=3)
    parser.add_argument("--rate", type=int, default=20)
    parser.add_argument("--path", action="append", choices=("zip", "one-click"), default=[])
    parser.add_argument("--work", default=os.environ.get("P202_UB_WORKDIR", "/tmp/upgrade-baseline"))
    parser.add_argument("--fixtures", default=os.environ.get("P202_UB_FIXTURES", ""))
    parser.add_argument("--out", default="")
    options = parser.parse_args()
    if options.command == "report":
        private = {o["id"] for o in json.loads((origins.HERE / "origins.json").read_text())["origins"] if "tree_env" in o}
        runs = [report.public(json.loads(Path(f).read_text()), private) for f in options.files]
        if options.out:
            for name, run in zip(options.files, runs):
                (Path(options.out) / Path(name).name).write_text(json.dumps(run, indent=1, ensure_ascii=False) + "\n")
        print(report.tables(runs))
        return 0

    listed = origins.load()
    unknown = set(options.origin) - {o["id"] for o in listed}
    if unknown:
        raise SystemExit(f"no origin {', '.join(unknown)}; there are {', '.join(o['id'] for o in listed)}")
    wanted = [o for o in listed if not options.origin or o["id"] in options.origin]
    work = Path(options.work)
    work.mkdir(parents=True, exist_ok=True)
    server = db.Server.from_env()
    stand_in = portal.Portal(work / "portal").start()
    try:
        env = site.offline_env()
        env["PHP_INI_SCAN_DIR"] += ":" + stand_in.ini
        shop = fixture.Workshop(server, work, options.fixtures or work / "fixtures", env, int(os.environ.get("P202_UB_PORT", "8450")))
        results, failed = [], 0
        about = {"command": options.command, "made_at": datetime.datetime.now(datetime.timezone.utc).isoformat(timespec="seconds"),
                 "commit": origins.git("rev-parse", "HEAD"), "server": shop.server_version, "php": shop.php_version(PHP),
                 "cores": os.cpu_count(), "workers": int(site.WORKERS), "clicks": options.clicks}
        if options.command != "build":
            version, full, one_click = zips()
            about.update(target=version, zip_sha256=fixture.sha256(full), upgrade_zip_sha256=fixture.sha256(one_click))
            target = shop.target(full)
            stand_in.release = (version, one_click)
            fresh = "p202_ub_fresh_test"
            shop.fresh(target, fresh)
            watched = tap.Tap(server.host, server.port)
        for origin in wanted:
            if "missing" in origin:
                say(f"{origin['id']}: NOT RUN: {origin['missing']}")
                results.append({"origin": origin["id"], "not_run": origin["missing"]})
                continue
            say(f"{origin['id']}: {origin['version']} ({origin['commit'][:9]})")
            if options.command == "build":
                directory, manifest, made = shop.fixture(origin, options.clicks)
                results.append({"origin": origin["id"], "directory": str(directory), **manifest})
                say(f"{origin['id']}: {'kept' if made is None else 'made, ' + made}: {directory}")
                continue
            if options.command == "check":
                result = check(shop, origin, options.clicks, target, fresh, watched)
            else:
                from ub import measure
                about["rate_per_second"] = options.rate
                result = measure.measure(shop, origin, options, target, fresh, watched, stand_in, sys.modules[__name__])
            results.append(result)
            for problem in result["problems"]:
                failed += 1
                say(f"{origin['id']}: PROBLEM: {problem}")
            if not result["problems"]:
                say(f"{origin['id']}: ok")
        out = Path(options.out or work / f"{options.command}.json")
        out.write_text(json.dumps({**about, "origins": results}, indent=1, ensure_ascii=False) + "\n")
        say(f"{out}: {failed} problems")
        return 1 if failed else 0
    finally:
        stand_in.stop()


if __name__ == "__main__":
    sys.exit(main())
