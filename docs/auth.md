# Auth Utilities

Core intentionally does not ship registration, login or password-reset flows. Those workflows depend on the host application's user entity, security policy and delivery channels.

Included neutral utilities:

- `TokenIssuerInterface` for host-provided token generation.
- `AuthTokenService` for the session payload `{token}`; when the host binds the optional
  `RefreshTokenIssuerInterface`, the payload is `{token, refresh_token}` — the same shape as a login response,
  so registration confirmation or a password reset starts a session that survives access-token expiry.
- `VerificationCodeGenerator` for six-digit verification codes.
- `AccountRolePolicy` with configurable allowed role names.

Full auth controllers and persistence adapters belong in the host application or a dedicated bridge package.

## Sign in with Google / Apple (`Core\Auth\Social`)

The package verifies provider ID tokens; the host decides what an identity means (find, link or create
a user, emit its events, issue the session with `AuthTokenService`).

- `SocialIdentityVerifier::verify(SocialProvider $provider, string $idToken, ?string $nonce)` checks the RS256
  signature against the provider JWKS (cached 1 h, refreshed once for an unknown `kid`), issuer, audience,
  expiry (60 s leeway), `sub` and a provider-verified e-mail. It returns `SocialIdentity{provider, subject,
  email (lower-case), privateRelay}`. Every rejection is a `SocialLoginException` with a safe Polish message
  and an HTTP status (401 untrusted token, 503 provider not configured, 502 provider keys unavailable).
- Apple needs a server nonce: `AppleLoginChallenge::issue()` returns a single-use value (5 min, cache) that the
  app passes to Apple; `verify()` accepts the raw nonce or its SHA-256 in the token and consumes it under a lock,
  so the same token cannot be replayed.
- Link accounts by `(provider, subject)`, not by e-mail alone. `privateRelay` marks Apple "Hide My Email"
  addresses: mail reaches them only from a sender domain registered in the Apple developer account.

Configuration (fail closed — an empty list disables the provider):

```yaml
core:
  social:
    google_client_ids: '%env(GOOGLE_CLIENT_IDS)%'   # web client ID; Android tokens use it as audience too
    apple_client_ids: '%env(APPLE_CLIENT_IDS)%'     # iOS bundle ID (and the Services ID for web, if used)
```

Host requirements: `http_client` and `cache.app`; Apple additionally needs the Lock component (`LockFactory`).
Without them `OptionalHostContractsPass` removes the services, and Apple reports itself disabled.

A host that registers `vendor/cmi/core/src` with its own resource glob must exclude `Auth/Social/`: the glob's
autowired definition replaces the bundle's and the verifier gets empty client IDs (every provider disabled).
Tests swap only the seams `core.social.http_client` (fake JWKS) and `core.social.jwks_cache` (in-memory cache),
so the real client-ID wiring stays under test.
