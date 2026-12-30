# dev-cycle 最終報告: issue-138-glossary-excerpt-filter

## 開発内容

- タスク: Issue #138（無料版 1.2.0）
- PR: #145 <https://github.com/shinobiashi/saai-knowledge/pull/145>
- 計画の要約: 用語の抜粋を差し替える公開フィルター `saai_glossary_excerpt` を足し、ツールチップ・JSON-LD の `description`・有料版の商品ページの定義文に掛ける。ツールチップと JSON-LD では結果をキャッシュせず、閲覧者ごとに違う値を返せるようにする

| コミット | メッセージ |
| --- | --- |
| 437919c | chore: bump SAAI Knowledge to 1.2.0 |
| 128bb88 | feat: add the saai_glossary_excerpt filter (#138) |
| 47a02fd | feat(woo): apply saai_glossary_excerpt to product page definitions |
| 8f28c42 | docs: document the saai_glossary_excerpt contract (#138) |
| f2689c9 | fix: keep page output out of saai_glossary_excerpt callbacks (#138) |
| 96566b9 | fix: keep FAQ list state out of saai_glossary_excerpt callbacks (#138) |
| bc28c45 | fix: ignore Post Content blocks in saai_glossary_excerpt callbacks (#138) |
| e3f230a | fix: ignore post blocks in excerpt callbacks on FAQ pages (#138) |

ほかに記録だけのコミットが 5 件（0e3d353・c3ff95f・e186572・fdc5d35 と、この報告。この報告のコミットで、契約とルールの A1 に関わる 1 文ずつも直した）。

- 設計ドキュメントからの逸脱: なし（`docs/DESIGN.md` §4.3 が 1.2.0 での追加を予告していた）

### 計画に無かった変更

コールバックが用語の本文を `the_content` に通すとページ側の出力を巻き込むことが、レビューで分かった。計画に無かった `Template_Loader`・`Faq_Question`・`Faq_List` にも、`saai_glossary_excerpt` の間は何もしないガードを足した。フィルターを使わないサイトの動きは変わらない。

## review-loop（PR 前）

| ラウンド | 指摘 | 修正 | backlog |
| --- | --- | --- | --- |
| R1 | Medium 1 件・Low 4 件・対象外 2 件 | 5 | 2 |
| R2 | Low 3 件 → APPROVE | 3 | 0 |

## Codex / Copilot ゲート

| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
| --- | --- | --- | --- | --- | --- |
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 3 | 2 | 1 | 未収束 |
| G2 | Copilot | 0 | 0 | 0 | 収束 |

### 修正した指摘

| ID | bot | 重大度 | 内容 | コミット | スレッド |
| --- | --- | --- | --- | --- | --- |
| G1-2 | Copilot | Medium | 用語の本文の Post Content ブロックがページ本来の描画と見なされ、前後のフックの出力が抜粋に混ざる | bc28c45 | <https://github.com/shinobiashi/saai-knowledge/pull/145#discussion_r5093538313> |
| G1-3 | Copilot | Low | 契約のコード例が postdata を戻しきらない | bc28c45 | <https://github.com/shinobiashi/saai-knowledge/pull/145#discussion_r5093538355> |

### 修正しなかった指摘

| ID | bot | 重大度 | 理由 | スレッド |
| --- | --- | --- | --- | --- |
| G1-1 | Copilot | 誤検知 | フック名だけの `has_filter()` は優先度ではなく真偽値を返すので、優先度 0 でも見落とさない。理由を返信した後、Copilot が自分で Resolve した | <https://github.com/shinobiashi/saai-knowledge/pull/145#discussion_r5093538287> |

## 最終確認で見つけた不具合（A1、Medium）

G2 の収束の後、報告の前の確認で 1 件見つけて直した（e3f230a）。ブロックテーマの FAQ ページで、回答より下のブロックが用語の抜粋を出し、コールバックが Post Content / Post Title ブロックを含む用語の本文を `the_content` に通すと、FAQ ページの QAPage の構造化データがまるごと消えていた。G1-2 と同じ種類の穴で、`Faq_Question` のブロック側だけが残っていた。足したテストはガードを外すと落ち、実 HTTP でも修正前は消え、修正後は出ることを確かめた。

bot には依頼し直していない（両方とも収束済み）。e3f230a の push には Copilot の自動レビューが届き、新規の指摘は 0 件だった（本文は「実際の会員制プラグイン・永続オブジェクトキャッシュが未検証」だけ）。Codex が見たのは G1 の対象（e186572）までで、その後の修正 2 件（bc28c45・e3f230a）は見ていない。

## 品質ゲート

- 品質チェック（e3f230a。以後のコミットはドキュメントだけ）: PHPCS・PHPStan・PHPUnit 875 件・ビルドが green
- CI: e3f230a で 12 ジョブ green（E2E 32 件を含む。<https://github.com/shinobiashi/saai-knowledge/actions/runs/52667577964>）
- 見た目（e3f230a）: フィルターなしの HTML が、ブロック・クラシックの 2 テーマ × 9 ページで main と一致。HTML が同じなので `wp-visual-diff` の撮影は省いた。画面の文言・翻訳は変えていない
- フィルターあり（e3f230a）: 差し替え・空・`the_content` を通すコールバックが、ツールチップ・JSON-LD・商品ページの定義文の 3 か所で、両テーマとも期待どおり。保護された用語は空のまま
- リクエストをまたぐキャッシュでの会員と訪問者の出し分け（fdc5d35。以後 `Autolinker` は変えていない）: 実 HTTP で確認
- 未確認: 実際の会員制プラグイン、Redis などの実際の永続オブジェクトキャッシュ

## 次にできること（人間の判断）

- マージ → `/post-merge` → 1.2.0 のほかの Issue、またはリリース準備（`release-free` の `prep`。Upgrade Notice はそこで書く）
- backlog の起票: `/backlog-issue`（この PR の分は R1-X1・R1-X2。どちらも Low で、1.0.0 からの既存の問題）
