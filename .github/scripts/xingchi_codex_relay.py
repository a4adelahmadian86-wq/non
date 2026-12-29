#!/usr/bin/env python3
"""Loopback-only Xingchi Responses API relay.

The real API key lives only in this process. Codex receives a dummy local
credential; this relay replaces it with the Xingchi key and forwards only
the two API paths Codex needs.
"""
import json
import os
from http.server import BaseHTTPRequestHandler, HTTPServer
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen

UPSTREAM = "https://api.xingchiapi.com"
API_KEY = os.environ.get("XINGCHI_API_KEY", "")
HOST = "127.0.0.1"
PORT = 8765
MAX_BODY = 32 * 1024 * 1024

if not API_KEY:
    raise SystemExit("XINGCHI_API_KEY is required")

class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.0"

    def log_message(self, _format, *_args):
        return

    def _reply(self, status, body, content_type="application/json"):
        self.send_response(status)
        self.send_header("Content-Type", content_type)
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Connection", "close")
        self.end_headers()
        try:
            self.wfile.write(body)
            self.wfile.flush()
        except (BrokenPipeError, ConnectionResetError):
            pass
        self.close_connection = True

    def do_GET(self):
        if self.path == "/health":
            self._reply(200, b'{"status":"ok"}')
            return
        if self.path != "/v1/models":
            self._reply(404, b'{"error":{"message":"Route not allowed"}}')
            return
        self._forward("GET")

    def do_POST(self):
        if self.path != "/v1/responses":
            self._reply(404, b'{"error":{"message":"Route not allowed"}}')
            return
        self._forward("POST")

    def _forward(self, method):
        try:
            length = int(self.headers.get("Content-Length", "0"))
        except ValueError:
            self._reply(400, b'{"error":{"message":"Invalid content length"}}')
            return
        if length < 0 or length > MAX_BODY:
            self._reply(413, b'{"error":{"message":"Request body too large"}}')
            return

        body = self.rfile.read(length) if length else None
        headers = {
            "Authorization": "Bearer " + API_KEY,
            "Accept": self.headers.get("Accept", "application/json"),
            "User-Agent": "FARAST-Codex-Cloud-Relay/1.0",
        }
        if method == "POST":
            headers["Content-Type"] = self.headers.get("Content-Type", "application/json")

        request = Request(UPSTREAM + self.path, data=body, headers=headers, method=method)
        try:
            try:
                upstream = urlopen(request, timeout=3600)
            except HTTPError as error:
                upstream = error

            status = getattr(upstream, "status", 502)
            content_type = upstream.headers.get("Content-Type", "application/json")
            self.send_response(status)
            self.send_header("Content-Type", content_type)
            for name in ("Cache-Control", "X-Request-Id", "Retry-After", "OpenAI-Processing-Ms"):
                value = upstream.headers.get(name)
                if value:
                    self.send_header(name, value)
            self.send_header("Connection", "close")
            self.end_headers()
            self.close_connection = True

            try:
                if "text/event-stream" in content_type.lower():
                    while True:
                        line = upstream.readline()
                        if not line:
                            break
                        self.wfile.write(line)
                        self.wfile.flush()
                else:
                    while True:
                        chunk = upstream.read(65536)
                        if not chunk:
                            break
                        self.wfile.write(chunk)
                        self.wfile.flush()
            except (BrokenPipeError, ConnectionResetError):
                pass
            finally:
                upstream.close()
        except (URLError, TimeoutError, OSError, ValueError):
            if not self.wfile.closed:
                try:
                    self._reply(502, b'{"error":{"message":"Xingchi upstream transport failed"}}')
                except (BrokenPipeError, ConnectionResetError):
                    pass

if __name__ == "__main__":
    HTTPServer((HOST, PORT), Handler).serve_forever()
