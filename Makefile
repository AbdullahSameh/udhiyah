DC = docker compose -f deploy/docker-compose.dev.yml
APP = $(DC) exec -T app

.PHONY: install up down bot restart-workers sh test pint pint-check stan check test-deploy smoke audit artisan composer

# First run only: `up` needs the packages, and Horizon needs the app key when it starts.
install:
	test -f backend/.env || cp backend/.env.example backend/.env
	$(DC) build app
	$(DC) run --rm --no-deps -T app composer install
	grep -q '^APP_KEY=.' backend/.env || $(DC) run --rm --no-deps -T app php artisan key:generate

up:
	$(DC) up -d --build --wait

down:
	$(DC) down

# Fetches messages for the test bot. Stop it with Ctrl+C.
bot:
	$(DC) exec app php artisan telegram:poll

# They keep old code in memory: run this after changing code or .env.
restart-workers:
	$(DC) restart horizon scheduler

sh:
	$(DC) exec app bash

test:
	$(APP) php artisan test $(if $(FILTER),--filter='$(FILTER)',)

pint:
	$(APP) ./vendor/bin/pint

pint-check:
	$(APP) ./vendor/bin/pint --test

stan:
	$(APP) ./vendor/bin/phpstan analyse --memory-limit=1G

# There is no CI: run this before every pull request.
check: pint-check stan test test-deploy

# The scripts for the server, with a docker that only notes its calls.
test-deploy:
	for t in deploy/tests/*_test.sh; do $$t || exit 1; done

# Builds the production images and tests the whole stack beside the development one, then removes it.
smoke:
	deploy/smoke.sh

# Known security problems in the PHP packages.
audit:
	$(APP) composer audit

artisan:
	$(APP) php artisan $(ARGS)

composer:
	$(APP) composer $(ARGS)
