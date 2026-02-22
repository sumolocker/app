# Third-Party Software Notices

This file lists third-party software bundled with or invoked by SumoLocker,
along with their licenses and source locations.

---

## hledger

- **License:** GPL-3.0-or-later
- **Copyright:** © Simon Michael and contributors
- **Source:** <https://github.com/simonmichael/hledger>
- **Version:** 1.50.3
- **Usage:** Invoked as a separate CLI process via `Symfony\Component\Process\Process`. Not linked against as a library.
- **Full license text:** [LICENSES/GPL-3.0-or-later.txt](LICENSES/GPL-3.0-or-later.txt)

The hledger binary is included unmodified as installed from the system
package manager. No modifications have been made to the hledger source code.
Corresponding Source is available from the upstream repository at the URL
above (tag `1.50.3`).

---

## Laravel Framework

- **License:** MIT
- **Copyright:** © Taylor Otwell
- **Source:** <https://github.com/laravel/framework>

## React

- **License:** MIT
- **Copyright:** © Meta Platforms, Inc. and affiliates
- **Source:** <https://github.com/facebook/react>

## Inertia.js

- **License:** MIT
- **Copyright:** © Jonathan Reinink
- **Source:** <https://github.com/inertiajs/inertia>

## CodeMirror

- **License:** MIT
- **Copyright:** © Marijn Haverbeke and contributors
- **Source:** <https://github.com/codemirror>

## Tailwind CSS

- **License:** MIT
- **Copyright:** © Tailwind Labs, Inc.
- **Source:** <https://github.com/tailwindlabs/tailwindcss>

---

All other dependencies are installed via Composer (PHP) and npm (JavaScript)
and are listed in `composer.lock` and `package-lock.json` respectively.
