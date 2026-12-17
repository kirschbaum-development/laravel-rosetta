# Native transport checks

The [interop workflow](../../.github/workflows/interop.yml) tests Laravel Rust and Laravel Go 0.2.0, 0.3.0 and 0.4.0. The checked-in manifests and lockfiles target 0.4.0. CI selects each older release in a fresh checkout and verifies the resolved versions in both the probes and the [contacts demo](../../examples/contacts/README.md).

Each probe consumes PHP jobs, then produces a job for PHP to reserve, release, retry and delete. Both directions run against Redis, PostgreSQL and emulated SQS (standard and FIFO). The contacts demo compares successful results and failure handling with PHP.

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

The workflow also compiles generated consumers. Generate the ignored files before running the tests:

```bash
php bin/rosetta generate --config=tests/Interop/rust/rosetta.json
cargo test --locked --manifest-path tests/Interop/rust/Cargo.toml --test consumer
php bin/rosetta generate --config=tests/Interop/go/rosetta.json
go -C tests/Interop/go test -mod=readonly ./generated
```

When upgrading a framework, update the probe and reference app together, add the release to the matrix and adjust the previous-release condition. Keep the captured payloads in `tests/Fixtures/payloads` as compatibility cases for jobs still in flight.
