# dev-cycle 状態: issue-115-release-split-jobs

- CI: あり（ただし `release.yml` はタグの push でだけ走るので、PR の CI はこの変更を確かめない。試しのタグ `v0.0.0-issue115` で確かめる）
- 記録: docs/reviews/issue-115-release-split-jobs/
- タスク: Issue #115（無料版 1.0.6）— `release.yml` を、ZIP を作る `build`（`contents: read`）と Release を作る `release`（`contents: write`）のジョブに分ける（backlog R1-X1（issue-108））。`softprops/action-gh-release@v2` は `gh release create` に置き換える（R1-X2（issue-108））
- 開始: 2026-12-21
- PR: 未作成
- 現在のステップ: 2（実装）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- 順序の変更（計画で承認）: 実装のコミットの後、review-loop の前にブランチを push し、試しのタグを走らせる（`release-trial.sh plan` が push 済みを求めるため）
- Copilot: 依頼 0 回
- Codex: 依頼 0 回

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-21 18:20 | 0 | main 8a14411 から開始。作業ツリー clean、wp-env は起動済み（10030〜10033）。`.nvmrc` なし。gh の `release create` は、添付があると draft で作って添付・公開し、失敗すると自分の draft を消す（cli/cli の create.go）。v1.0.5 の Release のタイトルはタグ名 |
| 2026-12-21 18:35 | 1 | 計画承認。softprops は `gh release create` に置き換え。試しの Release は公開され一時的に Latest になる（#108 と同じ扱い）。`release-trial.sh` に不具合が出たら、この PR で直さずに確認する |
