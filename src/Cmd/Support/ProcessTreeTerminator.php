<?php

declare(strict_types=1);

namespace Swoolefy\Cmd\Support;

use Swoolefy\Core\BaseServer;
use Swoolefy\Core\Exec;
use Swoolefy\Core\ProcessScope;

/**
 * 按 Master PID 或进程名清理 Swoole HTTP 进程树（含 Manager、Worker、自定义进程）。
 *
 * ## 为什么不能直接按进程名 pkill
 *
 * 同一台机器上跑多个服务时，所有服务的进程名都叫 `php-swoolefy-http-master` /
 * `-manager` / `-worker`——名字里没有服务标识。按名字 `pkill -f` 会命中同机**每个**服务的
 * 同名进程：停 A 服务，B、C 的 worker 一起被杀，master 还在却没人 accept，表现为
 * 「端口偶发挂住 / 服务半死」。
 *
 * 所以这里先尝试按**服务前缀**清理（前缀里带服务目录名，见 {@see ProcessScope}），
 * 一次覆盖 master、manager、worker、custom process；拿不到服务标识时才退回旧的按名清理，
 * 保持对老项目的兼容。
 */
final class ProcessTreeTerminator
{
    /** 一个 CLI 进程内只需按服务前缀清理一次，避免 terminate 里多次调用重复 pkill */
    private static bool $serviceScopeKilled = false;

    public static function terminateHttpServerTree(
        int $masterPid,
        string $masterProcessName,
        string $managerProcessName,
        int $graceSeconds = 5,
        int $maxWaitSeconds = 25,
    ): void {
        if ($masterPid > 0 && self::isAlive($masterPid)) {
            \Swoole\Process::kill($masterPid, SIGTERM);
        }

        $deadline = time() + $maxWaitSeconds;
        while (time() < $deadline) {
            if ($masterPid <= 0 || !self::isAlive($masterPid)) {
                break;
            }
            usleep(500_000);
        }

        if ($masterPid > 0 && self::isAlive($masterPid)) {
            self::killProcessTree($masterPid);
        }

        if ($graceSeconds > 0) {
            sleep($graceSeconds);
        }

        self::killByProcessTitle($masterProcessName);
        self::killByProcessTitle($managerProcessName);
        self::killByProcessTitle('php-swoolefy-http-worker');

        if ($masterPid > 0) {
            self::killProcessTree($masterPid);
        }
    }

    public static function killProcessTree(int $rootPid): void
    {
        if ($rootPid <= 0) {
            return;
        }

        $queue = [$rootPid];
        $visited = [];

        while ([] !== $queue) {
            $pid = array_shift($queue);
            if ($pid <= 0 || isset($visited[$pid])) {
                continue;
            }
            $visited[$pid] = true;

            foreach (self::childPids($pid) as $childPid) {
                $queue[] = $childPid;
            }
        }

        foreach (array_reverse(array_keys($visited)) as $pid) {
            if (self::isAlive($pid)) {
                \Swoole\Process::kill($pid, SIGKILL);
            }
        }
    }

    /**
     * @return int[]
     */
    public static function childPids(int $parentPid): array
    {
        $exec = (new Exec())->run('pgrep -P ' . $parentPid);
        $output = $exec->getOutput() ?? [];

        return array_values(array_filter(array_map('intval', $output)));
    }

    public static function killByProcessTitle(string $processTitle): void
    {
        if ('' === $processTitle) {
            return;
        }

        // 有服务标识：按前缀清一次就够（前缀覆盖本服务所有进程），且不会波及其它服务
        if (self::killByServiceScope()) {
            return;
        }

        $pattern = escapeshellarg($processTitle);
        (new Exec())->run("pkill -f {$pattern} 2>/dev/null || true");
        usleep(200_000);
        (new Exec())->run("pkill -9 -f {$pattern} 2>/dev/null || true");
    }

    /**
     * 按服务前缀清理本服务的全部进程（master/manager/worker/task/user process）。
     *
     * @return bool 是否执行了按前缀清理；`false` 表示拿不到服务标识、调用方应退回按名清理
     */
    public static function killByServiceScope(): bool
    {
        if (!ProcessScope::has()) {
            return false;
        }
        if (self::$serviceScopeKilled) {
            return true;
        }

        $pattern = ProcessScope::pkillPattern(BaseServer::getAppPrefix());
        if ('' === $pattern) {
            return false;
        }

        self::$serviceScopeKilled = true;

        // 两步：先温和再强杀，给正在收尾的 worker 一点时间写日志
        $quoted = escapeshellarg($pattern);
        (new Exec())->run("pkill -f {$quoted} 2>/dev/null || true");
        usleep(200_000);
        (new Exec())->run("pkill -9 -f {$quoted} 2>/dev/null || true");

        return true;
    }

    public static function isAlive(int $pid): bool
    {
        return $pid > 0 && \Swoole\Process::kill($pid, 0);
    }

    public static function killListenersOnPort(int $port): void
    {
        if ($port <= 0) {
            return;
        }

        $pids = (new Exec())->run(sprintf('lsof -ti tcp:%d 2>/dev/null', $port))->getOutput() ?? [];
        foreach ($pids as $line) {
            $listenerPid = (int) trim((string) $line);
            if ($listenerPid > 0 && self::isAlive($listenerPid)) {
                \Swoole\Process::kill($listenerPid, SIGKILL);
            }
        }
    }
}
