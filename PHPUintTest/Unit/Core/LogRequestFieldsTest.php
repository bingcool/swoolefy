<?php

declare(strict_types=1);

namespace PHPUintTest\Unit\Core;

use PHPUintTest\TestCase;
use Swoolefy\Core\App;
use Swoolefy\Exception\InvalidJsonException;
use Swoolefy\Http\RequestInput;
use Swoolefy\Util\Log;

/**
 * 请求字段采集失败（非法 JSON body）不能连累整条日志被丢弃。
 */
final class LogRequestFieldsTest extends TestCase
{
    public function testInvalidJsonBodyKeepsRecordAndFallsBackToEmptyParams(): void
    {
        $requestInput = $this->createMock(RequestInput::class);
        $requestInput->method('getMethod')->willReturn('POST');
        $requestInput->method('getRequestUri')->willReturn('/mid-user/auth/login');
        $requestInput->method('getRequestParams')->willThrowException(
            InvalidJsonException::fromJsonException(new \JsonException('bad json'), 'rid-1')
        );

        $app = $this->createMock(App::class);
        $app->requestInput = $requestInput;

        $records = $this->collect($app);

        $this->assertSame('POST', $records['method']);
        $this->assertSame('/mid-user/auth/login', $records['route']);
        $this->assertSame([], $records['request_params']);
    }

    public function testDisableRequestParamsSkipsBodyParsing(): void
    {
        $requestInput = $this->createMock(RequestInput::class);
        $requestInput->method('getMethod')->willReturn('GET');
        $requestInput->method('getRequestUri')->willReturn('/gateway/x');
        $requestInput->expects($this->never())->method('getRequestParams');

        $app = $this->createMock(App::class);
        $app->requestInput = $requestInput;

        $records = $this->collect($app, false);

        $this->assertSame([], $records['request_params']);
        $this->assertSame('/gateway/x', $records['route']);
    }

    /**
     * @return array<string, mixed>
     */
    private function collect(App $app, bool $withRequestParams = true): array
    {
        $log = new class('request_log') extends Log {
            /**
             * @param array<string, mixed> $records
             * @return array<string, mixed>
             */
            public function collect(array $records, $app): array
            {
                $this->fillRequestFields($records, $app);
                return $records;
            }
        };
        $log->setWithRequestParams($withRequestParams);

        return $log->collect(['method' => '', 'route' => '', 'request_params' => []], $app);
    }
}
