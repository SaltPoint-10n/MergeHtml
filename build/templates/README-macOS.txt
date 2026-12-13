Merge HTML (macOS Portable Package)
=====================================

このパッケージには PHP 8.3 ランタイム（static-php-cli 静的ビルド）が同梱されており、
Homebrew や PHP を別途インストールせずにそのまま実行できます。

1. 初回起動時の Gatekeeper 警告について
---------------------------------------
署名なしの ZIP アーカイブを展開した場合、初回実行時に macOS の Gatekeeper により
「開発元を確認できないため開けません」と表示されることがあります。
その場合は、ターミナルで展開した MergeHtml フォルダの親ディレクトリへ移動し、
以下のコマンドで検疫属性（quarantine）を解除してから起動してください。

  xattr -dr com.apple.quarantine ./MergeHtml

2. GUI（Merge HTML Studio）の起動・停止
---------------------------------------
- 起動: Finder で `MergeHtmlStudio.command` をダブルクリック
  （既定ブラウザーで http://127.0.0.1:5173/ が開きます）
- 停止: 起動したターミナルで Ctrl+C、または `MergeHtmlStudio-Stop.command` を実行

3. CLI（mghtool / mghstudio）の実行
-----------------------------------
ターミナルで展開フォルダへ移動し、同梱のラッパーから実行します。

  ./bin/mghtool version
  ./bin/mghtool check -gcr --site=./sites/reference
  ./bin/mghtool serve --site=./sites
  ./bin/mghstudio serve

4. ライセンス
-------------
Merge HTML 本体および同梱 PHP・ライブラリのライセンスは `licenses/` フォルダを
参照してください。
