# Contributing to ClawDesk

Thank you for your interest in contributing to ClawDesk!

## Development Setup

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
npm run build
```

Run tests before opening a pull request:

```bash
# PHP tests (SQLite in-memory)
vendor/bin/phpunit

# JavaScript unit tests
node --test resources/js/lib/*.test.mjs

# Desktop runner guard and config manager tests
python3 scripts/tests/test-claude-guard.py
for t in scripts/tests/test-config-manager-*.py; do python3 "$t"; done
```

## Contributor License Agreement (CLA)

Because ClawDesk is dual-licensed under **AGPLv3** and a **Commercial License**, external contributors will be asked to accept a lightweight CLA before their pull request is merged. This ensures we can continue shipping both the open-source edition and commercial licenses cleanly.

## Reporting Bugs & Ideas

Please open an issue with clear steps to reproduce, your server environment (Docker / PHP version), and runner OS (macOS / Linux).
