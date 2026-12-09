# car_agent

Short description of the project.

## Getting started

Prerequisites: Docker with Compose 2.24 or newer, `make`.

```sh
cp envs/secrets.env.example envs/secrets/local.env   # fill in local secrets
make build
make composer CMD=install
make up
```

By default the app runs on php-fpm. To run it on FrankenPHP through Laravel Octane, pass `APP_RUNTIME` to the commands that build and start the stack; no env file needs editing:

```sh
make build APP_RUNTIME=frankenphp
make up APP_RUNTIME=frankenphp
curl -i http://127.0.0.1:8080/up
```

In both cases nginx is the entry point on port 8080. Under FrankenPHP the development target restarts the Octane worker after every request, so the first request after a code edit may still run the previous code (ADR 0030). Both runtimes share the image name `car_agent-app`, so switching back to php-fpm takes `make build` and `make up` without the variable.

Environments and secrets: [envs/README.md](envs/README.md). Architecture: [docs/architecture.md](docs/architecture.md). `make help` lists all targets.

## Project structure

TBD

## Development

```sh
make test                          # all tests; the stack must be up
make test ARGS="--filter=Health"   # tests matching a name
```

```sh
make lint                          # code style (Pint, check only) and PHPStan
make format                        # format the whole project with Pint
make format FILES="app/Models/User.php"
make phpstan ARGS="app/Models"     # PHPStan alone, with extra arguments
make psalm                         # second analyser, not part of lint
make hooks                         # once per clone: format and lint before every commit
make sync                          # after a PR is merged: update main, drop merged branches
```

Static analysis covers `app`, `database` and `routes`: PHPStan (with Larastan) at level 10 is required, Psalm with its Laravel plugin and taint analysis is advisory and never blocks a merge.

Tests use Pest and run inside the `app` container against a separate database, `car_agent_test`. It is created next to the main one when the Postgres volume is first initialised; `tests/TestCase.php` refuses to run against any database whose name does not end in `_test`.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

## License

TBD
