<?php

declare(strict_types=1);

namespace SimpleSAML\Module\silauth\Controller;

use Closure;
use InvalidArgumentException;
use JsonException;
use SimpleSAML\Logger;
use SimpleSAML\Module\silauth\AdminApi;
use SimpleSAML\Module\silauth\SessionRevocation;
use SimpleSAML\Session;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * POST /module.php/silauth/api/sessions/revoke
 *
 * Headers: Authorization: Bearer <token>   (a token listed in ADMIN_API_TOKENS)
 * Body:    {"employee_id": "12345"}  to revoke one user's sessions, or
 *          {"all": true}             to revoke all sessions.
 *
 * Responses: 204 revoked; 400 invalid body; 401 missing/invalid token;
 *            404 no admin API token configured, or SESSION_REVOCATION_ENABLED is not true;
 *            500 revocation could not be recorded.
 */
class SessionRevocationController
{
    /**
     * Returns the SessionRevocation to use. Replaceable for tests.
     *
     * @var Closure|null
     */
    private static ?Closure $revocationFactory = null;

    /**
     * For tests: override how the SessionRevocation is created. Pass null to restore the default.
     */
    public static function setRevocationFactory(?Closure $factory): void
    {
        self::$revocationFactory = $factory;
    }

    public function revoke(Request $request): Response
    {
        /* This API never uses a session. Without one loaded, log messages are deferred until
         * shutdown, when the Logger tries to create a session (and set its cookie) after the
         * response has been sent, logging "Error creating session: Headers already sent." A
         * transient session sets no cookie and is never stored. */
        Session::useTransientSession();

        // Without the session check, a revocation would be recorded but not enforced.
        if (!SessionRevocation::isEnabled()) {
            return AdminApi::error(Response::HTTP_NOT_FOUND, 'Not found');
        }

        $authError = AdminApi::authorize($request);
        if ($authError !== null) {
            return $authError;
        }

        try {
            $body = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return AdminApi::error(Response::HTTP_BAD_REQUEST, 'Request body must be valid JSON');
        }
        if (!is_array($body)) {
            return AdminApi::error(Response::HTTP_BAD_REQUEST, 'Request body must be a JSON object');
        }

        $hasEmployeeId = array_key_exists('employee_id', $body);
        $hasAll = array_key_exists('all', $body);
        if ($hasEmployeeId === $hasAll) {
            return AdminApi::error(Response::HTTP_BAD_REQUEST, 'Provide exactly one of "employee_id" or "all"');
        }
        if ($hasAll && $body['all'] !== true) {
            return AdminApi::error(Response::HTTP_BAD_REQUEST, '"all" must be true');
        }
        if ($hasEmployeeId) {
            if (!is_string($body['employee_id'])) {
                return AdminApi::error(Response::HTTP_BAD_REQUEST, '"employee_id" must be a string');
            }
            try {
                SessionRevocation::assertValidEmployeeId($body['employee_id']);
            } catch (InvalidArgumentException $e) {
                return AdminApi::error(Response::HTTP_BAD_REQUEST, $e->getMessage());
            }
        }

        $target = $hasAll ? 'all users' : 'employee_id ' . $body['employee_id'];
        try {
            $revocation = self::$revocationFactory !== null
                ? (self::$revocationFactory)()
                : SessionRevocation::fromConfig();
            if ($hasAll) {
                $revocation->revokeAll();
            } else {
                $revocation->revokeUser($body['employee_id']);
            }
        } catch (Throwable $t) {
            Logger::error(sprintf('Session revocation: failed to revoke sessions of %s: %s', $target, $t->getMessage()));
            return AdminApi::error(Response::HTTP_INTERNAL_SERVER_ERROR, 'Unable to revoke sessions');
        }

        Logger::notice(sprintf(
            'Session revocation: revoked sessions of %s (requested from %s)',
            $target,
            AdminApi::describeRequester($request)
        ));
        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
