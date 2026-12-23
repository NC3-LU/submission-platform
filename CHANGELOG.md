# Changelog

All notable changes to the NC3 Submission Platform are documented here.
The format is based on [Keep a Changelog](https://keepachangelog.com/),
and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added
- Optional single sign-on through the NC3 auth adapter (OpenID Connect), offered next to the email and password login and switched on with `SSO_ENABLED`. Only organisations listed in `OIDC_ALLOWED_TENANTS` may log in, and an account linked to single sign-on no longer has a local password.
- Optional maximum number of selections for checkbox questions, set in the form builder and enforced for browser and API submissions.

### Fixed
- Keep checkbox selections that a respondent makes while an earlier selection on the same question is still being saved.

### Changed
- Audit locked PHP dependencies once a day on `main` and report findings in an issue, instead of failing every pull request when a new advisory is published.

## [3.0.1] - 2026-10-07

### Fixed
- Preserve saved section order during form navigation, answer updates, and validation, including previews and duplicated forms.
- Scroll to the top when advancing to the next section in both form submissions and previews.
- Prevent container crash dumps from exhausting host storage by disabling core dumps before application startup and across Compose services (#77).

### Changed
- Add HTTP readiness checks and a configurable compatibility default for Apache deployments on hosts without XSAVEC support.
- Improve the README and add wiki guides for respondents, form owners, evaluators, developers, and operators.
- Include Dependabot updates for Laravel 13.33, Scramble 0.13.45, Sail 1.68, Vite 8.3.1, Autoprefixer 10.6.1, and the CI artifact uploader (#75, #78, #80).

### Security
- Update CommonMark to 2.10.3, source-map-js to 1.2.2, and the build-time selector parser to 7.1.6 to address dependency advisories while retaining Tailwind CSS 3.

## [3.0.0] - 2026-09-14

### Added
- Token context/self-revocation, lifecycle history and bounded batch revocation APIs (#57, #58, #60).
- Authorized attachment downloads, independent form duplication and owner-controlled collaborator APIs (#59, #61, #62).
- Private asynchronous JSON/XLSX exports and opt-in signed webhook management/delivery (#63, #64).
- Detailed Pandora worker verdicts on authorized submission pages (#49).
- Browser/accessibility, SQLite/MySQL and container CI checks, plus operations, backup/restore and API documentation.

### Changed
- Upgrade to Laravel 13 and PHP 8.3+, with Livewire 3.8, PHPUnit 12 and Vite 8.
- Replace API file-answer storage paths with metadata and authorized URLs; add explicit sharing/export/webhook token abilities.
- Use plural form access-link routes with temporary deprecated aliases (#65).
- Rename the default branch to `main` (#47); retain the tested Tailwind 3/PostCSS toolchain.

### Fixed
- Conditional answers, submission windows, draft privacy, replay protection, immutable submitted form structure and safe file ownership/cleanup.
- Independent header copies and remapped conditional field IDs when duplicating forms.
- Keyboard/focus behavior, mobile layouts and submission feedback.
- Queue/scheduler health, deployment rollback and encrypted backup/restore procedures.
- Backup preflight before service interruption, and restored database/network/integration isolation, including quoted encryption keys.
- Source-archive deployments without host PHP/Git and scanner health checks behind an outbound proxy.

See the [v3.0.0 release notes](docs/releases/v3.0.0.md) for compatibility changes and verification.

## [2.1.0] - 2026-07-22

### Added
- **Form header images** — form owners can add a banner image to any form (Google-Forms style): upload, drag to reposition, with an accent colour auto-extracted from the image and manually overridable. Banners render on the fill-out page, the preview, and the form cards.
- Footer quick links to cybersecurity.lu, nc3.lu, circl.lu and lhc.lu.
- REST API now exposes each form's `header_image_url` and `header_theme_color`.

### Changed
- New Cybersecurity Luxembourg logo in the top navigation and on the login/authentication pages.
- Footer rebranded to "Cybersecurity Luxembourg — National Cybersecurity Competence Center"; homepage tagline updated to reference the Cybersecurity Luxembourg Ecosystem.
- Redesigned form cards on the homepage and forms list — full-width header banners, hover elevation, and the whole card is clickable to open a form.

### Fixed
- "Add Section" and "Add Field" now open as centered dialogs, consistent with the other modals (previously right-side slide-outs that overlapped the top navigation).
- Hardened image-upload validation (type, size and dimension limits; hashed file storage).
- Uploaded images now always load after a deploy (the `public/storage` symlink is recreated automatically on container start).

## [2.0.0] - 2026-07-20

### Added
- **Malware scanning for uploads** — every uploaded file is scanned asynchronously (Pandora + ClamAV); downloads are gated fail-closed until a file passes the scan.
- **Conditional field visibility** — show or hide fields based on a previous answer (input branching).
- **Form availability windows** — `available_from` / `available_until` dates so a form only accepts submissions within a period.
- **Form cloning** — duplicate a form with a deep copy of its sections and fields.
- Custom error pages matching the platform design language.
- Draft autosave improvements plus an `--untouched-only` prune command for abandoned drafts.

### Changed
- Design refresh: forms, submissions, workflow management and static pages modernized to the sky/slate design language.
- Production-ready deployment: dedicated php-fpm production compose, background queue worker, `.env` mounting and safer migration/deploy handling.

### Security
- Fixed a stored XSS in conditional-field values (JS-context escaping).
- Enforced a strict upload allowlist and stopped logging submission contents.
- Blocked path-traversal attempts on file downloads.
- Removed server-fingerprinting headers (`X-Powered-By`, `Server`) and added response-hardening headers.

### Fixed
- Guest submissions: made `submissions.user_id` nullable and added an `ip_address` column.
- Resolved a 500 error when exporting your own submission as JSON.
- Rate limiters now fall back to sensible defaults when API settings are empty.
- Uploaded files are cleaned up when a form is deleted.

## [1.2.1] - 2025-11-05

### Fixed
- Resolved rate limiter and redirect errors.
- Deployment: disabled strict host-key checking.

## [1.2.0] - 2025-11-05

### Added
- Database-driven API Security Settings management page.
- Character-limit display on form fields.

### Security
- Hardened Assign-Users validation against ID tampering; corrected role checks.

### Fixed
- Field-edit persistence and scoped category validation.
- Ensured `form_id` / `user_id` are set before saving to avoid null `form_id` inserts.
- Made the Pandora integration optional by default with a timeout and robust fallback.

## [1.1.0] - 2025-03-20

### Added
- Dashboard with statistics tied to forms.
- Responsive footer with copyright and legal links.
- Custom workflow support (migrations).

### Changed
- Upgraded the Laravel framework from 11.x to 12.x with dependency updates.
- Redirect users to the forms page after login instead of the dashboard.

### Fixed
- Checkbox persistence/display and Markdown formatting in forms.
- Redirection after submission deletion and form preview authorization.

## [1.0.0] - 2025-01-30

- Initial release.

[3.0.1]: https://github.com/NC3-LU/submission-platform/releases/tag/v3.0.1
[3.0.0]: https://github.com/NC3-LU/submission-platform/releases/tag/v3.0.0
[2.1.0]: https://github.com/NC3-LU/submission-platform/releases/tag/v2.1.0
[2.0.0]: https://github.com/NC3-LU/submission-platform/releases/tag/v2.0.0
[1.2.1]: https://github.com/NC3-LU/submission-platform/releases/tag/v1.2.1
[1.2.0]: https://github.com/NC3-LU/submission-platform/releases/tag/v1.2.0
[1.1.0]: https://github.com/NC3-LU/submission-platform/releases/tag/v1.1.0
[1.0.0]: https://github.com/NC3-LU/submission-platform/releases/tag/v1.0.0
