# 管理テーブル仕様書（mghtable.json）

サイトのメニュー階層（`groups`）とページ定義（`pages`）を管理する UTF-8 の標準 JSON です。通常は各サイトパッケージの `sites/<サイト名>/conf/mghtable.json` に配置し、`sites/<サイト名>/conf/mghsite.json` の `site.tableFile`（既定 `"mghtable.json"`）から参照します。
`groups` の並び順はメニュー階層の親子構造に、`pages` の並び順は同じグループ内のメニュー一覧および前後ページ移動の順序に使用されます。

| キー | 型 / 必須条件 | 設定例 | 用途・注意事項 |
| --- | --- | --- | --- |
| `version` | string / 必須 | `2.1.0` | CLI の `version` で表示する管理テーブルのバージョン。 |
| `groups` | array of object / 必須 | 下記参照 | グループ定義の配列。先頭に `level: 0`・`groupid: "root"` を 1 件配置し、親の直後に子孫を並べる。 |
| `pages` | array of object / 必須 | 下記参照 | ページ定義の配列。各ページは `contents` ハッシュに 1 つ以上のコンテンツパターン（`contentid` キー）を持つ。 |

## グループレコード（`groups`）

| キー | 型 / 必須条件 | 省略時・設定例 | 用途・注意事項 |
| --- | --- | --- | --- |
| `level` | integer / 必須 | 例 `0`、`1`、`2` | メニュー階層。`0` は `root` の 1 件のみ。子グループは親の `level` に 1 を加える。 |
| `groupid` | string / 必須 | 例 `root`、`ref_tags` | グループを一意に識別する ID（半角英数字・`_`・`-` 等の非空文字列）。 |
| `parent` | string / `root` 以外で必須 | `root` は `""`、例 `root` | 親グループの `groupid`。すべてのグループが `parent` をたどって `root` に到達すること。 |
| `caption` | string / 任意 | `""`（例 `案内`） | メニューやパンくずに使う表示名。 |
| `option` | object / 任意 | `{}` | 表示フラグのオブジェクト（各キー省略時は `false`）。`menuDropdown`: メニューバーのドロップダウン有効、`menuBarPages`: メニューバーに所属ページを表示、`groupMenuPages`: グループメニューに所属ページを表示（各値は厳密な `true` / `false` のみ許可）。 |
| `width` | integer / 任意 | `0` | メニューバーのボタン幅（px）。 |
| `url` | string / 任意 | `""`（例 `<!-- mgh:CONTENT type='url' target='top' -->`） | グループの遷移先。`mgh` タグを記述するとレンダリング時に解決される（`"`・`'` 両対応、大文字・小文字非区別）。 |
| `target` | string / 任意 | 処理により空文字または `_top` | リンクを開く先（`_blank`、`_self`、`_top`、`_parent`、フレーム名）。省略時、グループメニューは `_top`、メニューバーは空文字。パンくずは `_top` 固定。 |
| `contents` | object / 任意 | `{ "en": { "caption": "...", "width": 150 }, "ja": { "caption": "...", "width": 110 } }` | `contentid`（例 `"en"`, `"ja"`）をキーとするパターン別属性マップ。指定する場合は **1 件以上のエントリが必須**（空オブジェクト `{}` 不可）。現在ページの `contentid` に一致するエントリの `caption`・`width`・`option`（グループ共通 `option` へマージ）・`url`・`target`・カスタムキー等が上書き適用される（`level` / `parent` / `groupid` は上書き対象外。`default` キーは不要で、一致キーがない場合はトップレベル `caption` または `contents` 先頭エントリへフォールバック）。キーとなる `contentid` には `pageid` と同様の禁止文字・OS 予約名を含めない。 |
| 任意の追加キー | string / 任意 | 例 `subtitle` | `<!-- mgh:GROUP type="value" key="..." -->` タグで参照する独自の値。未定義キーは空文字になる。 |

## ページレコード（`pages`）

| キー | 型 / 必須条件 | 省略時・設定例 | 用途・注意事項 |
| --- | --- | --- | --- |
| `groupid` | string / 必須 | 例 `guide` | 所属グループの `groupid`。 |
| `pageid` | string / 必須 | 例 `top`、`guide001` | ページを一意に識別する ID。URL や静的出力ファイル名となるため `/`・`\`・制御文字・OS 予約名を含めない。 |
| `template` | string / 条件付き必須 | 例 `${template}/page.html` | `docRoot` 基準の PC／既定テンプレートファイルパス（ページ単位）。`${template}` は設定読込時に展開される（旧 `${TEMPLATE}` も互換展開）。全 `contents.<contentid>` に `template` を指定している場合は省略可。 |
| `templateTablet` | string / 任意 | 例 `${template}/page_tablet.html` | ページ単位のタブレット向けテンプレート上書きパス（v2.1.0 追加。省略時は `site.templateTablet` のディレクトリ置換 → PC テンプレートへフォールバック）。 |
| `templateMobile` | string / 任意 | 例 `${template}/page_mobile.html` | ページ単位のモバイル向けテンプレート上書きパス（v2.1.0 追加。省略時は `site.templateMobile` のディレクトリ置換 → タブレット → PC テンプレートへフォールバック）。 |
| `option` | object / 任意 | `{}` | 表示フラグのオブジェクト（各キー省略時は `false`）。`hideInMenu`: `true` の場合、メニュー一覧から隠す（前後ページ移動と直接 URL アクセスは対象に含む）。 |
| `width` | integer / 任意 | `200` | メニューバー内のページ項目の幅（px）。コンテンツ側で上書き可。 |
| `contents` | object / 必須（1 件以上） | 下記参照 | `contentid`（例 `"ja"`, `"en"`）をキーとするコンテンツパターンのハッシュテーブル。キーとなる `contentid` も URL や静的出力ファイル名となるため `/`・`\`・制御文字・OS 予約名を含めない。 |

### コンテンツパターン（`pages[].contents.<contentid>`）

| キー | 型 / 必須条件 | 省略時・設定例 | 用途・注意事項 |
| --- | --- | --- | --- |
| `caption` | string / 任意 | `""`（例 `はじめのページ`） | メニュー・前後ページ・アクセスランキングに使う表示名。 |
| `default` | boolean / 任意 | `false` | `true` を指定したパターンが `contentid` 省略時の既定コンテンツになる（ページ内で最大 1 つ）。いずれにも未指定の場合は `contents` ハッシュの先頭キーが既定になる。 |
| `template` | string / 任意 | ページ側 `template` を継承 | コンテンツパターン単位でテンプレートファイルを上書き指定する（`${template}` 展開対応）。全パターンに指定している場合はページ側 `template` を省略可。 |
| `option` | object / 任意 | ページ側 `option` を継承 | パターン単位の表示フラグ（`hideInMenu`、厳密な `true` / `false` のみ許可）。指定時はページ側 `option` にマージして上書きする。 |
| `width` | integer / 任意 | ページ側 `width` を継承 | パターン単位のメニューバー内ページ項目幅（px）。 |
| `lastupd` | string / 任意 | `""`（例 `2026/12/11`） | 更新日表示などに使う任意文字列（自動更新されない）。 |
| `content1`、`banner1` 等 | string / 任意 | 例 `contents/welcome.ja.html` | `<!-- mgh:CONTENT type="body" key="..." -->` / `<!-- mgh:CONTENT type="title" key="..." -->` タグで指定キーに対応する HTML 部品ファイルを読み込む。 |
| 任意の追加キー | string / 任意 | 例 `note` | `<!-- mgh:CONTENT type="value" key="..." -->` タグで参照する独自の値。未定義キーは空文字になる。 |

## 記述例

```json
{
  "version": "2.1.0",
  "groups": [
    {"level": 0, "parent": "", "groupid": "root", "caption": "トップ", "url": "<!-- mgh:CONTENT type=\"url\" target=\"top\" -->", "target": "_top"},
    {"level": 1, "parent": "root", "groupid": "guide", "caption": "案内", "option": {"menuDropdown": false, "menuBarPages": false, "groupMenuPages": true}, "width": 120, "url": "<!-- mgh:CONTENT type=\"url\" target=\"top\" -->", "target": "_top"}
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
          "lastupd": "2026/12/11",
          "content1": "contents/welcome.ja.html",
          "banner1": "contents/banner.html"
        },
        "en": {
          "caption": "Welcome",
          "lastupd": "2026/12/11",
          "content1": "contents/welcome.en.html",
          "banner1": "contents/banner.html"
        }
      }
    }
  ]
}
```

## 整合性の確認

管理テーブルを編集した後は、次のコマンドでグループ定義（`-g`：`E001`〜`E010`）・ページ／コンテンツと参照ファイル（`-c`：`E101`〜`E106`, `W107`, `E108`, `E109`）・階層の並び順（`-r`：`E201`〜`E204`）を検査できます（`--site` で対象サイトを指定可能）。

```sh
php mghtool/index.php check -gcr --site=./sites/<サイト名>
```
