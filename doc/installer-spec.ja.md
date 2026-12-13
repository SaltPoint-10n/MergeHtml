# Merge HTML ポータブル配布パッケージ（ZIP）設計書 (installer-spec.ja)

PHP がインストールされていない環境でも Merge HTML（`mghstudio`・`mghtool`・`mghserver`）をそのまま実行できるよう、**ポータブル PHP 8.3 ランタイムを同梱した ZIP パッケージ**（Windows 向け／macOS 向け）および一括ビルドパイプラインの設計・仕様をまとめたドキュメントです。

---

## 1. 方針と成果物一覧

### 基本方針

1. **PHP 未導入環境で即座に動作する**: 対象 OS 向けの最小 PHP 8.3 ランタイムと本番 Composer 依存（`vendor/`）をパッケージ内に同梱し、環境構築不要で展開後すぐに起動できるようにする。
2. **ZIP 形式のみでシンプルに配布する**: インストーラーは作成せず、展開してすぐ実行・フォルダ削除でクリーンに撤去できるポータブル ZIP に統一する。
   - **Windows 向けポータブル ZIP（`.zip`）**: 展開して `MergeHtmlStudio.bat` をダブルクリックするだけですぐ利用可能。
   - **macOS 向けポータブル ZIP（`.zip`）**: Apple Silicon (`arm64`) / Intel (`x64`) 向けに静的ビルド PHP ランタイムを同梱し、Homebrew 等に依存せず展開だけで実行可能。
3. **AI エージェントで即座に操作・サイト構築できる**: 各 AI ツール固有の設定ファイル重複を避けるため、AI 自身が自分の環境に合わせてルール・スキル・カスタムエージェントを生成できる単一の英語セットアップ手順書（`ai/AI_SETUP_GUIDE.md`）を同梱し、利用者がチャットから `mghserver`・`mghstudio`・`mghtool` の操作やサイト構築をそのまま依頼できるようにする。
4. **ワンコマンドで一括ビルドする**: すべての ZIP 配布物・AI セットアップ手順書（`ai/AI_SETUP_GUIDE.md`）・外部ライセンス条項に応じた `licenses/` ファイル群・`SHA256SUMS.txt` を 1 つのビルドスクリプトで一括生成する（WiX 等の追加ビルドツール不要）。

### 成果物一覧（`dist/packages/` 出力）

| 成果物ファイル名 | 対象 OS / アーキテクチャ | 形式 | 主な用途 | 参考サイズ |
| --- | --- | --- | --- | --- |
| `MergeHtml-<ver>-win-x64.zip` | Windows 10 / 11 (x64) | ポータブル ZIP | 展開してすぐ実行（ダブルクリック起動・CLI 利用両対応） | 約 5〜6 MB |
| `MergeHtml-<ver>-macos-arm64.zip` | macOS (Apple Silicon) | ポータブル ZIP | Homebrew 不要の展開実行（Finder ダブルクリック／ターミナル両対応） | 約 13〜15 MB |
| `MergeHtml-<ver>-macos-x64.zip` | macOS (Intel) | ポータブル ZIP | Intel Mac 向け展開実行（`mac-zip` で `arm64` と合わせて生成） | 約 14〜15 MB |
| `SHA256SUMS.txt` | 共通 | テキスト（LF） | 配布ファイルの整合性検証用チェックサム一覧 | — |

---

## 2. ポータブル PHP ランタイム設計

### 2.1 Merge HTML の実行要件（最小構成）

`composer.json` および `mghstudio/composer.json` に基づく必須ランタイム要件は以下の通りです。

- **PHP バージョン**: PHP 8.3 以上
- **必須 PHP 拡張**: `dom`, `libxml`, `iconv`, `json`, `zlib`, `mbstring`, `ctype`（＋標準ソケット `stream_socket_server`）
  - `mghcore/mghsearch.php` で `mb_*` 関数を使用しているため `mbstring` は必須。一方 `fileinfo` は未使用のため除外し、Windows 版 ZIP サイズを削減している。
- **Composer 本番依存**: `mensbeam/html-parser`（`composer install --no-dev --optimize-autoloader`。依存の `mensbeam/intl` 等も純 PHP 実装のため `ext-intl` 不要）

### 2.2 プラットフォーム別 PHP 同梱・取得方式

| プラットフォーム | 同梱ランタイム方式 | 取得元・抽出仕様 |
| --- | --- | --- |
| **Windows (x64)** | **公式 PHP for Windows (NTS x64 ZIP)** から最小構成を抽出 | `https://windows.php.net/downloads/releases/releases.json`（フォールバック: `https://downloads.php.net/~windows/releases/releases.json`）から指定マイナー版（`8.3`）配下の `nts-*-x64` の URL と SHA-256 を動的取得。**`php.exe`・`php8.dll`（ローカル指定の TS 版アーカイブ時は `php8ts.dll` にも対応）・`ext/php_mbstring.dll` の最小 3 ファイルのみ**を抽出（不要な `icu*.dll` 等を除外）。 |
| **macOS (arm64 / x64)** | **[static-php-cli (SPC)](https://static-php.dev/)** の単一静的リンク PHP 8.3 バイナリ | `https://dl.static-php.dev/static-php-cli/common/` の一覧から `php-8.3.<patch>-cli-macos-<aarch64\|x86_64>.tar.gz` の**最大パッチ番号**を自動解決して取得。Homebrew や `.dylib` への外部依存なし。 |

> [!TIP]
> `mghtool serve` や `mghstudio` のリリースビルド（`ReleaseStore::buildRelease()`）は内部で **`PHP_BINARY`** を使って子プロセスを起動するため、ランチャーから同梱の `runtime/php/php(.exe)` 経由で起動するだけで、すべての子プロセスも自動的に同梱 PHP で動作します。

### 2.3 同梱 `php.ini` と子プロセスへの設定引き継ぎ

パッケージ内に専用の `runtime/php/php.ini` を同梱し、ランチャー側で環境変数 **`PHPRC`** と **`PHP_INI_SCAN_DIR`** を設定してから起動します。

- 子プロセス起動時は `PHP_BINARY` のみが渡されるため、親コマンドに `-c` を付けるだけでは子プロセスへ引き継がれません。
- ランチャーで `PHPRC=<展開先>/runtime/php`・`PHP_INI_SCAN_DIR=""` を設定することで、**親プロセスおよびすべての子プロセス（`mghtool release`・`mghtool serve` 等）が確実に同梱 `php.ini` を参照**し、ホスト PC の既存 PHP 環境と干渉しません。

```ini
; Merge HTML ポータブル実行用 php.ini
date.timezone = "Asia/Tokyo"
memory_limit = 256M
display_errors = Off
log_errors = On
default_charset = "UTF-8"
; Windows のみ必要拡張を有効化（php.exe 基準で ext/ を解決）
extension_dir = "ext"
extension = mbstring
```

---

## 3. 配布パッケージのディレクトリ構成とランチャー設計

### 3.1 Windows 向け構成（フラットレイアウト）

リポジトリと同一のフラット配置を採用することで、設定ファイル内の相対パス（`mghserver.json` の `siteDir: "../sites"`、`mghstudio.json` の `sitesDir: "../../sites"`、リリースコンフィグセットの既定 `outputDir: "../../../dist/<name>"`）を**書き換えなしでそのまま利用**できます。

```text
MergeHtml/
├─ MergeHtmlStudio.bat          # ダブルクリック用：mghstudio を起動し既定ブラウザーを開く
├─ MergeHtmlStudio-Stop.bat     # バックグラウンド起動中 mghstudio の停止用
├─ bin/
│  ├─ mghtool.bat               # CLI ラッパー（任意で PATH 追加可能）
│  └─ mghstudio.bat             # CLI ラッパー（任意で PATH 追加可能）
├─ runtime/
│  └─ php/
│     ├─ php.exe                # 同梱 PHP 8.3 本体
│     ├─ php8.dll               # PHP コア DLL
│     ├─ php.ini                # ポータブル専用設定
│     └─ ext/
│        └─ php_mbstring.dll    # 必須拡張のみ
├─ conf/
│  └─ mghserver.json            # ローカル確認用サーバー設定（siteDir: "../sites"）
├─ mghcore/
├─ mghserver/
├─ mghtool/
├─ mghstudio/                   # conf/mghstudio.json（sitesDir: "../../sites"）, conf/releases/ を内包
├─ vendor/                      # composer install --no-dev 生成物（本番依存のみ・OS 非依存 PHP）
├─ sites/
│  ├─ reference/                # 初期同梱サンプルサイト（runtime/・html/ は除外）
│  └─ tutorial/                 # 全 mgh タグ実動チュートリアルサイト（runtime/・html/ は除外）
├─ README.md                    # 利用ガイド（AI セットアップ用プロンプト記載）
├─ ai/
│  └─ AI_SETUP_GUIDE.md         # AI 自身がルール・スキル・カスタムエージェントを生成するための英語手順書
└─ licenses/                    # すべてのライセンス関連ファイルを集約
   ├─ LICENSE.txt               # Merge HTML 本体ライセンス（BSD 3-Clause）
   ├─ THIRD_PARTY_LICENSES.txt  # 外部ライセンス一覧＋PHP License 3.01 必須告知文
   ├─ PHP-LICENSE.txt           # PHP 8.3 ライセンス原本
   ├─ ace-LICENSE.txt           # Ace Editor ライセンス原本（BSD 3-Clause）
   └─ composer/                 # mensbeam/html-parser 等各 MIT ライセンス原本
```

#### Windows ラッパー規約（`bin/mghtool.bat` 等）

日本語やスペースを含むフォルダ配下に展開されても `cmd.exe` のコードページ差で文字化けしないよう、**すべての `.bat` ファイルは純 ASCII + CRLF のみ**で記述し、`for %%I` でパスを正規化します。

```bat
@echo off
setlocal
for %%I in ("%~dp0..") do set "MGH_INSTALL_DIR=%%~fI"
set "PHPRC=%MGH_INSTALL_DIR%\runtime\php"
set "PHP_INI_SCAN_DIR="
"%MGH_INSTALL_DIR%\runtime\php\php.exe" "%MGH_INSTALL_DIR%\mghtool\index.php" %*
exit /b %ERRORLEVEL%
```

### 3.2 macOS 向け構成（フラットレイアウト）

```text
MergeHtml/
├─ MergeHtmlStudio.command      # Finder ダブルクリックで起動（先頭で cd "$(dirname "$0")"、0755）
├─ MergeHtmlStudio-Stop.command # Finder ダブルクリックでサーバー停止（0755）
├─ bin/
│  ├─ mghtool                   # CLI ラッパー（#!/usr/bin/env bash、0755）
│  └─ mghstudio                 # CLI ラッパー（#!/usr/bin/env bash、0755）
├─ runtime/
│  └─ php/
│     ├─ php                    # static-php-cli 静的ビルド PHP 8.3（arm64 / x64、0755）
│     └─ php.ini
├─ conf/
├─ mghcore/
├─ mghserver/
├─ mghtool/
├─ mghstudio/
├─ vendor/
├─ sites/
│  ├─ reference/
│  └─ tutorial/
├─ README.md
├─ README-macOS.txt             # 初回起動時の Gatekeeper 解除手順などを記載
├─ ai/
│  └─ AI_SETUP_GUIDE.md
└─ licenses/
   ├─ LICENSE.txt
   ├─ THIRD_PARTY_LICENSES.txt
   ├─ PHP-LICENSE.txt
   ├─ ace-LICENSE.txt
   ├─ static-php-cli-LICENSE.txt
   └─ composer/
```

> [!IMPORTANT]
>
> - Windows 上から macOS 向け ZIP を生成する際、標準の `Compress-Archive` では Unix の実行権限（`+x`）が失われます。専用の `build/pack-zip.php`（Central Directory の `verMade = 0x0314`・`extAttr = 0100755 << 16` を設定）を使い、**`MergeHtmlStudio*.command`・`bin/mghtool`・`bin/mghstudio`・`runtime/php/php` に確実に `0755` 権限ビットを付与**します（`.command`・`.sh` 拡張子も自動で `0755` 付与）。
> - `build/pack-zip.php` およびステージングコピーでは、`.` 始まりのファイル・フォルダ（`mghserver/public/.htaccess` 等）を一律除外せず、`.git`・`.DS_Store`・`Thumbs.db`・`__pycache__`・`*.pyc` およびシンボリックリンクのみを個別除外します。

### 3.3 `mghtool release`・`mghstudio` との整合設計

- `mghtool/release.php` は `mghcore/`・`mghserver/`・`vendor/`・対象サイトの `sites/<site>/` のみをコピーするため、同梱の `runtime/php/` や `ai/`（`AI_SETUP_GUIDE.md`）が本番公開パッケージに混入することはありません。
- `vendor/` は純粋な PHP コードのみで構成されるため、Windows / macOS ポータブル版から生成した公開パッケージをそのまま Linux 本番サーバーへアップロードして稼働できます。
- **AI 操作との両立**: `mghstudio/conf/mghstudio.json` の `"openBrowser"` は **`false` のまま維持**し、人間がダブルクリック起動する `MergeHtmlStudio.bat` / `MergeHtmlStudio.command` のみに `--open` 引数を付与します。
- `mghstudio/src/SiteStore.php` の `SYSTEM_DIR_NAMES` に `'bin'`・`'runtime'`・`'licenses'`・`'ai'` を登録し、予約フォルダ名と同名のサイト誤作成を防止しています。

---

## 4. AI エージェント向けセットアップ手順書の同梱設計

各 AI ツール固有の設定ファイル（`AGENTS.md`・`CLAUDE.md`・`.github/copilot-instructions.md`・各スキルフォルダ等）を事前同梱すると設定の重複・競合が発生するため、リリース ZIP には **AI 自身が自分の環境に合わせてカスタムエージェント・スキル・ルールを作成するための単一の英語手順書（`ai/AI_SETUP_GUIDE.md`）のみ** を同梱します。

> [!IMPORTANT]
> **記述言語ポリシー（英語で記述）**: `build/ai/AI_SETUP_GUIDE.md` は、トークン効率と全クラウド AI モデルでの解釈精度を最大化するため**英語（English、UTF-8 BOM なし、LF）**で作成しています（利用者への応答言語はユーザーの入力言語に合わせる旨を明記）。

### 4.1 `build/ai/` による原本一元管理

```text
build/ai/
└─ AI_SETUP_GUIDE.md            # AI が自身でルール・スキル・カスタムエージェントを作成するための統合手順書
```

手順書には、プロジェクト概要・編集境界・必須ルール・各操作領域（`mghstudio`・`mghserver`・`mghtool`・サイト構築・設定管理）のワークフロー・技術リファレンス（`mgh:` タグ、`mghtable.json`、4 種設定 JSON スキーマ）を集約しており、具体的なファイル構成や分割粒度は作成側の AI に委ねます。

### 4.2 プレースホルダー展開と配置

- `build/build-all.ps1` / `build/build-all.sh` がプラットフォーム別にコマンドプレースホルダーを自動置換し、`<stageDir>/ai/AI_SETUP_GUIDE.md` のみを配置します：
  - `{{MGHTOOL_CMD}}`: Windows `.\bin\mghtool.bat` / macOS `./bin/mghtool`
  - `{{MGHSTUDIO_CMD}}`: Windows `.\bin\mghstudio.bat` / macOS `./bin/mghstudio`
  - `{{PHP_CMD}}`: Windows `.\runtime\php\php.exe` / macOS `./runtime/php/php`
- 置換後に `/\{\{[A-Z0-9_]+\}\}/` が残存していないかを自動検証し、未置換があればエラー終了するフェイルセーフを備えています。
- 利用者は `README.md` に記載されたプロンプトをお使いの AI に入力するだけで、その AI ツール固有の形式でカスタムエージェント・スキル・ルールを自動生成できます。

---

## 5. 一括ビルドパイプライン設計

### 5.1 ビルド関連ファイルの配置

```text
build/
├─ build-all.ps1                # Windows 用 一括ビルドスクリプト（PowerShell 5.1 / 7+ 対応）
├─ build-all.sh                 # macOS / Linux 用 一括ビルドスクリプト（bash）
├─ generate-licenses.php        # LICENSE・composer.lock・vendor・同梱 PHP から licenses/ を自動生成
├─ pack-zip.php                 # OS 非依存の ZIP 作成ヘルパー（macOS 向け +x 権限ビット付与対応）
├─ ai/                          # AI エージェント向け原本（英語）
├─ templates/
│  ├─ php-win.ini
│  ├─ php-mac.ini
│  ├─ README-macOS.txt
│  ├─ win/                      # MergeHtmlStudio*.bat, mghtool.bat, mghstudio.bat（純 ASCII + CRLF）
│  └─ mac/                      # MergeHtmlStudio*.command, mghtool, mghstudio（LF）
├─ staging/                     # ビルド一時作業ディレクトリ（.gitignore 対象）
└─ runtime-cache/               # ダウンロードした PHP ランタイムのキャッシュ（.gitignore 対象）
```

> [!NOTE]
> `.gitignore` では `/build/runtime-cache/` と `/build/staging/` のみを除外し、ビルドスクリプトや `build/ai/`・`build/templates/` は Git 管理対象としています。

### 5.2 パイプラインフロー

```mermaid
flowchart TD
    START["build-all.ps1 / build-all.sh 起動<br/>(Version / Target: all|win-zip|mac-zip|mac-arm64|mac-x64)"]
    VER["1. バージョン解決<br/>(mghcore/config.php の MGH_SYSTEM_VER)"]
    STAGE["2. 共通アプリステージング作成 + 本番依存整備<br/>(build/staging/common/ 内で composer install --no-dev)<br/>※ホワイトリストコピー / tests・runtime・html・.git・__pycache__ 等を除外"]
    FETCH["3. PHP 8.3 ランタイム取得＆SHA-256 検証<br/>(runtime-cache/ にキャッシュ再利用)"]

    WIN_S["4a. Windows ステージング組立<br/>(公式 PHP 3 ファイル抽出 + .bat + php.ini + AI_SETUP_GUIDE + generate-licenses)"]
    MAC_S["4b. macOS ステージング組立<br/>(SPC 静的 PHP arm64/x64 + .command/bin + php.ini + AI_SETUP_GUIDE + generate-licenses)"]

    WIN_Z["5a. Windows ポータブル ZIP 生成<br/>(MergeHtml-<ver>-win-x64.zip)"]
    MAC_Z["5b. macOS ポータブル ZIP 生成<br/>(pack-zip.php で 0755 権限付与 -> macos-arm64.zip / macos-x64.zip)"]

    SUM["6. SHA256SUMS.txt 生成＆サマリー表示"]

    START --> VER --> STAGE --> FETCH
    FETCH --> WIN_S
    FETCH --> MAC_S
    WIN_S --> WIN_Z
    MAC_S --> MAC_Z
    WIN_Z --> SUM
    MAC_Z --> SUM
```

### 5.3 実行コマンドと主なオプション

```powershell
# Windows で全ターゲット（win-x64 / macos-arm64 / macos-x64）を一括ビルド
.\build\build-all.ps1 -CleanStaging

# バージョン・ターゲット指定
.\build\build-all.ps1 -Version 2.0.0 -Target win-zip
.\build\build-all.ps1 -Version 2.0.0 -Target mac-zip
```

```sh
# macOS / Linux で全ターゲットを一括ビルド
./build/build-all.sh --version 2.0.0 --target all --clean-staging
```

| PowerShell (`build-all.ps1`) | bash (`build-all.sh`) | 役割・既定値 |
| --- | --- | --- |
| `-Version <ver>` | `--version <ver>` | 配布バージョン（省略時は `mghcore/config.php` の `MGH_SYSTEM_VER`）。 |
| `-Target <target>` | `--target <target>` | ビルド対象（`all` / `win-zip` / `mac-zip` / `mac-arm64` / `mac-x64`、既定 `all`）。 |
| `-OutputDir <dir>` | `--output-dir <dir>` | ZIP・`SHA256SUMS.txt` 出力先（既定 `dist/packages`）。 |
| `-PhpMinor <ver>` | `--php-minor <ver>` | 取得する PHP マイナーバージョン（既定 `8.3`）。 |
| `-CleanStaging` | `--clean-staging` | ビルド前に `build/staging/` を削除して再作成。 |
| `-SkipComposer` | `--skip-composer` | ステージング内の `composer install --no-dev` を省略（既存 `vendor/` をコピー）。 |
| `-WinPhpZip <path>` | `--win-php-zip <path>` | オフライン用：ローカルの Windows PHP ZIP を指定。 |
| `-MacArm64PhpTar <path>` | `--mac-arm64-php-tar <path>` | オフライン用：ローカルの macOS arm64 SPC tar.gz を指定。 |
| `-MacX64PhpTar <path>` | `--mac-x64-php-tar <path>` | オフライン用：ローカルの macOS x64 SPC tar.gz を指定。 |
| `-MacArm64Url <url>` / `-MacX64Url <url>` | `--mac-arm64-url <url>` / `--mac-x64-url <url>` | macOS SPC アーカイブの取得 URL を上書き指定。 |
| `-MacArm64Sha256 <hash>` / `-MacX64Sha256 <hash>` | `--mac-arm64-sha256 <hash>` / `--mac-x64-sha256 <hash>` | macOS SPC アーカイブの SHA-256 検証値を指定。 |
| — | `-h` / `--help` | ヘルプを表示（`build-all.sh` のみ）。 |

### 5.4 ビルドスクリプト実装上の技術的ポイント

- **開発環境の `vendor/` を保護**: リポジトリ直下で `composer install --no-dev` を実行すると開発用 dev 依存が消えるため、`build/staging/common/` に `composer.json` / `composer.lock` を一時コピーしてステージング内のみで `--no-dev --optimize-autoloader` を実行し、完了後に `composer.*` を削除します。
- **Windows PowerShell 非対話実行（CI・サブプロセス）対策**:
  - `build-all.ps1` 先頭で `$ProgressPreference = 'SilentlyContinue'` を設定し、ZIP 展開は `Expand-Archive` ではなく `[System.IO.Compression.ZipFile]::ExtractToDirectory()` を直接使用することで、`Write-Progress` による非対話コンソールエラー（Win32 `0x5`）を防止しつつダウンロードも高速化しています。
  - 外部コマンド実行ヘルパー `Invoke-NativeChecked` 内で標準出力を `Out-Host` へ流すことで、関数の戻り値パイプラインへのログ行混入を防止しています。

---

## 6. ライセンス条項対応・セキュリティ・運用上の注意点

### 6.1 外部ライセンス同梱仕様（`build/generate-licenses.php`）

| 対象コンポーネント | ライセンス | 必須対応 | パッケージ内の配置 |
| --- | --- | --- | --- |
| **Merge HTML 本体** | **BSD 3-Clause**（`LICENSE`） | 本体の著作権・ライセンス表記を同梱 | `licenses/LICENSE.txt` |
| **PHP 8.3 ランタイム本体**（Windows 公式 / macOS SPC） | **PHP License 3.01** | ① ライセンス本文または告知文＋全文 URL の同梱（Windows 版は公式 ZIP 内 `license.txt` 原本を同梱、macOS SPC 版はフォールバック告知文＋公式 URL を出力）<br/>② 必須告知文 `"This product includes PHP software, freely available from <http://www.php.net/software/>"` の記載<br/>③ 製品名に "PHP" を冠さない（Merge HTML は適合） | `licenses/THIRD_PARTY_LICENSES.txt`<br/>`licenses/PHP-LICENSE.txt` |
| **Composer 本番依存**（`mensbeam/html-parser`, `mensbeam/intl`, `mensbeam/mimesniff`, `psr/http-message`） | **MIT License** | 各パッケージの著作権表示・許可表示（`LICENSE` 原本）を `vendor/` から自動収集 | `licenses/THIRD_PARTY_LICENSES.txt`<br/>`licenses/composer/<vendor>-<pkg>-LICENSE.txt` |
| **Ace Editor**（`mghstudio/public/vendor/ace/`、Ajax.org B.V.） | **BSD 3-Clause** | 著作権表示・条件・免責条項の原本（`mghstudio/public/vendor/ace/LICENSE`）を自動収集 | `licenses/THIRD_PARTY_LICENSES.txt`<br/>`licenses/ace-LICENSE.txt` |
| **macOS 静的ビルド関連**（`static-php-cli` および同梱 C ライブラリ） | **MIT / BSD / zlib 系** | SPC および静的リンク C ライブラリの表記を同梱 | `licenses/THIRD_PARTY_LICENSES.txt`<br/>`licenses/static-php-cli-LICENSE.txt` |

### 6.2 運用上の注意点

1. **Windows の Visual C++ ランタイム（VC++ Redistributable）**: PHP 8.3（VS16 ビルド）の実行には `vcruntime140.dll` 等が必要。未導入 PC で起動エラーが出る場合は Microsoft 公式 Visual C++ 再頒布可能パッケージ（x64）を導入する。
2. **macOS Gatekeeper 警告**: コード署名・Notarization なしの ZIP は初回実行時に Gatekeeper 確認が出るため、`README-macOS.txt` に解除手順（`xattr -dr com.apple.quarantine ./MergeHtml` または右クリック「開く」）を記載している。
3. **Git 運用上の注意**: 回帰テスト実行時に一時更新される `sites/*/runtime/data/*` はコミットに含めないこと。
4. **GitHub Actions 自動リリース（将来拡張）**: `build/build-all.ps1` と `build/build-all.sh` をタグプッシュ（`v*`）ワークフローから呼ぶだけで、Windows / macOS 向け ZIP と `SHA256SUMS.txt` を自動リリースできる。

---

## 7. 検証基準

| 検証項目 | 検証内容 |
| --- | --- |
| **Windows PHP 未導入環境検証** | ホスト側 `PATH` から PHP を完全除外し、スペースを含むパスへ展開した `MergeHtml-<ver>-win-x64.zip` にて、`mghtool.bat`（`version`・`check -gcr`・`merge -a -f`・`release -f`）、同梱 `php.exe -m`（必須 7 拡張確認）、`mghstudio.bat`（`serve` → `GET /` & `/api/site` HTTP 200 → `stop`）、`release` 出力への `runtime/`・`ai/` 非混入を確認する |
| **AI セットアップ手順書検証** | `ai/AI_SETUP_GUIDE.md` 単一ファイルの存在・UTF-8 BOM なし・LF 統一・OS 別コマンドプレースホルダー置換（`{{MGHTOOL_CMD}}`・`{{MGHSTUDIO_CMD}}`・`{{PHP_CMD}}`）・未置換プレースホルダーゼロ、および旧形式ファイル（`AGENTS.md`・`CLAUDE.md`・`.agents/`・`.claude/`・`.github/`）が混入していないことを確認する |
| **macOS ZIP 構造・権限検証** | `MergeHtml-<ver>-macos-arm64.zip` / `x64.zip` ともに、`MergeHtmlStudio*.command`・`bin/mghtool`・`bin/mghstudio`・`runtime/php/php` への Unix 実行権限ビット（`0755`）付与、および `runtime/php/php` の Mach-O バイナリヘッダ・`static-php-cli-LICENSE.txt`・`README-macOS.txt` の同梱を確認する |
| **既存回帰テスト** | `php tests/run.php` および `php mghstudio/tests/run.php` の全件パスを確認する |
