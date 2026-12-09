"""Threaded byte-capture peer for PHP's real HTTP/TLS transport tests."""
import base64
import gzip
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
from pathlib import Path
import ssl
import sys
import threading
import time

config = json.loads(Path(sys.argv[1]).read_text())
lock = threading.Lock()
counts = {}


class Handler(BaseHTTPRequestHandler):
    def setup(self):
        time.sleep(config.get('tls_delay', 0))
        super().setup()

    def log_message(self, *args):
        pass

    def do_POST(self):
        raw = self.rfile.read(int(self.headers['Content-Length']))
        body = gzip.decompress(raw) if self.headers.get('Content-Encoding') == 'gzip' else raw
        signal = 'sbom' if '/sbom/' in self.path else 'findings'
        with lock:
            number = counts.get(signal, 0)
            counts[signal] = number + 1
            with open(config['capture'], 'a') as capture:
                capture.write(json.dumps({'path': self.path, 'headers': dict(self.headers), 'body': base64.b64encode(body).decode(), 'at': time.monotonic()}) + '\n')
            sequence = config.get(signal, [{}])
            response = sequence[min(number, len(sequence) - 1)] or {}
        time.sleep(response.get('delay_headers', 0))
        if response.get('disconnect'):
            self.connection.close()
            return
        content = base64.b64decode(response.get('body', ''))
        if 'repeat' in response:
            content = b'x' * response['repeat']
        if response.get('gzip'):
            content = gzip.compress(content)
        self.send_response(response.get('status', 200))
        self.send_header('Content-Type', response.get('content_type', 'application/x-protobuf'))
        self.send_header('Content-Length', str(len(content)))
        if response.get('gzip'):
            self.send_header('Content-Encoding', 'gzip')
        if 'retry_after' in response:
            self.send_header('Retry-After', response['retry_after'])
        if 'location' in response:
            self.send_header('Location', response['location'])
        self.end_headers()
        try:
            if response.get('trickle'):
                for byte in content:
                    self.wfile.write(bytes([byte]))
                    self.wfile.flush()
                    time.sleep(response['trickle'])
            else:
                self.wfile.write(content)
        except (BrokenPipeError, ConnectionResetError, ssl.SSLError):
            pass


server = ThreadingHTTPServer(('127.0.0.1', 0), Handler)
server.daemon_threads = True
if config.get('tls'):
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(config['tls']['cert'], config['tls']['key'])
    if config['tls'].get('ca'):
        context.load_verify_locations(config['tls']['ca'])
        context.verify_mode = ssl.CERT_REQUIRED
    server.socket = context.wrap_socket(server.socket, server_side=True, do_handshake_on_connect=False)
print(server.server_port, flush=True)
server.serve_forever()
