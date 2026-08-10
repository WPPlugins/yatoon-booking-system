# Yatoon 4.4.2 Release Quality Report

## Result

The Free and Pro packages passed the complete local release gate on 2026-08-02.

## Automated checks

- PHP syntax across all non-vendor PHP files
- JavaScript syntax and rebuilt production bundles
- Core scheduling, DST, rate-limit, webhook-signature, database-index, request-guard, duplicate-repair, health-history, and Square-idempotency regressions
- Square signature, replay, duplicate, retry, idempotency, version, payment-state, token-encryption, and health-center gates
- Deterministic bounded simulation representing 100,000 clients and 300,000 bookings, plus required schema-index checks
- Keyboard focus, iOS 16px inputs, upload state/navigation lock, and dialog semantics
- 22 complete POT/PO/MO locale catalogs with placeholders, HTML, plural forms, and UTF-8 validation
- Chromium desktop/mobile and WebKit mobile for category navigation, booking flow, Manage Services, and Settings/Staff

## 4.4.1 work included in 4.4.2

- Two-way client sorting by first name, visits, last visit, total spent, and loyalty
- Past-only Last Visit calculation; future bookings are not treated as visits
- Sort persistence through search and pagination, with direction indicators
- Approximately 50% less mobile category-to-search spacing
- More-menu initialization race fix
- Prior Free/Pro PHP, security, translation, and cross-browser fixes

## Scope note

These automated checks are release evidence, not a substitute for an independent third-party penetration test or real production validation across unrelated salons and hosting providers. The independent auditor handoff is in `THIRD-PARTY-AUDIT-HANDOFF-4.4.2.md`.
