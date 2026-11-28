<?php

declare(strict_types=1);

namespace PHPUintTest\Unit\Core;

use PHPUintTest\TestCase;
use Swoolefy\Core\ProcessScope;

/**
 * 进程标题里的服务标识：同机多服务时，停止服务要按「带标识的前缀」清理，
 * 否则 `pkill -f php-swoolefy-http-worker` 会把同机所有服务的 worker 一起杀掉。
 *
 * 这里覆盖标识归一化、前缀拼接、pkill 正则转义三件事。
 */
final class ProcessScopeTest extends TestCase
{
    /**
     * 标识要能安全放进进程标题与 pkill 正则：空格、方括号、点号这类字符必须被剔掉，
     * 否则 `[` `]` 会被 pkill 当成字符组，匹配范围意外放大。
     */
    public function testNormalizeKeepsOnlySafeChars(): void
    {
        $this->assertSame('mid-user-service', ProcessScope::normalize('mid-user-service'));
        $this->assertSame('miduserservice', ProcessScope::normalize('mid user [service].*'));
        $this->assertSame('', ProcessScope::normalize('   '));
        $this->assertSame('', ProcessScope::normalize('[]()*'));
    }

    /**
     * 标识插在右括号前：`[App-cli-swoolefy]` → `[App-cli-swoolefy:mid-user-service]`。
     * 放前缀位是刻意的——Linux 下标题过长会被截断，标识在前才不会被切掉。
     */
    public function testDecoratePrefixInsertsScopeBeforeBracket(): void
    {
        $this->assertSame(
            '[App-cli-swoolefy:mid-user-service]',
            ProcessScope::decoratePrefix('[App-cli-swoolefy]', 'mid-user-service')
        );
    }

    /**
     * 拿不到标识时保持原样：老项目（未定义 WORKER_SERVICE_DIR_NAME / START_DIR_ROOT）
     * 行为不变。
     */
    public function testDecoratePrefixWithoutScopeKeepsOriginal(): void
    {
        $this->assertSame('[App-cli-swoolefy]', ProcessScope::decoratePrefix('[App-cli-swoolefy]', ''));
    }

    /**
     * pkill 模式必须是转义过的正则：方括号要变成 `\[` `\]`，
     * 否则 `[App-cli-swoolefy:mid-user-service]` 会被解释成字符组，匹配不到真实标题。
     */
    public function testPkillPatternEscapesRegexMetaChars(): void
    {
        $pattern = ProcessScope::pkillPattern('[App-cli-swoolefy]', 'mid-user-service');

        $this->assertSame('\[App\-cli\-swoolefy\:mid\-user\-service\]', $pattern);
        // 转义后能匹配真实标题
        $title = '[App-cli-swoolefy:mid-user-service]:php-swoolefy-http-master';
        $this->assertSame(1, preg_match('/' . $pattern . '/', $title));
        // 不匹配其它服务
        $other = '[App-cli-swoolefy:base-third-service]:php-swoolefy-http-master';
        $this->assertSame(0, preg_match('/' . $pattern . '/', $other));
    }

    /**
     * 无标识时不给模式，调用方据此退回旧的按名清理（兼容分支）。
     */
    public function testPkillPatternEmptyWithoutScope(): void
    {
        $this->assertSame('', ProcessScope::pkillPattern('[App-cli-swoolefy]', ''));
    }
}
