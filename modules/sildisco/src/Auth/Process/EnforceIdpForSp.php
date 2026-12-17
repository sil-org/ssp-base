<?php

namespace SimpleSAML\Module\sildisco\Auth\Process;

use SimpleSAML\Auth\ProcessingFilter;
use SimpleSAML\Error\Error;
use SimpleSAML\Error\MetadataNotFound;
use SimpleSAML\Logger;
use SimpleSAML\Metadata\MetaDataStorageHandler;
use SimpleSAML\Module\sildisco\IdPDisco;

/**
 * Refuses a login if the SP may not use the IdP that authenticated the user, according to the
 * SPList, IDPList and excludeByDefault metadata entries (see IdPDisco::getReducedIdpList()).
 *
 * The discovery page only offers the permitted IdPs, but that is not enough: the browser carries the
 * choice back to the Hub, where SimpleSAMLphp accepts any IdP it has metadata for, and discovery is
 * skipped entirely in some cases. This filter checks the IdP that was actually used, however it was
 * chosen.
 *
 * Only for use on a Hub. It must run before the Hub sends its response to the SP.
 */
class EnforceIdpForSp extends ProcessingFilter
{
    private const IDP_KEY = 'saml:sp:IdP'; // the state key for the entity ID of the IdP that was used

    /**
     * @inheritDoc
     * @throws Error if the SP may not use the IdP, or if either of them is unknown
     */
    public function process(array &$state): void
    {
        $idpEntityId = $state[self::IDP_KEY] ?? null;
        $spEntityId = $state['SPMetadata']['entityid'] ?? null;

        if (!self::isAllowed($idpEntityId, $spEntityId)) {
            Logger::warning(sprintf(
                'EnforceIdpForSp: refused login, because SP %s may not use IdP %s',
                var_export($spEntityId, true),
                var_export($idpEntityId, true)
            ));
            throw new Error('NOACCESS', null, 403);
        }
    }

    private static function isAllowed(?string $idpEntityId, ?string $spEntityId): bool
    {
        if (empty($idpEntityId) || empty($spEntityId)) {
            return false;
        }

        try {
            $idpMetadata = MetaDataStorageHandler::getMetadataHandler()
                ->getMetaData($idpEntityId, 'saml20-idp-remote');
            $allowedIdps = IdPDisco::getReducedIdpList([$idpEntityId => $idpMetadata], $spEntityId);
        } catch (MetadataNotFound) {
            return false;
        }

        return array_key_exists($idpEntityId, $allowedIdps);
    }
}
