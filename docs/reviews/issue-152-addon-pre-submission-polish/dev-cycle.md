# dev-cycle 状態: issue-152-addon-pre-submission-polish

- CI: あり
- 記録: docs/reviews/issue-152-addon-pre-submission-polish/
- モード: auto-commit（確認ゲートなし）・同時依頼
- タスク: Issue #152（有料版 1.0.0 の申請前）。下書き商品の名前、保存失敗の応答、定義のエスケープ、関連ドキュメントの位置の説明、日本語訳
- 開始: 2027-01-01
- PR: #153 <https://github.com/shinobiashi/saai-knowledge/pull/153>
- 現在のステップ: 完了（最終報告の push へのレビューは、PR の最終報告の後のコメントを参照）
- Copilot: 依頼 1 回 / 収束（G1 で新規指摘なし）
- Codex: 依頼 1 回 / 収束（G1 で新規指摘なし）

## ユーザー判断（計画の前に確認）

- 下書き商品は、名前の表示だけを直す。「商品を追加」の検索には出さない（backlog に残す）
- 日本語訳は、製品名の前後にスペースを入れ、「外す」を「紐づけを解除」に揃える。FAQ・ID・`%s` は空けない

## 測った結果（測ったコミット: `65b8dac`）

- 品質チェック: PHPCS・PHPStan・`lint:js`・`lint:css` は指摘なし、PHPUnit 893 件（R1 の修正後は 894 件）、E2E 33 件（うち有料版 14 件）
- 対策を 1 つずつ外すと、対応するテストが落ちる: PHP 10 件（PHPUnit）、JS 3 件（`linked-products-panel.spec.js`）
- 変更前後の比較（`wp-visual-diff`、main と比較。Twenty Twenty-Five と Storefront、1280px と 390px）
  - 商品ページ: 4 通りとも差なし
  - 3 つの商品ブロックを置いたページ: `&lt;` と `&amp;` を文字として書いた定義の行だけが変わる（390px の Twenty Twenty-Five は、その行が折り返して 26px 高くなる）
- 管理画面（ログインした Playwright で main と比較。日本語と英語）
  - サイドパネル: 管理者には下書き・非公開・レビュー待ちの商品名と状態が出る。Editor は「表示できません」のまま。完全に削除した商品は、どちらも「表示できません」
  - 長い商品名と「紐づけを解除」が並んでも、はみ出しや重なりはない
  - 設定の「関連ドキュメント」と `product-docs` ブロックの注意書きは「商品タブの下」
- 配布 ZIP: `verify-woo-zip.sh` OK、Plugin Check はエラー 0（警告は許容済みの 1 件）

## ログ

| 日時（JST） | ステップ | 内容 |
| --- | --- | --- |
| 2027-01-01 09:01 | 1 | 計画承認。Issue #152 を作成 |
| 2027-01-01 09:01 | 2 | 実 HTTP で確認（cae3830、tests サイト）: `status=any` で、管理者と Shop manager には公開・下書き・非公開の商品名が返る。Editor には 400 |
| 2027-01-01 09:14 | 2 | 実装コミット 4 件（dd3586d・dfd55e1・897c85c・65b8dac）。品質チェック green、見た目と配布 ZIP を確認 |
| 2027-01-01 09:29 | 3 | R1: Medium 1 件と Low 2 件を修正、Low 1 件を backlog へ。PHPUnit 894 件・E2E 33 件（dfae796） |
| 2027-01-01 09:31 | 3 | R2: APPROVE（R1 の指摘はすべて解消、新規なし） |
| 2027-01-01 09:31 | 4 | push（7ee9859、T=2027-01-01T00:31:21Z）、PR #153 を作成 |
| 2027-01-01 09:49 | 7 | G1: CI green。Copilot（レビュー 2 本）・Codex とも新規指摘なしで収束 |
| 2027-01-01 09:49 | 8 | 最終報告を作成 |
