# Design (proposed)

Written 21 December 2026. Not yet agreed with Titus.

## As built (23 December)

The first version follows this design except in these places:

- **The key has its own option** (choice 4), copied once from the old settings, which stay as they were so that going back to an older plugin version still works. It can be encrypted later without touching anything else. `install_id` is carried over.
- **The `{prefix}_license_key` fallback is left out.** LDX Pro 3.0 ignores its old key on purpose, and no other plugin uses this package yet.
- **A key tangible.one turns down isn't saved,** so a typing mistake can't replace a working one.
- **The saved key is never sent back to the browser,** only its last four characters.
- **No daily job.** The license is checked with WordPress's own update check, at most once a day.

Open question 1 is answered: against staging, API v1 activated a site, offered an update and delivered the download. Two things its docs don't say: an update check activates a site that was never activated, and a site that was deactivated stays so.

Open question 4: the answer has the version, date and changelog, but no description, banner or icons. "View details" takes the description from the plugin's header.

## Who decides what

**tangible.one decides whether a site is licensed.** It gives out a download link only when the license is valid, covers the product, and is activated for the site. The package never enforces anything: it asks, remembers the last answer to show it, and passes updates to WordPress. A customer who edits the package gains nothing, because the download still needs the server's yes.

So a plugin must not switch features off based on the stored status. It is for display.

## Data flow

```
License tab / setup step          daily check
        │ key                          │
        ▼                              ▼
   Licensing ──── POST /api/v1/... ──► tangible.one   (source of truth)
        │  ◄── status, expiry ─────────┘
        ▼
   one option per plugin              (last known answer, for display)

WordPress update check ─► POST /updates/check ─► "1.3.0 is available"
Customer clicks Update ─► POST /updates/check ─► fresh download link
```

## The parts

| Part | Job |
|---|---|
| `Licensing::register( $plugin, $args )` | The only thing a plugin calls. `$plugin` is Foundation's `Plugin` |
| `Store` | The key, the last known status, and the site's install id |
| `Client` | The four calls to tangible.one's API v1. The key goes in a header, never in a URL |
| `Updates` | Hands updates to WordPress through core's own `update_plugins_{host}` filter |
| `Form` | The license form, and its own nonce, capability check and handler. Works in any settings page |
| `Notices` | One message when a key is missing or no longer valid |
| Setup step | Added to `tangible_onboarder_steps` when the plugin asks for it. No dependency on the onboarder |

## Choices

1. **API v1, not the EDD endpoint.** tangible.one's own docs call v1 the preferred API for maintained plugins. The old updater puts the license key in the update URL, where servers and proxies log it. v1 uses a header.
2. **No bundled Plugin Update Checker.** WordPress has supported outside update servers since 5.8, through a plugin's `Update URI` header. That drops a large third-party library, and makes the header required: without it, wordpress.org could offer an unrelated plugin with the same slug (updater#31).
3. **A fresh link when the customer clicks Update.** Links last 2 hours by default; WordPress remembers an update for 12. A link stored with the update would often be dead by the time it's used.
4. **Existing licenses carry over.** The key stays where it is: `license_key`, `status_key` and `install_id` in the `{prefix}_settings` option (the network option on multisite), with the older `{prefix}_license_key` option read as a fallback. A site keeps its `install_id`, so moving to this package doesn't use up another activation.
5. **A failed request never changes the status.** A timeout or an error page means "not known", not "invalid". Customers must not be told their license is bad because the server was down.
6. **One address setting, both spellings.** `TANGIBLE_CLOUD_URL` may hold the bare address or the older one ending in `/api/edd` (updater#25). The server's docs also use `TANGIBLE_CLOUD_API`. TLS is always checked, except where a developer turns it off for a local server.

## Not in this package

- The Hub, and the tangible.one account, consent and usage data (Connect).
- Themes. The old updater accepts them. No known consumer needs it yet.
- Free plugins served by tangible.one: planned after the first release. The server already says `distribution: free` in its answers, so nothing here should assume a key is required.

## Old problems this closes

- updater#36, a default server that no longer answers: there is one server address, and it is current.
- updater#34, notices naming a plugin by its slug: notices use the title.
- updater#31 and #25: choices 2 and 6.

## Open

1. **Is API v1 used by a live plugin today?** Its docs are detailed and it answers, but nothing here proves a real activation, update and download yet. Needs a test license on staging.
2. **SearchSync Pro isn't a product on tangible.one yet,** at least not under the slug `tangible-searchsync-pro`: the live API answers "Asset not found".
3. Foundation's `Plugin` is still a draft (`TangibleInc/wp-foundation#1`).
4. Whether v1 returns what the "View details" window needs (description, icons). The EDD endpoint does. Not checked.
