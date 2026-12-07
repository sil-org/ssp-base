<?php

use PHPUnit\Framework\TestCase;
use SimpleSAML\Configuration;
use SimpleSAML\Database;
use SimpleSAML\Module\silauth\AdminApi;
use SimpleSAML\Module\silauth\Controller\SessionRevocationController;
use SimpleSAML\Module\silauth\SessionRevocation;
use Symfony\Component\HttpFoundation\Request;

class SpySessionRevocation extends SessionRevocation
{
    public array $revokedUsers = [];
    public int $revokeAllCount = 0;

    public function __construct()
    {
        // Never used: revokeUser() and revokeAll() are overridden.
        parent::__construct(Database::getInstance(Configuration::loadFromArray([
            'database.dsn' => 'sqlite::memory:',
            'database.persistent' => false,
        ])));
    }

    public function revokeUser(string $employeeId, ?int $now = null): void
    {
        self::assertValidEmployeeId($employeeId);
        $this->revokedUsers[] = $employeeId;
    }

    public function revokeAll(?int $now = null): void
    {
        $this->revokeAllCount++;
    }
}

class SessionRevocationControllerTest extends TestCase
{
    private const TOKEN = 'a-valid-token-that-is-at-least-32-characters';
    private const OTHER_TOKEN = 'another-valid-token-at-least-32-characters';

    private SpySessionRevocation $spy;

    protected function setUp(): void
    {
        putenv(SessionRevocation::ENABLED_ENV . '=true');
        putenv(AdminApi::TOKENS_ENV . '=' . self::TOKEN);
        $this->spy = new SpySessionRevocation();
        $spy = $this->spy;
        SessionRevocationController::setRevocationFactory(fn() => $spy);
    }

    protected function tearDown(): void
    {
        putenv(SessionRevocation::ENABLED_ENV);
        putenv(AdminApi::TOKENS_ENV);
        SessionRevocationController::setRevocationFactory(null);
    }

    private static function request(?string $body, ?string $authorization = 'Bearer ' . self::TOKEN): Request
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if ($authorization !== null) {
            $server['HTTP_AUTHORIZATION'] = $authorization;
        }
        return Request::create('/module.php/silauth/api/sessions/revoke', 'POST', [], [], [], $server, $body);
    }

    private function revoke(Request $request): int
    {
        return (new SessionRevocationController())->revoke($request)->getStatusCode();
    }

    public function testRevokeUser(): void
    {
        $this->assertSame(204, $this->revoke(self::request('{"employee_id": "10001"}')));
        $this->assertSame(['10001'], $this->spy->revokedUsers);
        $this->assertSame(0, $this->spy->revokeAllCount);
    }

    public function testRevokeAll(): void
    {
        $this->assertSame(204, $this->revoke(self::request('{"all": true}')));
        $this->assertSame([], $this->spy->revokedUsers);
        $this->assertSame(1, $this->spy->revokeAllCount);
    }

    public function testSecondConfiguredTokenIsAccepted(): void
    {
        putenv(AdminApi::TOKENS_ENV . '=' . self::OTHER_TOKEN . ', ' . self::TOKEN);
        $this->assertSame(204, $this->revoke(self::request('{"employee_id": "10001"}')));
    }

    public function testRevocationNotEnabled_WithValidToken_Returns404(): void
    {
        putenv(SessionRevocation::ENABLED_ENV . '=false');
        $this->assertSame(404, $this->revoke(self::request('{"employee_id": "10001"}')));
        $this->assertSame([], $this->spy->revokedUsers);
    }

    public function testHubMode_Returns404(): void
    {
        putenv('HUB_MODE=true');
        try {
            $this->assertSame(404, $this->revoke(self::request('{"employee_id": "10001"}')));
        } finally {
            putenv('HUB_MODE');
        }
        $this->assertSame([], $this->spy->revokedUsers);
    }

    public function testNoValidTokensConfigured_Returns404(): void
    {
        putenv(AdminApi::TOKENS_ENV . '=too-short');
        $this->assertSame(404, $this->revoke(self::request('{"employee_id": "10001"}', 'Bearer too-short')));
        $this->assertSame([], $this->spy->revokedUsers);
    }

    public function testInvalidAuthorization_Returns401(): void
    {
        foreach ([null, '', 'Bearer', 'Bearer wrong-token', 'Basic ' . self::TOKEN, self::TOKEN] as $authorization) {
            $this->assertSame(
                401,
                $this->revoke(self::request('{"employee_id": "10001"}', $authorization)),
                'Authorization: ' . var_export($authorization, true)
            );
        }
        $this->assertSame([], $this->spy->revokedUsers);
    }

    public function testInvalidBody_Returns400(): void
    {
        $bodies = [
            '',
            'not json',
            '"10001"',
            '{}',
            '{"employee_id": "10001", "all": true}',
            '{"all": false}',
            '{"all": "true"}',
            '{"employee_id": 10001}',
            '{"employee_id": ""}',
            '{"employee_id": "*"}',
            '{"employee_id": " 10001"}',
            '{"employee_id": "10001\\n"}',
            '{"employee_id": {"a": 1}}',
        ];
        foreach ($bodies as $body) {
            $this->assertSame(400, $this->revoke(self::request($body)), 'Body: ' . $body);
        }
        $this->assertSame([], $this->spy->revokedUsers);
        $this->assertSame(0, $this->spy->revokeAllCount);
    }

    public function testStorageFailure_Returns500(): void
    {
        SessionRevocationController::setRevocationFactory(fn() => throw new Exception('Database error: connection refused'));
        $this->assertSame(500, $this->revoke(self::request('{"employee_id": "10001"}')));
    }
}
