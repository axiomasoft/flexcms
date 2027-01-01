.PHONY: help qa lint lint-fix analyse deps blade-check theme-check vendor-verify \
        test-unit test-core-unit test-arch test-templates test-filament test-pg \
        bench release-check ci-pins

COMPOSER ?= composer
PHP      ?= php
PYTHON   ?= python3
PHPUNIT  ?= vendor/bin/phpunit
PHPBENCH ?= vendor/bin/phpbench
COMPOSE  ?= docker compose -f docker-compose.test.yml

help: ## Show available developer targets
	@grep -E '^[a-zA-Z0-9_-]+:.*?## ' $(MAKEFILE_LIST) | \
		awk 'BEGIN {FS = ":.*?## "}; {printf "  %-16s %s\n", $$1, $$2}'

qa: lint analyse deps blade-check theme-check ci-pins test-unit test-arch test-templates ## Run all fast local QA checks

lint: ## Check PHP formatting with Pint and Rector dry-run
	$(COMPOSER) lint:check
	$(COMPOSER) refactor:check

lint-fix: ## Auto-fix PHP formatting with Pint
	$(COMPOSER) lint

analyse: ## Run PHPStan static analysis (Level 8 + strict-rules + Larastan)
	$(COMPOSER) analyse

deps: ## Analyse Composer dependency boundaries
	$(COMPOSER) deps

blade-check: ## Validate Blade compilation, security rules, and TemplateGuard
	$(PHP) tools/qa/check-blade-templates.php

theme-check: ## Verify generated theme token manifests
	$(PHP) tools/release/build-theme-tokens.php --source-root=.

vendor-verify: ## Verify read-only vendor SHA-256 digests against extra/manifest.json
	$(COMPOSER) vendor:verify

test-unit: ## Run unit test suite
	$(COMPOSER) test:unit

test-core-unit: ## Run core package unit smoke test suite
	$(COMPOSER) test:core-unit

test-arch: ## Run architecture boundary test suite
	$(COMPOSER) test:arch

test-templates: ## Run template contract test suite
	$(COMPOSER) test:templates

test-filament: ## Run Filament panel test suite
	$(COMPOSER) test:filament

test-pg: ## Boot isolated PG17 topology and run database-backed test suites
	$(COMPOSE) up -d --wait
	$(PHPUNIT) --testsuite=filament,feature-cms,feature-studio,feature-chat,feature-store,acceptance-journeys,performance

bench: ## Run PHPBench performance suite
	$(PHPBENCH) run --report=default

release-check: ## Verify deterministic pair release build across all editions (100% offline, pure PHP)
	@set -eu; \
	$(COMPOSE) up -d --wait; \
	TMP_A=$$(mktemp -d /tmp/flexcms-rel-a.XXXXXX); \
	TMP_B=$$(mktemp -d /tmp/flexcms-rel-b.XXXXXX); \
	rmdir "$$TMP_A" "$$TMP_B"; \
	trap 'rm -rf "$$TMP_A" "$$TMP_B"' EXIT; \
	$(PHP) tools/release/build-editions.php "$$TMP_A"; \
	$(PHP) tools/release/build-editions.php "$$TMP_B"; \
	$(PHP) tools/release/compare-editions.php "$$TMP_A/editions" "$$TMP_B/editions"

ci-pins: ## Verify SHA-pinned GitHub Actions workflows and security rules
	$(PYTHON) scripts/check-workflow-pins.py
