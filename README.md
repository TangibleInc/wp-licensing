# wp-licensing

`tangible/wp-licensing` connects a paid WordPress plugin to tangible.one: it keeps the customer's license, activates the site, and installs updates. It replaces [`tangible/updater`](https://github.com/TangibleInc/updater) for plugins that have left `tangible/framework`.

**Status: design proposed, no code yet.** Read [docs/design.md](docs/design.md).

Only for plugins that tangible.one serves. A plugin on wordpress.org must never include it: the directory forbids plugins that take updates from elsewhere, and Plugin Check rejects them.

This repo is private for now. No license keys or customer data go in it; tests use made-up ones.
