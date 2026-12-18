"""Offline speaker embeddings; no downloads, remote audio, or identity database."""
import hashlib
import io
import subprocess
import wave
from pathlib import Path

import numpy as np
import sherpa_onnx

MODEL_SHA = '53cab20ba8f2eb2f6e2d89ecc18e88ef3222169b61b4419cbc13666744a4574b'
VAD_SHA = '9e2449e1087496d8d4caba907f23e0bd3f78d91fa552479bb9c23ac09cbb1fd6'
MODEL_ID = 'campplus-zh-en-16k:' + MODEL_SHA
DIM = 192
MAX_BYTES = 8 * 1024 * 1024


class AudioError(ValueError):
    """A safe, public input rejection."""

    def __init__(self, code: str):
        super().__init__(code)
        self.code = code


def decode_audio(raw: bytes) -> np.ndarray:
    """Decode bounded audio, never interpreting bytes as an identity vector."""
    if not 256 <= len(raw) <= MAX_BYTES:
        raise AudioError('invalid_audio_format')
    try:
        with wave.open(io.BytesIO(raw), 'rb') as wav:
            if (wav.getnchannels(), wav.getsampwidth(), wav.getframerate(), wav.getcomptype()) == (1, 2, 16000, 'NONE'):
                frames = wav.getnframes()
                if frames > 16000 * 30:
                    raise AudioError('audio_too_long')
                pcm = wav.readframes(frames)
                if len(pcm) != frames * 2:
                    raise AudioError('invalid_audio_format')
                return np.frombuffer(pcm, dtype='<i2').astype(np.float32) / 32768.0
    except (wave.Error, EOFError):
        pass
    # Only the input/output pipe protocol is enabled: no files or network URLs.
    try:
        proc = subprocess.run([
            'ffmpeg', '-hide_banner', '-loglevel', 'error', '-nostdin',
            '-protocol_whitelist', 'pipe', '-i', 'pipe:0', '-vn',
            '-t', '31', '-ac', '1', '-ar', '16000', '-f', 's16le', 'pipe:1',
        ], input=raw, capture_output=True, timeout=10, check=False)
    except (subprocess.TimeoutExpired, FileNotFoundError):
        raise AudioError('audio_decode_unavailable') from None
    if proc.returncode or not proc.stdout or len(proc.stdout) % 2:
        raise AudioError('invalid_audio_format')
    if len(proc.stdout) > 16000 * 30 * 2:
        raise AudioError('audio_too_long')
    return np.frombuffer(proc.stdout, dtype='<i2').astype(np.float32) / 32768.0


class SpeakerEngine:
    """Verified CAM++ model with neural voice activity detection."""

    def __init__(self, models: Path):
        for filename, expected in (('campplus.onnx', MODEL_SHA), ('silero_vad.onnx', VAD_SHA)):
            if hashlib.sha256((models / filename).read_bytes()).hexdigest() != expected:
                raise RuntimeError('Model checksum mismatch: ' + filename)
        config = sherpa_onnx.SpeakerEmbeddingExtractorConfig(
            model=str(models / 'campplus.onnx'), num_threads=2, provider='cpu', debug=False,
        )
        if not config.validate():
            raise RuntimeError('Invalid speaker extractor configuration')
        self.extractor = sherpa_onnx.SpeakerEmbeddingExtractor(config)
        if self.extractor.dim != DIM:
            raise RuntimeError('Unexpected embedding dimensions')
        self.vad_config = sherpa_onnx.VadModelConfig()
        self.vad_config.silero_vad.model = str(models / 'silero_vad.onnx')
        self.vad_config.silero_vad.threshold = 0.5
        self.vad_config.silero_vad.min_speech_duration = 0.25
        self.vad_config.silero_vad.min_silence_duration = 0.3
        self.vad_config.sample_rate = 16000
        self.vad_config.num_threads = 1

    def extract(self, raw: bytes) -> dict:
        """Return one versioned, normalized embedding or reject the recording."""
        samples = decode_audio(raw)
        if not np.isfinite(samples).all():
            raise AudioError('invalid_audio_format')
        if len(samples) < 3 * 16000:
            raise AudioError('audio_too_short')
        rms = float(np.sqrt(np.mean(samples ** 2)))
        if rms < 0.008:
            raise AudioError('silence_only')
        if float(np.mean(np.abs(samples) > 0.99)) > 0.02:
            raise AudioError('audio_clipped')
        vad = sherpa_onnx.VoiceActivityDetector(self.vad_config, buffer_size_in_seconds=32)
        speech = []
        step = self.vad_config.silero_vad.window_size
        for offset in range(0, len(samples), step):
            vad.accept_waveform(samples[offset:offset + step])
            while not vad.empty():
                speech.extend(vad.front.samples)
                vad.pop()
        vad.flush()
        while not vad.empty():
            speech.extend(vad.front.samples)
            vad.pop()
        duration = len(speech) / 16000
        if duration < 2.0:
            raise AudioError('insufficient_speech')
        stream = self.extractor.create_stream()
        stream.accept_waveform(sample_rate=16000, waveform=np.asarray(speech, dtype=np.float32))
        stream.input_finished()
        if not self.extractor.is_ready(stream):
            raise AudioError('insufficient_speech')
        embedding = np.asarray(self.extractor.compute(stream), dtype=np.float64)
        norm = float(np.linalg.norm(embedding))
        if embedding.shape != (DIM,) or not np.isfinite(embedding).all() or norm < 1e-10:
            raise RuntimeError('Invalid model output')
        return {'ok': True, 'schema': 2, 'model_id': MODEL_ID,
                'embedding': (embedding / norm).tolist(),
                'duration_sec': round(duration, 3), 'total_duration_sec': round(len(samples) / 16000, 3)}
