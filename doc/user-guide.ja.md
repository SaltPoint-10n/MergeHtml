# Merge HTML 利用ガイド

Merge HTML（2.1.0）の詳細な設定方法、管理テーブル（`mghtable.json`）の記述方法、1 ページ作成チュートリアル、`mgh` タグ一覧、CLI（`mghtool`）・GUI（`mghstudio`）・公開手順をまとめた利用ガイドです。

> [!TIP]
> 初めて触る方・PHP 未導入の PC で試したい方は、まず [README.ja.md](../README.ja.md) の「クイックスタート（ポータブル ZIP 版）」から始めるのが最も簡単です。

---

## 1. 開発環境でのインストール

PHP 8.3 以上が必要です。Web 表示では `dom` 拡張・`mbstring` 拡張を有効にし、リポジトリのルートで [Composer](https://getcomposer.org/) を実行して HTML5 パーサーを導入します。

```sh
composer install --no-dev
```

CLI は `iconv` 拡張、`mghstudio` は標準のソケット・`zlib` 拡張を使用します。状態ファイルを扱う環境では、CLI と Web の PHP 設定で `date.timezone` を揃えます（日本時間で運用する場合は `Asia/Tokyo`）。

リポジトリのルートで次のコマンドを実行して動作を確認します。

```sh
php mghtool/index.php version
```

---

## 2. 設定とファイルの配置

Merge HTML の設定は、目的に応じて **基本 3 種類＋リリースコンフィグセット（計 4 種類）の UTF-8 JSON ファイル** に分離しています。すべての設定 JSON には先頭に **`"configVer": "2.1.0"`** を必須記載します（後方互換として旧 `"2.0.0"` もそのまま読み込み可能。未記載・サポート外バージョンはエラーになります）。

| 種別 | 既定の配置場所 | 主な設定内容 |
| --- | --- | --- |
| `mghserver` 設定 | `conf/mghserver.json`（ローカル用）<br/>`<MGH_HOME>/conf/mghserver.json`（公開用） | 単体で起動完結するサーバー設定（`server.origin`・`server.siteDir`・`server.dataDir`・`log`・`lock`、拡張形式で `sites[]`） |
| `mghstudio` 設定 | `mghstudio/conf/mghstudio.json` | ローカル GUI の内蔵サーバー・監視間隔・`workspace.sitesDir`・専用ログ・ロック |
| サイト固有設定 | `sites/<サイト名>/conf/mghsite.json`<br/>（同梱: `sites/reference`・`sites/tutorial`） | ホスト・ポートを持たないサイト固有設定（`site.endpoint`・`topPage`・テンプレート／レスポンシブ設定・パス変換・置換・カウンタ・バナー・ランキング） |
| リリースコンフィグセット | `mghstudio/conf/releases/<name>.json` | 公開先ごとの設定（`mghstudio` で管理し、`mghtool release` で動的 1 フォルダパッケージまたは静的 HTML を生成） |

ページとメニュー階層の定義は `sites/<サイト名>/conf/mghtable.json` に配置します。JSON、テンプレート、本文は UTF-8 で保存します。

### 設定ファイルの読み込みと上書き

- `mghserver` は `mghserver.json` と対象サイトの `conf/mghsite.json` を直接参照して起動します。`server.siteDir`（および `mghtool serve --site=<dir>`）には **単一サイトフォルダ** と **複数サイト格納親フォルダ** のどちらも指定でき、各サイトの公開 URL（`webRoot`）は `server.origin` + `site.endpoint` から自動構築されます。
- `dataDir`（または環境変数 `MGH_DATA_DIR`）を指定すると、状態ファイル（`runtime/data/`・`runtime/locks/` 等）をサイト本体から分離して永続化できます。
- `mghtool` は設定ファイルを持たず、起動パラメータ（`--site`・`--output`/`-o`・`--encode`/`-e`・`--lang`/`-l`）と既定値（出力先: カレント `./html`、文字コード: `UTF-8`、表示言語: `en`）で完結します。
- `mghstudio` は `mghstudio/conf/mghstudio.json` の `workspace.sitesDir` と各サイトの `conf/mghsite.json` だけで独立動作します。

各カテゴリの詳細なキー仕様・環境変数は [設定ファイル仕様書](config-spec.ja.md) を参照してください。

### 管理テーブル（`mghtable.json`）

`mghtable.json` にはテーブルのバージョン `version`（例 `"2.1.0"`）、メニュー階層を定義する配列 **`groups`**、ページとコンテンツパターンを定義する配列 **`pages`** を指定します。`pages` の並び順は、同じグループ内のメニュー一覧と前後ページの順番になります。

#### グループ（`groups`）

`level` はルートから数えたメニューの階層です。`groups` の先頭に `level` が `0`、`groupid` が `root` のレコードを 1 件置きます。`root` の直下は `1`、その子は `2`、さらにその子は `3` です。各グループの `parent` には、1 つ上の階層にある親の `groupid` を指定します。すべてのグループが `parent` をたどって `root` に届くように構成します。

```text
root (level 0)
├─ group1 (level 1)
│  ├─ group11 (level 2)
│  └─ group12 (level 2)
└─ group2 (level 1)
   ├─ group21 (level 2)
   └─ group22 (level 2)
      ├─ group221 (level 3)
      └─ group222 (level 3)
```

この例では `group221` を `{"level": 3, "groupid": "group221", "parent": "group22"}` と定義します。`groups` 配列には図を上から読む順にレコードを置きます。`group1` の子をすべて並べてから、次の枝の `group2` を置きます。

| キー | 必須条件 | 用途 |
| --- | --- | --- |
| `level` | 必須 | メニュー階層を表す整数。`0` は `root`、`1` はメニューバーに表示する最上位グループです。 |
| `groupid` | 必須 | グループを識別する一意の文字列（半角英数字・`_`・`-` 等）。 |
| `parent` | `root` 以外で必須 | 親グループの `groupid`。`root` では `""` を指定します。 |
| `caption` | 任意 | メニューやパンくずに使う表示名。 |
| `option` | 任意 | `true` / `false` のオブジェクト。`menuDropdown` でメニューバーのドロップダウンを有効にし、`menuBarPages` でメニューバーに所属ページを加え、`groupMenuPages` で展開されたグループメニューに所属ページを表示します（省略時はすべて `false`）。 |
| `width` | 任意 | メニューバーのボタン幅（px）。 |
| `url` | 任意 | グループのリンク先。登録済みページを指す場合は `<!-- mgh:CONTENT type='url' target='top' -->` のように記述できます。 |
| `target` | 任意 | リンクを開く先（`_blank`、`_self`、`_top`、`_parent`、フレーム名）。省略時、グループメニューは `_top`、メニューバーは空文字。パンくずは `_top` 固定です。 |
| `contents` | 任意 | `contentid`（例 `"ja"`, `"en"`）をキーとするパターン別属性マップ（1 件以上必須）。現在ページの `contentid` に一致するエントリの `caption`・`width`・`option`・`url`・`target`・カスタムキー等が上書き適用されます。 |
| 独自の追加キー | 任意 | たとえば `"subtitle": "導入ガイド"` を定義し、テンプレートから `<!-- mgh:GROUP type="value" key="subtitle" level="1" -->` で参照できます。 |

#### ページ（`pages`）とコンテンツパターン（`pages[].contents.<contentid>`）

2.0.0 では、1 つのページ（`pageid`）の中に `contents` マップで **1 つ以上のコンテンツパターン（`contentid`：例 `"ja"`, `"en"` など）** を持たせることができます。

**ページ共通キー（`pages[]`）**

| キー | 必須条件 | 用途 |
| --- | --- | --- |
| `groupid` | 必須 | 所属するグループの `groupid`。 |
| `pageid` | 必須 | ページを一意に識別する ID。Web では `/<endpoint>/<pageid>`（または `/<endpoint>/<pageid>/<contentid>`）、静的出力では `<pageid>.html`（または `<pageid>/<contentid>.html`）になります。 |
| `template` | 条件付き必須 | ページの既定（PC 向け）テンプレートファイル（例 `${template}/page.html`）。すべての `contents.<contentid>` に `template` を指定している場合は省略可能です。 |
| `templateTablet` / `templateMobile` | 任意 | ページ単位のタブレット／モバイル向けテンプレート上書き（v2.1.0 追加。フォールバック順: `mobile` → `tablet` → `pc`）。 |
| `option` | 任意 | `true` / `false` のオブジェクト。`hideInMenu: true` でメニュー一覧から隠します（URL からの直接アクセスや前後ページリンクは引き続き有効）。 |
| `width` | 任意 | メニューバー内のページ項目幅（px、省略時は `200`）。 |
| `contents` | 必須（1 件以上） | `contentid` をキーとするコンテンツパターンのハッシュテーブル。 |

**コンテンツパターンキー（`pages[].contents.<contentid>`）**

| キー | 必須条件 | 用途 |
| --- | --- | --- |
| `caption` | 任意 | メニュー、前後ページ案内、アクセスランキングに使う表示名。 |
| `default` | 任意 | `true` を指定したパターンが `contentid` 省略時の既定コンテンツになります（ページ内で最大 1 つ。未指定時は先頭キーが既定）。 |
| `template` | 任意 | パターン単位でテンプレートを上書きします（省略時はページ側 `template` を継承）。 |
| `option` / `width` | 任意 | パターン単位で `hideInMenu` や幅を上書きします。 |
| `content1`、`banner1` など | 任意 | 取り込む HTML ファイルのパス。キー名を `<!-- mgh:CONTENT type="body" key="content1" -->` や `type="title"` に合わせます。 |
| `lastupd` などの追加キー | 任意 | ページ／パターンごとの値。`<!-- mgh:CONTENT type="value" key="lastupd" -->` で表示できます。 |

編集後は `php mghtool/index.php check -gcr --site=./sites/<サイト名>` で整合性を確認できます。詳細は [管理テーブル仕様書](table-spec.ja.md) を参照してください。

---

## 3. 1 ページ作る

リポジトリのルートに次の構成で試作用のサイトを作成します（`php mghstudio/index.php init sites/sample` でひな形を一括作成することもできます）。

```text
sites/sample/
├─ conf/
│  ├─ mghsite.json
│  └─ mghtable.json
├─ contents/
│  └─ welcome.html
└─ template/
   └─ default/
      └─ page.html
```

### `mghsite.json` のサンプル

次の内容を `sites/sample/conf/mghsite.json` に UTF-8 で保存します。

```json
{
  "configVer": "2.1.0",
  "site": {
    "endpoint": "/sample",
    "topPage": "/index.html",
    "docRoot": "..",
    "webAssetRoot": "",
    "tableFile": "mghtable.json",
    "template": "./template/default",
    "templateTablet": "",
    "templateMobile": "",
    "defaultTitle": "サンプルサイト",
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
    "logFile": "",
    "logCount": 31,
    "reportFile": "../runtime/data/access_report.dat",
    "sumDays": 7,
    "excludeContents": ["top"]
  }
}
```

### 管理テーブルと HTML ファイル

`sites/sample/conf/mghtable.json`

```json
{
  "version": "2.1.0",
  "groups": [
    {"level": 0, "parent": "", "groupid": "root", "caption": "トップ"},
    {"level": 1, "parent": "root", "groupid": "guide", "caption": "案内"}
  ],
  "pages": [
    {
      "groupid": "guide",
      "pageid": "top",
      "template": "${template}/page.html",
      "contents": {
        "ja": {
          "caption": "はじめのページ",
          "default": true,
          "content1": "contents/welcome.html"
        }
      }
    }
  ]
}
```

`sites/sample/template/default/page.html`

```html
<!DOCTYPE html>
<html lang="ja">
<head>
  <meta charset="utf-8">
  <title>サンプルサイト</title>
</head>
<body>
  <header><!-- mgh:MENU type="bar" --></header>
  <h1><!-- mgh:CONTENT type="title" key="content1" --></h1>
  <main><!-- mgh:CONTENT type="body" key="content1" --></main>
</body>
</html>
```

`sites/sample/contents/welcome.html`

```html
<!DOCTYPE html>
<html lang="ja">
<head>
  <meta charset="utf-8">
  <title>ようこそ</title>
</head>
<body>
  <p>このページはテンプレートと本文を組み合わせて表示しています。</p>
</body>
</html>
```

### 検証・生成・プレビュー

```sh
# 1. テーブルと参照ファイルの整合性をチェック
php mghtool/index.php check -gcr --site=./sites/sample

# 2. 静的 HTML を出力（既定は ./html/top.html）
php mghtool/index.php merge top --site=./sites/sample

# 3. ローカル Web サーバーでプレビュー（http://127.0.0.1:5000/sample/top）
php mghtool/index.php serve --site=./sites/sample --port=5000
```

Web サーバーは `/sample/contents/…` と `/sample/template/…` で画像や CSS などを配信し、メニュー・検索・セレクタ・フォーム用の共通アセット（`mghmenu.js`・`mghmenu.css` 等）も `mghcore/assets/` から自動配信します。ブラウザー別の CSS は `/sample/stylesw?id=1` から取得できます。

---

## 4. `mgh` タグ

Merge HTML 2.1.0 のタグは、**範囲マーカー（`mgh-st:` / `mgh-ed:`）** と **出力・置換タグ（`mgh:TAG attr="value"`）** の 2 種類に統一されています。

- タグ名・属性名・キーワード値は大文字・小文字を区別しません（ファイルパスや表示ラベルは大文字・小文字を保持）。
- 属性値の引用符は `"` と `'` の両方が使えます。HTML 属性内（例：`<a href="<!-- mgh:CONTENT type='url' target='top' -->">`）では、エディタの構文エラーを防ぐためシングルクォート `'` を使うのが推奨です。
- **レスポンシブ表示制御（v2.1.0 追加）**：すべての `mgh:` 出力タグで共通して `device="all|pc|tablet|mobile"`・`hide="pc|tablet|mobile"` を指定できます。また `MENU`（`mobile_mode="hamburger"` 等）、`CONTENT`（`key_mobile` 等）、`IMPORT`（`src_mobile` 等）、`BANNER`（`mobile_count`, `mobile_view="stack"` 等）、`SEARCH`（`mobile_mode="toggle"` 等）、`SELECTOR`（`mobile_type="dropdown"` 等）、`FORM`（`mobile_fullwidth` 等）などのデバイス別属性に対応しています。詳細は [プログラム仕様書](program-spec.ja.md#62-タグと展開規則) を参照してください。
- 本文 HTML は `<title>` に見出し文字列を置き、`<body>` / `</body>`（または `mgh-st:BODY` / `mgh-ed:BODY`）をそれぞれ独立した行に記述します。先頭行は `mghsite.json` の `site.docTypeRule`（既定 `^<!DOCTYPE html>$`）に一致させてください。

### 範囲マーカー（`mgh-st:` / `mgh-ed:`）

| マーカー | 構文 | 動作 |
| --- | --- | --- |
| `COMMENT` | `<!-- mgh-st:COMMENT -->` 〜 `<!-- mgh-ed:COMMENT -->` | 読み込み時に開始行から終了行までを丸ごと除外します。 |
| `BODY` | `<!-- mgh-st:BODY -->` 〜 `<!-- mgh-ed:BODY -->` | 本文 HTML 内で取り込み範囲を明示します（検索インデックス対象にも使用）。 |
| `BANNER` | `<!-- mgh-st:BANNER -->` 〜 `<!-- mgh-ed:BANNER -->` | バナー一覧 HTML 内で `<BR>` 区切りのバナー項目を囲みます。 |

### 出力・置換タグ（`mgh:`）

| タグ | 記述例 | 置き換わる内容 |
| --- | --- | --- |
| `CONTENT` | `<!-- mgh:CONTENT type="title" key="content1" -->`<br/>`<!-- mgh:CONTENT type="body" key="content1" -->` | 現在コンテンツの `content1` に指定したファイルのタイトル / 本文。 |
| `CONTENT` | `<!-- mgh:CONTENT type="value" key="lastupd" -->` | 現在コンテンツの `caption` や独自キーの値（HTML エスケープ済み）。 |
| `CONTENT` | `<!-- mgh:CONTENT type='url' target='top' -->`<br/>`<!-- mgh:CONTENT type='url' target='top/en' -->` | ページ（または `pageid/contentid`）へのリンク。Web 表示では `./top`、静的出力では `./top.html` に解決されます。 |
| `IMPORT` | `<!-- mgh:IMPORT type="title" src="contents/common.html" -->`<br/>`<!-- mgh:IMPORT type="body" src="contents/common.html" -->` | `docRoot` 基準パスで指定したファイルのタイトル / 本文。`pageid` / `contentid` 属性で展開対象ページを限定できます。 |
| `GROUP` | `<!-- mgh:GROUP type="value" key="caption" level="1" -->` | グループ（`level` 指定時は祖先階層）の `caption` や独自キーの値。 |
| `MENU` | `<!-- mgh:MENU type="bar" -->`<br/>`<!-- mgh:MENU type="bar" groupid="reference" -->` | メニューバー（`groupid` 省略時はレベル 1 グループ）。`./mghmenu.js` と `./mghmenu.css` を自動適用します。 |
| `MENU` | `<!-- mgh:MENU type="content" -->` / `type="route"` / `type="page"` | 同じグループのページ一覧 / パンくず / 同じグループ内の前後ページリンク。 |
| `MENU` | `<!-- mgh:MENU type="group" level="1" expand="open" -->` | 指定階層からのグループメニュー（`expand="open"` で全展開）。 |
| `ACCESS` | `<!-- mgh:ACCESS type="count" range="total" -->` | アクセスカウンタ（`range` は `total` / `yesterday` / `today`）。静的出力時は 0 を表示。 |
| `ACCESS` | `<!-- mgh:ACCESS type="report" days="7" top="10" view="simple" title="1" -->` | アクセスランキング（`view` は `content_only` / `simple` / `simple2` / `detail`）。 |
| `BANNER` | `<!-- mgh:BANNER type="rotation" src="contents/banner.html" count="2" view="list" -->` | バナー一覧から順番に表示（`view` は `""` / `list` / `table`）。 |
| `SEARCH` | `<!-- mgh:SEARCH type="box" placeholder="サイト内検索..." button="検索" -->` | サイト内検索フォーム（動的配信時は `./search` へ送信、静的出力時は案内ダイアログを表示）。 |
| `SELECTOR` | `<!-- mgh:SELECTOR selectkey="contentid" type="button" selectkeys="ja:日本語,en:English" -->` | `pageid` または `contentid` を切り替えるドロップダウン（`type="dropdown"`）またはボタン群（`type="button"`）。 |
| `FORM` | `<!-- mgh:FORM type="text" state="profile" name="user" -->`<br/>`<!-- mgh:FORM type="value" state="profile" name="user" default="Guest" -->` | `sessionStorage` で入力値を保持・ページ間共有できるステートフルフォーム部品（`text`・`checkbox`・`radio`・`select`・`list`・`textarea` 等）および表示用 `type="value"`。静的 HTML でも動作します。 |

### コア組み込みアセットの自動適用

`mgh:MENU`・`mgh:SEARCH`・`mgh:SELECTOR`・`mgh:FORM` を使用すると、対応する CSS / JS（`mghmenu.css`・`mghmenu.js`・`mghsearch.css`・`mghselector.css`・`mghform.js` 等）が自動的に読み込まれ、`mghtool merge` 時にも出力先へ自動コピーされます。サイト側で `<link rel="icon">` を未指定の場合は、Merge HTML ロゴ（`logo.svg`）が既定のファビコンとして自動設定されます。

全タグの実動サンプルは同梱の `sites/tutorial/` および `sites/reference/` も参照してください。

---

## 5. タブレット・モバイル（レスポンシブ）対応

Merge HTML 2.1.0 では、**1 つのテンプレートで画面幅に応じて表示を切り替える方法** と、**デバイス別のテンプレート／本文ファイルを用意する方法** の両方に対応しています。

### 5.1 3 つの対応アプローチ

| アプローチ | 向いているケース | 主な設定・記述 |
| --- | --- | --- |
| **① 1 テンプレート＋CSS ブレイクポイント制御（推奨・手軽）** | 既存の PC テンプレートをベースに、メニューや検索窓だけをスマホ対応させたい | `mghsite.json` の `responsive` 設定＋`mgh:` タグの `mobile_mode` / `tablet_mode` / `device` / `hide` 属性 |
| **② デバイス別テンプレート切替** | PC とスマホでレイアウト構造（2 カラム / 1 カラム等）を大きく変えたい | `mghsite.json` の `site.templateTablet` / `site.templateMobile`、または `mghtable.json` の `pages[].templateTablet` / `templateMobile` |
| **③ 本文・パーツ単位の切替** | 特定の記事やヘッダーパーツだけスマホ用の短縮版・画像に差し替えたい | `mgh:CONTENT` の `key_tablet` / `key_mobile`、`mgh:IMPORT` の `src_tablet` / `src_mobile` |

> [!TIP]
> まずは **① のみ** で始め、どうしてもレイアウトを分けたいページだけ **② や ③** を部分的に組み合わせるのが保守しやすい構成です。

### 5.2 ブレイクポイントの設定（`mghsite.json`）

`sites/<サイト名>/conf/mghsite.json` の `responsive` セクションで、画面幅の境界（px）を指定します。既定値のままでも動作します。

```json
{
  "configVer": "2.1.0",
  "site": {
    "template": "./template/default",
    "templateTablet": "",
    "templateMobile": ""
  },
  "responsive": {
    "enabled": true,
    "tabletMaxWidth": 1024,
    "mobileMaxWidth": 767
  }
}
```

- **Mobile**: `<= mobileMaxWidth`（既定 `767px` 以下）
- **Tablet**: `mobileMaxWidth + 1` 〜 `tabletMaxWidth`（既定 `768px` 〜 `1024px`）
- **PC**: `> tabletMaxWidth`（既定 `1025px` 以上）

> [!NOTE]
> `templateTablet` / `templateMobile` を設定した場合、テンプレートは **`mobile` → `tablet` → `pc`** の順で存在確認され、見つからない場合は自動で上位のテンプレートにフォールバックします。

### 5.3 よく使うレスポンシブタグの記述例

すべての `mgh:` 出力タグで、共通の表示切替属性 **`device`** と **`hide`** が使えます（カンマ区切りで複数指定可）。

```html
<!-- PC とタブレットのみ表示（モバイルで非表示） -->
<!-- mgh:IMPORT type="body" src="contents/sidebar.html" hide="mobile" -->

<!-- モバイルのみ表示 -->
<!-- mgh:IMPORT type="body" src="contents/sp_notice.html" device="mobile" -->
```

各タグの代表的なレスポンシブ属性の例です。

```html
<!-- メニューバー：スマホでハンバーガーメニューに切替 -->
<!-- mgh:MENU type="bar" mobile_mode="hamburger" hamburger_label="メニュー" hamburger_pos="right" -->

<!-- グループメニュー／ページ一覧：スマホで折りたたみ（expander）に切替 -->
<!-- mgh:MENU type="group" level="1" expand="open" mobile_mode="expander" expander_default="closed" -->
<!-- mgh:MENU type="content" mobile_mode="expander" expander_default="closed" -->

<!-- パンくず：スマホで横スクロール可能にする -->
<!-- mgh:MENU type="route" mobile_mode="scroll" -->

<!-- 前後ページリンク：スマホでコンパクト表示 -->
<!-- mgh:MENU type="page" mobile_mode="compact" -->

<!-- 検索ボックス：スマホで虫眼鏡トグルボタンに折りたたむ -->
<!-- mgh:SEARCH type="box" mobile_mode="toggle" placeholder="サイト内検索..." button="検索" -->

<!-- 言語・パターン切替：PC はボタン、スマホはドロップダウン -->
<!-- mgh:SELECTOR selectkey="contentid" type="button" mobile_type="dropdown" selectkeys="ja:日本語,en:English" -->

<!-- バナー：PC は 3 件、スマホは 1 件縦積み -->
<!-- mgh:BANNER type="rotation" src="contents/banner.html" count="3" mobile_count="1" mobile_view="stack" -->

<!-- アクセスランキング：PC は詳細 10 件、スマホは簡易 5 件 -->
<!-- mgh:ACCESS type="report" days="7" top="10" view="detail" mobile_top="5" mobile_view="simple" -->

<!-- フォーム：スマホで幅 100% に広げる -->
<!-- mgh:FORM type="text" state="contact" name="email" mobile_fullwidth="true" -->
```

### 5.4 プレビュー確認と静的出力

- **`mghstudio` で確認**：結合ページプレビュー上部のビューポート切替（`Full` / `PC` / `Tablet` / `Mobile`）で表示を確認できます。`?device=` クエリと `responsive` ブレイクポイントの両方が反映されます。
- **`mghserver` で確認**：URL 末尾に `?device=mobile` または `?device=tablet` を付けてアクセスすると、実機がなくてもサーバー側のデバイス別描画を確認できます（優先順位の詳細は [プログラム仕様書](program-spec.ja.md#64-レスポンシブデバイス別描画仕様) を参照）。
- **静的 HTML 出力（`mghtool merge`）**：デバイス別テンプレート／本文を固定した静的 HTML を出力する場合は `--device` オプションを指定します。

```sh
php mghtool/index.php merge -a --device=pc     --site=./sites/reference --output=./dist/pc
php mghtool/index.php merge -a --device=tablet --site=./sites/reference --output=./dist/tablet
php mghtool/index.php merge -a --device=mobile --site=./sites/reference --output=./dist/mobile
```

---

## 6. CLI の使い方（`mghtool`）

リポジトリのルートで実行します（ポータブル ZIP 版では `php mghtool/index.php` の代わりに Windows は `.\bin\mghtool.bat`、macOS は `./bin/mghtool` を使用します）。

### 共通オプション

- `--site=<dir>`：対象サイトディレクトリを指定
- `--output=<dir>`, `-o`：静的 HTML 出力先（既定 `./html`）
- `--encode=<charset>`, `-e`：CLI 出力文字コード（既定 `UTF-8`）
- `--lang=<code>`, `-l`：CLI 表示言語（`en`, `ja`, `zh-CN`, `es`, `fr`, `de`, `pt`、既定 `en`）

### 主なコマンド

| コマンド | 動作 |
| --- | --- |
| `php mghtool/index.php version` | システム、設定、テーブルなどのバージョンを表示します。 |
| `php mghtool/index.php --help` | コマンドとオプションの使い方を表示します。 |
| `php mghtool/index.php check -gcr --site=./sites/reference --lang=ja` | `-g` でグループ、`-c` でページ・コンテンツと参照ファイル、`-r` で親子の階層を確認します。 |
| `php mghtool/index.php merge top --site=./sites/reference` | `pageid` が `top` のページを出力します。 |
| `php mghtool/index.php merge -g guide --site=./sites/reference` | `groupid` が `guide` のページを出力します。 |
| `php mghtool/index.php merge -a --site=./sites/reference --output=./dist/html` | 全ページ（全コンテンツパターン含む）を指定フォルダへ出力します。 |
| `php mghtool/index.php merge -p top --site=./sites/reference` | 1 ページを出力し、画像などの関連ファイルも参照先から収集します（`--device=pc\|tablet\|mobile` で対象デバイスを指定可）。 |
| `php mghtool/index.php serve [--site=./sites\|./sites/reference] [--host=127.0.0.1] [--port=5000] [--dry-run]` | ローカル確認用に `mghserver` を起動します（`--dry-run` で URL 一覧のみ表示）。 |
| `php mghtool/index.php release -f --config=./mghstudio/conf/releases/sakura-prod.json` | リリースコンフィグセットから、動的 1 フォルダ完結パッケージ（`release.type: "dynamic"`）または静的 HTML（`release.type: "static"`）を生成します。 |

`merge -c` は出力先直下のファイルを削除します。`-p` も指定すると出力先の `image/` 直下も対象になります。`-f` はディレクトリの作成やファイル削除の確認を省略します。`-p` で出力した HTML を静的サイトとして公開する場合は、リンク先のページや関連ファイルを確認し、CSS 切替用の動的 URL は静的な参照先に変更してください。

---

## 7. GUI 確認・編集ツール（`mghstudio`）

公開用サーバー（`mghserver`）とは完全分離したローカル専用の GUI ツール `mghstudio/` を同梱しています。PHP 8.3 単体で動作し、サイト切替（新規作成・削除対応）、階層ツリー、プレビュー／ソース編集、設定管理（`mghsite.json`・`mghstudio.json`）、リリース管理（`mghtool release` による 1 フォルダパッケージ生成）、保存時および外部編集時の自動チェック・自動リフレッシュを利用できます。

| コマンド | 動作 |
| --- | --- |
| `php mghstudio/index.php serve [site-dir] [--port 5173] [--daemon] [--open] [--mgh-root <path>]` | ローカル GUI サーバー（既定 `127.0.0.1:5173`）を起動します。`--daemon` でバックグラウンド起動、`--open` で既定ブラウザーを自動表示します。 |
| `php mghstudio/index.php stop [site-dir]` | バックグラウンド起動した `mghstudio` サーバーを停止します。 |
| `php mghstudio/index.php open [site-dir] [--content <id>] [--group <id>] [--asset <rel-path>] [--config] [--browser]` | 起動中 GUI の表示対象を切り替えます（未起動時は自動起動）。 |
| `php mghstudio/index.php init <site-dir>` | 最小構成のサイトパッケージ（`conf/`・`contents/`・`template/`）を新規作成します。 |
| `php mghstudio/index.php pack <site-dir> [-o site.zip] [--include-runtime]` | サイトパッケージを ZIP アーカイブにまとめます。 |
| `php mghstudio/index.php unpack <site.zip> <dest-dir>` | ZIP パッケージを展開し、`conf/mghsite.json`（`configVer: "2.1.0"` または互換 `"2.0.0"`）を検証します。 |

VS Code のエディタウィンドウ内で GUI を表示する場合は、サーバー起動後にコマンドパレット（`Ctrl+Shift+P` / macOS: `Cmd+Shift+P`）で **`Simple Browser: Show`** を実行し、表示された URL（例 `http://127.0.0.1:5173/`）を入力してください。詳細は [プログラム仕様書](program-spec.ja.md#8-ローカル-gui-機能mghstudio) を参照してください。

---

## 8. 公開サーバーへのデプロイ

- **1 フォルダ完結の公開パッケージ生成（推奨）**：`mghstudio` の「**リリース**」画面で公開先ごとのリリースコンフィグセット（`mghstudio/conf/releases/<name>.json`）を作成し、「リリースパッケージ作成」ボタンを押すか、`php mghtool/index.php release -f --config=<path>` を実行すると、そのまま公開サーバーへアップロードして稼働できる 1 フォルダ構成が生成されます。
- **Web サーバーでの公開**：[公開用設定例](../conf/nginx-public.conf.example) は Nginx と PHP-FPM の組み合わせです。Apache（さくらのレンタルサーバ等）では `mod_rewrite` と `AllowOverride FileInfo` により同梱の `.htaccess` で公開入口ルーティングと非公開ディレクトリ保護が動作します。`mghstudio/` はローカル開発・編集用の独立パッケージのため、公開パッケージには含まれません。

```text
dist/<release-name>/                 # このフォルダ一式をそのまま公開サーバーへアップロード
├─ .htaccess                         # ルート配置時の非公開保護＋public/index.php 転送
├─ public/                           # 公開入口（DocumentRoot：.htaccess, index.php）
├─ conf/
│  └─ mghserver.json                 # コンフィグセットから自動生成された公開用設定
├─ app/                              # mghcore / mghserver / vendor（本番依存のみ）
├─ sites/<site>/                     # conf/mghsite.json, mghtable.json, contents/, template/
├─ data/<site>/                      # 永続データ用空枠（counter.dat / access_report.dat / locks）
└─ logs/                             # 診断ログ出力先
```

```sh
composer install --no-dev --optimize-autoloader
php mghtool/index.php release -f --config=./mghstudio/conf/releases/sakura-prod.json
```

Web の正規ページ閲覧（GET）時は、設定に応じてカウンタ・バナー位置・日別アクセスログ・日替わりアクセスレポートが排他ロック付きで自動更新されます（`HEAD` や検索ページでは更新しません）。サイト単位で状態更新を一括停止したい場合は `mghsite.json` の `site.writeState` を `false` に設定します（`false` にするとアクセスカウンタの加算やアクセス集計は行われません）。個別の機能のみ無効にしたい場合は `counter.file` や `accessReport.logFile` などを空文字 `""` に設定します。

---

## 9. ポータブル ZIP パッケージの一括ビルドとテスト

リポジトリ直下から以下のコマンドを実行すると、`dist/packages/` に Windows x64・macOS arm64・macOS x64 の各ポータブル ZIP と `SHA256SUMS.txt` が一括生成されます。詳細は [ポータブル配布パッケージ設計書](installer-spec.ja.md) を参照してください。

**Windows PowerShell**

```powershell
# 全ターゲット（win-x64 / macos-arm64 / macos-x64）を一括ビルド
.\build\build-all.ps1 -CleanStaging

# 特定ターゲット・バージョンを指定してビルド
.\build\build-all.ps1 -Version 2.1.0 -Target win-zip
.\build\build-all.ps1 -Version 2.1.0 -Target mac-zip
```

**macOS / Linux**

```sh
./build/build-all.sh --target all --clean-staging
```

### 回帰テスト

```sh
# コア・Web・CLI 回帰テスト
php tests/run.php

# GUI（mghstudio）回帰テスト
php mghstudio/tests/run.php

# サンプルサイトのテーブル整合性チェック
php mghtool/index.php check -gcr --site=./sites/reference
```
