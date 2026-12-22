<?php

use Behat\Behat\Context\Context;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use Webmozart\Assert\Assert;

class WellKnownContext implements Context
{
    private ResponseInterface $response;

    /**
     * @When I request :url
     * @throws GuzzleException
     */
    public function iRequest(string $url): void
    {
        $client = new Client([
            'allow_redirects' => false,
            'http_errors' => false,
            // Disable SSL verification
            'verify' => false,
        ]);
        $this->response = $client->get($url);
    }

    /**
     * @Then the HTTP status code should be :statusCode
     */
    public function theHttpStatusCodeShouldBe(string $statusCode): void
    {
        Assert::same($this->response->getStatusCode(), (int)$statusCode);
    }

    /**
     * @Then I should be redirected to :url
     */
    public function iShouldBeRedirectedTo(string $url): void
    {
        Assert::same($this->response->getHeaderLine('Location'), $url);
    }
}
