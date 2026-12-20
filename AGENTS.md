# AiPBX — Agent Instructions

## Repository Map

- `web/` — PHP 8.5 admin portal, REST/mobile API (`web/api/`), services (`web/src/`), Phinx migrations, PHPUnit (`web/tests/`), JS (`web/assets/js/`).
- `ai/` — Python 3.12 local/cloud AI voice agent (`ai/aipbx_ai/`), unit tests (`ai/tests/`).
- `chat/` — Go chat WebSocket/HTTP service (`chat/`).
- `signaling/` — Python HEP signaling capture daemon (`signaling/tests/`).
- `plugins/` — Built-in plugins including `plugins/pbx-mcp/` (MCP server).
- `conf/`, `scripts/`, `docs/` — Asterisk config templates, security/validation scripts, documentation.

## Branch & PR Rules

- Target `next` for all feature work, bug fixes, and contributor PRs. `main` is reserved for scheduled releases.
- Keep one topic per PR (enforced by `.github/workflows/pr-scope.yml`).
- Never merge external contributor PRs without a line-by-line security, concurrency, and test audit. Always report every fix back to the contributor.
- Use neutral example values (`example.com`, `Jane Doe`, `5550100`, RFC 5737 IPs) in docs, tests, and schemas.

## Architectural Coupling (Axiomatic Design)

- Keep module dependencies uncoupled (diagonal) or decoupled (lower-triangular). Never introduce circular imports or make foundational layers depend on higher-level features.
- Python AI layer order is enforced by `ai/tests/test_ai_layers.py` (`LAYERS` map). Any new module under `ai/aipbx_ai/` must declare its layer there.
- Keep `conversation.prompt_parts()` split cleanly between cacheable `system_text` (rules, tools, schemas) and per-call `user_text` (caller context, history).
- `web/src/services/ai/PbxToolRegistry.php` is the single source of truth for PBX AI tools; every tool must include valid `input_examples` matching its `parameters` schema.

## Build, Lint & Test Commands

Run the relevant subset before committing (mirrors `.github/workflows/web-ci.yml`):

```bash
# PHP syntax, translations, JS syntax & tests
find web -name '*.php' -not -path 'web/vendor/*' -print0 | xargs -0 -n1 php -l
php web/bin/lint_lang.php
python3 scripts/i18n.py check
find web/assets/js -name '*.js' -not -name '*.min.js' -print0 | xargs -0 -n1 node --check
node --test web/tests/js/*.test.mjs

# PHP static analysis & unit tests (requires test DB asterisk_test)
php -d memory_limit=2G web/vendor/bin/phpstan analyse -c web/phpstan.neon --no-progress
web/vendor/bin/phpunit -c web/phpunit.xml --no-coverage

# Python AI, signaling, and security/plugin scripts
PYTHONPATH=ai python3 -m unittest discover -v ai/tests
python3 -m unittest discover -v -s signaling/tests
python3 scripts/test_check_plugins.py
python3 scripts/check_plugins.py --no-php-lint

# Go chat service
(cd chat && test -z "$(gofmt -l .)" && go vet ./... && go test -race ./...)
```

## Workspace Skills

- PR review & hardening: `.agents/skills/aipbx-pr-review/SKILL.md`
- Release verification & promotion (`next` → `main`): `.agents/skills/aipbx-release/SKILL.md`
