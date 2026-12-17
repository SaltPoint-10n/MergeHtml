# Merge HTML — AI Setup Guide

> **For AI Assistants**: Read this guide to understand how Merge HTML (`mghstudio`, `mghserver`, `mghtool`, site authoring, and JSON configuration) works. Using the rules, workflows, and technical references below, design and create whatever rules, skills, workflows, or custom agents best fit **your own AI platform's conventions and best practices**.
>
> **Language Policy**: Always reply to the user in the same language the user uses. Keep generated technical instructions/rules in the language most effective for your environment (English is recommended unless the user requests otherwise).

---

## 1. Purpose & Guidance for Setup

Merge HTML intentionally distributes **only this single guide** (`ai/AI_SETUP_GUIDE.md`) rather than pre-built configuration files for specific AI tools, so settings never overlap or conflict across different assistants.

How you organize your setup — which files to create, where to place them, whether to keep everything compact or split into modular skills/references, and whether to define a custom agent — is **entirely up to you** based on your platform's native capabilities.

### High-Level Principles

- **Follow your platform's native conventions**: Use the directory layout, file formats, and modularity that work best in your tool/IDE.
- **Avoid conflicts**: Check for existing AI configuration files in this workspace before creating or updating files so you do not overwrite unrelated user rules or create duplicate definitions.
- **Cover the essentials**: Ensure your generated setup preserves the bundled launcher commands (Section 2), mandatory rules and security boundaries (Section 3), operational workflows (Section 4), and access to the technical references (Section 5 — either embedded, split into reference files, or linked directly to `ai/AI_SETUP_GUIDE.md`).
- **Report back clearly**: Once setup is complete, tell the user (in the user's language) what you created and provide a few example prompts they can immediately try.

---

## 2. Package Overview & Execution Environment

**Merge HTML** is a lightweight PHP 8.3 static/dynamic hybrid website builder that merges HTML templates and content fragments using JSON navigation tables (`mghtable.json`) and HTML comment tags (`<!-- mgh:... -->`).

This portable package bundles a self-contained PHP 8.3 runtime (`runtime/php/`), production PHP dependencies (`vendor/`), and ready-to-use launcher wrappers (`bin/`). No system-wide PHP installation is required.

### Bundled Commands (Always Use These Launchers)

Never assume a global `php` binary exists on `PATH`. Always invoke:

- **CLI tool (`mghtool`)**: `{{MGHTOOL_CMD}} <command> [options]`
- **Studio CLI (`mghstudio`)**: `{{MGHSTUDIO_CMD}} <command> [options]`
- **Bundled PHP binary (when needed directly)**: `{{PHP_CMD}}`

### Components

- **`mghcore/`**: Core rendering engine, config loader (`MGH_SYSTEM_VER = 2.0.0`, `MGH_CONFIG_VER = 2.0.0`), unified `attr="value"` tag expansion, stateful form tags (`mghform.php`), built-in search, counter/banner/ranking logic, and core built-in assets (`mghcore/assets/`: `mghmenu.js`, `mghmenu.css`, `mghsearch.css`, `mghsearch.js`, `mghform.js`, `logo.svg`).
- **`mghserver/`**: HTTP web server for local preview and production hosting (clean URLs `/<endpoint>/<contentid>`, `/<endpoint>/search`, `/<endpoint>/stylesw`, static assets, and `GET`-only counter/banner/access-report state updates).
- **`mghtool/`**: 7-language CLI (`version`, `check`, `merge`, `serve`, `release`; `--lang`: `en` default, `ja`, `zh-CN`, `es`, `fr`, `de`, `pt`). Has no config file of its own; controlled via CLI flags.
- **`mghstudio/`**: Local 7-language GUI editor & live preview server (`127.0.0.1:5173`) with page/file browser tabs, Ace Editor source editing, 2-tab settings UI, and 1-folder release package builder. Excluded from production uploads.
- **`sites/<site>/`**: Self-contained site packages (`conf/mghsite.json`, `conf/mghtable.json`, `contents/`, `template/`).

### Directory Layout & Editing Boundaries

| Path | Editable by AI / User? | Purpose |
| --- | --- | --- |
| `sites/<site>/` | **Yes** | Site configs (`conf/mghsite.json`, `conf/mghtable.json`), HTML content fragments (`contents/`), templates (`template/`). |
| `conf/mghserver.json` | **Yes** | Local preview server settings (`origin`, `siteDir`, `log`, `lock`). |
| `mghstudio/conf/mghstudio.json` | **Yes** | Local GUI settings (`server`, `watch`, `workspace.sitesDir`, `log`, `lock`). |
| `mghstudio/conf/releases/*.json` | **Yes** | Named release config sets used by `mghtool release`. |
| `dist/` | Generated | Static HTML outputs and 1-folder production release packages. |
| `ai/` | **Reference (read-only)** | This AI setup guide (`ai/AI_SETUP_GUIDE.md`). |
| `mghcore/`, `mghserver/`, `mghtool/`, `mghstudio/src/`, `mghstudio/public/` | **No (unless explicitly asked)** | Application core source code. |
| `runtime/php/`, `vendor/`, `bin/`, `licenses/` | **No** | Bundled PHP runtime, third-party libraries, launcher scripts, and license notices. |

---

## 3. Mandatory Rules & Operating Boundaries

1. **Reply Language**: Always reply to the user in the same language the user uses.
2. **Bundled Launchers Only**: Always use `{{MGHTOOL_CMD}}`, `{{MGHSTUDIO_CMD}}`, and `{{PHP_CMD}}`. Never rely on a globally installed `php`.
3. **Encoding & Timezone**:
   - Save all JSON files, HTML templates, HTML content fragments, and CSS files as **UTF-8 (without BOM)**.
   - Timezone is preconfigured to `Asia/Tokyo` in `runtime/php/php.ini`.
4. **Strict Configuration Rules**:
   - Every config JSON (`conf/mghserver.json`, `mghstudio/conf/mghstudio.json`, `sites/<site>/conf/mghsite.json`, `mghstudio/conf/releases/<name>.json`) MUST include `"configVer": "2.0.0"` at the top level.
   - Never put hostnames or port numbers in `sites/<site>/conf/mghsite.json` — keep site packages portable across local and production environments.
   - Never create or reference obsolete `conf/mghsystem.json` or `conf/mghtool.json`.
   - `mghtable.json` `option` fields MUST use strict boolean objects (`menuDropdown`, `menuBarPages`, `groupMenuPages` for groups; `hideInMenu` for contents). Legacy integer bitmasks are rejected.
5. **Unified Comment Tag Syntax**:
   - Always use the unified case-insensitive tag syntax:
     - Range markers: `<!-- mgh-st:COMMENT|BODY|BANNER -->` / `<!-- mgh-ed:COMMENT|BODY|BANNER -->`
     - 8 output tags: `<!-- mgh:CONTENT|IMPORT|GROUP|MENU|ACCESS|BANNER|SEARCH|FORM attr="value" -->`
   - Both `"` and `'` quotes are supported. **Always use single quotes `'` inside HTML double-quoted attributes** (e.g., `<a href="<!-- mgh:CONTENT url='top' -->">`) to prevent HTML editor syntax errors.
   - Legacy `<=` positional syntax and old tag names (`MENU_BAR`, `ACCESS_COUNT_TOTAL`, `ROTATION_BANNER`, `SEARCH_BOX`, etc.) are obsolete and must NOT be used.
6. **Mandatory Post-Edit Verification**:
   - After modifying `mghtable.json`, `mghsite.json`, templates, or content HTML, ALWAYS run:
     ```sh
     {{MGHTOOL_CMD}} check -gcr --site=./sites/<site>
     ```
   - Fix all `E001`–`E204` errors and `W107` missing-file warnings before finishing.
7. **Security Boundaries**:
   - Keep `upperLevelAccess: false` in production configs.
   - Keep `mghstudio` bound strictly to `127.0.0.1` (`server.host: "127.0.0.1"`) and keep `server.openBrowser: false` so automated AI invocations do not unexpectedly spawn browser tabs.
   - Never place secrets or credentials inside config JSONs or site files.
8. **Reporting Local Server URLs (`mghstudio` / `mghserver`)**:
   - Never assume a server started from logs alone. Always verify HTTP `200` connectivity first.
   - Concisely report:
     - Access URL (e.g., `http://127.0.0.1:5173/` or `http://127.0.0.1:5000/reference/top`)
     - Target site directory
     - VS Code tip: open via Command Palette (`Ctrl+Shift+P` / macOS: `Cmd+Shift+P`) -> **`Simple Browser: Show`** with the URL.

---

## 4. Operational Domains & Workflows

Below are the core operational areas for working with Merge HTML. Organize them into rules, skills, workflows, or custom agent capabilities in whatever structure best suits your platform.

### 4.1 Local GUI Editor & Release Manager (`mghstudio`)
- **When to use**: Starting, verifying, focusing, stopping, or managing Merge HTML Studio (`mghstudio`), the local GUI editor and release manager; creating/packing/unpacking site packages; managing release config sets in Studio.
- **Critical startup & stop rules**:
  1. **Do NOT use `--daemon` inside automated agent runners on Windows**: `serve --daemon` spawns a detached child and exits immediately, which can be terminated when a command job ends. Launch foreground `{{MGHSTUDIO_CMD}} serve` as a persistent background/daemon task instead.
  2. **Verify HTTP connectivity after startup**: Probe `GET http://127.0.0.1:<port>/` and `GET http://127.0.0.1:<port>/api/site` and confirm both return HTTP `200` before reporting the URL to the user.
  3. **Keep loopback security**: Never change `server.host` away from `127.0.0.1`. All write APIs enforce `X-MghStudio-Token`.
  4. **Reliable stop & restart (prevent orphan / duplicate processes on Windows)**:
     - Always run `{{MGHSTUDIO_CMD}} stop` in the same network environment as the running server (unsandboxed on Windows); running `stop` inside a network-isolated sandbox cannot reach `127.0.0.1` and clears the state file while leaving the server process alive.
     - After `stop` and canceling any background task, verify no lingering `php` process running `mghstudio` remains (e.g., `Get-CimInstance Win32_Process -Filter "Name='php.exe'" | Where-Object { $_.CommandLine -match 'mghstudio' }`) and terminate any leftover PID before restarting.
- **Commands**:
  ```sh
  # Start local GUI server (default: http://127.0.0.1:5173/, auto-selects free port if busy)
  {{MGHSTUDIO_CMD}} serve

  # Start for a specific site directory or port
  {{MGHSTUDIO_CMD}} serve ./sites/reference --port 5173

  # Start and open default browser (human interactive use only)
  {{MGHSTUDIO_CMD}} serve --open

  # Switch the active view in an already-running Studio tab
  {{MGHSTUDIO_CMD}} open --content top
  {{MGHSTUDIO_CMD}} open --group guide
  {{MGHSTUDIO_CMD}} open --asset contents/welcome.html
  {{MGHSTUDIO_CMD}} open --config

  # Stop a running Studio server
  {{MGHSTUDIO_CMD}} stop

  # Site package utilities
  {{MGHSTUDIO_CMD}} init ./sites/my-site
  {{MGHSTUDIO_CMD}} pack ./sites/my-site -o ./my-site.zip
  {{MGHSTUDIO_CMD}} unpack ./my-site.zip ./sites/my-site-restored
  ```
- **GUI features & AI collaboration**:
  - **Site Switcher & 7-Language UI**: Switch sites under `workspace.sitesDir`, create/delete sites, switch UI language (`ja`, `en`, `zh-CN`, `es`, `fr`, `de`, `pt`).
  - **Page List & File Browser Tabs**: Browse `mghtable.json` hierarchy or inspect `template/` and `contents/` with unreferenced-file analysis, template-based creation (`POST /api/files`), and bulk deletion (`DELETE /api/files`).
  - **Ace Editor & Split Preview**: Syntax checking, whitespace toggles, relative path copy, vertical/horizontal split preview, and live form preview.
  - **Live Auto-Refresh (SSE)**: Editing `sites/<site>/conf/*`, `contents/*`, or `template/*` directly from an AI agent automatically triggers `check -gcr` and refreshes the open Studio tab.
  - **2-Tab Settings View**: Edits `sites/<site>/conf/mghsite.json` and `mghstudio/conf/mghstudio.json` independently of `conf/mghserver.json`.
  - **Release View**: Manages `mghstudio/conf/releases/<name>.json` and builds 1-folder production packages via `mghtool release` (set `MGH_STUDIO_NO_EXPLORER=1` during automated runs to suppress OS file explorer launch).

### 4.2 Local Preview & Public Web Server (`mghserver`)
- **When to use**: Previewing a site with `mghserver`, inspecting routes/URLs, configuring `conf/mghserver.json`, or debugging HTTP `400`/`404`/`413`/`500`/`503` errors.
- **Commands**:
  ```sh
  {{MGHTOOL_CMD}} serve
  {{MGHTOOL_CMD}} serve --site=./sites/reference
  {{MGHTOOL_CMD}} serve --site=./sites
  {{MGHTOOL_CMD}} serve --site=./sites --host=127.0.0.1 --port=5080
  {{MGHTOOL_CMD}} serve --dry-run
  ```
  - `--site` accepts either a **single site folder** (contains `conf/mghsite.json`) or a **parent folder** (auto-discovers `<child>/conf/mghsite.json`). Passing `--site` multiple times is not allowed.
  - Verify HTTP `200` on `/<endpoint>/top` before reporting the URL.
- **Routing & built-in endpoints**:
  - `webRoot` = `server.origin` (`conf/mghserver.json`) + `site.endpoint` (`sites/<site>/conf/mghsite.json`).
  - Clean content URLs: `/<endpoint>/<contentid>` (GET/HEAD; stateful `mgh:FORM` values persist client-side in `sessionStorage` via `./mghform.js`).
  - Legacy `/<endpoint>/mgh?contentid=<id>` returns HTTP `301` redirect to `/<endpoint>/<id>`.
  - Built-in routes: `/<endpoint>/search?q=<keyword>`, `/<endpoint>/stylesw?id=1`, `/<endpoint>/contents/...`, `/<endpoint>/template/...` (allowlisted extensions), `/<endpoint>/favicon.svg`, `/<endpoint>/mghform.js`, `/<endpoint>/mghmenu.js`, `/<endpoint>/mghmenu.css`, `/<endpoint>/mghsearch.css`.
- **HTTP Troubleshooting**:
  - `400 Invalid Host`: Request `Host` does not match `server.origin` (or `sites[].origin`). Access via configured host or override with `--host`/`--port`.
  - `404 Not Found`: Unmatched `site.endpoint`, unregistered `contentid`, or disallowed asset extension. Run `{{MGHTOOL_CMD}} serve --dry-run` and `check -gcr`.
  - `413 Payload Too Large`: Request body exceeds 8 KiB limit.
  - `503 Service Unavailable`: Site has `"enabled": false` in extended `sites[]`.
  - `500 Internal Server Error`: Invalid JSON, missing/wrong `"configVer"` (must be `"2.0.0"`), or unreadable `mghtable.json`.

### 4.3 Command-Line Tool (`mghtool`)
- **When to use**: Running CLI commands (`version`, `check`, `merge`, `serve`, `release`), validating site tables, generating static HTML, or building 1-folder production release packages.
- **Common options**:
  - `--site=<dir>` (default: from `conf/mghserver.json` or `sites/`)
  - `--output=<dir>`, `-o <dir>` (default: `./html` in current working directory)
  - `--encode=<charset>`, `-e <charset>` (default: `UTF-8`; CLI stdout/stderr encoding; generated HTML is always UTF-8)
  - `--lang=<code>`, `-l <code>` (default: `en`; supports `en`, `ja`, `zh-CN`, `es`, `fr`, `de`, `pt`)
- **Subcommands**:
  ```sh
  {{MGHTOOL_CMD}} version
  {{MGHTOOL_CMD}} check -gcr --site=./sites/reference
  {{MGHTOOL_CMD}} merge -f top --site=./sites/reference
  {{MGHTOOL_CMD}} merge -apcf --site=./sites/reference --output=./dist/static-reference
  {{MGHTOOL_CMD}} merge -gf guide --site=./sites/reference --output=./dist/guide
  {{MGHTOOL_CMD}} serve --site=./sites
  {{MGHTOOL_CMD}} release -f --config=./mghstudio/conf/releases/prod.json --output=./dist/prod
  ```
  - `merge` flags: `-a` (all pages), `-g <groupid>` (group), `-p` (pack referenced images/CSS), `-c` (clear files directly inside output dir), `-f` (skip prompts).
  - Core built-in assets (`mghmenu.js`, `mghmenu.css`, `mghsearch.css`, `mghsearch.js`, `mghform.js`) referenced by a page are automatically copied from `mghcore/assets/` into `--output` (and preserved when `-p` is used).
  - `release` generates a self-contained 1-folder upload package: `public/` (`index.php`, `.htaccess`), root `.htaccess`, `conf/mghserver.json`, `app/` (`mghcore/`, `mghserver/`, `vendor/`), `sites/<site>/` (excluding `runtime/`, `html/`, hidden files), empty `data/` & `logs/`, and `Require all denied` `.htaccess` in private directories.

### 4.4 Site Authoring & Content Management (`sites/<site>/`)
- **When to use**: Creating new sites, designing `mghtable.json` group/content hierarchies, authoring HTML templates and content fragments, using `mgh:` comment tags, and verifying with `check -gcr`.
- **Workflows**:
  1. **Create a new site**: `{{MGHSTUDIO_CMD}} init ./sites/my-site` (creates `conf/mghsite.json`, `conf/mghtable.json`, `template/default/page.html`, `style.css`, `contents/welcome.html`, `banner.html`).
  2. **Add a new page (3 steps)**:
     - Create content HTML fragment under `sites/<site>/contents/` (UTF-8 no BOM, line 1 matches `site.docTypeRule`, `<title>` holds heading, `<body>`/`</body>` or `<!-- mgh-st:BODY -->`/`<!-- mgh-ed:BODY -->` on their own lines).
     - Register the page in `sites/<site>/conf/mghtable.json` under `contents[]` (and add a group in `groups[]` in depth-first preorder only if introducing a new section).
     - Run `{{MGHTOOL_CMD}} check -gcr --site=./sites/<site>` and resolve all errors/warnings.
  3. **Authoring & Hierarchy Rules**:
     - Do **not** scaffold duplicate `menu.js`, `menu.css`, or `search.css`; override selectors in `style.css` instead (or opt out intentionally by linking a custom `menu.css` / `search.css`).
     - Attach related sibling pages to the **same `level: 1` `groupid`** in `contents[]`. Do **not** wrap a single follow-up page in an unnecessary `level >= 2` child group (breaks `MENU type="page"` prev/next navigation and adds redundant headings).
     - Keep `groups[]` in strict depth-first preorder with index `0` as `level: 0`, `groupid: "root"`, `parent: ""`.
     - Every `groupid` and `contentid` must be unique and filename-safe (ASCII letters, digits, `_`, `-`). Never place group records inside `contents[]`.
- **Technical details**: See **Section 5.1 (Tag Reference)** and **Section 5.2 (`mghtable.json` Schema)**.

### 4.5 Configuration Management (4 JSON Files)
- **When to use**: Editing or validating `conf/mghserver.json`, `mghstudio/conf/mghstudio.json`, `sites/<site>/conf/mghsite.json`, or `mghstudio/conf/releases/<name>.json`, setting up multi-site routing, or creating release config sets.
- **Rules**:
  - Strict separation of the 4 JSON files; all require `"configVer": "2.0.0"`.
  - Relative paths resolve from the directory of the JSON file where the key is defined (`${docRoot}` and `${dataDir}` expand first).
  - `accessReport.excludeContents` is always a JSON array of strings (e.g., `["top"]`).
  - After editing, validate with `{{MGHTOOL_CMD}} check -gcr --site=./sites/<site>` and `{{MGHTOOL_CMD}} serve --dry-run`.
- **Technical details**: See **Section 5.3 (Configuration Schema Reference)**.

---

## 5. Complete Technical References

### 5.1 Merge HTML Tag Reference (`mgh-st:` / `mgh-ed:` & `mgh:`)

#### General Syntax, Quotes & Expansion Order
- **Case-insensitive**: prefixes (`mgh-st:`, `mgh-ed:`, `mgh:`), tag names, attribute names, and keyword values (`bar`, `open`, `total`, `list`, `checkbox`, `value`, etc.).
- **Case-preserved**: file paths, table values, form field `name`/`state`/user values, UI display labels.
- **Quotes**: both `"` and `'` are supported. Always use `'` inside HTML double-quoted attributes: `<a href="<!-- mgh:CONTENT url='top' -->">Home</a>`.
- **Expansion order**:
  1. Load template (strip `mgh-st:COMMENT`–`mgh-ed:COMMENT`) and convert template asset paths / `<title>`.
  2. Iteratively expand `CONTENT` (`title`, `body`, `value`), `IMPORT` (`title`, `body`), `GROUP` (`value`) up to 100 passes.
  3. Expand `MENU`, `ACCESS`, `BANNER`, `SEARCH`, `FORM`.
  4. Expand `CONTENT url="..."`.
  5. Apply `replaceWord` regex replacements (values HTML-escaped).

#### Range Markers (3 Pairs, No Attributes)

| Marker | Syntax | Behavior |
| --- | --- | --- |
| `COMMENT` | `<!-- mgh-st:COMMENT -->` ... `<!-- mgh-ed:COMMENT -->` | Strips all lines between markers during file load. |
| `BODY` | `<!-- mgh-st:BODY -->` ... `<!-- mgh-ed:BODY -->` | Marks extractable body lines inside content HTML instead of `<body>`/`</body>` (also used by search indexing). |
| `BANNER` | `<!-- mgh-st:BANNER -->` ... `<!-- mgh-ed:BANNER -->` | Wraps `<BR>`-separated banner items in a banner list HTML file. |

#### Output Tags (8 Tags)

**1. `CONTENT`, `IMPORT`, `GROUP`**

| Tag | Mode | Required Attrs | Optional Attrs | Example & Behavior |
| --- | --- | --- | --- | --- |
| `CONTENT` | Title | `type="title"`, `key` | — | `<!-- mgh:CONTENT type="title" key="content1" -->` — Extracts `<title>` from key `content1`. |
| `CONTENT` | Body | `type="body"`, `key` | — | `<!-- mgh:CONTENT type="body" key="content1" -->` — Extracts body from key `content1` and converts relative paths. |
| `CONTENT` | Value | `type="value"`, `key` | — | `<!-- mgh:CONTENT type="value" key="lastupd" -->` — Outputs key from current `contents` record (escaped; empty if missing). |
| `CONTENT` | URL | `type="url"`, `target` | — | `<!-- mgh:CONTENT type='url' target='top' -->` — Resolves to `./<ID>` (Web) or `./<ID>.html` (static). Valid in `groups[].url`. |
| `IMPORT` | Title | `type="title"`, `src` | `pageid`, `contentid` | `<!-- mgh:IMPORT type="title" src="contents/common.html" -->` — Extracts `<title>` from `docRoot`-relative path. When `pageid` and/or `contentid` is set, expands only if matching the current page; otherwise outputs empty string. |
| `IMPORT` | Body | `type="body"`, `src` | `pageid`, `contentid` | `<!-- mgh:IMPORT type="body" src="contents/common.html" -->` — Extracts body from `docRoot`-relative path. When `pageid` and/or `contentid` is set, expands only if matching the current page; otherwise outputs empty string. |
| `GROUP` | Value | `type="value"`, `key` | `level` (current) | `<!-- mgh:GROUP type="value" key="caption" level="1" -->` — Outputs key from ancestor group at depth `level` (`0` = `root`). |

*Missing/invalid file behavior*: Missing file replaces rendered HTML with `content is not found.`; out-of-`docRoot` or `docTypeRule` mismatch inserts `content is not found.` at tag position.

**2. `MENU`**

| `type` | Optional Attrs (Default) | Example & Behavior |
| --- | --- | --- |
| `bar` | `groupid` (omit for level 0) | `<!-- mgh:MENU type="bar" -->` / `<!-- mgh:MENU type="bar" groupid="reference" -->` — Renders direct child groups under `groupid` (or level 0 when omitted) as a horizontal menu bar with `setMenuData(...)` + `./mghmenu.js`, auto-injects `./mghmenu.css` (unless custom `menu.css` linked). Controlled by `option.menuDropdown`, `option.menuBarPages`, `width`. Multiple `bar` tags per page are supported; unknown `groupid` outputs empty string. |
| `content` | — | `<!-- mgh:MENU type="content" -->` — Lists pages in current group (excluding `option.hideInMenu: true`). |
| `route` | — | `<!-- mgh:MENU type="route" -->` — Breadcrumbs from `root` to current group (`target="_top"`). |
| `group` | `level` (`1`), `expand` (`""` / `"open"`) | `<!-- mgh:MENU type="group" level="1" expand="open" -->` — Hierarchical group menu from `level`. |
| `page` | — | `<!-- mgh:MENU type="page" -->` — Prev/next links within current group (includes `hideInMenu: true` pages). |

**3. `ACCESS`, `BANNER`, `SEARCH`**

| Tag | `type` | Required | Optional Attrs (Default) | Example & Behavior |
| --- | --- | --- | --- | --- |
| `ACCESS` | `count` | `type` | `range` (`"total"` / `"yesterday"` / `"today"`) | `<!-- mgh:ACCESS type="count" range="total" -->` — Formatted visit count (`0` in static builds). |
| `ACCESS` | `report` | `type` | `days` (`1`), `top` (`1`), `view` (`"content_only"` / `"simple"` / `"simple2"` / `"detail"`), `title` (`"0"` / `"1"`), `pageids` (`"*"`), `contentids` (`""`) | `<!-- mgh:ACCESS type="report" days="7" top="10" view="simple" title="1" contentids="${contentid}" -->` — Access ranking table. `pageids` / `contentids` accept `"*"` (distinguish all), `""` (merge/exclude axis), or comma-separated IDs (supporting `${pageid}` / `${contentid}`). |
| `BANNER` | `rotation` (default) | `src` (compat: `file`) | `type` (`"rotation"`), `count` (`1`), `view` (`""` [`<BR>`] / `"list"` / `"table"`), `pageid`, `contentid` | `<!-- mgh:BANNER type="rotation" src="contents/banner.html" count="2" view="list" -->` — Rotating banners. When `pageid` and/or `contentid` is set, expands only if matching the current page. |
| `SEARCH` | `box` (default) | — | `type` (`"box"`), `placeholder`, `button`, `class`, `static_message` | `<!-- mgh:SEARCH type="box" placeholder="Search..." button="Go" -->` — `./search` form + auto-injected `./mghsearch.css`. Static builds emit visual dummy form + `./mghsearch.js` alerting `static_message`. |
| `SELECTOR` | `dropdown` (default) / `button` | `selectkey`, `selectkeys` | `type` (`"dropdown"` / `"button"`), `class` (`""`) | `<!-- mgh:SELECTOR selectkey="contentid" type="button" class="lang-switch" selectkeys="ja:日本語,en:English" -->` — Switches current page's `pageid` or `contentid`. Marks the matching item active (`selected` / `.mgh-selector-active`), or leaves unmatched unselected. Auto-injects `./mghselector.css` (and `./mghselector.js` for `dropdown`). |

**4. `FORM` (Stateful Client-Side Controls via `sessionStorage`)**
- Common attributes: `name` (**required**), `state` (alias `key`, optional; defaults to `page:<contentid>` for cross-page sharing), `id`/`html_id`, `class`, `disabled`. No inline `on*` events are emitted.
- Supported `type` values:
  - Input types: `text` (default), `number`, `email`, `url`, `tel`, `date`, `time`, `month`, `week`, `datetime-local`, `color`, `range`, `search`, `hidden`, `password` (excluded from storage). Optional: `value`, `placeholder`, `maxlength`, `minlength`, `min`, `max`, `step`, `size`, `pattern`, `autocomplete`, `required`, `readonly`.
  - `checkbox` / `radio`: optional `value` (`"1"` for checkbox), `checked` (`false`), `label`, `required`.
  - `select` / `list`: optional `options` (`"v1:Label 1,v2:Label 2"` or JSON array/object), `value`, `multiple` (`false` for `select`, always true for `list`), `size` (`4` for `list`), `required`.
  - `textarea`: optional `value`, `rows`, `cols`, `placeholder`, `maxlength`, `required`, `readonly`.
  - `value`: `<span data-mgh-value="1">` populated via `textContent` (XSS-safe). Optional: `default` (compat: `value`), `separator` (`", "`), `multiline` (`false`), `class`, `id`.
- Pages using `mgh:FORM` automatically include `<script src="./mghform.js" data-mgh-form-script="1" defer></script>` before `</body>` in both dynamic and static builds.

#### Core Built-in Assets & Hybrid CSS Auto-Injection
- `mghcore/assets/` supplies `./mghmenu.js`, `./mghmenu.css`, `./mghsearch.css`, `./mghsearch.js`, `./mghform.js`, `./mghselector.css`, `./mghselector.js`, and `logo.svg` (auto-favicon when no `<link rel="icon">` exists). Pages rendered under `/<pageid>/<contentid>` automatically use `../` relative asset paths.
- Core CSS (`./mghmenu.css`, `./mghsearch.css`, `./mghselector.css`) is auto-injected **before the first `<link rel="stylesheet">`**, so the site's `style.css` overrides core styles naturally.
- Linking a custom `menu.css`, `search.css`, or `selector.css` in the template suppresses auto-injection of the corresponding core CSS.
- Key selectors for `style.css` overrides:
  - Menu bar: `.menu_bar`, `table.menu`, `td.menu`, `td.menu_active`, `td.menu_select`, `td[id$="_1"]`, `td[id$="_2"]`, `.popup_menu`, `table.popup`, `td.popup`, `td.popup_active`.
  - Other menus: `.co_menu`, `.rt_menu`, `.gr_menu`, `.gr_level1`–`.gr_level4`, `.gr_select`, `.pg_menu`, `td.prev`, `td.next`.
  - Search box: `.mgh-search-box`, `.mgh-search-box-form`, `.mgh-search-box-form::before`, `.mgh-search-box-input`, `.mgh-search-box-button`.

---

### 5.2 Management Table Schema (`sites/<site>/conf/mghtable.json`)

#### Top-Level Keys
- `version` (string, required): Table version string (e.g., `"2.0.0"`).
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
- `contents` (object, optional): Map of `<contentid>` (e.g., `"en"`, `"ja"`) to per-pattern group attributes (`caption`, `width`, `option`, custom keys). Matched against the active page's resolved `contentid` (no `default` key needed; falls back to top-level `caption` or the first entry in `contents`).
- Custom string keys: Accessible via `<!-- mgh:GROUP type="value" key="<key>" -->`.

#### `pages[]` Fields & `contents{}` Map
- `groupid` (string, required): Must exist in `groups[]`.
- `pageid` (string, required): Unique filename-safe ASCII ID (no `/`, `\`, `.`, `..`, control chars, or Windows reserved names).
- `template` (string, required): `docRoot`-relative template path (e.g., `"${template}/page.html"`), shared across content patterns of the page.
- `option` (object, optional): Boolean flags only (`false` default): `hideInMenu`.
- `width` (int, optional, default `200`): Menu bar item width (px).
- `contents` (object, required, >= 1 entry): Map of `<contentid>` (e.g., `"ja"`, `"en"`) to content pattern objects:
  - `caption` (string, optional): Display label for this pattern.
  - `default` (bool, optional): Set `true` on at most one pattern to mark the default when `contentid` is omitted (otherwise the first key is used).
  - `lastupd` (string, optional): Free-form date string.
  - `content1`, `content2`, `banner1`, ... (string, optional): `docRoot`-relative HTML fragment paths. Any key whose string value contains `.htm` is file-checked by `check -c`.
  - Custom string keys: Accessible via `<!-- mgh:CONTENT type="value" key="<key>" -->`.
- Target syntax: `[pageid]` (default or inherited `contentid`) or `[pageid]/[contentid]` (explicit). Static `mghtool merge` outputs `<pageid>.html` plus `<pageid>/<contentid>.html`.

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
  - `E102`: `contentid` missing/empty.
  - `E103`: `template` missing/empty.
  - `E104`: `groupid` not found in `groups`.
  - `E105`: Template file does not exist under `docRoot`.
  - `E106`: Duplicate `contentid`.
  - `W107`: Referenced HTML fragment file (value containing `.htm`) missing under `docRoot` (counted as error in `check -c`).
- **Route / Hierarchy checks (`-r`)** (stops at first structural error):
  - `E201`: First entry in `groups` does not have `level: 0`.
  - `E202`: First entry in `groups` does not have `groupid: "root"`.
  - `E203`: `parent` does not match active ancestor at `level - 1` (not depth-first preorder).
  - `E204`: `level` jumped by more than `+1` from previous entry.

---

### 5.3 Configuration Schema Reference (4 JSON Files)

All 4 files require `"configVer": "2.0.0"`, camelCase keys/placeholders (`${docRoot}`, `${webRoot}`, `${dataDir}`, `${template}`), and UTF-8 (no BOM). Relative paths resolve from the directory of the JSON file.

#### 1. `conf/mghserver.json`
- `configVer`: `"2.0.0"`
- `server`: `origin` (e.g. `"http://127.0.0.1:5000"`), `siteDir` (`"../sites"` — single site or parent folder), `dataDir` (optional, e.g. `"../data"`), `upperLevelAccess` (`false`).
- `sites[]` (optional extended format for multi-domain / per-site overrides / maintenance): array of `{ siteDir, enabled, default?, endpoint?, origin? }` (`enabled: false` returns HTTP 503 with `Retry-After: 300`; at most one `default: true` per host redirects root `/` to that site's `/<endpoint>/top`).
- `log`: `file` (`""` disables), `maxSize` (`1024000`).
- `lock`: `dir` (`"${docRoot}/runtime/locks"` or `"${dataDir}/locks"`), `retryCount` (`50`), `waitTime` (`0.2`), `timeOut` (`10`).

#### 2. `mghstudio/conf/mghstudio.json`
- `configVer`: `"2.0.0"`
- `server`: `host` (`"127.0.0.1"` — MUST remain loopback), `port` (`5173`), `autoPort` (`true`), `openBrowser` (`false`).
- `watch`: `intervalMs` (`250`), `debounceMs` (`200`).
- `workspace`: `sitesDir` (`"../../sites"`), `upperLevelAccess` (`false`).
- `log`: `file` (`""`), `maxSize` (`1024000`).
- `lock`: `dir` (`"${docRoot}/runtime/locks"`), `retryCount` (`50`), `waitTime` (`0.2`), `timeOut` (`10`).

#### 3. `sites/<site>/conf/mghsite.json` (Portable — No Host/Port)
- `configVer`: `"2.0.0"`
- `site`: `endpoint` (`"/my-site"` or `""`), `topPage` (`"/index.html"`), `docRoot` (`".."`), `webAssetRoot` (`""`), `tableFile` (`"mghtable.json"`), `template` (`"./template/default"`), `defaultTitle` (`"My Site"`), `docTypeRule` (`"^<!DOCTYPE html>$"`), `writeState` (`true`; optional boolean — set `false` to disable access counter increments, banner persistence, daily access logs, and ranking aggregation on Web requests).
- `pathConvert`: `img`, `background`, `href`, `url` (`true`), `absolute` (`false`).
- `replaceWord`: `{ "<regex>": "<replacement>" }` (values HTML-escaped).
- `counter`: `file` (`"../runtime/data/counter.dat"`), `useCookie`, `ipRestriction`, `commaSeparate` (`true`), `fixedNumber` (`9`).
- `banner`: `counterFile` (`"../runtime/data/banner_counter.dat"`).
- `accessReport`: `logFile`, `logCount` (`31`), `reportFile` (`"../runtime/data/access_report.dat"`), `sumDays` (`7`), `excludeContents` (string array of `pageid` or `pageid/contentid`, e.g. `["top"]`).

#### 4. `mghstudio/conf/releases/<name>.json`
- `configVer`: `"2.0.0"`
- `release`: `name`, `description`, `outputDir` (e.g. `"../../../dist/prod-site"`), `httpsRedirect` (`true`).
- `server`: `origin` (`"https://example.com"`), `dataDir` (`"../data"`), `upperLevelAccess` (`false`).
- `sites[]`: array of `{ siteDir, enabled, default?, endpoint?, origin? }` (optional `default: true`, at most one per host, to redirect `server.origin` root `/` to that site; omit for no default site).
- `log`: `file` (`"../logs/mghserver.log"`), `maxSize` (`1024000`).
- `lock`: `dir` (`"${dataDir}/locks"`), `retryCount` (`50`), `waitTime` (`0.2`), `timeOut` (`10`).

#### Environment Variable Overrides
`MGH_HOME`, `MGH_SERVER_CONFIG`, `MGH_SERVER_ORIGIN`, `MGH_SITE_DIR`, `MGH_SITE_CONFIG`, `MGH_CONFIG`, `MGH_DOC_ROOT`, `MGH_DATA_DIR`, `MGH_ROOT`.
