<?php

declare(strict_types=1);

namespace Swoolefy\Core;

/**
 * 服务标识（进程标题里的作用域后缀）。
 *
 * ## 解决什么问题
 *
 * 同一台机器上跑多个 swoolefy 服务时，进程标题此前是**完全一样**的：
 * 都以 `[<App>-cli-swoolefy]:php-swoolefy-http-master` 开头。而停止服务时的兜底清理是
 * `pkill -f 'php-swoolefy-http-worker'` —— 这个模式不含服务名，会命中同机**所有**服务的
 * worker：停 A 服务，B、C 服务的 worker 一起消失，master 还在，于是端口上没人 accept、
 * 请求偶发挂住，排查起来像「服务莫名奇妙半死」。
 *
 * 这里给每个服务算一个稳定标识（服务目录名），拼进 `BaseServer::getAppPrefix()`，
 * 进程标题变成 `[App-cli-swoolefy:mid-user-service]:...`；停止时按同一前缀做 pkill，
 * 各服务互不影响。
 *
 * ## 标识从哪来
 *
 * 1. `WORKER_SERVICE_DIR_NAME`（推荐，服务自己的 cli.php 定义，值取 `basename(__DIR__)`）；
 * 2. 退而取 `START_DIR_ROOT` 的目录名（几乎所有 cli.php 都会定义它）。
 *
 * 两个都拿不到时（例如非标准入口），返回空串，调用方据此**退回旧行为**，不改变既有项目语义。
 */
final class ProcessScope
{
    /** 缓存：一次进程生命周期内目录名不会变 */
    private static ?string $dir = null;

    /**
     * 当前服务标识；无法判定时为空串。
     */
    public static function dir(): string
    {
        if (self::$dir !== null) {
            return self::$dir;
        }

        $raw = '';
        if (defined('WORKER_SERVICE_DIR_NAME')) {
            $raw = (string) \WORKER_SERVICE_DIR_NAME;
        }
        if ($raw === '' && defined('START_DIR_ROOT')) {
            $raw = basename((string) \START_DIR_ROOT);
        }

        return self::$dir = self::normalize($raw);
    }

    /**
     * 是否具备可用的服务标识（决定要不要启用按前缀清理）。
     */
    public static function has(): bool
    {
        return self::dir() !== '';
    }

    /**
     * 归一化标识：只留字母、数字、下划线与短横线。
     *
     * 两个原因：① 要进进程标题，不能带空格与特殊字符；② 要进 `pkill -f` 的正则，
     * `[` `]` `.` `*` 这类字符不处理会被当成元字符，导致匹配范围意外放大。
     */
    public static function normalize(string $raw): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_-]/', '', trim($raw));

        return is_string($clean) ? $clean : '';
    }

    /**
     * 把服务标识拼进进程名前缀（`[App-cli-swoolefy]` → `[App-cli-swoolefy:mid-user-service]`）。
     *
     * 放在**前缀位**而不是名字尾部，是有意的：Linux 下 `cli_set_process_title` 可用空间受
     * 原始 argv 长度限制，标题过长会被截断；标识放前面，截断只会切掉后面的进程名，
     * 不会把服务标识切没，pkill 也就不会因为截断而误伤或漏杀。
     */
    public static function decoratePrefix(string $prefix, ?string $dir = null): string
    {
        $dir ??= self::dir();
        if ($dir === '' || $prefix === '') {
            return $prefix;
        }

        // 前缀形如 [App-cli-swoolefy]，把标识插到右括号前
        if (str_ends_with($prefix, ']')) {
            return substr($prefix, 0, -1) . ':' . $dir . ']';
        }

        return $prefix;
    }

    /**
     * pkill 用的正则（已转义），匹配本服务的全部进程；无标识时返回空串。
     */
    public static function pkillPattern(string $appPrefix, ?string $dir = null): string
    {
        $dir ??= self::dir();
        if ($dir === '') {
            return '';
        }

        return preg_quote(self::decoratePrefix($appPrefix, $dir), '/');
    }

    /**
     * 仅供单测重置缓存。
     */
    public static function reset(): void
    {
        self::$dir = null;
    }
}
