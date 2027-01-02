"""What an upgrade left: the schema against a fresh install, and the values against those before it."""
import os
import re
import subprocess
from collections import Counter

from .origins import HERE

SCHEMA_DIFF = HERE.parent / "schema-diff.php"
LINES = 5000
NUMBER = re.compile(r"\A(?:tiny|small|medium|big)?int|\Adecimal|\Afloat|\Adouble|\Abit", re.I)


def schema_differences(server, upgraded, fresh):
    """Each difference SchemaDiff finds, on a line of its own that names its table."""
    done = subprocess.run(["php", str(SCHEMA_DIFF), upgraded, fresh], capture_output=True, text=True, env={
        **os.environ, "P202_DB_HOST": server.host, "P202_DB_PORT": str(server.port), "P202_DB_USER": server.user, "P202_DB_PASS": server.password})
    if done.returncode not in (0, 1):
        raise RuntimeError(f"schema-diff.php could not compare them: {done.stderr.strip()}")
    found = read_differences(done.stdout)
    if done.returncode == 0 and found:
        raise RuntimeError(f"schema-diff.php exited 0 and printed {len(found)} differences")
    return found


def spelling(line):
    """One spelling of what MySQL 8 and MariaDB print two ways: a charset its collation already says, which MySQL
    repeats once a table has been through a dump; the collation every table here has; a text column's NULL default."""
    line = re.sub(r" CHARACTER SET utf8mb4(?= COLLATE utf8mb4_)", "", line)
    if "ENGINE=" not in line:
        line = line.replace(" COLLATE utf8mb4_general_ci", "")
    return re.sub(r"((?:tiny|medium|long)?text\b.*) DEFAULT NULL$", r"\1", line)


def read_differences(output):
    """SchemaDiff's report as lines that stand alone; a line on both sides after spelling() is no difference."""
    found, table = [], None
    for line in output.splitlines()[1:-1]:
        named = re.match(r"(table \S+) differs \(", line)
        if named:
            table = named.group(1)
        elif line.startswith("table "):
            found.append(line)
        else:
            found.append(f"{table}: {spelling(line.strip())}")
    other = {line.replace(": - ", ": + ", 1) for line in found if ": - " in line} & {line for line in found if ": + " in line}
    return sorted(line for line in found if line not in other and line.replace(": - ", ": + ", 1) not in other)


def against(found, expected):
    """(what nobody expected, what was expected and is not there): either one is a failure."""
    expected = [spelling(line) for line in expected]
    return sorted(set(found) - set(expected)), sorted(set(expected) - set(found))


def digest_sql(table, values, key, top):
    """One row: the count, then a sum per value that any changed, moved or lost one moves.
    values: {name: (SQL, type)}. A number is compared as a number: 5.00 and 5.00000 are one value."""
    sums = []
    for value, kind in values.values():
        value = f"({value}) + 0e0" if NUMBER.match(kind) else f"CAST({value} AS CHAR CHARACTER SET utf8mb4)"
        # The row's key goes in, so two rows that swap their values differ.
        named = "".join(f"t.`{c}`, '/', " for c in key)
        sums.append(f"COALESCE(SUM(CRC32(CONCAT({named}COALESCE(CONCAT('=', {value}), 'null')))), 0)")
    where = f" WHERE t.`{key[0]}` <= {top}" if top is not None else ""
    return f"SELECT COUNT(*), {', '.join(sums)} FROM `{table}` t{where}"


def snapshot(server, database, like=None, changes=()):
    """{table: {rows, top, key, columns, sums, becomes, lines}}. With `like`, the same rows and columns
    as that one had. `becomes` is what each documented change would make of the values that are there now;
    a value that moved is read from the column it is `now_in`."""
    if like is None:
        primaries = {}
        for table, column, kind in server.run(
                "SELECT k.TABLE_NAME, k.COLUMN_NAME, c.DATA_TYPE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.COLUMNS c"
                f" USING (TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME) WHERE k.TABLE_SCHEMA = '{database}' AND k.CONSTRAINT_NAME = 'PRIMARY'"):
            primaries.setdefault(table, []).append((column, kind))
        like = {}
        for table, columns in server.columns(database).items():
            key = primaries.get(table, [])
            counted = len(key) == 1 and key[0][1].endswith("int")
            top = server.one(f"SELECT COALESCE(MAX(`{key[0][0]}`), 0) FROM `{table}`", database) if counted else None
            like[table] = {"columns": columns, "key": [c for c, _ in key], "top": top}
    now = server.columns(database)
    found = {}
    for table, was in like.items():
        if table not in now:
            found[table] = None
            continue
        kept = {c: k for c, k in was["columns"].items() if c in now[table]}
        values = {c: (f"t.`{c}`", k) for c, k in kept.items()}
        for change in changes:
            if change["table"] == table and change["column"] in kept and "becomes" in change:
                values["becomes " + change["column"]] = (change["becomes"], kept[change["column"]])
            if change["table"] == table and "now_in" in change and change["now_in"] in now[table]:
                values["now " + change["column"]] = (f"t.`{change['now_in']}`", "text")
        row = server.run(digest_sql(table, values, was["key"], was["top"]), database)[0]
        sums = dict(zip(values, row[1:]))
        found[table] = {"columns": was["columns"], "key": was["key"], "top": was["top"], "rows": int(row[0]),
                        "sums": {c: sums.get("now " + c, sums.get(c)) for c in was["columns"]},
                        "becomes": {c[8:]: total for c, total in sums.items() if c.startswith("becomes ")}}
        # Without a counting key, rows that were added cannot be told from changed ones by a sum.
        if was["top"] is None and int(row[0]) <= LINES:
            whole = ", ".join(f"COALESCE(QUOTE(t.`{c}`), 'NULL')" for c in kept)
            found[table]["lines"] = Counter(r[0] for r in server.run(f"SELECT HEX(SHA2(CONCAT_WS(',', {whole}), 256)) FROM `{table}` t", database))
    return found


def changed_values(before, after, changes=()):
    """(changed, as documented, added): a table that is gone or lost rows, or `table.column` for other values;
    the documented changes that are there and are exactly what they should be; the rows an upgrade added."""
    documented = {(c["table"], c["column"]): c for c in changes}
    changed, explained, added = [], [], []
    for table, was in before.items():
        if was["rows"] == 0:
            continue
        now = after.get(table)
        if now is None:
            changed.append(f"{table}: dropped with {was['rows']} rows")
            continue
        if now["rows"] != was["rows"]:
            if "lines" in was and "lines" in now and not was["lines"] - now["lines"]:
                added.append(f"{table}: {now['rows'] - was['rows']} rows")
            else:
                changed.append(f"{table}: {was['rows']} rows, now {now['rows']}")
            continue
        for column, total in was["sums"].items():
            name, change = f"{table}.{column}", documented.get((table, column))
            wanted = total if change is None else was["becomes"][column] if "becomes" in change else None
            if now["sums"][column] != wanted:
                changed.append(name)
            elif wanted != total:
                explained.append(name)
    return sorted(changed), sorted(explained), sorted(added)
