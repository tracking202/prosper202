"""Between an install and its database server: every statement, how long it took, and a cut at a chosen one.

It reads MySQL's own packets, so it counts what was sent, not what a log or a
counter shows. A command is a packet with sequence 0 from the client; its time
runs from there to the last byte of the answer. TLS and compression are not
spoken: the client is given no offer of either.
"""
import re
import selectors
import socket
import struct
import threading
import time

QUERY, PREPARE, EXECUTE, CLOSE_STATEMENT = 0x03, 0x16, 0x17, 0x19
CLIENT_COMPRESS, CLIENT_SSL = 0x20, 0x800
# What changes the database. A SELECT ... FOR UPDATE or GET_LOCK does not.
WRITES = re.compile(r"\A(?:\s|/\*.*?\*/|\()*(INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP|TRUNCATE|RENAME|LOAD)\b", re.I | re.S)
SCHEMA = re.compile(r"\A(?:\s|/\*.*?\*/)*(ALTER|CREATE|DROP|TRUNCATE|RENAME)\b", re.I | re.S)


def is_write(sql):
    return WRITES.match(sql) is not None


def is_schema(sql):
    return SCHEMA.match(sql) is not None


class Packets:
    """Splits one direction of a connection into (sequence, first bytes, length)."""

    def __init__(self, keep=1 << 20):
        self.buffer, self.keep = b"", keep

    def feed(self, data):
        self.buffer += data
        found = []
        while len(self.buffer) >= 4:
            length = int.from_bytes(self.buffer[:3], "little")
            if len(self.buffer) < 4 + length:
                break
            found.append((self.buffer[3], self.buffer[4:4 + min(length, self.keep)], length))
            self.buffer = self.buffer[4 + length:]
        return found


def length_encoded(data, at):
    """A length-encoded integer and where it ends."""
    first = data[at]
    if first < 0xFB:
        return first, at + 1
    size = {0xFC: 2, 0xFD: 3, 0xFE: 8}[first]
    return int.from_bytes(data[at + 1:at + 1 + size], "little"), at + 1 + size


def read_answer(command, body):
    """What the first packet of an answer says: an error's number, or the rows a write changed.
    A prepare's OK packet has the statement's id where the others have the rows."""
    if body[:1] == b"\xff" and len(body) >= 3:
        return {"errno": struct.unpack_from("<H", body, 1)[0]}
    if command != PREPARE and body[:1] == b"\x00" and len(body) >= 7:
        return {"rows": length_encoded(body, 1)[0]}
    return {}


def without_offers(greeting):
    """The server's greeting with TLS and compression taken out of what it offers."""
    end = greeting.index(b"\0", 5)  # 4 bytes of header, the protocol version, the server version
    at = end + 1 + 4 + 8 + 1  # the thread id, 8 bytes of scramble, a filler
    flags = struct.unpack_from("<H", greeting, at)[0] & ~(CLIENT_COMPRESS | CLIENT_SSL)
    return greeting[:at] + struct.pack("<H", flags) + greeting[at + 2:]


class Tap:
    def __init__(self, host, port):
        self.upstream = (host, port)
        self.listener = socket.create_server(("127.0.0.1", 0))
        self.port = self.listener.getsockname()[1]
        self.statements, self.lock = [], threading.Lock()
        self.cut_at = self.cut_after = None
        self.counted, self.dead = 0, False
        self.cut_statement, self.faults = None, []
        threading.Thread(target=self._accept, daemon=True).start()

    def reset(self, cut_at=None, after=False):
        """Start counting again. With cut_at, that statement is where the connection is lost: before
        the server has it, or with `after` once the server has it and before its answer is read."""
        with self.lock:
            self.statements, self.counted, self.dead = [], 0, False
            self.cut_at, self.cut_after, self.cut_statement = cut_at, after, None

    def close(self):
        self.dead = True
        self.listener.close()

    def _accept(self):
        while True:
            try:
                client, _ = self.listener.accept()
            except OSError:
                return
            if self.dead:
                client.close()
                continue
            threading.Thread(target=self._serve, args=(client,), daemon=True).start()

    def _serve(self, client):
        try:
            server = socket.create_connection(self.upstream)
        except OSError:
            client.close()
            return
        try:
            self._relay(client, server)
        except OSError:
            pass
        except Exception as e:  # noqa: BLE001 - a packet this does not read is the tap's fault, not the install's
            self.faults.append(f"{type(e).__name__}: {e}")
        finally:
            client.close()
            server.close()

    def _relay(self, client, server):
        for end in (client, server):
            end.setsockopt(socket.IPPROTO_TCP, socket.TCP_NODELAY, 1)
        sent, answered = Packets(), Packets(keep=64)
        prepared, current, greeted = {}, None, False
        watch = selectors.DefaultSelector()
        watch.register(client, selectors.EVENT_READ)
        watch.register(server, selectors.EVENT_READ)
        while True:
            for key, _ in watch.select():
                data = key.fileobj.recv(1 << 18)
                if not data or self.dead:
                    return
                if key.fileobj is server:
                    if not greeted:
                        data, greeted = without_offers(data), True
                    if current is not None:
                        current["ended"] = time.monotonic()
                        for _, body, _ in answered.feed(data):
                            if not current["answered"]:
                                current["answered"] = True
                                current.update(read_answer(current["command"], body))
                                if current["command"] == PREPARE and body[:1] == b"\0":
                                    prepared[struct.unpack_from("<I", body, 1)[0]] = current["sql"]
                    client.sendall(data)
                    continue
                for sequence, body, _ in sent.feed(data):
                    if sequence != 0 or not body:
                        continue
                    command = body[0]
                    sql = ""
                    if command in (QUERY, PREPARE):
                        sql = body[1:].decode("utf-8", "replace")
                    elif command == EXECUTE:
                        sql = prepared.get(struct.unpack_from("<I", body, 1)[0], "")
                    now = time.monotonic()
                    answered = Packets(keep=64)
                    current = {"command": command, "sql": sql, "started": now, "ended": now, "answered": False}
                    if command in (QUERY, EXECUTE):
                        with self.lock:
                            self.counted += 1
                            current["n"] = self.counted
                            self.statements.append(current)
                            lost = self.cut_at is not None and self.counted == self.cut_at
                        if lost:
                            self.cut_statement, self.dead = sql, True
                            if self.cut_after:
                                # The server finishes it; nobody hears that it did.
                                server.sendall(data)
                                server.recv(1)
                            return
                server.sendall(data)

    def report(self, slowest=10):
        if self.faults:
            raise RuntimeError("the tap broke a connection itself: " + "; ".join(self.faults))
        with self.lock:
            statements = list(self.statements)
        timed = [(s["ended"] - s["started"], s) for s in statements]
        writes = [s for s in statements if is_write(s["sql"])]
        return {
            "statements": len(statements),
            "writes": len(writes),
            "schema_changes": sum(is_schema(s["sql"]) for s in writes),
            "rows_changed": sum(s.get("rows", 0) for s in writes),
            "database_seconds": round(sum(t for t, _ in timed), 3),
            "refused": [{"errno": s["errno"], "sql": brief(s["sql"])} for s in statements if "errno" in s],
            "slowest": [{"ms": round(t * 1000, 1), "n": s["n"], "sql": brief(s["sql"])}
                        for t, s in sorted(timed, key=lambda e: -e[0])[:slowest]],
        }


def brief(sql, length=160):
    flat = re.sub(r"\s+", " ", sql).strip()
    return flat if len(flat) <= length else flat[:length - 1] + "…"
