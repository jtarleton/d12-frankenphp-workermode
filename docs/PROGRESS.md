# Drupal in FrankenPHP worker mode: progress log

**Last updated:** 1 January 2027, at commit `1b3dfced`

**Status:** the experiment works in our tests. It is not ready for production.

This log records the problem, what we changed, how we checked it, how we worked and what is left. It is also the source material for a blog article.

- [Where things stand](#where-things-stand)
- [The problem](#the-problem)
- [What existed before us](#what-existed-before-us)
- [The solution](#the-solution)
- [Verification](#verification)
- [How we worked](#how-we-worked)
- [What we got wrong](#what-we-got-wrong)
- [Open problems and next steps](#open-problems-and-next-steps)
- [Material for the article](#material-for-the-article)
- [Sources and credits](#sources-and-credits)

## Where things stand

**The goal:** run Drupal 12 safely in FrankenPHP worker mode, and get the fixes into Drupal core.

"Safely" means that a request handled by a long-running worker gets the same response as a request handled by a new PHP process.

We sent 18 page requests through one long-lived kernel and compared each response with the same request in a new process. This is Drupal `main` on PHP 8.5:

| Code | Wrong responses |
|---|---|
| Unmodified core (`4ebb9d4f`) | 18 of 18 |
| Core with all the upstream patches (`51ec66fe`) | 18 of 18 |
| Core with everything in this repository (`489c81b5`) | **0 of 18** |

The second row looks worse than it is. Fixing one bug in the admin theme brings it down to 8 of 18.

These numbers come from a simulated worker, not from FrankenPHP. See [Limits](#limits).

On a real FrankenPHP worker, `check-leaks.php` passed all 18 of its checks with this repository's code. See [the output](#the-leak-check-on-frankenphp). Both tests happen to have 18 parts, but they check different things.

## The problem

### One process, many requests

With PHP-FPM, PHP throws away all application state after each request. Drupal was written with that guarantee.

In worker mode, Drupal boots once and then handles many requests in the same process. That saves the boot time. It also means that anything kept in a service property or a static variable is still there when the next person's request arrives.

FrankenPHP also has a classic mode, which boots Drupal for each request as PHP-FPM does. Classic mode doesn't have the problems below.

### Three kinds of bug

**1. State of one request reaches the next.** This is the dangerous kind. On unmodified core, in our simulation:

- An administrator opened `/admin/content`. The next request was anonymous and got the same page, as user 1, with status 200. It should have been a 403.
- The page cache then stored that page. An anonymous request for `/user/login` got the admin content list.

**2. The worker misses changes made elsewhere.** Another process renamed a node and the site. The worker kept showing the old values. It also didn't notice a newly installed module.

This kind is easy to overlook, because nothing leaks between users. Other workers, Drush and cron all change data behind a worker's back.

**3. Memory is never released.** Core kept every `Request` object alive. After 30 requests, all 30 were still in memory.

### Why not reset everything?

`DrupalKernel::resetContainer()` looks like the simple answer. It isn't, for two reasons:

- **It isn't safe.** It restores the current user on purpose. With a full container reset between requests, the anonymous visitor still got `/admin/content` as user 1.
- **It isn't faster.** It took about as long as booting a new kernel. See [Timing](#timing).

So services have to stay in memory, and each one has to drop the state that belongs to a request.

## What existed before us

Drupal core has discussed this since 2014 in [#2218651](https://www.drupal.org/project/drupal/issues/2218651). Drupal 11.4 adopted Symfony Runtime, which already contains a FrankenPHP worker loop. What's missing is core code that is safe to run in it.

**ptmkenny did most of the groundwork.** They found the leaks by running their own site's test suites in worker mode, opened core issues for them, and published the patches in [drupal_frankenphp_worker_mode](https://github.com/ptmkenny/drupal_frankenphp_worker_mode). This repository builds on that work.

Their prototype keeps all services and resets a fixed list of 35 of them inside `DrupalKernel`. [#3626107](https://www.drupal.org/project/drupal/issues/3626107) asks for something better: let each service declare its own reset method.

### Issue status

Read on 30 December 2026.

| Issue | Subject | Status |
|---|---|---|
| [#3626107](https://www.drupal.org/project/drupal/issues/3626107) | Let services declare a reset method | Active, unassigned, no merge request |
| [#3494917](https://www.drupal.org/project/drupal/issues/3494917) | Reconnect when the database connection goes away | Needs review |
| [#3626158](https://www.drupal.org/project/drupal/issues/3626158) | Static `Settings` in the default admin theme | RTBC |
| [#3626370](https://www.drupal.org/project/drupal/issues/3626370) | Renderer keeps requests in memory | Needs review |
| [#3626322](https://www.drupal.org/project/drupal/issues/3626322) | Stale `isFrontPage()` result | Needs review |
| [#3626371](https://www.drupal.org/project/drupal/issues/3626371) | Session state after a destroyed session | Needs work |
| [#3050383](https://www.drupal.org/project/drupal/issues/3050383) | Page cache and multiple main requests | Needs work |
| [#3594651](https://www.drupal.org/project/drupal/issues/3594651) | Reset HTML IDs after a request | Postponed |

We didn't check the status of #3437187, #3150721, #3625990, #3625995, #3626324, #3626372 and #3648034.

## The solution

`web/` starts as unmodified core `main` at `90f6de3d`. Every change is a separate commit on top. `git log 4ebb9d4f..main` gives the source and purpose of each one.

| Layer | What it is |
|---|---|
| 12 merge requests | From drupal.org, by ptmkenny and mglaman |
| 7 prototype patches | From ptmkenny's repository |
| 3 custom fixes | Admin theme, navigation, dynamic page cache |
| The `kernel.reset` tag | Our implementation of #3626107 |
| Lock fix | Locks are released when a request ends |

### The `kernel.reset` tag

Commit `975710be`. `patches/3626107-reset-services.patch` is the same change for unmodified core.

A service names the method that drops its request state:

```yaml
current_user:
  class: Drupal\Core\Session\AccountProxy
  arguments: ['@event_dispatcher']
  tags:
    - { name: kernel.reset, method: reset, priority: -100 }
```

Before each main request after the first, the kernel calls that method on every tagged service that was used. The service keeps its instance, so services that hold a reference to it stay valid.

The design choices, and why:

| Choice | Reason |
|---|---|
| Use Symfony's tag name and attributes | Services from Symfony components work unchanged. |
| Reset before the next request, not in `kernel.terminate` | That event doesn't fire on a page cache hit. We measured 0 calls. |
| Mark the kernel for a reset before it handles a request | The reset also happens when a request throws and `terminate()` is never called. |
| Skip services that were never used | A reset must not create services. |
| Reset at the outermost request only | A subrequest must not clear the state of its main request. |
| Order by priority | Cache tag checksums go first. The current user goes last, because its listeners read configuration. |
| Call every method even if one fails, then throw | One failure must not leave the rest dirty, and the next request must not run on unclean state. |
| Require an explicit method name | See the trap below. |
| Fail the container build if the method attribute is missing | A silent gap here could be a data leak. |

**Trap: existing `reset()` methods.** Some core classes have a `reset()` that clears shared data, not only memory. `ExtensionList`, `RouteProvider` and the theme `Registry` delete or invalidate caches. `AssetQueryString` writes a new query string to state. Calling these for every request would empty caches for the whole site. `state` had the same problem: `resetCache()` deletes the shared cache item, so the tag uses `reset()`.

Autoconfigured services that implement Symfony's `ResetInterface` get the tag automatically.

**Trap: decorated services.** When a service is decorated, Symfony moves its tags to the decorator. In core, `path_alias` decorates `path.matcher`, so the tag would end up on a class that may not have the method, and the inner service would never be reset. `KeepResetTagsPass` keeps the tag where it was declared.

### Three custom fixes

These needed no new API. All three store state in a `WeakMap` keyed by the request, as core's `CurrentPathStack` already does.

**Default admin theme (`e5b27328`).** `Helper` kept form state in three static variables inside its methods. Nothing outside a method can reset those. After a node edit form, later pages kept its layout, even the login page:

```html
<body class="edit-form path-user">
```

**Navigation (`66879dda`).** `NavigationRenderer` kept the local tasks of the first page it rendered. An administrator looking at node 2 got a Delete link for node 1. This fix only works together with a reset of `LocalTaskManager`, which has the same bug one layer down.

**Dynamic page cache (`f270bbf6`).** `DynamicPageCacheSubscriber` stored every request in an `SplObjectStorage`, which keeps its keys alive.

```php
// Before.
$this->requestPolicyResults = new \SplObjectStorage();
// After. Holds whether the policy denied caching, not the policy result.
$this->requestPolicyResults = new \WeakMap();
```

The second comment matters. The policy result can be `NULL`, and `isset()` is false for a `NULL` value in a `WeakMap`. Replacing only the class would have turned off dynamic page caching for those requests, without any error.

### Lock fix

Commit `ea0de86b`. `DatabaseLockBackend` registers its cleanup as a shutdown function once, when it is created. In a worker, that covers only the first request. Later requests kept their locks until they expired.

### Batch fix

Commit `9e5ad513`, merged on 1 January 2027.

`batch_get()` keeps the current batch in a static variable, and nothing resets it. Its comment says that this is on purpose. `BatchStorage::load()` checks that a batch belongs to the session of the user, but `/batch` only calls it when there is no batch in memory. In a worker, there can be one from an earlier request.

In the simulation, an administrator started a batch. Then a visitor who wasn't logged in opened `/batch` with a made-up ID:

| Request by the visitor | New process | Worker without the fix | Worker with the fix |
|---|---|---|---|
| `op=start` | 404 | 200, the administrator's progress page | 404 |
| `op=do` | 404 | 200, runs 5 of the 10 steps | 404 |

`_batch_queue()` has a similar problem. If a batch that runs within one request fails halfway, its remaining steps stay in memory. The next request ran one of them instead of its own.

The kernel now forgets both before each main request. The administrator's batch still runs to the end, because each request loads it from the database.

**On FrankenPHP**, 1 January 2027: `isolation.sh` runs nine batch scenarios with the real `index.php`, in classic mode and with one worker. Each run has its own test site on MariaDB. Each response names the worker that sent it, so a restart can't hide a leak.

| Code | Classic mode | Worker |
|---|---|---|
| Without the fix (`489c81b5`) | 0 violations | 53 violations |
| With the fix (`1b3dfced`) | 0 violations | 0 violations |

The harness can also leak a batch on purpose. The worker run then reports it, and the classic run doesn't.

### Uncaught error fix

An error that the HTTP kernel doesn't catch, for example in a middleware, escapes `DrupalKernel::handle()`. PHP then calls Drupal's exception handler, which logs the error, answers with 500 and ends the process. FrankenPHP doesn't call that handler and keeps the worker. So `terminate()` never ran, and the shutdown functions of the request ran during the next one, as the next visitor.

The visitor got a PHP error with status 200, because DDEV displays PHP errors. With `display_errors` off, it was an empty page with status 500. The cleanup went wrong in both cases.

In a worker, the kernel now calls the exception handler itself and ends the process. FrankenPHP starts a new worker.

We compared 13 endings in classic mode and with one worker, with PHP errors displayed. With `display_errors` off, all 13 pass too, and every status is the same as in classic mode:

| Ending | Before the fix | With the fix |
|---|---|---|
| Error or exception outside the HTTP kernel | status 200, cleanup ran as the next visitor | as in classic mode |
| Error in a middleware, before the kernel | status 200 | as in classic mode |
| Error in a controller, HTTP exception, `exit`, memory limit, timeout, `kernel.terminate`, shutdown function | no leak | no leak |
| Error while sending | no leak, but status 200 instead of 500 | the same, still open |
| Visitor disconnects | no leak, but the worker finishes the request and classic mode stops it | the same |

Keeping the worker and cleaning up also passed. We measured both, with the median of 25 errors:

| | Request after an error | Burst of 90 errors and 30 pages |
|---|---|---|
| Keep the worker | 0.9 ms | all answered correctly |
| Replace the worker | 3.0 ms | all answered correctly |
| Classic mode | 3.0 ms | all answered correctly |

We replace it. That is what PHP does, and nothing has to trust a half-finished request.

The tests are in `worker_probe`. Core has no test for this yet, because the fix ends the process.

### Services that reset themselves

The prototype had a list of 18 services in `DrupalKernel`. It called their reset methods, or set their properties from outside. That list is gone. Each service now has its own method with the tag.

Looking for more services like these, we found leaks that the list didn't cover. All of them happened in a worker and not in classic mode:

| What a request kept | What the next visitor got |
|---|---|
| The active workspace | An anonymous visitor saw the unpublished page of an editor's workspace. |
| "No workspace" | An editor saw the live page, and **an edit changed the live page** instead of the workspace. |
| The language of plugin managers, Views data, and labels of content types and view modes | Labels in the language of an earlier visitor. |
| The list of languages | The old name of a language that another process had changed. |
| The request in the media library | The access check read the parameters of an earlier request. |
| Configuration read in a constructor | The old page cache time. JSON:API still accepted write requests after someone turned on read-only mode. |

The rules we used:

- A service whose `reset()` only clears memory implements Symfony's `ResetInterface`.
- If `reset()` also clears a shared cache, the tag uses a separate method, `resetRequestState()`.
- A service that kept a request or configuration object no longer does. It gets it when it needs it.
- Plugin managers that cache by language create a new cache key after a reset. They can't do that during the reset, because the language isn't known yet.

`StateIsolationTest` compares both modes with real requests. `RequestStateResetTest` puts an old value in the properties of 34 services and checks that a reset removes it. With the resets turned off, it reports every one of them.

**The cost:** `reset-cost.php` alternates between the old list and all the resets in one process, 300 times for each page, on the command line. The dev site uses 11 of the added resets, and doesn't have workspaces.

| Anonymous page | Old list | Now |
|---|---|---|
| `/node/1` | 4.92 and 5.13 ms | 5.05 and 5.23 ms |
| `/user/login` | 4.33 and 4.39 ms | 4.35 and 4.38 ms |

These are the medians of two runs.

**For subclasses:** some protected properties with configuration or a request are gone, such as `$config` in `HtmlResponseAttachmentsProcessor`. A class that extends one of these needs a change.

### Static variables

Resetting the services doesn't clear static variables, static properties or PHP settings. `statics.php` lists them all: core had 50 static variables and 86 static properties. [STATICS.md](STATICS.md) has the review.

18 kinds of leftover state failed a test in the worker and passed in classic mode. All of them are fixed. The worst one: the second time somebody rebuilt the content permissions in the same worker, Drupal deleted them, started nothing, and reported success. Every published page then answered with 403.

Five more fixes come from reading the code, without a test that failed first. STATICS.md names them, and what is still open.

**For subclasses:** `TranslateFormBase::$filterValues` is gone, and `$ajaxTriggerButtons` in `ViewsFormAjaxHelperTrait` is now a `WeakMap`.

### The database connection

After a lost connection, the next visitor got an error 500 and the worker ended. A connection that survived passed on open transactions, temporary tables, locks and settings. The kernel now closes the connections at the end of each request, and they open again when needed. It never repeats a statement. [DATABASE.md](DATABASE.md) has the tests and a comparison with the upstream proposal.

### Several workers

Four workers with up to 16 requests at once gave every visitor their own data, also during crashes and module changes. At about 500 requests per second, the system ran out of ports for database connections. [WORKERS.md](WORKERS.md) has the details and the remedy.

## Verification

### Who checked what

| Check | Where it ran |
|---|---|
| Worker comparison, stale data, memory, timing | Simulated worker, PHP 8.5.14, SQLite, no FrankenPHP |
| Core unit and kernel tests | PHP 8.5.14, SQLite |
| `check-leaks.php` against a running FrankenPHP worker | James's DDEV site, FrankenPHP 1.14.3, PHP 8.5, one worker |

### The worker comparison

The test sends requests through one `DrupalKernel` in one process, as Symfony's `FrankenPhpWorkerRunner` does. For each request it compares the status, the user and the HTML with a new process.

- **18 requests**, mixing an administrator and an anonymous visitor: content list, nodes, node form, profile, login, password reset, front page, a missing page, and URLs with a pager and a destination.
- **Cold caches.** The page, dynamic page and render caches are emptied before each request.
- **A control.** Every request also runs twice in new processes. Those must match, or the comparison itself is broken. The control was 0 of 18 in every run listed here.

Each variant ran twice, with the same result. `compare-worker.php`, the tidied version in this repository, was then run on all seven and gave the same counts.

| Code, on `main` | Wrong | Old requests in memory |
|---|---|---|
| Unmodified core | 18 of 18 | 30 of 30 |
| Only the `kernel.reset` patch | 18 of 18 | not measured |
| Upstream patches | 18 of 18 | 30 of 30 |
| Upstream, plus the navigation fix | 17 of 18 | not measured |
| Upstream, plus the admin theme fix | 8 of 18 | not measured |
| Upstream, plus both | 0 of 18 | not measured |
| This repository | 0 of 18 | 1 of 30 |

Memory stayed at 13.6 to 13.7 MB over 60 requests with this repository's code.

The `kernel.reset` patch alone doesn't lower the count. It provides the mechanism and tags the core services that hold users, configuration and caches. Many other leaks need the upstream patches.

### Changes made by another process

| Change | Unmodified core | This repository |
|---|---|---|
| Node title | stale | seen |
| Site name | stale | seen |
| Module installed | not noticed | noticed |

### The leak check on FrankenPHP

James ran this on 30 December 2026 at 14:30 CST, at commit `489c81b5` with no uncommitted files.

```
Server:  FrankenPHP v1.14.3 PHP 8.5 Caddy v2.11.9, worker /var/www/html/web/index.php 1
Command: ddev exec php .ddev/frankenphp/check-leaks.php

ok   editor can log in
ok   editor session is used
ok   worker keeps running
ok   anonymous request after editor runs as anonymous
ok   container is kept between requests
ok   local tasks on node 1 link to node 1
ok   local tasks on node 2 link to node 2
ok   local tasks on node 1 link to node 1
ok   node edit form has its own layout
ok   edit form layout does not reach the next page
ok   configuration of another process is used
ok   content of another process is used
ok   state cache survives between requests
ok   deliberate failure happened
ok   anonymous request after a failed editor request is anonymous
ok   failed request is not left on the request stack
ok   lock of a request is released before the next one
ok   memory is stable over 100 requests
     memory growth: 0.0 KiB per request, 22.1 MiB in use
All checks passed
Exit code: 0
```

This is one worker that gets one request at a time. The script looks only for the leaks it lists. The memory check repeats a single page, the login form for anonymous visitors. We haven't run the script on unmodified core in FrankenPHP.

### Core tests

These are the suites from `suites.sh`, without its functional worker test, which was skipped here.

| Code | Tests | Result |
|---|---|---|
| Unmodified core | 201 | all pass |
| Core with only the #3626107 patch | 209 | all pass |
| Upstream patches | 224 | 9 fail |
| This repository | 231 | 12 fail |

The three custom fixes, on unmodified core: 10 new tests pass, and so do all 55 unit and kernel tests of the three components. Without the fixes, the new tests fail where they should.

**The 9 upstream failures:**

| Count | Test | Cause |
|---|---|---|
| 3 | `SessionManagerTest` (2), `WeakSessionHandlerTest` | The mock expects a call to `isCli()` that never comes |
| 2 | `DrupalKernelTest::testMimeGuesserContainerLifetime` | `missing.jpeg` isn't readable |
| 1 | `DrupalKernelThemeResetTest` | No `hash_salt` in the test settings |
| 1 | `DrupalKernelRouterResetTest` | Container not initialized. This test now covers the router itself, and passes |
| 1 | `DrupalKernelTest::testResetForNextRequest` | Compared strings differ |
| 1 | `DrupalKernelRequestStackTest` | Gets NULL where a request is expected |

**The other 4** are our tests for the tag. They expect the kernel not to reboot between requests, but the prototype reboots it in these tests. They pass on unmodified core.

Replacing the list in the kernel fixed `DrupalKernelRouterResetTest`, so 12 tests still fail. `related.sh` runs 8,422 unit and kernel tests of the changed components. The same 12 fail, and nothing else.

The batch fix adds three tests. All three fail without it. The rest gives the same result as on `main`: the same 13 tests fail. Drupal's own browser tests for batches pass too (12 tests), but they don't use a worker.

### Timing

Median response time over four administrator pages, on `main`, in two runs:

| Between requests | Time |
|---|---|
| New kernel | 36 to 38 ms |
| Full container reset | 37 to 40 ms |
| This repository | about 26 ms |

That is roughly 30% less. Treat it as a hint, not a benchmark. The "new kernel" case runs in a warm PHP process, so it isn't PHP-FPM.

For comparison, ptmkenny reports that their Behat suite went from 2 hours with nginx and PHP-FPM to 1 hour 44 minutes in worker mode. They call these numbers unreliable too.

### Limits

- The simulation uses PHP's built-in server. It can't find problems in FrankenPHP itself, in threads or under load.
- `check-leaks.php` uses one worker and one request at a time. [WORKERS.md](WORKERS.md) covers several workers.
- It covers `GET` requests and one login. Logout and other form submissions aren't covered.
- BigPipe doesn't take part, because its flushing breaks the simulation. `compare-worker.php` skips it, even when the module is installed.
- The first version requested `/search/node`, which returns a 404 on the test site. `compare-worker.php` requests `/admin/people` instead.
- `compare-worker.php` has only run on SQLite so far, not on the MariaDB database that DDEV uses.
- No contrib modules, translations or multisite.
- The full core test suite has run in both modes since. See [SUITE.md](SUITE.md).

### Reproduce it

On the running site:

```
ddev exec php .ddev/frankenphp/cli.php "\Drupal::service('module_installer')->install(['worker_probe']);"
ddev exec supervisorctl restart webextradaemons:frankenphp
ddev exec php .ddev/frankenphp/check-leaks.php
ddev exec bash .ddev/frankenphp/suites.sh
```

For the worker comparison, on the site that `install-site.php` creates:

```
ddev exec php .ddev/frankenphp/compare-worker.php
```

The two scripts do different jobs. `check-leaks.php` tests the running FrankenPHP worker for leaks we already know. `compare-worker.php` compares whole pages in a simulated worker, so it can find leaks nobody has listed yet.

The scripts that measured stale data, memory and timing in the simulation aren't included. `check-leaks.php` covers stale data and memory on the real worker. The timing script was too rough to keep.

## How we worked

James set the direction and made the decisions. Claude, an AI assistant, did the research, wrote the prototypes and ran the tests.

| When | What happened |
|---|---|
| May and August 2026 | First looks at Drupal on FrankenPHP. The advice both times was to use classic mode. |
| 26 September | ptmkenny opens #3626107. |
| 30 December, 8:37 | It starts with a question: "is frankenPHP different than FPM". |
| 8:40 | "Is that something we can work on?" We read the core issues. |
| 9:03 | We study #3626107. First prototype and first leak test, on 11.x. |
| 9:17 | We read ptmkenny's code. It's far ahead of ours, so we drop our prototype and look for what theirs is missing. |
| 9:41 | Three small patches with tests, for bugs that weren't on their list. |
| Until 11:42 | This repository: DDEV with FrankenPHP on PHP 8.5, all upstream patches, the `kernel.reset` tag, the lock fix and a leak check for the live worker. |
| From 11:41 | PHP 8.5 built from source, so everything could be tested on `main`. This log. |

The work before 11:42 happened in a separate session. This log describes it from its commits, which were all written between 11:34 and 11:42. They show the result, not the order in which it was found.

### What worked

- **Reproduce first.** We wrote no fix before we could show the bug.
- **Compare with a new process.** That finds bugs nobody thought to look for. Reading code would probably not have found the navigation bug. It only covers the pages it requests, though. The batch leak came from reading the code.
- **Read the work of others before writing more.** It saved us from publishing a weaker copy.
- **Keep the baseline clean.** With unmodified core in the first commit, "did we break this?" has an answer.
- **Test the test.** We ran each new test against the old code, and against the tempting wrong fix.

## What we got wrong

These are worth keeping. They make the better story.

1. **"No wrong responses."** Our first test said the first prototype was clean. Warm caches were hiding the leaks. With cold caches, 9 of 18 responses were wrong, and anonymous visitors saw an administrator's Edit link. The same code still shows only 1 wrong response with warm caches.
2. **A plan that repeated existing work.** We had planned four merge requests before reading ptmkenny's repository. Most of that already existed.
3. **"The navigation fix stands alone."** It doesn't. `LocalTaskManager` had the same bug underneath.
4. **"It's a one-line change."** Swapping `SplObjectStorage` for `WeakMap` would have quietly turned off dynamic page caching for some requests.
5. **Noise that looked like leaks.** Random form tokens made identical pages look different. The control run exposed it.
6. **"The fix breaks the administrator's own batch."** It didn't. PHP's built-in server keeps the session ID between requests, so the visitor in our simulation overwrote the administrator's session. FrankenPHP clears that ID. The simulation does too now.
7. **"Revoked access stays."** We saw that nothing in the service file resets the entity type manager, which keeps access results, and expected a leak. There is none: that service gets the tag automatically. The test was worth writing anyway.
8. **"Other workers know about a change at once."** Not for new fields, menus, plugins, routes and languages. The full test suite showed it.
9. **"The leftover search is clean."** Our search for leftovers listed the cache lookups that a worker never forgets. We read past the line, and found it again through a performance test.
10. **"The same 12 tests fail, and nothing else."** True for the directories that `related.sh` runs. The full suite had five more, all broken by our own changes to core.
11. **"The patches are clean."** They were on 11.x, the only version we could run that morning. On `main`, PHPStan found two errors in the new tests.

## Open problems and next steps

### In this repository

- [x] Run `check-leaks.php` on the FrankenPHP worker and record [the output](#the-leak-check-on-frankenphp).
- [ ] Run `check-leaks.php` on unmodified core in FrankenPHP, to show that the checks fail without the fixes.
- [x] Check batch jobs. They leaked, see [the batch fix](#batch-fix).
- [x] Merge `fix/batch-leak`, then run `check-leaks.php` again. All 19 checks pass on FrankenPHP.
- [x] Clean up after an error outside the HTTP kernel. See [the fix](#uncaught-error-fix).
- [ ] Write a core test for that fix.
- [ ] If PHP displays errors, answer with 500 after an error while sending. Symfony's runner sends the response, so the kernel can't catch it.
- [ ] Test batches with the installer, `update.php`, Drush, and visitors who disconnect. Several workers are done.
- [x] Look for other `static` variables in functions. See [the statics](#static-variables).
- [ ] Test the [open statics](STATICS.md#still-open), and the packages in `vendor/`.
- [x] Fix the PHPStan errors in `NavigationRendererTest` and `HelperTest`.
- [ ] Replace the patch for #3626158. We use !17257. The issue now lists !17486 as the current approach.
- [x] Move the remaining 18 services from the fixed list in `DrupalKernel` to the tag. See [the change](#services-that-reset-themselves).
- [x] Run `check-leaks.php` again with that change, after rebuilding the caches. All 19 checks pass on FrankenPHP.
- [x] Measure what the extra resets cost: about 0.1 ms for an anonymous article page that takes 5 ms, and nothing measurable for the login page.
- [ ] Measure the same for signed-in pages and multilingual sites.
- [x] Check what workers do with plugin definitions, theme registries and permissions that another process changes. They kept old copies. See [SUITE.md](SUITE.md).
- [ ] Resolve the 12 failing tests.
- [x] Add the worker comparison as `compare-worker.php`.
- [ ] Run `compare-worker.php` in DDEV, on MariaDB.

### On drupal.org

- [ ] Open issues for the three custom fixes, the lock fix and the batch fix. We found no existing issues for the three fixes. For the batch fix we did one web search, and we haven't searched for the lock fix.
- [ ] Offer the tag on #3626107. It applies to unmodified core and its tests pass.
- [x] Recover from a lost database connection, and compare with #3494917. See [DATABASE.md](DATABASE.md).
- [x] Reset the settings, temporary tables and named locks of a database connection.
- [ ] Test the `database.replica` service after a visitor saves something.

Before posting anything there:

- Drupal's [AI policy](https://www.drupal.org/docs/develop/issues/issue-procedures-and-etiquette/policy-on-the-use-of-ai-when-contributing-to-drupal) requires disclosure when AI wrote a significant part of the code or text. Post in your own words, and be ready to explain every line.
- Core's `AGENTS.md` discourages AI-written issue text and doesn't allow AI credit trailers in commit messages. The commits here have them, so remove them from anything sent to core.
- Run `core/scripts/dev/commit-code-check.sh`.

### Not looked at yet

- A long run with several workers. [WORKERS.md](WORKERS.md) has the short ones.
- Logout, form submissions, file uploads and BigPipe.
- Contrib modules, which can have all the same bugs.
- Multisite. The kernel picks the site when it boots, not for each request.
- A real comparison with PHP-FPM.

## Material for the article

**The angle:** for 25 years, Drupal could assume that PHP forgets everything after each request. What breaks when it doesn't, and how do you find out?

**Moments that carry the story:**

1. A visitor who isn't logged in opens the login page and gets the admin content list.
2. The obvious fix, resetting everything, is no faster and still leaks the user.
3. Our first test says everything is fine. It's wrong, because the cache was hiding the bugs.
4. We find that someone has already done most of the work, and change the plan.
5. A Delete link on one page that points at a different page.
6. The one-line fix that would have quietly turned off a cache.

**A possible outline:** what worker mode is, the login page example, three kinds of bug, why a full reset fails, the tag, how we tested it, what we got wrong, what's left.

**Claims to avoid:**

- "Drupal supports worker mode." It doesn't.
- "30% faster" without saying how it was measured.
- "No leaks." We found none in 18 simulated requests and the 18 checks on FrankenPHP.
- Anything that presents the groundwork as ours. ptmkenny did most of it.

**Still needed:**

- [x] Output of the leak check on real FrankenPHP.
- [ ] A fair benchmark: the same machine and site, with PHP-FPM, classic mode and worker mode.
- [ ] James's own account of the session before 11:42: what was tried, what failed, and why the tag ended up like this.
- [ ] A heads-up to ptmkenny before publishing.

## Sources and credits

- [ptmkenny/drupal_frankenphp_worker_mode](https://github.com/ptmkenny/drupal_frankenphp_worker_mode), read at `23e737a`: prototype, patch list and most of the upstream merge requests. GPL-2.0-or-later.
- mglaman: the page cache merge request for #3050383.
- [#2218651](https://www.drupal.org/project/drupal/issues/2218651), the parent issue for persistent app servers.
- [#3626107](https://www.drupal.org/project/drupal/issues/3626107), the reset method for services.
- [ddev/ddev-frankenphp](https://github.com/ddev/ddev-frankenphp), the basis of the DDEV setup.

The statuses in this log come from drupal.org pages read on 30 December 2026. They will go out of date.

Generated with the help of an LLM.
