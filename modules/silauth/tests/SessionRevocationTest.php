<?php

use PHPUnit\Framework\TestCase;
use SimpleSAML\Configuration;
use SimpleSAML\Database;
use SimpleSAML\Module\silauth\SessionRevocation;

/**
 * Uses the database configured by the 'database.*' options in config.php (the
 * session_revocation table is created by the silauth migrations). The table is
 * emptied before and after each test, so no revocations (in particular, "revoke
 * all") leak into other tests or into the integration tests that share this database.
 */
class SessionRevocationTest extends TestCase
{
    /**
     * In the past, so that a "revoke all" row left behind by an interrupted run (one where
     * tearDown() did not run) cannot reject current sessions in the local IdPs that share
     * this database.
     */
    private const NOW = 1_000_000_000;

    private Configuration $config;
    private Database $database;
    private SessionRevocation $revocation;

    protected function setUp(): void
    {
        $this->config = Configuration::getInstance();
        $this->database = Database::getInstance();
        $this->database->write('DELETE FROM session_revocation');
        $this->revocation = new SessionRevocation($this->database);
    }

    protected function tearDown(): void
    {
        Configuration::setPreLoadedConfig($this->config);
        $this->database->write('DELETE FROM session_revocation');
    }

    /**
     * Make the configured database unreachable, so that any use of it fails.
     */
    private function useUnreachableDatabase(): void
    {
        Configuration::setPreLoadedConfig(Configuration::loadFromArray(array_merge(
            $this->config->toArray(),
            ['database.dsn' => 'mysql:host=127.0.0.1;port=1;dbname=unreachable']
        )));
    }

    private static function login(?string $employeeId, int $authnInstant): array
    {
        return ['authority' => 'silauth', 'employeeId' => $employeeId, 'authnInstant' => $authnInstant];
    }

    public function testGetRevokedAt_NothingRevoked_ReturnsNull(): void
    {
        $this->assertNull($this->revocation->getRevokedAt('10001'));
        $this->assertNull($this->revocation->getRevokedAt(null));
    }

    public function testRevokeUser_AppliesOnlyToThatUser(): void
    {
        $this->revocation->revokeUser('10001', self::NOW);

        $this->assertSame(self::NOW, $this->revocation->getRevokedAt('10001'));
        $this->assertNull($this->revocation->getRevokedAt('10002'));
        $this->assertNull($this->revocation->getRevokedAt(null));
    }

    public function testRevokeAll_AppliesToEveryone(): void
    {
        $this->revocation->revokeAll(self::NOW);

        $this->assertSame(self::NOW, $this->revocation->getRevokedAt('10001'));
        $this->assertSame(self::NOW, $this->revocation->getRevokedAt(null));
    }

    public function testGetRevokedAt_UsesLaterOfUserAndAll(): void
    {
        $this->revocation->revokeUser('10001', self::NOW + 10);
        $this->revocation->revokeAll(self::NOW);

        $this->assertSame(self::NOW + 10, $this->revocation->getRevokedAt('10001'));
        $this->assertSame(self::NOW, $this->revocation->getRevokedAt('10002'));
    }

    public function testRevocationTimeIsStoredInUtc(): void
    {
        $this->revocation->revokeUser('10001', self::NOW);

        $stored = $this->database->read(
            'SELECT revoked_at_utc FROM session_revocation WHERE employee_id = :employee_id',
            ['employee_id' => '10001']
        )->fetchColumn();
        $this->assertSame('2001-09-09 01:46:40', $stored);
    }

    public function testRevokeUser_MatchesEmployeeIdExactly(): void
    {
        $this->revocation->revokeUser('abc', self::NOW);
        $this->revocation->revokeUser('emoji-😀', self::NOW);

        $this->assertNull($this->revocation->getRevokedAt('ABC'));
        $this->assertSame(self::NOW, $this->revocation->getRevokedAt('emoji-😀'));
        $this->assertNull($this->revocation->getRevokedAt('emoji-'));
    }

    public function testRevokeUser_NeverMovesBackward(): void
    {
        $this->revocation->revokeUser('10001', self::NOW);
        $this->revocation->revokeUser('10001', self::NOW - 100);
        $this->assertSame(self::NOW, $this->revocation->getRevokedAt('10001'));

        $this->revocation->revokeUser('10001', self::NOW + 100);
        $this->assertSame(self::NOW + 100, $this->revocation->getRevokedAt('10001'));
    }

    public function testRevokeUser_InvalidEmployeeId_Throws(): void
    {
        foreach (['', '   ', SessionRevocation::ALL, str_repeat('x', 256), ' 10001', "10001\t"] as $invalid) {
            try {
                $this->revocation->revokeUser($invalid, self::NOW);
                $this->fail('Expected an exception for employee_id ' . var_export($invalid, true));
            } catch (InvalidArgumentException) {
                // expected
            }
        }
        $this->assertNull($this->revocation->getRevokedAt(null));
    }

    public function testFindRevokedLogin(): void
    {
        $this->revocation->revokeUser('10001', self::NOW);

        $before = self::login('10001', self::NOW - 1);
        $same = self::login('10001', self::NOW);
        $after = self::login('10001', self::NOW + 1);
        $otherUser = self::login('10002', self::NOW - 1);
        $noEmployeeId = self::login(null, self::NOW - 1);

        $this->assertSame($before, $this->revocation->findRevokedLogin([$before]));
        $this->assertSame($same, $this->revocation->findRevokedLogin([$same]), 'a login in the same second is revoked');
        $this->assertNull($this->revocation->findRevokedLogin([$after]));
        $this->assertNull($this->revocation->findRevokedLogin([$otherUser, $noEmployeeId]));
        $this->assertSame($before, $this->revocation->findRevokedLogin([$after, $before]));
        $this->assertNull($this->revocation->findRevokedLogin([]));
    }

    public function testFindRevokedLogin_RevokeAll_IncludesLoginsWithoutEmployeeId(): void
    {
        $this->revocation->revokeAll(self::NOW);

        $noEmployeeId = self::login(null, self::NOW - 1);
        $this->assertSame($noEmployeeId, $this->revocation->findRevokedLogin([$noEmployeeId]));
        $this->assertNull($this->revocation->findRevokedLogin([self::login(null, self::NOW + 1)]));
    }

    private static function sessionWithLogin(?string $employeeId, int $authnInstant): SimpleSAML\Session
    {
        // Session::doLogin() reads the request URI, which is not set when running under PHPUnit.
        $_SERVER['REQUEST_URI'] ??= '/';
        $session = SimpleSAML\Session::getSessionFromRequest();
        foreach ($session->getAuthorities() as $authority) {
            $session->doLogout($authority);
        }
        $attributes = $employeeId === null ? [] : ['employeeNumber' => [$employeeId]];
        $session->doLogin('silauth', [
            'Attributes' => $attributes,
            'AuthnInstant' => $authnInstant,
            'Expire' => time() + 3600,
        ]);
        return $session;
    }

    public function testCheck_RevokedLogin_IsRejected(): void
    {
        $session = self::sessionWithLogin('10001', self::NOW - 1);
        $this->revocation->revokeUser('10001', self::NOW);

        $this->assertFalse(SessionRevocation::check($session));
    }

    public function testCheck_LoginAfterRevocation_IsAccepted(): void
    {
        $session = self::sessionWithLogin('10001', self::NOW + 1);
        $this->revocation->revokeUser('10001', self::NOW);

        $this->assertTrue(SessionRevocation::check($session));
    }

    public function testCheck_RevokeAll_RejectsLoginWithoutEmployeeId(): void
    {
        $session = self::sessionWithLogin(null, self::NOW - 1);
        $this->revocation->revokeAll(self::NOW);

        $this->assertFalse(SessionRevocation::check($session));
    }

    public function testCheck_DatabaseUnavailable_FailsClosed(): void
    {
        $session = self::sessionWithLogin('10001', self::NOW);
        $this->useUnreachableDatabase();

        $this->assertFalse(SessionRevocation::check($session));
    }

    public function testCheck_NoLogins_IsAcceptedWithoutDatabase(): void
    {
        // An unreachable database would cause a rejection, so this also shows it is not used.
        $this->useUnreachableDatabase();
        $session = SimpleSAML\Session::getSessionFromRequest();
        foreach ($session->getAuthorities() as $authority) {
            $session->doLogout($authority);
        }

        $this->assertTrue(SessionRevocation::check($session));
    }

    public function testCheck_NewSession_IsAccepted(): void
    {
        // An unreachable database would cause a rejection, so this also shows it is not used.
        $this->useUnreachableDatabase();
        $session = SimpleSAML\Session::getSessionFromRequest();

        $this->assertTrue(SessionRevocation::check($session, true));
    }
}
