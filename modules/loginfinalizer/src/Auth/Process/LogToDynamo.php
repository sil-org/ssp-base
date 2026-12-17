<?php

namespace SimpleSAML\Module\loginfinalizer\Auth\Process;

use Aws\DynamoDb\Marshaler;
use Aws\Sdk;
use Exception;
use Sil\PhpEnv\Env;
use SimpleSAML\Auth\ProcessingFilter;
use SimpleSAML\Logger;
use SimpleSAML\Module\loginfinalizer\SpEntityId;

/**
 * Logs information about each successful login to an AWS DynamoDB table.
 *
 * Intended to run on the authoritative IdP -- not on a Hub/proxy in front of
 * it -- so the SP field reflects the true originating SP via
 * SpEntityId::resolve(), rather than the Hub's own entity ID. When the login
 * was proxied through a Hub, that Hub's entity ID is logged separately in the
 * 'Hub' field (SpEntityId::resolveHub()); the field is omitted otherwise.
 *
 * The user's IP address is logged in the 'IP' field (see resolveClientIp()):
 * Cloudflare's CF-Connecting-IP header when present and valid, otherwise the
 * first X-Forwarded-For entry, otherwise REMOTE_ADDR. The field is omitted if
 * no address is available.
 *
 * Required config: 'dynamoRegion' (e.g. 'us-east-1'), 'dynamoLogTable'
 * (e.g. 'sildisco_prod_user-log'). Optional: 'dynamoEndpoint', only needed
 * for local dynamodb-local testing.
 */
class LogToDynamo extends ProcessingFilter
{
    private const SECONDS_PER_YEAR = 31536000; // 60 * 60 * 24 * 365

    private ?string $dynamoEndpoint;

    private ?string $dynamoRegion;

    private ?string $dynamoLogTable;

    public function __construct(array $config, mixed $reserved)
    {
        parent::__construct($config, $reserved);

        $this->dynamoEndpoint = $config['dynamoEndpoint'] ?? null;
        $this->dynamoRegion = $config['dynamoRegion'] ?? null;
        $this->dynamoLogTable = $config['dynamoLogTable'] ?? null;
    }

    public function process(array &$state): void
    {
        // Build the log item inside the try too, so a failure anywhere in
        // audit logging can never block the login itself.
        try {
            $logContents = $this->buildLogContents($state);

            $appLogContents = $logContents;
            unset(
                $appLogContents['CN'],
                $appLogContents['EduPersonPrincipalName'],
                $appLogContents['ID'],
                $appLogContents['ExpiresAt']
            );
            Logger::notice('loginfinalizer: login ' . json_encode($appLogContents, JSON_UNESCAPED_SLASHES));

            if (!$this->isConfigured()) {
                return;
            }

            $this->getDynamoDbClient()->putItem([
                'TableName' => $this->dynamoLogTable,
                'Item' => (new Marshaler())->marshalJson(json_encode($logContents)),
            ]);
        } catch (Exception $e) {
            Logger::error('loginfinalizer: Unable to log to Dynamo: ' . $e->getMessage());
        }
    }

    /**
     * Build the log item for the current state. Public (despite having no
     * external callers besides tests) because it's pure/side-effect-free and
     * is the part of this filter worth unit testing without a real Dynamo
     * connection.
     */
    public function buildLogContents(array $state, ?array $server = null): array
    {
        $contents = array_merge(
            $this->getUserAttributes($state),
            [
                'ID' => uniqid(),
                'IDP' => $this->getIdp($state),
                'SP' => SpEntityId::resolve($state) ?? 'SP entity ID not available',
                'Time' => date('Y-m-d H:i:s'),
                'ExpiresAt' => time() + self::SECONDS_PER_YEAR,
            ]
        );

        // Only present when the login was proxied through a Hub; absent means
        // the SP talked to this IdP directly (Dynamo rejects empty strings).
        $hub = SpEntityId::resolveHub($state);
        if (!empty($hub)) {
            $contents['Hub'] = $hub;
        }

        $ip = self::resolveClientIp($server ?? $_SERVER);
        if ($ip !== null) {
            $contents['IP'] = $ip;
        }

        return $contents;
    }

    /**
     * Get the user's IP address, checking in order:
     *
     * 1. Cloudflare's CF-Connecting-IP header.
     * 2. The first X-Forwarded-For entry: the original client, as reported by
     *    the proxies in front of us. Later entries are those proxies, so they
     *    are never used.
     * 3. REMOTE_ADDR.
     *
     * The first one holding a valid IPv4/IPv6 address wins. Note that these
     * headers can be forged: the client controls the first X-Forwarded-For
     * entry, and can set CF-Connecting-IP if it reaches this server without
     * going through Cloudflare.
     *
     * @param array $server Server/request variables, normally $_SERVER.
     * @return string|null A valid IP address, or null if none found.
     */
    public static function resolveClientIp(array $server): ?string
    {
        $xffEntries = explode(',', (string)($server['HTTP_X_FORWARDED_FOR'] ?? ''));
        $candidates = [
            $server['HTTP_CF_CONNECTING_IP'] ?? '',
            array_shift($xffEntries),
            $server['REMOTE_ADDR'] ?? '',
        ];

        foreach ($candidates as $candidate) {
            $ip = trim((string)$candidate);
            if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                return $ip;
            }
        }

        return null;
    }

    private function isConfigured(): bool
    {
        return !empty($this->dynamoRegion) && !empty($this->dynamoLogTable);
    }

    private function getDynamoDbClient()
    {
        $sdkConfig = [
            'region' => $this->dynamoRegion,
        ];

        $awsKey = Env::getString('AWS_ACCESS_KEY_ID', Env::getString('DYNAMO_ACCESS_KEY_ID', ''));
        $awsSecret = Env::getString('AWS_SECRET_ACCESS_KEY', Env::getString('DYNAMO_SECRET_ACCESS_KEY', ''));
        if (!empty($awsKey) && !empty($awsSecret)) {
            $sdkConfig['credentials'] = [
                'key' => $awsKey,
                'secret' => $awsSecret,
            ];
        }

        if (!empty($this->dynamoEndpoint)) {
            $sdkConfig['endpoint'] = $this->dynamoEndpoint;
        }

        return (new Sdk($sdkConfig))->createDynamoDb();
    }

    private function getIdp(array $state): string
    {
        return $state['Source']['entityid']
            ?? $state['Source']['entityID']
            ?? 'IDP entity ID not available';
    }

    // Get the current user's common name attribute and/or eduPersonPrincipalName and/or employeeNumber,
    // from the pre-AttributeLimit snapshot so they're logged even when the SP isn't allowed to receive them.
    private function getUserAttributes(array $state): array
    {
        $attributes = SnapshotAttributes::get($state);

        $userAttrs = [];
        $userAttrs = $this->addUserAttribute(
            $userAttrs,
            'CN',
            $this->getAttributeFrom($attributes, 'urn:oid:2.5.4.3', 'cn')
        );
        $userAttrs = $this->addUserAttribute(
            $userAttrs,
            'EduPersonPrincipalName',
            $this->getAttributeFrom($attributes, 'urn:oid:1.3.6.1.4.1.5923.1.1.1.6', 'eduPersonPrincipalName')
        );
        return $this->addUserAttribute(
            $userAttrs,
            'EmployeeNumber',
            $this->getAttributeFrom($attributes, 'urn:oid:2.16.840.1.113730.3.1.3', 'employeeNumber')
        );
    }

    private function getAttributeFrom(array $attributes, string $oidKey, string $friendlyKey): string
    {
        if (!empty($attributes[$oidKey])) {
            return $attributes[$oidKey][0];
        }

        if (!empty($attributes[$friendlyKey])) {
            return $attributes[$friendlyKey][0];
        }

        return '';
    }

    // Dynamodb rejects empty-string values, so only include attributes that have a value.
    private function addUserAttribute(array $attributes, string $attrKey, string $attr): array
    {
        if (!empty($attr)) {
            $attributes[$attrKey] = $attr;
        }

        return $attributes;
    }
}
