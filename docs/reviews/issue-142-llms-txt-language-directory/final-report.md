# dev-cycle 最終報告: issue-142-llms-txt-language-directory

## 開発内容

- タスク: Issue #142（無料版 1.2.0）
- PR: #146 <https://github.com/shinobiashi/saai-knowledge/pull/146>
- 計画の要約: Polylang で言語を URL のディレクトリで分けたサイトで `/ja/kb/llms.txt` が 404 になるのを直す。索引の規則に、同じパスに一致して `post_type=saai_kb` を持つ 2 本目を足し、Polylang が言語の接頭辞を付けられるようにする

| コミット | メッセージ |
| --- | --- |
| 252c780 | fix: open the llms.txt index under Polylang's language prefix (#142) |
| a136f17 | docs: add the Polylang llms.txt fix to the 1.2.0 changelog (#142) |
| 16c18f8 | docs: describe the two llms.txt rewrite rules (#142) |
| 561293f | docs: correct why the two llms.txt rules coexist (#142) |
| 70a341e | test: restore the KB registration after the language directory test (#142) |
| 8b6b3f2 | docs: qualify two notes on llms.txt under Polylang (#142) |
| 01291bc | test: remove the language directory filter in the test itself (#142) |

ほかに記録だけのコミットが 3 件（2b2f81e・7365848 と、この報告）。

- 設計ドキュメントからの逸脱: なし（`docs/DESIGN.md` §7.2 に追記した）
- Issue の案 1（今の規則に `post_type` を足すだけ）は使わなかった。既定の言語にも接頭辞を付ける設定で、いま 200 の `/kb/llms.txt` が 404 になるため（実測。計画で承認済み）

## review-loop（PR 前）

| ラウンド | 指摘 | 修正 | backlog |
| --- | --- | --- | --- |
| R1 | Low 5 件・対象外 2 件 → APPROVE | 5 | 2 |
| R2 | Low 2 件 → APPROVE | 2 | 0 |

## Codex / Copilot ゲート

| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
| --- | --- | --- | --- | --- | --- |
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 1 | 1 | 0 | 未収束 |
| G2 | Copilot | 0 | 0 | 0 | 収束 |

### 修正した指摘

| ID | bot | 重大度 | 内容 | コミット | スレッド |
| --- | --- | --- | --- | --- | --- |
| G1-1 | Copilot | Low（Copilot: Medium） | テストが足したフィルターを自分で外していない。漏れは起きていなかったが、ファイルの書き方にそろえた | 01291bc | <https://github.com/shinobiashi/saai-knowledge/pull/146#discussion_r5100210665> |

### 修正しなかった指摘

なし。Codex が見たのは G1 の対象（2b2f81e）までで、その後に変えたのはテスト 1 ファイルと記録だけ。

## 品質ゲート

- 動くコードを最後に変えたのは 252c780（以後はコメント・ドキュメント・テスト）
- 品質チェック（01291bc）: PHPCS・PHPStan・ビルド・PHPUnit 883 件が green
- CI: 7365848 で green（PHP <https://github.com/shinobiashi/saai-knowledge/actions/runs/52790260655>、JS と E2E <https://github.com/shinobiashi/saai-knowledge/actions/runs/52790260699>）。手元の E2E は 16c18f8 で 32 件
- 実 HTTP（252c780 と同じコード）: Polylang 3.9.3 の各条件と、1.1.1 からの更新後の最初のリクエストが期待どおり。Polylang なしでは 5 つの URL の本文とヘッダーが main と一致（`dev-cycle.md` の表）
- 見た目: 対象外（画面の HTML・CSS・文言を変えていない）
- 未確認: WPML、Polylang Pro のスラッグの翻訳、言語ごとに別ドメインの形式

## 次にできること（人間の判断）

- マージ → `/post-merge` → 1.2.0 のほかの Issue、またはリリース準備（`release-free` の `prep`）
- 既に 1.2.0 を動かしている開発用サイト（main のコード）では、更新時の処理が走らないので、パーマリンクの設定を一度保存する。1.1.1 から更新するサイトでは要らない
- backlog の起票: `/backlog-issue`（この PR の分は R1-X1・R1-X2。どちらも Low で、1.0.0 からの既存の問題）
