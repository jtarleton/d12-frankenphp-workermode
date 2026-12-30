# d12-frankenphp-workermode
Track effort to run D12 safely in FrankenPHP worker mode - See core issue #3626107, #2218651

> **Note:** This is a work in progress and is not ready for production use.

## Layout

- `web/` is Drupal core `main` (12.0-dev) at `90f6de3d`, with its modules, themes and Composer dependencies.
- `.ddev/` runs it with [DDEV](https://ddev.com) and FrankenPHP on PHP 8.5.

Core is versioned here on purpose: the baseline is unmodified, and each patch to core is a separate commit on top of it.

## Install

    ddev start
    ddev exec php .ddev/frankenphp/install-site.php

Then open http://d12-frankenphp-workermode.ddev.site. The accounts are `admin`/`admin` and `editor`/`editor`, for local use only.
