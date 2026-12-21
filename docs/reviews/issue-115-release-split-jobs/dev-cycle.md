# dev-cycle 状態: issue-115-release-split-jobs

- CI: あり（ただし `release.yml` はタグの push でだけ走るので、PR の CI はこの変更を確かめない。試しのタグ `v0.0.0-issue115` で確かめる）
- 記録: docs/reviews/issue-115-release-split-jobs/
- タスク: Issue #115（無料版 1.0.6）— `release.yml` を、ZIP を作る `build`（`contents: read`）と Release を作る `release`（`contents: write`）のジョブに分ける（backlog R1-X1（issue-108））。`softprops/action-gh-release@v2` は `gh release create` に置き換える（R1-X2（issue-108））
- 開始: 2026-12-21
- PR: 未作成
- 現在のステップ: 3（review-loop）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- 順序の変更（計画で承認）: 実装のコミットの後、review-loop の前にブランチを push し、試しのタグを走らせる（`release-trial.sh plan` が push 済みを求めるため）
- Copilot: 依頼 0 回
- Codex: 依頼 0 回

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-21 18:20 | 0 | main 8a14411 から開始。作業ツリー clean、wp-env は起動済み（10030〜10033）。`.nvmrc` なし。gh の `release create` は、添付があると draft で作って添付・公開し、失敗すると自分の draft を消す（cli/cli の create.go）。v1.0.5 の Release のタイトルはタグ名 |
| 2026-12-21 18:35 | 1 | 計画承認。softprops は `gh release create` に置き換え。試しの Release は公開され一時的に Latest になる（#108 と同じ扱い）。`release-trial.sh` に不具合が出たら、この PR で直さずに確認する |
| 2026-12-21 18:47 | 2 | 実装コミット 2 件（c4b14c7 `release.yml` の分割、dd3e986 build-packaging.md・release-free の SKILL.md・状態ファイル）。`actionlint` ok、`composer verify` green（PHPCS / PHPStan / PHPUnit 670 件）。初回 push（PR なし、HEAD dd3e986、T=2026-12-21T09:48:50Z）。Obsidian の release-free のノートを更新 |
| 2026-12-21 18:50 | 2 | 試しのタグ（ユーザー承認）: `release-trial.sh plan free 115` OK → `v0.0.0-issue115` を dd3e986 に push → run 50773886159 green（https://github.com/shinobiashi/saai-knowledge/actions/runs/50773886159）。`check` DONE。個別の確認: `GITHUB_TOKEN Permissions` は Build ZIP が `Contents: read`、Create GitHub Release が `Contents: write`。release ジョブの手順は download-artifact・照合・`gh release create` だけ（npm・setup-node なし）。SHA-256 は build のログ = release ジョブの照合 = Release の添付 = artifact（`0c318dd6…c6e8`）。Release はタイトル = タグ、generated notes、公開、prerelease でない、作成者 github-actions[bot]、231,480 バイトで v1.0.5 と同じ形、一時的に Latest。ジョブの annotation なし（Node 20 の警告なし。download-artifact のログに Node の `DEP0005 Buffer()` の DeprecationWarning が 1 行） |
| 2026-12-21 19:05 | 2 | 片付け（ユーザー承認）: `gh release delete v0.0.0-issue115 --yes --cleanup-tag` → `clean` DONE（Latest は v1.0.5 に戻った）。`release-trial.sh` は plan → check → clean まで食い違いなし。backlog R1-X1・R1-X2（issue-108）を解消、R1-X1（issue-113）に `release.yml` の分を追記、G3-3（issue-116）を無料版確認済みに |
