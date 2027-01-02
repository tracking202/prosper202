"""The database server, through the mysql client: the harness has no driver of its own."""
import os
import re
import subprocess
import threading
import time

# tests/live/guard.sh's list, which guard() asks; kept there.
GUARD = os.path.join(os.path.dirname(__file__), "..", "..", "guard.sh")


class DbError(RuntimeError):
    pass


class Server:
    def __init__(self, host, port, user, password):
        self.host, self.port, self.user, self.password = host, int(port), user, password

    @classmethod
    def from_env(cls):
        env = os.environ.get
        return cls(env("P202_DB_HOST", "127.0.0.1"), env("P202_DB_PORT", "3306"),
                   env("P202_DB_USER", "root"), env("P202_DB_PASS", ""))

    def _command(self, program, *args):
        return [program, "-h", self.host, "--protocol=TCP", "-P", str(self.port), "-u", self.user, *args]

    def _env(self):
        return {**os.environ, "MYSQL_PWD": self.password}

    def run(self, sql, database=""):
        """Rows as lists of strings; NULL is None."""
        done = subprocess.run(self._command("mysql", "--batch", "--raw", "--skip-column-names", "--default-character-set=utf8mb4",
                                            *([database] if database else [])),
                              input=sql, capture_output=True, text=True, env=self._env())
        if done.returncode != 0:
            raise DbError(f"{done.stderr.strip()} in: {sql[:300]}")
        return [[None if v == "NULL" else v for v in line.split("\t")] for line in done.stdout.split("\n")[:-1]]

    def one(self, sql, database=""):
        rows = self.run(sql, database)
        if len(rows) != 1 or len(rows[0]) != 1:
            raise DbError(f"expected one value, got {rows[:3]} from: {sql[:300]}")
        return rows[0][0]

    def recreate(self, database):
        self.guard(database)
        self.run(f"DROP DATABASE IF EXISTS `{database}`; CREATE DATABASE `{database}` DEFAULT CHARACTER SET utf8mb4")

    def drop(self, database):
        self.guard(database)
        self.run(f"DROP DATABASE IF EXISTS `{database}`")

    def guard(self, database):
        if not re.fullmatch(r"\w+", database):
            raise DbError(f"not a database name: {database}")
        done = subprocess.run(["bash", "-c", '. "$1"; p202_require_scratch_db "$2"', "_", GUARD, database],
                              capture_output=True, text=True)
        if done.returncode != 0:
            raise DbError(done.stderr.strip())

    def pipe(self, database):
        """A client to stream statements into."""
        self.guard(database)
        return subprocess.Popen(self._command("mysql", "--default-character-set=utf8mb4", "--max-allowed-packet=64M", database),
                                stdin=subprocess.PIPE, stderr=subprocess.PIPE, env=self._env())

    def dump(self, database, path):
        """The database as gzip'd SQL, the same bytes for the same rows."""
        program = "mysqldump"
        flags = ["--single-transaction", "--quick", "--skip-comments", "--hex-blob", "--order-by-primary",
                 "--skip-add-locks", "--no-tablespaces", "--max-allowed-packet=64M", "--default-character-set=utf8mb4"]
        if "MariaDB" not in subprocess.run([program, "--version"], capture_output=True, text=True).stdout:
            flags += ["--column-statistics=0", "--set-gtid-purged=OFF"]
        with open(path, "wb") as out:
            dump = subprocess.Popen(self._command(program, *flags, database), stdout=subprocess.PIPE, stderr=subprocess.PIPE, env=self._env())
            # -n leaves the time out, so the bytes depend on the rows alone.
            packed = subprocess.Popen(["gzip", "-n", "-6"], stdin=dump.stdout, stdout=out)
            dump.stdout.close()
            error = dump.stderr.read().decode()
            if dump.wait() != 0 or packed.wait() != 0:
                raise DbError(f"dump of {database} failed: {error.strip()}")

    def restore(self, database, path):
        self.recreate(database)
        unpacked = subprocess.Popen(["gzip", "-dc", str(path)], stdout=subprocess.PIPE)
        load = subprocess.Popen(self._command("mysql", "--default-character-set=utf8mb4", "--max-allowed-packet=64M", database),
                                stdin=unpacked.stdout, stderr=subprocess.PIPE, env=self._env())
        unpacked.stdout.close()
        error = load.stderr.read().decode()
        if load.wait() != 0 or unpacked.wait() != 0:
            raise DbError(f"restore of {path} failed: {error.strip()}")

    def version(self):
        return self.one("SELECT VERSION()")

    def columns(self, database):
        """{table: {column: type}} of the base tables."""
        tables = {}
        for table, column, kind in self.run(
                "SELECT c.TABLE_NAME, c.COLUMN_NAME, c.COLUMN_TYPE FROM information_schema.COLUMNS c"
                " JOIN information_schema.TABLES t USING (TABLE_SCHEMA, TABLE_NAME)"
                f" WHERE c.TABLE_SCHEMA = '{database}' AND t.TABLE_TYPE = 'BASE TABLE'"
                " ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION"):
            tables.setdefault(table, {})[column] = kind
        return tables

    def status(self, *names):
        """SHOW GLOBAL STATUS counters as numbers."""
        listed = ", ".join(f"'{n}'" for n in names)
        rows = dict(self.run(f"SHOW GLOBAL STATUS WHERE Variable_name IN ({listed})"))
        return {n: int(rows[n]) for n in names if n in rows}


class LockWatch:
    """Who waits for a table's metadata lock, asked every `every` seconds: no counter keeps it.

    InnoDB's own row-lock counters are read before and after beside it. What a
    wait shorter than `every` adds may be missed; `waited_seconds` is samples
    times the interval, so it is an estimate and the counters are not.
    """
    COUNTERS = ("Innodb_row_lock_waits", "Innodb_row_lock_time", "Innodb_row_lock_time_max", "Innodb_deadlocks", "Questions")
    ASK = ("SELECT STATE, LEFT(REPLACE(REPLACE(COALESCE(INFO, ''), '\\n', ' '), '\\t', ' '), 120) FROM information_schema.PROCESSLIST"
           " WHERE STATE LIKE 'Waiting for%lock%' AND DB = '{}';SELECT 'asked', '';\n")

    def __init__(self, server, database, every=0.02):
        self.server, self.every, self.ask = server, every, self.ASK.format(database)
        self.samples = self.waiting = self.most = 0
        self.by_statement = {}
        self.stopping = threading.Event()
        self.client = subprocess.Popen(server._command("mysql", "--batch", "--raw", "--skip-column-names", "--unbuffered"),
                                       stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True, bufsize=1, env=server._env())
        self.thread = threading.Thread(target=self._watch, daemon=True)

    def start(self):
        self.before = self.server.status(*self.COUNTERS)
        self.thread.start()
        return self

    def _watch(self):
        due = time.monotonic()
        while not self.stopping.is_set():
            self.client.stdin.write(self.ask)
            waiting = []
            while (line := self.client.stdout.readline()) and not line.startswith("asked"):
                waiting.append(line.rstrip("\n").split("\t"))
            if not line:
                return
            self.samples += 1
            self.waiting += len(waiting)
            self.most = max(self.most, len(waiting))
            for _, statement in waiting:
                kind = " ".join(statement.split()[:4])
                self.by_statement[kind] = self.by_statement.get(kind, 0) + 1
            due += self.every
            time.sleep(max(0, due - time.monotonic()))

    def stop(self):
        self.stopping.set()
        self.thread.join(10)
        self.client.stdin.close()
        self.client.wait(10)
        if self.samples == 0:
            raise DbError("the lock watch never got an answer")
        after = self.server.status(*self.COUNTERS)
        row = {n: after[n] - self.before[n] for n in after if n != "Innodb_row_lock_time_max"}
        return {"row_lock_waits": row["Innodb_row_lock_waits"], "row_lock_wait_ms": row["Innodb_row_lock_time"],
                "deadlocks": row.get("Innodb_deadlocks"), "server_questions": row["Questions"],
                "metadata_lock_samples": self.samples, "metadata_lock_waited_seconds": round(self.waiting * self.every, 2),
                "metadata_lock_most_waiting": self.most,
                "metadata_lock_waiting_statements": dict(sorted(self.by_statement.items(), key=lambda e: -e[1])[:5])}
