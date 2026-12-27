# Corporate Single Sign-On: OpenID Connect (OIDC) & SAML 2.0 (Plugins)

> **Plugins (`oidc-auth` & `saml-auth`)**: Built-in official plugins for enterprise identity integration. Enable them on demand under **Integration → Plugin Catalog** (`/plugins`). See [Plugin system & developer guide](plugin-development.md).

AiPBX includes native enterprise Single Sign-On (SSO) support through two official plugins:
1. **OpenID Connect (`oidc-auth`)**: Standard OAuth 2.0 / OIDC Core 1.0 authentication profile.
2. **SAML 2.0 (`saml-auth`)**: Enterprise SAML 2.0 Web Browser SSO profile (Service Provider - SP role) with cryptographic XML signature verification.

Both plugins seamlessly integrate with the web login portal, support mobile client authentication via app deep-links (`aipbx://auth`), and offer **Just-In-Time (JIT) user auto-provisioning** with automatic role assignment.

---

## Supported Identity Providers (IdP)

Out-of-the-box compatibility has been verified with major enterprise identity and access management (IAM) platforms:
- **Microsoft Entra ID** (formerly Azure Active Directory — Enterprise Applications & App Registrations)
- **Okta** (OIDC Web Apps & SAML 2.0 Applications)
- **Keycloak** (Open Source Identity and Access Management)
- **Authentik** & **Authelia**
- **Active Directory Federation Services (ADFS)** (Windows Server)
- **Google Workspace** (Cloud Identity & Google SAML Apps)
- **PingFederate** & **OneLogin**

---

## 1. OpenID Connect (OIDC) Plugin (`oidc-auth`)

The OIDC plugin connects AiPBX to any OpenID Provider (OP) implementing discovery and token exchange.

### Key Features
* **Dynamic OpenID Discovery:** Automatically resolves authorization, token, userinfo, and jwks endpoints directly from the provider's discovery URL (e.g. `https://login.microsoftonline.com/{tenant-id}/v2.0/.well-known/openid-configuration`). Discovery metadata is cached in persistent KV storage (`sys_plugin_kv`).
* **Admin Discovery Tester:** The plugin detail page (`/plugins/detail?slug=oidc-auth`) includes an interactive validation tool to test discovery endpoints and display available token claims in real time.
* **Security & Token Exchange:** Enforces cryptographically random `state` and `nonce` parameters against Cross-Site Request Forgery (CSRF) and replay attacks. Client secrets are encrypted at rest using AiPBX's `SecretBox`.

### Configuration
| Setting Key | Description | Example / Default |
|---|---|---|
| `issuer_url` | OpenID Provider base URL or discovery endpoint | `https://auth.company.com/realms/corp` |
| `client_id` | OAuth 2.0 Client ID assigned by your provider | `aipbx-client` |
| `client_secret` | OAuth 2.0 Client Secret (encrypted at rest) | `••••••••` |
| `redirect_uri` | Callback URL registered in your identity provider | `https://pbx.company.com/auth/oidc/callback` |
| `scopes` | OAuth scopes to request | `openid profile email` |
| `default_role` | Fallback role for newly provisioned users | `user` (`admin`, `cc_manager`, `cc_agent`) |
| `role_claim_path` | Token claim path used to resolve roles | `roles` or `groups` |
| `extension_claim_name` | Optional claim with the user's extension number (see [Extension from the identity provider](#extension-from-the-identity-provider-oidc)) | `aipbx_extension` |
| `allowed_domains` | Comma-separated email domain allowlist | `company.com, subsidiaries.com` |
| `avatar_claim_name` | Claim containing the profile photo URL (empty disables sync) | `picture` |
| `avatar_sync_mode` | `missing_only` (keep manually uploaded photos) or `always` | `missing_only` |

---

## 2. SAML 2.0 Web Browser SSO Plugin (`saml-auth`)

The SAML plugin operates as an enterprise **Service Provider (SP)**, receiving and validating SAML 2.0 Assertions sent via HTTP-POST binding.

### Key Features
* **SP Metadata Endpoint:** AiPBX publishes standard SAML EntityDescriptor XML at `https://<server>/auth/saml/metadata`.
* **Assertion Consumer Service (ACS):** Inbound assertion reception at `https://<server>/auth/saml/acs`.
* **One-Click IdP Metadata XML Importer:** Administrators can paste or upload the federation metadata XML exported from Microsoft Entra ID, Okta, Keycloak, or ADFS. The parser extracts Entity ID, SingleSignOnService URL, and X.509 public signing certificates automatically.
* **Cryptographic XML-DSig Verification:** Validates SHA-256 and SHA-1 digital signatures using the IdP's public certificate, canonicalizing enveloped XML elements (`C14N`).
* **Replay & Temporal Integrity:** Validates assertion conditions, audience restrictions, destination endpoints, and `NotBefore` / `NotOnOrAfter` timestamps with a 120-second clock skew tolerance.

### Configuration
| Setting Key | Description | Example / Default |
|---|---|---|
| `sp_entity_id` | Unique Service Provider Entity ID (defaults to server URL) | `https://pbx.company.com` |
| `idp_entity_id` | Issuer / Entity ID of the Identity Provider | `https://sts.windows.net/{tenant-id}/` |
| `idp_sso_url` | IdP SingleSignOnService HTTP-POST endpoint | `https://login.microsoftonline.com/.../saml2` |
| `idp_x509_cert` | X.509 Public Certificate of the IdP (PEM format) | `-----BEGIN CERTIFICATE-----...` |
| `nameid_format` | SAML NameID Policy Format | `emailAddress` (`persistent`, `transient`) |
| `default_role` | Default system role assigned to new users | `user` |
| `role_attribute` | SAML attribute name mapping to AiPBX roles | `http://schemas.microsoft.com/ws/2008/06/identity/claims/role` |
| `allowed_domains` | Email domain restrictions | `company.com` |
| `avatar_attribute` | Optional SAML attribute with a photo URL or base64 image (`thumbnailPhoto` / `jpegPhoto`) | *(empty / disabled)* |
| `avatar_sync_mode` | `missing_only` (keep manually uploaded photos) or `always` | `missing_only` |

---

> **Start the sign-in from the AiPBX login page.** A SAML response must answer a request started in the same browser and is accepted once, so a sign-in started from the Identity Provider's own portal (IdP-initiated) is refused. Assertions must carry a bearer subject confirmation and an audience restriction, as the SAML Web Browser SSO profile requires.

If your browser withholds the SAML cookie on the identity provider's cross-site POST, AiPBX
offers **Continue SAML sign-in**. This submits the response from the PBX's own page and checks a
short-lived first-party cookie from the start of the sign-in. If the browser blocked both cookies,
allow cookies for the PBX and start a new sign-in.

## Just-In-Time (JIT) Auto-Provisioning & Role Mapping

When a user signs in through corporate SSO for the first time:
1. **Identity Extraction:** Username and email are extracted from identity claims (`preferred_username`, `email`, or SAML `NameID`).
2. **Domain Verification:** If `allowed_domains` is configured, only matching corporate email domains are accepted.
3. **Collision Avoidance:** If a matching username or email already exists in `sys_users`, the account is securely linked; otherwise a new user row is created with a strong random password hash.
4. **Role Assignment:** If a role claim is present in the token or assertion, it is mapped to system roles (`admin`, `cc_manager`, `cc_agent`, `user`). If no mapping matches, it falls back to the configured `default_role`.
5. **Profile Photo Sync (Optional):** Both `oidc-auth` (via `avatar_claim_name`, default `picture`) and `saml-auth` (via `avatar_attribute`, supporting URLs or base64 `thumbnailPhoto`/`jpegPhoto`) can import the user's profile photo automatically. Images are fetched server-side with DNS pinning, SSRF guards (blocking loopback, IMDS, and unrelated private networks), a 2 MB download cap, and GD validation/re-encoding through `LayoutThemeService::saveUserAvatarBytes()` — external URLs are never hotlinked in the browser. Set `avatar_sync_mode` to `missing_only` (default) to preserve photos uploaded manually under **My Phone → Appearance**, or `always` to refresh on every sign-in. Leave the claim/attribute name empty to disable syncing.

### Extension from the identity provider (OIDC)

With **Extension Claim Name** set (for example `aipbx_extension` or a nested path like `aipbx.extension`), the OIDC plugin reads the
user's extension number from that claim. Add the scope that carries the claim to **Scopes**.

- **A user created at their first sign-in** gets that extension, as if it had been added under
  **System → Users**: a new SIP password, and the change waits on the **Apply** page like any other
  portal change. The value must be 3 to 6 digits and must not be used by another user or by any
  other internal number (queue, IVR, conference…). If it is not valid or is taken, the user is
  created without an extension and is told why.
- **An existing user** keeps their extension: a sign-in never changes it. If the claim says a
  different number, or the user has no extension, or the value is not valid, the user is warned
  at sign-in that the identity provider has the wrong extension. The audit log records each warning
  (*Security*, action `oidc_extension`).
- **A sign-in never fails because of the claim.** The mobile app's SSO sign-in has no portal page,
  so its warnings are only in the audit log.

In authentik, for example, keep the number as a user attribute and expose it with a scope mapping
(scope `aipbx`) whose expression returns `{"aipbx_extension": request.user.attributes.get("aipbx_extension")}`.
Then add `aipbx` to **Scopes**.

---

## Mobile Client Deep-Linking

The Android and iOS apps support corporate SSO out of the box. Clicking the SSO login button on a mobile client opens the organization's authentication portal in a secure web tab. Upon successful authentication, AiPBX issues a single-use authorization code and redirects back to the mobile app via deep-linking:
```
aipbx://auth?success=1&code=<auth_token>
```
The mobile application exchanges the code for a local session token, enabling corporate login without storing passwords on the mobile device.

---

## Security & Best Practices
* **Keep Certificates Current:** IdP signing certificates typically expire every 1–3 years. When updating certificates in Microsoft Entra ID or Okta, update the certificate in AiPBX before the old certificate expires to prevent sign-in interruptions.
* **Restricting Access by Group:** For strict access control, assign the AiPBX enterprise application only to designated groups within your corporate IdP directory.
* **Audit Logging:** Every successful and failed SSO attempt is recorded in the security audit log (`sys_audit_log`) with client IP address, User-Agent, and detailed diagnostic error messages.

---

## Sign In Only Through the Identity Provider

Under **Security → Sign-in → Sign in only through the identity provider**, choose SAML or OpenID Connect. Then local passwords,
passkeys, Google sign-in and the password reset stop working for signing in, and the sign-in page goes straight to the
provider.

- **You cannot turn it on by mistake.** It can only be turned on from a session that really signed in through that provider.
- **If the provider is switched off or its plugin disabled,** local sign-in comes back by itself.
- **API keys, SIP phones and softphones are not affected:** they do not sign in with a portal password.
- **The mobile apps' user name and password sign-in stops working.** Users can still add the app with the QR code on **My Phone** after signing in on the web.

### Single Logout

By default, signing out of AiPBX ends the AiPBX session only. To end the session at the identity provider too:

- **SAML:** enter the provider's **Single Logout URL** in the plugin. The SP metadata then lists `/auth/saml/sls`. The request is not signed, as AiPBX has no signing key, so a provider that requires signed logout requests refuses it. Tested against SimpleSAMLphp.
- **OpenID Connect:** turn on **Single Logout** in the plugin. It uses the `end_session_endpoint` of the provider's discovery document, and you register `/login` there as a post-logout address. Not tested against a real provider.

### If the identity provider is down

On the server, as root:

```bash
sudo php /opt/aipbx/web/bin/aipbx_sso_recovery.php
```

It prints a link that works once, within 15 minutes. It allows an administrator's password, and only that, for ten minutes
in that browser. Two-factor authentication still applies, and the link's creation and use go in the audit log.

To allow local sign-in again for everyone:

```bash
sudo php /opt/aipbx/web/bin/aipbx_sso_recovery.php --off
```

### Which providers have been tried

SAML was tested against SimpleSAMLphp. Microsoft Entra, Okta and others have not been tried yet, so reports are welcome.

---

## Directory User Lifecycle Sync

Under **Integration → Directory Sync** (`/directory-sync`), administrators can automatically provision, update, and soft-deactivate portal users from **Microsoft Entra ID** (Microsoft Graph client credentials) or **LDAP / Active Directory** (LDAPS or StartTLS):

- **Scheduled & on-demand sync:** Runs automatically on the configured interval (`directory_sync.php`, every 5 minutes cron dispatcher) or manually from the UI with a non-destructive **Preview (Dry Run)** and **Run Sync Now** view.
- **Role & extension mapping:** Maps Entra group object IDs or LDAP group DNs/CNs to local `sys_roles` role keys (`Group=role_key`, falling back to a configured default role), and optionally synchronizes extension numbers.
- **Safety invariants:** Device-only SIP accounts, unmanaged local accounts (users without a `sys_directory_links` binding), and the last active `admin` user are never deactivated or overwritten. Missing upstream accounts are soft-deactivated (`is_active = 0`) and their sessions invalidated cleanly via `token_epoch`.
- **More than one directory:** Each source manages only the users it created or linked. Two directories, for example two Active Directory domains in trust, can each have an `mrossi`. The second person gets a separate account under a free name, `mrossi_1`. An entry whose e-mail address belongs to a user of another source is left out and reported as `linked_other_source`: it is most likely the same person with an account in both directories, and neither directory may take over the other's user.
