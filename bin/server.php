#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * DynDNS server entrypoint.
 *
 * Starts the ReactPHP event loop with:
 *  - HTTP server (web UI + DynDNS update API)
 *  - Authoritative DNS server (UDP + TCP)
 */

use Baconfist\Dyndns\Bootstrap;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = Bootstrap::create(dirname(__DIR__));
$app->run();
