# Drupal core's full test suite

We ran core's own tests against FrankenPHP twice: once in classic mode, where every request starts Drupal again, and once in worker mode. Then we compared the results test by test and looked into every difference.

**Result:** the suite found several real worker bugs, which are fixed, and five tests that our own changes had broken, which are fixed too. In the last run, 29 of 3,485 browser tests still do worse in worker mode. Each of them has an explanation below. One explanation is a real difference that is still open: errors while a page is being sent.

This doesn't show that worker mode is safe. Core's tests rarely ask what one visitor leaves behind for the next. That is what `worker_isolation_test` is for.

## Numbers

Browser and JavaScript tests, 1,555 files and 3,485 tests in each mode:

| | Worker | Classic |
| --- | --- | --- |
| Passed | 3,261 | 3,289 |
| Failed | 50 | 22 |
| Skipped | 174 | 174 |
| Failed in this mode only | 29 | 1 |

- 21 tests fail in both modes. They fail because of this setup, such as the port in the address, or for reasons that have nothing to do with workers.
- The one that failed in classic mode only, `WorkspacesMediaLibraryIntegrationTest`, passed three out of three times when repeated.
- Workers answered 45,756 requests. At least 2,641 tests certainly met a worker that had already served another request.
- **The two columns come from slightly different code.** The worker column is the final code, `05108209`. The classic column is from `8b0ffd40`, two fixes earlier. On the final code, classic mode only repeated the 150 tests of the installer, recipes and database updates. All passed, and they all pass in worker mode too.

Tests that only use the command line never reach a worker, so they ran once: 2,330 files, 25,412 tests, 81 failed, 441 skipped. See [below](#command-line-tests).

**Not run:** the 16 build tests, and any database other than MariaDB.

## What still differs in worker mode

| Tests | Why | Does it matter? |
| --- | --- | --- |
| 16 | The test changes `settings.php`. A worker has already read it. | **Yes.** Restart the workers after each change. |
| 3 | The test opens an address right after creating it. Drupal rebuilds its list of addresses just after the response, and another worker can answer before that is done. Classic mode has the same gap if the rebuild is slow. | A little. It is a short moment. |
| 3 | `BigPipeTest`. In two, an error occurs while the page is being sent. PHP reports it, not Drupal. In the third, the test module counts in a static variable. | **The first two: yes.** Still open. Keep `display_errors` off. |
| 3 | `StackSessionHandlerIntegrationTest` and `ErrorHandlerTest`: the test modules expect a fresh start for each request. | No |
| 1 | `UncaughtExceptionTest` counts the lines of a stack trace. A worker adds a few. | No |
| 3 | Performance tests. The module that counts queries never empties its list. With an emptied list, a worker makes the same queries for a node page and 5 to 20% fewer cache reads. | No |

We checked the first two rows by running those tests again with one worker that restarts when `settings.php` changes. All 19 pass.

## Worker bugs it found

They share one cause: **a worker keeps a copy of something that another worker or the command line has changed.** Every fix empties that copy between requests. Each one has a test that fails in worker mode without the fix and passes in both modes with it.

- **Access:** a user who lost the right to see all content, given by a node access module, could still see it.
- **New fields, menus, plugins, routes and languages** stayed unknown to the other workers. A value saved in a new field came back empty.
- **Locks** could stay after a page called `exit()`, and locks that last longer than a request were remembered wrongly.
- **The previous visitor's request** stayed on the request stack if a page failed while it was being sent.
- **Cache lookups:** a worker remembered every page and block it had not found. It ignored copies that other workers stored later, skipped deleting them, and its list grew with each new address.
- **Smaller ones:** embedded videos got the size of an earlier request, Views did not offer new fields, a custom exception handler was ignored, and a service kept the first time it had been asked for.

## What we broke ourselves

Five command-line tests pass on unmodified core and failed with our changes, also in classic mode: `HelpTopicTest`, `RecipeEventsTest`, `StageEventsTest` and two cases of `StageConflictTest`. Commit `05108209` fixes them.

- **Services emptied too early.** The container that the installer and kernel tests use also emptied services that were still in use. Normal pages use another container and were not affected.
- **Copied listeners.** Symfony copies the definition of a service that is configured by its interface, including the objects in it. The event dispatcher then called a copy of a listener.

We had only run the tests of the directories we touched, and concluded that nothing else failed.

## Command-line tests

Of the 81 failures, 14 come from this repository:

- The 12 known failures that the [README](../README.md) describes.
- Two in `ComposerIntegrationTest`, because this repository has its own `composer.lock` and `.gitattributes`.

The other 67 fail on unmodified core in this setup too:

- 64 are tests of Package Manager. About 50 of them fail at random, because the module logged a warning during the test. We repeated the 36 affected test files three times on both versions: 167 of 807 test runs failed with our changes, and 167 of 807 on unmodified core. Four tests that had failed each time with our changes only were run eight more times: 8 failures with our changes, 11 without. We have not looked for the cause of the warning.
- 3 others fail the same way with and without our changes.

## What the extra resets cost

130 services are now emptied between requests. In our measurements that cost up to 0.75 ms on a page that takes 5 to 7 ms.

## Limits

- One computer, MariaDB, no contributed modules.
- PHPUnit starts a new site for each test, with two workers. Long-lived workers are not tested here.
- A test that passes in both modes can still hide a leak if it never looks for one.

## Run it again

It needs the DDEV project and takes about three hours on 6 processors. On the host:

```bash
bash .ddev/frankenphp/suite/up.sh fixed     # a throwaway copy of the code, and a database in memory
docker run -d --name suite-chrome --network ddev-d12-frankenphp-workermode_default --shm-size 2g \
  -e SE_NODE_MAX_SESSIONS=6 -e SE_NODE_OVERRIDE_MAX_SESSIONS=true selenium/standalone-chromium
docker exec suite-fixed bash .ddev/frankenphp/suite/all.sh /var/www/html/results/full
docker exec suite-fixed php .ddev/frankenphp/suite/compare.php /var/www/html/results/full
```

`all.sh` continues where it stopped. To repeat single files, give `run.sh` a list of lines such as `worker core/modules/node/tests/src/Functional/NodeEditFormTest.php`. With `SUITE_ADMIN=1 SUITE_WORKERS=1` and the patch of `restart-patch.php`, a test restarts its worker after it changes `settings.php`. Apply that patch in the throwaway copy only.

`retained.php` and `unreset.php` search for services that keep something between requests: one watches running pages, the other reads the code.
