# SumUp payments

Take card payments for user upgrades and other purchases through SumUp's hosted checkout.

| | |
|---|---|
| Add-on ID | `ForumForge/SumUp` |
| Current version | 1.1.0 |
| Requires | XenForo 2.3+ |
| Product page | https://forumforge.org/resources/1/ |

## Install / upgrade (customers)

Admin control panel â†’ **Add-ons** â†’ **Install/upgrade from archive**, then upload the release zip.

## Development

The repo root is the add-on folder. Put it at `src/addons/ForumForge/SumUp` in a XenForo install.

Release:

1. Bump `version_id` / `version_string` in `addon.json` and add a section to `.github/CHANGELOG.md`.
2. `php cmd.php xf-addon:build-release ForumForge/SumUp` (re-exports `_data`; copy it back here if it changed).
3. Commit, tag `v<version>`, push, and attach the zip from `_releases/` to a GitHub release.

Files starting with a dot (`.github`, `.gitignore`â€¦) are skipped by XenForo's release builder, so these notes never reach customers.