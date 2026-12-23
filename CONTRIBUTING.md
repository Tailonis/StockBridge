# Contributing

Check AGENTS.md and the [business rules](docs/BUSINESS_RULES.md). Start with `make setup`. Work in small, reviewable changes. Use English, strict types, PSR-12 and Composer PSR-4 paths. Put a regression test next to the affected workflow. Run `make test analyse lint acceptance` sequentially after setup. The browser and contract suite uses the same test schema as PHPUnit. Format with `docker compose exec -T app vendor/bin/php-cs-fixer fix --using-cache=no`.

Include migration order, prior-version behavior, rollback considerations and actual test output in the review. Update OpenAPI for route changes and capture EXPLAIN for significant query changes. Use only fictional fixtures. Keep secrets, generated CSVs, vendor and local IDE files out of Git. The owner has not selected a public license.
