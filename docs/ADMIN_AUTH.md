# Administrator cookie authentication

## Credential flow

- Successful password login or MFA verification creates an 8-hour Sanctum personal access token.
- The plaintext token is not returned in JSON and is not stored in localStorage or sessionStorage.
- The token is encrypted with the Laravel APP_KEY and placed in the airphone_admin_auth cookie.
- The cookie is HttpOnly, SameSite=Lax, Secure in production, host-only by default, and scoped to /api/admin.
- The Vue application stores only a non-secret session marker; every protected request carries the cookie automatically.
- Logout deletes the current Sanctum token and expires the cookie.

The underlying personal access token remains hashed in personal_access_tokens. Rotating APP_KEY invalidates cookies encrypted with the previous key; revoke old personal access tokens as part of a credential rotation procedure.

## Origin / CSRF protection

All unsafe administrator endpoints (POST, PUT, PATCH and DELETE), including login and MFA login, pass through RequireAdminOrigin. The request Origin (or Referer origin fallback) must exactly match APP_URL or one of the comma-separated exact origins in ADMIN_ALLOWED_ORIGINS. Production requests without an Origin or Referer are rejected. Safe GET, HEAD and OPTIONS requests do not require Origin validation.

Keep the frontend and API same-origin where possible. If the frontend is separately hosted, configure credentialed CORS at the reverse proxy/application and add the exact origin to ADMIN_ALLOWED_ORIGINS. Do not use wildcard credentialed CORS.

## Bearer token policy

Bearer tokens are accepted in the testing environment for compatibility with feature tests. Outside testing they are disabled by default. ADMIN_ALLOW_BEARER_TOKENS=true explicitly re-enables them and should only be used for a trusted internal integration with separate network controls and token rotation.

## Deployment configuration

- APP_URL must be the canonical browser origin, including scheme and non-default port if applicable.
- ADMIN_ALLOWED_ORIGINS is optional; use it only for additional exact frontend origins.
- ADMIN_ALLOW_BEARER_TOKENS defaults to false.
- LARAVEL_APP_KEY must be unique, strong and backed up securely because it encrypts the cookie and MFA secrets.
- The reverse proxy must use HTTPS in production so the Secure cookie is transmitted.

## Mandatory enrollment

ADMIN_MFA_REQUIRED defaults to true in production. When enabled, an administrator without MFA can only read their own profile, log out, start MFA setup and confirm MFA. All other admin API routes return HTTP 403 with code MFA_ENROLLMENT_REQUIRED. The Vue console routes the administrator to the account-security page until setup is complete. Set ADMIN_MFA_REQUIRED=false only for a controlled test environment or a documented emergency break-glass procedure; do not disable it in normal production operation.

## Security boundaries

HttpOnly prevents JavaScript from reading the credential; it does not prevent an active XSS payload from issuing requests through the user's browser. Keep CSP/security headers, dependency updates, output escaping and mandatory MFA enforcement on the production checklist. SameSite=Lax and Origin validation provide defense in depth against cross-site request forgery. The admin UI/API remain an internal preview until public routing, CSP, live provider acceptance and the remaining production controls are completed.