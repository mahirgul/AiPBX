# Roadmap

Live roadmap, active tasks, and research ideas across all AiPBX repositories (`AiPBX`, `AiPBX-plugins`, `AiPBX-Android`, `AiPBX-ios`) are tracked on the **[AiPBX Roadmap GitHub Project](https://github.com/users/mahirgul/projects/1)**.

- **Feature requests & discussion:** [GitHub Issues](https://github.com/mahirgul/AiPBX/issues)
- **Delivered release history:** [CHANGELOG.md](../CHANGELOG.md)
- **Code simplification & modularization:** [code-simplification.md](code-simplification.md)
- **Historical wave design notes (Waves 1–3, items #1–#15):** [roadmap-archive.md](roadmap-archive.md)

## Release Policy
- **Weekly cadence (`next` → `main`):** Development stays on `next` all week (pushed to GitHub for backup & CI without affecting `main`); every **Friday at 20:00**, after testing and stabilization, `next` is merged into `main` and released.
- Prioritize stability, upgrade-path safety (`scripts/test_upgrade_path.sh`), and UI simplification after major feature waves.
- Always run `bash scripts/pre_release_check.sh` and follow [RELEASE_CHECKLIST.md](RELEASE_CHECKLIST.md) before tagging.
