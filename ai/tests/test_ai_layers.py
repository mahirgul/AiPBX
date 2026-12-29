"""Layer and cycle guard for the Python AI service (see AGENTS.md, "Architectural Coupling")."""

import ast
import pathlib
import unittest

AI_PKG = pathlib.Path(__file__).resolve().parents[1] / "aipbx_ai"

# Strictly layered dependency map across the entire aipbx_ai package (including engines/**):
# a module may only import modules at a strictly lower layer.
LAYERS = {
    "audio_dsp": 0,
    "providers": 0,
    "langs": 0,
    "calllog": 0,
    "call_media": 0,
    "ws_reader": 0,
    "pbx_tools": 0,
    "farewell": 0,
    "intents": 0,
    "device": 0,
    "fsutil": 0,
    "hf": 0,
    "sysinfo": 0,
    "textnorm": 0,
    "credential_broker": 0,
    "net": 0,
    "engines.pinyin": 0,
    "engines.tiny_voca_de.expressive_de": 0,
    "engines.tiny_voca_de.respell_de": 0,
    "engines.tiny_voca_de.spell_de": 0,
    "wav": 1,
    "secret_refs": 1,
    "call_session": 1,
    "ema_engine": 1,
    "onnx_models": 1,
    "deepgram_stream": 1,
    "ari": 1,
    "engines.piper": 1,
    "cloud_llm": 2,
    "ema": 2,
    "piper_backend": 2,
    "shared_voice_backend": 2,
    "engines.kokoro": 2,
    "engines.tiny_voca": 2,
    "cloud_stt": 3,
    "conversation": 3,
    "call_text": 3,
    "gateway": 3,
    "kokoro_backend": 3,
    "tiny_voca_backend": 3,
    "tinyasr_backend": 3,
    "cloud_tts": 4,
    "models": 4,
    "custom": 5,
    "voice_requests": 5,
    "call_turn": 6,
    "realtime": 6,
    "call_registry": 6,
    "outbound_navigator": 6,
    "call_tools": 7,
    "calls": 8,
    "audiosocket": 9,
    "server": 9,
    "__main__": 10,
}


def _module_imports() -> dict[str, set[str]]:
    modules: dict[str, pathlib.Path] = {}
    for p in AI_PKG.rglob("*.py"):
        if "__pycache__" in p.parts or p.stem == "__init__":
            continue
        rel = p.relative_to(AI_PKG).with_suffix("")
        modules[".".join(rel.parts)] = p
    mod_names = set(modules)
    graph: dict[str, set[str]] = {}
    for name, path in sorted(modules.items()):
        tree = ast.parse(path.read_text(encoding="utf-8"), filename=str(path))
        pkg_parts = name.split(".")[:-1]
        deps: set[str] = set()
        for node in ast.walk(tree):
            if isinstance(node, ast.ImportFrom) and node.level >= 1:
                up = node.level - 1
                base = pkg_parts[: len(pkg_parts) - up] if up <= len(pkg_parts) else []
                if node.module:
                    target = ".".join(base + node.module.split("."))
                    if target in mod_names:
                        deps.add(target)
                    for alias in node.names:
                        sub = f"{target}.{alias.name}"
                        if sub in mod_names:
                            deps.add(sub)
                else:
                    for alias in node.names:
                        sub = ".".join(base + [alias.name])
                        if sub in mod_names:
                            deps.add(sub)
            elif isinstance(node, ast.ImportFrom) and node.module and (
                node.module == "aipbx_ai" or node.module.startswith("aipbx_ai.")
            ):
                target = node.module[len("aipbx_ai.") :] if node.module.startswith("aipbx_ai.") else ""
                if target in mod_names:
                    deps.add(target)
                for alias in node.names:
                    sub = f"{target}.{alias.name}" if target else alias.name
                    if sub in mod_names:
                        deps.add(sub)
            elif isinstance(node, ast.Import):
                for alias in node.names:
                    if alias.name.startswith("aipbx_ai."):
                        target = alias.name[len("aipbx_ai.") :]
                        if target in mod_names:
                            deps.add(target)
        deps.discard(name)
        graph[name] = deps
    return graph


class AiLayersTests(unittest.TestCase):
    def test_no_import_cycles(self) -> None:
        graph = _module_imports()
        state: dict[str, int] = {}  # 0=unvisited, 1=visiting, 2=done

        def visit(node: str, trail: list[str]) -> None:
            st = state.get(node, 0)
            if st == 2:
                return
            if st == 1:
                cycle = trail[trail.index(node) :] + [node]
                self.fail("Circular import in aipbx_ai: " + " -> ".join(cycle))
            state[node] = 1
            trail.append(node)
            for dep in sorted(graph.get(node, ())):
                visit(dep, trail)
            trail.pop()
            state[node] = 2

        for mod in sorted(graph):
            visit(mod, [])

    def test_call_and_provider_layers_are_lower_triangular(self) -> None:
        graph = _module_imports()
        for mod, deps in sorted(graph.items()):
            self.assertIn(mod, LAYERS, f"New module {mod}.py must declare its architectural layer in test_ai_layers.py")
            mod_layer = LAYERS[mod]
            for dep in sorted(deps):
                self.assertIn(dep, LAYERS)
                self.assertLess(
                    LAYERS[dep],
                    mod_layer,
                    f"{mod} (layer {mod_layer}) imports {dep} (layer {LAYERS[dep]}) — violates lower-triangular layering",
                )


if __name__ == "__main__":
    unittest.main()
