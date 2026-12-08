<?php

namespace SimpleSAML\Module\silauth;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use SimpleSAML\Configuration;
use SimpleSAML\Database;
use SimpleSAML\Logger;
use SimpleSAML\Module\silauth\Auth\Source\time\UtcTime;
use SimpleSAML\Session;
use Throwable;

/**
 * Revokes IdP sessions, either for one user (by employee ID) or for everyone.
 *
 * Sessions are not deleted. Instead, a revocation time is recorded (in UTC), and
 * check() (registered as 'session.check_function' in config.php) rejects any
 * session containing a login made at or before the applicable revocation time. A
 * rejected session is discarded by SimpleSAMLphp and replaced with a new, empty
 * session, so the user has to log in again.
 */
class SessionRevocation
{
    /** The employee_id value used to record a revocation of all sessions. */
    public const ALL = '*';

    private const TABLE = 'session_revocation';

    private const EMPLOYEE_ID_ATTRIBUTE = 'employeeNumber';

    private const MAX_EMPLOYEE_ID_LENGTH = 255;

    public function __construct(private readonly Database $database)
    {
    }

    /**
     * Whether revocations are enforced: true exactly when check() is the configured session
     * check function. Reading the configuration, rather than repeating the conditions under
     * which config.php registers it, means a revocation can never be recorded but not enforced.
     */
    public static function isEnabled(): bool
    {
        return Configuration::getInstance()->getOptionalValue('session.check_function', null)
            === [self::class, 'check'];
    }

    /**
     * Use the database configured by the 'database.*' options in config.php.
     */
    public static function fromConfig(): self
    {
        return new self(Database::getInstance());
    }

    /**
     * Revoke all existing sessions of the given user.
     *
     * @throws InvalidArgumentException if the employee ID is not valid
     */
    public function revokeUser(string $employeeId, ?int $now = null): void
    {
        self::assertValidEmployeeId($employeeId);
        $this->recordRevocation($employeeId, $now ?? time());
    }

    /**
     * Revoke all existing sessions of all users.
     */
    public function revokeAll(?int $now = null): void
    {
        $this->recordRevocation(self::ALL, $now ?? time());
    }

    public static function assertValidEmployeeId(string $employeeId): void
    {
        if (trim($employeeId) === '' || $employeeId === self::ALL) {
            throw new InvalidArgumentException('employee_id must be a non-empty string');
        }
        if (trim($employeeId) !== $employeeId) {
            // It would never match a session's employeeNumber.
            throw new InvalidArgumentException('employee_id must not have leading or trailing whitespace');
        }
        if (strlen($employeeId) > self::MAX_EMPLOYEE_ID_LENGTH) {
            throw new InvalidArgumentException(
                'employee_id must not be longer than ' . self::MAX_EMPLOYEE_ID_LENGTH . ' characters'
            );
        }
    }

    private function recordRevocation(string $key, int $revokedAt): void
    {
        $revokedAtUtc = UtcTime::format('@' . $revokedAt);

        // Never move a revocation backward in time.
        $this->database->write(
            'INSERT INTO ' . self::TABLE . ' (employee_id, revoked_at_utc) VALUES (:employee_id, :revoked_at_utc)'
            . ' ON DUPLICATE KEY UPDATE revoked_at_utc = GREATEST(revoked_at_utc, :revoked_at_utc_update)',
            [
            'employee_id' => $key,
            'revoked_at_utc' => $revokedAtUtc,
            'revoked_at_utc_update' => $revokedAtUtc,
            ]
        );
    }

    /**
     * Get the latest revocation time that applies to the given user: the later of
     * that user's revocation and the "revoke all" revocation. If $employeeId is
     * null, only the "revoke all" revocation applies.
     *
     * @return int|null Unix timestamp, or null if no revocation applies
     */
    public function getRevokedAt(?string $employeeId): ?int
    {
        $value = $this->database->read(
            'SELECT MAX(revoked_at_utc) FROM ' . self::TABLE . ' WHERE employee_id IN (:all, :employee_id)',
            // With no employee ID, only the "revoke all" row can match.
            ['all' => self::ALL, 'employee_id' => $employeeId ?? self::ALL]
        )->fetchColumn();
        if ($value === null || $value === false) {
            return null;
        }
        // Converted here, with UTC stated explicitly, rather than with UNIX_TIMESTAMP() in SQL,
        // which would depend on the database connection's time zone.
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->getTimestamp();
    }

    /**
     * Find the first login that has been revoked.
     *
     * @param array $logins A list of ['authority' => string, 'employeeId' => ?string, 'authnInstant' => int]
     * @return array|null The revoked login, or null if none of them are revoked
     */
    public function findRevokedLogin(array $logins): ?array
    {
        foreach ($logins as $login) {
            $revokedAt = $this->getRevokedAt($login['employeeId']);
            // The two times may come from different servers' clocks (with more than one IdP
            // instance), but clock skew large enough to matter here would already break SAML.
            if ($revokedAt !== null && $login['authnInstant'] <= $revokedAt) {
                return $login;
            }
        }
        return null;
    }

    /**
     * Get the logins recorded in a session.
     *
     * @return array A list of ['authority' => string, 'employeeId' => ?string, 'authnInstant' => int]
     */
    public static function getLoginsFromSession(Session $session): array
    {
        $logins = [];
        foreach ($session->getAuthorities() as $authority) {
            $authnInstant = $session->getAuthData($authority, 'AuthnInstant');
            if (!is_int($authnInstant)) {
                continue;
            }
            $attributes = $session->getAuthData($authority, 'Attributes');
            $employeeId = $attributes[self::EMPLOYEE_ID_ATTRIBUTE][0] ?? null;
            $logins[] = [
                'authority' => $authority,
                'employeeId' => is_string($employeeId) && $employeeId !== '' ? $employeeId : null,
                'authnInstant' => $authnInstant,
            ];
        }
        return $logins;
    }

    /**
     * The 'session.check_function'. SimpleSAMLphp calls this when a session is created
     * ($init = true) and each time an existing session is loaded. Returning anything but
     * true causes SimpleSAMLphp to discard the loaded session.
     *
     * This fails closed: if the revocation data cannot be read, the session is rejected.
     */
    public static function check(Session $session, bool $init = false): bool
    {
        if ($init) {
            return true;
        }

        $logins = self::getLoginsFromSession($session);
        if (empty($logins)) {
            return true;
        }

        try {
            $revokedLogin = self::fromConfig()->findRevokedLogin($logins);
        } catch (Throwable $t) {
            Logger::error(sprintf(
                'Session revocation: unable to check session, rejecting it (fail closed): %s',
                $t->getMessage()
            ));
            return false;
        }

        if ($revokedLogin !== null) {
            Logger::notice(sprintf(
                'Session revocation: rejected session with revoked login (authority: %s, employee_id: %s)',
                $revokedLogin['authority'],
                $revokedLogin['employeeId'] ?? '(none)'
            ));
            return false;
        }

        return true;
    }
}
