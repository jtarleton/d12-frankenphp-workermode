# The database connection

A worker kept its database connection between requests. That caused two problems: the connection could be lost, and it passed on what the previous request had left on it. Classic mode opens a new connection for each request, so it has neither.

## What went wrong

**A lost connection.** The server can end a connection: it restarts, or the connection was idle for too long. The next request then got an error 500 and the worker ended. This happened after an idle loss and after all five kinds of loss during a request.

**A connection that survives.** These all reached the next visitor in a worker, and none did in classic mode:

| The first request leaves | The next request |
|---|---|
| A transaction that SQL opened (`autocommit = 0`) | Changes outside a transaction are lost, without an error. Starting a transaction, as saving content does, fails with an error |
| A temporary table with the name of a real one | Gets an error, because it sees the temporary table |
| A named lock | The lock stays taken, even if nobody visits |
| A session setting or a variable | Finds the changed value |
| Another active connection | Uses that connection |
| Connection details under a key | Connects with those, even if it adds its own |
| An ignored replica | Ignores it too |
| A query log | Goes on logging, and can read the earlier queries |

`DatabaseSessionTest` covers each row, except that the error when starting a transaction was only reproduced with plain PDO.

Core itself does little of this on normal pages. A module, a migration or custom code can.

## The fix

At the end of each request in a worker, the kernel calls `Database::endRequest()`. It closes the connections, and undoes what the request changed in the `Database` class. The `Connection` objects stay, because services keep a reference to them. They connect again when the next request first uses them. If a request was not terminated, this happens before the next one.

**Nothing is ever repeated.** A request that loses its connection fails, as in classic mode. The next request works. If the server can't be reached, only requests that use the database fail.

Our first fix checked with `SELECT 1` whether a connection still answered, and kept it if it did. That solved the first problem but not the second, so we replaced it.

**The cost:** about 0.2 to 0.3 ms per page in DDEV, where the database runs on the same machine. A cached page went from 0.51 to 0.73 ms, and a new one from 2.8 to 3.1 ms. Classic mode pays for the connection too. Over a network, or with encryption, it costs more.

**A limit:** with hundreds of requests per second, the system can run out of ports. [WORKERS.md](WORKERS.md) has the numbers and a setting that solves it.

MySQL can also reset a connection without closing it, but PHP's PDO driver doesn't offer that.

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

`DatabaseSessionTest` leaves each item of the second table behind, and compares what the next visitor finds. All of them failed before the fix, and pass now.

`EndRequestTest` is the test for core. It passes with the `mysql`, `mysqli` and `pgsql` drivers, and is skipped for SQLite.

```
ddev exec bash .ddev/frankenphp/database-loss.sh /tmp/database-loss
ddev exec bash .ddev/frankenphp/isolation.sh /tmp/session DatabaseSessionTest
ddev exec php .ddev/frankenphp/page-time.php
```

## The upstream proposal

[#3494917](https://www.drupal.org/project/drupal/issues/3494917) has merge request !17269, read on 1 January 2027. We read it, but didn't run it. It solves the problem inside the database layer: if a statement fails because the connection was lost, it reconnects and runs the statement again. It doesn't do that inside a transaction.

- **It covers more.** It also helps long-running commands, which have no requests between which to check.
- **It can write twice.** From the code, it repeats any statement outside a transaction, including an `INSERT`. The server may already have run it. The third row of the table is that case. We found no discussion of this in the issue.
- **It can match too much.** It recognizes a lost connection by about 80 texts, and some are general, such as "No such file or directory".

The two approaches don't exclude each other.

## Still open

- **The `database.replica` service.** It keeps the connection that it was created with. If a visitor should avoid the replica after saving something, code that uses this service may still read from it. Found by reading, not tested.
- **Objects that keep a statement.** The connection stays open as long as something holds a query result. The next request still gets a new connection. We saw no such case in the tests.
- **A connection that is dropped silently** in the middle of a request. Classic mode has the same problem.
- **Persistent connections of PDO.** If `settings.php` turns them on, closing doesn't end them. Classic mode shares them as well.
- **PostgreSQL in a real worker.** Only the core test ran on it.
