# License Notes

## SumoLocker

SumoLocker is licensed under the **MIT License**. See [LICENSE](LICENSE).

## hledger (GPL-3.0-or-later)

SumoLocker invokes [hledger](https://hledger.org) as a **separate CLI process** via `Symfony\Component\Process\Process`. hledger is not linked as a library, not compiled into the application, and not modified in any way.

- **License:** GPL-3.0-or-later
- **Copyright:** Simon Michael and contributors
- **Source:** https://github.com/simonmichael/hledger
- **Full license text:** [LICENSES/GPL-3.0-or-later.txt](LICENSES/GPL-3.0-or-later.txt)

### GPL obligations when distributing hledger

If you distribute a Docker image or other package that **includes the hledger binary**, you must comply with the GPL-3.0:

1. **Provide corresponding source.** You must make the complete corresponding source code for the included hledger binary available, either by including it directly or by clearly referencing the exact upstream version and tag from which the binary was built (e.g. https://github.com/simonmichael/hledger, tag 1.50.3). SumoLocker does not link against hledger libraries and does not form a combined work under the GPL.

2. **Include the GPL license text.** The file [LICENSES/GPL-3.0-or-later.txt](LICENSES/GPL-3.0-or-later.txt) satisfies this requirement.

3. **No additional restrictions.** Do not impose license terms on hledger that contradict the GPL.

If you deploy SumoLocker on a server where hledger is installed separately (e.g. via NixOS packages, apt, or brew), and you do not redistribute the hledger binary to others, the GPL's distribution obligations do not apply.

### Interaction between MIT and GPL

SumoLocker (MIT) and hledger (GPL) are separate works that communicate via standard I/O. SumoLocker does not incorporate hledger code. The MIT license on SumoLocker is not affected by hledger's GPL license, and vice versa.

## Other dependencies

All other dependencies are installed via Composer (PHP) and npm (JavaScript) and are listed in `composer.lock` and `package-lock.json`. See [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) for a summary of key dependencies and their licenses.
