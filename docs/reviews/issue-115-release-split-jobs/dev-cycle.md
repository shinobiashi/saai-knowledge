# dev-cycle 状態: issue-115-release-split-jobs

- CI: あり（ただし `release.yml` はタグの push でだけ走るので、PR の CI はこの変更を確かめない。試しのタグ `v0.0.0-issue115` で確かめる）
- 記録: docs/reviews/issue-115-release-split-jobs/
- タスク: Issue #115（無料版 1.0.6）— `release.yml` を、ZIP を作る `build`（`contents: read`）と Release を作る `release`（`contents: write`）のジョブに分ける（backlog R1-X1（issue-108））。`softprops/action-gh-release@v2` は `gh release create` に置き換える（R1-X2（issue-108））
- 開始: 2026-12-21
- PR: #123 https://github.com/shinobiashi/saai-knowledge/pull/123
- 現在のステップ: 完了（最終報告済み。マージは人間）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- 順序の変更（計画で承認）: 実装のコミットの後、review-loop の前にブランチを push し、試しのタグを走らせる（`release-trial.sh plan` が push 済みを求めるため）
- Copilot: 依頼 3 回 / 上限（G1-1 保留、G2-1 修正、G3-1・G3-2 保留）
- Codex: 依頼 1 回 / 収束（G1 で新規指摘なし）

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-21 18:20 | 0 | main 8a14411 から開始。作業ツリー clean、wp-env は起動済み（10030〜10033）。`.nvmrc` なし。gh の `release create` は、添付があると draft で作って添付・公開し、失敗すると自分の draft を消す（cli/cli の create.go）。v1.0.5 の Release のタイトルはタグ名 |
| 2026-12-21 18:35 | 1 | 計画承認。softprops は `gh release create` に置き換え。試しの Release は公開され一時的に Latest になる（#108 と同じ扱い）。`release-trial.sh` に不具合が出たら、この PR で直さずに確認する |
| 2026-12-21 18:47 | 2 | 実装コミット 2 件（c4b14c7 `release.yml` の分割、dd3e986 build-packaging.md・release-free の SKILL.md・状態ファイル）。`actionlint` ok、`composer verify` green（PHPCS / PHPStan / PHPUnit 670 件）。初回 push（PR なし、HEAD dd3e986、T=2026-12-21T09:48:50Z）。Obsidian の release-free のノートを更新 |
| 2026-12-21 18:50 | 2 | 試しのタグ（ユーザー承認）: `release-trial.sh plan free 115` OK → `v0.0.0-issue115` を dd3e986 に push → run 50773886159 green（https://github.com/shinobiashi/saai-knowledge/actions/runs/50773886159）。`check` DONE。個別の確認: `GITHUB_TOKEN Permissions` は Build ZIP が `Contents: read`、Create GitHub Release が `Contents: write`。release ジョブの手順は download-artifact・照合・`gh release create` だけ（npm・setup-node なし）。SHA-256 は build のログ = release ジョブの照合 = Release の添付 = artifact（`0c318dd6…c6e8`）。Release はタイトル = タグ、generated notes、公開、prerelease でない、作成者 github-actions[bot]、231,480 バイトで v1.0.5 と同じ形、一時的に Latest。ジョブの annotation なし（Node 20 の警告なし。download-artifact のログに Node の `DEP0005 Buffer()` の DeprecationWarning が 1 行） |
| 2026-12-21 19:05 | 2 | 片付け（ユーザー承認）: `gh release delete v0.0.0-issue115 --yes --cleanup-tag` → `clean` DONE（Latest は v1.0.5 に戻った）。`release-trial.sh` は plan → check → clean まで食い違いなし。backlog R1-X1・R1-X2（issue-108）を解消、R1-X1（issue-113）に `release.yml` の分を追記、G3-3（issue-116）を無料版確認済みに |
| 2026-12-21 19:35 | 3 | review-loop R1: APPROVE（Critical / High / Medium なし。自己レビュー + 独立レビュー）。Low 4 件（R1-1 残った draft を `gh release delete <タグ>` で消すと本番を消しうる、R1-2 rerun で artifact が取れないときの手、R1-3 build で落ちたときのタグの消し方、R1-4 build の npm キャッシュが ZIP の中身に届く経路）はこの差分の記述なので修正（c20a627）。範囲外 2 件・キャッシュを外すかの判断 1 件は backlog（R1-X1・R1-X2・R1-L1（issue-115））。ワークフローは変わらないので試しはやり直さない |
| 2026-12-21 19:50 | 3 | review-loop R2: **APPROVE**（R1 の 4 件すべて解消、新規 Critical / High なし）。新規 Low 2 件（R2-1 draft の id を取るコマンドに `--paginate`、R2-2 R1.md の記録）を修正（b6a0978・2321528）。ループ終了。Obsidian の release-free のノートに R1・R2 の修正を反映 |
| 2026-12-21 19:37 | 4 | push（HEAD 91f1607、T=2026-12-21T10:36:48Z）、PR #123 作成（マイルストーン Version 1.0.6、`Closes #115`）。状態ファイルの PR 欄を記録用のコミットで更新 |
| 2026-12-21 19:38 | 5-6 | 記録の push（HEAD 80f915a、T=2026-12-21T10:37:26Z）。初回 push の T（10:36:48Z）で `gate-threads.sh status` → 未解決 0・Copilot の本文 0。`request-gate-review.sh 123 --since 10:37:26Z --request-codex --wait-ci` で G1 を依頼（CI の green を待ってから） |
| 2026-12-21 19:47 | 6-7 | G1: CI green（80f915a。PHP Quality 50782030240・JS Quality 50782030090）の後に両 bot へ依頼（Copilot は pending reviewer で登録確認、Codex は @codex review）。Copilot はスレッド 0、本文 2 本（10:39・10:45）とも「Approval recommended / No open issues」。Codex は「Didn't find any major issues」。両 bot 収束で修正なし |
| 2026-12-21 19:53 | 7 | G1 の記録（743dc40）を push、ラウンドのサマリをコメント（未解決 0） |
| 2026-12-21 19:55 | 8 | 最終報告（final-report.md） |
| 2026-12-21 20:05 | 7 | 最後のコミット 4b457fa の CI green。Copilot が 743dc40・4b457fa に依頼なしでレビュー: 4b457fa は Approval recommended、743dc40 の本文に 1 件（G1-1: 公開の直後にランナーが止まると公開済みの Release が残り、やり直しが落ちる）→ Low で保留（backlog）。指摘を保留にした bot は未収束なので、Copilot に G2 を依頼する |
| 2026-12-21 20:10 | 6-7 | G2（Copilot のみ、a0c6246、T=2026-12-21T11:01:52Z）: CI green の後に依頼。スレッド 1 件（G2-1: 最終報告が G1-1 と G2 の状態を反映していない、Low）を修正（3626b52）。本文 2 本は同じスレッドを指す。Copilot は未収束なので G3 を依頼する（3 回目。修正があっても再依頼はしない） |
| 2026-12-21 20:35 | 6-7 | G3（Copilot のみ、54ed5ad、T=2026-12-21T11:16:47Z）: CI green の後に依頼。スレッド 0、本文 2 本に 1 件ずつ（G3-1: download-artifact@v8 を SHA で固定していない → 既出の R1-X2（issue-115）で保留、G3-2: ゲートの状態についての本文 → 保留）。依頼 3 回で上限、再依頼しない |
| 2026-12-21 20:40 | 8 | 最終報告を G3 まで反映して書き直した |
