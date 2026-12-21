# dev-cycle 状態: issue-116-release-trial-script

- CI: あり（PR の CI は `bin/release-trial.sh` を動かさない。テストは手元だけ〔ユーザー判断〕。ワークフローは変えないので、試しのタグは要らない）
- 記録: docs/reviews/issue-116-release-trial-script/
- タスク: Issue #116（1.0.6）— リリースのワークフローを試すタグの確認と片付けを `bin/release-trial.sh` にまとめる
- 開始: 2026-12-21
- PR: 未作成
- 現在のステップ: 2（実装）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- Copilot: 依頼 0 回 / 未収束
- Codex: 依頼 0 回 / 未収束

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-21 14:10 | 0 | main a39eda4 から開始。作業ツリー clean、wp-env は起動済み。shellcheck 0.11・gh 2.102・/bin/bash 3.2。`woo-v1.0.0` には前の試しの run が 2 つ（4dd6eec・8503bef）残り、`v1.0.5` は注釈付きのタグ（タグのオブジェクト 88b550e、run の headSha 70b4f1b） |
| 2026-12-21 14:23 | 1 | 計画承認。ユーザー判断: テストは手元だけ（`.github/workflows/` は変えない）、`plan woo` は本番のタグを検出して止まるだけ、CLAUDE.md には足さない |
| 2026-12-21 | 2 | 実装。`bin/release-trial.sh`（plan / check / clean）、`bin/release-trial-test.sh`（46 件。/bin/bash 3.2 と bash 5 で全件 pass）、build-packaging.md の試しのタグの項。shellcheck 0.11 で警告なし、markdownlint（`-c .markdownlint.jsonc`）OK。実際の GitHub に読み取りだけで: `clean v1.0.4` / `clean v1.0.5` は exit 2、`clean v0.0.0-issue108` と `clean woo-v1.0.0` は DONE（Latest v1.0.5）、`check v1.0.5` は DONE。途中で見つけて直したもの: pipefail の下で `unzip -l \| grep -q` が SIGPIPE で偽になる（`grep -c` に）、途中で呼んだ `finish` が FAIL なしのとき止まらない（テストで検出。`exit 0` を追加）。テストの変異（スクリプトに削除のコマンドを足す）での検出確認は auto mode の分類器に止められたので行っていない |
