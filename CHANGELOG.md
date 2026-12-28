# Changelog

Merge HTML の主な変更履歴です。バージョン番号は [セマンティックバージョニング](https://semver.org/lang/ja/) に従います。

## [2.1.0] - 2026-12-28

### Added
- **mghcore / mghserver / mghtool / mghstudio**：レスポンシブ対応（`pc` / `tablet` / `mobile` デバイス自動判定・テンプレート／本文上書き・`responsive` ブレイクポイント設定・各種 `mgh:` タグのデバイス別属性・`mghtool merge --device`）を追加
- **mghcore**：`MENU type="bar"` のハンバーガーバー中央タイトルを指定できる `hamburger_title` 属性を追加
- **mghcore / mghstudio**：設定ファイルスキーマ `configVer: "2.1.0"` を導入（旧 `"2.0.0"` の後方互換読み込みおよび `mghstudio` での `2.0.0` → `2.1.0` 変換機能をサポート）
- **mghtool / mghstudio**：リリースコンフィグセットに静的 HTML 出力モード（`release.type: "static"`）を追加し、サイトごとの出力範囲（全ページ／グループ／単一ページ）指定に対応
- **mghstudio**：PC / Tablet / Mobile のレスポンシブプレビュー機能、およびコンテンツ詳細・ページ編集フォーム・診断チェック・ファイル参照スキャンの `templateTablet` / `templateMobile` 対応を追加
- **sites/tutorial**：2.1.0 のレスポンシブ機能を解説・実演する **Lesson 9（レスポンシブ対応）** を追加

### Changed
- **mghcore**：モバイル／タブレットのハンバーガーメニューを、左側にトップボタンを残したバー形状＋右端からのサイドドロワー UI（背面スクロール抑止・`Esc`／背景クリック対応）に刷新し、検索ボックスのボタン文字折り返しを防止
- **sites/reference / sites/tutorial**：PC 用テンプレートをそのまま維持しつつタブレット／モバイル専用テンプレート（`templateTablet` / `templateMobile`）を分離し、設定・管理テーブル・コンテンツを 2.1.0 仕様へ更新

### Fixed
- **mghcore**：`url(...)` パス変換の正規表現に単語境界を追加し、JavaScript 内の `URL.createObjectURL(...)` などが誤変換されないよう修正

## [2.0.2] - 2026-12-17

### Added
- **mghcore / mghtool / mghstudio**：複数サイトを登録したリリースコンフィグおよび `mghserver.json` で、同一ホストにつき最大 1 つの既定サイト（`sites[].default: true`、なしも選択可）を指定し、`server.origin` のルート（`/`）アクセス時にそのサイトの `/<endpoint>/top` へ `302` リダイレクトする機能を追加

## [2.0.1] - 2026-12-17

### Fixed
- **mghstudio**：ファイル参照スキャン時に空の属性値や空の `url(...)` が含まれる場合の処理を修正

### Changed
- **mghstudio**：ソースエディタの検索一致箇所・選択範囲のハイライト表示を見やすい青系配色に調整

## [2.0.0] - 2026-12-12

### Added
- **PHP 8.3 ベースのハイブリッドサイトビルダー（`mghcore` / `mghserver` / `mghtool` / `mghstudio`）** を公開
- **ローカル GUI ツール `mghstudio`**：サイト切替・階層ツリー・プレビュー／ソース編集・設定管理・リリース管理・自動リフレッシュに対応
- **設定ファイル分離アーキテクチャ（`configVer: "2.0.0"`）**：`mghserver.json`・`mghstudio.json`・`mghsite.json`・リリースコンフィグセットに分離
- **1 フォルダ完結リリースビルド（`mghtool release`）**：Apache / Nginx 環境へそのままアップロード可能な公開パッケージを生成
- **ポータブル ZIP 配布パッケージ**：PHP 8.3 ランタイム同梱の Windows (`win-x64`) / macOS (`macos-arm64`, `macos-x64`) 向け一括ビルドパイプラインと `SHA256SUMS.txt` 生成
- **AI エージェント連携ガイド（`ai/AI_SETUP_GUIDE.md`）**：各種 AI コーディングツール向けのルール・スキル自動生成手順書をポータブル ZIP に同梱
- **同梱サンプルサイト**：`sites/reference/` および全 `mgh` タグ実動の `sites/tutorial/`

### Changed
- `mghtable.json` の `option` フィールドをブール値オブジェクト形式（`menuDropdown`・`menuBarPages`・`groupMenuPages`・`hideInMenu`）に刷新
- `README.md` を初心者向けのクイックスタート中心の構成に刷新し、詳細手順を `doc/user-guide.ja.md` へ分離
