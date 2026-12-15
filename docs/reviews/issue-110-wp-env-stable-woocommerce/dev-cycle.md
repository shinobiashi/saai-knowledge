# dev-cycle 状態: issue-110-wp-env-stable-woocommerce

- CI: あり（E2E ジョブが `.wp-env.json` を使うので、PR の CI でこの変更を確かめられる）
- 記録: docs/reviews/issue-110-wp-env-stable-woocommerce/
- タスク: Issue #110（1.0.5）— `.wp-env.json` の WooCommerce などが trunk（ベータ版）を取るのを、安定版にする
- 開始: 2026-12-15
- PR: 未作成
- 現在のステップ: 2（実装）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- Copilot: 依頼 0 回
- Codex: 依頼 0 回

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-15 | 0 | main e20cb82 から開始。作業ツリー clean、wp-env は起動済み（10030〜10033）。Issue の案の `woocommerce.latest-stable.zip` は、wp-env 10.39.0 ではディレクトリ名が `woocommerce.latest-stable` になり、有料版の `Requires Plugins: woocommerce` が満たされない。`#/woocommerce.zip` を付ければ `woocommerce` になることを wp-env の関数で確認 |
| 2026-12-15 | 1 | 計画承認。URL は `<slug>.latest-stable.zip#/<slug>.zip`、ほかの 3 プラグインもそろえる、ベータ版での確認のジョブは作らない、CI は版をログに出すだけ |
| 2026-12-15 | 2 | `npx wp-env start --update` exit 0。4 プラグインとも取り直し（inode と更新時刻が変化）、dev・tests とも `plugins/woocommerce` に 11.3.2、有料版も有効。`release-free.sh latest --env` の wp-env の 2 行が OK。E2E 32 passed、`composer verify` green（PHPUnit 670 件）。ディレクトリ名がずれると有効化が exit 1 になることはダミーのプラグインで確認 |
