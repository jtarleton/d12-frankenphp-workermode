# Several workers at once

Until now every test used one worker and one visitor at a time. `ConcurrencyTest` uses four workers and up to 16 requests at the same moment. Every test also runs in classic mode. These tests needed no changes to core. The [full test suite](SUITE.md) later found changes that other workers do **not** see without one, such as new fields, menus and plugins. Those are fixed.

## What we tested

| Test | What must be true |
|---|---|
| Visitors | Two anonymous visitors, two editors and an administrator only get their own identity, permissions, session, private data and pages |
| Failures | The same, while about one in ten extra requests throws an error, exits or crashes outside the HTTP kernel |
| Rebuild | The same, while a module is installed and uninstalled and all caches are cleared |
| Changes | After one worker makes a change, all four workers know about it. This covers settings, permissions, content, aliases, fields, modules, routes, the theme, the state system, a blocked account and a deleted session |
| Writes | 120 nodes that are saved in parallel are all there, with the right author |
| Batches | Ten batches at the same time keep to their own visitor |

**Controls:** three deliberate faults must be found. A worker that keeps the previous visitor's account, a worker that keeps an old site name, and a file that all requests share, which only goes wrong if requests really overlap.

## Results

All tests pass in both modes. We repeated them with four other seeds and 5,000 requests per run, and the runs for visitors and module changes with 24,000 requests. No visitor got anything that belonged to another one.

The first long runs stopped with errors. The cause was the system and not Drupal, see below. In those runs too, the wrong answers were error pages, never another visitor's data.

**Memory,** with four workers that are never replaced, over 24,000 requests:

| Run | After 10% | At the end |
|---|---|---|
| Visitors | 212 MiB | 215 MiB |
| Module changes, 240 of them | 338 MiB | 363 MiB |

## The limit on database connections

A worker closes its database connection after each request, see [DATABASE.md](DATABASE.md). Linux then keeps the port of that connection for a minute, and has 28,232 ports for this by default. At about 500 to 600 requests per second for a minute, our test ran out of them, and every page that needed the database failed.

- Classic mode opens just as many connections: 4,010 for 4,000 requests in both modes. It did not reach the limit in the same test, because there the database often closes the connection first, and then the port is not kept on the side of PHP.
- With `net.ipv4.tcp_tw_reuse=1`, seven runs of 8,000 requests passed, with at most 13,494 ports waiting. Without it, the fourth run failed.
- We expect that a Unix socket avoids this too, but did not test it.

A busy site in worker mode should use one of these, or keep an eye on the number of ports.

## Still open

- **Memory after module changes** grows slowly, by about 0.1 MiB per change. We have not looked for the cause. Each worker also remembered every page and block address it looked up in a cache. That is fixed, but we have not measured the memory again.
- **Several servers** that share one database.
- **A long run.** The longest one took about a minute.
- **More workers than four,** and contributed modules.

## Running it

```
ddev exec bash .ddev/frankenphp/concurrency.sh /tmp/concurrency
ddev exec bash .ddev/frankenphp/concurrency-seeds.sh /tmp/seeds 5000 101 102
```

`WORKER_ISOLATION_LOOP_MAX=-1` keeps the workers forever. Otherwise each one is replaced after 500 requests.
