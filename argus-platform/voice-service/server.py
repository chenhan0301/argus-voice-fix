"""Private Docker-network endpoint. Does not persist request audio."""
import hmac
import json
import os
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

from engine import AudioError, MAX_BYTES, MODEL_ID, SpeakerEngine


def serve() -> None:
    """Load pinned local models before accepting any requests."""
    token = os.environ.get('ARGUS_VOICE_SERVICE_TOKEN', '')
    if len(token) < 32:
        raise RuntimeError('ARGUS_VOICE_SERVICE_TOKEN must have at least 32 characters')
    engine = SpeakerEngine(Path(__file__).parent / 'models')
    lock = threading.BoundedSemaphore(1)

    class Handler(BaseHTTPRequestHandler):
        def log_message(self, format: str, *args: object) -> None:
            return  # No audio, token, or identity information in access logs.

        def respond(self, status: int, data: dict) -> None:
            body = json.dumps(data, allow_nan=False).encode()
            self.send_response(status)
            self.send_header('Content-Type', 'application/json')
            self.send_header('Content-Length', str(len(body)))
            self.end_headers()
            self.wfile.write(body)

        def do_GET(self) -> None:
            self.respond(200 if self.path == '/health' else 404,
                         {'ok': self.path == '/health', 'model_id': MODEL_ID})

        def do_POST(self) -> None:
            self.connection.settimeout(15)
            if self.path != '/embedding':
                self.respond(404, {'ok': False})
                return
            if not hmac.compare_digest(self.headers.get('Authorization', ''), 'Bearer ' + token):
                self.respond(401, {'ok': False})
                return
            size = self.headers.get('Content-Length', '')
            if not size.isdecimal() or not 256 <= int(size) <= MAX_BYTES or self.headers.get('Transfer-Encoding'):
                self.respond(413, {'ok': False, 'error_code': 'invalid_audio_format'})
                return
            if not lock.acquire(blocking=False):
                self.respond(503, {'ok': False, 'error_code': 'voice_service_busy'})
                return
            try:
                raw = self.rfile.read(int(size))
                if len(raw) != int(size):
                    raise AudioError('invalid_audio_format')
                self.respond(200, engine.extract(raw))
            except AudioError as exc:
                self.respond(422, {'ok': False, 'error_code': exc.code})
            except Exception:
                self.respond(503, {'ok': False, 'error_code': 'voice_service_unavailable'})
            finally:
                lock.release()

    ThreadingHTTPServer(('0.0.0.0', 8091), Handler).serve_forever()


if __name__ == '__main__':
    serve()
