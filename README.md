# MapDrop Client Portal

WordPress plugin that powers the private client portal at mapdropdigital.com/client-portal.

This repo holds plugin code only. Client data (profiles, requests, logins, analytics) lives in the site's WordPress database and in Google Drive, never here.

## Releasing an update

1. Bump the version in `mapdrop-client-portal.php` (header and `MDD_PORTAL_VERSION`).
2. Build `mapdrop-client-portal.zip` with the `mapdrop-client-portal/` folder at its root.
3. Create a GitHub release tagged `vX.Y.Z` and attach the zip.

WordPress picks it up within about 12 hours (or click "Check for updates" on the Plugins page) and shows "Update now".

Updates use [Plugin Update Checker](https://github.com/YahnisElsts/plugin-update-checker) (MIT), bundled in `lib/`.
