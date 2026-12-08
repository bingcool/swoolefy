<?php

declare(strict_types=1);

namespace PHPUintTest\Unit\Support\Nacos;

use PHPUintTest\TestCase;
use ReflectionClass;
use RuntimeException;
use Swoolefy\Library\Nacos\Provider\Instance\Model\BeatResponse;
use Swoolefy\Support\Nacos\ServiceRegister;

/**
 * Nacos 在实例已删除时返回 HTTP 200 + code=20404。
 * 这个响必须按失败处理，否则 ServiceRegister 永远不会走 recoverByReregister()。
 */
final class ServiceRegisterBeatResponseTest extends TestCase
{
    public function testCode20404IsTreatedAsHeartbeatFailure(): void
    {
        $register = (new ReflectionClass(ServiceRegister::class))->newInstanceWithoutConstructor();
        $method = (new ReflectionClass(ServiceRegister::class))->getMethod('applyBeatResponse');
        $method->setAccessible(true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('code 20404');

        $method->invoke($register, $this->beatResponse(20404));
    }

    public function testCode200IsStillApplied(): void
    {
        $register = (new ReflectionClass(ServiceRegister::class))->newInstanceWithoutConstructor();
        $method = (new ReflectionClass(ServiceRegister::class))->getMethod('applyBeatResponse');
        $method->setAccessible(true);

        $method->invoke($register, $this->beatResponse(200));

        $this->assertTrue(true);
    }

    private function beatResponse(int $code): BeatResponse
    {
        $reflection = new ReflectionClass(BeatResponse::class);
        $response = $reflection->newInstanceWithoutConstructor();
        $property = $reflection->getProperty('code');
        $property->setAccessible(true);
        $property->setValue($response, $code);

        return $response;
    }
}