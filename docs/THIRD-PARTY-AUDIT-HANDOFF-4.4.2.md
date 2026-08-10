# Third-party audit handoff

Provide the auditor the exact Free and Pro 4.4.2 ZIP hashes, this document set, Plugin Check output and a staging copy with synthetic data. Ask for independent review of:

1. WordPress roles/capabilities, admin-post, AJAX, REST and CSRF controls.
2. Staff/customer session tokens, expiry, replay and privilege boundaries.
3. Upload MIME/size/ownership validation and private-data exposure.
4. Square/Stripe signatures, idempotency, token storage, payment-booking failure recovery and refunds.
5. SQL injection, stored/reflected XSS, SSRF, unsafe redirects and diagnostic redaction.
6. Privacy deletion/export, retention, backups and least-privilege configuration.

Require a signed report identifying build hashes, tools, manual tests, severity methodology, exclusions, findings and retest status. Only then describe the plugin publicly as independently audited.
