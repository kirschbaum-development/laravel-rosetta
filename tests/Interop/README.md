# Native transport checks

The [interop workflow](../../.github/workflows/interop.yml) builds probes against pinned Laravel Go and Laravel Rust releases. Each probe consumes PHP jobs, then produces a job for PHP to reserve, release, retry and delete. Both directions run against Redis, PostgreSQL and emulated SQS. The [contacts demo](../../examples/contacts/README.md) separately checks actual business results and failure handling in both workers.

To run the transport checks from the repository root, install Composer dependencies and use disposable local services. The PostgreSQL database must be empty, named with a `_test` suffix, and allow creating tables. The test creates `jobs` with `rosetta:table` and drops its own table at teardown. Use Redis database 0.

```bash
export REDIS_URL=redis://127.0.0.1:6379
export DATABASE_URL=postgres://postgres@127.0.0.1/interop_test

(cd tests/Interop/go && go build -mod=readonly -o "$OLDPWD/vendor/probe-go" .)
ROSETTA_PROBE="$PWD/vendor/probe-go" vendor/bin/phpunit tests/Interop/TransportTest.php

cargo build --locked --manifest-path tests/Interop/rust/Cargo.toml
ROSETTA_PROBE="$PWD/tests/Interop/rust/target/debug/rosetta-interop" vendor/bin/phpunit tests/Interop/TransportTest.php
```

For SQS, run `docker run --rm -p 127.0.0.1:5000:5000 motoserver/moto:5.2.7` in another terminal. The test creates and removes standard and FIFO queues using dummy credentials on loopback.

```bash
export AWS_ENDPOINT_URL_SQS=http://127.0.0.1:5000
ROSETTA_PROBE="$PWD/vendor/probe-go" vendor/bin/phpunit tests/Interop/SqsTransportTest.php
ROSETTA_PROBE="$PWD/tests/Interop/rust/target/debug/rosetta-interop" vendor/bin/phpunit tests/Interop/SqsTransportTest.php
```

The workflow also compiles a generated Go consumer. To reproduce that check, run `php bin/rosetta generate --config=tests/Interop/go/rosetta.json` and `go -C tests/Interop/go test -mod=readonly ./generated`.

When upgrading a framework, update the probe and reference app together and rerun both checks. Keep the captured payloads in `tests/Fixtures/payloads` as compatibility cases for jobs still in flight.
