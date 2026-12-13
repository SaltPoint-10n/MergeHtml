# <img src="mghcore/assets/logo.svg" alt="Merge HTML" width="36" align="absmiddle"> Merge HTML

[![Release](https://img.shields.io/github/v/release/SaltPoint-10n/MergeHtml)](https://github.com/SaltPoint-10n/MergeHtml/releases/latest)
[![License](https://img.shields.io/github/license/SaltPoint-10n/MergeHtml)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![English](https://img.shields.io/badge/lang-English-blue.svg)](README.md)
[![日本語](https://img.shields.io/badge/lang-日本語-red.svg)](README.ja.md)

**English** | [日本語](README.ja.md)

**A static/dynamic hybrid website builder with both a local GUI studio and CLI, combining HTML templates and content fragments.**

Manage page hierarchies and multi-language / multi-content patterns in JSON (`mghtable.json`). From the same source files, you can edit and preview in the local GUI (`mghstudio`), serve dynamically with `mghserver`, export static HTML via CLI (`mghtool`), or build self-contained 1-folder production packages.

<p align="center">
  <img src="doc/images/mghstudio-layout.ja.svg" alt="Merge HTML Studio Layout" width="760">
</p>

## Key Features

- **Zero-Setup Portable ZIPs (No PHP Installation Required)**: Pre-bundled with a minimal PHP 8.3 runtime for Windows and macOS. Extract and double-click to launch immediately.
- **Both GUI and CLI Included**: Use `mghstudio` in your browser for visual site trees, live preview, source editing, config management, and release builds, or `mghtool` for CLI checks and static builds.
- **Static & Dynamic Hybrid Rendering**: Add navigation bars, breadcrumbs, prev/next links, site search, language/content selectors, stateful forms, access counters, rankings, and rotation banners using simple `<!-- mgh:... -->` comment tags.
- **AI Agent Ready**: Portable ZIPs include `ai/AI_SETUP_GUIDE.md`, enabling your AI coding assistant to generate native rules/skills and help you build and manage sites in natural language.

---

## Quick Start (Portable ZIP — Recommended)

Even on machines without PHP installed, you can extract a portable ZIP and immediately try `mghstudio`, `mghtool`, `mghserver`, and the bundled sample sites (`sites/reference/` and `sites/tutorial/`).

### 1. Download

Download the ZIP package for your OS from **[GitHub Releases (Latest)](https://github.com/SaltPoint-10n/MergeHtml/releases/latest)**.

| OS / Architecture | File Name |
| --- | --- |
| Windows 10 / 11 (64-bit) | `MergeHtml-<ver>-win-x64.zip` |
| macOS (Apple Silicon / M1–M4) | `MergeHtml-<ver>-macos-arm64.zip` |
| macOS (Intel) | `MergeHtml-<ver>-macos-x64.zip` |

> To verify file integrity, check `SHA256SUMS.txt` attached to the same release.

### 2. Extract and Launch

#### Windows

1. Extract the downloaded ZIP archive to any folder.
2. Double-click `MergeHtmlStudio.bat` to start `mghstudio` and open your default browser.
3. Run `MergeHtmlStudio-Stop.bat` when you want to stop the background server.

- For CLI commands, use `.\bin\mghtool.bat` and `.\bin\mghstudio.bat` inside the extracted folder (no system PHP required).
- If Windows reports a missing `vcruntime140.dll`, install the official Microsoft [Visual C++ Redistributable (x64)](https://learn.microsoft.com/en-us/cpp/windows/latest-supported-vc-redist).

#### macOS

1. Extract the downloaded ZIP archive to any folder.
2. Open `MergeHtmlStudio.command` to start `mghstudio` and launch your default browser.
3. Run `MergeHtmlStudio-Stop.command` to stop the background server.

- If macOS Gatekeeper warns on first launch, follow `README-macOS.txt` inside the archive (`xattr -dr com.apple.quarantine ./MergeHtml`) or right-click → **Open**.
- For CLI commands, use `./bin/mghtool` and `./bin/mghstudio`.

---

## AI Agent Integration

To avoid conflicting tool-specific configuration files, the portable ZIP ships with a single setup guide: **`ai/AI_SETUP_GUIDE.md`**.

Open the extracted `MergeHtml/` folder in your AI coding tool (Claude Code, GitHub Copilot, Antigravity, Cursor, Codex, Windsurf, etc.) and enter the following prompt:

```text
Read ai/AI_SETUP_GUIDE.md and create native custom agents, skills, and project rules for your AI tool so you can operate Merge HTML (mghstudio, mghserver, mghtool, site authoring, and config management).
```

Once configured, you can ask your AI assistant in natural language to start `mghstudio`, add pages, scaffold new sites, update configs, or build release packages.

---

## Developer Setup (PHP 8.3 Environment)

To run directly from this repository, install PHP 8.3+ (with `dom`, `iconv`, and `mbstring` extensions enabled) and [Composer](https://getcomposer.org/):

```sh
git clone https://github.com/SaltPoint-10n/MergeHtml.git
cd MergeHtml
composer install --no-dev
php mghtool/index.php version
```

### Common Commands

```sh
# Start local GUI (mghstudio) and open browser
php mghstudio/index.php serve --open

# Scaffold a new site package
php mghstudio/index.php init sites/my-site

# Validate site tables and referenced files
php mghtool/index.php check -gcr --site=./sites/reference

# Export all pages as static HTML
php mghtool/index.php merge -a --site=./sites/reference --output=./html

# Preview locally with mghserver
php mghtool/index.php serve --site=./sites/reference --port=5000

# Run regression test suites
php tests/run.php
php mghstudio/tests/run.php
```

### Building Portable ZIP Packages

```powershell
# Windows PowerShell (builds all targets into dist/packages/)
.\build\build-all.ps1 -CleanStaging
```

```sh
# macOS / Linux
./build/build-all.sh --target all --clean-staging
```

### AI Assistant Setup for Repository Development

To avoid overlapping or conflicting tool-specific AI files (`AGENTS.md`, `CLAUDE.md`, `.agents/`, `.claude/`, `.github/copilot-instructions.md`, etc.), this repository does not commit tool-specific AI configurations. Instead, it provides a single developer setup guide: **[`AI_DEV_SETUP_GUIDE.md`](AI_DEV_SETUP_GUIDE.md)**.

Open the cloned repository in your AI coding tool and enter the following prompt to generate native rules, skills, and agents for your environment (generated files are ignored by `.gitignore`):

```text
Read AI_DEV_SETUP_GUIDE.md and create native custom agents, skills, and project rules for your AI tool so you can develop, test, and operate Merge HTML.
```

---

## Documentation

Detailed guides and specifications are available in `doc/` (Japanese; if viewing from an extracted portable ZIP, see [`doc/` on GitHub](https://github.com/SaltPoint-10n/MergeHtml/tree/main/doc)):

| Document | Description |
| --- | --- |
| [User Guide (ja)](doc/user-guide.ja.md) | Configs, `mghtable.json`, 1-page tutorial, `mgh` tags, CLI/GUI, and deployment |
| [Config Specification (ja)](doc/config-spec.ja.md) | Schema reference for `mghserver.json`, `mghstudio.json`, `mghsite.json`, and release config sets |
| [Table Specification (ja)](doc/table-spec.ja.md) | `mghtable.json` group/page/content-pattern definitions and validation rules |
| [Program Specification (ja)](doc/program-spec.ja.md) | Architecture and detailed specifications for `mghcore`, `mghserver`, `mghtool`, and `mghstudio` |
| [Portable Package Spec (ja)](doc/installer-spec.ja.md) | Bundled PHP runtimes, package directory layout, and ZIP build pipeline |
| [Changelog](CHANGELOG.md) | Notable changes by version |

---

## License

Released under the [BSD 3-Clause License](LICENSE).
