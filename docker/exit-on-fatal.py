#!/usr/bin/python3
"""supervisord event listener: stops the container when the web server cannot be kept running.

supervisord gives up on a program that fails to start several times in a row (state FATAL) and would go on without
it. Without Octane there is nothing to serve, so this notes it and asks supervisord to stop; docker/entrypoint.sh then
exits with an error. The other programs never reach that state (startretries in docker/supervisord.conf).
"""

import os
import signal
import sys


def tokens(line):
    """'key:value key:value' -> dict."""
    return dict(pair.split(":", 1) for pair in line.split() if ":" in pair)


while True:
    print("READY", flush=True)

    header = tokens(sys.stdin.readline())
    payload = tokens(sys.stdin.read(int(header.get("len", 0))))

    if payload.get("processname") == "octane":
        open("/run/octane-fatal", "w").close()
        os.kill(os.getppid(), signal.SIGTERM)

    print("RESULT 2\nOK", end="", flush=True)
