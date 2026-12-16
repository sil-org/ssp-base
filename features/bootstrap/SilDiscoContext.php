<?php

use GuzzleHttp\Client;
use PHPUnit\Framework\Assert;
use SimpleSAML\Database;

class SilDiscoContext extends FeatureContext
{
    protected const SP1_LOGOUT_PAGE = 'https://ssp-sp1.local/module.php/core/logout/sp1';

    // Must match ADMIN_API_TOKENS for ssp-idp2.local in compose.yaml
    private const IDP2_ADMIN_API_TOKEN = 'test-admin-api-token-0123456789abcdef';
    private const IDP2_SESSION_REVOCATION_URL = 'https://ssp-idp2.local/module.php/silauth/api/sessions/revoke';

    private ?int $sessionRevocationStatus = null;

    /** @var string[] Employee IDs whose sessions were revoked during the current scenario */
    private array $revokedEmployeeIds = [];

    /**
     * Remove the scenario's revocations so they cannot affect later logins as the same user.
     *
     * @AfterScenario @sessionRevocation
     */
    public function removeSessionRevocations(): void
    {
        if (empty($this->revokedEmployeeIds)) {
            return;
        }
        $database = Database::getInstance();
        foreach ($this->revokedEmployeeIds as $employeeId) {
            $database->write(
                'DELETE FROM session_revocation WHERE employee_id = :employee_id',
                ['employee_id' => $employeeId]
            );
        }
        $this->revokedEmployeeIds = [];
    }

    /**
     * @When I log in using my :idp credentials
     */
    public function iLogInUsingMyIdpCredentials($idp)
    {
        switch ($idp) {
            case 'IDP 1':
                $this->username = 'sildisco_idp1';
                $this->password = 'sildisco_password';
                break;

            case 'IDP 2':
                $this->username = 'sildisco_idp2';
                $this->password = 'sildisco_password';
                break;

            case 'IDP 3':
                $this->username = 'admin';
                $this->password = 'c';
                break;

            default:
                throw new Exception('credential name not recognized');
        }
        $this->iLogIn();
    }

    /**
     * @Then I should end up at my intended destination on :sp
     */
    public function iShouldEndUpAtMyIntendedDestinationOnSp($sp)
    {
        $this->waitForPage('module.php/core/welcome');
        $this->assertIAmOn($sp);
        $this->assertPageContainsText('This is a landing page');
    }

    /**
     * @When I login using password :password
     */
    public function iLoginUsingPassword($password)
    {
        $this->logInAs('admin', $password);
    }

    /**
     * @Given I have authenticated with IDP1 for :sp
     */
    public function iHaveAuthenticatedWithIdp1($sp)
    {
        $this->iGoToTheSpLoginPage($sp);
        $this->iClickOnTheTile('IDP 1');

        $this->waitForPage('module.php/core/loginuserpass');

        $this->username = 'sildisco_idp1';
        $this->password = 'sildisco_password';
        $this->iLogIn();

        $this->waitForPage('module.php/core/welcome');
    }

    /**
     * @Given I have authenticated with IDP2 for :sp
     */
    public function iHaveAuthenticatedWithIdp2($sp)
    {
        $this->iGoToTheSpLoginPage($sp);
        if (!in_array($sp, ["SP2", "SP4"])) { // SP2 & SP4 only have one IdP in their IDPList
            $this->iClickOnTheTile('IDP 2');
        }
        $this->username = 'sildisco_idp2';
        $this->password = 'sildisco_password';
        $this->iLogIn();
    }

    /**
     * @When the IDP2 sessions of employee :employeeId are revoked
     */
    public function theIdp2SessionsOfEmployeeAreRevoked(string $employeeId): void
    {
        $this->revokedEmployeeIds[] = $employeeId;
        $this->requestIdp2SessionRevocation($employeeId, self::IDP2_ADMIN_API_TOKEN);
        Assert::assertSame(204, $this->sessionRevocationStatus, 'Session revocation request failed');
    }

    /**
     * @When I request session revocation on IDP2 for employee :employeeId with token :token
     */
    public function iRequestSessionRevocationOnIdp2ForEmployeeWithToken(string $employeeId, string $token): void
    {
        $this->requestIdp2SessionRevocation($employeeId, $token);
    }

    /**
     * @Then the session revocation response status should be :status
     */
    public function theSessionRevocationResponseStatusShouldBe(int $status): void
    {
        Assert::assertSame($status, $this->sessionRevocationStatus);
    }

    private function requestIdp2SessionRevocation(string $employeeId, string $token): void
    {
        $client = new Client([
            'http_errors' => false,
            // Disable SSL verification
            'verify' => false,
        ]);
        $response = $client->post(self::IDP2_SESSION_REVOCATION_URL, [
            'headers' => ['Authorization' => 'Bearer ' . $token],
            'json' => ['employee_id' => $employeeId],
        ]);
        $this->sessionRevocationStatus = $response->getStatusCode();
    }

    /**
     * @When I log out of IDP1
     */
    public function iLogOutOfIdp1()
    {
        $this->visit(self::SP1_LOGOUT_PAGE);

        $this->waitForPage('module.php/core/welcome');
    }

    /**
     * @Given I am visiting :sp
     */
    public function iAmVisiting($sp)
    {
        $this->waitForPage('module.php/core/welcome');
        $this->assertIAmOn($sp);
    }

    /**
     * @Given I remove session cookies for that site
     * 
     * This removes the two SSP cookies for the site we are currently sitting on
     */
    public function iRemoveSessionCookiesForThatSite()
    {
        $session = $this->getSession();
        $session->setCookie('SSPAUTHTOKEN', null);
        $session->setCookie('SimpleSAML', null);
    }

    /**
     * @Then I should be prompted for a username and password
     */
    public function iShouldBePromptedForAUsernameAndPassword()
    {
        $this->waitForPage('module.php/core/loginuserpass');

        $this->assertPageBodyContainsText('Enter your username and password');
    }

    /**
     * @Then I should be prompted for a username and password on :idp
     */
    public function iShouldBePromptedForAUsernameAndPasswordOn($idp)
    {
        $this->waitForPage('module.php/silauth/loginuserpass');

        // Turn "idp3" to "IDP 3"
        $idpName = substr_replace(strtoupper($idp), " ", 3, 0);

        $this->assertPageBodyContainsText($idpName . ' Sign in');
    }

    /**
     * @Then I should see the metadata in XML format
     */
    public function iShouldSeeTheMetadataInXmlFormat()
    {
        $contentType = $this->getSession()->getResponseHeader('Content-Type');
        Assert::assertEquals('application/xml', $contentType);

        Assert::assertEquals(200, $this->getSession()->getStatusCode());

        $sslContext = stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
            ],
        ]);
        $xml = file_get_contents($this->getSession()->getCurrentUrl(), false, $sslContext);
        Assert::assertNotFalse($xml, "Could not retrieve metadata XML");
        Assert::assertStringContainsString(
            'entityID="ssp-hub.local"',
            $xml,
            "page doesn't contain entityID"
        );
    }

    /**
     * @Then I should not see an :idpName tile
     */
    public function iShouldNotSeeAnIdpTile(string $idpName): void
    {
        $this->waitForPage('module.php/sildisco/disco');

        $tiles = $this->getSession()->getPage()->findAll('css', 'button[data-entityid]');
        Assert::assertNotEmpty($tiles, 'Found no IdP tiles at all');
        $entityIds = array_map(fn($tile) => $tile->getAttribute('data-entityid'), $tiles);
        Assert::assertNotContains(self::getIdpEntityId($idpName), $entityIds);
    }

    /**
     * Do what the discovery page does when a tile is clicked (return to the Hub with the chosen
     * IdP's entity ID), but without the discovery page's check that the SP may use that IdP.
     *
     * @When I bypass the discovery page and choose :idpName directly
     */
    public function iBypassTheDiscoveryPageAndChooseDirectly(string $idpName): void
    {
        $this->waitForPage('module.php/sildisco/disco');

        $query = parse_url($this->getSession()->getCurrentUrl(), PHP_URL_QUERY);
        parse_str((string)$query, $discoParams);
        Assert::assertStringContainsString('/saml/sp/discoResponse?AuthID=', $discoParams['return'] ?? '');

        $this->visit($discoParams['return'] . '&' . http_build_query([
            $discoParams['returnIDParam'] => self::getIdpEntityId($idpName),
        ]));
    }

    /**
     * The Hub may refuse an IdP either before or after the user logs in there, so don't require a
     * login prompt.
     *
     * @When I log in using my :idpName credentials if prompted
     */
    public function iLogInUsingMyIdpCredentialsIfPrompted(string $idpName): void
    {
        if (str_starts_with($this->getSession()->getCurrentUrl(), self::getIdpEntityId($idpName) . '/')) {
            $this->iLogInUsingMyIdpCredentials($idpName);
        }
    }

    /**
     * Ending up on the Hub shows that the Hub made the decision: a failed login would have left us
     * on the IdP, and a successful one would have taken us to the SP.
     *
     * @Then I should have been refused by the Hub
     */
    public function iShouldHaveBeenRefusedByTheHub(): void
    {
        // Let any redirects after the login finish.
        $this->getSession()->wait(5000, <<<JS
  document.readyState === "complete"
  && (window.location.host === "ssp-hub.local" || window.location.href.includes("module.php/core/welcome"))
JS);
        Assert::assertStringStartsWith(
            'https://ssp-hub.local/',
            $this->getSession()->getCurrentUrl(),
            'The Hub did not refuse the login'
        );
        $this->assertPageBodyContainsText('Error');
    }

    /**
     * An SP with a session skips the Hub and goes straight to its landing page, so being sent to the
     * discovery page shows that there is no session. Only usable for SPs that have multiple IdPs.
     *
     * @Then I should not be logged in to :sp
     */
    public function iShouldNotBeLoggedInTo(string $sp): void
    {
        $this->iGoToTheSpLoginPage($sp);
        $this->waitForPage('module.php/sildisco/disco');
    }

    private static function getIdpEntityId(string $idpName): string
    {
        // Turn "IDP 2" into "https://ssp-idp2.local"
        return 'https://ssp-' . strtolower(str_replace(' ', '', $idpName)) . '.local';
    }

    /**
     * Asserts if we are on a particular SP's domain
     */
    private function assertIAmOn($sp)
    {
        $currentUrl = $this->getSession()->getCurrentUrl();
        Assert::assertStringStartsWith(
            'https://ssp-' . strtolower($sp) . '.local',
            $currentUrl,
            'Did NOT end up at ' . $sp
        );
    }

}
