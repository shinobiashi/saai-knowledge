# dev-cycle 状態: issue-105-wp-cli-memory-limit

- CI: あり
- 記録: docs/reviews/issue-105-wp-cli-memory-limit/
- タスク: Issue #105 — CI の E2E ジョブが wp-env の起動（afterStart の `wp rewrite structure --hard`）で PHP のメモリ不足（128M）になる件を直す
- 開始: 2026-12-13
- PR: 未作成
- 現在のステップ: 4（push・PR 作成）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）
- Copilot: 依頼 0 回 / 未収束
- Codex: 依頼 0 回 / 未収束

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-13 17:00 | 0 | main 364cc88 から開始。作業ツリー clean、wp-env は起動済み（10030 / 10031）。main の CI（83ddb42、run 49082188604）でも同じ箇所で失敗することを確認 |
| 2026-12-13 17:20 | 1 | 原因を特定: WP-CLI 3.0.0（2026-12-01、wp-cli/wp-cli#6207）がブート後の `memory_limit=-1` をやめ、WooCommerce の `WC_CLI_Runner::after_wp_load` が毎回組み立てる REST のルート一覧（手元でピーク約 138MB）が 128M を超える。WP-CLI 3.0 の既定コンテキスト `auto`（#6255）で plugin / theme だけ admin コンテキスト（256M）になるため、CI では `rewrite` で初めて落ちた。CI の `wordpress:cli` は `cli-3.0.1` と同じダイジェスト、手元のイメージは 2.12.0。手元で 3.0 の挙動を `--require` のフックで再現して OOM、`WP_MEMORY_LIMIT=256M` で通ることを確認 |
| 2026-12-13 17:35 | 1 | 計画承認: `.wp-env.json` の `config` に `WP_MEMORY_LIMIT: 256M`、`.claude/rules/testing.md` の #105 の記述を原因と対処に書き換え。完了条件は PR の CI で E2E ジョブが green |
| 2026-12-13 17:55 | 2 | 実装コミット 2 件（6ed6acc `.wp-env.json`、7c1b588 rules）。`npx wp-env start` で反映し、cli・tests-cli とも `WP_MEMORY_LIMIT=256M`。WP-CLI 3.0 を再現するフックで `wp rewrite structure "/%postname%/" --hard` が親・子（`rewrite flush`）とも 256M で通る（ピーク cli 138.2MB / tests-cli 134.0MB）。品質チェック green: PHPCS・PHPStan、PHPUnit 666 件、`npm run build`、手元の E2E 32 件 |
| 2026-12-13 18:05 | 3 | review-loop R1 で APPROVE（Critical / High / Medium なし。自己レビュー + 独立サブエージェント）。Low 4 件（R1-L1〜L4、この PR で書いた rules の記述の正確さと、`.wp-env.json` を testing.md の `paths` に入れる）は修正（1d929d0）、R1-L5（`wp plugin check` は admin の 256M のまま。未検証）と R1-X1（差分範囲外）は backlog |
