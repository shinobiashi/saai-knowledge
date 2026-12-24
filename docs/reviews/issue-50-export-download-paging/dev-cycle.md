# dev-cycle 状態: issue-50-export-download-paging

- CI: あり
- 記録: docs/reviews/issue-50-export-download-paging/
- タスク: Issue #50（無料版 1.1.0）— RAG エクスポートの管理画面ダウンロードのメモリを頭打ちにする
- 開始: 2026-12-24
- PR: 未作成
- 現在のステップ: 3（review-loop）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- Copilot: 依頼 0 回
- Codex: 依頼 0 回

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-24 19:40 | 0-1 | main 621a22c から開始。計画承認。ユーザー判断: 両形式とも一時ファイル（`php://temp`）経由で、全件できてから送る（Issue の「都度フラッシュ」はしない）。`paged` ではなく `(post_modified_gmt, ID)` の位置で辿る |
| 2026-12-24 19:50 | 2 | 実装。計画からの追加: (a) JSONL の送信は `fpassthru()` ではなく 64KB ずつ（実測で、出力バッファがあると全体を 1 回で渡し、2000 件で +449MB になった）、(b) `Heading_Anchors::forget()`（見出しのメモが KB 1 件ごとに約 5KB 残る）、(c) 位置が進まないときはエラー（SQL を書き換えるプラグインで無限ループになるのを止める） |
| 2026-12-24 19:50 | 2 | メモリの実測（tests サイト、約 21KB の KB 記事、ピークの増分）: main は 500 / 1000 / 2000 件で 52.0 / 103.6 / 206.8MB、変更後はどれも 22.9MB。時間は 2000 件で 9.4 秒 → 9.6 秒 |
| 2026-12-24 19:50 | 2 | 実 HTTP（tests サイト 10031、有料版あり、2000 件）: JSONL・CSV とも本文とヘッダーが main と一致。`ob_start()` の入れ子 + 紛れ込んだ出力・`zlib.output_compression`・`ob_gzhandler` でも本文は同じ。4 ページ目の DB エラーは 500。`products` 列は最後の 1 件だけに値が入る。確認用の投稿・mu-plugin は削除済み |
| 2026-12-24 19:50 | 2 | 品質チェック green: PHPCS 0 件、PHPStan No errors、PHPUnit 826 件（2964 assertions）、build 成功。対策を 1 つずつ外すミューテーション 17 種はすべてテストが検出 |
| 2026-12-24 19:50 | 2-5 | 見た目: 対象外（画面の表示と文言は変えない。増えた文言は 500 のエラー文だけ） |
