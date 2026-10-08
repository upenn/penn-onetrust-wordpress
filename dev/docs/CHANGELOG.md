# Changelog

## 2.0.0

### OneTrust and Embed Remediation

- Added configurable OneTrust domain script injection at the earliest available `wp_head` priority, with manual-injection guidance for themes that load scripts before `wp_head()`.
- Added an admin verification check for the OneTrust head-script ordering.
- Added site-level exclusions for paths and individual posts/pages. Excluded content is skipped for script injection, auditing, and remediation.
- Added auditing for YouTube, Vimeo, Google Maps, Wistia, Box, and unsupported embeds across posts, pages, and public custom post types.
- Added safe automatic remediation for YouTube privacy-enhanced embeds and Vimeo Do Not Track parameters.
- Added report-only and auto-fix operating modes, render-time remediation, per-finding actions, bulk remediation, rollback records, and CSV export.

### Footer Compliance Links

- Added automatic provisioning of a Penn Footer Compliance menu, a fallback menu location, a server-rendered Footer Compliance block, and the `[penn_onetrust_cookie_settings]` shortcode.
- Added a dedicated OneTrust settings trigger for footer links that does not overwrite, clear, lock, or otherwise modify the configured URL, including `#` URLs.
- Added guided single-site footer editing under Penn OneTrust, with independent link text, URL, CSS-class, removal, and OneTrust-trigger controls.
- Added network-governed footer links for multisite: source-of-truth editing, drift status per site, guarded synchronization, reset to plugin defaults, and preservation of unrelated site-local menu items.
- Migrated legacy cookie-trigger menu metadata without changing its configured link destination.

### Multisite Governance

- Added network defaults and per-setting locks for OneTrust configuration while retaining site-specific path and content exclusions.
- Added a network audit rollup, site selection, guarded site actions, and network-wide scan/remediation workflows.
- Added automatic footer provisioning for newly created network sites.
- Added supported page-cache purge hooks after relevant site and network configuration changes.

### Activity Logs and Retention

- Added separate rollback audit records and operational Activity Logs, with local storage for single-site installations and a super-admin network Activity Log for multisite.
- Added administrative activity tracking for settings changes, audits, remediation, exports, retention-policy changes, footer governance, and job recovery.
- Added CSV export, configurable retention policies, custom policies, policy activation, and scheduled cleanup for operational logs.

### Background Job Reliability

- Added option-backed scan and remediation job state with progress, timestamps, retry count, checkpoint offset, structured error details, and activity-log events.
- Added three bounded automatic retries for failed background jobs.
- Retained terminal failures in the audit interface and added a capability- and nonce-protected manual retry control that resumes from the saved checkpoint.

### Accessibility and Administration

- Improved screen-reader labels for admin tables and footer editor controls.
- Added keyboard focus restoration after footer confirmation, editor, and deletion dialogs close.
- Improved operational status and failure notices so failed jobs are not presented as active work.

### Testing and Development

- Added PHPUnit configuration, a lightweight WordPress test shim, and regression coverage for footer URL preservation, legacy trigger migration, legacy CSS-trigger removal, and retry scheduling.
- Added GitHub Actions CI for PHPUnit on PHP 8.3.
- Added `DEVELOPMENT.md` with local validation and release procedures.