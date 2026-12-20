"""Restricted local resolver: runs as portal user, exposes only issued one-use tickets."""
import json
import os
import socketserver
import subprocess
import threading

# Separate pools prevent re-entrant deadlocks when knowledge_app lookups call back into the
# gateway to resolve an embedding ticket while all lookup slots are busy.
CRED_SLOTS = threading.BoundedSemaphore(16)
LOOKUP_SLOTS = threading.BoundedSemaphore(8)


def _slots_for(request: bytes) -> threading.BoundedSemaphore | None:
    try:
        data = json.loads(request.decode('utf-8'))
    except (UnicodeDecodeError, ValueError):
        return None
    if not isinstance(data, dict):
        return None
    if 'knowledge_app' in data or 'db_app' in data:
        return LOOKUP_SLOTS
    return CRED_SLOTS


class Handler(socketserver.StreamRequestHandler):
    def handle(self):
        try:
            self.connection.settimeout(5)
            request = self.rfile.readline(4097)
            if len(request) > 4096 or not request.endswith(b'\n'):
                return
        except OSError:
            return
        slots = _slots_for(request)
        if slots is None or not slots.acquire(blocking=False):
            return
        try:
            result = subprocess.run(['/usr/bin/php', '/opt/aipbx/web/bin/ai_gateway_resolve.php'],
                                    input=request, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                                    timeout=12, check=False)
            if result.returncode == 0 and len(result.stdout) <= 65536:
                self.wfile.write(result.stdout)
        except (OSError, subprocess.TimeoutExpired):
            pass
        finally:
            slots.release()


class Server(socketserver.ThreadingMixIn, socketserver.UnixStreamServer):
    daemon_threads = True
    request_queue_size = 32


def main():
    path = '/run/aipbx-ai-resolver/resolve.sock'
    if os.path.exists(path):
        os.unlink(path)
    with Server(path, Handler) as server:
        os.chmod(path, 0o660)
        server.serve_forever()


if __name__ == '__main__':
    main()
