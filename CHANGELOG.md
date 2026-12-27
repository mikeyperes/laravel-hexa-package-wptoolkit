# 3.3.29 - 2026-12-26

- Tests: running commands on this server itself moved here from Hexa Core. No code changed.

# 3.3.28 - 2026-12-22

- Make the single-use WordPress login lifetime configurable with `WPTOOLKIT_LOGIN_TTL_SECONDS`. New links default to 12 hours (43,200 seconds). The WHM package still sets cPanel and WHM link expiry.

# 3.3.27 - 2026-11-29

- Use the latest successful plugin count from the previous seven days when the prior day was missed.

# 3.3.26 - 2026-11-29

- Add a nightly, read-only WordPress active-plugin count monitor with daily snapshots and system email alerts.

# 3.3.25 - 2026-11-28

- Update the WP-CLI and one-click login tests to match the current install-path, CLI PHP, and redirect behavior.

# 3.3.24 - 2026-11-28

- Fetch and check public media through Hexa Core before staging it for WordPress import.

# 3.3.23 - 2026-11-25

- Allow one protected re-login for an eligible exact agent lease in NEEDS_LOGIN using the stored external WordPress binding (WPTOOLKIT-AUTH-001).

# 3.3.22 - 2026-11-10

- Execute raw WP-CLI through the existing native plugin-loaded runner with scoped timeouts.

# Changelog

## 3.3.21 - 2026-11-08

- Support same-site admin and front-end login destinations through --redirect and click-time redirect_to, preserving atomic consumption and the 60-minute expiry.

## 3.3.20 - 2026-11-07

- LOGIN-BUG-003: use the saved Toolkit administrator for default login selection, otherwise select the administrator with the lowest user ID. Explicit users still require the administrator role; successful login results include `wp_user`.

## 3.3.15 - 2026-11-03

- WPTOOLKIT-LOCAL-006: verify and explicitly bind CLI PHP for every native command, including uncached sites and non-root execution; invalidate older command cache entries.

## 3.3.14 - 2026-11-03

- WPTOOLKIT-LOCAL-005: probe and execute same-host Toolkit commands through the existing privilege bridge; preserve root-only vendor launchers, reuse the native CLI-PHP resolver, reject failed author-directory reads and avoid duplicate bridge wrapping.

## 3.3.13 - 2026-11-01

- WPTOOLKIT-NATIVE-004: resolve home-relative --info path metadata through the existing full inventory for the exact installation ID; preserve absolute-path caching and unknown-ID failure.
