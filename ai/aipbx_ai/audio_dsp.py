"""Pure Layer-0 audio DSP helpers (bounded polyphase + linear resampler).

Kept strictly independent of TTS engines so both wav.py (Layer 0) and
cloud_tts.py (Layer 4) can resample audio without coupling to local Piper TTS.
"""
import functools
from math import gcd

try:
    import numpy as np
except ImportError:  # pragma: no cover
    np = None

# Cap polyphase filter expansion so hostile/prime WAV sample rates (e.g.
# 100_000_007 Hz -> gcd 1 with 8000) can never allocate multi-GB sinc tables,
# while standard telephony conversions (22050->8000 = 441, 44100->8000 = 882)
# keep full Kaiser-sinc anti-aliased polyphase resampling.
MAX_RESAMPLE_FACTOR = 1024


@functools.lru_cache(maxsize=32)
def _polyphase(up: int, down: int, zero_crossings: int = 32, rolloff: float = 0.9, beta: float = 8.6):
    """Kaiser-windowed sinc low-pass for up/down, split into `up` phases (LRU-bounded)."""
    width = max(up, down)
    half = zero_crossings * width
    n = np.arange(-half, half + 1, dtype=np.float64)
    cutoff = rolloff * 0.5 / width  # cycles per sample at rate*up
    h = 2 * cutoff * np.sinc(2 * cutoff * n) * np.kaiser(2 * half + 1, beta)
    h *= up / h.sum()  # each phase sums to ~1: DC kept
    taps = -(-len(h) // up)
    h = np.concatenate([h, np.zeros(taps * up - len(h))])
    # phases[p, k] = h[p + k*up]
    return h.reshape(taps, up).T.astype(np.float32).copy(), half


def _linear_resample(x, from_rate: int, to_rate: int):
    n_out = max(1, -(-len(x) * to_rate // from_rate))
    if len(x) == 1 or n_out == 1:
        return np.full(n_out, x[0], dtype=np.float32)
    pos = np.linspace(0.0, len(x) - 1, n_out, dtype=np.float64)
    return np.interp(pos, np.arange(len(x), dtype=np.float64), x).astype(np.float32)


def resample(audio, from_rate: int, to_rate: int, block: int = 8192):
    """Rational resampling (upsample by L, low-pass, downsample by M) in numpy.

    Falls back to bounded linear interpolation when the reduced rational factor
    exceeds MAX_RESAMPLE_FACTOR so non-standard/prime sample rates never cause
    memory exhaustion.
    """
    if np is None:
        raise RuntimeError("numpy is needed to resample")
    x = np.asarray(audio, dtype=np.float32).reshape(-1)
    from_rate, to_rate = int(from_rate), int(to_rate)
    if from_rate <= 0 or to_rate <= 0:
        raise ValueError("sample rates must be positive")
    if from_rate == to_rate or not len(x):
        return x.copy()
    g = gcd(from_rate, to_rate)
    up, down = to_rate // g, from_rate // g
    if max(up, down) > MAX_RESAMPLE_FACTOR:
        return _linear_resample(x, from_rate, to_rate)
    phases, delay = _polyphase(up, down)
    taps = phases.shape[1]
    n_out = -(-len(x) * up // down)
    xp = np.concatenate([np.zeros(taps, np.float32), x, np.zeros(taps + 1, np.float32)])
    k = np.arange(taps)
    out = np.empty(n_out, np.float32)
    for start in range(0, n_out, block):
        t = np.arange(start, min(n_out, start + block), dtype=np.int64) * down + delay
        idx = (t // up)[:, None] - k[None, :] + taps
        np.clip(idx, 0, len(xp) - 1, out=idx)
        out[start:start + len(t)] = np.einsum("nk,nk->n", phases[t % up], xp[idx])
    return out
