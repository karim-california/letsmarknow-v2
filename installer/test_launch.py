#!/usr/bin/env python3
"""Tests for installer/launch.py (stdlib unittest, no browser needed).

Run: python3 -m unittest installer.test_launch  (from repo root)
 or: python3 installer/test_launch.py
"""

import base64
import hashlib
import json
import os
import socket
import struct
import subprocess
import sys
import tempfile
import threading
import unittest

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import launch  # noqa: E402

MOCK_BROWSER = r'''
import json, os, sys
# Record argv for assertions, then speak DevTools pipe protocol:
# read NUL-terminated JSON from fd 3, write replies to fd 4.
with open(os.environ["MOCK_ARGV_FILE"], "w") as fh:
    json.dump(sys.argv, fh)
buf = b""
while True:
    chunk = os.read(3, 65536)
    if not chunk:
        break
    buf += chunk
    while b"\x00" in buf:
        raw, buf = buf.split(b"\x00", 1)
        msg = json.loads(raw.decode())
        with open(os.environ["MOCK_MSG_FILE"], "a") as fh:
            fh.write(json.dumps(msg) + "\n")
        if msg["method"] == "Extensions.loadUnpacked":
            result = {"id": "pnfhjpjocddcolcnlginjoblglphhgpm"}
        elif msg["method"] == "Target.createTarget":
            result = {"targetId": "ABC123"}
        else:
            result = {}
        # An event first, to prove the client skips non-matching ids.
        os.write(4, json.dumps({"method": "Target.targetCreated",
                                "params": {}}).encode() + b"\x00")
        os.write(4, json.dumps({"id": msg["id"], "result": result}).encode() + b"\x00")
        if msg["method"] == "Target.createTarget":
            sys.exit(0)
'''


class PipeLaunchTest(unittest.TestCase):
    def test_fresh_launch_loads_unpacked_and_opens_newtab(self):
        with tempfile.TemporaryDirectory() as tmp:
            mock = os.path.join(tmp, "mock_browser.py")
            with open(mock, "w") as fh:
                fh.write(MOCK_BROWSER)
            argv_file = os.path.join(tmp, "argv.json")
            msg_file = os.path.join(tmp, "messages.jsonl")
            ext_dir = os.path.join(tmp, "extension")
            profile = os.path.join(tmp, "profile")
            log_file = os.path.join(tmp, "launch.log")
            os.makedirs(ext_dir)
            env = dict(os.environ, MOCK_ARGV_FILE=argv_file, MOCK_MSG_FILE=msg_file)
            # launch.py runs browser-cmd directly; use a wrapper script as cmd.
            wrapper = os.path.join(tmp, "mock-chrome")
            with open(wrapper, "w") as fh:
                fh.write("#!/bin/sh\nexec %s %s \"$@\"\n" % (sys.executable, mock))
            os.chmod(wrapper, 0o755)
            proc = subprocess.run(
                [sys.executable,
                 os.path.join(os.path.dirname(os.path.abspath(__file__)), "launch.py"),
                 "--browser-cmd", wrapper,
                 "--extension-dir", ext_dir,
                 "--profile-dir", profile,
                 "--start-url", "chrome://newtab",
                 "--log-file", log_file],
                env=env, capture_output=True, text=True, timeout=30)
            self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)

            with open(argv_file) as fh:
                argv = json.load(fh)
            self.assertIn("--enable-unsafe-extension-debugging", argv)
            self.assertIn("--remote-debugging-pipe", argv)
            self.assertIn("--remote-debugging-port=0", argv)
            self.assertIn("--load-extension=" + ext_dir, argv)
            self.assertIn("about:blank", argv)

            with open(msg_file) as fh:
                messages = [json.loads(line) for line in fh]
            self.assertEqual([m["method"] for m in messages],
                             ["Extensions.loadUnpacked", "Target.createTarget"])
            self.assertEqual(messages[0]["params"]["path"], os.path.abspath(ext_dir))
            self.assertEqual(messages[1]["params"]["url"], "chrome://newtab")

            with open(log_file) as fh:
                log_text = fh.read()
            self.assertIn("Extensions.loadUnpacked (pipe) id=pnfhjpjocddcolcnlginjoblglphhgpm",
                          log_text)
            self.assertIn("Browser exited with code 0", log_text)


class WebSocketClientTest(unittest.TestCase):
    def test_ws_call_against_mock_server(self):
        server = socket.socket()
        server.bind(("127.0.0.1", 0))
        server.listen(1)
        port = server.getsockname()[1]
        received = []

        def serve():
            conn, _ = server.accept()
            data = b""
            while b"\r\n\r\n" not in data:
                data += conn.recv(4096)
            key = [line.split(": ", 1)[1] for line in data.decode().split("\r\n")
                   if line.lower().startswith("sec-websocket-key:")][0]
            accept = base64.b64encode(hashlib.sha1(
                (key + "258EAFA5-E914-47DA-95CA-C5AB0DC85B11").encode()).digest()
            ).decode()
            conn.sendall(("HTTP/1.1 101 Switching Protocols\r\n"
                          "Upgrade: websocket\r\nConnection: Upgrade\r\n"
                          "Sec-WebSocket-Accept: %s\r\n\r\n" % accept).encode())
            # Read one masked client frame.
            head = conn.recv(2)
            length = head[1] & 0x7F
            if length == 126:
                length = struct.unpack(">H", conn.recv(2))[0]
            mask = conn.recv(4)
            payload = b""
            while len(payload) < length:
                payload += conn.recv(length - len(payload))
            payload = bytes(b ^ mask[i % 4] for i, b in enumerate(payload))
            received.append(json.loads(payload.decode()))
            reply = json.dumps({"id": received[0]["id"],
                                "result": {"id": "abc"}}).encode()
            conn.sendall(bytes([0x81, len(reply)]) + reply)
            conn.close()
            server.close()

        thread = threading.Thread(target=serve, daemon=True)
        thread.start()
        cdp = launch.WebSocketCDP(
            "ws://127.0.0.1:%d/devtools/browser/x" % port, timeout=5)
        result = cdp.call("Extensions.loadUnpacked", {"path": "/tmp/ext"})
        self.assertEqual(result, {"id": "abc"})
        self.assertEqual(received[0]["method"], "Extensions.loadUnpacked")
        self.assertEqual(received[0]["params"], {"path": "/tmp/ext"})
        cdp.close()
        thread.join(timeout=5)


if __name__ == "__main__":
    unittest.main()
