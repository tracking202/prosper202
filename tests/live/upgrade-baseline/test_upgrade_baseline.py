#!/usr/bin/env python3
"""The parts of the upgrade baseline that need no database: python3 tests/live/upgrade-baseline/test_upgrade_baseline.py"""
import json
import socket
import struct
import tempfile
import threading
import unittest
from pathlib import Path

import baseline
from ub import compare, fixture, origins, portal, report, seed, site, tap, traffic


class VersionTest(unittest.TestCase):
    def test_each_file_names_its_version_on_its_own_line(self):
        connect = "<?php\n// $version = '1.9.54';\n$version = '1.9.55';\n$older = '1.9.50';\n"
        self.assertEqual("1.9.55", origins.version_in(connect, "202-config/connect.php"))
        current = "<?php\n// needs $version = '1.9.55'\n$version_string = '1.9.80';\n"
        self.assertEqual("1.9.80", origins.version_in(current, "202-config/version.php"))

    def test_no_version_or_two_is_an_error(self):
        for source in ("<?php\n", "$version = '1.9.55';\n$version = '1.9.56';\n"):
            with self.assertRaises(origins.OriginError):
                origins.version_in(source, "202-config/connect.php")

    def test_a_tree_is_read_from_the_file_it_has(self):
        with tempfile.TemporaryDirectory() as directory:
            config = Path(directory) / "202-config"
            config.mkdir()
            (config / "connect.php").write_text("$version = '1.9.55';\n")
            self.assertEqual("1.9.55", origins.version_of_tree(directory))
            (config / "version.php").write_text("$version_string = '1.9.77';\n")
            self.assertEqual("1.9.77", origins.version_of_tree(directory))

    def test_the_latest_tag_is_the_highest_number(self):
        self.assertEqual("v1.9.79", origins.latest_tag(["v1.9.8", "v1.9.79", "v1.9.9", "v1.9.80-rc1", "nightly"]))
        with self.assertRaises(origins.OriginError):
            origins.latest_tag(["nightly"])


class FixtureTest(unittest.TestCase):
    WANTED = {"origin": "1.9.77", "commit": "abc", "version": "1.9.77", "clicks": 10, "server": "8.0", "sources": "s"}

    def made(self, directory, **other):
        dump = Path(directory) / "database.sql.gz"
        dump.write_bytes(b"rows")
        (Path(directory) / "manifest.json").write_text(json.dumps({"recipe": {**self.WANTED, **other}, "sha256": fixture.sha256(dump)}))

    def test_a_fixture_stands_only_for_what_it_was_made_from(self):
        with tempfile.TemporaryDirectory() as directory:
            self.assertEqual("there is none", fixture.problem(directory, self.WANTED))
            self.made(directory)
            self.assertIsNone(fixture.problem(directory, self.WANTED))
            for key in self.WANTED:
                self.made(directory, **{key: "another"})
                self.assertIn(f"its {key} is", fixture.problem(directory, self.WANTED) or "")

    def test_other_bytes_are_another_fixture(self):
        with tempfile.TemporaryDirectory() as directory:
            self.made(directory)
            (Path(directory) / "database.sql.gz").write_bytes(b"rowz")
            self.assertIn("not the one the manifest names", fixture.problem(directory, self.WANTED) or "")
            (Path(directory) / "database.sql.gz").unlink()
            self.assertEqual("its dump is gone", fixture.problem(directory, self.WANTED))


class SeedTest(unittest.TestCase):
    class Everything(dict):
        """A schema with every table and column."""

        def get(self, table, default=None):
            return type("Columns", (), {"__contains__": lambda self, column: True})()

    def rows(self, version, clicks=400, number=202):
        out = []
        writer = seed.Writer(type("Out", (), {"write": lambda self, data: out.append(data)})(), self.Everything())
        return seed.rows(writer, version, clicks, 1_800_000_000, number), b"".join(out).decode()

    def test_the_same_inputs_give_the_same_rows(self):
        self.assertEqual(self.rows("1.9.55"), self.rows("1.9.55"))
        self.assertNotEqual(self.rows("1.9.55")[1], self.rows("1.9.55", number=7)[1])

    def test_only_a_release_before_the_ledger_has_repeated_ids(self):
        old, new = self.rows("1.9.55")[1], self.rows("1.9.77")[1]
        self.assertNotIn("dedupe_key", old)
        self.assertIn("dedupe_key", new)

        def repeats(sql):
            ids = [part for part in sql.replace("(", ",").split(",") if part.startswith("'order-")]
            return len(ids) - len(set(ids))
        self.assertGreater(repeats(old), 0)
        self.assertEqual(0, repeats(new))

    def test_a_column_the_release_does_not_have_is_refused(self):
        writer = seed.Writer(None, {"202_clicks": {"click_id": "int"}})
        with self.assertRaises(KeyError):
            writer.row("202_clicks", click_id=1, customer=2)

    def test_values_are_quoted_for_sql(self):
        self.assertEqual(["NULL", "0", "'it''s'", "'a\\\\b'"], [seed.quote(v) for v in (None, 0, "it's", "a\\b")])


def packet(sequence, body):
    return len(body).to_bytes(3, "little") + bytes([sequence]) + body


class FakeServer:
    """Enough of MySQL to answer the commands the tap reads."""

    def __init__(self):
        self.listener = socket.create_server(("127.0.0.1", 0))
        self.port, self.seen = self.listener.getsockname()[1], []
        threading.Thread(target=self.serve, daemon=True).start()

    def serve(self):
        while True:
            try:
                client, _ = self.listener.accept()
            except OSError:
                return
            threading.Thread(target=self.talk, args=(client,), daemon=True).start()

    def talk(self, client):
        with client:
            try:
                self.answer(client)
            except ConnectionResetError:
                pass

    def answer(self, client):
        flags = struct.pack("<H", 0xFFFF)
        client.sendall(packet(0, b"\x0a8.0.0\0" + b"\1\0\0\0" + b"12345678" + b"\0" + flags + b"rest"))
        reader = tap.Packets()
        while data := client.recv(1 << 16):
            for sequence, body, _ in reader.feed(data):
                if sequence != 0:
                    client.sendall(packet(2, b"\x00\x00\x00\x02\x00\x00\x00"))
                    continue
                self.seen.append(body)
                if body[1:] == b"BAD":
                    client.sendall(packet(1, b"\xff" + struct.pack("<H", 1146) + b"#42S02no"))
                elif body[0] == tap.PREPARE:
                    # Statement 251: the byte a length-encoded number cannot start with.
                    client.sendall(packet(1, b"\x00" + struct.pack("<I", 251) + b"\0" * 7))
                else:
                    client.sendall(packet(1, b"\x00\x03\x00\x02\x00\x00\x00"))


class TapTest(unittest.TestCase):
    def setUp(self):
        self.server = FakeServer()
        self.tap = tap.Tap("127.0.0.1", self.server.port)

        self.addCleanup(self.server.listener.close)
        self.addCleanup(self.tap.close)

    def dial(self):
        client = socket.create_connection(("127.0.0.1", self.tap.port), timeout=5)
        self.addCleanup(client.close)
        return client

    def connect(self):
        client = self.dial()
        greeting = client.recv(4096)
        client.sendall(packet(1, b"login"))
        client.recv(4096)
        return client, greeting

    @staticmethod
    def ask(client, body):
        client.sendall(packet(0, body))
        return client.recv(4096)

    def test_the_client_is_offered_neither_tls_nor_compression(self):
        _, greeting = self.connect()
        flags = struct.unpack_from("<H", greeting, 4 + 7 + 4 + 8 + 1)[0]
        self.assertEqual(0xFFFF & ~0x820, flags)
        self.assertTrue(greeting.endswith(b"rest"))

    def test_statements_are_counted_and_prepared_ones_named(self):
        client, _ = self.connect()
        self.ask(client, b"\x03SELECT 1")
        self.ask(client, b"\x16UPDATE t SET a = ?")
        self.ask(client, b"\x17" + struct.pack("<I", 251) + b"\0")
        self.ask(client, b"\x03BAD")
        found = self.tap.report()
        self.assertEqual((3, 1, 0, 3), tuple(found[k] for k in ("statements", "writes", "schema_changes", "rows_changed")))
        self.assertEqual([{"errno": 1146, "sql": "BAD"}], found["refused"])
        self.assertEqual("UPDATE t SET a = ?", self.tap.statements[1]["sql"])

    def test_a_cut_is_before_or_after_the_server_has_the_statement(self):
        for after, reached in ((False, 1), (True, 2)):
            self.server.seen.clear()
            self.tap.reset(cut_at=2, after=after)
            client, _ = self.connect()
            self.ask(client, b"\x03SELECT 1")
            self.assertEqual(b"", self.ask(client, b"\x03ALTER TABLE t"))
            self.assertEqual(reached, len(self.server.seen))
            self.assertEqual("ALTER TABLE t", self.tap.cut_statement)
            # The process is gone: no other connection gets through until the next run.
            self.assertEqual(b"", self.dial().recv(10))

    def test_what_writes(self):
        for sql in ("ALTER TABLE a", " /* x */ insert into a", "CREATE TABLE IF NOT EXISTS a", "(\nDELETE FROM a"):
            self.assertTrue(tap.is_write(sql), sql)
        for sql in ("SELECT 'DELETE'", "SHOW CREATE TABLE a", "SET sql_mode=''", "SELECT GET_LOCK('UPDATE', 0)"):
            self.assertFalse(tap.is_write(sql), sql)

    def test_a_packet_in_pieces_is_one_packet(self):
        whole, reader = packet(0, b"\x03SELECT 1") + packet(1, b"ab"), tap.Packets(keep=3)
        found = [p for i in range(len(whole)) for p in reader.feed(whole[i:i + 1])]
        self.assertEqual([(0, b"\x03SE", 9), (1, b"ab", 2)], found)


class TrafficTest(unittest.TestCase):
    @staticmethod
    def click(n, click_id=None, **other):
        return {**traffic.click_event(n), "phase": "upgrade", "at": float(n), "ms": 5.0, "status": 302, **({"click_id": click_id} if click_id else {}), **other}

    @staticmethod
    def sale(click, status=200):
        return {**traffic.conversion_event(click), "phase": "upgrade", "at": click["at"] + 2, "ms": 5.0, "status": status}

    @staticmethod
    def kept(click, paid=None, lead=0):
        return [click["id"], str(click["click_id"]), str(click["campaign"]), f"{float(paid if paid is not None else click['payout']):.5f}", str(lead)]

    def test_everything_accepted_and_stored_is_kept(self):
        one, two = self.click(1, 11), self.click(2, 12)
        sale = self.sale(two)
        found = traffic.reconcile([one, two, sale], [self.kept(one), self.kept(two, sale["amount"], 1)], [["12", sale["amount"]]])
        self.assertEqual(({"click": 2, "conversion": 1}, {"click": 2, "conversion": 1}), (found["accepted"], found["stored"]))
        self.assertEqual(([], [], []), (found["lost"], found["duplicated"], found["changed"]))

    def test_an_accepted_event_without_a_row_is_lost(self):
        one = self.click(1, 11)
        sale = self.sale(one)
        found = traffic.reconcile([one, sale], [], [])
        self.assertEqual(["click", "conversion"], [e["kind"] for e in found["lost"]])

    def test_two_rows_are_a_duplicate(self):
        one = self.click(1, 11)
        sale = self.sale(one)
        found = traffic.reconcile([one, sale], [self.kept(one, sale["amount"], 1)] * 2, [["11", sale["amount"]]] * 2)
        self.assertEqual([2, 2], [e["rows"] for e in found["duplicated"]])

    def test_another_campaign_payout_or_id_is_a_change(self):
        one = self.click(1, 11)
        for stored in (self.kept(one, 99), self.kept(one, None, 1), [one["id"], "11", "9", "1", "0"], [one["id"], "77", str(one["campaign"]), str(one["payout"]), "0"]):
            self.assertEqual(1, len(traffic.reconcile([one], [stored], [])["changed"]), stored)

    def test_an_unanswered_sale_proves_nothing_about_its_click(self):
        one = self.click(1, 11)
        sale = {**self.sale(one), "status": None, "error": "TimeoutError"}
        found = traffic.reconcile([one, sale], [self.kept(one, sale["amount"], 1)], [["11", sale["amount"]]])
        self.assertEqual((1, []), (found["stored_though_not_accepted"], found["changed"]))

    def test_a_redirect_without_a_click_id_is_not_taken(self):
        self.assertFalse(traffic.accepted(self.click(1)))
        self.assertIsNone(traffic.CLICK_ID.search("https://offer.example/land?sub=p202"))
        self.assertIsNone(traffic.CLICK_ID.search("https://offer.example/land?sub="))
        self.assertEqual("12", traffic.CLICK_ID.search("https://offer.example/land?sub=12").group(1))

    def test_percentiles_are_values_that_were_measured(self):
        values = list(range(1, 101))
        self.assertEqual((50, 95, 99), tuple(traffic.percentile(values, p) for p in (50, 95, 99)))
        self.assertEqual((7, None), (traffic.percentile([7], 99), traffic.percentile([], 50)))

    def test_the_longest_run_of_refused_clicks(self):
        events = [self.click(n, None if 3 <= n <= 6 or n == 9 else n) for n in range(1, 11)]
        self.assertEqual(3.0, traffic.longest_gap(events))
        self.assertEqual(0.0, traffic.longest_gap([self.click(1, 1)]))

    def test_an_event_belongs_to_the_phase_it_was_sent_in(self):
        marks = [(10, "before"), (20, "upgrade")]
        self.assertEqual([None, "before", "upgrade"], [traffic.phase_at(marks, at) for at in (9, 10, 25)])


class CompareTest(unittest.TestCase):
    PRINTED = ("compared 3 tables after the upgrade with 3 in a fresh install\n"
               "table a differs (- upgraded, + fresh install):\n  - `x` int(11) NOT NULL\n  + `x` bigint(20) NOT NULL\n"
               "table b exists in a fresh install but not after the upgrade\n"
               "table c differs (- upgraded, + fresh install):\n"
               "  - `u` varchar(9) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL\n  + `u` varchar(9) COLLATE utf8mb4_bin DEFAULT NULL\n"
               "3 difference(s)\n")

    def test_each_difference_names_its_table_and_two_spellings_are_one(self):
        self.assertEqual(["table a: + `x` bigint(20) NOT NULL", "table a: - `x` int(11) NOT NULL",
                          "table b exists in a fresh install but not after the upgrade"], compare.read_differences(self.PRINTED))

    def test_a_lost_customization_is_a_failure_too(self):
        self.assertEqual((["new"], ["gone"]), compare.against(["kept", "new"], ["kept", "gone"]))
        self.assertEqual(([], []), compare.against(["table t: - `n` text"], ["table t: - `n` text DEFAULT NULL"]))

    def values(self, **sums):
        return {"t": {"rows": 2, "sums": sums, "becomes": {}, "columns": {}, "top": "2"}}

    def test_a_changed_value_is_named_unless_it_is_what_the_change_makes(self):
        change = [{"table": "t", "column": "b", "becomes": "x"}]
        before = self.values(a="1", b="2")
        before["t"]["becomes"]["b"] = "3"
        self.assertEqual(([], ["t.b"], []), compare.changed_values(before, self.values(a="1", b="3"), change))
        self.assertEqual((["t.b"], [], []), compare.changed_values(before, self.values(a="1", b="4"), change))
        # The change that should have been made and was not.
        self.assertEqual((["t.b"], [], []), compare.changed_values(before, self.values(a="1", b="2"), change))
        self.assertEqual((["t.a"], ["t.b"], []), compare.changed_values(before, self.values(a="9", b="3"), change))

    def test_rows_may_be_added_and_none_may_go(self):
        before = {"t": {"rows": 2, "sums": {}, "lines": compare.Counter(["x", "y"])}}
        self.assertEqual(([], [], ["t: 1 rows"]), compare.changed_values(before, {"t": {"rows": 3, "sums": {}, "lines": compare.Counter(["x", "y", "z"])}}))
        self.assertEqual((["t: 2 rows, now 3"], [], []),
                         compare.changed_values(before, {"t": {"rows": 3, "sums": {}, "lines": compare.Counter(["x", "q", "z"])}}))
        self.assertEqual((["t: dropped with 2 rows"], [], []), compare.changed_values(before, {"t": None}))


class CutTest(unittest.TestCase):
    @staticmethod
    def sent(total, stamps):
        return [{"n": n, "sql": f"UPDATE 202_version SET version='{stamps[n]}'" if n in stamps else "SELECT 1"} for n in range(1, total + 1)]

    def test_three_of_the_cuts_fall_in_the_newest_step(self):
        points = baseline.cut_points(self.sent(1000, {300: "1.9.78", 600: "1.9.79", 990: "1.9.80", 1000: "1.9.80"}))
        self.assertEqual([100, 400, 660, 700, 800, 940, 950], [n for n, _ in points])
        self.assertEqual({True, False}, {after for _, after in points})

    def test_an_upgrade_of_one_step_is_cut_all_along(self):
        self.assertEqual([10, 16, 40, 51, 70, 85, 95], [n for n, _ in baseline.cut_points(self.sent(100, {99: "1.9.80"}))])


class SiteTest(unittest.TestCase):
    def test_a_form_gives_what_a_browser_sends(self):
        page = ('<form method="get"><input name="q" value="1"></form><form method="post" id="up"><input type="hidden" name="token" value="a&amp;b">'
                '<input type="radio" name="s" value="1" checked><input type="radio" name="s" value="0"><input type="checkbox" name="r">'
                '<input type="submit" name="go" value="x"></form><form method="post"><input name="other"></form>')
        self.assertEqual({"token": "a&b", "s": "1"}, site.form_fields(page, "up"))
        self.assertEqual({"token": "a&b", "s": "1"}, site.form_fields(page))
        self.assertIsNone(site.form_fields(page, "none"))

    def test_the_hosts_file_goes_back_to_what_it_was(self):
        hosts = "127.0.0.1 localhost\n"
        marked = hosts + f"127.0.0.1 my.prosper202.com {portal.MARK}\n"
        self.assertEqual(hosts, portal.without_marked(marked))


class ReportTest(unittest.TestCase):
    def test_a_figure_comes_with_its_spread(self):
        self.assertEqual("2.00 (1.00 to 9.00)", report.spread([9, 1, 2]))

    def test_a_known_difference_is_still_said(self):
        self.assertEqual("the same", report.same({"schema_unexpected": [], "schema_differences_listed": 0}))
        self.assertEqual("1 unexplained and 7 listed lines differ", report.same({"schema_unexpected": ["a"], "schema_differences_listed": 7}))

    def test_a_private_release_is_published_as_figures(self):
        told = {"origin": "paid", "commit": "abc", "schema_unexpected": ["KEY a", "KEY b"], "runs": [{"run": 1, "logged": {"its/file.php": 1}}],
                "lost_connections": [{"statement": 5, "schema_unexpected": ["KEY a"]}]}
        found = report.public({"origins": [told, {**told, "origin": "free"}]}, {"paid"})["origins"]
        self.assertEqual({"origin": "paid", "schema_unexpected": ["not listed"] * 2, "runs": [{"run": 1}],
                          "lost_connections": [{"statement": 5, "schema_unexpected": ["not listed"]}]}, found[0])
        self.assertEqual({**told, "origin": "free"}, found[1])


if __name__ == "__main__":
    unittest.main()
