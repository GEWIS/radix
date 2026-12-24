# Executables (local)
DOCKER = docker
# Both env files are passed explicitly: `.env` contains almost nothing, so the values compose.yaml's guards ask for
# come from `.env.local`, and so do the services that are not the application (the Stripe CLI, postgres, pgadmin,
# Matomo), which do not read Symfony's dotenv chain. `setuplocalenv` guarantees the second file exists.
DOCKER_COMP      = $(DOCKER) compose --env-file=.env --env-file=.env.local

# Docker containers
# The image runs as `nonroot`, whose uid matches the host user's, which is what owns the bind-mounted source.
# Running the console as `www-data` instead cannot write to it.
PHP_CONT = $(DOCKER_COMP) exec app

# Executables
PHP      = $(PHP_CONT) php
COMPOSER = $(PHP_CONT) composer
# -T rather than $(PHP) bin/console: the migration workflow runs these targets on a runner that has no TTY.
SYMFONY  = $(DOCKER_COMP) exec -T app bin/console
# The same console against the test environment, which `when@test` points at the `_test` databases.
SYMFONY_TEST = $(DOCKER_COMP) exec -T -e APP_ENV=test app bin/console

# Misc
.DEFAULT_GOAL   = help
.PHONY          : help seed translations igor openapi lint lint-fix lint-twig phpstan phpstan-pr typecheck \
                  test test-browser test-coverage test-prepare build builddev \
                  buildapp buildappdev buildpgadmin setuplocalenv up start stop logs bash exec composer \
                  sf cc migrate migrate-to migration-up \
                  migration-down migration-diff preparelistmonk stripewebhooksecret clear-scim-test-source
LAST_COMMIT     := $(shell git rev-parse --short HEAD 2>/dev/null || echo abcabcabc)
HOST_UID        := $(shell id -u)
HOST_GID        := $(shell id -g)
# The bearer token of the dedicated `radix-test` source in the development Authentik, read from
# `.env.local`; the local test targets run the SCIM integration tests against that source.
SCIM_AUTHENTIK_TEST_TOKEN := $(shell sed -n 's/^SCIM_AUTHENTIK_TEST_TOKEN=//p' .env.local 2>/dev/null | tail -1 | tr -d '"')
SHELL           := /bin/bash
# Each worker gets its own cloned test databases and cache directory; see scripts/test-databases.php.
TEST_PROCESSES    ?= $(shell n=$$(nproc 2>/dev/null || echo 4); if [ "$$n" -gt 8 ]; then n=8; fi; echo "$$n")
BROWSER_PROCESSES ?= 4

## -- radix --------------------------------------------------------------------
help: ## Outputs this help screen
	@grep -E '(^[a-zA-Z0-9\./_-]+:.*?##.*$$)|(^##)' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}{printf "\033[32m%-30s\033[0m %s\n", $$1, $$2}' | sed -e 's/\[32m##/[33m/'

seed: ## Reset the development databases and the SCIM source: clear the source, reload the fixtures, sync everything and set the development password (run after `make start`)
	@# The stack's app waits for the Authentik worker blueprint, so the source is normally ready already; still
	@# wait here for a stack that was started another way, and for the worker to finish applying the blueprint.
	@$(DOCKER_COMP) exec -T app sh -c 'i=0; while [ $$i -lt 150 ]; do curl --fail --silent --output /dev/null --header "Authorization: Bearer $$SCIM_AUTHENTIK_TOKEN" "$${AUTHENTIK_INTERNAL_URL%/}/source/scim/radix/v2/ServiceProviderConfig" && exit 0; i=$$((i+1)); sleep 2; done; echo "The SCIM source did not become ready within five minutes." >&2; exit 1'
	@echo "Clearing the Authentik SCIM source..."
	@$(SYMFONY) app:scim:clear
	@# Dropped rather than only purged, so migrations a branch of its own added leave nothing behind.
	@$(SYMFONY) doctrine:schema:drop --force --full-database
	@$(SYMFONY) doctrine:schema:drop --force --full-database --em=application
	@$(MAKE) migrate MIGRATE_FLAGS=--no-interaction
	@# One command for all of it: the register, then the replay into the projection, then the application fixtures
	@# that depend on it. The projection is never seeded directly, so there is nothing to regenerate afterwards.
	@$(SYMFONY) app:fixtures:load --no-interaction
	@$(MAKE) preparelistmonk
	@$(SYMFONY) database:mailinglist:fetch
	@# Synchronous, so the fixture state is on the source when this returns.
	@$(SYMFONY) app:scim:sync --no-interaction
	@# Give the synced development accounts a known password so a fresh seed needs no recovery step.
	@echo "Setting the development password on the SCIM users..."
	@log=$$(mktemp); \
	if ! $(DOCKER_COMP) exec -T -e AUTHENTIK_LOG_LEVEL=warning authentik-worker sh -c 'ak shell < /scripts/seed-dev-passwords.py' >"$$log" 2>&1; then \
		cat "$$log"; \
		rm -f "$$log"; \
		exit 1; \
	fi; \
	tail -n 1 "$$log"; \
	rm -f "$$log"

# --no-fill leaves new entries with an empty <target/> in BOTH locales, and an empty target is used AS the
# translation, so the interface renders blank until every one is filled. Fill them before committing.
#
# --clean removes units the extractor no longer finds. It only finds a `new TranslatableMessage('...')` where the
# literal is the argument, so an enum must build its label as `match ($this) { self::X => new TranslatableMessage(...) }`
# and never as `new TranslatableMessage(match ($this) { self::X => '...' })`. The second form is invisible here and
# --clean deletes its translations.
translations: ## Extract untranslated text to the XLIFF files (also removes entries no longer referenced in source)
	@$(SYMFONY) translation:extract en --format=xlf --sort=asc --no-fill --force --clean
	@$(SYMFONY) translation:extract nl --format=xlf --sort=asc --no-fill --force --clean

igor: ## Run Igor (static linter to validate Symfony project for the persistent memory model of FrankenPHP)
	@$(PHP) ./vendor/bin/igor-php .

# Never edit openapi.yaml by hand; ApiDocumentationTest fails on drift.
openapi: ## Regenerate openapi.yaml from the application
	@$(SYMFONY) api:openapi:export --yaml --output=openapi.yaml
	@$(DOCKER) cp "$$($(DOCKER_COMP) ps -q app)":/app/openapi.yaml ./openapi.yaml

lint: ## Linter using PHP_CodeSniffer
	@$(PHP) ./vendor/bin/phpcs -p

lint-fix: ## Lint fix using phpcbf, over the whole tree
	@$(PHP) ./vendor/bin/phpcbf -p

lint-twig: ## Validate Twig templates
	@$(SYMFONY) lint:twig templates

phpstan: ## Static analysis using PHPStan
	@$(PHP) ./vendor/bin/phpstan analyse -c phpstan.dist.neon --memory-limit 1G

# SWC compiles the TypeScript without checking it, so this is the only check of the types.
typecheck: ## Type-check the TypeScript in assets/ with tsc (configured in tsconfig.json)
	@$(PHP_CONT) assets/types/fetch.sh
	@$(PHP_CONT) tsc

phpstan-pr: ## Regenerate the baseline against main, then analyse this branch against it
	@git fetch --all
	@git update-ref refs/heads/temp-phpstanpr refs/remotes/origin/main
	@git checkout --detach temp-phpstanpr
	@$(PHP) ./vendor/bin/phpstan analyse -c phpstan.dist.neon --generate-baseline phpstan-baseline-pr.neon --memory-limit 1G --no-progress
	@git checkout -- phpstan-baseline.neon
	@git checkout -
	@$(PHP) ./vendor/bin/phpstan analyse -c phpstan.dist.neon --memory-limit 1G --no-progress

# The SCIM integration tests run against the dedicated `radix-test` source of the development Authentik.
# Clearing it removes leftovers from an interrupted run and matches the reset `test-prepare` gives the test
# databases. CI builds the lightweight server instead; see docker/scim-server/Dockerfile.
clear-scim-test-source:
	@if [ -z "$(SCIM_AUTHENTIK_TEST_TOKEN)" ]; then echo "SCIM_AUTHENTIK_TEST_TOKEN is not set in .env.local." >&2; exit 1; fi
	@$(DOCKER_COMP) exec -T -e SCIM_AUTHENTIK_TEST_TOKEN="$(SCIM_AUTHENTIK_TEST_TOKEN)" app php scripts/clear-scim-test-source.php

test: clear-scim-test-source ## Run tests in parallel with ParaTest, pass the parameter "c=" to add options to phpunit, example: make test c="--stop-on-failure" (browser tests: make test-browser)
	@$(eval c ?=)
	@$(DOCKER_COMP) exec -T -e APP_ENV=test app php -d opcache.enable_cli=1 -d pcov.enabled=0 scripts/test-databases.php $(TEST_PROCESSES)
	@$(DOCKER_COMP) exec -T -e APP_ENV=test -e SCIM_AUTHENTIK_TEST_TOKEN="$(SCIM_AUTHENTIK_TEST_TOKEN)" app php -d opcache.enable_cli=1 -d pcov.enabled=0 vendor/bin/paratest --processes=$(TEST_PROCESSES) $(c)

# The server the browser drives uses a connection of its own, outside the transaction every other test is rolled
# back with, so signing in leaves security events behind that the rest of the suite counts. The seed is put back when
# the run ends, passed or failed, because otherwise `make test` fails afterwards on rows it cannot account for.
test-browser: ## Run the browser tests, which drive Chromium against a server of their own (excluded from `make test`, reseeds afterwards)
	@$(eval c ?=)
	@$(DOCKER_COMP) exec -T -e APP_ENV=test app php -d opcache.enable_cli=1 -d pcov.enabled=0 scripts/test-databases.php $(BROWSER_PROCESSES)
	@$(DOCKER_COMP) exec -T -e APP_ENV=test -e XDG_CONFIG_HOME=/tmp/radix-browser/config -e XDG_DATA_HOME=/tmp/radix-browser/data app php -d opcache.enable_cli=1 -d pcov.enabled=0 vendor/bin/paratest --processes=$(BROWSER_PROCESSES) --testsuite "Browser Test Suite" $(c); \
		status=$$?; \
		$(MAKE) --no-print-directory test-prepare; \
		exit $$status

# Only the ordinary suite is measured; browser coverage is not part of the number. Covering all of src needs more than
# the container's 512M default, so the memory limit is raised rather than letting PHPUnit abort.
test-coverage: clear-scim-test-source ## Print the coverage of src/, which is the number CI compares against the default branch
	@$(DOCKER_COMP) exec -T -e APP_ENV=test app mkdir -p var/coverage
	@$(DOCKER_COMP) exec -T -e APP_ENV=test app php -d opcache.enable_cli=1 -d pcov.enabled=0 scripts/test-databases.php $(TEST_PROCESSES)
	@$(DOCKER_COMP) exec -T -e APP_ENV=test -e SCIM_AUTHENTIK_TEST_TOKEN="$(SCIM_AUTHENTIK_TEST_TOKEN)" app php -d memory_limit=-1 -d opcache.enable_cli=1 -d pcov.enabled=1 vendor/bin/paratest --processes=$(TEST_PROCESSES) --coverage-clover var/coverage/clover.xml --passthru-php="'-d' 'pcov.enabled=1' '-d' 'memory_limit=-1' '-d' 'opcache.enable_cli=1'"
	@$(DOCKER_COMP) exec -T -e APP_ENV=test app php -d memory_limit=-1 tests/Coverage/summary.php

# The schemas are built from the mapping metadata rather than by the migrations: what the tests run against is what
# the entities say, and the migrations are checked separately by the migration workflow. The projection is filled by
# replaying the register, exactly as `seed` does, because its listeners stand down while fixtures load.
test-prepare: clear-scim-test-source ## Prepare the isolated test databases and clear the SCIM test source: (re)build both schemas and load the seed. Run once, and again after a schema or fixture change (the tests roll back their own writes, so the seed survives a run)
	@$(SYMFONY_TEST) doctrine:database:create --if-not-exists
	@$(SYMFONY_TEST) doctrine:database:create --if-not-exists --connection=application
	@$(SYMFONY_TEST) doctrine:schema:drop --force --full-database
	@$(SYMFONY_TEST) doctrine:schema:drop --force --full-database --em=application
	@$(SYMFONY_TEST) doctrine:migrations:migrate --no-interaction $(REGISTER_MIGRATIONS)
	@$(SYMFONY_TEST) doctrine:migrations:migrate --no-interaction $(APPLICATION_MIGRATIONS)
	@$(SYMFONY_TEST) app:fixtures:load --no-interaction
	@$(SYMFONY_TEST) app:decision:generate --no-interaction
	@# The clones and the filesystem cache pools hold state derived from the previous seed; both are rebuilt on the
	@# next `make test`.
	@rm -rf var/cache/test/pools var/cache/test/*/pools var/cache/test/parallel-databases

## -- Docker -------------------------------------------------------------------
builddev: buildappdev ## Builds the development Docker images

build: buildapp

buildapp: buildappdev

# USER_UID/USER_GID are passed so the container user owns the bind-mounted source on a host where the developer is
# not uid 1000; without them the image's default 1000 cannot write var/ or the sources.
buildappdev:
	@$(DOCKER) build --build-arg GIT_COMMIT="$(LAST_COMMIT)" --build-arg USER_UID="$(HOST_UID)" --build-arg USER_GID="$(HOST_GID)" --target radix_app_development -t registry.gewis.nl/radix/app:local .

buildpgadmin:
	@$(DOCKER_COMP) build pgadmin

setuplocalenv:
	@if [ ! -f .env.local ]; then \
		cp .env.local.dist .env.local; \
		echo ".env.local created from .env.local.dist; alter it to your needs"; \
	fi

up: setuplocalenv ## Start the development Docker images in detached mode (no logs)
	@# Create var/ as the host user first; otherwise Docker creates the bind-mount source as root and the non-root
	@# container cannot write var/cache.
	@mkdir -p var
	@$(DOCKER_COMP) up --detach --remove-orphans

start: builddev up ## Build and start the development Docker containers

stop: ## Stop the development Docker containers
	@$(DOCKER_COMP) down --remove-orphans

logs: ## Show live logs
	@$(DOCKER_COMP) logs --tail=0 --follow

bash: ## Connect to the FrankenPHP container
	@$(PHP_CONT) bash

exec: ## Run a command in the FrankenPHP container, example: make exec cmd="ls -la"
	@$(eval cmd ?=)
	@$(PHP_CONT) $(cmd)

## -- Composer -----------------------------------------------------------------
composer: ## Run composer, pass the parameter "c=" to run a given command, example: make composer c='req symfony/orm-pack'
	@$(eval c ?=)
	@$(COMPOSER) $(c)

## -- Symfony ------------------------------------------------------------------
sf: ## List all Symfony commands or pass the parameter "c=" to run a given command, example: make sf c=about
	@$(eval c ?=)
	@$(SYMFONY) $(c)

# The development stack bind-mounts the source, so there is nothing to copy in; the cache is what goes stale. The
# worker keeps the compiled container and the asset manifest, so it is restarted with them. In development the file
# watcher restarts it on a change of its own, which is why nothing here depends on this.
cc: c=c:c ## Clear the cache and restart the worker, which keeps the compiled container and the asset manifest
cc: sf
	@$(DOCKER_COMP) restart app

## -- Doctrine -----------------------------------------------------------------
# One set per database, each naming its own connection; without --configuration a command finds no migrations.
REGISTER_MIGRATIONS    := --configuration=config/packages/migrations/register.yaml
APPLICATION_MIGRATIONS := --configuration=config/packages/migrations/application.yaml

# MIGRATE_FLAGS is what `seed` passes --no-interaction through; on its own this target still asks before it changes
# a schema that is still there.
MIGRATE_FLAGS ?=

migrate: ## Run the migrations on both entity managers
	@$(SYMFONY) doctrine:migrations:migrate $(REGISTER_MIGRATIONS) $(MIGRATE_FLAGS)
	@$(SYMFONY) doctrine:migrations:migrate $(APPLICATION_MIGRATIONS) $(MIGRATE_FLAGS)

migrate-to: ## Migrate one entity manager to a given version
	@$(DOCKER_COMP) exec -T app sh -c '. ./scripts/migrate-version.sh && bin/console doctrine:migrations:migrate $$migrations $$configuration'

migration-diff: ## Generate migrations for both entity managers from the current entities
	@set -e; \
	echo "Generating migrations for database..."; \
	$(SYMFONY) doctrine:migrations:diff --allow-empty-diff $(REGISTER_MIGRATIONS); \
	echo "Generating migrations for application..."; \
	$(SYMFONY) doctrine:migrations:diff --allow-empty-diff $(APPLICATION_MIGRATIONS)
	@$(DOCKER) cp "$$($(DOCKER_COMP) ps -q app)":/app/migrations ./

migration-up: ## Execute a single migration upwards
	@$(DOCKER_COMP) exec -T app sh -c '. ./scripts/migrate-version.sh && bin/console doctrine:migrations:execute --up $$migrations $$configuration'

migration-down: ## Execute a single migration downwards
	@$(DOCKER_COMP) exec -T app sh -c '. ./scripts/migrate-version.sh && bin/console doctrine:migrations:execute --down $$migrations $$configuration'

## -- External services --------------------------------------------------------
preparelistmonk:
	@echo -n "Adding listmonk API user to database if not exists: "
	@# Listmonk stores the API token's SHA-256 hex digest in `users.password`, never the token itself; the digest
	@# is what Basic auth is compared against. Seeding the plaintext would leave every API request rejected.
	@$(DOCKER_COMP) exec postgresql sh -c 'token_hash=$$(printf "%s" "$${LISTMONK_API_PASSWORD}" | sha256sum | cut -d" " -f1); psql -q -U $${POSTGRES_USER} -d $${POSTGRES_LISTMONK_DATABASE} -c "INSERT INTO public.users (\"username\", \"password_login\", \"password\", \"email\", \"name\", \"type\", \"user_role_id\", \"list_role_id\", \"status\") VALUES ('\''$${LISTMONK_API_USERNAME}'\'', false, '\''$${token_hash}'\'', '\''$${LISTMONK_API_USERNAME}@api'\'', '\''Listmonk API User'\'', '\''api'\'', 1, null, '\''enabled'\'') ON CONFLICT (\"username\") DO UPDATE SET \"username\" = '\''$${LISTMONK_API_USERNAME}'\'', \"password\" = '\''$${token_hash}'\'', \"user_role_id\" = 1;"'
	@if [ $$? -eq 0 ]; then echo "success"; else echo "failed"; fi
	@echo -n "Seeding the lists Listmonk is bound to: "
	@$(DOCKER_COMP) exec postgresql sh -c 'psql -q -U $${POSTGRES_USER} -d $${POSTGRES_LISTMONK_DATABASE} -c "INSERT INTO public.lists (\"id\", \"uuid\", \"name\", \"type\", \"optin\") VALUES (1, '\''a0000000-0000-4000-8000-000000000001'\'', '\''Announcements'\'', '\''private'\'', '\''single'\''), (2, '\''a0000000-0000-4000-8000-000000000002'\'', '\''Activities'\'', '\''public'\'', '\''single'\''), (3, '\''a0000000-0000-4000-8000-000000000003'\'', '\''Vacancies'\'', '\''public'\'', '\''single'\'') ON CONFLICT (\"id\") DO UPDATE SET \"uuid\" = EXCLUDED.\"uuid\", \"name\" = EXCLUDED.\"name\", \"type\" = EXCLUDED.\"type\", \"optin\" = EXCLUDED.\"optin\"; DELETE FROM public.subscriber_lists WHERE \"list_id\" IN (1, 2, 3); SELECT setval('\''lists_id_seq'\'', (SELECT max(\"id\") FROM public.lists));"' > /dev/null
	@if [ $$? -eq 0 ]; then echo "success"; else echo "failed"; fi
	@$(DOCKER_COMP) restart listmonk

stripewebhooksecret: ## Print the Stripe webhook signing secret the local CLI listener uses
	@echo -n "Stripe webhook signing secret: "
	@$(DOCKER_COMP) exec stripe stripe listen --print-secret

