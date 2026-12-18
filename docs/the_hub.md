The hub will need its certs, `config.php` and `authsources.php` files as a normal simplesamlphp installation. Examples of these can be found in the `./development/hub` folder. (Note the `discoURL` entry in the `authsources.php` file.)

### Metadata files
The hub should use the `saml20-*-remote.php`  files from [ssp-base](https://github.com/sil-org/ssp-base) in `/data/vendor/simplesamlphp/simplesamlphp/metadata/`.  These pull in metadata from all the files named `idp-*.php` and `sp-*.php` respectively, including those in sub-folders.

In order for forced re-authentication to be limited only to situations which warrant it, the `saml20-idp-hosted.php` file should include an authproc as such ...
>  [
>     'class' =>'sildisco:TrackIdps',
>  ]

#### IDP Remote metadata

##### IDPNamespace
Each metadata stanza should include an `IDPNamespace` entry that includes no special characters.  This is intended for namespacing the `NameId` value in the Auth Proc `AddIdp2NameId.php`.
It is also used by the `TagGroup.php` Auth Proc to convert group names into the form ...

`idp|<IDPNamespace>|<group name>`.

##### SPList
In order to limit access to an IdP to only certain SP's, add an `'SPList'` array entry to the metadata for the IdP.  The values of this array should match the `entityid` values from the `sp-remote.php` metadata.

##### Enforcement
The discovery page only offers the IdPs that the SP is permitted to use, according to `SPList`, `IDPList` and `excludeByDefault`. After the user returns from the IdP, the `EnforceIdpForSp.php` Auth Proc checks the IdP that was actually used against the same rules, and refuses the login if it is not permitted. The user sees the Hub's generic error page (HTTP 403); only when `SHOW_SAML_ERRORS` is `true` does the page also show the `NOACCESS` error code. The Hub logs a warning beginning `EnforceIdpForSp: refused login`, naming the SP and the IdP. This is needed because the user's browser can ask the Hub for any IdP without using the discovery page. It is enabled automatically when `HUB_MODE` is `true`.

### Forced IdP discovery
The `dockerbuild/ssp-overrides/sp-php.patch` file ensures that if an SP is allowed to access more than one IdP, then the user will be forced back to the IdP discovery page, even if they are already authenticated through one of those IdP's.

The reason for this is to ensure that the user has a chance to decide which of their identities is used for that SP.

The patch also ensures that the hub never answers an SP from its own session alone. Every authentication request, including one from an SP that is allowed only one IdP, is sent on to an IdP (directly, or via the discovery page when more than one IdP is allowed). If the IdP still has a valid session, the user is returned without a login prompt. If the IdP session has been invalidated (see the silauth "Session Revocation" section in the README), the user must log in again, even though the hub session is still valid. This means that invalidating sessions only requires action at the IdP.
