# dev-cycle 状態: issue-107-markdown-backtick-runs

- CI: あり
- 記録: docs/reviews/issue-107-markdown-backtick-runs/
- タスク: Issue #107（無料版）— Markdown 出力で、0 桁目から3つ以上のバッククォートで始まるコードスパンを Python-Markdown の fenced_code が開きフェンスとして読む不具合（R1-X2（issue-94））と、コードスパン・フェンスのバッククォート同士が続いて閉じなくなる不具合（R1-X3（issue-94）。リスト項目の中の `<code>` + `<pre>`、隣り合う `<code>`）を直す。無料版を 1.0.5 に bump
- 開始: 2026-12-14
- PR: #112 https://github.com/shinobiashi/saai-knowledge/pull/112
- 現在のステップ: 完了（最終報告済み。マージは人間）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- Copilot: 依頼 2 回 / 収束（G2 で新規指摘なし、Approval recommended）
- Codex: 依頼 1 回 / 収束（G1 で新規指摘なし）

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-14 16:05 | 0 | main d3d4615 から開始。作業ツリー clean、wp-env は起動済み（10030〜10033）。ローカル PHP のハーネスで main の再現を確認（R1-X2: pymd / pymd-fenced / pymd-extra で生の `<script>`、R1-X3: リスト項目の `<code>` + `<pre>` は5系すべて、段落の `<code><code>` は commonmark / markdown-it） |
| 2026-12-14 16:51 | 1 | 計画承認。R1-X2 は 0 桁目に来る2箇所（`p` / `figcaption`、`convert_children()` の行頭のインライン）だけで、3つ以上のバッククォートの後ろに改行以外が続く行の先頭に `&#32;`（`escape_line_start()` に入れるとリスト項目・引用の `<pre>` まで変わるので分ける）。R1-X3 は `convert_children()` と `convert_list()` の連結で、バッククォート同士が接するときに空白を補う。要判断事項: R1-X2 の再現はトップレベルのフェンスを含むので pymd（拡張なし）はフェンス単体と同じ既知の制約（4系 ok を完了条件）、文字のバッククォートの直後のインラインコードにも空白が入る副作用、引用・リスト項目の中の段落の先頭の不要な `&#32;` を許容 |
| 2026-12-14 17:20 | 2 | 実装コミット 2 件（8f050ab 本体 + テスト 3 件 + DESIGN §7.3、57167ee 1.0.5 に bump + Changelog）。計画からの変更: `escape_code_span_line_start()` は `convert_children()` の行頭のインラインだけに掛ける（`p` / `figcaption` の分岐の呼び出しはミューテーションで生き残り、fuzz 40 万件でも引用の中の入れ子の段落〔0 桁目でない〕でしか効かないので外した）。品質チェック green（PHPCS / PHPStan / PHPUnit 669 件。JS の変更なしで build は省略）。ミューテーション 5 件（行頭の呼び出し・`{3,}` を `{1,}`・先読みを外す・2 箇所の `backtick_separator()`）すべて CAUGHT。`markdown-render-check.sh --from-html --expect-text '<script>alert(1)</script>'` で 13 ケース: R1-X3 の 7 件は5系すべて ok、R1-X2 の 6 件は pymd 以外の4系 ok（pymd はトップレベルのフェンスを読まない既知の制約で、`<pre>` 単体と同じ）。backlog R1-X2・R1-X3（issue-94）を解消に、`.claude/rules/markdown-export.md` の落とし穴 2・3 を更新 |
| 2026-12-14 18:30 | 3 | review-loop R1: CHANGES REQUESTED（Medium 2 件。自己レビュー + 独立レビュー〔差分 fuzz 20,000 件で退行 0 件〕）。R1-1: Python-Markdown が解析の前に消す U+0002 / U+0003（`&#2;`）を行頭に置くと 0 桁目のエスケープと既存の `~~~` のエスケープをすり抜ける（main でも同じ。libxml2 2.15 で再現、wp-env の 2.13 は解析で落とす）。計画外なのでユーザーに確認し、この PR で直すことに（`strip_parser_markers()` を `escape_text()`・`render_inline_code()`・`render_code_fence()` の入口に）。同じ根の対象外 R1-X1（コードの中の STX / ETX で区切りの長さがずれる）も同時に解消。R1-2: `ltrim()` と escape の順序のテストを追加。R1-3（Low、記述のずれ）はこの差分自身の記述なので DESIGN・docblock・ルール・readme で訂正。0ccec7d。品質チェック green（PHPUnit 670 件）、ミューテーション 5 件 CAUGHT |
| 2026-12-14 19:05 | 3 | review-loop R2: **APPROVE**（R1-1・R1-2 とも解消、新規 Critical / High なし。独立レビューのミューテーション 9 件・STX / ETX の通しの描画）。R1-3 の記述（`&#32;` が付く箇所）の列挙が足りなかったので DESIGN・docblock を訂正（ff2b1a3）。範囲外 R2-X1（リンク先のバッククォート、Low）・R2-L1（`setAccessible()`、Low）を backlog へ。ループ終了 |
| 2026-12-14 18:13 | 4 | 初回 push（HEAD cbe60c4、T=2026-12-14T09:13:18Z）、PR #112 作成（マイルストーン Version 1.0.5） |
| 2026-12-14 18:28 | 6-7 | G1: CI green（cbe60c4）の後に両 bot へ依頼（Codex は @codex review、Copilot は gh pr edit で登録確認。Copilot は PR 作成時にも自動レビュー済み）。Codex「Didn't find any major issues」で収束。Copilot はスレッド 1 件（G1-1、テストの docblock の「no longer longer than」を重複語とする指摘。意味が逆になる提案なので誤検知・Low として保留、backlog へ）。修正なし |
| 2026-12-14 18:30 | 7 | G1 の記録（64e4ad4）を push、保留 G1-1 に返信（未解決のまま）、ラウンドのサマリをコメント |
| 2026-12-14 18:43 | 6-7 | G2: CI green（64e4ad4）の後に Copilot へ依頼（Codex は収束済み）。新規スレッド 0、本文「Approval recommended」で収束。両 bot 収束 |
| 2026-12-14 18:45 | 8 | 最終報告（final-report.md） |
| 2026-12-14 18:55 | 8 | 最終報告のコミット 0141fd4 の CI green。G1-1 のスレッドは Copilot が G2 の再レビューで自分で Resolve していた（`resolvedBy: Copilot`、こちらは保留の返信のみ）ので、G2.md・final-report.md の記述を訂正 |
