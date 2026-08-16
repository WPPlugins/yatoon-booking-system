# Translation policy

Yatoon ships a focused set of maintained catalogs instead of bulk-generated
machine translations. English is the source language.

Bundled locales in the WordPress.org release are:

- `zh_CN`, `zh_SG`, `zh_TW`, and `zh_HK`
- `es_ES` and `es_MX`
- `vi`

Spanish catalogs use approved `Current` strings exported from Translate
WordPress where available, exact approved WordPress/WooCommerce terminology,
and Yatoon-specific booking-context corrections. Vietnamese uses exact approved
WordPress/WooCommerce translation memory plus Yatoon-specific corrections for
appointments, staff availability, time slots, deposits, memberships, visits,
tips, Square brands, payments, and customer actions.

All catalogs pass UTF-8, gettext compilation, plural, HTML-tag, and printf
placeholder checks. These checks establish technical correctness, not
native-speaker certification. Native community review remains welcome, and raw
machine translations must never be bulk-imported into Translate WordPress.

Community language packs approved on WordPress.org can be installed separately
and take precedence according to WordPress translation loading rules.
