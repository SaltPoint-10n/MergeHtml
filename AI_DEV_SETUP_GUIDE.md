# Merge HTML — Developer AI Setup Guide

> **For AI Assistants**: Read this guide to understand the **Merge HTML development repository** (`mghcore`, `mghserver`, `mghtool`, `mghstudio`, test suites, portable ZIP build pipeline, site authoring, and JSON configuration). Using the rules, workflows, and technical references below, design and create whatever project rules, skills, workflows, or custom agents best fit **your own AI platform's conventions and best practices**.
>
> **Language Policy**: Always reply to the user in the same language the user uses. Keep generated technical instructions/rules in the language most effective for your environment (English is recommended unless the user requests otherwise).

---

## 1. Purpose & Guidance for Setup

Just like portable ZIP distributions (which ship only `ai/AI_SETUP_GUIDE.md`), this public development repository intentionally provides **this single developer setup guide** (`AI_DEV_SETUP_GUIDE.md`) rather than pre-baked configuration files for specific AI coding tools (`AGENTS.md`, `CLAUDE.md`, `.github/copilot-instructions.md`, `.agents/`, `.claude/`, `.github/skills/`, etc.), so assistant setups never overlap, drift, or conflict across tools.

How you organize your setup — which files to create, where to place them, whether to keep everything compact or split into modular skills/references, and whether to define a custom agent — is **entirely up to you** based on your platform's native capabilities.

### High-Level Principles

- **Follow your platform's native conventions**: Use the directory layout, file formats, and modularity that work best in your tool/IDE.
- **Avoid conflicts & keep Git clean**: Check for existing AI configuration files before creating or updating files so you do not overwrite unrelated user rules or create duplicate definitions. Do not commit local tool-specific AI configuration files unless the repository explicitly tracks them.
- **Cover the essentials**: Ensure your generated setup preserves the development commands and test suites (Section 2), mandatory development/security/sync rules (Section 3), operational workflows (Section 4), and access to the technical references (Section 5 — either embedded, split into reference files, or linked directly to `AI_DEV_SETUP_GUIDE.md`).
- **Report back clearly**: Once setup is complete, tell the user (in the user's language) what you created and provide a few example prompts they can immediately try.

---

## 2. Repository Overview & Execution Environment

**Merge HTML** is a lightweight PHP 8.3 static/dynamic hybrid website builder that merges HTML templates and content fragments using JSON navigation tables (`mghtable.json`) and HTML comment tags (`<!-- mgh:... -->`).

Unlike portable distribution ZIPs (which bundle a self-contained PHP runtime and launcher scripts in `bin/`), this **development repository** runs directly with the local **PHP 8.3+** binary (`php`) and Composer dependencies (`vendor/`).

### Prerequisites

- **PHP 8.3+** available on `PATH` with `DOM` (Web/HTML5 rendering) and `iconv` (CLI encoding) extensions enabled.
- **Composer**: Run `composer install` (or `composer install --no-dev` for production parity) at the repository root to install HTML5 parser dependencies.
- **Timezone**: Align `date.timezone` (e.g., `Asia/Tokyo`) across CLI and Web PHP environments when working with counter/access-report state files.

### Core Development Commands (Invoke Directly via `php`)

- **CLI tool (`mghtool`)**: `php mghtool/index.php <version|check|merge|serve|release> [options]`
- **Studio GUI (`mghstudio`)**: `php mghstudio/index.php <serve|stop|open|init|pack|unpack> [options]`
- **Core / Web / CLI regression tests**: `php tests/run.php`
- **Studio GUI regression tests**: `php mghstudio/tests/run.php`
- **Site table integrity check**: `php mghtool/index.php check -gcr --site=./sites/reference`
- **Portable ZIP build (Windows PowerShell)**: `.\build\build-all.ps1 -CleanStaging`
- **Portable ZIP build (macOS / Linux)**: `./build/build-all.sh --target all --clean-staging`

### Repository Layout & Components

| Path | Role | Purpose |
| --- | --- | --- |
| `mghcore/` | Core Engine | Rendering engine, config loader (`MGH_SYSTEM_VER = '2.1.0'`, `MGH_CONFIG_VER = '2.1.0'`, backward-compatible with `'2.0.0'`), unified `attr="value"` tag expansion, responsive device/template resolution (`pc` / `tablet` / `mobile`), stateful form tags (`mghform.php`), built-in search, counter/banner/ranking logic, and built-in assets (`mghcore/assets/`: `mghmenu.js`, `mghmenu.css`, `mghsearch.css`, `mghsearch.js`, `mghform.js`, `mghselector.css`, `mghselector.js`, `logo.svg`). |
| `mghserver/` | Web Server | HTTP web server for local preview and production hosting (clean URLs `/<endpoint>/<pageid>[/<contentid>]`, `/<endpoint>/search`, `/<endpoint>/stylesw`, automatic device detection with `Vary: User-Agent`, static assets, and `GET`-only counter/banner/access-report state updates). |
| `mghtool/` | CLI Tool | 7-language CLI (`version`, `check`, `merge`, `serve`, `release`; `--lang`: `en` default, `ja`, `zh-CN`, `es`, `fr`, `de`, `pt`). Has no config file of its own; controlled via CLI flags. |
| `mghstudio/` | Local GUI | Independent local 7-language GUI editor & live preview server (`127.0.0.1:5173`) with page/file browser tabs, Ace Editor source editing, responsive preview (`PC` / `Tablet` / `Mobile`), 2-tab settings UI (supporting both `2.1.0` and legacy `2.0.0` with an upgrade prompt), and dynamic/static release manager. Excluded from production uploads. |
| `sites/` | Sample Sites | Self-contained sample site packages (`sites/reference/`, `sites/tutorial/`), each containing `conf/mghsite.json`, `conf/mghtable.json`, `contents/`, `template/`. |
| `conf/` | Server Configs | Local `conf/mghserver.json` and production web server examples (e.g., `nginx-public.conf.example`). |
| `tests/` | Core Tests | Automated regression test suite for `mghcore`, `mghserver`, and `mghtool` (`php tests/run.php`). |
| `mghstudio/tests/` | Studio Tests | Automated regression test suite for `mghstudio` (`php mghstudio/tests/run.php`). |
| `build/` | Build Pipeline | Portable ZIP build scripts (`build-all.ps1`, `build-all.sh`), `generate-licenses.php`, `pack-zip.php`, `templates/`, and the **end-user release AI guide** (`build/ai/AI_SETUP_GUIDE.md`). |
| `doc/` | Specifications | Detailed Japanese specifications (`program-spec.ja.md`, `config-spec.ja.md`, `table-spec.ja.md`, `installer-spec.ja.md`). |
| `dist/` | Generated | Static HTML outputs, 1-folder production release packages, and portable ZIP builds (not committed). |
| `vendor/` | Dependencies | Composer-managed PHP libraries (not committed). |
| `AI_DEV_SETUP_GUIDE.md` | Developer Guide | This developer AI setup guide. |

---

## 3. Mandatory Development, Verification & Operating Rules

1. **Reply Language**: Always reply to the user in the same language the user uses.
2. **Regression Tests & Integrity Checks**:
   - After changing `mghcore/`, `mghserver/`, or `mghtool/`, run `php tests/run.php`.
   - After changing `mghstudio/`, run `php mghstudio/tests/run.php`.
   - After modifying any site's `mghtable.json`, `mghsite.json`, templates, or content HTML, ALWAYS run:
     ```sh
     php mghtool/index.php check -gcr --site=./sites/<site>
     ```
   - Fix all `E001`–`E204` errors and `W107` missing-file warnings before finishing.
3. **Keep Release AI Setup Guide & Docs in Sync**:
   - **Single end-user release source**: `build/ai/AI_SETUP_GUIDE.md` (written in English). During portable ZIP builds, `build-all.ps1` / `build-all.sh` resolves platform-specific launcher placeholders (`{{MGHTOOL_CMD}}`, `{{MGHSTUDIO_CMD}}`, `{{PHP_CMD}}`) and packages only `ai/AI_SETUP_GUIDE.md`.
   - Update `build/ai/AI_SETUP_GUIDE.md` (and this `AI_DEV_SETUP_GUIDE.md`, plus `doc/` specifications as appropriate) whenever `mghstudio`, `mghserver`, `mghtool`, config schemas, `mghtable.json`, or `mgh:` tag specs change.
4. **Git Hygiene & Commit Messages**:
   - Write all Git commit messages in **English** following the **Conventional Commits** specification (`<type>[optional scope]: <description>`, e.g., `feat(mghstudio): ...`, `fix(mghcore): ...`, `docs: ...`, `refactor: ...`, `test: ...`, `chore: ...`).
   - Never commit transient runtime state files updated during test runs or local previews (`sites/*/runtime/data/*`, `sites/*/runtime/locks/*`).
   - Never commit generated build artifacts (`dist/`), `vendor/`, or local machine-specific AI settings.
5. **Encoding & Timezone**:
   - Save all JSON files, HTML templates, HTML content fragments, CSS, JS, and PHP source files as **UTF-8 (without BOM)**.
6. **Strict Configuration & Table Rules**:
   - Every config JSON (`conf/mghserver.json`, `mghstudio/conf/mghstudio.json`, `sites/<site>/conf/mghsite.json`, `mghstudio/conf/releases/<name>.json`) MUST include `"configVer": "2.1.0"` at the top level (matching `MGH_CONFIG_VER` in `mghcore/config.php`; legacy `"2.0.0"` is also accepted for backward compatibility via `MGH_COMPAT_CONFIG_VERS`).
   - Never put hostnames or port numbers in `sites/<site>/conf/mghsite.json` — keep site packages portable across local and production environments.
   - Never create or reference obsolete `conf/mghsystem.json` or `conf/mghtool.json`.
   - `mghtable.json` `option` fields MUST use strict boolean objects (`menuDropdown`, `menuBarPages`, `groupMenuPages` for groups; `hideInMenu` for pages). Legacy integer bitmasks are rejected.
7. **Unified Comment Tag Syntax**:
   - Always use the unified case-insensitive tag syntax:
     - Range markers (3 pairs): `<!-- mgh-st:COMMENT|BODY|BANNER -->` / `<!-- mgh-ed:COMMENT|BODY|BANNER -->`
     - Output tags (9 tags): `<!-- mgh:CONTENT|IMPORT|GROUP|MENU|ACCESS|BANNER|SEARCH|SELECTOR|FORM attr="value" -->`
   - Both `"` and `'` quotes are supported. **Always use single quotes `'` inside HTML double-quoted attributes** (e.g., `<a href="<!-- mgh:CONTENT type='url' target='top' -->">`) to prevent HTML editor syntax errors.
   - Legacy `<=` positional syntax and old tag names (`MENU_BAR`, `ACCESS_COUNT_TOTAL`, `ROTATION_BANNER`, `SEARCH_BOX`, `INPUT`, `FORM_VALUE`, etc.) are obsolete and must NOT be used.
8. **Security Boundaries**:
   - Keep `upperLevelAccess: false` in production configs.
   - Keep `mghstudio` bound strictly to `127.0.0.1` (`server.host: "127.0.0.1"`) and keep `server.openBrowser: false` so automated AI invocations do not unexpectedly spawn browser tabs.
   - Never place secrets or credentials inside config JSONs, site files, or source code.
9. **Reporting Local Server URLs (`mghstudio` / `mghserver`)**:
   - Never assume a server started from logs alone. Always verify HTTP `200` connectivity first.
   - Concisely report:
     - Access URL (e.g., `http://127.0.0.1:5173/` or `http://127.0.0.1:5000/reference/top`)
     - Target site directory
     - VS Code tip: open via Command Palette (`Ctrl+Shift+P` / macOS: `Cmd+Shift+P`) -> **`Simple Browser: Show`** with the URL.

---

## 4. Operational Domains & Workflows

Below are the core operational areas for developing and operating Merge HTML. Organize them into rules, skills, workflows, or custom agent capabilities in whatever structure best suits your platform.

### 4.1 Development, Testing & Portable ZIP Build

- **When to use**: Modifying PHP core/server/CLI/Studio code, running regression suites, syncing documentation, or building portable distribution ZIP packages.
- **Verification commands**:
  ```sh
  # Core, Web server, and CLI regression tests
  php tests/run.php

  # Studio GUI regression tests (set MGH_STUDIO_NO_EXPLORER=1 if needed)
  php mghstudio/tests/run.php

  # Validate bundled sample sites
  php mghtool/index.php check -gcr --site=./sites/reference
  php mghtool/index.php check -gcr --site=./sites/tutorial

  # Validate server routing without binding a port
  php mghtool/index.php serve --dry-run
  ```
- **Portable ZIP build commands**:
  ```powershell
  # Windows PowerShell — build all targets (win-x64 / macos-arm64 / macos-x64) + SHA256SUMS.txt
  .\build\build-all.ps1 -CleanStaging

  # Specific version / target
  .\build\build-all.ps1 -Version 2.1.0 -Target win-zip
  .\build\build-all.ps1 -Version 2.1.0 -Target mac-zip
  ```
  ```sh
  # macOS / Linux
  ./build/build-all.sh --target all --clean-staging
  ```
- **System version bump checklist (`MGH_SYSTEM_VER`)**:
  1. Update `MGH_SYSTEM_VER` in `mghcore/config.php` (keep `MGH_CONFIG_VER` unchanged unless JSON config schema compatibility breaks).
  2. Update the `MGH_SYSTEM_VER` assertion in `tests/run.php`.
  3. Add a new dated `## [<version>] - YYYY-MM-DD` section to `CHANGELOG.md`.
  4. Sync `MGH_SYSTEM_VER` references in `doc/config-spec.ja.md`, `doc/program-spec.ja.md`, `build/ai/AI_SETUP_GUIDE.md`, `AI_DEV_SETUP_GUIDE.md`, and local `AGENTS.md`.
  5. Verify with `php mghtool/index.php version`, `php tests/run.php`, and `php mghstudio/tests/run.php`.
  6. When building portable ZIPs, `build/build-all.ps1` / `build/build-all.sh` auto-detects `MGH_SYSTEM_VER` from `mghcore/config.php` if `-Version` / `--version` is omitted.
- **Documentation sync checklist**:
  - Spec changes -> update `doc/*.md`, `build/ai/AI_SETUP_GUIDE.md`, and `AI_DEV_SETUP_GUIDE.md`.
  - Never leave stale `configVer` or legacy tag syntax in sample sites or guides.

### 4.2 Local GUI Editor & Release Manager (`mghstudio`)

- **When to use**: Starting, verifying, focusing, stopping, or managing Merge HTML Studio (`mghstudio`), the local GUI editor and release manager; creating/packing/unpacking site packages; managing release config sets in Studio.
- **Critical startup rules**:
  1. **Do NOT use `--daemon` inside automated agent runners on Windows**: `serve --daemon` spawns a detached child and exits immediately, which can be terminated when a command job ends. Launch foreground `php mghstudio/index.php serve` as a persistent background/daemon task instead.
  2. **Verify HTTP connectivity after startup**: Never assume startup succeeded from logs alone. Probe `GET http://127.0.0.1:<port>/` and `GET http://127.0.0.1:<port>/api/site` and confirm both return HTTP `200` before reporting the URL to the user.
  3. **Keep loopback security**: Never change `server.host` away from `127.0.0.1`. All write APIs enforce `X-MghStudio-Token`.
- **Critical stop & restart rules (prevent orphan / duplicate processes on Windows)**:
  1. **Always run `stop` in the same network namespace as the running server (unsandboxed on Windows)**:
     - Running `php mghstudio/index.php stop` inside a network-isolated sandbox cannot reach `127.0.0.1:<port>`, causing `RuntimeState::clear()` to delete the state file while leaving the actual `php.exe` process alive.
     - Run `php mghstudio/index.php stop` (or `php mghstudio/index.php stop <siteDir>` if started for a non-default site) outside the sandbox so `/api/shutdown` actually reaches the server.
  2. **Cancel any tracked background task, then verify OS processes directly**:
     - Canceling a background shell task alone does **not** guarantee that child `php.exe` processes on Windows exit cleanly. Leftover `php.exe` processes can bind the same port alongside a newly started instance, causing stale code to serve requests.
     - Always inspect live `php.exe` processes matching `mghstudio`:
       ```powershell
       Get-CimInstance Win32_Process -Filter "Name='php.exe'" | Where-Object { $_.CommandLine -match 'mghstudio' } | Select-Object ProcessId, CommandLine
       ```
     - Terminate any remaining PID explicitly and re-check until 0 processes remain:
       ```powershell
       Stop-Process -Id <PID> -Force
       ```
  3. **Before restarting, confirm 0 `mghstudio` processes remain**, then launch a fresh `php mghstudio/index.php serve` and verify HTTP `200` on `/` and `/api/site`.
- **Commands**:
  ```sh
  # Start local GUI server (default: http://127.0.0.1:5173/, auto-selects free port if busy)
  php mghstudio/index.php serve

  # Start for a specific site directory or port
  php mghstudio/index.php serve ./sites/reference --port 5173

  # Start and open default browser (human interactive use only)
  php mghstudio/index.php serve --open

  # Switch the active view in an already-running Studio tab
  php mghstudio/index.php open --content top
  php mghstudio/index.php open --group guide
  php mghstudio/index.php open --asset contents/welcome.html
  php mghstudio/index.php open --config

  # Stop a running Studio server
  php mghstudio/index.php stop

  # Site package utilities
  php mghstudio/index.php init ./sites/my-site
  php mghstudio/index.php pack ./sites/my-site -o ./my-site.zip
  php mghstudio/index.php unpack ./my-site.zip ./sites/my-site-restored
  ```
- **GUI features & AI collaboration**:
  - **Site Switcher & 7-Language UI**: Switch sites under `workspace.sitesDir`, create/delete sites (with confirmation), switch UI language (`ja`, `en`, `zh-CN`, `es`, `fr`, `de`, `pt`).
  - **Page List & File Browser Tabs**: Browse `mghtable.json` hierarchy or inspect `template/` and `contents/` with unreferenced-file analysis, template-based creation (`POST /api/files`), bulk deletion (`DELETE /api/files`), and right-pane selection sync.
  - **Ace Editor & Responsive Split Preview**: Syntax checking (save-anyway warning modal), individual EOL/space/tab visibility toggles, relative path copy bar, vertical/horizontal split view with auto-fit, live form preview, and viewport switching (`Full` / `PC` / `Tablet` / `Mobile`) synced with `?device=` and `responsive` breakpoints.
  - **Live Auto-Refresh (SSE)**: Editing `sites/<site>/conf/*`, `contents/*`, or `template/*` directly from an AI agent automatically triggers `check -gcr` and refreshes the open Studio tab.
  - **2-Tab Settings View & Legacy Upgrade**: Edits `sites/<site>/conf/mghsite.json` (including `site.templateTablet`, `site.templateMobile`, and `responsive` thresholds) and `mghstudio/conf/mghstudio.json` independently of `conf/mghserver.json`. Supports both `2.1.0` and legacy `2.0.0` configs, prompting to upgrade (`POST /api/config/upgrade`) when opening `2.0.0` files.
  - **Release View**: Manages `mghstudio/conf/releases/<name>.json` for both **dynamic** (`release.type: "dynamic"`, 1-folder PHP package) and **static** (`release.type: "static"`, multi-site HTML export under `<outputDir>/<siteName>/`) via `mghtool release --lang=<ui-lang>` (set `MGH_STUDIO_NO_EXPLORER=1` during automated runs to suppress OS file explorer launch).

### 4.3 Local Preview & Public Web Server (`mghserver`)

- **When to use**: Previewing a site with `mghserver`, inspecting routes/URLs, configuring `conf/mghserver.json`, or debugging HTTP `400`/`404`/`413`/`500`/`503` errors.
- **Commands**:
  ```sh
  # Preview all sites configured in conf/mghserver.json (default server.siteDir)
  php mghtool/index.php serve

  # Preview a single site package
  php mghtool/index.php serve --site=./sites/reference

  # Preview all sites under a parent directory
  php mghtool/index.php serve --site=./sites

  # Override host or port for this run only
  php mghtool/index.php serve --site=./sites --host=127.0.0.1 --port=5080

  # Dry-run: print resolved site URLs without starting the server
  php mghtool/index.php serve --dry-run
  ```
  - `--site` accepts either a **single site folder** (contains `conf/mghsite.json`) or a **parent folder** (auto-discovers `<child>/conf/mghsite.json`). Passing `--site` multiple times is not allowed.
  - When starting a persistent local server for the user's browser, run it as a background daemon process outside any network-blocking sandbox and verify HTTP `200` on `/<endpoint>/top` before reporting the URL.
- **Routing & built-in endpoints**:
  - `webRoot` = `server.origin` (`conf/mghserver.json`) + `site.endpoint` (`sites/<site>/conf/mghsite.json`).
  - Clean content URLs: `/<endpoint>/<pageid>` and `/<endpoint>/<pageid>/<contentid>` (`GET`/`HEAD`; stateful `mgh:FORM` values persist client-side in `sessionStorage` via `./mghform.js`).
  - Device detection (priority): `?device=pc|tablet|mobile` query -> `mgh_device` cookie -> `Sec-CH-UA-Mobile` / `User-Agent` header (emits `Vary: User-Agent`).
  - Legacy `/<endpoint>/mgh?contentid=<id>` returns HTTP `301` redirect to `/<endpoint>/<id>`.
  - Built-in routes:
    - `/<endpoint>/search?q=<keyword>` — full-text site search
    - `/<endpoint>/stylesw?id=1` — browser-specific CSS switcher
    - `/<endpoint>/contents/...` and `/<endpoint>/template/...` — static public assets (allowlisted extensions only)
    - `/<endpoint>/favicon.svg` (and `/favicon.ico` fallback on single-site hosts)
    - `/<endpoint>/mghform.js`, `/<endpoint>/mghmenu.js`, `/<endpoint>/mghmenu.css`, `/<endpoint>/mghsearch.css`, `/<endpoint>/mghselector.css`, `/<endpoint>/mghselector.js` — core built-in assets served from `mghcore/assets/`
- **HTTP Troubleshooting**:
  | Status | Likely Cause | How to Fix |
  | --- | --- | --- |
  | `400 Invalid Host` | Request `Host` header does not match `server.origin` (or `sites[].origin`). | Access via the configured host or override with `--host` / `--port`. |
  | `404 Not Found` | Unmatched `site.endpoint`, unregistered `pageid`/`contentid`, or disallowed asset extension. | Run `php mghtool/index.php serve --dry-run` and `php mghtool/index.php check -gcr --site=./sites/<site>`. |
  | `413 Payload Too Large` | Request body exceeds the 8 KiB limit. | Send `GET`/`HEAD` requests within the allowed size limit. |
  | `503 Service Unavailable` | Site has `"enabled": false` in extended `sites[]` of `conf/mghserver.json`. | Set `"enabled": true` to resume serving. |
  | `500 Internal Server Error` | Invalid JSON syntax, missing/unsupported `"configVer"` (must be `"2.1.0"` or legacy `"2.0.0"`), or unreadable `mghtable.json`. | Check server stderr/logs and validate config JSON files. |

### 4.4 Command-Line Tool (`mghtool`)

- **When to use**: Running CLI commands (`version`, `check`, `merge`, `serve`, `release`), validating site tables, generating static HTML, or building 1-folder production release packages.
- `mghtool` has **no config file of its own** (`conf/mghtool.json` is obsolete).
- **Common options**:
  | Option | Default | Description |
  | --- | --- | --- |
  | `--site=<dir>` | Default site from `conf/mghserver.json` or `sites/` | Target site package directory (or parent directory for `serve`). |
  | `--output=<dir>`, `-o <dir>` | `./html` (current directory) | Output directory for `merge` or `release`. |
  | `--encode=<charset>`, `-e <charset>` | `UTF-8` | CLI stdout/stderr character encoding (e.g. `UTF-8`, `cp932`). Generated HTML is always UTF-8. |
  | `--lang=<code>`, `-l <code>` | `en` | CLI message language (`en`, `ja`, `zh-CN`, `es`, `fr`, `de`, `pt`). |
- **Subcommands**:
  ```sh
  php mghtool/index.php version
  php mghtool/index.php check -gcr --site=./sites/reference
  php mghtool/index.php merge -f top --site=./sites/reference
  php mghtool/index.php merge -apcf --site=./sites/reference --output=./dist/static-reference
  php mghtool/index.php merge -gf guide --site=./sites/reference --output=./dist/guide
  php mghtool/index.php serve --site=./sites
  php mghtool/index.php release -f --config=./mghstudio/conf/releases/prod.json --output=./dist/prod
  ```
  - `merge` flags & options: `-a` (all pages), `-g <groupid>` (group), `-p` (pack referenced images/CSS), `-c` (clear files directly inside output dir), `-f` (skip prompts), `--device=pc|tablet|mobile` (default `pc`; selects device template and device-specific tag fallbacks).
  - Core built-in assets (`mghmenu.js`, `mghmenu.css`, `mghsearch.css`, `mghsearch.js`, `mghform.js`, `mghselector.css`, `mghselector.js`) referenced by a page are automatically copied from `mghcore/assets/` into `--output` (and preserved when `-p` is used).
  - Static search box (`mgh:SEARCH type="box"`) emits a visual dummy form (`data-mgh-static-search="1"`) plus `mghsearch.js` / `mghsearch.css` so layout matches dynamic mode; submitting displays `static_message` via `window.alert()`.
  - `release` supports both `release.type: "dynamic"` (self-contained 1-folder upload package: `public/`, root `.htaccess`, `conf/mghserver.json`, `app/`, `sites/<site>/`, `data/`, `logs/`, and `Require all denied` `.htaccess` in private directories) and `release.type: "static"` (multi-site static HTML export under `<outputDir>/<siteName>/`).

### 4.5 Site Authoring & Content Management (`sites/<site>/`)

- **When to use**: Creating new sites, designing `mghtable.json` group/page hierarchies, authoring HTML templates and content fragments, using `mgh:` comment tags, and verifying with `check -gcr`.
- **Workflows**:
  1. **Create a new site**:
     ```sh
     php mghstudio/index.php init ./sites/my-site
     ```
     Creates `conf/mghsite.json` (`"configVer": "2.1.0"`), `conf/mghtable.json`, `template/default/page.html`, `style.css`, `contents/welcome.html`, and `banner.html`.
  2. **Add a new page (3 steps)**:
     - Create the content HTML fragment under `sites/<site>/contents/` (UTF-8 no BOM, line 1 matches `site.docTypeRule`, `<title>` holds heading, `<body>`/`</body>` or `<!-- mgh-st:BODY -->`/`<!-- mgh-ed:BODY -->` on their own lines).
     - Register the page in `sites/<site>/conf/mghtable.json` under `pages[]` (with its `contents` map keyed by `contentid`, and add a group in `groups[]` in depth-first preorder only if introducing a new section):
       ```json
       {
         "groupid": "guide",
         "pageid": "guide_setup",
         "template": "${template}/page.html",
         "contents": {
           "en": {
             "caption": "Setup Guide",
             "default": true,
             "lastupd": "2026/01/01",
             "content1": "contents/guide/setup.html"
           }
         }
       }
       ```
     - Run `php mghtool/index.php check -gcr --site=./sites/<site>` and resolve all errors/warnings.
  3. **Authoring & Hierarchy Rules**:
     - Do **not** scaffold duplicate `menu.js`, `menu.css`, `search.css`, or `selector.css`; override selectors in `style.css` instead (or link a custom `menu.css` / `search.css` / `selector.css` only when full replacement is desired).
     - Attach related sibling pages to the **same `level: 1` `groupid`** in `pages[]`. Do **not** wrap a single follow-up page in an unnecessary `level >= 2` child group (breaks `MENU type="page"` prev/next navigation and adds redundant headings).
     - Keep `groups[]` in strict depth-first preorder with index `0` as `level: 0`, `groupid: "root"`, `parent: ""`.
     - Every `groupid` and `pageid` must be unique and filename-safe (ASCII letters, digits, `_`, `-`). Never place group records inside `pages[]`.
- **Technical details**: See **Section 5.1 (Tag Reference)** and **Section 5.2 (`mghtable.json` Schema)**.

### 4.6 Configuration Management (4 JSON Files)

- **When to use**: Editing or validating `conf/mghserver.json`, `mghstudio/conf/mghstudio.json`, `sites/<site>/conf/mghsite.json`, or `mghstudio/conf/releases/<name>.json`, setting up multi-site routing, or creating release config sets.
- **Rules**:
  - Strict separation of the 4 JSON files; use `"configVer": "2.1.0"` for new/upgraded configs (legacy `"2.0.0"` remains supported for backward compatibility).
  - Relative paths resolve from the directory of the JSON file where the key is defined (`${docRoot}` and `${dataDir}` expand first).
  - `accessReport.excludeContents` is always a JSON array of strings (e.g., `["top"]` or `["top/en"]`).
  - After editing, validate with:
    ```sh
    php mghtool/index.php check -gcr --site=./sites/<site>
    php mghtool/index.php serve --dry-run
    ```
- **Technical details**: See **Section 5.3 (Configuration Schema Reference)**.

---

## 5. Complete Technical References

### 5.1 Merge HTML Tag Reference (`mgh-st:` / `mgh-ed:` & `mgh:`)

#### General Syntax, Quotes & Expansion Order
- **Case-insensitive**: prefixes (`mgh-st:`, `mgh-ed:`, `mgh:`), tag names, attribute names, and keyword values (`bar`, `open`, `total`, `list`, `checkbox`, `value`, `dropdown`, `button`, etc.).
- **Case-preserved**: file paths, table values, form field `name`/`state`/user values, UI display labels.
- **Quotes**: both `"` and `'` are supported. **Always use `'` inside HTML double-quoted attributes**: `<a href="<!-- mgh:CONTENT type='url' target='top' -->">Home</a>`.
- **Expansion order**:
  1. Resolve device template (`mobile` -> `tablet` -> `pc`), load template (strip `mgh-st:COMMENT`–`mgh-ed:COMMENT`), and convert template asset paths / `<title>`.
  2. Iteratively expand `CONTENT` (`title`, `body`, `value`), `IMPORT` (`title`, `body`), `GROUP` (`value`) up to 100 passes until stable.
  3. Expand `MENU`, `ACCESS`, `BANNER`, `SEARCH`, `SELECTOR`, `FORM`.
  4. Expand `CONTENT type="url"`, inject responsive breakpoint CSS (`data-mgh-responsive-css="1"`), and apply `replaceWord` regex replacements (values HTML-escaped).

#### Range Markers (3 Pairs, No Attributes)

| Marker | Syntax | Behavior |
| --- | --- | --- |
| `COMMENT` | `<!-- mgh-st:COMMENT -->` ... `<!-- mgh-ed:COMMENT -->` | Strips all lines between markers during file loading (`readLines()`). |
| `BODY` | `<!-- mgh-st:BODY -->` ... `<!-- mgh-ed:BODY -->` | Marks extractable body lines inside content HTML instead of `<body>`/`</body>` (also used by search indexing). |
| `BANNER` | `<!-- mgh-st:BANNER -->` ... `<!-- mgh-ed:BANNER -->` | Wraps `<BR>`-separated banner items inside a banner list HTML file. |

#### Output Tags (9 Tags)

- **Common responsive visibility attributes (all 9 tags)**: `device="all|pc|tablet|mobile"` (comma-separated, e.g. `device="pc,tablet"`) and `hide="pc|tablet|mobile"` (comma-separated, e.g. `hide="mobile"`). Controlled via responsive CSS breakpoints defined in `mghsite.json` (`responsive.tabletMaxWidth` / `mobileMaxWidth`).

**1. `CONTENT`, `IMPORT`, `GROUP`**

| Tag | Mode | Required Attrs | Optional Attrs (Default) | Example & Behavior |
| --- | --- | --- | --- | --- |
| `CONTENT` | Title | `type="title"`, `key` | `key_tablet`, `key_mobile`, `device`, `hide` | `<!-- mgh:CONTENT type="title" key="content1" -->` — Extracts `<title>` from key `content1` (or device-specific key when set) of active content pattern. |
| `CONTENT` | Body | `type="body"`, `key` | `key_tablet`, `key_mobile`, `device`, `hide` | `<!-- mgh:CONTENT type="body" key="content1" key_mobile="content1_sp" -->` — Extracts body and converts relative paths; falls back to `key` if device key is absent. |
| `CONTENT` | Value | `type="value"`, `key` | `device`, `hide` | `<!-- mgh:CONTENT type="value" key="lastupd" -->` — Outputs key from current content pattern (`&`, `<`, `>` escaped; empty if missing). |
| `CONTENT` | URL | `type="url"`, `target` | — | `<!-- mgh:CONTENT type='url' target='top' -->` or `target='top/ja'` — Resolves `[pageid]` or `[pageid]/[contentid]` to `./<pageid>[/<contentid>]` (Web) or `./<pageid>[/<contentid>].html` (static; uses `../` prefix at depth 1). When `contentid` is omitted, inherits the current explicit `contentid` if present on the target page, otherwise falls back to default. Valid in `groups[].url`. |
| `IMPORT` | Title | `type="title"`, `src` | `src_tablet`, `src_mobile`, `pageid`, `contentid`, `device`, `hide` | `<!-- mgh:IMPORT type="title" src="contents/common.html" -->` — Extracts `<title>` from `docRoot`-relative path (substituting `src_tablet` / `src_mobile` per device). |
| `IMPORT` | Body | `type="body"`, `src` | `src_tablet`, `src_mobile`, `pageid`, `contentid`, `device`, `hide` | `<!-- mgh:IMPORT type="body" src="contents/header.html" src_mobile="contents/header_sp.html" -->` — Extracts body from `docRoot`-relative path with optional page/device filtering. |
| `GROUP` | Value | `type="value"`, `key` | `level` (current), `device`, `hide` | `<!-- mgh:GROUP type="value" key="caption" level="1" -->` — Outputs key from ancestor group at depth `level` (`0` = `root`; out-of-range outputs empty string). |

*Missing/invalid file behavior*: Missing file replaces rendered HTML with `content is not found.`; out-of-`docRoot` (when `upperLevelAccess: false`) or `docTypeRule` mismatch inserts `content is not found.` at tag position.

**2. `MENU`**

| `type` | Optional Attrs (Default) | Example & Behavior |
| --- | --- | --- |
| `bar` | `groupid` (omit for level 0), `mobile_mode`, `tablet_mode` (`"bar"` / `"hamburger"` / `"scroll"` / `"hidden"`), `hamburger_label` (`"Menu"`), `hamburger_pos` (`"right"` / `"left"`), `hamburger_open` (`"closed"` / `"open"`), `device`, `hide` | `<!-- mgh:MENU type="bar" mobile_mode="hamburger" hamburger_label="Menu" -->` — Horizontal menu bar with `setMenuData(...)` + `./mghmenu.js` + auto-injected `./mghmenu.css`. In `hamburger` mode, switches to a toggle button and collapsible panel at the configured breakpoint. |
| `content` | `mobile_mode`, `tablet_mode` (`"list"` / `"expander"` / `"hidden"`), `expander_default` (`"closed"` / `"open"`), `expander_label` (`"Menu"`), `device`, `hide` | `<!-- mgh:MENU type="content" mobile_mode="expander" expander_default="closed" -->` — Lists pages in current group (excluding `option.hideInMenu: true`), optionally collapsible on tablet/mobile. |
| `route` | `mobile_mode`, `tablet_mode` (`"normal"` / `"scroll"` / `"compact"` / `"hidden"`), `device`, `hide` | `<!-- mgh:MENU type="route" mobile_mode="scroll" -->` — Breadcrumbs from `root` to current group (`target="_top"`). |
| `group` | `level` (`1`), `expand` (`""` / `"open"`), `mobile_mode`, `tablet_mode` (`"list"` / `"expander"` / `"hidden"`), `expander_default` (`"closed"` / `"open"`), `expander_label` (`"Menu"`), `toggle_groups` (`"1"` / `"0"`), `device`, `hide` | `<!-- mgh:MENU type="group" level="1" expand="open" mobile_mode="expander" expander_default="closed" -->` — Hierarchical group menu from `level`, optionally collapsible via expander on tablet/mobile. |
| `page` | `mobile_mode`, `tablet_mode` (`"normal"` / `"compact"` / `"hidden"`), `device`, `hide` | `<!-- mgh:MENU type="page" mobile_mode="compact" -->` — Prev/next links within current group (includes `hideInMenu: true` pages). |

**3. `ACCESS`, `BANNER`, `SEARCH`, `SELECTOR`**

| Tag | `type` | Required | Optional Attrs (Default) | Example & Behavior |
| --- | --- | --- | --- | --- |
| `ACCESS` | `count` | `type` | `range` (`"total"` / `"yesterday"` / `"today"`), `device`, `hide` | `<!-- mgh:ACCESS type="count" range="total" -->` — Formatted visit count (`0` in static builds or if missing). |
| `ACCESS` | `report` | `type` | `days` (`1`), `top` (`1`), `view` (`"content_only"` / `"simple"` / `"simple2"` / `"detail"`), `title` (`"0"` / `"1"`), `pageids` (`"*"`), `contentids` (`""`), `tablet_top`, `mobile_top`, `tablet_view`, `mobile_view` (incl. `"hidden"`), `device`, `hide` | `<!-- mgh:ACCESS type="report" days="7" top="10" view="detail" mobile_top="5" mobile_view="simple" -->` — Access ranking table with optional tablet/mobile count and view overrides. |
| `BANNER` | `rotation` (default) | `src` (compat: `file`) | `type` (`"rotation"`), `count` (`1`), `view` (`""` [`<BR>`] / `"list"` / `"table"` / `"stack"`), `pageid`, `contentid`, `tablet_count`, `mobile_count`, `tablet_view`, `mobile_view` (incl. `"stack"` / `"hidden"`), `device`, `hide` | `<!-- mgh:BANNER type="rotation" src="contents/banner.html" count="3" mobile_count="1" mobile_view="stack" -->` — Rotating banners with optional tablet/mobile count and layout overrides. |
| `SEARCH` | `box` (default) | — | `type` (`"box"`), `placeholder`, `button`, `class`, `static_message`, `tablet_mode`, `mobile_mode` (`"normal"` / `"compact"` / `"toggle"` / `"hidden"`), `device`, `hide` | `<!-- mgh:SEARCH type="box" mobile_mode="toggle" -->` — `./search` form + auto-injected `./mghsearch.css` (`toggle` collapses behind a button on mobile/tablet). |
| `SELECTOR` | `dropdown` (default) / `button` | `selectkey`, `selectkeys` | `type` (`"dropdown"` / `"button"`), `tablet_type`, `mobile_type` (`"dropdown"` / `"button"` / `"hidden"`), `class` (`""`), `device`, `hide` | `<!-- mgh:SELECTOR selectkey="contentid" type="button" mobile_type="dropdown" selectkeys="ja:日本語,en:English" -->` — Switches current page's `pageid` or `contentid` (e.g., buttons on PC, dropdown on mobile). |

**4. `FORM` (Stateful Client-Side Controls via `sessionStorage`)**
- Common attributes: `name` (**required**), `state` (alias `key`, optional; defaults to `page:<pageid>` for cross-page sharing), `id`/`html_id`, `class`, `disabled`, `device`, `hide`, `mobile_fullwidth` (`"true"` / `"1"`), `mobile_size`, `mobile_rows`, `mobile_cols`. No inline `on*` events are emitted.
- Supported `type` values:
  - Input types: `text` (default), `number`, `email`, `url`, `tel`, `date`, `time`, `month`, `week`, `datetime-local`, `color`, `range`, `search`, `hidden`, `password` (excluded from storage). Optional: `value`, `placeholder`, `maxlength`, `minlength`, `min`, `max`, `step`, `size`, `pattern`, `autocomplete`, `required`, `readonly`.
  - `checkbox` / `radio`: optional `value` (`"1"` for checkbox), `checked` (`false`), `label` (wraps in `.mgh-checkbox-label` / `.mgh-radio-label`), `required`. Unchecked state is explicitly persisted on submit.
  - `select` / `list`: optional `options` (`"v1:Label 1,v2:Label 2"` or JSON array/object), `value`, `multiple` (`false` for `select`, always true for `list`), `size` (`4` for `list`), `required`.
  - `textarea`: optional `value`, `rows`, `cols`, `placeholder`, `maxlength`, `required`, `readonly`.
  - `value`: `<span data-mgh-value="1">` populated via `textContent` (XSS-safe). Optional: `default` (compat: `value`), `separator` (`", "`), `multiline` (`false`; `true` uses `white-space: pre-wrap`), `class`, `id`.
- Persistence: Pages using `mgh:FORM` automatically include `<script src="./mghform.js" data-mgh-form-script="1" defer></script>` before `</body>` in both dynamic and static builds. Values are scoped per site path in HTML5 `sessionStorage` (~5 MB, zero cookies or server state files).

#### Core Built-in Assets (`mghcore/assets/`) & Hybrid CSS Auto-Injection
- `mghcore/assets/` supplies `./mghmenu.js`, `./mghmenu.css`, `./mghsearch.css`, `./mghsearch.js`, `./mghform.js`, `./mghselector.css`, `./mghselector.js`, and `logo.svg` (auto-favicon when no `<link rel="icon">` exists; embedded as base64 Data URI in static builds). Pages rendered under `/<pageid>/<contentid>` automatically use `../` relative asset paths.
- Core CSS (`./mghmenu.css`, `./mghsearch.css`, `./mghselector.css`) is auto-injected **immediately before the first `<link rel="stylesheet">`** (or before `</head>`), so the site's `style.css` naturally overrides core rules via CSS cascade.
- Linking a custom `menu.css`, `search.css`, or `selector.css` in the template suppresses auto-injection of the corresponding core CSS.
- Key selectors for `style.css` overrides:
  - Menu bar: `.menu_bar`, `table.menu`, `td.menu`, `td.menu_active`, `td.menu_select`, `td[id$="_1"]`, `td[id$="_2"]`, `.popup_menu`, `table.popup`, `td.popup`, `td.popup_active`.
  - Other menus: `.co_menu`, `.rt_menu`, `.gr_menu`, `.gr_level1`–`.gr_level4`, `.gr_select`, `.pg_menu`, `td.prev`, `td.next`.
  - Search box: `.mgh-search-box`, `.mgh-search-box-form`, `.mgh-search-box-form::before`, `.mgh-search-box-input`, `.mgh-search-box-button`.
  - Icons: `mghmenu.css` and `mghsearch.css` embed transparent SVG Data URIs (zero extra image files). Legacy `template/menu/image/menu_down.png` is still detected by `mghcore/mghmenu.php` if present.

---

### 5.2 Management Table Schema (`sites/<site>/conf/mghtable.json`)

#### Top-Level Keys
- `version` (string, required): Table version string (e.g., `"2.1.0"`).
- `groups` (array of object, required): Depth-first preorder tree. Index `0` MUST be `{"level": 0, "parent": "", "groupid": "root", ...}`.
- `pages` (array of object, required): Ordered page list (determines menu order and `MENU type="page"` prev/next order within each group). Each page holds a `contents` map keyed by `contentid`.

#### `groups[]` Fields
- `level` (int, required): `0` for `root` only; each child MUST have `parent.level + 1`.
- `groupid` (string, required): Unique ASCII identifier.
- `parent` (string, required except `root`): `""` for `root`, otherwise existing parent `groupid`.
- `caption` (string, optional): Display label.
- `option` (object, optional): Boolean flags only (`false` default): `menuDropdown`, `menuBarPages`, `groupMenuPages`.
- `width` (int, optional): Menu bar button width (px).
- `url` (string, optional): Link target; supports `<!-- mgh:CONTENT type='url' target='top' -->` or `<!-- mgh:CONTENT type='url' target='top/ja' -->`.
- `target` (string, optional): `_blank`, `_self`, `_top`, `_parent`, or frame name.
- `contents` (object, optional): Map of `<contentid>` (e.g., `"en"`, `"ja"`) to per-pattern group attributes (`caption`, `width`, `option`, custom keys). Matched against the active page's resolved `contentid` (falls back to top-level `caption` or first entry in `contents`).
- Custom string keys: Accessible via `<!-- mgh:GROUP type="value" key="<key>" -->`.

#### `pages[]` Fields & `contents{}` Map
- `groupid` (string, required): Must exist in `groups[]`.
- `pageid` (string, required): Unique filename-safe ASCII ID (no `/`, `\`, `.`, `..`, control chars, or Windows reserved names).
- `template` (string, required): `docRoot`-relative PC/default template path (e.g., `"${template}/page.html"`), shared across content patterns of the page.
- `templateTablet` / `templateMobile` (string, optional): Per-page tablet/mobile template overrides (fallback chain: `mobile` -> `tablet` -> `pc`; when omitted, `site.templateMobile` / `site.templateTablet` directory substitution is tried automatically).
- `option` (object, optional): Boolean flags only (`false` default): `hideInMenu`.
- `width` (int, optional, default `200`): Menu bar item width (px), overridable per content pattern.
- `contents` (object, required, >= 1 entry): Map of `<contentid>` (e.g., `"ja"`, `"en"`) to content pattern objects:
  - `caption` (string, optional): Display label for this pattern.
  - `default` (bool, optional): Set `true` on at most one pattern to mark the default when `contentid` is omitted (otherwise the first key is used).
  - `lastupd` (string, optional): Free-form date string.
  - `content1`, `content2`, `banner1`, ... (string, optional): `docRoot`-relative HTML fragment paths. Any key whose string value contains `.htm` is file-checked by `check -c`.
  - Custom string keys: Accessible via `<!-- mgh:CONTENT type="value" key="<key>" -->`.
- Target syntax: `[pageid]` (default or inherited `contentid`) or `[pageid]/[contentid]` (explicit). Static `mghtool merge` outputs `<pageid>.html` plus `<pageid>/<contentid>.html`.

#### Hierarchy Design Guidelines
- **Attach sibling pages directly to the same `level: 1` group** in `pages[]` so `MENU type="group"` stays clean and `MENU type="page"` prev/next links work across the section.
- **Avoid single-page child groups (`level >= 2`)**: Only introduce `level >= 2` when an independent sub-category genuinely needs its own section heading.
- **Keep `groups[]` in strict depth-first preorder**: Place all descendants immediately after their parent before the next sibling group (violating this triggers `E203`).

#### Complete `mghtable.json` Example
```json
{
  "version": "2.1.0",
  "groups": [
    {
      "level": 0,
      "parent": "",
      "groupid": "root",
      "caption": "Home",
      "url": "<!-- mgh:CONTENT type='url' target='top' -->",
      "target": "_top"
    },
    {
      "level": 1,
      "parent": "root",
      "groupid": "guide",
      "caption": "Guide",
      "option": {
        "menuDropdown": true,
        "menuBarPages": true,
        "groupMenuPages": true
      },
      "width": 120,
      "url": "<!-- mgh:CONTENT type='url' target='top' -->",
      "target": "_top"
    }
  ],
  "pages": [
    {
      "groupid": "guide",
      "pageid": "top",
      "template": "${template}/page.html",
      "contents": {
        "en": {
          "caption": "Welcome",
          "default": true,
          "lastupd": "2026/01/01",
          "content1": "contents/welcome.html",
          "banner1": "contents/banner.html"
        }
      }
    }
  ]
}
```

#### `check -gcr` Error & Warning Codes
- **Group checks (`-g`)**:
  - `E001`: `level` missing/empty.
  - `E002`: `parent` missing/empty on non-`root` group.
  - `E003`: `groupid` missing/empty.
  - `E004`: Multiple `root` groups defined.
  - `E005`: `root` group does not have `level: 0`.
  - `E006`: `groupid` equals `parent` (self-reference).
  - `E007`: `parent` references non-existent `groupid`.
  - `E008`: Duplicate `groupid`.
  - `E009`: No `root` group defined before this row.
- **Content checks (`-c`)**:
  - `E101`: `groupid` missing/empty.
  - `E102`: `pageid` / `contentid` missing/empty.
  - `E103`: `template` missing/empty.
  - `E104`: `groupid` not found in `groups`.
  - `E105`: Template file does not exist under `docRoot`.
  - `E106`: Duplicate `pageid` / `contentid`.
  - `W107`: Referenced HTML fragment file (value containing `.htm`) missing under `docRoot` (counted as error in `check -c`).
- **Route / Hierarchy checks (`-r`)** (stops at first structural error):
  - `E201`: First entry in `groups` does not have `level: 0`.
  - `E202`: First entry in `groups` does not have `groupid: "root"`.
  - `E203`: `parent` does not match active ancestor at `level - 1` (not depth-first preorder).
  - `E204`: `level` jumped by more than `+1` from previous entry.

---

### 5.3 Configuration Schema Reference (4 JSON Files)

All 4 files use `"configVer": "2.1.0"` (legacy `"2.0.0"` is also accepted for backward compatibility), camelCase keys/placeholders (`${docRoot}`, `${webRoot}`, `${dataDir}`, `${template}`), and UTF-8 (no BOM). Relative paths resolve from the directory of the JSON file.

#### 1. `conf/mghserver.json` (Server Config)
- `configVer`: `"2.1.0"` (compat: `"2.0.0"`)
- `server`: `origin` (e.g. `"http://127.0.0.1:5000"`), `siteDir` (`"../sites"` — single site or parent folder), `dataDir` (optional, e.g. `"../data"`), `upperLevelAccess` (`false`).
- `sites[]` (optional extended format for multi-domain / per-site overrides / maintenance): array of `{ siteDir, enabled, default?, endpoint?, origin? }` (`enabled: false` returns HTTP 503 with `Retry-After: 300`; at most one `default: true` per host redirects root `/` to that site's `/<endpoint>/top`).
- `log`: `file` (`""` disables), `maxSize` (`1024000`).
- `lock`: `dir` (`"${docRoot}/runtime/locks"` or `"${dataDir}/locks"`), `retryCount` (`50`), `waitTime` (`0.2`), `timeOut` (`10`).

#### 2. `mghstudio/conf/mghstudio.json` (Local GUI Config)
- `configVer`: `"2.1.0"` (compat: `"2.0.0"`)
- `server`: `host` (`"127.0.0.1"` — MUST remain loopback), `port` (`5173`), `autoPort` (`true`), `openBrowser` (`false`).
- `watch`: `intervalMs` (`250`), `debounceMs` (`200`).
- `workspace`: `sitesDir` (`"../../sites"`), `upperLevelAccess` (`false`).
- `log`: `file` (`""`), `maxSize` (`1024000`).
- `lock`: `dir` (`"${docRoot}/runtime/locks"`), `retryCount` (`50`), `waitTime` (`0.2`), `timeOut` (`10`).

#### 3. `sites/<site>/conf/mghsite.json` (Portable Site Config — No Host/Port)
- `configVer`: `"2.1.0"` (compat: `"2.0.0"`)
- `site`: `endpoint` (`"/my-site"` or `""`), `topPage` (`"/index.html"`), `docRoot` (`".."`), `webAssetRoot` (`""`), `tableFile` (`"mghtable.json"`), `template` (`"./template/default"`), `templateTablet` (`""`, optional), `templateMobile` (`""`, optional), `defaultTitle` (`"My Site"`), `docTypeRule` (`"^<!DOCTYPE html>$"`), `writeState` (`true`; optional boolean — set `false` to disable access counter increments, banner persistence, daily access logs, and ranking aggregation on Web requests).
- `responsive` (v2.1.0, optional; defaults applied on `2.0.0`): `enabled` (`true`), `tabletMaxWidth` (`1024`), `mobileMaxWidth` (`767`, must be `< tabletMaxWidth`). Defines the CSS breakpoint thresholds for Mobile (`<= mobileMaxWidth`), Tablet (`mobileMaxWidth + 1`..`tabletMaxWidth`), and PC (`> tabletMaxWidth`).
- `pathConvert`: `img`, `background`, `href`, `url` (`true`), `absolute` (`false`).
- `replaceWord`: `{ "<regex>": "<replacement>" }` (values HTML-escaped).
- `counter`: `file` (`"../runtime/data/counter.dat"`), `useCookie`, `ipRestriction`, `commaSeparate` (`true`), `fixedNumber` (`9`).
- `banner`: `counterFile` (`"../runtime/data/banner_counter.dat"`).
- `accessReport`: `logFile`, `logCount` (`31`), `reportFile` (`"../runtime/data/access_report.dat"`), `sumDays` (`7`), `excludeContents` (string array of `pageid` or `pageid/contentid`, e.g. `["top"]`).

#### 4. `mghstudio/conf/releases/<name>.json` (Release Config Set)
- `configVer`: `"2.1.0"` (compat: `"2.0.0"`)
- `release`: `name`, `type` (`"dynamic"` or `"static"`, default `"dynamic"`), `description`, `outputDir` (e.g. `"../../../dist/prod-site"`), `httpsRedirect` (`true`, dynamic only).
- **When `release.type` is `"dynamic"` (default)**:
  - `server`: `origin` (`"https://example.com"`), `dataDir` (`"../data"`), `upperLevelAccess` (`false`).
  - `sites[]`: array of `{ siteDir, enabled, default?, endpoint?, origin? }` (optional `default: true`, at most one per host, to redirect `server.origin` root `/` to that site; omit for no default site).
  - `log`: `file` (`"../logs/mghserver.log"`), `maxSize` (`1024000`).
  - `lock`: `dir` (`"${dataDir}/locks"`), `retryCount` (`50`), `waitTime` (`0.2`), `timeOut` (`10`).
- **When `release.type` is `"static"`**:
  - `static`: `pack` (`-p`, default `true`), `clear` (`-c`, default `false`), `sites[]`: array of `{ siteDir, mode, groupId?, targetId? }` (`mode`: `"all"` = `-a`, `"group"` = `-g`, `"target"` = single page/content). Output is always placed under `<outputDir>/<siteName>/`.

#### Environment Variable Overrides
| Variable | Effect |
| --- | --- |
| `MGH_HOME` | Base directory for locating `conf/mghserver.json`. |
| `MGH_SERVER_CONFIG` | Explicit path to `mghserver.json`. |
| `MGH_SERVER_ORIGIN` | Overrides `server.origin`. |
| `MGH_SITE_DIR` | Explicit site directory (single site or parent folder). |
| `MGH_SITE_CONFIG` | Explicit path to `mghsite.json`. |
| `MGH_CONFIG` | Highest-priority explicit site config file path. |
| `MGH_DOC_ROOT` | Overrides `site.docRoot`. |
| `MGH_DATA_DIR` | Overrides `server.dataDir` (remaps runtime state paths). |
| `MGH_ROOT` | Explicit Merge HTML root directory for `mghstudio`. |
