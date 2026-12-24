#!/usr/bin/env python3
"""Clicks at a fixed rate, each from a visitor who keeps the connection open.

A browser follows a tracking link and leaves the connection idle until the
server closes it, so an answered click still holds something on the server.
Arrivals do not wait for answers: a server that falls behind builds a queue,
and the waiting shows in the times.

  image-load.py <host> <port> <path> <clicks per second> <seconds>

Prints one JSON object; the caller decides what passes.
"""
import asyncio
import json
import sys
import time

GIVE_UP = 15.0
AGENT = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36"


async def click(host, port, path, number, seen):
    visitor = f"198.{18 + (number >> 16) % 2}.{(number >> 8) % 256}.{number % 256}"
    request = (
        f"GET {path} HTTP/1.1\r\nHost: {host}\r\nUser-Agent: {AGENT}\r\n"
        f"X-Forwarded-For: {visitor}\r\nConnection: keep-alive\r\n\r\n"
    )
    started = time.monotonic()
    writer = None
    try:
        async with asyncio.timeout(GIVE_UP):
            reader, writer = await asyncio.open_connection(host, port)
            seen["open"] += 1
            seen["most_open"] = max(seen["most_open"], seen["open"])
            writer.write(request.encode())
            head = await reader.readuntil(b"\r\n\r\n")
        status = head.split(b" ", 2)[1].decode()
        seen["times"].append(time.monotonic() - started)
        seen["statuses"][status] = seen["statuses"].get(status, 0) + 1
        # The visitor has gone on; the server ends the connection.
        async with asyncio.timeout(GIVE_UP):
            await reader.read()
    except TimeoutError:
        if time.monotonic() - started < GIVE_UP * 1.5 and "status" not in locals():
            seen["failures"]["no answer in time"] = seen["failures"].get("no answer in time", 0) + 1
    except (OSError, asyncio.IncompleteReadError) as error:
        if "status" not in locals():
            name = type(error).__name__
            seen["failures"][name] = seen["failures"].get(name, 0) + 1
    finally:
        if writer is not None:
            seen["open"] -= 1
            writer.close()


async def run(host, port, path, rate, seconds):
    seen = {"times": [], "statuses": {}, "failures": {}, "open": 0, "most_open": 0}
    started = time.monotonic()
    tasks = []
    total = int(rate * seconds)
    for number in range(total):
        delay = started + number / rate - time.monotonic()
        if delay > 0:
            await asyncio.sleep(delay)
        tasks.append(asyncio.create_task(click(host, port, path, number, seen)))
    await asyncio.gather(*tasks)
    times = sorted(seen["times"]) or [float("inf")]
    at = lambda share: round(1000 * times[min(len(times) - 1, int(share * len(times)))])
    print(json.dumps({
        "sent": total,
        "per_second": rate,
        "statuses": seen["statuses"],
        "failures": seen["failures"],
        "ms": {"p50": at(0.5), "p95": at(0.95), "p99": at(0.99), "max": at(1)} if seen["times"] else None,
        "most_connections_open": seen["most_open"],
    }))


if __name__ == "__main__":
    if len(sys.argv) != 6:
        sys.exit(__doc__)
    asyncio.run(run(sys.argv[1], int(sys.argv[2]), sys.argv[3], float(sys.argv[4]), float(sys.argv[5])))
