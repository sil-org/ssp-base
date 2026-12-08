<?php

declare(strict_types=1);

namespace SimpleSAML\Module\silauth;

use Sil\PhpEnv\Env;
use SimpleSAML\Logger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enablement and bearer-token authorization shared by the silauth admin API endpoints
 * (under /module.php/silauth/api/).
 */
class AdminApi
{
    public const TOKENS_ENV = 'ADMIN_API_TOKENS';

    public const MIN_TOKEN_LENGTH = 32;

    /**
     * The accepted bearer tokens. More than one may be configured (comma-separated) so
     * that tokens can be rotated without downtime. Tokens shorter than MIN_TOKEN_LENGTH
     * are ignored.
     *
     * @return string[]
     */
    public static function getConfiguredTokens(): array
    {
        $value = Env::getString(self::TOKENS_ENV, '');
        $tokens = [];
        foreach (explode(',', $value ?? '') as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            if (strlen($token) < self::MIN_TOKEN_LENGTH) {
                Logger::warning(sprintf(
                    'Admin API: ignoring a %s entry shorter than %d characters',
                    self::TOKENS_ENV,
                    self::MIN_TOKEN_LENGTH
                ));
                continue;
            }
            $tokens[] = $token;
        }
        return $tokens;
    }

    /**
     * Check that the request carries a valid bearer token. The admin API is available only
     * when at least one valid token is configured.
     *
     * @return Response|null An error response (404 if no valid token is configured, 401 if the
     *     request's token is missing or invalid), or null if the request is authorized.
     */
    public static function authorize(Request $request): ?Response
    {
        $tokens = self::getConfiguredTokens();
        if (empty($tokens)) {
            return self::error(Response::HTTP_NOT_FOUND, 'Not found');
        }

        if (!self::hasValidToken($request, $tokens)) {
            Logger::warning(sprintf(
                'Admin API: unauthorized request to %s from %s',
                $request->getPathInfo(),
                self::describeRequester($request)
            ));
            return self::error(Response::HTTP_UNAUTHORIZED, 'Unauthorized', ['WWW-Authenticate' => 'Bearer']);
        }

        return null;
    }

    /**
     * @param string[] $tokens
     */
    private static function hasValidToken(Request $request, array $tokens): bool
    {
        $header = $request->headers->get('Authorization', '');
        if (!preg_match('/^Bearer\s+(\S+)\s*$/i', $header, $matches)) {
            return false;
        }
        $presented = $matches[1];

        // Compare against every token, without stopping early.
        $authorized = false;
        foreach ($tokens as $token) {
            if (hash_equals($token, $presented)) {
                $authorized = true;
            }
        }
        return $authorized;
    }

    /**
     * Describe where a request came from, for audit logs. Behind Cloudflare and a load
     * balancer, the connecting address (REMOTE_ADDR) is the load balancer's, so the client
     * address from the CF-Connecting-IP header is given first when present, otherwise the
     * X-Forwarded-For header is included. Both headers can be set by the client unless the
     * origin only accepts traffic through Cloudflare, so they are informational only.
     */
    public static function describeRequester(Request $request): string
    {
        $remoteAddr = $request->server->get('REMOTE_ADDR') ?? 'unknown';

        $connectingIp = trim((string)$request->headers->get('CF-Connecting-IP', ''));
        if ($connectingIp !== '') {
            return sprintf('%s (CF-Connecting-IP; REMOTE_ADDR: %s)', substr($connectingIp, 0, 64), $remoteAddr);
        }

        $forwardedFor = $request->headers->get('X-Forwarded-For');
        if (!empty($forwardedFor)) {
            return sprintf('%s (X-Forwarded-For: %s)', $remoteAddr, substr($forwardedFor, 0, 200));
        }
        return $remoteAddr;
    }

    public static function error(int $status, string $message, array $headers = []): JsonResponse
    {
        return new JsonResponse(['error' => $message], $status, $headers);
    }
}
