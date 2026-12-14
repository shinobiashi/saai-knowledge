# dev-cycle 最終報告: issue-107-markdown-backtick-runs

## 開発内容

- タスク: Issue #107（マイルストーン Version 1.0.5）— Markdown 出力（`?format=markdown`・llms.txt・RAG エクスポートの `content_markdown`）で、本文に文字として書かれたコード例の `<script>` が生の HTML になる経路を塞ぐ（backlog R1-X2・R1-X3（issue-94）、どちらも 1.0.0 から）。無料版を 1.0.5 に bump
- PR: #112 https://github.com/shinobiashi/saai-knowledge/pull/112
- 承認された計画の要約:
  - 0 桁目から3つ以上のバッククォートで始まるコードスパンの前に `&#32;` を置く（`escape_code_span_line_start()`。Python-Markdown の fenced_code が `{attrs}` / `hl_lines` 付きの開きフェンスとして読むため）
  - バッククォートで終わる出力の後にバッククォートで始まる出力が続くとき、空白を1つ補う（`backtick_separator()`。`convert_children()` と `convert_list()`）
  - 版数 1.0.5（`Version:`・`SAAI_KNOWLEDGE_VERSION`・`Stable tag`）、readme の `= 1.0.5 =` に Changelog
- 計画外（review-loop R1-1 でユーザーの承認を得て追加）: Python-Markdown が解析の前に消す U+0002 / U+0003 を、テキスト・コードの各断片から除く（`strip_parser_markers()`）。同じ根の範囲外 R1-X1 も同時に解消

| コミット | メッセージ |
| --- | --- |
| 8f050ab | fix: keep inline code from opening a fence or running into adjacent code |
| 57167ee | chore: bump SAAI Knowledge to 1.0.5 |
| 012fd6e | docs: record backlog, rules and dev-cycle state for #107 |
| 0ccec7d | fix: drop STX/ETX from Markdown text and code, pin line-start trim order |
| a18011d | docs: record review-loop R1 for #107 |
| ff2b1a3 | docs: state exactly where the line-start code span escape applies |
| cbe60c4 | docs: record review-loop R2 for #107 |
| 64e4ad4 | docs: record dev-cycle gate round 1 |
| 0141fd4 | docs: record dev-cycle gate round 2 and final report |
| （このコミット） | docs: correct the G1-1 thread state in the dev-cycle records |

### 設計ドキュメントからの逸脱

なし（DESIGN §7.3 に3つの規則を追記）。計画からの差分は次の2点:

- `p` / `figcaption` の分岐への `escape_code_span_line_start()` の呼び出しは入れなかった（ミューテーションが生き残り、40 万件の差分 fuzz で効くのが引用の中の入れ子の段落〔0 桁目ではない〕だけと分かったため）
- STX / ETX の除去（上記。ユーザー承認済み）

## review-loop（PR 前）

| ラウンド | 指摘 | 修正 | backlog |
| --- | --- | --- | --- |
| R1 | Medium 2（R1-1 STX / ETX のすり抜け、R1-2 順序のテスト）、Low 1（R1-3 記述のずれ）、対象外 1（R1-X1） | 3（R1-X1 は R1-1 と同時に解消） | 1（R1-X1 を「解消」として記録） |
| R2 | APPROVE（新規 Critical / High なし。R1-3 の記述の列挙を訂正） | 1 | 2（R2-X1・R2-L1、どちらも Low） |

## Codex / Copilot ゲート

| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
| --- | --- | --- | --- | --- | --- |
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 1 | 0 | 1 | 未収束 |
| G2 | Copilot | 0 | 0 | 0 | 収束（Approval recommended） |

### 修正した指摘

なし。

### 修正しなかった指摘

| ID | bot | 重大度 | 理由 | スレッド |
| --- | --- | --- | --- | --- |
| G1-1 | Copilot | Low | テストの docblock の「no longer longer than」を重複語とする指摘。重複ではなく「もはや〜より長くない」の意味で、提案どおりにすると意味が逆になる（誤検知）。backlog に記録。保留の返信の後、Copilot が G2 の再レビューで自分でスレッドを Resolve した（こちらは Resolve していない） | https://github.com/shinobiashi/saai-knowledge/pull/112#discussion_r4910591085 |

## 品質ゲート

- CI: green（G2 の対象 64e4ad4: PHP Quality https://github.com/shinobiashi/saai-knowledge/actions/runs/49254681967 、JS Quality https://github.com/shinobiashi/saai-knowledge/actions/runs/49254681964 。最終報告のコミット 0141fd4: PHP Quality https://github.com/shinobiashi/saai-knowledge/actions/runs/49257203444 、JS Quality https://github.com/shinobiashi/saai-knowledge/actions/runs/49257203285 ）
- 品質チェック: PHPCS / PHPStan green、PHPUnit 670 件 OK
- ミューテーション: 実装時 5 件、R1 の修正 5 件、独立レビュー（R2）9 件、すべて CAUGHT
- 描画: `bin/markdown-render-check.sh --from-html`（wp-env の実クラス）で 13 ケース。続くバッククォートの 7 件は 5 描画系すべて ok、行頭のコードスパンの 6 件は pymd 以外の 4 系 ok（拡張なしの pymd はトップレベルのフェンスを読まない既知の制約）。STX / ETX は手元の libxml2 2.15.4 で 5 ケース、4 系 ok
- 見た目: 対象外（表示〔テーマ・テンプレート・CSS・ブロック〕は変わらない）

## 次にできること（人間の判断）

- 保留分（G1-1、言い回しのみ）は backlog に残してあり、PR 上のスレッドは Copilot が Resolve 済み。直すなら、このテストを次に触るときに言い換える
- backlog の Low（R2-X1 リンク先のバッククォート、R2-L1 `setAccessible()`）を Issue にするか
- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`
- 1.0.5 のリリース前に: readme の Upgrade Notice（1.0.5）を `release-free prep` で書く（それまで `release-free.sh check` は FAIL する）。1.0.5 の残り（#108・#110）
