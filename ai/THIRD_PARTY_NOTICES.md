# Third-Party Notices (`ai/`)

AiPBX is licensed under the MIT License (see [`../LICENSE`](../LICENSE)).
The Local AI runtime (`ai/aipbx_ai/`) incorporates or adapts code and references
from third-party open-source projects whose original licenses remain in effect
for their respective portions.

## EMA Lightning (Apache License 2.0)

- **Upstream project:** [canberk7/ema-lightning](https://github.com/canberk7/ema-lightning) by Canberk
- **Model weights:** [canberkkkkkk/ema-lightning](https://huggingface.co/canberkkkkkk/ema-lightning)
  at revision `7a6ba1ad216bb2f1da9863f80ac8770a6a807632`
  - `ema.pt` SHA-256: `95aec03dafbe0e1d69bca774ab597c779464729a14bc99bfcb52480090c7dfe6`
  - `decoder.pt` SHA-256: `9595819b173f411340f63d11332695121a97f8bf1f6d8b6fef0b21cf99c7ad67`
- **License:** Apache License, Version 2.0 — full text in [`LICENSE-APACHE-2.0`](LICENSE-APACHE-2.0)
- **Usage & modifications:**
  - `ai/aipbx_ai/ema_engine.py` adapts the text frontend, chunker, duration
    planning, noise generation, and 48 kHz resampling logic from `ema-lightning`
    to run on NumPy and ONNX Runtime without PyTorch.
  - The ONNX export published under GitHub release
    [`models-ema-lightning-1`](https://github.com/mahirgul/AiPBX/releases/tag/models-ema-lightning-1)
    contains unmodified weights converted from PyTorch `.pt` to `.onnx` format,
    distributed alongside `LICENSE`, `NOTICE`, and `SHA256SUMS`.

## turkish-neural-tts (Apache License 2.0)

- **Upstream project:** [sewox/turkish-neural-tts](https://github.com/sewox/turkish-neural-tts)
  at commit `888f5b6dee48da062505302e3bf52bfc2d8727dd`
- **License:** Apache License, Version 2.0 — full text in [`LICENSE-APACHE-2.0`](LICENSE-APACHE-2.0)
- **Usage & modifications:**
  - `export/ema_to_onnx.py` was used to export the EMA Lightning checkpoints to
    ONNX for `models-ema-lightning-1`.
  - Its frame `timeline()` calculation is ported to NumPy in
    `ai/aipbx_ai/ema_engine.py`.

## Kokoro-82M & kokoro-onnx (Apache License 2.0 / MIT)

- **Upstream projects:**
  - [hexgrad/kokoro](https://github.com/hexgrad/kokoro) / [hexgrad/Kokoro-82M](https://huggingface.co/hexgrad/Kokoro-82M) (Apache License 2.0)
  - [thewh1teagle/kokoro-onnx](https://github.com/thewh1teagle/kokoro-onnx) (MIT License)
- **Usage:** `ai/aipbx_ai/engines/kokoro.py` implements compatible ONNX input
  packing, style-vector indexing, and sentence chunking for
  `onnx-community/Kokoro-82M-v1.0-ONNX` (downloaded on demand by the server
  administrator from Hugging Face).

## tiny-voca & tiny-voca-de (Apache License 2.0)

- **Upstream projects:**
  - [marselnenaj/tiny-voca-de](https://github.com/marselnenaj/tiny-voca-de) (`v0.2.0`) by marselnenaj
  - [n4ze3m/tiny-voca](https://github.com/n4ze3m/tiny-voca) by Muhammed Nazeem
- **Model weights:** Release [`v0.2.0`](https://github.com/marselnenaj/tiny-voca-de/releases/tag/v0.2.0)
  (downloaded on demand by the server administrator from GitHub Releases)
  - `tiny-voca-de.onnx` SHA-256: `6cf45a6f7add6724c74e95f1fe7d1fd4980a0cd4ee13277006d27ea53293fd7d`
  - `tiny-voca-de.json` SHA-256: `fedd2fc9f426306291bbed055a269d82cf8f75a760de42603c7174909e5e4d59`
- **License:** Apache License, Version 2.0 — full text in [`LICENSE-APACHE-2.0`](LICENSE-APACHE-2.0)
- **Usage & modifications:**
  - `ai/aipbx_ai/engines/tiny_voca_de/` bundles the German number normalizer,
    Denglisch respelling dictionary, expressive style/vocalization tables, and
    symbol inventory from `tiny-voca-de v0.2.0`.
  - `ai/aipbx_ai/engines/tiny_voca.py` adapts the German rev-3 frontend and

## TinyASR (GNU General Public License v3.0 or later — Separate Process)

- **Upstream projects:**
  - [dkaraush/tinyasr](https://github.com/dkaraush/tinyasr) (commit `39021c5372df3d311c9968583c60331e03ab097b`)
  - [TelegramMessenger/TinyASR](https://huggingface.co/TelegramMessenger/TinyASR)
    at revision `7a22af6ecb5b28aab96afb92be6b528b079a4d7d`
- **Standalone wrapper & prebuilt binary:**
  [mahirgul/AiPBX-tinyasr](https://github.com/mahirgul/AiPBX-tinyasr) (`v0.1.0`,
  `/usr/local/bin/aipbx-tinyasr`)
- **License:** GNU General Public License, Version 3.0 or later (`GPL-3.0-or-later`);
  Silero VAD (`models/silero_vad.onnx.gz`) is licensed under MIT.
- **Process isolation:** AiPBX core (MIT) never statically or dynamically links
  against TinyASR. `ai/aipbx_ai/tinyasr_backend.py` invokes the standalone
  `/usr/local/bin/aipbx-tinyasr` executable as a separate OS process communicating
  solely over stdin/stdout NDJSON (the same isolation boundary used for `espeak-ng`).
  Model weights (`.tzf.gz`, `silero_vad.onnx.gz`, `tinypar.tpar.gz`) are downloaded
  on demand by the server administrator from Hugging Face after accepting the
  GPL-3.0-or-later license, and verified by SHA-256 before decompression and load.
    ONNX Runtime inference loop to run on NumPy, ONNX Runtime, and out-of-process
    `espeak-ng` without PyTorch or Node.js.

## Piper (MIT License)

- **Upstream project:** [rhasspy/piper](https://github.com/rhasspy/piper) (MIT License)
- **Usage:** `ai/aipbx_ai/engines/piper.py` implements compatible IPA phoneme-to-ID
  conversion and clause chunking for `rhasspy/piper-voices` (downloaded on
  demand from Hugging Face; individual voice licenses are displayed in the UI
  and enforced in `ai/aipbx_ai/models.py`).
