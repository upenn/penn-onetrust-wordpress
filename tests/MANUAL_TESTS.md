# Manual Test Checklist

Run the matching automated mode in [README.md](README.md) first. Use `-KeepEnvironment` or `--keep-environment` to leave a local stack running for browser checks.

## Every Installation

- [ ] Open Penn OneTrust → General Settings. Save the OneTrust script ID, injection mode, remediation mode, exclusions, and cache settings.
- [ ] With plugin injection enabled, run **Verify head order now**. If a theme script precedes OneTrust, verify manual injection guidance and place the snippet before every theme script.
- [ ] Add a footer link with a regular URL and enable **Open OneTrust settings**. Save it and confirm the URL remains unchanged.
- [ ] Add or edit a footer link whose URL is `#`. Confirm the URL remains editable and is not replaced, cleared, or locked.
- [ ] Disable the OneTrust trigger for a link. Save it and confirm `ot-sdk-show-settings` is not retained as a CSS class.
- [ ] Confirm the Footer Compliance block renders the managed menu and `[penn_onetrust_cookie_settings]` renders a settings button.
- [ ] Create a YouTube embed and a Vimeo embed. Scan, preview, apply safe remediation in auto-fix mode, and roll back one logged change.
- [ ] Confirm Site Audit Log entries, operational Activity Log entries, CSV export, and retention-policy controls are accurate.
- [ ] Queue a scan and a remediation. Confirm job progress appears in the Site Audit Log.
- [ ] In a non-production environment, cause a job failure. Confirm three automatic retries, a terminal failure message, an activity-log record, and successful manual retry from its checkpoint.
- [ ] Navigate footer sync, reset, add/edit, and delete dialogs by keyboard. Confirm focus returns to the opener after closing each dialog.

## Single Site

- [ ] Open Penn OneTrust → Footer Compliance Links and confirm the guided editor is available.
- [ ] Confirm Penn OneTrust → Activity Log and Log Retention Policies contain local records and policies.
- [ ] Confirm no Network Admin, network settings, network Activity Log, network footer governance, or network audit rollup page is accessible.

## Subdirectory and Subdomain Networks

- [ ] Confirm Network Admin → Penn OneTrust exposes network defaults, locks, site audit rollup, network Activity Log, retention policies, and Footer Compliance Menu to super administrators only.
- [ ] Change a managed footer link and confirm child sites report drift before synchronization and in-sync afterward.
- [ ] Confirm synchronization preserves each child site's unrelated footer menu items.
- [ ] Apply and lock a network default. Confirm the setting applies to each child site and cannot be changed locally.
- [ ] Run the network audit workflow and confirm each site appears independently in the rollup.
- [ ] Create a child site after network activation. Confirm it receives the plugin's managed footer and operational tables.
- [ ] For subdirectory networks, confirm both the main site and `/video-lab/` route work.
- [ ] For subdomain networks, confirm both `penn-onetrust.lvh.me:8082` and `video-lab.penn-onetrust.lvh.me:8082` work.

## Deployment Gate

- [ ] Automated checks pass locally and in GitHub Actions.
- [ ] The applicable manual installation-mode checklist passes in staging.
- [ ] Staging uses a OneTrust test script ID ending in `-test`; no production consent property is used for validation.
- [ ] Page caches and CDN caches are purged after changing OneTrust settings, exclusions, footer links, activation, or deactivation.
- [ ] The deployment has a documented rollback path and the release metadata is ready.