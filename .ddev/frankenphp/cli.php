<?php

/**
 * @file
 * Runs PHP code in a booted Drupal site. Local development only.
 */

declare(strict_types=1);

use Drupal\Core\DrupalKernel;
use Symfony\Component\HttpFoundation\Request;

if (PHP_SAPI !== 'cli') {
  exit(1);
}
chdir(dirname(__DIR__, 2) . '/web');
$loader = require 'autoload.php';
$request = Request::create(getenv('DDEV_PRIMARY_URL') . '/');
$kernel = DrupalKernel::createFromRequest($request, $loader, 'prod');
$kernel->boot();
$kernel->preHandle($request);
eval($argv[1]);
