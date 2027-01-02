# d12-frankenphp-workermode
Track effort to run D12 safely in FrankenPHP worker mode - See core issue #3626107, #2218651

> **Note:** This is a work in progress and is not ready for production use.

The [progress log](docs/PROGRESS.md) explains the problem, the solution, how it was tested and what is left.

## Layout

- `web/` is Drupal core `main` (12.0-dev) at `90f6de3d`, with its modules, themes and Composer dependencies.
- `.ddev/` runs it with [DDEV](https://ddev.com) and FrankenPHP on PHP 8.5.

Core is versioned here on purpose: the baseline is unmodified, and each patch to core is a separate commit on top of it.

## Install

    ddev start
    ddev exec php .ddev/frankenphp/install-site.php

Then open http://d12-frankenphp-workermode.ddev.site. The accounts are `admin`/`admin` and `editor`/`editor`, for local use only.

## Worker mode

`main` runs in worker mode with all patches. To see the unmodified baseline, check out commit `4ebb9d4f`.

After changing PHP code, restart the worker:

    ddev exec supervisorctl restart webextradaemons:frankenphp

After pulling changes to core, rebuild the caches first. An old cached container doesn't know which services to reset, so requests can leak:

    ddev exec 'php .ddev/frankenphp/cli.php "drupal_flush_all_caches();"'

Check the running worker for state that leaks between requests:

    ddev exec php .ddev/frankenphp/cli.php "\Drupal::service('module_installer')->install(['worker_probe']);"
    ddev exec supervisorctl restart webextradaemons:frankenphp
    ddev exec php .ddev/frankenphp/check-leaks.php

Run the related core tests with `ddev exec bash .ddev/frankenphp/suites.sh`.

Compare batches, abnormal endings, workspaces, languages, access and configuration in worker and classic mode, each on its own test site:

    ddev exec bash .ddev/frankenphp/isolation.sh /tmp/isolation

Run the unit and kernel tests of everything the resets touch, in about four minutes:

    ddev exec bash .ddev/frankenphp/related.sh /tmp/related

## Changes to core

Run `git log 4ebb9d4f..main` for the source and purpose of each one.

- 12 merge requests from drupal.org, by ptmkenny and mglaman.
- 7 patches from [ptmkenny/drupal_frankenphp_worker_mode](https://github.com/ptmkenny/drupal_frankenphp_worker_mode).
- 3 custom patches: default admin theme, dynamic page cache and navigation.
- A fix that keeps a batch and its queue from reaching the next request.
- A fix that replaces the worker after an error that nothing caught.
- Resets for services that kept the workspace, language, tabs or other data of a request. They replace the prototype's fixed list in `DrupalKernel`.
- Services that kept configuration now read it when they need it.
- An implementation of [#3626107](https://www.drupal.org/project/drupal/issues/3626107), a lock fix and a test update. `patches/3626107-reset-services.patch` is the version for unmodified core.

The custom changes were made with AI assistance (Claude).

## Known problems

- `suites.sh` reports 12 failures. Eight also occur with only the merge requests and prototype patches. Four are new tests for #3626107 that expect the kernel not to reboot, which the prototype does.
- Other services may still keep request data. The search so far was a script and a review, not a full inventory.
- If PHP displays errors, an error while a response is being sent gives status 200 in a worker and 500 in classic mode. With `display_errors` off, both give 500.
- The 16 build tests of core were not run. Everything else was, the browser tests in both modes: see [the full test suite](docs/SUITE.md).
- A worker reads `settings.php` once. Restart the workers after changing it.
