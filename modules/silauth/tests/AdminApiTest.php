<?php

use PHPUnit\Framework\TestCase;
use SimpleSAML\Module\silauth\AdminApi;
use Symfony\Component\HttpFoundation\Request;

class AdminApiTest extends TestCase
{
    private static function request(array $server): Request
    {
        return Request::create('/module.php/silauth/api/sessions/revoke', 'POST', [], [], [], $server);
    }

    public function testDescribeRequester_RemoteAddrOnly(): void
    {
        $this->assertSame('10.0.0.1', AdminApi::describeRequester(self::request(['REMOTE_ADDR' => '10.0.0.1'])));
    }

    public function testDescribeRequester_XForwardedFor(): void
    {
        $request = self::request([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.5, 10.0.0.2',
        ]);
        $this->assertSame(
            '10.0.0.1 (X-Forwarded-For: 203.0.113.5, 10.0.0.2)',
            AdminApi::describeRequester($request)
        );
    }

    public function testDescribeRequester_PrefersCfConnectingIp(): void
    {
        $request = self::request([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.5, 172.68.0.1',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.5',
        ]);
        $this->assertSame(
            '203.0.113.5 (CF-Connecting-IP; REMOTE_ADDR: 10.0.0.1)',
            AdminApi::describeRequester($request)
        );
    }

    public function testDescribeRequester_IgnoresBlankCfConnectingIp(): void
    {
        $request = self::request(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_CF_CONNECTING_IP' => ' ']);
        $this->assertSame('10.0.0.1', AdminApi::describeRequester($request));
    }
}
