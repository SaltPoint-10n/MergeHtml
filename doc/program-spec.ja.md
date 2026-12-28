# Merge HTML プログラム仕様書 (program-spec)

## 1. アプリの概要

Merge HTML は、管理テーブルで選択したテンプレートに HTML 本文を組み込み、サイトのページを生成するアプリです。ページとメニューの階層は UTF-8 の JSON で定義し、本文・画像・CSS と、カウンタなどの状態はファイルで管理します。

閲覧者には `mghserver` がリクエストごとにページを返します。運用者は `mghtool` で設定を点検し、同じ素材から静的 HTML を生成できます。両方の処理が `mghcore` のテンプレート展開を使用します。

この仕様書は PHP 版の実装を対象とします。操作例は [利用ガイド](../README.md)、設定ファイル・管理テーブルの各キー仕様は [config-spec.ja.md](config-spec.ja.md)・[table-spec.ja.md](table-spec.ja.md) を参照してください。

## 2. システム概要と関連図

| 項目 | 仕様 |
| --- | --- |
| 実行環境 | PHP 8.3 以上。Web は DOM 拡張と Composer で導入する HTML5 パーサーを使用する。CLI は iconv 拡張を使用する。`mghstudio` は PHP 8.3 標準のソケット・zlib 拡張のみで動作する。 |
| Web の入口 | `mghserver/public/index.php`。`run()` が設定を読み込み、リクエストを処理する。開発時は PHP の開発サーバー、本番では PHP-FPM などから呼び出す。 |
| CLI の入口 | リポジトリ直下から `php mghtool/index.php` を実行する。`cli($argv)` が設定を読み込む。 |
| ローカル GUI の入口 | 既存機能と分離した独立パッケージ `mghstudio/` を同梱し、リポジトリ直下から `php mghstudio/index.php serve` で起動する。詳細は [第 8 章](#8-ローカル-gui-機能mghstudio) を参照。 |
| 素材・状態の配置 | サイトごとの設定（`conf/`）と素材（`contents/`・`template/`）・状態（`runtime/`）をサイトパッケージフォルダ（同梱は `sites/reference/`・`sites/tutorial/`）にまとめる。Web の直接配信には `site.webAssetRoot` を指定できる。 |

```mermaid
flowchart TB
    V["サイト閲覧者"]
    U["サイト運用者"]
    subgraph APP["Merge HTML の PHP モジュール"]
        W["mghserver<br/>HTTP (公開・読取専用)"]
        C["mghtool<br/>設定チェック・静的出力"]
        CFG["mghcore.config<br/>設定の読み込み"]
        M["mghcore<br/>HTML 生成と状態管理"]
    end
    subgraph PKGCONF["サーバー設定 (conf/)"]
        PC["mghserver.json<br/>(単体完結: origin・siteDir・log・lock)"]
    end
    subgraph STUDIO["独立ローカル GUI パッケージ (本番除外)"]
        G["mghstudio<br/>確認・編集・リリース管理 GUI<br/>conf/mghstudio.json・conf/releases/*.json"]
    end
    subgraph SITE["サイトパッケージ (sites/<site>/)"]
        J["conf/<br/>mghsite.json・mghtable.json"]
        H["contents/・template/<br/>テンプレート・本文・素材"]
        S["runtime/<br/>カウンタ・アクセスログ・集計・バナー"]
        O["html/<br/>生成 HTML・収集した素材"]
    end
    P["webAssetRoot<br/>公開素材"]
    V -->|HTTP リクエスト| W
    W -->|HTML・CSS・素材| V
    U -->|コマンドと確認入力| C
    U -->|ブラウザー / VS Code Simple Browser| G
    W -->|アプリ初期化| CFG
    C -->|コマンド起動| CFG
    G -->|読取専用描画・検証| M
    G -->|確認・編集・監視| PC
    G -->|確認・編集・監視| J
    G -->|確認・編集・監視| H
    CFG -->|レイヤー合成読込| PC
    CFG -->|レイヤー合成読込| J
    W -->|ページ生成| M
    C -->|ページ生成| M
    W -->|CSS・静的素材を読む| P
    M -->|テンプレート・本文を読む| H
    M -->|Web GET はカウンタ・バナー・ログ・順位表を更新/参照| S
    M -->|状態更新が有効ならログ等を保存| S
    C -->|素材を収集| H
    C -->|ファイルを書き出す| O
```

Web ではリクエストごとに `loadConfig()` で設定と管理テーブルを読み込み、正規ページの `GET` リクエストかつ `mghsite.json` の `site.writeState` が `true`（既定値）の場合に状態更新有効（`writeState: true`、`address: REMOTE_ADDR`）の `MergeContext` を生成する（`site.writeState: false`・`HEAD`・`/search`・未登録ページは `writeState: false`）。CLI は同じ実行内で設定を共有し、出力ページごとに別の `MergeContext` を作る。現在ページと本文のキャッシュはコンテキスト単位で持つ。

## 3. 設定とデータ

### 3.1 設定の読み込み（基本 3 種類＋リリースコンフィグセット・`configVer` 検証）

設定は目的に応じて以下の基本 3 種類＋公開先別のリリースコンフィグセットに分離する（`conf/mghsystem.json`・`conf/mghtool.json` は廃止）。すべての設定 JSON は `"configVer": "2.1.0"`（PHP 定数 `MGH_CONFIG_VER`）を推奨・既定とし、後方互換として旧 `"2.0.0"`（`MGH_COMPAT_CONFIG_VERS`）もそのまま受け付ける。サポート外バージョンまたは未記載の場合はサポート外バージョンエラーを送出する。システムバージョンは `MGH_SYSTEM_VER = '2.1.0'` 定数として `mghcore/config.php` に定義する。

| 種別 | 配置場所 | 上書き指定 | 主な設定内容 |
| --- | --- | --- | --- |
| 公開サーバー（`mghserver`） | `conf/mghserver.json`（ローカル用）<br/>`<MGH_HOME>/conf/mghserver.json`（公開用） | `MGH_SERVER_CONFIG` / `MGH_HOME` / `MGH_SITE_DIR` / `MGH_SERVER_ORIGIN` | 単体完結のサーバー設定（`server.origin`・`server.siteDir`・`server.dataDir`・`server.upperLevelAccess`・`log`・`lock`、拡張形式で `sites` 配列） |
| ローカル GUI（`mghstudio`） | `mghstudio/conf/mghstudio.json` | CLI オプション（`--port`・`--open` 等） | 内蔵サーバー（`server`）・監視（`watch`）・ワークスペース（`workspace.sitesDir`・`upperLevelAccess`）・専用 `log`・`lock` |
| サイト固有 | `sites/<site>/conf/mghsite.json` | `MGH_SITE_CONFIG` / `MGH_SITE_DIR` / `MGH_CONFIG` | ホスト・ポートを持たない 7 カテゴリ階層設定（`site`〔`templateTablet`・`templateMobile` 含む〕・`responsive`〔v2.1.0 追加〕・`pathConvert`・`replaceWord`・`counter`・`banner`・`accessReport`） |
| リリースコンフィグセット | `mghstudio/conf/releases/<name>.json` | `mghtool release --config=<path>` | 公開先別設定（`release`・`server`・`sites`・`log`・`lock`） |

1. `loadConfig()` はサーバー設定（`conf/mghserver.json` または `selectServerSite()` の解決結果）とサイト固有設定（`conf/mghsite.json`）を `loadConfigJson()`（`configVer` 厳密検証付き）で読み込み、階層 JSON をコア内部配列へ正規化する。`mghserver.json` の `server.siteDir` および `mghtool serve --site=<dir>` は単一サイトフォルダ・複数サイト親フォルダの双方を `discoverSitesFromDir()` で自動判別し、各サイトの `webRoot` を `origin` + `site.endpoint` から合成する。
2. サイト固有設定の探索は、明示引数 `$filename` または環境変数 `MGH_CONFIG` → 引数 `$siteDir` → `conf/mghserver.json` の `server.siteDir`（環境変数 `MGH_SITE_DIR` が設定されていれば最優先上書き） → 環境変数 `MGH_SITE_CONFIG` → `sites/` 配下の先頭サイトの順に解決する。
3. `MGH_DOC_ROOT` が設定されていれば `docRoot` の値を置き換える。相対パスの `docRoot`、`webAssetRoot`、`dataDir`、状態ファイル、`tableFile` は各キーが定義されていた設定 JSON のディレクトリを基準に解決する（CLI の `htmlOutputDir` はカレントディレクトリ基準で未指定時 `./html`、`cmdToolEncode` は既定 `UTF-8`）。`dataDir`（または `MGH_DATA_DIR`）指定時は `<docRoot>/runtime/{data,locks,log}` を自動的に `dataDir` 配下へリマップする。
4. `topPage` は `webRoot` と合成（または `${webRoot}` / `${WEB_ROOT}` 展開）し、公開素材・状態・出力先の `${docRoot}`、テーブル中の `${template}` を展開する。`accessReport.excludeContents` 配列は内部配列でカンマ区切り文字列へ正規化する。`responsive` セクションが未記載（旧 `2.0.0` 等）の場合は既定値（`enabled: true`, `tabletMaxWidth: 1024`, `mobileMaxWidth: 767`）を自動適用し、`tabletMaxWidth <= mobileMaxWidth` の場合は `max(1024, mobileMaxWidth + 1)` へ正規化する。
5. 真偽値の設定項目は `true` / `false`（既存互換のため `0` / `1` も可）として検証し、不正な型は `RuntimeException` を送出する。
6. `[$config, $tables]` の 2 要素配列を返す。読取不能・非 UTF-8・`configVer` 不一致・不正な真偽値は `RuntimeException`、JSON 構文エラーは `JsonException` を呼出元へ伝える。

各設定ファイルのキー型、必須条件、設定例は [設定ファイル仕様書](config-spec.ja.md) を参照してください。

### 3.2 管理テーブルと HTML ファイル

| 定義 | 主な項目・制約 |
| --- | --- |
| `groups` | `groupid` は一意。先頭は `level=0`、`groupid=root`、`parent=""` のルート。子の `parent` は親の ID。親の直後に子孫をまとめ、子の `level` は親の値に 1 を加える。任意の `contents` マップで `contentid` 別の `caption`・`width`・`option`・`url`・`target` 等を上書きできる。 |
| `pages` | `pageid` は一意で `groupid` が所属先を指す。各ページは `contents` マップ（キーが `contentid`）に 1 つ以上のコンテンツパターンを持ち、ページ側またはパターン側の `template` で描画テンプレートを指定する。`content1`、`banner1` などは名前付きの本文・部品ファイル。配列順をメニューと前後移動に使う（旧 `contents` トップレベル配列は廃止・拒否）。 |
| `version` | `mghtool version` に表示するテーブルのバージョン。 |
| HTML 素材 | テンプレートには表示枠と `mgh` タグを記述する。取り込み元のタイトルは `<TITLE>`、本文は `<BODY>` または本文範囲タグで指定する。`docTypeRule` は取り込み元の読込後の先頭行に適用し、テンプレートはファイルを読み込んで展開する。 |

```mermaid
erDiagram
    SITE_GROUP o|--o{ SITE_GROUP : "親子"
    SITE_GROUP ||--o{ PAGE : "所属"
    PAGE ||--|{ PAGE_CONTENT : "パターン"
    TEMPLATE ||--o{ PAGE : "既定使用"
    TEMPLATE ||--o{ PAGE_CONTENT : "上書き使用"
    PAGE_CONTENT }o--o{ HTML_PART : "名前付き部品"
    SITE_GROUP {
        string groupid PK
        string parent FK
        integer level
        object option
        object contents
    }
    PAGE {
        string pageid PK
        string groupid FK
        string template FK
        object option
    }
    PAGE_CONTENT {
        string contentid PK
        string caption
        boolean default
        string template FK
        object option
    }
    TEMPLATE {
        string path PK
    }
    HTML_PART {
        string path PK
    }
```

図は JSON とファイル間の参照関係を表す。親子の経路は `parent` をたどってルート側から並べる。`groupRoute()` の探索は最大 100 件（未登録の親または訪問済み ID に達すると終了）。詳細は [mghtable.json の仕様](table-spec.ja.md) を参照してください。

## 4. Web 機能

Web の起動には、ホスト名を含む HTTP または HTTPS の `webRoot` が必要。`mghserver.json` に `sites` 配列が定義されている場合は、リクエストの `Host` と URL パスの最長一致で対象サイトを自動選択し、許可外ホストを HTTP 400、該当パスなしを HTTP 404、`enabled: false` のサイトを HTTP 503（`Retry-After: 300`）で応答する。非公開運用ルートからの共通起動には `mghserver/boot.php` の `boot($mghHome)` を利用できる。以下の `P` は選択されたサイトの `webRoot` の URL パスから末尾の `/` を除いた値。同梱設定では `/reference` や `/tutorial` になる。`P` が空の場合は各機能をルート直下に登録する。

| URL | 入力 | 応答・処理 |
| --- | --- | --- |
| `P/<pageid>`、`P/<pageid>/<contentid>` | GET / HEAD | 登録済み `pages` のクリーン URL（`<contentid>` 省略時は既定コンテンツ・深度 0、明示時は深度 1）。デバイス種別（`pc` / `tablet` / `mobile`）を `?device=` クエリ → `mgh_device` Cookie → `Sec-CH-UA-Mobile` / `User-Agent` ヘッダーの優先順で自動判定し、応答ヘッダーに `Vary: User-Agent` を付与する。`GET` 時は `writeState: true`（`HEAD` 時は `writeState: false`）の `MergeContext` でページを生成してカウンタ・バナー位置・日別アクセスログを更新し、`filterPageAssets()` 適用後、ファビコン未設定時は `</head>` 直前にファビコンリンク（サイト直下の独自 `favicon.{svg,png,ico}` を優先し、未配置時は深度に応じて `./favicon.svg` または `../favicon.svg`）を挿入して `Cache-Control: private, no-store` と `text/html; charset=utf-8` を返す。カウンタ Cookie 発行時は `HttpOnly; SameSite=Lax`（HTTPS 時は `Secure`、`Path` は対象エンドポイント限定）を付与する。`mgh:FORM` タグを含む場合は `mghform.js` を自動挿入し、クライアント側の HTML5 `sessionStorage` で状態を保持・共有する。 |
| `P/mgh` | `pageid` または `contentid`（`pageid` 優先、同名パラメータは末尾値）。省略・空値なら空文字。 | 互換ルート。`<pageid>` または `<pageid>/<contentid>` を解析し、登録済みならクリーン URL `P/<pageid>` または `P/<pageid>/<contentid>` へ HTTP 301 リダイレクトする。未登録・未指定の ID は `E01001` を含む HTTP 200 のエラー HTML になる。 |
| `P/search` | `q`（検索語） | サイト内全文検索を実行し、検索結果 HTML を返す。 |
| `P/favicon.svg`、`P/favicon.ico`、`P/favicon.png`、`/favicon.ico` | GET | 公開素材ルート直下から要求ファイル名を優先して `favicon.svg`・`favicon.ico`・`favicon.png`（シンボリックリンク除外）を探索して配信する。未配置時は同梱の Merge HTML メインロゴ（`mghcore/assets/logo.svg`、`image/svg+xml; charset=utf-8`、`Cache-Control: public, max-age=86400`）を既定ファビコンとして返す。 |
| `P/mghform.js`、`P/mghmenu.js`、`P/mghmenu.css`、`P/mghsearch.css`、`P/mghselector.css`、`P/mghselector.js` | GET | 状態保持フォーム（`mgh:FORM`）・メニュー（`mgh:MENU`）・検索（`mgh:SEARCH`）・セレクター（`mgh:SELECTOR`）用のコア内蔵外部アセット（`mghcore/assets/` 配下）を `Cache-Control: public, max-age=86400` で配信する。CSS はサイト側で独自 `menu.css` / `search.css` / `selector.css` が未指定の場合のみ、最初の `<link rel="stylesheet">` の直前（見つからない場合は `</head>` 直前）へ自動挿入される（ハイブリッド方式）。 |
| `P/stylesw` | `id` と `User-Agent`。重複する `id` は先頭を採用する。 | `id=1` で公開素材側の `template` 配下の `style.css`（未配置時は後方互換の `template/surasura/style.css`）を読む。`MSIE` を含めば `#IE`、それ以外で `Mozilla` を含めば `#MF` のマーカー行を採用する。マーカーなしの行は保持する。対象外の ID やファイル未配置では空本文の HTTP 200。形式は `text/css; charset=utf-8`、応答ヘッダーに `Vary: User-Agent`・`Cache-Control: public, max-age=300` を付与する。 |
| `P`、`P/`、`P/index.html` | GET | `P`（末尾 `/` なし、プレフィックス付き運用時）はクエリを保持して `P/` へ HTTP 308 で転送する。`P/`、`P/index.html`、およびプレフィックス付き運用時のサーバールート `/` は `P/top`（トップページ）に HTTP 302 で転送する。 |
| `P/contents/<path>`、`P/template/<path>` | 公開素材ディレクトリからの相対パス | 許可された素材のみを配信する。`ETag`（SHA-256）・`Last-Modified`・`Cache-Control: public, max-age=300`・`Accept-Ranges: bytes` を付与し、条件付き GET（`If-None-Match` / `If-Modified-Since` 一致時は HTTP 304）と単一のバイト範囲指定（`If-Range` 対応、成功時は HTTP 206、不正範囲は HTTP 416）に対応する。未配置・対象外は HTTP 404。ZIP は `Content-Disposition: attachment` として返す。 |

各ルートは GET・HEAD を受け付け、OPTIONS には `Allow: GET, HEAD, OPTIONS` を返す。アプリに届いたリクエストはクエリが 8,192 バイトを超えると HTTP 414、本文長が 8,192 バイトを超えると HTTP 413、上限内の POST・PUT・PATCH・DELETE は HTTP 405 を返す。ページと CSS のクエリ解析で 64 項目を超えた場合や、UTF-8 として読み取れない場合は HTTP 400。

```mermaid
flowchart TB
    A["HTTP リクエスト"] --> B{"登録ルート"}
    B -->|クリーン URL<br/>P/pageid, P/pageid/contentid| G["MergeContext を作成<br/>(GET: writeState=true / HEAD: false)"]
    G --> H["共通 HTML 生成処理"]
    H --> I["外部スクリプト等を除去し、CSP 付きで応答"]
    B -->|P/mgh 互換| D["pageid / contentid を解析<br/>登録済みならクリーン URL へ 301 転送"]
    B -->|P/search| S["サイト内全文検索を実行して HTML を返す"]
    B -->|P/stylesw| J["クエリ解析・CSS 切替"]
    J --> K["CSS を返す"]
    B -->|コアアセット / ファビコン| CA["mghcore/assets または独自ファビコンを配信"]
    B -->|トップ入口| L["トップページへ 302 転送"]
    B -->|素材| N["contents または template から配信"]
    B -->|未登録| X["404"]
```

### 4.1 公開時に必要な設定

公開構成は [Nginx 設定例](../conf/nginx-public.conf.example) と次の表で管理する。別のリバースプロキシでも同じ制限を設定する。

| 項目 | 公開時の設定 |
| --- | --- |
| ホストと待受 | 本番用 JSON の `webRoot` に公開 URL を指定する。Nginx は `mghserver/public/index.php` に処理を集約し、Unix ソケットで PHP-FPM に接続する。 |
| TLS と転送ヘッダー | Nginx は TLS 1.2・1.3 を許可し、HTTP を HTTPS に 308 で転送する。ホスト名が一致しないリクエストには 421 を返す。HTTPS 側は HSTS を 1 年に設定する。検証済みの `Host` を PHP-FPM に渡し、アプリが使用しない転送ヘッダーを空にする。 |
| リクエスト制限 | Nginx の本文上限は 8 KiB、ヘッダーの受信完了までと本文の読み取り間隔のタイムアウトは各 5 秒。素材配信パス以外は IP 当たり毎秒 5 件・一時超過 15 件、サイト全体で毎秒 40 件・一時超過 40 件。制限を超えると HTTP 429 を返す。 |
| 公開素材 | `webAssetRoot` に専用のディレクトリを指定し、その下の `contents/` と `template/` に公開を確認した素材だけを配置する。生成元 HTML は `docRoot` から読み込む。設定・作業ファイル・ログ・状態ファイルは公開素材の外に置き、Web 実行ユーザーには読み取り権限だけを与える。ローカルでは空値・省略時に `docRoot` を素材のルートにする。 |
| ログと集計 | Web サーバーのアクセスログはリバースプロキシ側でも取得しつつ、`mghsite.json` で設定されたカウンタ・バナー位置・日別アクセスログ・アクセスランキングは正規ページの `GET` リクエスト時に `flock()` 排他ロック付きで自動更新する（日別アクセスログは `log.maxSize` を超えた場合は追記を打ち切る）。`data/` および `locks/` には PHP 実行ユーザーの書き込み権限を与え、Web からの直接参照は `.htaccess` / Nginx 設定で遮断する。 |

公開環境では `mghstudio` で作成したリリースコンフィグセット（`mghstudio/conf/releases/<name>.json`）を `php mghtool/index.php release` へ渡し、1 フォルダ完結の公開パッケージ（`public/`・`conf/mghserver.json`・`app/`・`sites/`・`data/`・`logs/`・アクセス保護 `.htaccess`）を生成してアップロードする。`mghserver` は公開先 `conf/mghserver.json` から対象サイトの `sites/<site>/conf/mghsite.json` を直接参照して起動する。Nginx 利用時は `root` と PHP-FPM のソケット指定を環境に合わせ、適用前に `nginx -t` で構成を検証する。状態ファイルを生成する環境と Web の `date.timezone` は同じ値に設定する。

### 4.2 ブラウザー向けの保護

- HTML 応答から別オリジンのスクリプト・`link` 要素、フレームと埋め込みオブジェクト、旧 Google 検索ウィジェットを除去する。外部スクリプトやフレームで表示していた旧広告も対象となる。旧テンプレートの同一サイト内の CSS 切替リンクは、クエリを保持して `./stylesw` に変換する。
- CSP でスクリプト・スタイルの読込先とフォーム送信先を同一オリジンに限定し、フレーム、オブジェクト、フレーム内表示、`<base>` を拒否する。画像は同一オリジン、HTTPS、データ URL を許可する。旧テンプレートのインラインスクリプト・スタイルは互換性のため許可する。テンプレートと公開素材は運用者が管理する。
- 素材の拡張子は `.avif`、`.bmp`、`.css`、`.gif`、`.ico`、`.jpeg`、`.jpg`、`.js`、`.mp4`、`.pdf`、`.png`、`.svg`、`.webm`、`.webp`、`.wmv`、`.woff`、`.woff2`、`.zip` を大文字・小文字を区別せずに許可する（`.svg` 配信時は `Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox` を付与）。対象外の拡張子、隠しパス、リンクやジャンクションで解決先が変わる素材は 404。許可した公開素材のルートの下にある `contents/` と `template/` から配信する。
- アプリの応答から `X-Powered-By` を除去し、CSP、`X-Content-Type-Options: nosniff`、`X-Frame-Options: DENY`、`Referrer-Policy: strict-origin-when-cross-origin` を付ける。

## 5. CLI 機能

`cli($argv)` は共通オプション（`--site=<dir>`・`--output=<dir>` / `-o`・`--encode=<charset>` / `-e`・`--lang=<code>` / `-l`）を解釈し、標準出力と標準エラーを `cmdToolEncode`（既定 `UTF-8`）に変換する。CLI 表示言語は既定 `en`（英語）で、7 言語（`en`・`ja`・`zh-CN`・`es`・`fr`・`de`・`pt`）に対応し、未対応言語指定時はエラーメッセージを出して終了コード `1` を返す。HTML 出力は UTF-8 で、出力先未指定時はカレントディレクトリ直下の `./html` を使用する。

| コマンド | 入力と出力 |
| --- | --- |
| 引数なし、`--help`、`-h` | 使用方法を標準出力に表示する。 |
| `version` | システム（`MGH_SYSTEM_VER`）、設定（`MGH_CONFIG_VER`）、テーブル、互換モジュールのバージョンを標準出力に表示する。 |
| `check -g` | グループの必須項目、ルート、親の存在、自己参照、ID 重複、`groups[].contents` マップの妥当性を確認する。`E001`～`E010` を出力する。 |
| `check -c` | `pages` の必須項目、所属、`template`（全 `contents` パターンに個別指定がある場合はページ側省略可）、ID 重複、`contents` マップ（`E108`）・`default: true` 重複（`E109`）、HTML 部品を確認する。エラーは `E101`～`E106`・`E108`・`E109`、存在しない HTML 部品は `W107`。 |
| `check -r` | 先頭のルート、配列の並び順に沿った親子関係、階層の飛びを確認する。`E201`～`E204`。 |
| `merge <pageid>`、`merge <pageid>/<contentid>` | `<pageid>` 単体指定時は既定の `<pageid>.html` と全パターンの `<pageid>/<contentid>.html` を出力先（`--output` 未指定時は `./html`）へ書き出す。`<pageid>/<contentid>` 指定時は `<pageid>/<contentid>.html` のみ 1 ファイルを生成する。 |
| `merge -g <groupid>`、`merge -a` | 指定グループに直接所属するページ、または全ページをテーブル順に書き出す（各ページの既定 `<pageid>.html` と全 `<pageid>/<contentid>.html`）。`-a` と `-g` を併用した場合は `-a` を優先する。 |
| `merge` の `-p`、`-c`、`-f`、`--device` | `-p` は関連素材を収集する。`-c` は出力先直下のファイルを削除し、`-p` 併用時は出力の `image/` 直下も対象とする。`-f` は作成・削除の確認入力を省略する。`--device=pc\|tablet\|mobile`（既定 `pc`）は出力対象デバイスを指定し、デバイステンプレートおよびタグのデバイス別属性フォールバックに反映する。 |
| `serve [option]` | ローカル確認用に `mghserver` を起動する。`--site=<dir>`（単一サイト／親フォルダ自動判別、複数回指定不可）、`--host=<host>`、`--port=<port>`、`--dry-run` を指定でき、`conf/mghserver.json` の `server.siteDir` / `server.origin` を起動時のみ一時上書きして `php -S` 子プロセスへ環境変数（`MGH_SERVER_CONFIG`・`MGH_SITE_DIR`・`MGH_SERVER_ORIGIN`）で引き渡す。 |
| `release [option]` | リリースコンフィグセット（`--config=<path>` / `-c`）の `release.type` に応じて、**動的モード**（`"dynamic"`・既定：そのまま公開サーバーへアップロード可能な 1 フォルダ完結の PHP 公開パッケージ `public/{index.php,.htaccess}`・`conf/mghserver.json`・`app/{mghcore,mghserver,vendor}`・`sites/<site>/`〔`favicon.{svg,ico,png}` 含む〕・永続データ空枠 `data/`・`logs/`・ルートおよび非公開ディレクトリ保護 `.htaccess`）または **静的モード**（`"static"`：`static.pack`・`static.clear`・`static.sites[]` に従い `<outputDir>/<siteName>/` 配下へ静的 HTML を一括出力）を生成する（旧 `dist-server` を廃止統合。ローカルの `runtime/`・`html/`・隠しファイルは除外）。`-f` / `--force`（確認省略）、`--output=<dir>` / `-o`（または位置引数。省略時はコンフィグセットの `release.outputDir`、未指定時は `<projectRoot>/dist/<name>`）を指定できる。 |

短いフラグは `-gcr` のように連結できる。ページまたはグループの指定には、オプション以外の最後の引数を使う。`check` または `merge` の後ろに引数がない場合は使用方法を表示する。`check` に引数があり、`g`・`c`・`r` のどれも指定されない場合は、診断を実行せず終了コード 0 を返す。

出力先を作成・クリアする前に、対象ページのファイル名を検証する。各操作の確認では小文字の `y` で継続する。途中で取り消した場合も、先行したディレクトリ作成は反映済みとなる。グループの指定に該当ページがない場合は、生成件数 0 件で完了する。

`check -c` の集計値 `error` は `W107` も含む。`check -g` の `E006` はその場で表示され、集計対象から外れる。`check -r` は最初に検出した構造エラーで終了する。

終了コード `0` は通常終了と取り消し。また、`check` の診断検出、未定義コマンド、単一コンテンツの指定不一致も `0` でメッセージを出力する。設定や入出力の異常を検出すると、理由を標準エラーへ出し、`1` を返す（`serve` の `--dry-run` 以外の実行時は子プロセス `php -S` の終了コードをそのまま返す）。

```mermaid
flowchart TB
    A["php mghtool/index.php"] --> B["設定・テーブル読込<br/>端末の文字コードを設定"]
    B --> C{"コマンド"}
    C -->|help・version| D["説明・版情報を表示"]
    C -->|引数なしの merge| D
    C -->|check| E["g、c、r の順に指定された検査を実行"]
    C -->|引数付きの merge| F["出力先を検証し、必要な作成とクリーンを確認"]
    F --> G{"確認を通過したか"}
    G -->|いいえ| Z["取り消しを表示して終了"]
    G -->|はい| H["全件、グループ、単一 ID の順に対象を判定"]
    H --> I{"次の対象ページがあるか"}
    I -->|はい| J["ID を確認し、ローカルモードで HTML を生成"]
    J --> K{"p フラグがあるか"}
    K -->|はい| L["参照先を収集してパスを書き換える"]
    K -->|いいえ| M["UTF-8 の HTML を出力"]
    L --> M
    M --> I
    I -->|いいえ| N["完了または該当なしを表示して終了"]
    C -->|その他| O["未定義コマンドを表示"]
```

出力先が `docRoot` 自体、その祖先、またはドライブ・ファイルシステムのルートなら拒否する。`-p` 指定時、出力先の `image/` がシンボリックリンクまたは出力先配下の実ディレクトリと一致しない場合も拒否する。出力ファイル名に使う `pageid` が欠落・空欄または `contents` が空のレコードは生成から除外する。`pageid` および各 `contentid` に `.`、`..`、パス区切り文字や制御文字が含まれる場合は拒否する。Windows ではファイル名に使えない文字と予約名も拒否する。

`Packer` は `-p` を付けた実行内で共有する。HTML の二重引用符付きの `src`、`background`、`href` と、CSS の `url()`、二重引用符付きの `@import` を処理する。コピーする CSS からも参照先を収集する。画像（bmp、jpg、jpeg、gif、png）は `image/`、その他のコピー対象は出力直下に配置する。同じ参照先は変換先を再利用し、今回の実行内でファイル名が衝突したら `(1)` などの連番を付ける。

`.html` と `.htm` への参照は相対リンクに変換する。リンク先の静的ページが必要な場合は、そのページの ID も生成対象に指定する。欠落素材はコピー予定のパスへ書き換え、標準出力に欠落を表示して処理を続ける。静的公開で CSS 切替用の動的 URL を利用する箇所は、配信する CSS への参照に置き換える。出力 HTML で参照されたコア内蔵アセット 7 種（`mghmenu.js`・`mghform.js`・`mghmenu.css`・`mghsearch.css`・`mghsearch.js`・`mghselector.css`・`mghselector.js`）は出力先直下へ自動コピーされ、`Packer` では書き換え対象外として保護される。また、生成 HTML に `<link rel="icon">` が未設定の場合は、`</head>` 直前に `docRoot` 直下の独自ファビコン（`favicon.svg` / `favicon.png` / `favicon.ico` を data URI 化）を優先埋め込みし、未配置時は Merge HTML メインロゴ（`data:image/svg+xml;charset=utf-8,...`）を自動挿入する。

## 6. 共通 HTML 生成機能

### 6.1 処理順

```mermaid
flowchart TB
    A["MergeContext<br/>ページ、所属グループ、親子経路を取得"] --> B["状態更新が有効なら日別アクセスログを処理"]
    B --> C{"テンプレートが参照可能か"}
    C -->|いいえ| D["E01001 のエラー HTML を生成"]
    C -->|はい| E["UTF-8 で読込・コメント区間を除去"]
    E --> F["テンプレートの参照パスとタイトルを変換"]
    F --> G["本文、タイトル、テーブル値を展開<br/>安定まで最大 100 回"]
    G --> H{"取り込み先ファイルが欠落したか"}
    H -->|はい| I["生成中の HTML 全体を content is not found. に置換"]
    H -->|いいえ| J["メニュー、カウンタ、集計、バナー、検索、フォーム、セレクタータグを展開"]
    I --> J
    J --> K["CONTENT url を展開"]
    K --> L["replaceWord を設定順に適用"]
    L --> M["HTML を呼出元へ返す"]
    D --> M
```

- テンプレートはデバイス種別（`mobile` → `tablet` → `pc` のフォールバック順。ページ単位の `templateMobile` / `templateTablet`、未指定時は `site.templateMobile` / `site.templateTablet` によるディレクトリ置換を試行）で解決し、本文とともに正規化済みのファイルパスで開く。`upperLevelAccess` が `false` の場合は `docRoot` の外側を拒否する。
- `readLines()` は `<!-- mgh-st:COMMENT -->` から `<!-- mgh-ed:COMMENT -->` までの区間を行単位で除去する。`readContent()` は属性を含まない `<TITLE>`・`<BODY>` と本文範囲マーカー（`<!-- mgh-st:BODY -->` 〜 `<!-- mgh-ed:BODY -->`）を認識する。本文の開始行でそれまでの内容を捨て、以降は `</BODY>` または `<!-- mgh-ed:BODY -->` で読み取りを止める。開始行を認識しない場合は、読み込んだ各行が本文に残る。読み取り結果は同じコンテキスト内で解決済みのパスをキーにキャッシュする。
- パス変換は各ファイルの所在を基準に行う。`convImgPath`、`convBackgroundPath`、`convHrefPath` が有効なら HTML の二重引用符付き属性を、`convUrlPath` が有効なら `url()` を対象にする。変換対象の出力形式は `convAbsolutePath` で指定し、外部 URL、ルートからのパス、アンカーは保持する。
- `defaultTitle` が空文字以外の場合は、テンプレートの同一行にある `<TITLE>…</TITLE>` をサイト名に置換し、グループ表示名があれば ` - ` で連結して表示する。`CONTENT type="url"` 展開後、`responsive.enabled` が有効であればブレイクポイント CSS（`<style data-mgh-responsive-css="1">`）を自動注入する。`replaceWord` は最終段でキーを正規表現として適用し、置換値の `&`、`<`、`>` を HTML 本文用にエスケープする。
- テンプレートが存在しない場合や範囲外の場合は `topPage` へのリンクとエラーコメント `<!-- E01001 -->` を含むエラー HTML を返し、状態更新が有効なら診断ログ（`logFile`）へ記録する。Web は互換仕様として HTTP 200 でこの HTML を返し、CLI は通常の HTML として書き出す。

### 6.2 タグと展開規則

タグは役割に応じて **範囲マーカー**（`<!-- mgh-st:... -->` / `<!-- mgh-ed:... -->`）と **画面置換・出力タグ**（`<!-- mgh:タグ名 属性="値" -->`）の 2 種類に分かれる。属性値の囲み記号には二重引用符（`"`）と単一引用符（`'`）のどちらも使用でき、HTML の二重引用符属性内（例：`<a href="<!-- mgh:CONTENT type='url' target='top' -->">`）では `'` を使うことでエディタの HTML 構文エラーを防げる。プレフィックス・タグ名・属性名・キーワード型の属性値はいずれも **大文字・小文字を区別しない**（`<!-- mgh:BANNER ... -->` 等の HTML コメント内にある `src="..."` は `convertPaths()` によるパス変換の対象外として保護される）。

#### 範囲マーカー（`mgh-st:` / `mgh-ed:` — 3 組）

| マーカー | 記述例（開始 / 終了） | 処理 |
| --- | --- | --- |
| `COMMENT` | `<!-- mgh-st:COMMENT -->` 〜 `<!-- mgh-ed:COMMENT -->` | ファイル読込時（`readLines()`）に開始行から終了行までを行単位で除去する。 |
| `BODY` | `<!-- mgh-st:BODY -->` 〜 `<!-- mgh-ed:BODY -->` | 取り込み元 HTML の本文抽出範囲を行単位で指定する（検索インデックス抽出にも使用）。 |
| `BANNER` | `<!-- mgh-st:BANNER -->` 〜 `<!-- mgh-ed:BANNER -->` | バナー一覧ファイル内の項目抽出範囲を指定する（`<BR>` 区切り）。 |

#### 画面置換・出力タグ（`mgh:` — 全 9 タグ・`type` 別属性仕様）

各タグおよび `type` によって指定できる属性が異なります。**すべての出力タグで共通して**レスポンシブ表示制御属性 `device="all|pc|tablet|mobile"`（カンマ区切り複数指定可）および `hide="pc|tablet|mobile"`（カンマ区切り複数指定可）を指定できます。必須属性・任意属性・既定値は以下のとおりです。

| タグ | `type`（または用途） | 必須属性 | 任意属性（既定値） | 記述例・展開動作 |
| --- | --- | --- | --- | --- |
| `CONTENT` | タイトル取込 | `type="title"`, `key` | `key_tablet`, `key_mobile`, `device`, `hide` | `<!-- mgh:CONTENT type="title" key="content1" -->` — 現在ページの指定キー（またはデバイス別キー）のファイルから `<title>` を取り込む。 |
| `CONTENT` | 本文取込 | `type="body"`, `key` | `key_tablet`, `key_mobile`, `device`, `hide` | `<!-- mgh:CONTENT type="body" key="content1" key_mobile="content1_sp" -->` — 現在ページの指定キーのファイルから本文を取り込む（相対パス変換あり。デバイス別キー未定義時は `key` へフォールバック）。 |
| `CONTENT` | テーブル値出力 | `type="value"`, `key` | `device`, `hide` | `<!-- mgh:CONTENT type="value" key="lastupd" -->` — 管理テーブルの指定キーを HTML エスケープ出力（未定義は空文字）。 |
| `CONTENT` | ページ URL 出力 | `type="url"`, `target` | なし | `<!-- mgh:CONTENT type='url' target='top' -->` / `<!-- mgh:CONTENT type='url' target='top/ja' -->` — `[pageid]` または `[pageid]/[contentid]` を指定。Web は `./<pageid>` または `./<pageid>/<contentid>`、静的出力は `./<pageid>.html` または `./<pageid>/<contentid>.html` を返す（階層深度 1 のページでは `../` 基準）。`contentid` 省略時は現在ページの明示 `contentid` を遷移先へ引き継ぎ、未定義なら既定へフォールバック。`mghtable.json` の `groups[].url` 内でも使用可。 |
| `IMPORT` | タイトル取込 | `type="title"`, `src` | `src_tablet`, `src_mobile`, `pageid`, `contentid`, `device`, `hide` | `<!-- mgh:IMPORT type="title" src="contents/common.html" -->` — `docRoot` 基準パス（デバイス別 `src_tablet` / `src_mobile` 置換対応）から `<title>` を取り込む。`pageid` / `contentid` 指定時は現在ページと一致する場合のみ展開し、不一致なら空文字を返す。 |
| `IMPORT` | 本文取込 | `type="body"`, `src` | `src_tablet`, `src_mobile`, `pageid`, `contentid`, `device`, `hide` | `<!-- mgh:IMPORT type="body" src="contents/common.html" src_mobile="contents/common_sp.html" -->` — `docRoot` 基準パスから本文を取り込む。`pageid` / `contentid` 指定時は現在ページと一致する場合のみ展開し、不一致なら空文字を返す。 |
| `GROUP` | グループ値出力 | `type="value"`, `key` | `level`（省略時は現在グループ）, `device`, `hide` | `<!-- mgh:GROUP type="value" key="caption" level="1" -->` — 経路上の指定階層のグループキーを HTML エスケープ出力（範囲外は空文字）。 |
| `MENU` | `type="bar"` | `type` | `groupid`（省略時はレベル 0 配下）, `mobile_mode`, `tablet_mode`（`"bar"` / `"hamburger"` / `"scroll"` / `"hidden"`）, `hamburger_label`（`"Menu"`）, `hamburger_pos`（`"right"` / `"left"`）, `hamburger_open`（`"closed"` / `"open"`）, `device`, `hide` | `<!-- mgh:MENU type="bar" mobile_mode="hamburger" hamburger_label="Menu" -->` — 指定グループ（省略時はレベル 0）直下の子グループを横並びメニューバーとして展開し、ドロップダウン用データ（`setMenuData(...)`）と `<script src="./mghmenu.js">` を出力し、`./mghmenu.css` を自動挿入する（独自 `menu.css` 指定時はスキップ）。`hamburger` 指定時はブレイクポイントで開閉ボタン付きパネルへ切替。同一ページ内に複数配置可能。存在しない `groupid` は空文字。 |
| `MENU` | `type="content"` | `type` | `mobile_mode`, `tablet_mode`（`"list"` / `"expander"` / `"hidden"`）, `expander_default`（`"closed"` / `"open"`）, `expander_label`（`"Menu"`）, `device`, `hide` | `<!-- mgh:MENU type="content" mobile_mode="expander" expander_default="closed" -->` — 現在グループのページ一覧（`.ct_menu`）を出力し、`./mghmenu.css` を自動挿入する。 |
| `MENU` | `type="route"` | `type` | `mobile_mode`, `tablet_mode`（`"normal"` / `"scroll"` / `"compact"` / `"hidden"`）, `device`, `hide` | `<!-- mgh:MENU type="route" mobile_mode="scroll" -->` — `root` から現在グループまでのパンくずリスト（`.rt_menu`）を出力し、`./mghmenu.css` を自動挿入する。 |
| `MENU` | `type="group"` | `type` | `level`（`1`）, `expand`（`""` / `"open"`）, `mobile_mode`, `tablet_mode`（`"list"` / `"expander"` / `"hidden"`）, `expander_default`（`"closed"` / `"open"`）, `expander_label`（`"Menu"`）, `toggle_groups`（`"1"` / `"0"`）, `device`, `hide` | `<!-- mgh:MENU type="group" level="1" expand="open" mobile_mode="expander" expander_default="closed" -->` — 階層グループメニュー（`.gr_menu`）を出力し、`./mghmenu.css` を自動挿入する。 |
| `MENU` | `type="page"` | `type` | `mobile_mode`, `tablet_mode`（`"normal"` / `"compact"` / `"hidden"`）, `device`, `hide` | `<!-- mgh:MENU type="page" mobile_mode="compact" -->` — 同一グループ内の前後ページリンク（`.pg_menu`）を出力し、`./mghmenu.css` を自動挿入する。 |
| `ACCESS` | `type="count"` | `type` | `range`（`"total"` / `"yesterday"` / `"today"`）, `device`, `hide` | `<!-- mgh:ACCESS type="count" range="total" -->` — 累計・昨日・当日のカウンタを書式化して表示（状態更新かつ Cookie 有効時は `mgh_counter_key` で同日重複加算を防止）。 |
| `ACCESS` | `type="report"` | `type` | `days`（`1`）, `top`（`1`）, `view`（`"content_only"` / `"simple"` / `"simple2"` / `"detail"`）, `title`（`0` / `1`）, `pageids`（`"*"`）, `contentids`（`""`）, `tablet_top`, `mobile_top`, `tablet_view`, `mobile_view`（`"hidden"` 可）, `device`, `hide` | `<!-- mgh:ACCESS type="report" days="7" top="10" view="detail" mobile_top="5" mobile_view="simple" -->` — `days` 日前の累積集計を最大 `top` 件表示（`title="1"` で列見出し追加。タブレット／モバイル別の件数・表示形式上書きに対応）。`pageids` / `contentids` は `"*"`（すべて区別）・`""`（区別・条件から除外して合算）・カンマ区切り ID 一覧（`${pageid}` / `${contentid}` で現在ページ値を動的展開）を指定可能。 |
| `BANNER` | `type="rotation"`（省略時 `"rotation"`） | `src`（互換: `file`） | `type`（`"rotation"`）, `count`（`1`）, `view`（`""`〔`<BR>` 区切り〕 / `"list"` / `"table"` / `"stack"`）, `pageid`, `contentid`, `tablet_count`, `mobile_count`, `tablet_view`, `mobile_view`（`"stack"` / `"hidden"` 可）, `device`, `hide` | `<!-- mgh:BANNER type="rotation" src="contents/banner.html" count="3" mobile_count="1" mobile_view="stack" -->` — `mgh-st:BANNER`〜`mgh-ed:BANNER` 内の `<BR>` 区切り項目を順に `count` 件出力（タブレット／モバイル別の件数・レイアウト上書きに対応）。`pageid` / `contentid` 指定時は現在ページと一致する場合のみ展開し、不一致なら空文字を返す。不在時は `content is not found.`、一覧空で `view="list"` は `<ul></ul>`。 |
| `SEARCH` | `type="box"`（省略時 `"box"`） | なし | `type`（`"box"`）, `placeholder`（`"サイト内検索..."`）, `button`（`"検索"`）, `class`（`""`）, `static_message`（`"静的 HTML 版ではサイト内検索は利用できません。"`）, `tablet_mode`, `mobile_mode`（`"normal"` / `"compact"` / `"toggle"` / `"hidden"`）, `device`, `hide` | `<!-- mgh:SEARCH type="box" mobile_mode="toggle" -->` — `./search` 向けフォーム HTML（`.mgh-search-box` 系）と `./mghsearch.css` を展開（`toggle` 指定時はモバイル／タブレットでボタン開閉式）。静的出力時は見た目を維持したダミーフォームと `./mghsearch.js` を出力し、送信時に `static_message` を `alert()` 表示する。 |
| `SELECTOR` | `type="dropdown"` / `"button"` | `selectkey`, `selectkeys` | `type`（`"dropdown"`）, `tablet_type`, `mobile_type`（`"dropdown"` / `"button"` / `"hidden"`）, `class`（`""`）, `device`, `hide` | `<!-- mgh:SELECTOR selectkey="contentid" type="button" mobile_type="dropdown" selectkeys="ja:日本語,en:English" -->` — 現在ページの `pageid` または `contentid` を選択・切替するドロップダウン／ボタン UI を出力（デバイス別表示形式切替対応）。現在ページと一致する項目を選択状態（`selected` / `.mgh-selector-active`）にし、不一致時は未選択。`./mghselector.css`（および `dropdown` 時は `./mghselector.js`）を自動挿入する。 |

##### `FORM` タグの `type` 別属性仕様（`<!-- mgh:FORM type="..." ... -->`）

すべての `type` で **`name`（必須）**・**`state` / `key`（任意：省略時は `page:<pageid>`〔未定義時は `page:default`〕、任意 ID 指定で別ページ間共有）** を指定できます（動的配信時は GET クエリパラメータによる初期値指定にも対応）。コントロール系ではさらに共通で `id` / `html_id`・`class`・`disabled`・`device`・`hide`・`mobile_fullwidth`（`"true"` / `"1"`）・`mobile_size`・`mobile_rows`・`mobile_cols` を指定でき（`on*` イベント属性は出力対象外）、`mgh:FORM` を 1 つ以上含むページでは動的配信・静的出力の両方で `</body>` 直前に外部 JS 参照（`<script src="./mghform.js" data-mgh-form-script="1" defer></script>`、深度 1 ページでは `../mghform.js`、インライン JS なし）を 1 行のみ自動挿入し、HTML5 **`sessionStorage`**（容量目安 約 5 MB・タブを閉じると自動消去）で入力値の保存・復元・別ページ共有を行います（`type="password"` はセキュリティ上保存対象外）。

| `type` | 必須属性 | 指定可能な専用属性（既定値） | 記述例・展開動作 |
| --- | --- | --- | --- |
| `<input>` 系<br>(`text`〔既定〕, `number`, `email`, `url`, `tel`, `date`, `time`, `month`, `week`, `datetime-local`, `color`, `range`, `search`, `hidden`, `password`) | `name` | `type`（`"text"`）, `value`（`""`）, `placeholder`, `maxlength`, `minlength`, `min`, `max`, `step`, `size`, `pattern`, `autocomplete`, `required`, `readonly` | `<!-- mgh:FORM type="text" state="profile" name="user" placeholder="氏名" required="true" -->` — 状態保持付き `<input>` を展開。 |
| `checkbox` | `type`, `name` | `value`（`"1"`）, `checked`（`false`）, `label`（`""`）, `required` | `<!-- mgh:FORM type="checkbox" state="profile" name="agree" value="1" label="同意" -->` — `label` 指定時は `<label class="mgh-checkbox-label">` でラップ。未チェック送信も保持。 |
| `radio` | `type`, `name` | `value`（`""`）, `checked`（`false`）, `label`（`""`）, `required` | `<!-- mgh:FORM type="radio" state="profile" name="plan" value="pro" label="Pro" -->` — `label` 指定時は `<label class="mgh-radio-label">` でラップ。 |
| `select` | `type`, `name` | `options`（`"v1:ラベル1,v2:ラベル2"` または JSON 配列／オブジェクト）, `value`（既定選択値）, `multiple`（`false`）, `size`, `required` | `<!-- mgh:FORM type="select" state="profile" name="country" options="jp:日本,us:米国" value="jp" -->` — プルダウン（`multiple="true"` で複数選択可）を展開。 |
| `list` | `type`, `name` | `options`（`select` と同形式）, `value`（カンマ区切り既定選択値）, `size`（`4`）, `required` | `<!-- mgh:FORM type="list" state="profile" name="tags" options="php:PHP,js:JS" size="4" -->` — 複数選択リストボックス（`<select multiple>`）を展開。 |
| `textarea` | `type`, `name` | `value`（`""`）, `rows`, `cols`, `placeholder`, `maxlength`, `required`, `readonly` | `<!-- mgh:FORM type="textarea" state="profile" name="bio" rows="4" cols="40" -->` — 本文を HTML エスケープした `<textarea>` を展開。 |
| `value` | `type`, `name` | `default`（互換: `value`、既定 `""`）, `separator`（`", "`）, `multiline`（`false`）, `class`, `id` / `html_id` | `<!-- mgh:FORM type="value" state="profile" name="user" default="Guest" -->` — `<span data-mgh-value="1" ...>` を展開し、`mghform.js` が `textContent` で安全に保持値を反映（XSS 安全）。配列値は `separator` で連結、`multiline="true"` で改行表示（`white-space: pre-wrap`）に対応。 |

グループの `option` オブジェクトでは、`menuDropdown`（`true`）がドロップダウン、`menuBarPages`（`true`）がメニューバーへのコンテンツ表示、`groupMenuPages`（`true`）がグループメニューへのコンテンツ表示を指定する。コンテンツの `option.hideInMenu`（`true`）は一覧から除外する指定で、前後ページの判定には配列上のページを含める（いずれも `true` / `false` のみ許可）。

`CONTENT`（`title` / `body`）・`IMPORT`（`title` / `body`）の参照先が存在しない場合は、生成中の HTML 全体を `content is not found.` に置き換えてから後段の展開を続ける。範囲外の参照や先頭行の形式不一致では、その取り込み箇所に同じ文言を出力する。

### 6.3 コア内蔵アセット（JS / CSS）と mgh タグの対応・サイト別カスタマイズ

メニュー・検索ボックス・状態保持フォーム・セレクターで共通利用する JavaScript / CSS は `mghcore/assets/` にコア内蔵アセットとして同梱しており、サイトごとに `menu.js` や `menu.css`・`search.css`・`selector.css` を複製配置しなくても標準の見た目と動作がそのまま機能する（深度 1 のページ `<pageid>/<contentid>` では相対パスが `../` 基準になる）。

#### mgh タグとコア内蔵アセットの組み合わせ

| 使用するタグ / 条件 | 自動参照されるコアアセット | 動的配信（`mghserver` / `mghstudio`） | 静的出力（`mghtool merge`） |
| --- | --- | --- | --- |
| `<!-- mgh:MENU type="bar" -->` | `./mghmenu.js`<br>`./mghmenu.css` | ルートから自動配信（CSS は独自 `menu.css` 未指定時のみ自動挿入） | 出力先フォルダ直下へ自動コピー（`-p` パック時も保護） |
| `<!-- mgh:MENU type="content\|route\|group\|page" -->` | `./mghmenu.css` | 同上（JS は出力しない） | `mghmenu.css` を自動コピー |
| `<!-- mgh:SEARCH type="box" ... -->` | `./mghsearch.css`<br>`./mghsearch.js`（静的のみ） | `action="./search"` の検索フォームと `./mghsearch.css` を出力（独自 `search.css` 未指定時） | 見た目を維持したダミーフォーム（`action="#"`、`data-mgh-static-search="1"`）と `./mghsearch.css`・`./mghsearch.js` を出力・自動コピー。送信時に `static_message` を `alert()` 表示 |
| `<!-- mgh:FORM ... -->`（コントロール・`value`） | `./mghform.js` | `</body>` 直前に `<script src="./mghform.js" data-mgh-form-script="1" defer>` を 1 回挿入（`sessionStorage` で保存・復元・即時反映） | 同左。`mghform.js` を出力先フォルダ直下へ自動コピーし、静的 HTML でもそのまま動作 |
| `<!-- mgh:SELECTOR ... -->`（`dropdown` / `button`） | `./mghselector.css`<br>`./mghselector.js`（`dropdown` のみ） | 独自 `selector.css` 未指定時に `./mghselector.css` を自動挿入。`type="dropdown"` 時は `</body>` 直前に `./mghselector.js` も挿入 | 同左。使用された `mghselector.css`・`mghselector.js` を出力先フォルダ直下へ自動コピー（`-p` パック時も保護） |
| ファビコン未指定時（`<link rel="icon">` なし） | `logo.svg` | 独自 `favicon.{svg,png,ico}` を優先し、未配置時は `./favicon.svg` として配信 | 独自 `favicon.{svg,png,ico}` を優先 data URI 化（PNG/ICO は base64）、未配置時は既定ロゴを `data:image/svg+xml;charset=utf-8,...` として `<head>` へ埋め込み |

#### ハイブリッド CSS 自動挿入規則（`injectCoreStylesheet()`）

- `mgh:MENU`（いずれかの `type`）、`mgh:SEARCH type="box"`、または `mgh:SELECTOR` が 1 つ以上展開されたページでは、`<link rel="stylesheet" href="./mghmenu.css">`・`./mghsearch.css`・`./mghselector.css` をテンプレート内 **最初の `<link rel="stylesheet" ...>` の直前**（見つからない場合は `</head>` 直前）へ自動挿入する。
- コア CSS がサイト側の `style.css` より先に読み込まれるため、CSS カスケードの原則によりサイト側 CSS から必要なプロパティだけを上書きできる。
- テンプレート HTML にすでに `menu.css`（例: `href="template/mytheme/menu.css"`）・`search.css`・`selector.css` を参照する `<link>` が含まれている場合は、対応するコア CSS の自動挿入をスキップする。

#### サイト側でのカスタマイズ方法

1. **差分上書き（推奨・拡張方式）**
   - テンプレートではサイト固有の `style.css` のみを読み込み、自動挿入される `mghmenu.css` / `mghsearch.css` / `mghselector.css` を土台として、配色・余白・フォント・ホバー色・角丸などを `style.css` 側で上書きする（`sites/tutorial/` の拡張スタイルと同じ方式）。
   - 主要クラス構成：
     - **メニューバー** (`type="bar"`): `.menu_bar`, `table.menu`, `td.menu`, `td.menu_active`, `td.menu_select`, `td[id$="_1"]`, `td[id$="_2"]`, `div.memu_item`, `table.menu_item`, `td.menu_item`, `td.menu_item_active`, `td.menu_item_select`
     - **コンテンツ / パンくず / グループ / 前後ページ**: `.ct_menu`, `.rt_menu`, `.gr_menu`（`td.menu_open`, `td.menu_open_select`, `td.menu_close`, `td.menu_close_select`, `td.menu`, `td.menu_select`）, `.pg_menu`（`td.prev`, `td.next`）
     - **検索ボックス** (`mgh:SEARCH type="box"`): `.mgh-search-box`, `.mgh-search-box-form`, `.mgh-search-box-form::before`（虫眼鏡アイコン）, `.mgh-search-box-input`, `.mgh-search-box-button`（タグの `class="..."` 属性で追加クラス付与も可能）
     - **セレクター** (`mgh:SELECTOR`): `.mgh-selector`, `.mgh-selector-dropdown`, `.mgh-selector-select`, `.mgh-selector-buttons`, `.mgh-selector-btn`, `.mgh-selector-active`（タグの `class="..."` 属性で追加クラス付与も可能）
2. **独自 CSS による完全差し替え**
   - テンプレートの `<head>` 内で `menu.css`（または `search.css`・`selector.css`）というファイル名を含む `<link rel="stylesheet" href="...">` を記述すると、対応するコア CSS の自動挿入が抑止され、サイト独自 CSS だけでゼロから装飾できる。
3. **アイコン・画像・文言のカスタマイズ**
   - **メニューアイコン（SVG Data URI 既定）**: `mghmenu.css` のドロップダウン矢印（`.menu_bar td[id$="_2"]:empty`）および前後ページ矢印（`.pg_menu td.prev` / `td.next`）、`mghsearch.css` の虫眼鏡アイコン（`.mgh-search-box-form::before`）は透過 SVG Data URI を内蔵しているため追加画像ファイルは不要。サイト側 CSS で `background-image` 等を上書きすれば独自アイコンへ差し替えられる。
   - **ドロップダウン矢印の画像ファイル差し替え**: サイト内に `template/menu/image/menu_down.png` を配置すると、`mghcore/mghmenu.php` が自動的に `<IMG src="...">` 出力へ切り替える（後方互換）。
   - **検索ボックスの文言・静的出力メッセージ**: `<!-- mgh:SEARCH type="box" placeholder="検索語..." button="Go" class="header-search" static_message="静的版では検索できません。" -->` のようにタグ属性で指定する。
   - **検索結果ページ（`P/search`）**: 動的配信時の `/search` ページは `mghcore/mghsearch.php` の `renderSearchPage()` が自己完結 HTML として出力する。
   - **CSS 内の画像パス参照（`mghstudio` 参照解析）**: `stylesw` 経由で配信される `style.css` 等に `docRoot` 基準の相対パス（例: `url(template/<site>/image/bg.gif)`）を書いた場合でも、`mghstudio` は CSS ファイルのディレクトリと `docRoot` の両方を基準に参照解決するため、未使用アセットとして誤判定されない。

### 6.4 レスポンシブ・デバイス別描画仕様

Merge HTML 2.1.0 のレスポンシブ機能は、**サーバー／CLI 側でのデバイス別描画**（テンプレート・`key_*`・`src_*` 解決）と、**ブラウザ側での CSS ブレイクポイント制御**（`mgh-hide-*`・`mobile_mode`・`tablet_mode` 等）のハイブリッド構成で動作する。実践的な記述例は [利用ガイド第 5 章](user-guide.ja.md#5-タブレットモバイルレスポンシブ対応) を参照。

#### 1. デバイス種別と正規化（`normalizeDevice()`）

内部のデバイス種別は `pc`・`tablet`・`mobile` の 3 値に正規化される。

| 正規化結果 | 受け付ける入力値（大文字・小文字非区別） |
| --- | --- |
| `mobile` | `mobile`, `sp`, `phone`, `smartphone` |
| `tablet` | `tablet`, `tab`, `pad` |
| `pc` | `pc` およびその他すべての値（既定） |

#### 2. デバイス自動判定の優先順位（`detectDevice()`）

`mghserver` では以下の優先順で対象デバイスを決定し、キャッシュ共有による誤配信を防ぐため応答ヘッダーに `Vary: User-Agent` を付与する。

1. URL クエリパラメータ `?device=`（複数指定時は末尾値）
2. Cookie `mgh_device`
3. Client Hints ヘッダー `Sec-CH-UA-Mobile: ?1`（→ `mobile`）
4. `User-Agent` ヘッダー（`ipad` / `tablet` / `kindle` / `silk` / `playbook` / `Mobile` を含まない `android` → `tablet`、`iphone` / `ipod` / `android.*mobile` / `windows phone` / `blackberry` / `opera mini` / `mobile` → `mobile`）
5. いずれにも一致しない場合は `pc`

静的生成（`mghtool merge`）ではリクエストヘッダーが存在しないため、`--device=pc|tablet|mobile` オプション（既定 `pc`）で明示指定する。`mghstudio` プレビューでは `?device=` クエリを `MergeContext` へ直接渡す。

#### 3. テンプレート解決のフォールバック順序

テンプレートは以下の優先順で実在ファイルを探索する（`upperLevelAccess: false` 時は `docRoot` 外を拒否）。

- **`mobile` 要求時**：`pages[].templateMobile` → `site.templateMobile`（`template` 基準パスからのディレクトリ置換）→ `pages[].templateTablet` → `site.templateTablet` → `pages[].template`（PC 既定）
- **`tablet` 要求時**：`pages[].templateTablet` → `site.templateTablet` → `pages[].template`（PC 既定）
- **`pc` 要求時**：`pages[].template`（PC 既定）

同様に、`CONTENT` タグの `key_mobile` / `key_tablet` および `IMPORT` タグの `src_mobile` / `src_tablet` も `mobile` 時は `mobile` → `tablet` → 既定、`tablet` 時は `tablet` → 既定の順に解決される。

#### 4. 自動注入ブレイクポイント CSS（`injectResponsiveStyles()`）

`mghsite.json` の `responsive.enabled` が `true`（既定）の場合、`</head>` 直前（または先頭）へ `<style data-mgh-responsive-css="1">` をページあたり 1 回のみ自動挿入する。

- 閾値の既定値は `mobileMaxWidth = 767`、`tabletMaxWidth = 1024`。`mobileMaxWidth <= 0` は `767` に、`tabletMaxWidth <= mobileMaxWidth` は `max(1024, mobileMaxWidth + 1)` に正規化される。
- 生成されるメディアクエリ区間：
  - PC: `@media (min-width: <tabletMaxWidth + 1>px)`
  - Tablet: `@media (min-width: <mobileMaxWidth + 1>px) and (max-width: <tabletMaxWidth>px)`
  - Mobile: `@media (max-width: <mobileMaxWidth>px)`
- 制御対象クラス：`mgh-hide-{pc,tablet,mobile}`、`mgh-menu-bar-{tablet,mobile}-{hidden,scroll,hamburger}`、`mgh-menu-{group,content}-{tablet,mobile}-{hidden,expander}`、`mgh-menu-route-{tablet,mobile}-{hidden,scroll,compact}`、`mgh-menu-page-{tablet,mobile}-{hidden,compact}`、`mgh-search-{tablet,mobile}-{hidden,compact,toggle}`、`mgh-selector-{pc,tablet,mobile}`、`mgh-banner-{pc,tablet,mobile}`、`mgh-banner-stack`、`mgh-report-{pc,tablet,mobile}`、`mgh-mobile-fullwidth`。

## 7. 状態ファイルと排他制御

### 7.1 形式と更新

| 設定・ファイル | 格納形式と更新条件 |
| --- | --- |
| `accessCounter` | 5 行を `#` 付きで保存する。順に `YYYY/MM/DD`、累計、昨日分、当日分、最近の IP をカンマ区切りで最大 50 件。Web は保存済みの値を表示する。 |
| `accessLogFile` | 状態更新が有効でパスが設定されている場合に使用する。`%s` を `YYYYMMDD` に展開し、ID のあるページの生成時に `;# YYYY/MM/DD HH:MM:SS,IP,経路,pageid,contentid,ページ名`（6 列）を追記する。経路は `groupid` を `>` で連結し、ページ名には当該 `contentid` で管理されている `caption`（改行は空白へ正規化）を記録する。日付ファイルが未作成なら保存上限に従って古いログを削除し、集計処理を呼ぶ。 |
| `accessReportFile` | `;# YYYY/MM/DD,件数,経路,pageid,contentid,グループ表示,コンテンツリンク,パンくず表示`（8 列）を保存する。件数は最小 9 桁のゼロ埋め、HTML 内のカンマは `&#44;` へエスケープして列ズレを防ぐ。両方のログ・集計パスが有効な場合、昨日から `accessReportSumDays` 日前までのログを `(経路, pageid, contentid)` 単位で加算し、ログに記録されたページ名および各 `contentid` のグループ名を用いて各日付の累積結果を降順保存する。`accessReportNotSumContent` の `pageid`（全 `contentid` 除外）または `pageid/contentid` は集計から除外する。 |
| `bannerCounterFile` | 状態更新が有効な場合、`#バナー一覧の解決済みパス,次のインデックス` を 1 件 1 行で保存する。Web では一覧の先頭から表示する。 |
| `logFile` | 状態更新が有効でパスが設定されている場合に、診断メッセージを `;# YYYY/MM/DD HH:MM:SS,IP,メッセージ` として追記する。既存ファイルのサイズが `logFileMaxSize` を超えていれば、拡張子の前に `.old` を付けて退避する。 |

Web の正規ページ `GET` 応答は `mghsite.json` の `site.writeState` が `true`（既定値）のときに `writeState: true` で生成し（`site.writeState: false`・`HEAD`・`/search`・未登録ページは `writeState: false`）、設定が有効なカウンタ・バナー位置・日別アクセスログ・日替わりランキング集計を排他ロック付きで自動更新する。カウンタ Cookie が有効な場合は `mgh_counter_key`（`HttpOnly; SameSite=Lax`、HTTPS 時は `Secure`）を発行して同日重複加算を防止する。日別アクセスログは肥大化防止のため `logFileMaxSize` 上限で追記を打ち切る。なお、フォームタグ（`mgh:FORM`）の入力値はサーバーに保存せず、クライアント側の HTML5 `sessionStorage` で保持する。

静的生成時のカウンタ表示は 0。日別アクセスログの追記（IP 欄は `localhost`）とバナー位置の更新は、設定およびタグに応じて静的生成時に行われる。同梱サーバー設定（`conf/mghserver.json`）の `logFile` は空文字、同梱サイト（`sites/reference/`・`sites/tutorial/`）の `accessLogFile` は `../runtime/data/access_%s.log` が設定されている。状態を分けて試行するときは専用の設定ファイルと書込先を指定する。

### 7.2 同時更新

`withLock($config, $name, $callback)` が `lockFilePath/<name>.lock` を `flock()` で取得する。`writelog`、`accesscounter`、`accesslog`、`accessreport`、`bannercounter` を用途別に使う。取得済みなら `lockWaitTime` 秒待ち、`lockRetryCount` と `lockTimeOut` の範囲で再試行する。ファイルを閉じるとロックが解除される。カウンタ、レポート、バナー位置は同じディレクトリの一時ファイルに書き出してから差し替える。

取得できない場合は診断ログ・アクセスログ・集計の更新を見送り、カウンタは 0 を表示する。バナーは初期位置から表示する。複数の更新プロセスは同じロック先を使う。

## 8. ローカル GUI 機能（`mghstudio`）

### 8.1 分離方針・リポジトリ配置・サイトパッケージ構成

ローカル環境でのサイト確認・設定編集・素材編集・サイトパッケージ化を行うための機能であり、公開サーバー（`mghserver`）・CLI（`mghtool`）・コア（`mghcore`）のセキュリティ境界や挙動に影響を与えないよう独立パッケージ `mghstudio/` として分離する。

```text
MergeHtml/
├─ conf/          # ローカル確認用 mghserver.json・nginx 例
├─ mghcore/       # コア（定数・configVer 検証・階層 JSON 展開・siteDir 自動判別）
├─ mghserver/     # 公開 Web サーバー
├─ mghtool/       # CLI（設定ファイルなし・起動パラメータ完結・release コマンド）
├─ mghstudio/     # 独立ローカル GUI パッケージ（conf/mghstudio.json・conf/releases/*.json を内包）
├─ sites/         # サイトパッケージ群（reference/・tutorial/ 等、各 conf/mghsite.json・mghtable.json）
├─ doc/           # 仕様書（program-spec.ja.md・config-spec.ja.md・table-spec.ja.md・installer-spec.ja.md）
└─ tests/         # 回帰テスト
```

- **一方向依存・パッケージ完結**：既存モジュールおよびルート直下の `composer.json` は `mghstudio/` を一切参照しない。`mghstudio/` 内に独自の `composer.json`・`conf/mghstudio.json`・ソース・ビルド不要の UI 資産（`public/`）・専用テスト（`tests/run.php`）を完結させ、PHP 8.3 単体（標準のソケット・`zlib` 拡張のみ）で動作する。
- **サイトパッケージ規約**：1 サイト固有の設定（`conf/mghsite.json`（[config-spec.ja.md](config-spec.ja.md)）・`conf/mghtable.json`（[table-spec.ja.md](table-spec.ja.md)））と素材（`contents/`・`template/`）・任意の状態／出力先（`runtime/`・`html/`）を 1 フォルダに集約し、`docRoot: ".."`・`tableFile: "mghtable.json"` の相対パスでフォルダ内完結させることで、`pack` / `unpack` による可搬性を確保する。

### 8.2 CLI サブコマンドと対象パスの解決

#### 対象サイト・Merge HTML 本体・Studio 固有設定の解決優先順

- **`mghstudio` 固有設定**：`mghstudio/conf/mghstudio.json`（`configVer`・`server`・`watch`・`workspace`・`log`・`lock`）を既定値として読み込み、CLI オプション指定時は CLI 側を優先する。`conf/mghserver.json` には一切依存しない。
- **対象サイトディレクトリ（`resolveSiteDir()`）**：`serve`・`stop`・`open`・`pack` で `[site-dir]` を扱う際、次の優先順で決定する（1〜4 では指定ディレクトリ自身に `conf/mghsite.json` が無い場合、配下の先頭サイトを自動検出する）。
  1. CLI の第 1 引数（`[site-dir]`）
  2. 環境変数 `MGH_SITE_DIR`
  3. `mghstudio/conf/mghstudio.json` の `workspace.sitesDir`（単一サイトまたは配下の先頭サイト）
  4. `conf/mghsite.json` が存在するディレクトリを、カレントディレクトリ（`.`）→ `./sites` → リポジトリ直下 `sites/` の順（直下未検出時は `./sites` → `sites/` 配下の先頭サイト）で自動検出
  5. いずれも未検出時はリポジトリ直下 `sites/`（未配置の場合は起動エラー）
- **参照する Merge HTML 本体（`resolveMghRoot()`）**：`--mgh-root <path>` → 環境変数 `MGH_ROOT` → `mghstudio/` の親ディレクトリ（リポジトリルート）の順に解決する。
- 決定した `<siteDir>/conf/mghsite.json` と `mghstudio.json` の実行制御設定（`workspace.upperLevelAccess`・`log`・`lock`）を組み合わせて読み込み、その `site.docRoot`・`site.tableFile` に従って管理テーブルと素材を扱う。

#### CLI サブコマンド一覧

| コマンド | 動作・主なオプション |
| --- | --- |
| `php mghstudio/index.php serve [site-dir]` | `127.0.0.1` でローカル GUI サーバーを起動し、URL を出力する（既定はフォアグラウンド常駐、`Ctrl+C` で停止）。オプション：`--port <port>`（既定 `5173`。省略時は使用中ポートを避けて +20 範囲または空きポートを自動採番）、`--daemon`（Windows は PowerShell `Start-Process -WindowStyle Hidden`、その他はバックグラウンド実行で独立起動）、`--open`（既定ブラウザーを開く）、`--mgh-root <path>`。 |
| `php mghstudio/index.php stop [site-dir]` | OS 一時ディレクトリ配下 `mghstudio-runtime/<正規化サイトパスSHA256先頭16桁>.json` のランタイム情報（`siteDir`・`port`・`token`・`pid`・`startedAt`）を読み、`POST /api/shutdown` で安全に停止して状態ファイルを削除する。 |
| `php mghstudio/index.php open [site-dir]` | サーバー未起動時はバックグラウンド起動し、`POST /api/focus` で開いている GUI の表示対象を切り替えて URL を出力する。オプション：`--content <pageid\|pageid/contentid>`、`--group <id>`、`--asset <rel-path>`、`--config`、`--browser`、未起動時の起動用 `--port <port>`・`--mgh-root <path>`。 |
| `php mghstudio/index.php init <site-dir>` | 最小構成のサイトパッケージ（`conf/mghsite.json`・`conf/mghtable.json`・`template/default/`・`contents/`）を新規生成する。 |
| `php mghstudio/index.php pack <site-dir>` | `conf/`・`contents/`・`template/`（`--include-runtime` 指定時は `runtime/` も含む）を PHP 標準 `zlib` のみで標準 ZIP（Deflate/Store、UTF-8 ファイル名フラグ対応）にまとめる。出力先は `-o` / `--output`（省略時は `<site-dir>.zip`）。 |
| `php mghstudio/index.php unpack <file.zip> <dest-dir>` | ZIP を展開し、パストラバーサル拒否・CRC 検証・`conf/mghsite.json`（`configVer: "2.1.0"` または互換 `"2.0.0"`・`site` オブジェクト）の存在および JSON 構文検証を行う。 |

### 8.3 画面レイアウトと操作仕様

上部ヘッダーとドラッグリサイズ可能な 3 ペイン（左上：階層ツリー、左下：コンテンツ詳細、右側：メイン表示・編集エリア）および診断パネルで構成する。

![Merge HTML Studio 画面レイアウト](images/mghstudio-layout.ja.svg)

- **上部ヘッダーバー**：左端に Merge HTML Studio ロゴ（`mghstudio/public/logo.svg`）とタイトル、**サイト切替セレクタ・`+ サイト`（新規作成モーダル）・`削除`（削除確認モーダル）**、「サイト確認・編集」／「設定管理」／「**リリース**」切替、**7 言語 UI 切替セレクタ（`ja`・`en`・`zh-CN`・`es`・`fr`・`de`・`pt`、ダイアログ・確認・トースト含む全表示を多言語化）**、エラー・警告件数を表示する診断ドロワーボタン、SSE 監視ステータス、最終更新時刻、手動再読込ボタンを配置する。ブラウザーのファビコンにも Studio ロゴを設定する。
  - **サイト切替**：現在サイト・同階層兄弟・`mghstudio.json` の `workspace.sitesDir` 配下から自動検出した複数サイトをサーバー再起動なしで切り替えられる（未保存変更がある場合は破棄確認を表示）。
  - **サイト新規作成**：モーダルでサイト名・任意タイトルを入力し、最小構成のサイトパッケージ（`Packager::initSite()`）を作成して自動で切り替える。
  - **サイト削除**：専用の削除確認モーダルで削除対象のサイト名・タイトル・フルパスおよび完全削除（復元不可）の警告メッセージを表示し、明示確認（`confirm: true`）のうえ削除して別サイトへ自動切替する（最後の 1 サイトは削除不可）。
- **左上ペイン（「ページ一覧」／「ファイル一覧」2 タブ切替）**：
  - **ページ一覧タブ**：`mghtable.json`（[table-spec.ja.md](table-spec.ja.md)）の `groups` を `level`・`parent` に従って階層表示し、所属 `pages` を子ノード表示する（「グループ+ページ」／「グループのみ」切替トグル、ID・表示名による絞り込み検索付き）。`option.hideInMenu`（非表示）バッジ、診断エラー／警告マークを表示し、既存テーブルに不整合があってもクラッシュせず一覧表示する。ページ選択時は該当ページを右側にプレビュー表示し、左下に詳細とコンテンツパターン（`contents`）一覧を表示して `pageid/contentid` 単位のプレビュー切替・編集を行える。グループ選択時は、グループの `url` 内の `<!-- mgh:CONTENT type="url" target="..." -->` が指すページまたは所属先頭ページを代表ページとして右側に表示し、左下にグループ属性（`contents` マップ含む）・所属ページ一覧・代表ページの参照ファイルを表示する。グループおよびページの新規追加・削除・上下並び替えに対応する。
  - **ファイル一覧タブ**：サイトディレクトリ配下全体（`conf/`・`contents/`・`template/`・`runtime/` 等）をフォルダツリー表示し、参照解析により未参照ファイルの識別・絞り込みフィルタを提供する（ファイル一覧タブ選択時は左下ペインが「参照箇所一覧」に切り替わり、選択ファイルの逆引き参照元を表示する）。テンプレートからの新規ファイル作成、複数選択による安全な一括削除（`conf/mghsite.json`・`mghtable.json` 等の必須ファイルは保護）、右ペインで開いているファイルとの選択同期に対応する。
- **左下ペイン（コンテンツ詳細・参照リンク・編集）**：
  - 選択中レコードの基本属性・カスタムキー・`contents` パターン一覧を表示し、参照ファイルを「テンプレート（`template`）」「コンテント（`content*` 等）」「バナー（`banner*` および使用テンプレート内の `mgh:BANNER` 参照）」「インポート（テンプレート／コンテント内の `mgh:IMPORT` 参照）」の 4 分類に分けてクリック可能なリンクで表示する。未作成ファイルには警告と「作成」ボタンを出す。
  - 「編集」モードではフォーム編集（`option` オブジェクトの `true` / `false` チェックボックス編集、`<datalist>` による `template/`・`contents/` ファイル候補サジェスト、任意キーの追加削除）を行える。
- **右側ペイン（5 モード切替）**：
  1. **結合ページプレビュー**：`mghcore` でマージした完成ページを `iframe` で表示する。表示幅切替（`Full` / `PC` / `Tablet` / `Mobile`、`?device=` クエリおよび `responsive` ブレイクポイント連動）、マージ後 HTML ソース表示切替、別タブ表示を備える。フォームタグ（`mgh:FORM`）は `mghform.js` の `sessionStorage` による状態保持・画面間共有がそのまま動作する。
  2. **個別ファイル表示・編集**（左下リンクまたはファイル一覧から編集可能ファイルを選択時）：「プレビュー」「ソース編集」「分割表示」の 3 タブと相対パスコピーバーを備える。プレビューでは `<base>` で相対パスを解決し、テンプレートは置換タグ（`mgh:`）と範囲マーカー（`mgh-st:` / `mgh-ed:`）の別色バッジ表示切替、バナー（`mgh-st:BANNER`〜`mgh-ed:BANNER`）は項目別カード表示を行う。ソース編集は **Ace Editor** によるシンタックスハイライト、構文チェック＆警告付き保存確認モーダル、改行・半角空白・タブの個別可視化トグル、`Ctrl+S` 保存（UTF-8）、`docTypeRule` 適合警告に対応する。分割表示は縦／横レイアウト切替、ドラッグリサイザー、プレビュー幅の自動フィットに対応する。
  3. **設定管理画面（2 種別タブ）**：サイト固有（`mghsite.json`：`site.templateTablet`・`site.templateMobile`・`responsive` ブレイクポイント含む）・`mghstudio`（`mghstudio.json`）の 2 種類の設定ファイル（[config-spec.ja.md](config-spec.ja.md)）をタブ切替でカテゴリ別階層フォーム表示・編集し、パス項目には解決済み絶対パスと存在確認、および `replaceWord` 用キー・値テーブルエディタを提供する。旧バージョン `2.0.0` の設定を開いた場合は `2.1.0` へのアップグレード確認（`POST /api/config/upgrade`）を表示する。
  4. **リリース管理画面**：公開先別のリリースコンフィグセット（`mghstudio/conf/releases/<name>.json`）の一覧・作成・編集・複製・削除を提供する。各セットで **動的ページ**（`release.type: "dynamic"`、PHP サーバー用 1 フォルダ完結パッケージ）と **静的ページ**（`release.type: "static"`、`mghtool merge` 相当の静的 HTML 出力）を切り替えられ、選択形式に応じて設定項目が切り替わる。実行ボタン（内部で `POST /api/releases/build` から現在選択中の UI 言語を `--lang=<lang>` として `mghtool release` を実行）は、出力先パス・生成ファイル数・実行ログを表示のうえ、正常完了時に出力フォルダを OS のファイルエクスプローラー〔Windows: `explorer` / macOS: `open` / Linux: `xdg-open`〕で自動表示する（自動テスト時は抑止可能）。
  5. **汎用ファイル閲覧ビュー**：ファイル一覧タブで画像や非 HTML テキスト・設定ファイル等を選択した際に、画像プレビュー・読み取り専用テキスト表示・バイナリ情報表示（`mghsite.json` 選択時は「設定管理で開く」ボタン）を提供する。
- **診断パネル（ドロワー）**：`check -gcr` 相当のエラー・警告一覧を表示し、各項目クリックで該当グループ・コンテンツノードへジャンプする。

### 8.4 編集・保存と整合性チェック

- **保存前検証と安全な書き込み**：
  - 2 種類の設定ファイル（`mghsite.json`・`mghstudio.json`、[config-spec.ja.md](config-spec.ja.md)）はスコープごとに `configVer`・必須項目・型・数値範囲・`site.endpoint` 形式・`mghstudio` の `server.host`（`127.0.0.1` 固定）・`site.docTypeRule` / `replaceWord` の正規表現構文を検証し、未知キーを保持して UTF-8 整形 JSON を一時ファイルからアトミック置換する。
  - `mghtable.json`（[table-spec.ja.md](table-spec.ja.md)）は `pageid` および各 `contentid` の禁止文字・Windows 予約名を検証し、グループ編集時は親変更・ID 変更に伴う `parent`・`level` を追従させてアトミック保存する。
- **自動整合性チェック**：GUI からの保存直後および外部ファイル変更検知時に `check -gcr` 相当（`E001`〜`E010`、`E101`〜`E106`、`W107`、`E108`、`E109`、`E201`〜`E204`）を構造化して自動実行し、ヘッダーバッジ・ツリー・診断パネルへ反映する。JSON 構文エラーや型違反は保存を拒否するが、既存不整合が残るテーブルの段階的修正を妨げないようテーブル整合性診断は警告・一覧として通知する。

### 8.5 VS Code チャット連携と自動リフレッシュ

MCP サーバーや専用 VS Code 拡張を用いず、**VS Code の AI チャットによるワークスペース直接編集（[README.md](../README.md)・[config-spec.ja.md](config-spec.ja.md)・[table-spec.ja.md](table-spec.ja.md) 参照）＋ CLI 操作 ＋ ファイル監視による自動リフレッシュ**で連携する。

- **VS Code エディタ内表示**：コンソール出力の URL を `Ctrl + クリック` すると既定では外部ブラウザーが開く。VS Code エディタウィンドウ内にタブ表示する場合はコマンドパレット（`Ctrl + Shift + P`）から **`Simple Browser: Show`** を実行して URL を入力する。一度開けば以降は自動リフレッシュおよび `mghstudio open` による表示切替がそのタブ内でリアルタイムに反映される。[.vscode/tasks.json](../.vscode/tasks.json) に起動・バックグラウンド起動・停止・`check -gcr` の 4 タスクを同梱する。

```mermaid
sequenceDiagram
    actor User as ユーザー
    participant Chat as VS Code AI チャット
    participant CLI as mghstudio CLI
    participant Server as ローカル GUI サーバー
    participant Files as サイトパッケージ
    participant GUI as GUI 画面 (Simple Browser等)

    User->>Chat: 「GUI を開いて prg001p001 を表示して」
    Chat->>CLI: php mghstudio/index.php open --content prg001p001
    CLI->>Server: 起動確認 & /api/focus 送信
    CLI-->>Chat: URL (http://127.0.0.1:5173/?view=page&contentid=prg001p001)
    User->>GUI: 画面確認

    User->>Chat: 「prg001p001 の見出しと更新日を修正して」
    Chat->>Files: contents/prg001/001.html・conf/mghtable.json を直接編集
    Files-->>Server: ファイル変更検知 (250ms 監視 + 200ms デバウンス)
    Server->>Server: check -gcr 自動再実行
    Server-->>GUI: SSE 通知 (reload:table / reload:asset + 診断結果)
    GUI->>Server: 最新データ・プレビュー再取得
    GUI-->>User: 画面が自動リフレッシュ
```

- **ファイル監視と SSE**：`mghstudio.json` の設定間隔（`watch.intervalMs` 既定 250ms・`watch.debounceMs` 既定 200ms）で管理対象の 2 種類の設定ファイル（`mghsite.json`・`mghstudio.json`）・`site.tableFile`・`template/`・`contents/` の更新時刻とサイズを監視し、変更検知後に `check -gcr` 相当を自動再実行して `/api/events`（SSE、15 秒間隔ハートビート）へ `reload:config`・`reload:table`・`reload:asset`・`reload:site`・`focus` イベントを配信する。
- **状態保持と競合保護**：リフレッシュ時はツリー開閉・選択ノード・スクロール位置を保持する。GUI のフォームやソースエディタに未保存変更（Dirty 状態）がある状態で外部更新を検知した場合は上書きせず、上部に「外部でファイルが更新されました」バナーを出して「外部の変更を読み込む」／「現在の編集を維持」を選ばせる。

### 8.6 ローカル API・プレビューエンドポイントとセキュリティ設計

| エンドポイント | メソッド | 役割 |
| --- | --- | --- |
| `/`、`/index.html`、`/favicon.ico`、`/assets/app.css`、`/assets/app.js`、`/assets/i18n.js`、`/assets/logo.svg`、`/assets/vendor/ace/*.js` | GET | GUI フロントエンド（SPA）、同梱 Ace Editor 資産および Merge HTML Studio ロゴを配信（`/` には起動時トークンを埋め込み） |
| `/api/site` | GET | サイト基本情報・ツリー用データ・参照リンク情報・診断結果を取得 |
| `/api/sites` | GET / POST / DELETE | 管理サイト一覧の取得、サイトパッケージの新規作成（自動切替）、確認フラグ（`confirm: true`）付きの安全なサイト削除 |
| `/api/sites/switch` | POST | サーバー再起動なしで編集対象サイトを切り替え、監視対象・SSE を同期 |
| `/api/config`（`?scope=site\|studio`） | GET / PUT | 2 種類の設定ファイル（`mghsite.json`・`mghstudio.json`）それぞれの取得・型検証付き保存 |
| `/api/config/upgrade` | POST | 旧バージョン（`2.0.0`）の設定ファイルを最新（`2.1.0`）へ変換・保存（`scope`: `site` / `studio` / `all`） |
| `/api/releases`・`/api/releases/detail` | GET / POST / PUT / DELETE | リリースコンフィグセット（`mghstudio/conf/releases/*.json`）の一覧・詳細・保存・削除 |
| `/api/releases/build` | POST | `mghtool release` を実行して 1 フォルダ完結パッケージを生成し、完了時にエクスプローラーで出力先を表示 |
| `/api/table` | GET / PUT | `mghtable.json` 全体の取得・検証付き保存 |
| `/api/table/groups`、`/api/table/contents` | POST / PATCH / DELETE | グループ・ページ単位の追加・更新・順序移動・削除 |
| `/api/asset?path=<rel>` | GET / PUT / POST | テンプレート・コンテント・バナー等の編集可能素材（HTML / CSS / JS 等）の取得・保存・新規作成 |
| `/api/files` | GET / POST / DELETE | サイト内全ファイル一覧＋参照解析結果の取得、テンプレートからの新規ファイル作成、複数ファイルの一括削除 |
| `/api/file-content?path=<rel>` | GET | サイト内の任意テキストファイルを読み取り専用で取得（最大 2 MiB） |
| `/api/file-raw?path=<rel>` | GET | サイト内の画像ファイルを汎用ファイル閲覧ビュー用に配信 |
| `/api/assets-list` | GET | フォームサジェスト用の `template/`・`contents/` 内ファイル一覧を取得 |
| `/api/check` | POST | `check -gcr` 相当の整合性チェックを実行して構造化 JSON で返却 |
| `/api/focus` | POST | CLI（`open`）から表示中 GUI へ対象ページ・素材・設定画面への切替を通知 |
| `/api/shutdown` | POST | CLI（`stop`）からバックグラウンド起動中サーバーを安全に停止 |
| `/api/events` | GET (SSE) | ファイル変更通知およびフォーカス指示のリアルタイム配信 |
| `/preview/mgh?contentid=<id>`・`/preview/<pageid>`・`/preview/<pageid>/<contentid>` | GET | `mghcore`（通常プレビューは `writeState: true` で `runtime/data/` のカウンタ・ログ・ランキングを更新、`raw=1` は `writeState: false` の生 HTML、ファビコン未設定時は `favicon.svg` を補完）。`?device=pc\|tablet\|mobile` で表示デバイスを指定可能。フォーム状態は `mghform.js` の `sessionStorage` でクライアント保持する |
| `/preview/search?q=<query>` | GET | サイト内全文検索のプレビュー結果 HTML を返却（`writeState: false`） |
| `/preview/favicon.svg`、`/preview/favicon.ico`、`/preview/favicon.png` | GET | サイト独自ファビコンがあれば優先し、未配置時は Merge HTML メインロゴ SVG を配信 |
| `/preview/mghform.js`、`/preview/mghmenu.js`、`/preview/mghmenu.css`、`/preview/mghsearch.css`、`/preview/mghselector.css`、`/preview/mghselector.js` | GET | `mgh:FORM`・`mgh:MENU`・`mgh:SEARCH`・`mgh:SELECTOR` 用のコア内蔵外部アセット（`mghcore/assets/`）を配信 |
| `/preview/stylesw?id=<id>` | GET | ローカルプレビュー用の CSS 切替応答 |
| `/preview/raw?path=<rel>` | GET | 個別 HTML の単体プレビュー HTML を返却（`markers=0/1` で `mgh` タグ表示切替） |
| `/preview/contents/<path>`、`/preview/template/<path>` | GET | プレビュー描画に必要な静的素材を `docRoot` から配信 |

- **待受・入力制限**：`stream_socket_server` + `stream_select` によるノンブロッキングイベントループで `127.0.0.1` のみにバインドする。`Host` は `127.0.0.1` / `localhost`（ポート付き可）のみ許可（許可外は HTTP 400）。リクエストヘッダー上限は 32 KiB（HTTP 431）、本文上限は 4 MiB（HTTP 413）。
- **認証とパス保護**：書き込み・制御系 API（`POST` / `PUT` / `PATCH` / `DELETE`）は起動時生成のランダム 32 桁 hex トークン（`X-MghStudio-Token`）と同一オリジン `Origin` の検証を必須とする（不一致は HTTP 403）。編集対象ファイルは `docRoot` 配下の `template/`・`contents/` に限定し、`..`・隠しパス・シンボリックリンクを拒否する。
- **プレビュー描画と遷移保護**：結合ページプレビュー（`/preview/mgh`・`/preview/<pageid>`・`/preview/<pageid>/<contentid>`）は `MergeContext` を通常プレビュー時は `writeState: true`（`raw=1` 時は `writeState: false`）で呼び出してサイト内の `runtime/data/` を更新し、`webRoot` を `/preview` へ一時差し替え、旧 `stylesw.cgi` を `./stylesw` に変換する。公開サーバー（`mghserver`）とは異なり `filterPageAssets()` による旧広告除去は行わない。VS Code Simple Browser（入れ子 `iframe`）対応のため `X-Frame-Options` および `frame-ancestors` 制限を送出せず埋め込みを許可する。プレビュー `iframe` には `sandbox="allow-scripts allow-same-origin allow-forms allow-popups"`（トップ遷移不許可）を設定し、ブリッジスクリプトで `menu.js` の `setLocation()`・`window.open()`・`target="_top"` / `_parent`・`<a>` クリックを捕捉して `postMessage` で GUI 内のプレビュー切替とツリー連動に変換する。

## 9. モジュール構成

### 9.1 本体モジュール（`mghcore/`・`mghserver/`・`mghtool/`）

| ファイル | 主なインターフェースと責務 |
| --- | --- |
| [mghserver/public/index.php](../mghserver/public/index.php) | Web の入口（開発・標準配置用）。 |
| [mghserver/boot.php](../mghserver/boot.php) | `boot()`。5 領域分離構成（`MGH_HOME`）向けの共通起動エントリ。 |
| [mghserver/app.php](../mghserver/app.php) | `run()` と `stylesw()`。HTTP 入力制限、マルチサイトルーティング、ホスト検証、応答ヘッダー、素材配信。 |
| [mghserver/web_content.php](../mghserver/web_content.php) | 公開素材パスの検査、DOM を使った外部リソースの除去、CSP の定義。 |
| [mghtool/index.php](../mghtool/index.php) | CLI の入口。 |
| [mghtool/cli.php](../mghtool/cli.php) | 引数解釈（`--lang` 含む）、確認入出力、対象ページの決定と生成、配布コマンド呼出。 |
| [mghtool/i18n.php](../mghtool/i18n.php)・`mghtool/lang/*.php` | CLI 7 言語（`en`・`ja`・`zh-CN`・`es`・`fr`・`de`・`pt`）メッセージ辞書と翻訳ヘルパー。 |
| [mghtool/check.php](../mghtool/check.php) | グループとコンテンツの設定、親子関係の診断。 |
| [mghtool/pack.php](../mghtool/pack.php) | `Packer::packFile()`。関連素材の収集、コピー、リンク変換。 |
| [mghtool/release.php](../mghtool/release.php) | `releasePackage()`。リリースコンフィグセットから 1 フォルダ完結の公開パッケージ生成。 |
| [mghtool/serve.php](../mghtool/serve.php) | `serveServer()`。`--site`・`--host`・`--port` 指定および環境変数引き渡しによるローカル `mghserver` 起動。 |
| [mghcore/config.php](../mghcore/config.php) | `loadConfig()`。設定の探索、JSON 読み込み、プレースホルダーとパスの解決。 |
| [mghcore/mghmain.php](../mghcore/mghmain.php) | `MergeContext::mergeHtml()`。マージ状態、テンプレート・本文の解決、統一 `attr="value"` タグ展開、エラー HTML。 |
| [mghcore/mghform.php](../mghcore/mghform.php) | `renderFormTags()`。`mgh:FORM` 状態保持フォームコントロール・`type="value"`（`data-mgh-value="1"`）展開および `./mghform.js` 自動挿入。 |
| [mghcore/mghcom.php](../mghcore/mghcom.php) | ファイル I/O、グループの探索、パス解決、排他制御、診断ログ。 |
| [mghcore/mghmenu.php](../mghcore/mghmenu.php) | `renderMenus()`。各メニューの HTML と JavaScript 呼び出し。 |
| [mghcore/mghcounter.php](../mghcore/mghcounter.php) | `renderCounter()`。カウンタの読み取りと書式、状態更新時の重複判定と Cookie。 |
| [mghcore/mghreport.php](../mghcore/mghreport.php) | 日別ログの保持、アクセス集計、順位表の表示。 |
| [mghcore/mghbanner.php](../mghcore/mghbanner.php) | バナー一覧の読込、循環表示、位置の保存。 |
| [mghcore/mghsearch.php](../mghcore/mghsearch.php) | `searchSite()`・`renderSearchBox()`・`renderSearchPage()`。サイト内全文検索、検索ボックス展開、検索結果 HTML 生成。 |
| [mghcore/mghselector.php](../mghcore/mghselector.php) | `renderSelectorTags()`。`mgh:SELECTOR` ドロップダウン／ボタン UI 展開および `mghselector.css` / `mghselector.js` 自動挿入。 |
| [mghcore/assets/](../mghcore/assets/) | コア内蔵アセット：`logo.svg`（既定ファビコン）、`mghform.js`（HTML5 `sessionStorage` フォーム状態管理 JS）、`mghmenu.js`（メニューバー JS）、`mghmenu.css`（既定メニュー CSS・SVG Data URI 内蔵）、`mghsearch.css`（既定検索 CSS）、`mghsearch.js`（静的出力時のダミー検索ボックス用 JS）、`mghselector.css`（既定セレクター CSS）、`mghselector.js`（ドロップダウン切替用 JS）。 |

Web と CLI は `mghcore/bootstrap.php` を読み込み、共通の設定・ファイル処理とテンプレート展開を利用する。

### 9.2 独立ローカル GUI パッケージ（`mghstudio/`）

| ファイル | 主なインターフェースと責務 |
| --- | --- |
| [mghstudio/composer.json](../mghstudio/composer.json) | 独立パッケージ定義（PHP 8.3 以上、外部依存なし）。 |
| [mghstudio/conf/mghstudio.json](../mghstudio/conf/mghstudio.json) | `mghstudio` 固有の設定（`server`・`watch`・`workspace`〔`sitesDir` / `upperLevelAccess`〕・専用 `log`・`lock`）。 |
| [mghstudio/index.php](../mghstudio/index.php) | CLI 入口（`serve` / `stop` / `open` / `init` / `pack` / `unpack`、`resolveSiteDir()`、`resolveMghRoot()`）。 |
| [mghstudio/src/SiteStore.php](../mghstudio/src/SiteStore.php) | サイト設定・管理テーブル・HTML 素材の読込・型検証・アトミック保存、`check -gcr` 構造化診断、`mghcore`（通常プレビューは `writeState: true`、`raw=1`・検索時は `writeState: false`）によるプレビュー生成と遷移保護ブリッジ。 |
| [mghstudio/src/HttpServer.php](../mghstudio/src/HttpServer.php) | `127.0.0.1` 専用のノンブロッキング HTTP / SSE サーバー、ファイル監視、Simple Browser 対応ヘッダーと制御トークン検証。 |
| [mghstudio/src/Packager.php](../mghstudio/src/Packager.php) | サイトパッケージの初期化（`init`）および標準 ZIP 作成・展開（`pack` / `unpack`、`zlib` のみで動作）。 |
| [mghstudio/src/ReleaseStore.php](../mghstudio/src/ReleaseStore.php) | リリースコンフィグセット（`mghstudio/conf/releases/*.json`）の CRUD 管理、`mghtool release` 呼び出し、完了時のエクスプローラー自動表示。 |
| [mghstudio/src/RuntimeState.php](../mghstudio/src/RuntimeState.php) | 起動中サーバーのポート・PID・制御トークン管理。 |
| [mghstudio/public/index.html](../mghstudio/public/index.html) / `app.css` / `app.js` / `i18n.js` / [logo.svg](../mghstudio/public/logo.svg) / `vendor/ace/` | ビルド不要の 3 ペイン GUI、同梱 Ace Editor 資産、Merge HTML Studio ロゴ（ページ一覧／ファイル一覧タブ・詳細＆参照リンク・プレビュー／Ace Editor ソース編集／汎用ファイル閲覧・2 タブ設定画面・リリース管理ビュー・7 言語 UI・診断パネル・SSE 自動リフレッシュ・Dirty 競合保護）。 |
| [mghstudio/tests/run.php](../mghstudio/tests/run.php) | `mghstudio` 専用の自動テストスイート。 |
| [.vscode/tasks.json](../.vscode/tasks.json) | VS Code 用の起動・バックグラウンド起動・停止・`check -gcr` タスク定義。 |

## 10. 既知の条件と受入確認

同梱サイト（`sites/reference/`・`sites/tutorial/`）の管理テーブルはいずれも `php mghtool/index.php check -gcr --site=./sites/<サイト名>` でエラー 0 件（`route is right`）となる状態を維持する。

`pageid` が未設定または `contents` が空のレコードは `check -c`（`E102`・`E108`）で診断し、ページ生成、メニュー、集計から除外する。グループ定義は引き続き参照する。

製造後の確認では次の入出力を照合する。状態を更新する項目は一時ディレクトリに専用の設定と素材を置き、出力と状態ファイルも確認する。

Web・CLI・状態形式の回帰テストは `php tests/run.php` で、独立 GUI パッケージのテストは `php mghstudio/tests/run.php` で実行する。

| 確認項目 | 期待結果 |
| --- | --- |
| 依存関係と設定読込 | PHP と必要な拡張を有効にし、リポジトリ直下で `php mghtool/index.php version` が設定・テーブルのバージョンを表示する。`MGH_CONFIG` を設定すると、指定した設定を読み込む。 |
| Web の入力と公開設定 | `P/mgh`（同名パラメータは末尾値）がクリーン URL（`P/<pageid>` / `P/<pageid>/<contentid>`）へ 301 リダイレクトし、`stylesw` の同名 `id` は先頭を採用する。許可外ホストは 400、POST は 405、入力上限超過は 413・414・400。公開先は HTTPS、動的ルートのレート超過は 429。 |
| Web の状態と素材 | ページ表示で状態ファイルが更新されず、旧外部スクリプトが応答から除かれる。公開用 CSS・画像・SVG（専用 CSP 付き）・ZIP は取得でき、非公開側の素材とテンプレート HTML は 404。 |
| Web の表示・異常系 | トップ入口は 302、登録済みページは UTF-8 HTML、指定 CSS は UTF-8 CSS。テンプレートが解決できない場合は 200 と `E01001`、存在しない素材は 404。 |
| HTML の共通処理 | 同じテンプレートとコンテンツを取り込める。範囲マーカー（`mgh-st:` / `mgh-ed:`）と置換タグ（`mgh:`）が大文字・小文字を問わず動作し、`<!-- mgh:CONTENT type="url" target="..." -->` は動的表示と静的出力でそれぞれの形式になる。不存在の部品と形式不一致の結果を区別して確認する。`mgh:FORM`（入力コントロールおよび `type="value"`）で `mghform.js` の `sessionStorage` による保持・復元、`state` による画面間共有、`textContent` 安全反映（XSS 対策）および動的・静的双方での動作、`mgh:SEARCH` / `mgh:SELECTOR` の展開を確認する。 |
| CLI の検査・生成 | `check -gcr` の各検査と `--lang` / `-l` による 7 言語表示切替を実行できる。単一・グループ・全件の生成順、`-p` の参照先、`-c` の削除範囲、確認の取り消しと終了コードを確認する。 |
| 状態管理 | 同じ訪問の再加算抑止、日替わり、ログ保持と順位集計、バナーの周回、ロック取得に失敗したときの挙動を確認する。 |
| 旧版との互換性 | 既存テンプレートのメニュー・CSS・JavaScript が利用でき、比較対象の状態ファイルを読み込めることを確認する。 |
| GUI 独立動作とサイトパッケージ | 既存 `php tests/run.php` に影響せず、`mghstudio` の `serve`（フォアグラウンド / `--daemon`）・`stop`・`open`・`init`・`pack`・`unpack` が動作し、`sites/` 構成および展開先パッケージで利用できること。 |
| GUI 画面・編集・遷移保護 | 左上ツリー選択で右側結合ページと左下詳細が表示され、テンプレート・コンテント・バナーリンクからプレビュー／ソース編集／分割表示が切替可能であること。`mghsite.json`・`mghstudio.json`（2 タブ）および `mghtable.json` のフォーム編集と保存時自動 `check -gcr`、プレビュー内メニュー遷移による親画面上書き防止を確認する。 |
| リリース管理・公開パッケージ | `mghstudio` でリリースコンフィグセット（`mghstudio/conf/releases/<name>.json`）を作成・編集でき、`mghtool release`（CLI および `POST /api/releases/build`）で生成した 1 フォルダ完結パッケージがそのまま `mghserver` で起動・配信できることを確認する。 |
| VS Code 連携と自動リフレッシュ | 外部ブラウザーおよび VS Code の `Simple Browser: Show` で入れ子 `iframe` が正常表示され、GUI 編集・VS Code チャットの直接編集・外部保存のいずれでも自動リフレッシュ（未保存時は競合警告バナー）されることを確認する。 |

旧版からの移行記録と Perl の元コメントは、リポジトリ直下で `git show a1b8cef:docs/migration.md` と `git show a1b8cef:docs/original-comments.md` を実行すると参照できる。
