ENV = local
SECRETS_DIR ?= envs/secrets
SECRETS_FILE := $(SECRETS_DIR)/$(ENV).env
export SECRETS_DIR

# The dev containers run as the host user, so files they write into the mounted checkout belong to that user (ADR 0035).
HOST_UID := $(shell id -u)
HOST_GID := $(shell id -g)
export HOST_UID HOST_GID

COMPOSE := docker compose -f compose.yaml -f compose.$(ENV).yaml \
	--env-file envs/$(ENV).env \
	$(if $(filter local test,$(ENV)),--env-file envs/mock.env) \
	$(if $(wildcard $(SECRETS_FILE)),--env-file $(SECRETS_FILE))

PHPSTAN = $(COMPOSE) run --rm --no-deps app vendor/bin/phpstan analyse --memory-limit=1G

.DEFAULT_GOAL := help
.PHONY: help config build up down ps logs sh artisan composer test usage seed embed translate retrieval-eval seed-docs index-docs rag-eval relay topology consume replay-dlq explain smoke lint phpstan psalm format pre-commit hooks sync

help: ## Show available targets
	@grep -E '^[a-zA-Z_-]+:.*## ' $(MAKEFILE_LIST) | awk -F':.*## ' '{printf "  %-10s %s\n", $$1, $$2}'

config: ## Validate compose files for ENV
	$(COMPOSE) config -q

build: ## Build images
	$(COMPOSE) build

up: ## Start services in the background; optional ones: make up COMPOSE_PROFILES=redis,rabbitmq
	$(COMPOSE) up -d

down: ## Stop services
	$(COMPOSE) down

ps: ## List services
	$(COMPOSE) ps

logs: ## Follow service logs
	$(COMPOSE) logs -f

sh: ## Open a shell in the app container
	$(COMPOSE) exec app sh

artisan: ## Run an artisan command: make artisan CMD="route:list"
	$(COMPOSE) exec app php artisan $(CMD)

composer: ## Run a Composer command: make composer CMD="require vendor/package"
	$(COMPOSE) run --rm --no-deps app composer $(CMD)

test: ## Run tests (stack must be up): make test ARGS="--filter=Health"
	$(COMPOSE) exec app vendor/bin/pest $(ARGS)

# phpunit.xml excludes the group `evals`; a --group on the command line replaces that exclusion, so this runs only the evals.
evals: ## Run the agent evals, a group of their own (stack must be up): make evals ARGS="--filter=step-limit"
	$(COMPOSE) exec app vendor/bin/pest --group=evals $(ARGS)

usage: ## Model calls, errors, tokens, cost, fallback share and latency by model and purpose (stack must be up): make usage ARGS="--since='2 days ago'"
	$(COMPOSE) exec app php artisan llm:usage $(ARGS)

seed: ## Replace listings with synthetic data (stack must be up): make seed ARGS="--count=1000 --seed=2"
	$(COMPOSE) exec app php artisan listings:seed $(ARGS)

embed: ## Embed listings that have no current embedding (stack must be up): make embed ARGS="--sync --all"
	$(COMPOSE) exec app php artisan listings:embed $(ARGS)

translate: ## Translate listings that have no current translation (stack must be up): make translate ARGS="--language=es --sync"
	$(COMPOSE) exec app php artisan listings:translate $(ARGS)

retrieval-eval: ## Recall, MRR and nDCG of the three search modes on the golden set (stack must be up): make retrieval-eval ARGS="--rrf-k=20"
	$(COMPOSE) exec app php artisan listings:retrieval-eval $(ARGS)

seed-docs: ## Replace dealer documents with synthetic ones (stack must be up; needs the dealers of `make seed`): make seed-docs ARGS="--dealers=12 --seed=1"
	$(COMPOSE) exec app php artisan knowledge:seed $(ARGS)

index-docs: ## Chunk dealer documents and embed the chunks that have no current embedding (stack must be up): make index-docs ARGS="--all"
	$(COMPOSE) exec app php artisan knowledge:index $(ARGS)

rag-eval: ## Recall, MRR and nDCG of retrieval over dealer documents on the golden set (stack must be up): make rag-eval ARGS="--sweep=400:0,400:100"
	$(COMPOSE) exec app php artisan knowledge:retrieval-eval $(ARGS)

relay: ## Publish the due events of the outbox once (stack must be up); without ARGS="--once" it runs until stopped: make relay ARGS="--once --batch=50"
	$(COMPOSE) exec app php artisan outbox:relay $(ARGS)

topology: ## Declare the RabbitMQ exchange and queues of the lead consumer, idempotent (stack must be up, EVENT_BUS_DRIVER=rabbitmq): make topology
	$(COMPOSE) exec app php artisan events:declare-topology

consume: ## Consume lead.created and notify the dealer (stack must be up, EVENT_BUS_DRIVER=rabbitmq): make consume ARGS="--max-messages=10"
	$(COMPOSE) exec app php artisan leads:notify-dealer $(ARGS)

replay-dlq: ## Move dead-lettered messages back to the work queue (docs/runbooks/replay-dlq.md): make replay-dlq ARGS="--limit=10"
	$(COMPOSE) exec app php artisan events:replay-dlq $(ARGS)

explain: ## EXPLAIN (ANALYZE, BUFFERS) of the list endpoint's queries, one row each (stack must be up; docs/db-performance.md): make explain ARGS="--runs=11"
	$(COMPOSE) exec app php artisan db:explain-listings $(ARGS)

smoke: ## Request /up through nginx from inside the compose network, fail unless it is 200 (stack must be up)
	@code=$$($(COMPOSE) exec -T nginx curl -s -o /dev/null -w '%{http_code}' \
		--retry 15 --retry-delay 2 --retry-all-errors http://127.0.0.1/up); \
	echo "GET /up through nginx: $$code"; \
	test "$$code" = 200

lint: ## Check code style (Pint) and run static analysis (PHPStan)
	$(COMPOSE) run --rm --no-deps app vendor/bin/pint --test
	$(PHPSTAN)

phpstan: ## Run PHPStan alone: make phpstan ARGS="app/Models --error-format=raw"
	$(PHPSTAN) $(ARGS)

psalm: ## Run Psalm, the second analyser (not part of lint): make psalm ARGS="--show-info=true"
	$(COMPOSE) run --rm --no-deps app vendor/bin/psalm $(ARGS)

format: ## Format code: make format FILES="app/Models/User.php" (default: whole project)
	$(COMPOSE) run --rm --no-deps app vendor/bin/pint $(FILES)

pre-commit: ## Run the pre-commit hook by hand: format staged PHP files, then lint
	.githooks/pre-commit

hooks: ## Enable the git hooks from .githooks (once per clone)
	git config core.hooksPath .githooks

sync: ## After a PR is merged: update main, delete local branches whose remote is gone
	git switch main
	git pull --ff-only --prune
	@git for-each-ref --format='%(refname:short) %(upstream:track)' refs/heads \
		| awk '$$2 == "[gone]" {print $$1}' \
		| while read -r branch; do \
			echo "Deleting $$branch (was $$(git rev-parse --short "$$branch"))"; \
			git branch -D "$$branch"; \
		done
