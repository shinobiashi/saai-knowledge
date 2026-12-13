# dev-cycle 状態: issue-105-wp-cli-memory-limit

- CI: あり
- 記録: docs/reviews/issue-105-wp-cli-memory-limit/
- タスク: Issue #105 — CI の E2E ジョブが wp-env の起動（afterStart の `wp rewrite structure --hard`）で PHP のメモリ不足（128M）になる件を直す
- 開始: 2026-12-13
- PR: #106 https://github.com/shinobiashi/saai-knowledge/pull/106
- 現在のステップ: 完了（最終報告: final-report.md）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- Copilot: 依頼 1 回 / 収束（G1 は本文のみ 1 件。E2E pending の確認で、CI green により対応済み）
- Codex: 依頼 1 回 / 収束（G1 で新規指摘なし）

## ログ

（16:30〜17:05 の時刻は概算。17:18 以降はコミット・push の時刻）

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-13 16:30 | 0 | main 364cc88 から開始。作業ツリー clean、wp-env は起動済み（10030 / 10031）。main の CI（83ddb42、run 49082188604）でも同じ箇所で失敗することを確認 |
| 2026-12-13 16:45 | 1 | 原因を特定: WP-CLI 3.0.0（2026-12-01、wp-cli/wp-cli#6207）がブート後の `memory_limit=-1` をやめ、WooCommerce の `WC_CLI_Runner::after_wp_load` が毎回組み立てる REST のルート一覧（手元でピーク約 138MB）が 128M を超える。WP-CLI 3.0 の既定コンテキスト `auto`（#6255）で plugin / theme だけ admin コンテキスト（256M）になるため、CI では `rewrite` で初めて落ちた。CI の `wordpress:cli` は `cli-3.0.1` と同じダイジェスト、手元のイメージは 2.12.0。手元で 3.0 の挙動を `--require` のフックで再現して OOM、`WP_MEMORY_LIMIT=256M` で通ることを確認 |
| 2026-12-13 17:05 | 1 | 計画承認: `.wp-env.json` の `config` に `WP_MEMORY_LIMIT: 256M`、`.claude/rules/testing.md` の #105 の記述を原因と対処に書き換え。完了条件は PR の CI で E2E ジョブが green |
| 2026-12-13 17:18 | 2 | 実装コミット 2 件（6ed6acc `.wp-env.json`、7c1b588 rules）。`npx wp-env start` で反映し、cli・tests-cli とも `WP_MEMORY_LIMIT=256M`。WP-CLI 3.0 を再現するフックで `wp rewrite structure "/%postname%/" --hard` が親・子（`rewrite flush`）とも 256M で通る（ピーク cli 138.2MB / tests-cli 134.0MB）。品質チェック green: PHPCS・PHPStan、PHPUnit 666 件、`npm run build`、手元の E2E 32 件 |
| 2026-12-13 17:30 | 3 | review-loop R1 で APPROVE（Critical / High / Medium なし。自己レビュー + 独立サブエージェント）。Low 4 件（R1-L1〜L4、この PR で書いた rules の記述の正確さと、`.wp-env.json` を testing.md の `paths` に入れる）は修正（1d929d0）、R1-L5（`wp plugin check` は admin の 256M のまま。未検証）と R1-X1（差分範囲外）は backlog |
| 2026-12-13 17:30 | 4 | 初回 push（HEAD 4d89814、T=2026-12-13T08:30:48Z）、PR #106 作成 |
| 2026-12-13 17:52 | 5 | CI（4d89814、run 49087511412）: 「Start wp-env」は通った（#105 の本題は解消）。E2E は 23 passed / 9 failed で、失敗は有料版の spec だけ（linked-products-panel 2、product-blocks 4、product-page 3）。何も依頼していない（exit 3）。トレースの `activePlugins` で、tests サイトの有料版が**有効になっていない**ことを確認。WooCommerce の直後に有効化される有料版だけが抜けている。WooCommerce は新規インストールで `_wc_activation_redirect`（30 秒）を置き、`admin_init` で `wp_safe_redirect()` + `exit` する。WP-CLI 3.0 の `plugin` コマンドは admin コンテキスト（管理者でログインして `admin_init` まで走る）なので、wp-env の `wp plugin activate saai-knowledge-for-woocommerce` がコマンドの前に exit 0 で終わる。計画のリスク欄の「admin コンテキストの影響」に当たるので停止して確認 |
| 2026-12-13 18:05 | 5 | ユーザー判断: **この PR で afterStart を直す**。`bin/wp-env-configure-permalinks.sh` で有料版も有効にし、afterStart の 2 つのスクリプトの WP-CLI を `--context=cli` で走らせる（085cba8）。rules と release-free スキルの手順 4 にも `--context=cli`（d03cccb）。手元で、tests サイトの有料版を無効にして `_wc_activation_redirect` を置いた状態からスクリプトで有効になること（transient は消費されない = `admin_init` が走らない）、E2E 32 件・lint・shellcheck を確認。release-free の変更を Obsidian のノートに反映 |
| 2026-12-13 18:26 | 6〜7 | CI（69bd63e、run 49091379928）green、**E2E 32 passed**。G1 を依頼（T=2026-12-13T09:13:05Z）。Codex は "Didn't find any major issues"（収束）。Copilot はスレッド 0・本文 1（G1-1: E2E が pending なので実行時の確認が要る。No open issues）→ CI green で対応済み、PR 本文の完了条件にチェック（収束）。修正なし。サマリーコメントを投稿 |
| 2026-12-13 18:28 | 8 | 最終報告を書いて完了（a90a4bc） |
