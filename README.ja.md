# <img src="mghcore/assets/logo.svg" alt="Merge HTML" width="36" align="absmiddle"> Merge HTML

[![Release](https://img.shields.io/github/v/release/SaltPoint-10n/MergeHtml)](https://github.com/SaltPoint-10n/MergeHtml/releases/latest)
[![License](https://img.shields.io/github/license/SaltPoint-10n/MergeHtml)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![English](https://img.shields.io/badge/lang-English-blue.svg)](README.md)
[![日本語](https://img.shields.io/badge/lang-日本語-red.svg)](README.ja.md)

[English](README.md) | **日本語**

**HTML テンプレートと本文を組み合わせてサイトを作る、GUI・CLI 両対応の静的／動的ハイブリッドサイトビルダーです。**

ページ構成と多言語・複数コンテンツパターンを JSON（`mghtable.json`）で管理し、同じ素材からローカル GUI（`mghstudio`）での確認・編集、Web サーバー（`mghserver`）での動的配信、CLI（`mghtool`）での静的 HTML 出力や 1 フォルダ完結の本番パッケージ生成までを一貫して行えます。

<p align="center">
  <img src="doc/images/mghstudio-layout.ja.svg" alt="Merge HTML Studio 画面構成" width="760">
</p>

## 主な特徴

- **PHP インストール不要ですぐ動く**：Windows / macOS 向けに PHP 8.3 ランタイムを同梱した **ポータブル ZIP** を配布。展開してダブルクリックするだけですぐに使い始められます。
- **GUI と CLI の両対応**：ブラウザ上でサイト階層・プレビュー・ソース編集・設定管理・リリース作成ができる `mghstudio` と、自動化や静的出力に使える `mghtool` を標準同梱。
- **静的 HTML 出力にも動的配信にも対応**：メニュー、パンくず、前後ページリンク、サイト内検索、言語／パターン切替セレクタ、ステートフルフォーム、アクセスカウンタ、ランキング、バナーを `<!-- mgh:... -->` タグでシンプルに記述できます。
- **AI エージェント連携に対応**：ポータブル ZIP には `ai/AI_SETUP_GUIDE.md` を同梱。お使いの AI コーディングツールから自然言語でサイト構築や設定編集を行えます。

---

## クイックスタート（ポータブル ZIP 版・おすすめ）

PHP が入っていない PC でも、配布 ZIP を展開するだけで `mghstudio`・`mghtool`・`mghserver` と同梱サンプルサイト（`sites/reference/`・`sites/tutorial/`）をすぐに試せます。

### 1. ダウンロード

**[GitHub Releases（最新版）](https://github.com/SaltPoint-10n/MergeHtml/releases/latest)** からお使いの OS に合った ZIP をダウンロードします。

| OS / 環境 | ダウンロードファイル |
| --- | --- |
| Windows 10 / 11 (64-bit) | `MergeHtml-<ver>-win-x64.zip` |
| macOS (Apple Silicon / M1〜M4) | `MergeHtml-<ver>-macos-arm64.zip` |
| macOS (Intel) | `MergeHtml-<ver>-macos-x64.zip` |

> ファイルの整合性を検証したい場合は、同じリリースに添付されている `SHA256SUMS.txt` をご利用ください。

### 2. 展開して起動

#### Windows

1. ダウンロードした ZIP を任意のフォルダに展開します。
2. `MergeHtmlStudio.bat` をダブルクリックすると、`mghstudio` が起動して既定ブラウザが開きます。
3. 終了するときは `MergeHtmlStudio-Stop.bat` を実行します。

- CLI は展開先フォルダで `.\bin\mghtool.bat`・`.\bin\mghstudio.bat` を使用します（PC 本体の PHP は不要です）。
- `vcruntime140.dll` 不足のエラーが出る場合は、Microsoft 公式の [Visual C++ 再頒布可能パッケージ（x64）](https://learn.microsoft.com/ja-jp/cpp/windows/latest-supported-vc-redist) をインストールしてください。

#### macOS

1. ダウンロードした ZIP を任意のフォルダに展開します。
2. `MergeHtmlStudio.command` を開くと、`mghstudio` が起動して既定ブラウザが開きます。
3. 終了するときは `MergeHtmlStudio-Stop.command` を実行します。

- 初回起動時に Gatekeeper の警告が表示される場合は、同梱の `README-macOS.txt` に従いターミナルで `xattr -dr com.apple.quarantine ./MergeHtml` を実行するか、右クリック →「開く」で起動してください。
- CLI は `./bin/mghtool`・`./bin/mghstudio` を使用します。

---

## AI エージェント連携

ポータブル ZIP には、各 AI ツール固有の設定ファイルの競合を避けるため、AI 自身が環境に合わせたルール・スキル・カスタムエージェントを生成するための手順書 **`ai/AI_SETUP_GUIDE.md`** を同梱しています。

展開した `MergeHtml/` フォルダをお使いの AI コーディングツール（Claude Code・GitHub Copilot・Antigravity・Cursor・Codex・Windsurf 等）で開き、次のプロンプトを入力してください。

```text
ai/AI_SETUP_GUIDE.md を読み込み、あなたが動作している AI ツールの規約に合わせて、Merge HTML（mghstudio・mghserver・mghtool・サイト制作・設定管理）を操作するためのカスタムエージェント、スキル、およびプロジェクトルールを作成してください。
```

設定後は、自然言語で `mghstudio` の起動、ページ追加、新規サイト作成、設定編集、リリースパッケージ生成などを AI に依頼できます。

---

## 開発者・PHP 8.3 環境での利用

リポジトリを直接クローンして開発・実行する場合は、PHP 8.3 以上（`dom` / `iconv` / `mbstring` 拡張有効）と [Composer](https://getcomposer.org/) が必要です。

```sh
git clone https://github.com/SaltPoint-10n/MergeHtml.git
cd MergeHtml
composer install --no-dev
php mghtool/index.php version
```

### よく使うコマンド

```sh
# GUI ツール（mghstudio）を起動してブラウザを開く
php mghstudio/index.php serve --open

# 新規サイトのひな形を作成
php mghstudio/index.php init sites/my-site

# 管理テーブルと参照ファイルの整合性をチェック
php mghtool/index.php check -gcr --site=./sites/reference --lang=ja

# 静的 HTML を全ページ出力
php mghtool/index.php merge -a --site=./sites/reference --output=./html

# ローカル Web サーバー（mghserver）でプレビュー
php mghtool/index.php serve --site=./sites/reference --port=5000

# 回帰テストの実行
php tests/run.php
php mghstudio/tests/run.php
```

### ポータブル ZIP のビルド

```powershell
# Windows PowerShell（全ターゲット一括ビルド -> dist/packages/）
.\build\build-all.ps1 -CleanStaging
```

```sh
# macOS / Linux
./build/build-all.sh --target all --clean-staging
```

### リポジトリ開発向けの AI アシスタント設定

各 AI ツール固有の設定ファイル（`AGENTS.md`・`CLAUDE.md`・`.agents/`・`.claude/`・`.github/copilot-instructions.md` 等）の競合や重複を避けるため、このリポジトリではツール固有の AI 設定ファイルを Git 管理対象外としています。代わりに、開発者向けの単一手順書 **[`AI_DEV_SETUP_GUIDE.md`](AI_DEV_SETUP_GUIDE.md)** を提供しています。

クローンしたリポジトリをお使いの AI コーディングツールで開き、次のプロンプトを入力して自分の環境に合わせたルール・スキル・カスタムエージェントを生成してください（生成された設定ファイルは `.gitignore` により除外されます）。

```text
AI_DEV_SETUP_GUIDE.md を読み込み、あなたが動作している AI ツールの規約に合わせて、Merge HTML の開発・テスト・運用を行うためのカスタムエージェント、スキル、およびプロジェクトルールを作成してください。
```

---

## ドキュメント

詳しい使い方や各仕様については、以下のドキュメントを参照してください（ポータブル ZIP 展開環境から閲覧する場合は [GitHub リポジトリの `doc/`](https://github.com/SaltPoint-10n/MergeHtml/tree/main/doc) をご覧ください）。

| ドキュメント | 内容 |
| --- | --- |
| [利用ガイド](doc/user-guide.ja.md) | 設定ファイル、管理テーブル、1 ページ作成手順、`mgh` タグ、CLI・GUI、公開手順の詳細 |
| [設定ファイル仕様書](doc/config-spec.ja.md) | `mghserver.json`・`mghstudio.json`・`mghsite.json`・リリースコンフィグセットのキー仕様 |
| [管理テーブル仕様書](doc/table-spec.ja.md) | `mghtable.json` のグループ・ページ定義とバリデーション仕様 |
| [プログラム仕様書](doc/program-spec.ja.md) | アーキテクチャ、`mghcore` / `mghserver` / `mghtool` / `mghstudio` の詳細仕様 |
| [ポータブル配布パッケージ設計書](doc/installer-spec.ja.md) | 同梱 PHP ランタイム、ディレクトリ構成、ZIP ビルドパイプライン仕様 |
| [変更履歴（CHANGELOG）](CHANGELOG.md) | バージョンごとの主な変更点 |

---

## ライセンス

[BSD 3-Clause License](LICENSE) の下で公開されています。
