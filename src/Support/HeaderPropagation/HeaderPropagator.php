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

namespace Swoolefy\Support\HeaderPropagation;

use Swoolefy\Core\Coroutine\Context as SwooleContext;
use Swoolefy\Library\CurlProxy\OpentelemetryMiddleware;
use Swoolefy\Util\IpUtils;

/**
 * 上游请求头透传白名单。
 *
 * 只透传内部可信 Header，避免把 Cookie、Authorization 等用户侧敏感头无控制地下发。
 *
 * ## 网关 8 头契约（与 gateway-client-service HeaderConst 对齐）
 * x-trace-id、x-user-id、x-user-code、x-tenant-id、x-user-name、
 * x-client-ip、x-user-agent、x-admin-id。
 *
 * - `x-tenant-id` 恒存在，空字符串表示「本平台/本请求无租户」，不是缺头；
 *   很多业务没有租户概念，框架不得因该值为空而报错或丢弃该头。
 * - `x-admin-id` 是**管理后台运营人员（admin）的登录 ID**，仅后台链路非空；
 *   用户侧链路恒写空字符串。它不是员工号/租户 id 的别名，也不代表普通用户身份。
 * - 没有 `x-admin-role`：角色不进请求头也不进 JWT，业务按 x-admin-id 现查 RBAC。
 * - 8 个头中未使用的身份头同样写空字符串，下游一律按常量读取，不存在「头缺失」状态。
 */
final class HeaderPropagator
{
    public const HEADER_TRACE_ID = 'x-trace-id';
    public const HEADER_USER_ID = 'x-user-id';
    public const HEADER_USER_CODE = 'x-user-code';
    public const HEADER_TENANT_ID = 'x-tenant-id';
    public const HEADER_USER_NAME = 'x-user-name';
    public const HEADER_CLIENT_IP = 'x-client-ip';
    public const HEADER_USER_AGENT = 'x-user-agent';
    /** 管理后台运营人员登录 ID：仅 admin 域名链路注入，用户侧链路恒为 ''。 */
    public const HEADER_ADMIN_ID = 'x-admin-id';

    /** 网关契约下的 8 个头，顺序与契约库 HeaderConst::ALL 一致。 */
    public const CONTRACT_HEADERS = [
        self::HEADER_TRACE_ID,
        self::HEADER_USER_ID,
        self::HEADER_USER_CODE,
        self::HEADER_TENANT_ID,
        self::HEADER_USER_NAME,
        self::HEADER_CLIENT_IP,
        self::HEADER_USER_AGENT,
        self::HEADER_ADMIN_ID,
    ];

    private const DEFAULT_USER_AGENT = 'swoolefy-api-sdk';

    private const PROPAGATE_HEADERS = self::CONTRACT_HEADERS;

    /**
     * 只允许可信代理写入的身份头。公网直连请求携带的同名头一律丢弃，
     * 避免客户端用 x-user-id / x-admin-id / x-tenant-id 冒充他人身份。
     */
    private const FORWARDED_IDENTITY_HEADERS = [
        self::HEADER_USER_ID,
        self::HEADER_USER_CODE,
        self::HEADER_TENANT_ID,
        self::HEADER_USER_NAME,
        self::HEADER_ADMIN_ID,
    ];

    /**
     * 从入口请求 Header 中提取白名单，并兼容已有协程 trace id。
     *
     * 身份头只在 $remoteAddr 命中 $trustedProxies 时采信；否则视为不可信直连，
     * 丢弃 x-user-id / x-user-code / x-tenant-id / x-user-name / x-admin-id，
     * 并用直连地址覆盖 x-client-ip。
     * 可信代理必须覆盖而不是追加客户端传入的身份头，否则伪造值仍会被下游采信。
     *
     * 契约内的 8 个头只要**出现**就透传，空字符串同样保留：
     * - x-tenant-id='' 表示无租户，下游按常量读取得到 ''，与历史「用户未加入组织」语义一致；
     * - x-admin-id='' 表示本次为用户侧请求，没有管理后台运营人员登录，不应被误判为后台链路。
     * 只有完全未声明的头才不写入上下文，避免下游把「缺头」和「空值」混为一谈。
     *
     * @param array<string, mixed> $headers
     * @param list<string> $trustedProxies IP 或 CIDR；空数组表示不信任任何来源
     * @return array<string, string>
     */
    public static function captureIncoming(
        array $headers,
        ?string $traceId = null,
        array $trustedProxies = [],
        string $remoteAddr = '',
    ): array {
        $normalized = self::normalize($headers);
        $captured = [];
        foreach (self::PROPAGATE_HEADERS as $name) {
            // 不再跳过空字符串：空值是网关契约的合法取值，尤其 x-tenant-id。
            if (array_key_exists($name, $normalized)) {
                $captured[$name] = $normalized[$name];
            }
        }

        if (!self::isTrustedForwardedIdentitySource($trustedProxies, $remoteAddr)) {
            foreach (self::FORWARDED_IDENTITY_HEADERS as $name) {
                unset($captured[$name]);
            }
            $remoteAddr = trim($remoteAddr);
            if ('' !== $remoteAddr) {
                $captured[self::HEADER_CLIENT_IP] = $remoteAddr;
            }
        }

        $traceId = $traceId ?: self::currentTraceId();
        if ('' !== $traceId) {
            $captured[self::HEADER_TRACE_ID] = $traceId;
        }

        return $captured;
    }

    /**
     * 连接来源是否在可信代理列表中。
     *
     * @param list<string> $trustedProxies
     */
    public static function isTrustedForwardedIdentitySource(array $trustedProxies, string $remoteAddr): bool
    {
        return IpUtils::isTrustedProxyRemoteIp($remoteAddr, $trustedProxies);
    }

    /**
     * SDK 下游请求头：当前上下文白名单 + trace id + 默认 SDK user-agent。
     *
     * @return array<string, string>
     */
    public static function outgoingHeaders(): array
    {
        $headers = HeaderContext::all();
        $traceId = self::currentTraceId();
        if ('' !== $traceId) {
            $headers[self::HEADER_TRACE_ID] = $traceId;
        }

        // 标识这是 swoolefy 生成 SDK 发起的服务间调用；业务显式传入 headers 时仍可覆盖。
        $headers[self::HEADER_USER_AGENT] = self::DEFAULT_USER_AGENT;

        return $headers;
    }

    /**
     * @param array<string, mixed> $headers
     * @return array<string, string>
     */
    private static function normalize(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            if (is_array($value)) {
                $value = implode(',', array_map('strval', $value));
            }
            if (!is_scalar($value)) {
                continue;
            }

            $normalized[strtolower((string) $name)] = trim((string) $value);
        }

        return $normalized;
    }

    private static function currentTraceId(): string
    {
        try {
            $context = SwooleContext::getContext();
        } catch (\Throwable) {
            return '';
        }

        if (!$context instanceof \ArrayObject || !isset($context[OpentelemetryMiddleware::OPENTELEMETRY_X_TRACE_ID])) {
            return '';
        }

        return (string) $context[OpentelemetryMiddleware::OPENTELEMETRY_X_TRACE_ID];
    }
}
