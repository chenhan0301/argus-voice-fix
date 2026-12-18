"""Regression and upstream-example tests, not a population accuracy estimate."""
import io
import json
import subprocess
import time
import unittest
import urllib.request
import urllib.error
import wave
from pathlib import Path

import numpy as np
from engine import AudioError, SpeakerEngine

HERE = Path(__file__).parent


def wav_bytes(samples: np.ndarray) -> bytes:
    data = io.BytesIO()
    with wave.open(data, 'wb') as wav:
        wav.setparams((1, 2, 16000, 0, 'NONE', 'not compressed'))
        wav.writeframes((samples * 16000).astype('<i2').tobytes())
    return data.getvalue()


class EngineTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        cls.engine = SpeakerEngine(Path('/service/models'))
        cls.vectors = {}
        for name in ('fangjun-sr-2', 'fangjun-test-sr-1', 'leijun-sr-2', 'leijun-test-sr-1'):
            cls.vectors[name] = np.array(cls.engine.extract((HERE / 'testdata' / (name + '.wav')).read_bytes())['embedding'])

    def test_same_speaker_independent_recordings(self) -> None:
        for name in ('fangjun', 'leijun'):
            self.assertGreater(float(self.vectors[name + '-sr-2'] @ self.vectors[name + '-test-sr-1']), 0.75)

    def test_different_speakers_are_rejected(self) -> None:
        for a, b in (('fangjun', 'leijun'), ('leijun', 'fangjun')):
            self.assertLess(float(self.vectors[a + '-sr-2'] @ self.vectors[b + '-test-sr-1']), 0.75)

    def test_non_audio_is_rejected_by_decoder(self) -> None:
        with self.assertRaisesRegex(AudioError, 'invalid_audio_format'):
            self.engine.extract(b'A' * 4096)

    def test_silence_is_rejected(self) -> None:
        with self.assertRaisesRegex(AudioError, 'silence_only'):
            self.engine.extract(wav_bytes(np.zeros(80000)))

    def test_pure_tones_do_not_count_as_speech(self) -> None:
        for hz in (150, 155):
            with self.assertRaisesRegex(AudioError, 'insufficient_speech'):
                self.engine.extract(wav_bytes(np.sin(np.arange(80000) * 2 * np.pi * hz / 16000)))

    def test_too_short_and_too_long(self) -> None:
        for seconds, code in ((1, 'audio_too_short'), (31, 'audio_too_long')):
            with self.assertRaisesRegex(AudioError, code):
                self.engine.extract(wav_bytes(np.zeros(seconds * 16000)))

    def test_clipping_is_rejected(self) -> None:
        with self.assertRaisesRegex(AudioError, 'audio_clipped'):
            self.engine.extract(wav_bytes(np.ones(80000) * 2.04))

    def test_truncated_wav_is_rejected(self) -> None:
        raw = (HERE / 'testdata/fangjun-sr-2.wav').read_bytes()
        with self.assertRaisesRegex(AudioError, 'invalid_audio_format'):
            self.engine.extract(raw[:-10000])

    def test_webm_is_decoded_instead_of_comparing_container_bytes(self) -> None:
        raw = (HERE / 'testdata/fangjun-sr-2.wav').read_bytes()
        encoded = subprocess.run(['ffmpeg', '-v', 'error', '-i', 'pipe:0', '-f', 'webm', '-c:a', 'libopus', 'pipe:1'], input=raw, capture_output=True, check=True).stdout
        actual = np.array(self.engine.extract(encoded)['embedding'])
        self.assertGreater(float(actual @ self.vectors['fangjun-sr-2']), 0.9)


class EndpointTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        import os, sys
        env = os.environ.copy()
        env['ARGUS_VOICE_SERVICE_TOKEN'] = 't' * 40
        cls.proc = subprocess.Popen([sys.executable, '/service/server.py'], env=env)
        for _ in range(100):
            try:
                urllib.request.urlopen('http://127.0.0.1:8091/health', timeout=1).close()
                break
            except OSError:
                time.sleep(0.1)
        else:
            cls.proc.terminate()
            raise RuntimeError('Service did not start')

    @classmethod
    def tearDownClass(cls) -> None:
        cls.proc.terminate()
        cls.proc.wait(timeout=5)

    def test_unauthenticated_request_is_refused(self) -> None:
        request = urllib.request.Request('http://127.0.0.1:8091/embedding', data=b'A' * 4096)
        with self.assertRaises(urllib.error.HTTPError) as error:
            urllib.request.urlopen(request)
        self.assertEqual(error.exception.code, 401)

    def test_invalid_audio_is_refused_over_http(self) -> None:
        request = urllib.request.Request('http://127.0.0.1:8091/embedding', data=b'A' * 4096, headers={'Authorization': 'Bearer ' + 't' * 40})
        with self.assertRaises(urllib.error.HTTPError) as error:
            urllib.request.urlopen(request)
        self.assertEqual(error.exception.code, 422)

    def test_real_audio_returns_versioned_model_embedding(self) -> None:
        request = urllib.request.Request('http://127.0.0.1:8091/embedding', data=(HERE / 'testdata/fangjun-sr-2.wav').read_bytes(), headers={'Authorization': 'Bearer ' + 't' * 40})
        with urllib.request.urlopen(request) as response:
            data = json.load(response)
        self.assertTrue(data['ok'])
        self.assertEqual(data['schema'], 2)
        self.assertEqual(len(data['embedding']), 192)


if __name__ == '__main__':
    unittest.main(verbosity=2)
