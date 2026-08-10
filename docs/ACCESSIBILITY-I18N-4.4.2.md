# Accessibility and internationalization QA

Release checks cover keyboard-reachable interactive controls, visible `:focus-visible` treatment, labelled dialogs/forms, 44px mobile targets, 16px iOS inputs, live upload status, escaped output, gettext placeholder parity and long-label wrapping. Chromium and WebKit booking flows are exercised where available.

Bundled catalogs are machine/maintainer translations and still benefit from native-speaker review. Test each locale for plural forms, name/address order, 12/24-hour time, dates, decimal/currency formatting and long text on 320px screens. WCAG conformance is a property of the complete site—including theme, page builder and content—not the plugin alone.
