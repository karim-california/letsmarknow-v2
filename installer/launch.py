#!/usr/bin/env python3
"""LetsMarkNow launcher for Linux/macOS.

Starts the browser in the dedicated LetsMarkNow profile and loads the
unpacked extension through Chrome's DevTools Protocol
(Extensions.loadUnpacked). Chrome 137+ ignores --load-extension in
branded Chrome and the DisableLoadExtensionCommandLineSwitch restore
flag is gone/ineffective by Chrome 146, so the extension is loaded
with --enable-unsafe-extension-debugging instead.

Transport note: the DevTools protocol only exposes
Extensions.loadUnpacked to clients connected with
--remote-debugging-pipe, so a fresh launch speaks NUL-terminated JSON
over inherited file descriptors 3 (browser reads) and 4 (browser
writes). We also pass --remote-debugging-port=0 so an already-running
dedicated profile can be reached over the DevTools WebSocket
(DevToolsActivePort file) on the next shortcut click.

This wrapper stays resident (hidden) while the browser runs: closing
the pipe would make Chrome exit. It logs to launch.log next to the
profile folder. Standard library only.
"""

import argparse
import base64
import hashlib
import json
import os
import select
import socket
import struct
import subprocess
import sys
import time
import urllib.request
from datetime import datetime

TIMEOUT = 20.0


def log(log_file, message):
    line = "%s %s" % (datetime.now().strftime("%Y-%m-%d %H:%M:%S"), message)
    try:
        os.makedirs(os.path.dirname(os.path.abspath(log_file)), exist_ok=True)
        with open(log_file, "a", encoding="utf-8") as fh:
            fh.write(line + "\n")
    except OSError:
        pass
    print(line, flush=True)


# ---------------------------------------------------------------- CDP pipe

class PipeCDP:
    """NUL-terminated JSON DevTools protocol over two file descriptors."""

    def __init__(self, read_fd, write_fd, log_file):
        self.read_fd = read_fd
        self.write_fd = write_fd
        self.log_file = log_file
        self.buffer = b""
        self.next_id = 0

    def send(self, method, params=None):
        self.next_id += 1
        msg_id = self.next_id
        payload = json.dumps(
            {"id": msg_id, "method": method, "params": params or {}}
        ).encode("utf-8") + b"\x00"
        view = memoryview(payload)
        while view:
            written = os.write(self.write_fd, view)
            view = view[written:]
        return msg_id

    def read_message(self, deadline):
        while b"\x00" not in self.buffer:
            remaining = deadline - time.monotonic()
            if remaining <= 0:
                raise TimeoutError("timed out waiting for browser reply")
            ready, _, _ = select.select([self.read_fd], [], [], remaining)
            if not ready:
                raise TimeoutError("timed out waiting for browser reply")
            chunk = os.read(self.read_fd, 65536)
            if not chunk:
                raise EOFError("browser closed the DevTools pipe")
            self.buffer += chunk
        raw, self.buffer = self.buffer.split(b"\x00", 1)
        return json.loads(raw.decode("utf-8"))

    def call(self, method, params=None, timeout=TIMEOUT):
        msg_id = self.send(method, params)
        deadline = time.monotonic() + timeout
        while True:
            message = self.read_message(deadline)
            if message.get("id") == msg_id:
                if "error" in message:
                    raise RuntimeError(
                        "%s failed: %s" % (method, json.dumps(message["error"]))
                    )
                return message.get("result") or {}
            # Events and other replies are ignored.

    def drain_until_exit(self, proc):
        """Keep reading events so the pipe never fills; return exit code."""
        os.set_blocking(self.read_fd, False)
        while proc.poll() is None:
            ready, _, _ = select.select([self.read_fd], [], [], 0.5)
            if ready:
                try:
                    if not os.read(self.read_fd, 65536):
                        break
                except OSError:
                    break
        return proc.wait()


# ------------------------------------------------------------- CDP websocket

class WebSocketCDP:
    """Minimal RFC 6455 client, enough for DevTools on 127.0.0.1."""

    def __init__(self, url, timeout=TIMEOUT):
        # url is ws://127.0.0.1:PORT/devtools/browser/<id>
        rest = url[len("ws://"):]
        host_port, _, path = rest.partition("/")
        host, _, port = host_port.partition(":")
        self.sock = socket.create_connection((host, int(port)), timeout=timeout)
        self.sock.settimeout(timeout)
        key = base64.b64encode(os.urandom(16)).decode("ascii")
        request = (
            "GET /%s HTTP/1.1\r\n"
            "Host: %s\r\n"
            "Upgrade: websocket\r\n"
            "Connection: Upgrade\r\n"
            "Sec-WebSocket-Key: %s\r\n"
            "Sec-WebSocket-Version: 13\r\n"
            "\r\n" % (path, host_port, key)
        )
        self.sock.sendall(request.encode("ascii"))
        response = b""
        while b"\r\n\r\n" not in response:
            chunk = self.sock.recv(4096)
            if not chunk:
                raise EOFError("websocket handshake closed")
            response += chunk
        head, _, self.buffer = response.partition(b"\r\n\r\n")
        if b" 101" not in head.split(b"\r\n", 1)[0]:
            raise RuntimeError("websocket handshake failed: %r" % head[:200])
        self.next_id = 0

    def _send_frame(self, opcode, payload):
        mask = os.urandom(4)
        header = bytearray([0x80 | opcode])
        length = len(payload)
        if length < 126:
            header.append(0x80 | length)
        elif length < 65536:
            header.append(0x80 | 126)
            header += struct.pack(">H", length)
        else:
            header.append(0x80 | 127)
            header += struct.pack(">Q", length)
        header += mask
        masked = bytes(b ^ mask[i % 4] for i, b in enumerate(payload))
        self.sock.sendall(bytes(header) + masked)

    def _recv_exact(self, count):
        while len(self.buffer) < count:
            chunk = self.sock.recv(65536)
            if not chunk:
                raise EOFError("websocket closed")
            self.buffer += chunk
        data, self.buffer = self.buffer[:count], self.buffer[count:]
        return data

    def _recv_message(self):
        payload = b""
        while True:
            first, second = self._recv_exact(2)
            fin = first & 0x80
            opcode = first & 0x0F
            length = second & 0x7F
            if length == 126:
                length = struct.unpack(">H", self._recv_exact(2))[0]
            elif length == 127:
                length = struct.unpack(">Q", self._recv_exact(8))[0]
            if second & 0x80:
                mask = self._recv_exact(4)
            else:
                mask = None
            data = self._recv_exact(length) if length else b""
            if mask:
                data = bytes(b ^ mask[i % 4] for i, b in enumerate(data))
            if opcode == 0x9:  # ping -> pong
                self._send_frame(0xA, data)
                continue
            if opcode == 0x8:
                raise EOFError("websocket closed by browser")
            payload += data
            if fin:
                return payload

    def call(self, method, params=None):
        self.next_id += 1
        msg_id = self.next_id
        self._send_frame(0x1, json.dumps(
            {"id": msg_id, "method": method, "params": params or {}}
        ).encode("utf-8"))
        while True:
            message = json.loads(self._recv_message().decode("utf-8"))
            if message.get("id") == msg_id:
                if "error" in message:
                    raise RuntimeError(
                        "%s failed: %s" % (method, json.dumps(message["error"]))
                    )
                return message.get("result") or {}

    def close(self):
        try:
            self._send_frame(0x8, b"")
        except OSError:
            pass
        self.sock.close()


# ------------------------------------------------------------------- helpers

def build_browser_args(args):
    return [
        args.browser_cmd,
        "--enable-unsafe-extension-debugging",
        "--remote-debugging-pipe",
        "--remote-debugging-port=0",
        # Kept for older browsers that still honour them; harmless on new.
        "--disable-features=DisableLoadExtensionCommandLineSwitch",
        "--load-extension=" + args.extension_dir,
        "--user-data-dir=" + args.profile_dir,
        "--no-first-run",
        "--no-default-browser-check",
        "about:blank",
    ]


def read_active_port(profile_dir):
    """Return (port, ws_path) from DevToolsActivePort, or None."""
    try:
        with open(os.path.join(profile_dir, "DevToolsActivePort"),
                  encoding="utf-8") as fh:
            lines = [line.strip() for line in fh if line.strip()]
        return int(lines[0]), lines[1]
    except (OSError, ValueError, IndexError):
        return None


def pid_alive(pid):
    try:
        os.kill(pid, 0)
    except (OSError, ProcessLookupError):
        return False
    return True


def try_existing_instance(args):
    """If the dedicated profile is already running, load + open tab there.

    Returns True when handled, False when a fresh launch is needed.
    """
    pid_file = os.path.join(os.path.dirname(os.path.abspath(args.profile_dir)),
                            "launch.pid")
    running = False
    try:
        with open(pid_file, encoding="utf-8") as fh:
            running = pid_alive(int(fh.read().strip()))
    except (OSError, ValueError):
        running = False

    active = read_active_port(args.profile_dir)
    if active:
        port, ws_path = active
        try:
            with urllib.request.urlopen(
                    "http://127.0.0.1:%d/json/version" % port, timeout=2) as resp:
                version = json.loads(resp.read().decode("utf-8"))
            ws_url = version.get("webSocketDebuggerUrl") or (
                "ws://127.0.0.1:%d%s" % (port, ws_path))
            log(args.log_file,
                "Existing instance on port %d: %s" % (port, version.get("Browser", "?")))
            cdp = WebSocketCDP(ws_url, timeout=5)
            try:
                try:
                    result = cdp.call("Extensions.loadUnpacked",
                                      {"path": os.path.abspath(args.extension_dir)})
                    log(args.log_file,
                        "Extensions.loadUnpacked (websocket) id=%s" % result.get("id"))
                except Exception as exc:  # pipe-only on some builds; tab still opens
                    log(args.log_file,
                        "loadUnpacked over websocket failed (%s); "
                        "extension should already be loaded in this profile" % exc)
                cdp.call("Target.createTarget", {"url": args.start_url})
                log(args.log_file, "Opened %s in existing instance" % args.start_url)
            finally:
                cdp.close()
            return True
        except Exception as exc:
            log(args.log_file, "Existing-instance check failed: %s" % exc)
            if running:
                # Wrapper alive but port unreachable: ask browser to open tab.
                subprocess.Popen(
                    [args.browser_cmd,
                     "--user-data-dir=" + args.profile_dir, args.start_url],
                    stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
                log(args.log_file, "Forwarded %s to running profile" % args.start_url)
                return True
            log(args.log_file, "Stale DevToolsActivePort; launching fresh")
            return False
    if running:
        subprocess.Popen(
            [args.browser_cmd, "--user-data-dir=" + args.profile_dir, args.start_url],
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        log(args.log_file, "Forwarded %s to running profile" % args.start_url)
        return True
    return False


def launch_fresh(args):
    os.makedirs(args.profile_dir, exist_ok=True)
    base_dir = os.path.dirname(os.path.abspath(args.profile_dir))
    pid_file = os.path.join(base_dir, "launch.pid")
    with open(pid_file, "w", encoding="utf-8") as fh:
        fh.write(str(os.getpid()))

    cmd_read, cmd_write = os.pipe()   # parent writes -> browser fd 3 reads
    rep_read, rep_write = os.pipe()   # browser fd 4 writes -> parent reads

    def preexec():
        os.dup2(cmd_read, 3)
        os.dup2(rep_write, 4)

    argv = build_browser_args(args)
    log(args.log_file, "Launching: %s" % " ".join(argv))
    try:
        # pass_fds must name the dup targets (3, 4): CPython closes
        # other fds after preexec_fn runs.
        proc = subprocess.Popen(
            argv, pass_fds=(3, 4), preexec_fn=preexec,
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    finally:
        os.close(cmd_read)
        os.close(rep_write)

    cdp = PipeCDP(rep_read, cmd_write, args.log_file)
    try:
        result = cdp.call("Extensions.loadUnpacked",
                          {"path": os.path.abspath(args.extension_dir)})
        ext_id = result.get("id")
        log(args.log_file, "Extensions.loadUnpacked (pipe) id=%s" % ext_id)
        if not ext_id:
            raise RuntimeError("loadUnpacked returned no extension id")
        cdp.call("Target.createTarget", {"url": args.start_url})
        log(args.log_file, "Opened %s" % args.start_url)
    except Exception as exc:
        log(args.log_file, "ERROR loading extension: %s" % exc)
        log(args.log_file,
            "Fallback: the browser window is open; if the extension is "
            "missing, send this log file to support.")
        # Still try to show something useful.
        try:
            cdp.call("Target.createTarget", {"url": args.start_url}, timeout=5)
        except Exception:
            pass
    exit_code = cdp.drain_until_exit(proc)
    log(args.log_file, "Browser exited with code %s" % exit_code)
    try:
        with open(pid_file, encoding="utf-8") as fh:
            if int(fh.read().strip()) == os.getpid():
                os.unlink(pid_file)
    except (OSError, ValueError):
        pass
    return 0


def main(argv=None):
    parser = argparse.ArgumentParser(description="LetsMarkNow launcher")
    parser.add_argument("--browser-cmd", required=True)
    parser.add_argument("--browser-name", default="chrome")
    parser.add_argument("--extension-dir", required=True)
    parser.add_argument("--profile-dir", required=True)
    parser.add_argument("--start-url", default="chrome://newtab")
    parser.add_argument("--log-file", required=True)
    args = parser.parse_args(argv)

    log(args.log_file, "LetsMarkNow launcher (CDP) browser=%s cmd=%s"
        % (args.browser_name, args.browser_cmd))
    if try_existing_instance(args):
        return 0
    return launch_fresh(args)


if __name__ == "__main__":
    sys.exit(main())
