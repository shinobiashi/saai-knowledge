# dev-cycle 最終報告: issue-152-addon-pre-submission-polish

## 開発内容

- タスク: Issue #152（有料版 1.0.0 の申請前の仕上げ）/ PR #153 <https://github.com/shinobiashi/saai-knowledge/pull/153>
- 計画: backlog の R1-B8・R1-B1（issue-21）、R1-X1（issue-89）、R1-L3・R1-L4（issue-74）、R1-L4（issue-71）を直す。版数は 1.0.0 のまま、無料版には触れない

| コミット | 内容 |
| --- | --- |
| dd3586d | サイドパネルに、紐づけ済みの下書き商品の名前と状態を出す |
| dfd55e1 | 紐づけの保存・解除に失敗したら 500 を返す |
| 897c85c | 定義に書いた文字参照を、書いたとおりに表示する |
| 65b8dac | 関連ドキュメントの位置の説明、日本語訳、翻訳の生成スクリプト |
| 7d10232 | 設計書・backlog・申請前チェックの更新 |
| dfae796 | R1 の修正（失敗が画面に出る E2E、ラベルのエスケープのテスト） |
| 1310c98・7ee9859 | review-loop の記録と文書の修正 |

- 設計ドキュメントからの逸脱: なし（`docs/DESIGN.md` §6.1・§6.2 に追記）
- 計画に無かった変更: `bin/i18n-build-woo.sh` を WP-CLI 3.0 に対応させた。`make-json` の `--no-purge` が無くなり、止まっていた

## review-loop（PR 前）

| ラウンド | 指摘 | 修正 | backlog |
| --- | --- | --- | --- |
| R1 | Medium 1・Low 3 | 3 | 1（R1-L3） |
| R2 | 0 | 0 | 0 |

## Codex / Copilot ゲート

| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
| --- | --- | --- | --- | --- | --- |
| G1 | Copilot | 0 | 0 | 0 | 収束 |
| G1 | Codex | 0 | 0 | 0 | 収束 |

修正した指摘・保留した指摘とも無し。

## 品質ゲート

- CI（7ee9859）: green（`ci-php.yml`・`ci-js.yml`）
- 品質チェック（dfae796）: PHPCS・PHPStan・ESLint・Stylelint は指摘なし、PHPUnit 894 件、E2E 33 件（うち有料版 14 件）
- 対策を 1 つずつ外すと、対応するテストが落ちる（PHP 11 件、JS 4 件）
- 見た目（65b8dac。配布物に入るファイルは、以後変わっていない）
  - 商品ページ: Twenty Twenty-Five・Storefront × 1280px・390px で差なし
  - 3 つの商品ブロックを置いたページ: `&lt;` などを文字として書いた定義の行だけが変わる
  - 管理画面（日本語・英語）: サイドパネル・設定・ブロックの注意書きが、意図したとおりに変わる
- 配布 ZIP（65b8dac）: `verify-woo-zip.sh` OK、Plugin Check エラー 0、PHPCompatibilityWP 0 件

## 未確認

- `bin/qit-matrix.sh`（WP 7.2・7.1 × WC 11.4〜11.2）は、この変更を入れた ZIP では流していない。申請の直前に流す（#24 のチェックリスト）

## 次にできること（人間の判断）

- PR #153 のマージ → `/post-merge`
- backlog の起票: R0-X1（検索に下書き商品を出す）・R0-X2（無料版の `bin/i18n-build.sh` の WP-CLI 3.0 対応）・R1-L3（独自の状態のラベル）。ID はいずれも（issue-152）
- #24（WooCommerce.com への申請）
