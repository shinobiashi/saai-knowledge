# dev-cycle 状態: issue-133-134-139-cache-and-excerpt

- CI: あり
- 記録: docs/reviews/issue-133-134-139-cache-and-excerpt/
- モード: auto-commit（確認ゲートなし）・同時依頼
- タスク: Issue #133・#134・#139（無料版 1.1.1）。同じ型の `Sidebar_Tree` も含める（ユーザー判断）
- 開始: 2026-12-26
- PR: #141 <https://github.com/shinobiashi/saai-knowledge/pull/141>
- 現在のステップ: 完了（マージ待ち）
- Copilot: 依頼 2 回 / 収束（G2 で新規指摘なし）
- Codex: 依頼 1 回 / 収束（G1 で新規指摘なし）

## 確かめたこと

- main での再現: 4 件とも再現（#133、#134 の llms.txt、KB サイドバー、#139）。用語集の索引は、ほかの言語で保存した変更が反映されないことも再現
- 単一言語のサイトの応答（検索 REST 3 タイプ・llms.txt・Markdown 15 ページ・`/kb/`・`/glossary/`）は main と一致（57e607e）
- Polylang（英語 + 日本語、URL はディレクトリ）の実 HTTP: 修正前は日本語の `/ja/kb/` と llms.txt に英語の記事が出た。修正後は言語ごとに分かれ、変更も両方に反映された（2188ef0 と 552578d。確認後に Polylang と作ったデータは削除）
- エディターのプレビュー（REST）の後に公開側を開いても、言語が混ざらない（R1-1。Polylang の実 HTTP で、修正前の混入と、552578d での解消を確認）
- WPML は未確認（有料のため）
- SEO プラグインのソース: Yoast SEO 29.1・Rank Math 1.0.285 は投稿を設定せずにフィルターを呼ぶ。AIOSEO 5.0.7 は自分で設定する
- 対策を 1 つずつ外すとテストが落ちる（21 件中 18 件）。落ちない 3 件は `trashed_post` のフック（以前からある。`wp_trash_post()` の中の保存で `save_post_*` も出るので二重の備え）
- 見た目の比較（wp-visual-diff）は対象外（単一言語の HTML・CSS・文言は変えていない）

## ログ

| 日時（JST） | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-26 | 1 | 計画承認 |
| 2026-12-26 | 2 | 実装コミット 4 件。PHPCS・PHPStan・PHPUnit 854 件・ビルドが green |
| 2026-12-26 | 3 | review-loop: R1 で Medium 1 件（3410e81 で修正）、R2 で APPROVE。Low 3 件を backlog へ |
| 2026-12-26 | 4 | push（23efbb1）、PR #141。CI green |
| 2026-12-26 | 7 | G1: Codex 収束。Copilot 1 件は誤検知（修正なし） |
| 2026-12-26 | 7 | G2: Copilot 収束。Polylang の確認を 552578d で測り直した |
| 2026-12-26 | 8 | 最終報告 |
