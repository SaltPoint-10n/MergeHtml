# 設定ファイル仕様書 (config-spec)

Merge HTML の設定は、目的に応じて以下の **基本 3 種類＋リリースコンフィグセット（計 4 種類の UTF-8 JSON ファイル）** にて管理します。

- `conf/mghsystem.json` および `conf/mghtool.json` は廃止しました。
  - システムバージョン・設定フォーマットバージョンは [mghcore/config.php](../mghcore/config.php) の PHP 定数（`MGH_SYSTEM_VER = '2.1.0'`, `MGH_CONFIG_VER = '2.1.0'`, `MGH_COMPAT_CONFIG_VERS = ['2.0.0']`）で管理します。
  - `mghtool` は設定ファイルを持たず、起動パラメータ（`--site`・`--output`/`-o`・`--encode`/`-e`・`--lang`/`-l`）と既定値（出力先: カレント `./html`、文字コード: `UTF-8`、表示言語: `en`）で完結します。
- **すべての設定 JSON には、先頭に `"configVer": "2.1.0"` を必須記載**します（後方互換として旧バージョン `"2.0.0"` も `MGH_COMPAT_CONFIG_VERS` 経由でそのまま読み込み可能）。サポート外バージョンまたは未記載の場合はエラーとして読み込みを拒否します。
- 設定キーおよび設定値内のプレースホルダー（`${docRoot}`・`${webRoot}`・`${dataDir}`・`${template}`）はすべて **camelCase** に統一しています。

| 種別 | 配置ファイル | 役割 |
| --- | --- | --- |
| 1. `mghserver` 設定 | `conf/mghserver.json`（ローカル用）<br/>`<MGH_HOME>/conf/mghserver.json`（公開用） | 単体で `mghserver` 起動を完結させるサーバー設定（オリジン・配備サイト参照・ログ・排他ロック） |
| 2. `mghstudio` 設定 | `mghstudio/conf/mghstudio.json` | ローカル GUI の内蔵サーバー・監視間隔・参照サイトディレクトリ・専用ログ・排他ロック（完全独立） |
| 3. サイト固有設定 | `sites/<サイト名>/conf/mghsite.json` | ホスト・ポートを持たないサイト固有設定（`endpoint`・`topPage`・テンプレート・パス変換・置換・カウンタ・バナー・ランキング） |
| 4. リリースコンフィグセット | `mghstudio/conf/releases/<name>.json` | `mghstudio` で管理する公開先別設定。`mghtool release` へ渡して 1 フォルダ公開パッケージを生成 |

### 運用フローとディレクトリ構成

```mermaid
flowchart LR
  SITE["sites/<site>/conf/mghsite.json<br/>(site.endpoint + テンプレート/パス/カウンタ等)<br/>※ホスト・ポートなし / 唯一の真実"]

  subgraph Studio["ローカル編集・リリース管理 (mghstudio)"]
    MS["mghstudio/conf/mghstudio.json<br/>(server / watch / workspace / log / lock)"]
    REL["mghstudio/conf/releases/<name>.json<br/>(公開先コンフィグセット)"]
    MS --> SITE
  end

  subgraph LocalServer["ローカル表示確認 (mghserver)"]
    LS["conf/mghserver.json<br/>(ローカル用: server.origin + server.siteDir + log / lock)<br/>※serve --site で一時上書き可"]
    LS --> SITE
  end

  subgraph Tool["CLI ツール (mghtool)"]
    CLI["設定ファイルなし<br/>merge / check / serve / release"]
    CLI --> SITE
    REL --> CLI
  end

  subgraph ProdPkg["公開リリースパッケージ (1フォルダ完結)"]
    PS["dist/<name>/conf/mghserver.json"]
    PSITE["dist/<name>/sites/<site>/conf/mghsite.json"]
    CLI --> PS
    CLI --> PSITE
    PS --> PSITE
  end
```

```text
MergeHtml/
├─ conf/
│  ├─ mghserver.json          # ローカル確認用 mghserver 設定（単体完結）
│  └─ nginx-public.conf.example
├─ mghstudio/
│  └─ conf/
│     ├─ mghstudio.json       # mghstudio 基本設定（内蔵サーバー・監視・sitesDir・専用ログ/ロック）
│     └─ releases/            # 公開先別リリースコンフィグセット（複数作成可能）
│        └─ <name>.json
├─ mghtool/                   # 設定ファイルなし（起動パラメータ完結）
└─ sites/
   └─ <サイト名>/
      └─ conf/
         ├─ mghsite.json      # サイト固有設定（endpoint / topPage / webAssetRoot を統合）
         └─ mghtable.json     # 管理テーブル
```

### 読み込み順序・`siteDir` 解決・環境変数・プレースホルダー展開

- [mghcore/config.php](../mghcore/config.php) の `loadConfig()` は、サーバー設定（`mghserver.json` または `selectServerSite()` の解決結果）と対象サイトの `conf/mghsite.json` を読み込み、階層 JSON をコア描画エンジン用の内部配列へ正規化します。
- **`siteDir` の単一／親フォルダ自動判別**：`mghserver.json` の `server.siteDir` および `mghtool serve --site=<dir>` では、直下に `conf/mghsite.json` がある場合は**単一サイト**、直下になく子ディレクトリ `<child>/conf/mghsite.json` がある場合は**親フォルダ内の全サイト**を自動検出して同時配信します。
- 各サイトの公開 URL（`webRoot`）は `origin` ＋ `conf/mghsite.json` の `site.endpoint` から自動構築します（拡張形式 `sites[]` で `endpoint` を明示指定した場合のみ上書き）。
- 相対パスは各設定 JSON の配置ディレクトリを基準に解決します（`${docRoot}`・`${dataDir}` を含む値は先に該当変数を展開。旧大文字表記 `${DOC_ROOT}`・`${WEB_ROOT}`・`${DATA_DIR}`・`${TEMPLATE}` も互換展開）。
- 主な環境変数：`MGH_HOME`（`conf/mghserver.json` 探索基準）・`MGH_SERVER_CONFIG`・`MGH_SERVER_ORIGIN`・`MGH_SITE_DIR`・`MGH_SITE_CONFIG`・`MGH_CONFIG`・`MGH_DOC_ROOT`・`MGH_DATA_DIR`。`mghstudio` 専用として `MGH_ROOT`（`--mgh-root` 省略時の Merge HTML ルート指定）・`MGH_STUDIO_NO_EXPLORER`（リリース完了後のエクスプローラー自動起動抑止）も利用できます。
- **永続データの分離（`dataDir`）**：`dataDir` を指定すると、サイト設定内の既定状態パス（`<docRoot>/runtime/data/...`・`locks`・`log/...`）が自動的に `dataDir` 配下へリマップされます。複数サイト親フォルダ指定時は `<dataDir>/<サイト名>` が自動割り当てされます。

---

## 1. `mghserver` 設定（`conf/mghserver.json`）

ローカル確認用（リポジトリ格納）と公開用（リリース時に生成）は同じ基本スキーマを持ちます。

### 基本形式（単一サイト／同一ホスト複数サイト公開）

| カテゴリ | キー | 型 / 必須 | 設定例 | 用途・注意事項 |
| --- | --- | --- | --- | --- |
| ルート | `configVer` | string / 必須 | `"2.1.0"` | 設定スキーマバージョン（`MGH_CONFIG_VER` `"2.1.0"` または互換 `"2.0.0"`）。 |
| `server` | `origin` | string / 必須 | `"http://127.0.0.1:5000"` | 公開先オリジン（スキーム＋ホスト＋任意ポート）。 |
| `server` | `siteDir` | string / 必須 | `"../sites"` | 単一サイトフォルダまたは複数サイト格納親フォルダ。 |
| `server` | `dataDir` | string / 任意 | `"../data"` | 永続データルート（省略時は各サイト内 `runtime/`）。 |
| `server` | `upperLevelAccess` | boolean / 任意 | `false` | `docRoot` 外の参照許可フラグ（省略時は `false`）。 |
| `log` | `file` | string / 任意 | `""`（公開例 `"../logs/mghserver.log"`） | 診断ログ出力先（空文字または省略で無効）。 |
| `log` | `maxSize` | integer / 任意 | `1024000` | ログローテーション閾値（バイト、省略時は `1024000`）。 |
| `lock` | `dir` | string / 任意 | `"${docRoot}/runtime/locks"`（公開例 `"${dataDir}/locks"`） | 排他ロックディレクトリ（省略時は `"${docRoot}/runtime/locks"`）。 |
| `lock` | `retryCount` | integer / 任意 | `50` | ロック取得再試行回数（`0` 以上、省略時は `50`）。 |
| `lock` | `waitTime` | number / 任意 | `0.2` | 再試行待機時間（秒、省略時は `0.2`）。 |
| `lock` | `timeOut` | number / 任意 | `10` | ロック取得タイムアウト（秒、省略時は `10`）。 |

#### 記述例（ローカル確認用：`conf/mghserver.json`）

```json
{
  "configVer": "2.1.0",
  "server": {
    "origin": "http://127.0.0.1:5000",
    "siteDir": "../sites",
    "upperLevelAccess": false
  },
  "log": {
    "file": "",
    "maxSize": 1024000
  },
  "lock": {
    "dir": "${docRoot}/runtime/locks",
    "retryCount": 50,
    "waitTime": 0.2,
    "timeOut": 10
  }
}
```

#### 記述例（公開用基本形式：`MGH_HOME/conf/mghserver.json`）

```json
{
  "configVer": "2.1.0",
  "server": {
    "origin": "https://example.sakura.ne.jp",
    "siteDir": "../sites",
    "dataDir": "../data",
    "upperLevelAccess": false
  },
  "log": {
    "file": "../logs/mghserver.log",
    "maxSize": 1024000
  },
  "lock": {
    "dir": "${dataDir}/locks",
    "retryCount": 50,
    "waitTime": 0.2,
    "timeOut": 10
  }
}
```

### 拡張形式（`sites` 配列：複数ドメイン・`endpoint` 上書き・メンテナンス停止）

`sites` 配列を記述すると、サイト単位で `id`（任意：省略時は `siteDir` の末尾ディレクトリ名）・`enabled`（`false` で HTTP 503）・`default`（任意：同一ホストにつき最大 1 サイト。`true` のサイトはルート `/` および `/favicon.ico` へのアクセス時に既定サイトとして選択され、`/<endpoint>/top` へ `302` リダイレクト）・`origin`・`siteDir`（必須）・`dataDir`・任意 `endpoint` 上書きを指定できます。拡張形式でも `server.origin`・`server.dataDir` を共通既定値として定義でき、`sites[]` 側で省略時は `server.origin` や `<server.dataDir>/<id>` へフォールバック継承されます。各サイトの詳細設定は常に `siteDir/conf/mghsite.json` を直接参照します。

```json
{
  "configVer": "2.1.0",
  "server": {
    "upperLevelAccess": false
  },
  "sites": [
    {
      "id": "tutorial",
      "enabled": true,
      "origin": "https://example.sakura.ne.jp",
      "siteDir": "../sites/tutorial",
      "dataDir": "../data/tutorial"
    },
    {
      "id": "reference",
      "enabled": true,
      "origin": "https://docs.example.com",
      "siteDir": "../sites/reference",
      "dataDir": "../data/reference",
      "endpoint": ""
    }
  ],
  "log": {
    "file": "../logs/mghserver.log",
    "maxSize": 1024000
  },
  "lock": {
    "dir": "${dataDir}/locks",
    "retryCount": 50,
    "waitTime": 0.2,
    "timeOut": 10
  }
}
```

---

## 2. `mghstudio` 設定（`mghstudio/conf/mghstudio.json`）

`mghstudio` 専用の基本設定です（`mghserver.json` には一切依存しません）。

| カテゴリ | キー | 型 / 必須 | 設定例 | 用途・注意事項 |
| --- | --- | --- | --- | --- |
| ルート | `configVer` | string / 必須 | `"2.1.0"` | 設定スキーマバージョン（互換 `"2.0.0"` 可）。 |
| `server` | `host` | string / 必須 | `"127.0.0.1"` | 待受ホスト（セキュリティ保護のため `127.0.0.1` 固定）。 |
| `server` | `port` | integer / 必須 | `5173` | CLI `--port` 省略時の既定待受ポート（`1024`〜`65535`）。 |
| `server` | `autoPort` | boolean / 必須 | `true` | ポート使用中時に空きポートを自動採番するかどうか。 |
| `server` | `openBrowser` | boolean / 必須 | `false` | `serve` 起動時に既定ブラウザーを自動表示するかどうか。 |
| `watch` | `intervalMs` | integer / 必須 | `250` | ファイル監視周期（ミリ秒、`50`〜`10000`）。 |
| `watch` | `debounceMs` | integer / 必須 | `200` | 変更集約デバウンス時間（ミリ秒、`0`〜`5000`）。 |
| `workspace` | `sitesDir` | string / 必須 | `"../../sites"` | サイトパッケージ群の格納ディレクトリ（`mghstudio.json` 基準相対パス）。 |
| `workspace` | `upperLevelAccess` | boolean / 必須 | `false` | `docRoot` 外の参照許可フラグ。 |
| `log` | `file` | string / 任意 | `""` | `mghstudio` 専用診断ログ出力先（空文字で無効）。 |
| `log` | `maxSize` | integer / 必須 | `1024000` | `mghstudio` 専用ログローテーション閾値（バイト、`1024` 以上）。 |
| `lock` | `dir` | string / 必須 | `"${docRoot}/runtime/locks"` | `mghstudio` 専用排他ロックディレクトリ。 |
| `lock` | `retryCount` | integer / 必須 | `50` | ロック取得再試行回数（`0` 以上）。 |
| `lock` | `waitTime` | number / 必須 | `0.2` | 再試行待機時間（秒、`0` 以上）。 |
| `lock` | `timeOut` | number / 必須 | `10` | ロック取得タイムアウト（秒、`1` 以上）。 |

#### 記述例（`mghstudio/conf/mghstudio.json`）

```json
{
  "configVer": "2.1.0",
  "server": {
    "host": "127.0.0.1",
    "port": 5173,
    "autoPort": true,
    "openBrowser": false
  },
  "watch": {
    "intervalMs": 250,
    "debounceMs": 200
  },
  "workspace": {
    "sitesDir": "../../sites",
    "upperLevelAccess": false
  },
  "log": {
    "file": "",
    "maxSize": 1024000
  },
  "lock": {
    "dir": "${docRoot}/runtime/locks",
    "retryCount": 50,
    "waitTime": 0.2,
    "timeOut": 10
  }
}
```

---

## 3. サイト固有設定（`sites/<サイト名>/conf/mghsite.json`）

ホスト名・ポート番号を持たず、ローカル編集・ローカル確認・本番公開のすべてでそのまま共有します。

| カテゴリ | キー | 型 / 必須 | 設定例 | 用途・注意事項 |
| --- | --- | --- | --- | --- |
| ルート | `configVer` | string / 必須 | `"2.1.0"` | 設定スキーマバージョン（互換 `"2.0.0"` 可）。 |
| `site` | `endpoint` | string / 必須 | `"/sample"` | サイトの URL パスプレフィックス（ドメインルート時は `""`）。 |
| `site` | `topPage` | string / 必須 | `"/index.html"` | エンドポイント基準のトップページパス。 |
| `site` | `docRoot` | string / 必須 | `".."` | `contents/`・`template/` を置くサイトルート（`MGH_DOC_ROOT` で上書き可）。 |
| `site` | `webAssetRoot` | string / 任意 | `""` | 公開素材ルート（空文字時は `docRoot`）。 |
| `site` | `tableFile` | string / 任意 | `"mghtable.json"` | 管理テーブル JSON（省略時は同ディレクトリの `mghtable.json`）。 |
| `site` | `template` | string / 必須 | `"./template/sample"` | `docRoot` 基準の PC／既定テンプレートディレクトリ（`${template}` に展開）。 |
| `site` | `templateTablet` | string / 任意 | `""` | タブレット向けテンプレートディレクトリ基準パス（v2.1.0 追加。省略時は PC テンプレートへフォールバック）。 |
| `site` | `templateMobile` | string / 任意 | `""` | モバイル向けテンプレートディレクトリ基準パス（v2.1.0 追加。省略時はタブレット → PC テンプレートへフォールバック）。 |
| `site` | `defaultTitle` | string / 必須 | `"サンプルサイト"` | 既定タイトル（空文字時はテンプレートの `<title>`）。 |
| `site` | `docTypeRule` | string / 任意 | `"^<!DOCTYPE html>$"` | 取り込む本文先頭行の PCRE2 正規表現（空文字で無効）。 |
| `site` | `writeState` | boolean / 任意 | `true` | Web 公開時のアクセスカウンタ・バナー位置・日別アクセスログ・アクセス集計の自動更新を有効にする。`false` にするとアクセスカウンタの加算やアクセス集計が行われない（保存済みデータの読み取り表示のみ）。 |
| `responsive` | `enabled` / `tabletMaxWidth` / `mobileMaxWidth` | bool / int / int（任意・v2.1.0） | `true` / `1024` / `767` | レスポンシブ CSS ブレイクポイント設定（旧 `2.0.0` では既定値を自動適用）。Mobile（`<= mobileMaxWidth`）・Tablet（`mobileMaxWidth + 1`〜`tabletMaxWidth`）・PC（`> tabletMaxWidth`）の境界を定義する（`mobileMaxWidth < tabletMaxWidth`）。 |
| `pathConvert` | `img` / `background` / `href` / `url` / `absolute` | boolean / 必須 | `true` / `true` / `true` / `true` / `false` | HTML 属性・CSS `url()` のパス変換と相対/絶対出力制御。 |
| `replaceWord` | `<正規表現>: <置換文字列>` | object / 任意 | `{}` | 全タグ展開後の正規表現置換辞書（値の HTML 特殊文字はエスケープ）。 |
| `counter` | `file` / `useCookie` / `ipRestriction` / `commaSeparate` / `fixedNumber` | string / bool×3 / int（すべて必須） | `"../runtime/data/counter.dat"` 等 | アクセスカウンタ状態ファイル・重複防止・書式設定（`fixedNumber` は `0` 以上の整数）。 |
| `banner` | `counterFile` | string / 必須 | `"../runtime/data/banner_counter.dat"` | ローテーションバナー表示位置ファイル。 |
| `accessReport` | `logFile` / `logCount` / `reportFile` / `sumDays` / `excludeContents` | string（任意） / int（任意*） / string（任意） / int（任意） / string[]（必須） | `"../runtime/data/access_%s.log"`, `31`, `["top"]` 等 | 日別アクセスログ・`(pageid, contentid)` 単位の累積ランキング集計・除外対象（`pageid` または `pageid/contentid`）配列。`logCount`・`sumDays` は `1` 以上（`*` `logFile` が空でない場合は `logCount` 必須）。 |

#### 記述例（`sites/<サイト名>/conf/mghsite.json`）

```json
{
  "configVer": "2.1.0",
  "site": {
    "endpoint": "/reference",
    "topPage": "/index.html",
    "docRoot": "..",
    "webAssetRoot": "",
    "tableFile": "mghtable.json",
    "template": "./template/reference",
    "templateTablet": "",
    "templateMobile": "",
    "defaultTitle": "Merge HTML リファレンス",
    "docTypeRule": "^<!DOCTYPE html>$",
    "writeState": true
  },
  "responsive": {
    "enabled": true,
    "tabletMaxWidth": 1024,
    "mobileMaxWidth": 767
  },
  "pathConvert": {
    "img": true,
    "background": true,
    "href": true,
    "url": true,
    "absolute": false
  },
  "replaceWord": {},
  "counter": {
    "file": "../runtime/data/counter.dat",
    "useCookie": true,
    "ipRestriction": true,
    "commaSeparate": true,
    "fixedNumber": 9
  },
  "banner": {
    "counterFile": "../runtime/data/banner_counter.dat"
  },
  "accessReport": {
    "logFile": "../runtime/data/access_%s.log",
    "logCount": 31,
    "reportFile": "../runtime/data/access_report.dat",
    "sumDays": 7,
    "excludeContents": ["top"]
  }
}
```

---

## 4. リリースコンフィグセット（`mghstudio/conf/releases/<name>.json`）

`mghstudio` の「リリース」ビューで公開先ごとに複数管理し、`php mghtool/index.php release --config=<path>` へ渡して動的サーバー用 1 フォルダ完結パッケージ（`release.type: "dynamic"`）または静的 HTML 出力（`release.type: "static"`）を生成するための設定ファイルです。

| カテゴリ | キー | 型 / 必須 | 設定例 | 用途・注意事項 |
| --- | --- | --- | --- | --- |
| ルート | `configVer` | string / 必須 | `"2.1.0"` | 設定スキーマバージョン（互換 `"2.0.0"` 可）。 |
| `release` | `name` / `type` / `description` / `outputDir` / `httpsRedirect` | string（GUI 必須・CLI 任意） / string（任意） / string（任意） / string（任意） / boolean（任意・動的時） | `"sakura-prod"`, `"dynamic"` \| `"static"`, `"../../../dist/sakura-prod"`, `true` | コンフィグセット名（`[A-Za-z0-9._-]+`、CLI 省略時はファイル名）・出力形式（`"dynamic"` または `"static"`、省略時は `"dynamic"`）・メモ・既定出力先（省略時は `dist/<name>`）・`.htaccess` HTTPS 転送有無（動的時のみ。CLI 省略時 `false`、Studio 保存時既定 `true`）。 |
| `server`（動的時） | `origin` / `dataDir` / `upperLevelAccess` | string（条件付き必須） / string（任意） / boolean（任意） | `"https://example.sakura.ne.jp"`, `"../data"`, `false` | 公開先オリジン（全 `sites[]` に個別 `origin` がない場合は必須）・永続データルート（既定 `"../data"`）・上位階層アクセス制御（既定 `false`）。 |
| `sites[]`（動的時） | `siteDir` / `enabled` / `default`（任意） / `id`（任意） / `endpoint`（任意） / `origin`（任意） | string（必須） / boolean（任意） / boolean（任意） / string（任意） / string（任意） / string（任意） | `"../../../sites/tutorial"`, `true`, `true`, `""` | 公開対象サイト一覧。`enabled` 省略時は `true`、`default` は同一ホストにつき最大 1 サイトまで `true` 指定可（ルート `/` アクセス時にそのサイトへリダイレクト、省略時・既定なし時は 404）、`id`（CLI 対応・`[A-Za-z0-9._-]+`）省略時は `siteDir` 末尾名、`endpoint` 省略時は各サイトの `mghsite.json` を参照。 |
| `log`（動的時） | `file` / `maxSize` | string（任意） / integer（任意） | `"../logs/mghserver.log"` / `1024000` | 公開用 `mghserver.json` へ出力する診断ログ設定（既定 `"../logs/mghserver.log"` / `1024000`、Studio 保存時は `1024` 以上）。 |
| `lock`（動的時） | `dir` / `retryCount` / `waitTime` / `timeOut` | string / int / num / num（すべて任意） | `"${dataDir}/locks"` 等 | 公開用 `mghserver.json` へ出力する排他ロック設定（既定 `"${dataDir}/locks"` / `50` / `0.2` / `10`）。 |
| `static`（静的時） | `pack` / `clear` / `sites[]`（`siteDir`, `mode`, `groupId`, `targetId`） | boolean（任意） / boolean（任意） / array（必須） | `pack: true`, `clear: false`, `sites: [{ siteDir: "../../../sites/reference", mode: "all" }]` | 静的 HTML 出力（`mghtool merge` 相当）の共通オプション（`-p` 参照素材パック既定 `true`、`-c` 出力先事前クリア既定 `false`）と、サイト別設定一覧（`"all"`=`-a` / `"group"`=`-g` / `"target"`=単一ページまたは `pageid/contentid`）。出力先は常に `<outputDir>/<サイト名>/` 配下へ生成される。 |

> [!NOTE]
> - `sites[]` 内の `endpoint` を省略した場合は対象サイトの `conf/mghsite.json` の `site.endpoint` がそのまま使われ、明示指定した場合（例：`""` でドメインルート公開）はその値で公開用 `mghserver.json` 側の上書き設定を出力します。
> - **バージョン互換**: 現在の最新設定バージョンは `2.1.0` です。互換対象として旧バージョン `2.0.0` の設定ファイルもそのまま読み込み・編集・配信できます（`mghstudio` では旧バージョンを開いた際に `2.1.0` への変換確認を表示します）。
> - **`mghsite.json`（v2.1.0 追加）**: `site.templateTablet` / `site.templateMobile`（デバイス別テンプレート基準パス）、および `responsive` セクション（`enabled`: boolean、`tabletMaxWidth`: int 既定 `1024`、`mobileMaxWidth`: int 既定 `767`、`mobileMaxWidth < tabletMaxWidth`）を追加しました。
> - `mghtool release` が生成する `conf/mghserver.json` は、全サイトが `enabled: true`・`default` 指定なし・`endpoint` 上書きなし・`origin` 同一の場合は**基本形式**、それ以外は**拡張形式（`sites[]`）**を自動選択して出力します。

#### 記述例（`mghstudio/conf/releases/sakura-prod.json`）

```json
{
  "configVer": "2.1.0",
  "release": {
    "name": "sakura-prod",
    "type": "dynamic",
    "description": "さくらのレンタルサーバ本番公開用",
    "outputDir": "../../../dist/sakura-prod",
    "httpsRedirect": true
  },
  "server": {
    "origin": "https://example.sakura.ne.jp",
    "dataDir": "../data",
    "upperLevelAccess": false
  },
  "sites": [
    {
      "siteDir": "../../../sites/tutorial",
      "enabled": true,
      "endpoint": ""
    },
    {
      "siteDir": "../../../sites/reference",
      "enabled": true
    }
  ],
  "log": {
    "file": "../logs/mghserver.log",
    "maxSize": 1024000
  },
  "lock": {
    "dir": "${dataDir}/locks",
    "retryCount": 50,
    "waitTime": 0.2,
    "timeOut": 10
  }
}
```
