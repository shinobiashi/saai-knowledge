# dev-cycle 状態: issue-142-llms-txt-language-directory

- CI: あり
- 記録: docs/reviews/issue-142-llms-txt-language-directory/
- モード: auto-commit（確認ゲートなし）・同時依頼
- タスク: Issue #142（無料版 1.2.0）。Polylang で言語を URL のディレクトリで分けたサイトで、`/ja/kb/llms.txt` を開けるようにする
- 開始: 2026-12-31
- PR: #146 <https://github.com/shinobiashi/saai-knowledge/pull/146>
- 現在のステップ: 完了（最終報告の push へのレビューは、PR の最終報告の後のコメントを参照）
- Copilot: 依頼 2 回 / 収束（G2 で新規指摘なし）
- Codex: 依頼 1 回 / 収束（G1 で新規指摘なし）

## 計画で承認された判断

- Issue の案 1（今の規則に `post_type` を足すだけ）は使わず、規則を 2 本にする。案 1 だと、既定の言語の URL にも接頭辞を付ける設定で、いま 200 の `/kb/llms.txt` が 404 になる（実測）
- 「Markdown & llms.txt」が OFF のとき、`/ja/kb/llms.txt` は 404 から KB の一覧の HTML（200）に変わる。受け入れて docblock と DESIGN.md に書く
- KB を Polylang の翻訳対象にしていないサイトでは、`/ja/kb/llms.txt` は 404 のまま
- 接頭辞付きの URL では、メインクエリが KB のアーカイブになる

## 確かめたこと

- テストを先に書き、修正前は 6 件落ちた。対策を 4 通りに崩す（2 本目を外す・同じ正規表現にする・順序を逆にする・Issue の案 1 にする）と、どれも落ちる
- 実 HTTP（tests サイト、WP 7.2・WooCommerce 11.4.1・Polylang 3.9.3。252c780 と同じコード）:

| 条件 | URL | 結果 |
| --- | --- | --- |
| 既定の言語（en）は接頭辞なし | `/kb/llms.txt` | 200 en |
| 同上 | `/en/kb/llms.txt` | 404（Polylang が作らない URL） |
| 同上 | `/ja/kb/llms.txt` | 200 ja |
| 既定の言語にも接頭辞 | `/kb/llms.txt`・`/en/kb/llms.txt` | 200 en |
| 同上 | `/ja/kb/llms.txt` | 200 ja |
| `/language/ja/` の形式 | `/language/ja/kb/llms.txt` | 200 ja |
| 言語を内容から決める設定 | `/ja/kb/llms.txt` | 200 ja |
| KB が翻訳対象でない | `/ja/kb/llms.txt` | 404 |
| サブドメイン形式 | `ja.` のホストの `/kb/llms.txt` | 200 ja |
| 日本語の KB 記事が 0 件 | `/ja/kb/llms.txt` | 200 ja（FAQ と用語だけ） |
| 機能が OFF | `/kb/llms.txt`・`/ja/kb/llms.txt` | 200 トップページ・200 KB の一覧 |
| 日本語のスラッグ | `/ja/かな/llms.txt` | 200 ja |
| 1.1.1 から更新した後の最初のリクエスト | `/ja/kb/llms.txt` | 200 ja（パーマリンクの保存なし） |

- 実 HTTP（Polylang なし）: 機能の ON・OFF とも、`/kb/llms.txt`・`/kb/llms.txt/`・`/?saai_llms_index=1`・`/kb/`・`/kb/kb-ja/` の本文とヘッダーが main と一致

## ログ

| 日時（JST） | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-31 00:47 | 1 | 計画承認 |
| 2026-12-31 00:47 | 2 | 実装コミット 3 件（252c780・a136f17・16c18f8）。PHPCS・PHPStan・PHPUnit 883 件・ビルド green |
| 2026-12-31 00:47 | 2 | 実 HTTP（252c780 と同じコード）: Polylang なしのサイトは、機能の ON・OFF とも 5 つの URL の本文とヘッダーが main と一致。Polylang 3.9.3 では計画の 9 条件すべてが期待どおりで、1.1.1 からの更新後の最初のリクエストも 200 |
| 2026-12-31 00:59 | 3 | review-loop R1: APPROVE（Low 5 件を修正、差分範囲外の Low 2 件を backlog へ）。E2E 32 件 green（16c18f8） |
| 2026-12-31 00:59 | 3 | R1 の修正コミット 2 件（561293f・70a341e）。PHPCS・PHPStan・ビルド・PHPUnit 883 件 green |
| 2026-12-31 01:01 | 3 | review-loop R2: APPROVE（Low 2 件を修正、8b6b3f2）。ループ終了 |
| 2026-12-31 01:01 | 4 | push（2b2f81e、T=2026-12-30T16:01:26Z）、PR #146 を作成 |
| 2026-12-31 01:18 | 7 | G1: Copilot 1 件（漏れは起きないが、書き方をそろえて修正）、Codex 0 件（収束）。CI green（2b2f81e） |
| 2026-12-31 01:19 | 7 | G1 の修正コミット 01291bc。PHPCS・PHPStan・ビルド・PHPUnit 883 件 green |
| 2026-12-31 01:36 | 7 | G2: Copilot 0 件（収束）。CI green（7365848） |
| 2026-12-31 01:36 | 8 | 最終報告を作成 |
