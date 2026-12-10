<?php

declare(strict_types=1);

/**
 * PHPUnit bootstrap（phpunit.xml.dist）。
 *
 * composer autoload-dev 已通过 files 注册 Test\ / PHPUintTest\；
 * 此处再 require vendor，保证与 CLI `vendor/bin/phpunit`、PhpStorm 行为一致。
 */
require dirname(__DIR__) . '/vendor/autoload.php';

// Test/Protocol/conf.php 会读这个常量；它平时由 cli.php / script.php 入口定义。
// 单测没有入口脚本，且 APP_PATH 可能被前序用例切到 Test，必须在这里兜底。
$workerPidRoot = sys_get_temp_dir() . '/swoolefy_test';
if (!is_dir($workerPidRoot)) {
    @mkdir($workerPidRoot, 0777, true);
}
defined('WORKER_PID_FILE_ROOT') or define('WORKER_PID_FILE_ROOT', $workerPidRoot);
