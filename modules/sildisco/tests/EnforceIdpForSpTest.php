<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleSAML\Configuration;
use SimpleSAML\Error\Error;
use SimpleSAML\Module\sildisco\Auth\Process\EnforceIdpForSp;

class EnforceIdpForSpTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        Configuration::setConfigDir(__DIR__ . '/fixtures/config/');
    }

    private static function getState(?string $idp, ?string $sp): array
    {
        $state = ['Attributes' => ['cn' => ['tester']]];
        if ($idp !== null) {
            $state['saml:sp:IdP'] = $idp;
        }
        if ($sp !== null) {
            $state['SPMetadata'] = ['entityid' => $sp];
        }
        return $state;
    }

    private static function runFilter(array &$state): void
    {
        $config = []; // passed by reference
        (new EnforceIdpForSp($config, null))->process($state);
    }

    public static function allowedProvider(): array
    {
        return [
            'SP is in SPList, IdP is in IDPList' => ['idp-with-splist', 'sp-listed'],
            'IdP has no SPList, IdP is in IDPList' => ['idp-good', 'sp-not-listed'],
            'neither has a list' => ['idp-good', 'sp-without-idplist'],
            'excluded by default, but IdP is in IDPList' => ['idp-excluded-by-default', 'sp-listed'],
        ];
    }

    #[DataProvider('allowedProvider')]
    public function testAllowed(string $idp, string $sp): void
    {
        $state = self::getState($idp, $sp);
        $expectedState = $state;

        self::runFilter($state);

        $this->assertSame($expectedState, $state);
    }

    public static function refusedProvider(): array
    {
        return [
            'SP is not in SPList, though IdP is in IDPList' => ['idp-with-splist', 'sp-not-listed'],
            'SP is not in SPList, and has no IDPList' => ['idp-with-splist', 'sp-without-idplist'],
            'IdP is not in IDPList, though SP is in SPList' => ['idp-with-splist', 'sp-listed-without-idp'],
            'IdP is not in IDPList, and has no SPList' => ['idp-good', 'sp-listed'],
            'excluded by default, and SP has no IDPList' => ['idp-excluded-by-default', 'sp-without-idplist'],
            'no metadata for IdP' => ['idp-unknown', 'sp-without-idplist'],
            'no metadata for SP' => ['idp-good', 'sp-unknown'],
            'IdP missing from state' => [null, 'sp-without-idplist'],
            'SP missing from state' => ['idp-good', null],
        ];
    }

    #[DataProvider('refusedProvider')]
    public function testRefused(?string $idp, ?string $sp): void
    {
        $state = self::getState($idp, $sp);

        $this->expectException(Error::class);
        $this->expectExceptionMessage('NOACCESS');

        self::runFilter($state);
    }
}
