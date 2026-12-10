<?php

use PHPUnit\Framework\TestCase;
use SimpleSAML\Module\loginfinalizer\Auth\Process\LogToDynamo;

class LogToDynamoTest extends TestCase
{
    public function testBuildLogContents_UsesRequesterIdForSpWhenBehindAHub(): void
    {
        $filter = $this->buildFilter();
        $state = [
            'saml:RequesterID' => ['https://true-sp.example'],
            'SPMetadata' => ['entityid' => 'https://ssp-hub.local'],
            'Source' => ['entityid' => 'https://ssp-idp1.local'],
            'Attributes' => [
                'cn' => ['Jane Doe'],
                'employeeNumber' => ['12345'],
            ],
        ];

        $item = $filter->buildLogContents($state);

        $this->assertSame('https://true-sp.example', $item['SP']);
        $this->assertSame('https://ssp-hub.local', $item['Hub']);
        $this->assertSame('https://ssp-idp1.local', $item['IDP']);
        $this->assertSame('Jane Doe', $item['CN']);
        $this->assertSame('12345', $item['EmployeeNumber']);
        $this->assertArrayNotHasKey('EduPersonPrincipalName', $item);
    }

    public function testBuildLogContents_FallsBackToSpMetadataOnPlainIdp(): void
    {
        $filter = $this->buildFilter();
        $state = [
            'SPMetadata' => ['entityid' => 'https://plain-sp.example'],
            'Source' => ['entityid' => 'https://ssp-idp1.local'],
            'Attributes' => [],
        ];

        $item = $filter->buildLogContents($state);

        $this->assertSame('https://plain-sp.example', $item['SP']);
        $this->assertArrayNotHasKey('Hub', $item);
    }

    public function testBuildLogContents_ReportsPlaceholdersWhenUnavailable(): void
    {
        $filter = $this->buildFilter();
        $state = ['Attributes' => []];

        $item = $filter->buildLogContents($state);

        $this->assertSame('SP entity ID not available', $item['SP']);
        $this->assertSame('IDP entity ID not available', $item['IDP']);
    }

    public function testBuildLogContents_PrefersCloudflareIp(): void
    {
        $item = $this->buildFilter()->buildLogContents(['Attributes' => []], [
            'HTTP_CF_CONNECTING_IP' => '203.0.113.7',
            'REMOTE_ADDR' => '10.0.0.1',
        ]);

        $this->assertSame('203.0.113.7', $item['IP']);
    }

    public function testBuildLogContents_FallsBackToRemoteAddr(): void
    {
        $item = $this->buildFilter()->buildLogContents(['Attributes' => []], [
            'REMOTE_ADDR' => '2001:db8::1',
        ]);

        $this->assertSame('2001:db8::1', $item['IP']);
    }

    public function testBuildLogContents_IgnoresInvalidCloudflareIp(): void
    {
        $item = $this->buildFilter()->buildLogContents(['Attributes' => []], [
            'HTTP_CF_CONNECTING_IP' => 'not-an-ip',
            'REMOTE_ADDR' => '10.0.0.1',
        ]);

        $this->assertSame('10.0.0.1', $item['IP']);
    }

    public function testBuildLogContents_PrefersCloudflareIpOverXForwardedFor(): void
    {
        $item = $this->buildFilter()->buildLogContents(['Attributes' => []], [
            'HTTP_CF_CONNECTING_IP' => '203.0.113.7',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.9',
            'REMOTE_ADDR' => '10.0.0.1',
        ]);

        $this->assertSame('203.0.113.7', $item['IP']);
    }

    public function testResolveClientIp_UsesFirstXForwardedForEntry(): void
    {
        $ip = LogToDynamo::resolveClientIp([
            // first entry is the original client; later ones are our proxies
            'HTTP_X_FORWARDED_FOR' => '198.51.100.9, 203.0.113.5',
            'REMOTE_ADDR' => '10.0.0.1',
        ]);

        $this->assertSame('198.51.100.9', $ip);
    }

    public function testResolveClientIp_InvalidFirstXForwardedForFallsBackToRemoteAddr(): void
    {
        $ip = LogToDynamo::resolveClientIp([
            // later entries are proxies, so never fall through to them
            'HTTP_X_FORWARDED_FOR' => 'garbage, 203.0.113.5',
            'REMOTE_ADDR' => '10.0.0.1',
        ]);

        $this->assertSame('10.0.0.1', $ip);
    }

    public function testBuildLogContents_OmitsIpWhenUnavailable(): void
    {
        $item = $this->buildFilter()->buildLogContents(['Attributes' => []], []);

        $this->assertArrayNotHasKey('IP', $item);
    }

    public function testProcess_MissingConfig_NoOpsWithoutThrowing(): void
    {
        $filter = new LogToDynamo([], null);
        $state = ['Attributes' => []];

        $filter->process($state);
        $this->addToAssertionCount(1);
    }

    private function buildFilter(): LogToDynamo
    {
        return new LogToDynamo([
            'dynamoRegion' => 'us-east-1',
            'dynamoLogTable' => 'test-table',
        ], null);
    }
}
