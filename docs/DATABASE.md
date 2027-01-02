# Losing the database

A worker keeps its database connection between requests. The server can end that connection: it restarts, or the connection was idle for too long. Classic mode opens a new connection for each request, so it doesn't have this problem.

## What went wrong

Without the fix, the request after a lost connection got an error 500 and the worker ended. This happened after an idle loss and after all five kinds of loss during a request. The visitor who got the error had nothing to do with the cause. Classic mode passed the same tests.

## The fix

Before each main request, the kernel sends `SELECT 1` on every open connection. If there is no answer, it opens a new connection inside the same `Connection` object, because services keep a reference to that object. The old transaction state is discarded, including its callbacks.

**Nothing is ever repeated.** A request that loses its connection fails, as in classic mode. The next request works.

If the server can't be reached, only requests that use the database fail. The worker ends after each failed request, and works again once the server is back.

The check took about 9 µs per request in DDEV, where the database runs on the same machine. A new connection took about 256 µs. Over a network, the check costs one round trip.

## Tests

`DatabaseLossTest` puts a small proxy between a throwaway test site and its database. The proxy closes connections at a chosen moment. The rows are counted directly in the database.

| The connection is lost | Status | Rows afterwards |
|---|---|---|
| While the worker is idle | 200 | The new row, once |
| Before the server gets the query | 500 | None |
| After the server ran the query, before the reply | 500 | One |
| In a transaction with a savepoint | 500 | None |
| In a transaction, and the code catches the error | 500 | None |
| After the server committed, before the reply | 500 | One |

After each loss, a logged-in and an anonymous visitor get a normal page from the same worker, with their own identity and no open transaction.

**Control:** a deliberately faulty page repeats the query after a loss. The test then finds two rows instead of one.

`LostConnectionTest` is the test for core. It passes with the `mysql`, `mysqli` and `pgsql` drivers, and is skipped for SQLite.

```
ddev exec bash .ddev/frankenphp/database-loss.sh /tmp/database-loss
```

## The upstream proposal

[#3494917](https://www.drupal.org/project/drupal/issues/3494917) has merge request !17269, read on 1 January 2027. We read it, but didn't run it. It solves the problem inside the database layer: if a statement fails because the connection was lost, it reconnects and runs the statement again. It doesn't do that inside a transaction.

- **It covers more.** It also helps long-running commands, which have no requests between which to check.
- **It can write twice.** From the code, it repeats any statement outside a transaction, including an `INSERT`. The server may already have run it. The third row of the table is that case. We found no discussion of this in the issue.
- **It can match too much.** It recognizes a lost connection by about 80 texts, and some are general, such as "No such file or directory".

The two approaches don't exclude each other.

## Still open

- **Settings of a connection that survives.** `SET SESSION`, temporary tables and named locks stay on a connection between requests. Classic mode loses them with the connection. Nothing resets them yet, and this isn't tested.
- **A connection that is dropped silently.** If a firewall discards packets without closing the connection, the check can wait for a long time. Any other query would too. Not tested.
- **The `replica` target and other databases.** The code covers them, but the tests only use the default connection.
- **PostgreSQL in a real worker.** Only the core test ran on it.
