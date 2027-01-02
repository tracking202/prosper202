"""The upgrade under traffic: how long, who waits, and what becomes of every event accepted meanwhile."""
import os
import shutil
import socket
import time

from . import db, site, traffic

BEFORE, BETWEEN, AFTER, WARM_UP = 20, 5, 20, 5


def flush_memcached():
    """A release that caches ids in memcached would take the last run's for this one's."""
    where = os.environ.get("P202_UB_MEMCACHED")
    if where:
        host, port = where.split(":")
        with socket.create_connection((host, int(port)), timeout=5) as connection:
            connection.sendall(b"flush_all\r\n")
            if not connection.recv(16).startswith(b"OK"):
                raise RuntimeError("memcached did not flush")


def page_answers(running):
    """What the next person to open the install sees."""
    status, headers, body = running.browser().request("/202-login.php")
    return {"status": status, "location": headers.get("Location"), "says": site.text_of(body)[:160]}


def one_click(running, browser):
    """The install's own 1-click page, submitted."""
    status, _, page = browser.request("/202-account/auto-upgrade.php")
    fields = site.form_fields(page)
    if status != 200 or not fields or "start_upgrade" not in fields:
        raise site.SiteError(f"the 1-click page answered {status} with no form: {site.text_of(page)[:300]}")
    started = time.monotonic()
    status, _, page = browser.request("/202-account/auto-upgrade.php", fields)
    return {"status": status, "seconds": round(time.monotonic() - started, 2), "said_upgraded": "has been upgraded" in page}


def once(shop, origin, path, run, options, target, dump, tools):
    database = tools.database_for(origin, "run")
    shop.server.restore(database, dump)
    flush_memcached()
    source = shop.source(origin)
    php = shop.php(origin)
    tree = shop.copy(source, origin["id"], database)
    # An origin that does not run on today's PHP cannot have its files replaced under it: its host
    # moves it to another PHP, and the address points at the new files from then on.
    moved = php != "php"
    new_tree = tree
    if moved:
        new_tree = shop.copy(source, origin["id"] + "-moved", database)
        tools.replace_files(target, new_tree)
    result = {"path": path, "run": run, "load_average": round(os.getloadavg()[0], 2)}
    old = site.Site(tree, php, shop.port, shop.work, shop.env).start()
    new = site.Site(new_tree, "php", shop.port + 1, shop.work, shop.env).start() if moved else old
    try:
        browser = old.sign_in() if path == "one-click" else None
        load = traffic.Traffic(options.rate, old.port, shop.work / "events.json").start()
        load.mark("warm-up")
        time.sleep(WARM_UP)
        load.mark("before")
        time.sleep(BEFORE)
        load.mark("files")
        started = time.monotonic()
        if path == "one-click":
            result["one_click"] = one_click(old, browser)
        elif moved:
            load.port(new.port)
        else:
            tools.replace_files(target, tree)
        result["files_seconds"] = round(time.monotonic() - started, 2)
        load.mark("new files, old schema")
        result["stored_version_after_files"] = shop.server.one("SELECT version FROM 202_version", database)
        result["next_page"] = page_answers(new)
        time.sleep(BETWEEN)
        locks = db.LockWatch(shop.server, database).start()
        load.mark("upgrade")
        done = tools.upgrade(new)
        load.mark("after")
        result["locks"] = locks.stop()
        result["upgrade_seconds"] = round(done["seconds"], 2)
        result["success"] = bool(done.get("success"))
        time.sleep(AFTER)
        events = load.stop()
        # What an install writes after it has answered.
        time.sleep(tools.SETTLE)
        result["phases"] = traffic.by_phase(events)
        result["longest_without_a_click_seconds"] = round(traffic.longest_gap(events), 2)
        kept = traffic.reconcile(events, *traffic.stored(shop.server, database, events))
        result["events"] = {**kept, "lost": kept["lost"][:20], "lost_count": len(kept["lost"]), "duplicated": kept["duplicated"][:20],
                            "duplicated_count": len(kept["duplicated"]), "changed": kept["changed"][:20], "changed_count": len(kept["changed"])}
        refused = [e for e in events if not traffic.accepted(e)]
        result["refused"] = [{k: e.get(k) for k in ("id", "kind", "phase", "status", "error", "body")} for e in refused[:20]]
        result["logged"] = {**old.failures(), **new.failures()}
    finally:
        old.stop()
        new.stop()
    shop.server.drop(database)
    for made in {tree, new_tree}:
        shutil.rmtree(made, ignore_errors=True)
    return result


def measure(shop, origin, options, target, fresh, watched, stand_in, tools):
    directory, manifest, _ = shop.fixture(origin, options.clicks)
    dump = directory / "database.sql.gz"
    result = {"origin": origin["id"], "version": origin["version"], "commit": origin["commit"], "fixture_sha256": manifest["sha256"],
              "rows": sum(manifest["rows"].values()), "conversions": manifest["rows"].get("202_conversion_logs", 0), "runs": [], "problems": []}
    # Alone and through the tap: which statements the time goes to, at this size.
    database = tools.database_for(origin, "quiet")
    shop.server.restore(database, dump)
    tree = shop.copy(shop.source(origin), origin["id"], database, watched.port)
    tools.replace_files(target, tree)
    with site.Site(tree, "php", shop.port, shop.work, shop.env) as running:
        done = tools.upgrade(running, watched.reset)
        result["quiet"] = {**watched.report(), "seconds_through_the_tap": round(done["seconds"], 2), "success": bool(done.get("success"))}
    shop.server.drop(database)
    shutil.rmtree(tree)
    paths = [p for p in ("zip", "one-click") if (not options.path or p in options.path) and (p == "zip" or shop.php(origin) == "php")]
    for path in paths:
        for run in range(1, options.runs + 1):
            made = once(shop, origin, path, run, options, target, dump, tools)
            result["runs"].append(made)
            tools.say(f"{origin['id']} {path} {run}: upgrade {made['upgrade_seconds']}s, accepted {made['events']['accepted']},"
                      f" lost {made['events']['lost_count']}, changed {made['events']['changed_count']}, refused {sum(p['sent'] - p['accepted'] for p in made['phases'])}")
            if not made["success"]:
                result["problems"].append(f"{path} run {run}: the upgrade did not finish")
            for what in ("lost", "duplicated", "changed"):
                if made["events"][what + "_count"]:
                    result["problems"].append(f"{path} run {run}: {made['events'][what + '_count']} accepted events {what}: {made['events'][what][:2]}")
    return result
