# Repository Guidelines — Awesome XP Migrator

## Regression Verification
- After any PHP or UI/JS change in `awesome-xp-migrator.php` or `includes/`, run:
  ```bash
  php tests/run.php
  ```
- `tests/run.php` lints all plugin PHP files (`php -l`) and executes every suite in `tests/cases/` in an isolated PHP CLI process.
- Whenever you fix a migration bug for a block pattern or field type, add a corresponding regression assertion in `tests/cases/` covering both the fixed behavior and existing working cases.
- Never load files under `tests/` from `awesome-xp-migrator.php` or `includes/`.
