# Performance tail guide

Average speed can look healthy while a small number of customers wait 5-10 seconds. Yatoon therefore reports P50, P95, P99, slow-request percentage, remote-provider time and database-query count for public booking requests.

No URLs, request/response bodies, names, emails, phone numbers, appointment notes or credentials are stored in performance rows.

## Interpretation

- **P50**: the normal customer experience.
- **P95**: the slowest experience seen by roughly one in twenty requests.
- **P99**: rare but important tail delays.
- **Remote Square/Google/etc.**: most time was spent waiting for a configured provider.
- **Database**: query count crossed the diagnostic threshold; inspect indexes and competing plugins.
- **Upload**: a large design-reference upload dominated the request.
- **Application**: time remained inside PHP/WordPress and needs request-specific profiling.

## Operational targets

- Fewer than 1% of booking and availability requests over 5 seconds.
- Investigate at 1-3%; urgent above 3%.
- Prefer P95 under 3 seconds for availability and final confirmation.
- Judge trends only after enough traffic; one slow request in a tiny sample is not a regression.

## Safe investigation order

1. Confirm the current runtime profile and rerun the read-only baseline.
2. Compare P95/P99 with remote-provider time.
3. Check Square/provider health and DNS/network latency before changing booking logic.
4. Check query count, object cache and database indexes.
5. Exclude booking/portal pages from full-page caching and delayed JavaScript optimization.
6. Compress reference images before upload and verify the configured upload limit.
7. Reproduce on staging with the same timezone, staff mappings and service duration.
