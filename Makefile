APP = docker compose exec -T app
CLI = $(APP) php bin/console
.PHONY: setup up down migrate seed test test-unit test-integration test-concurrency test-functional analyse lint demo logs benchmark explain
setup: up
	$(APP) sh bin/setup
up:
	docker compose up --build -d
down:
	docker compose down
migrate seed:
	$(CLI) $@
test:
	$(APP) sh bin/test
test-unit:
	$(APP) sh bin/test Unit
test-integration:
	$(APP) sh bin/test Integration
test-functional:
	$(APP) sh bin/test Functional
test-concurrency:
	$(APP) sh bin/test Concurrency
analyse:
	$(APP) vendor/bin/phpstan analyse --no-progress
lint:
	$(APP) sh bin/lint
demo: test
	$(CLI) inventory:reconcile
benchmark:
	docker compose exec -T -e APP_ENV=test app php bin/console migrate
	docker compose exec -T -e APP_ENV=test app php bin/benchmark.php
explain:
	docker compose exec -T db mariadb -ubridge -plocal-demo-only stockbridge < database/explain.sql
logs:
	docker compose logs -f

.PHONY: acceptance
acceptance:
	sh bin/acceptance
