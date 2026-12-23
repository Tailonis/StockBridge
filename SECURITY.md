# Local security model

Run only on a trusted workstation. Demo logins and database passwords are public fixtures. The application binds to loopback and the database and mock service have no published ports. Apache serves public/ only. Uploads are renamed with random bytes and stored on a separate volume. PHP displays no exception traces in responses. Never mount real marketplace credentials, customer exports or live system backups.

## Access boundaries

- Passwords use password_hash and password_verify. Failed logins count per direct client IP. The eleventh attempt within five minutes is throttled. Successful login rotates the session ID and CSRF token.
- Browser sessions use strict mode, HttpOnly and SameSite Strict. Secure cookies are enabled on direct HTTPS. Browser mutations require X-CSRF-Token. API authentication uses a 32-byte random token. Only a SHA-256 digest and owner are saved. Tokens inherit the current role.
- Administrator and manager can change stock, products and orders, queue syncs, upload CSVs and issue their own tokens. Only administrators can retry jobs through HTTP. Viewer access includes financial fields and audit metadata. Treat CLI and Docker access as privileged.
- Query values are bound through mysqli. Dynamic table names, order clauses and filters come from fixed mappings. Escaping is applied to HTML and attributes. CSP limits resources to the same origin. CSV reports contain record numbers and controlled error messages.
- Audit entries cover successful logins, failed credentials, token issuance, product saves, movements, order changes, imports, sync runs and manual job retries. Never log passwords, tokens, cookies or authorization headers. Keep secrets out of URLs.

## Before wider access

Replace demo credentials, provision least-privilege runtime and migration users, add TLS and proxy trust rules, session expiry controls, token expiry and revocation tooling, distributed throttling, retention policies, central monitoring, backup and restore exercises and independent security review. Current tokens remain valid until their database records are removed. Revoke a compromised token through authorized database administration by ID. Clear the affected sessions, review activity and rotate exposed credentials.

Send suspected vulnerabilities privately to the repository owner through an agreed private channel. Include a minimal reproduction using fictional data, affected revision and observed impact. Exclude secrets and personal information.
