# AI VoIP Engineer plugin

Two AI engineers for an AiPBX phone system. **Aster** is on duty and **Sage**
covers the relief window. They read the health check results, record
deduplicated notices, and answer questions on `/apps/ai-engineer`.

## Hooks used

- `admin_page` — `/plugins/ai-engineer` under the AI menu (settings, duty
  status, manual handoff, notices).
- `user_page` — `/apps/ai-engineer` for every signed-in user while the
  engineers are enabled (chat and notices).
- `worker` — every 5 minutes, reads `HealthService::checks()` and records a
  notice for every warn/fail result.
- `settings_validate` — checks names, model sources, hours.

## Tables

- `plg_ai_engineer_notices` — notices shown on the pages and e-mailed for
  warn/critical outside quiet hours.
- `plg_ai_engineer_turns` — one row per chat turn, claimed before the model
  runs and completed after it answers.

## Model sources

- `system` — the PBX Assistant model binding (`AiBindingService::resolve('assistant','chat')`).
- `cloud:<account-id>` — a Cloud AI account configured under AI → Cloud AI.

## Limits

Nothing on the top bar is changed. The plugin can only draw on its own admin
and user pages, so the notices panel and chat live on those pages.
