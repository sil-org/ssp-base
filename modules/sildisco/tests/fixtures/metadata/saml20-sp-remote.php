<?php

$acs = [
    [
        'Binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST',
        'Location' => 'http://sp/acs',
    ],
];

$metadata['sp-listed'] = [
    'AssertionConsumerService' => $acs,
    'IDPList' => ['idp-with-splist', 'idp-excluded-by-default'],
];

// In the SPList of idp-with-splist, but does not want that IdP
$metadata['sp-listed-without-idp'] = [
    'AssertionConsumerService' => $acs,
    'IDPList' => ['idp-good'],
];

// Wants idp-with-splist, but is not in its SPList
$metadata['sp-not-listed'] = [
    'AssertionConsumerService' => $acs,
    'IDPList' => ['idp-with-splist', 'idp-good'],
];

$metadata['sp-without-idplist'] = [
    'AssertionConsumerService' => $acs,
];
