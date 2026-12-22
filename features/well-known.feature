Feature: Well-known URLs

  Scenario: Redirect to the change-password page
    When I request "https://ssp-idp1.local/.well-known/change-password"
    Then the HTTP status code should be 302
    And I should be redirected to "https://pwmanager.local/#/password/create"

  Scenario: No change-password page is configured
    When I request "https://ssp-hub.local/.well-known/change-password"
    Then the HTTP status code should be 404

  # Browsers request this to find out whether a site's status codes can be trusted
  Scenario: Well-known URL that does not exist
    When I request "https://ssp-idp1.local/.well-known/resource-that-should-not-exist-whose-status-code-should-not-be-200"
    Then the HTTP status code should be 404
