<?php
/**
 * +----------------------------------------------------------------------
 * | swoolefy framework bases on swoole extension development, we can use it easily!
 * +----------------------------------------------------------------------
 * | Licensed ( https://opensource.org/licenses/MIT )
 * +----------------------------------------------------------------------
 * | @see https://github.com/bingcool/swoolefy
 * +----------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Swoolefy\Support;

use Swoole\Http\Status;
use Swoolefy\Core\Coroutine\Context as SwooleContext;
use Swoolefy\Support\Auth\AuthException;
use Swoolefy\Support\Auth\AuthUser;
use Swoolefy\Support\HeaderPropagation\HeaderContext;
use Swoolefy\Support\HeaderPropagation\HeaderPropagator;

/**
 * 框架请求上下文门面：服务间透传头 + 本地验票身份（唯一身份入口）
 * 注意！！！：这个类主要获取的是服务之间透传请求投的关键信息和登录认证信息。也不提供set，不要主动设置其他业务在协程直接的传递。
 *
 * 如果需要在父协程，子协程直接透传业务的关键数据，请使用 @see \Swoolefy\Core\Coroutine\Context::set() 设置,
 * 然后使用 @see \Swoolefy\Core\Coroutine\Context::get()
 *
 * ## 两类数据
 * | 类型 | 存储 | 可信度 |
 * |------|------|--------|
 * | 透传头 x-user-id / x-tenant-id / trace… | {@see HeaderContext} | 仅 trusted_proxies 来源采信身份头，另有 setUser 回写 |
 * | 本地 AuthUser | 协程 Context 键 {@see AUTH_USER_KEY}（**array 快照**） | 可信（本进程 Guard 验过） |
 *
 * ## getUserId / getTenantId 优先级
 * ```text
 * 1. FrameworkContext::user()     ← setUser 之后（Auth 优先）
 * 2. HeaderContext 身份头         ← 仅可信代理透传或 setUser 回写，公网直连不写入
 * 3. $default
 * ```
 * 因此：公网入口必须挂 AuthenticateMiddleware；内部服务只透传头时，
 * 调用方地址必须配置在 Protocol/conf.php 的 trusted_proxies 中。
 *
 * ## 协程安全
 * setUser 只写 array；goApp 会透传该 array，子协程 user() 可还原。
 * 禁止 Context 存 AuthUser 对象（goApp 会跳过 object）。
 *
 * Neuron / TenantScope / Capability 等已调用 getUserId()/getTenantId()，
 * Phase 1 后自动变为「Auth 优先」，未 setUser 时兼容旧行为。
 *
 * @see HeaderContext
 * @see HeaderPropagator
 * @see docs/Auth.md
 */
final class FrameworkContext
{
    /**
     * 协程 Context 中身份快照的键名。
     * 值必须是 AuthUser::toArray()，禁止放 AuthUser 对象。
     */
    private const AUTH_USER_KEY = '__swoolefy_auth_user';

    /**
     * 读取透传头（小写规范化由 HeaderContext 处理）
     */
    public static function get(string $name, ?string $default = null): ?string
    {
        return HeaderContext::get($name, $default);
    }

    /**
     * 写入本地登录态，并回写白名单透传头，使出站 HeaderPropagator 与身份对齐。
     *
     * - Context：array 快照（goApp 可拷贝）
     * - Header：写 x-user-id；x-tenant-id 恒写值——有租户写租户 id，无租户写 ''。
     *   不再删除头：网关契约要求 8 头恒存在，空字符串就是「无租户」的合法取值；
     *   覆盖写法同时避免切换身份后残留上一租户。
     * - 不写 Authorization（透传层刻意不传播凭证头）
     */
    public static function setUser(AuthUser $user): void
    {
        // 允许写入尚未加载角色的身份（快照 roles = null）
        SwooleContext::set(self::AUTH_USER_KEY, $user->toArray());

        HeaderContext::put(HeaderPropagator::HEADER_USER_ID, $user->userId);
        HeaderContext::put(
            HeaderPropagator::HEADER_TENANT_ID,
            ($user->tenantId !== null && $user->tenantId !== '') ? $user->tenantId : '',
        );
    }

    /**
     * 当前协程已验票用户；未 setUser 或快照损坏时返回 null。
     * 内部服务「只透传头」场景下通常为 null，请用 getUserId()。
     */
    public static function user(): ?AuthUser
    {
        $data = self::userSnapshot();
        if (!is_array($data) || ($data['userId'] ?? '') === '') {
            return null;
        }

        return AuthUser::fromArray($data);
    }

    /**
     * 当前协程身份快照。roles 为 null 表示尚未加载，数组表示已加载。
     *
     * @return array<string, mixed>|null
     */
    public static function userSnapshot(): ?array
    {
        $data = SwooleContext::get(self::AUTH_USER_KEY);

        return is_array($data) ? $data : null;
    }

    /**
     * 把第一次 {@see AuthUser::roles()} 的结果写回本请求快照。
     * 快照缺失时用 $user 补一份已加载身份；已有其他用户时不覆盖。
     *
     * @param list<string> $roles
     */
    public static function rememberResolvedRoles(string $userId, array $roles, AuthUser $user): void
    {
        $data = self::userSnapshot();
        if (!is_array($data) || ($data['userId'] ?? '') !== $userId) {
            if (is_array($data)) {
                return;
            }
            self::setUser(new AuthUser(
                userId: $user->userId,
                roles: $roles,
                tenantId: $user->tenantId,
                claims: $user->claims,
                via: $user->via,
                rolesResolved: true,
            ));

            return;
        }

        $data['roles'] = array_values($roles);
        $data['rolesResolved'] = true;
        SwooleContext::set(self::AUTH_USER_KEY, $data);
    }

    /**
     * 需要登录的业务入口：无用户则 AuthException(401)。
     *
     * @throws AuthException
     */
    public static function userOrFail(): AuthUser
    {
        $user = self::user();
        if ($user === null) {
            throw new AuthException('Unauthenticated', Status::UNAUTHORIZED);
        }

        return $user;
    }

    /**
     * 清除本地 Auth 快照，并删除 setUser 回写的 x-user-id / x-tenant-id。
     */
    public static function clearUser(): void
    {
        SwooleContext::delete(self::AUTH_USER_KEY);
        HeaderContext::remove(HeaderPropagator::HEADER_USER_ID);
        HeaderContext::remove(HeaderPropagator::HEADER_TENANT_ID);
    }

    /**
     * 是否已 setUser（本地验票身份存在）
     */
    public static function check(): bool
    {
        return self::user() !== null;
    }

    /**
     * 服务之间请求的关键请求头
     */
    public static function headerContext(): array
    {
        return HeaderContext::all();
    }

    /**
     * 语义化用户 id：Auth 优先，可信透传头兜底。
     * HeaderContext 中的身份头只会来自 trusted_proxies 入口或 setUser，公网直连的身份头已在入口丢弃。
     * Body/Query 的 userId/uid **不是**身份来源，业务勿混用。
     */
    public static function getUserId(?string $default = null): ?string
    {
        return self::user()?->userId
            ?? self::get(HeaderPropagator::HEADER_USER_ID, $default);
    }

    /**
     * 语义化租户 id：Auth 优先，可信透传头兜底。
     *
     * 返回值可能是 null（未初始化）或 ''（网关注入的无租户标记）。
     * 业务判断统一用 `if ($tenantId)` 或 TenantScope::resolveTenantId()，
     * 不要只判断 null；'' 与「用户未加入组织」的历史语义一致。
     */
    public static function getTenantId(?string $default = null): ?string
    {
        return self::user()?->tenantId
            ?? self::get(HeaderPropagator::HEADER_TENANT_ID, $default);
    }

    public static function getTraceId(?string $default = null): ?string
    {
        return self::get(HeaderPropagator::HEADER_TRACE_ID, $default);
    }

    public static function getUserAgent(?string $default = null): ?string
    {
        return self::get(HeaderPropagator::HEADER_USER_AGENT, $default);
    }
}
