#!/usr/bin/env python3
"""Exercise native Composer IO on a genuine PTY (disposable CI fixture only)."""

import errno
import os
import pty
import select
import signal
import sys
import time

mode, writer = sys.argv[1:]
if mode not in ("manual", "cancel", "unattended"):
    raise SystemExit("Unknown qualification profile")

env = os.environ.copy()
env.pop("COMPOSER_NO_INTERACTION", None)
env.pop("SYMSVEL_PRODUCTION_HTTP_USER", None)
env["LC_ALL"] = "C"
args = ["composer", "run-script", "post-install-cmd", "--no-ansi"]
if mode == "unattended":
    args.append("--no-interaction")
pid, master = pty.fork()
if pid == 0:
    os.execvpe(args[0], args, env)

output = bytearray()
stage = 0
deadline = time.monotonic() + 180
try:
    while True:
        if time.monotonic() >= deadline:
            raise TimeoutError("Composer PTY qualification timed out")
        if not select.select([master], [], [], 0.25)[0]:
            continue
        try:
            data = os.read(master, 8192)
        except OSError as error:
            if error.errno == errno.EIO:
                break
            raise
        if not data:
            break
        output.extend(data)
        if stage == 0 and b"Select the PHP account" in output:
            if mode == "unattended":
                raise AssertionError("Composer --no-interaction emitted a prompt")
            os.write(master, b"m\n" if mode == "manual" else b"\n")
            stage = 1
        if mode == "manual" and stage == 1 and b"PHP account name:" in output:
            os.write(master, writer.encode("ascii") + b"\n")
            stage = 2
    _, status = os.waitpid(pid, 0)
    pid = None
    code = os.waitstatus_to_exitcode(status)
    if mode == "manual":
        assert stage == 2 and code == 0, (stage, code)
        assert b"PHP account confirmed: " + writer.encode("ascii") in output
    elif mode == "cancel":
        assert stage == 1 and code != 0, (stage, code)
        assert b"No valid PHP account was selected" in output
    else:
        assert stage == 0 and code == 0, (stage, code)
finally:
    if pid is not None:
        try:
            os.killpg(pid, signal.SIGKILL)
        except ProcessLookupError:
            pass
        os.waitpid(pid, 0)
    os.close(master)
    print(output.decode("utf-8", errors="replace"))
