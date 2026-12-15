# dev-cycle 状態: issue-108-release-persist-credentials

- CI: あり（ただし `release.yml` はタグの push でだけ走るので、PR の CI はこの変更を確かめない。試しのタグで確かめる）
- 記録: docs/reviews/issue-108-release-persist-credentials/
- タスク: Issue #108（無料版 1.0.5）— `release.yml` の checkout に `persist-credentials: false` を付け、`contents: write` のトークンを `npm ci`・ビルドから読めないようにする（backlog R1-X1（issue-100））
- 開始: 2026-12-14
- PR: #114 https://github.com/shinobiashi/saai-knowledge/pull/114
- 現在のステップ: 完了（最終報告済み。マージは人間）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- Copilot: 依頼 3 回 / 上限（G1 で 2 件・G2 で 1 件を修正、G3 の 1 件は既知の backlog R1-X1（issue-108）で保留）
- Codex: 依頼 1 回 / 収束（G1 で新規指摘なし）

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-14 | 0 | main 670d230 から開始。作業ツリー clean、wp-env は起動済み（10030〜10033）。`softprops/action-gh-release@v2` の `token` 既定は `github.token`（API で Release を作るので git の資格情報は不要）、`make_latest` は未指定（API の既定 `true`）、immutable releases は無効。範囲外: リポジトリの既定のトークン権限が write で、`ci-js.yml` / `ci-php.yml` に `permissions:` が無い |
| 2026-12-15 | 1 | 計画承認。ユーザー判断: (1) 確かめ方は試しのタグ（`v0.0.0-issue108`。push・Release とタグの削除はその時点で承認を取る）、(2) CI の既定トークン権限は別 Issue（Version 1.0.5）で起票 |
| 2026-12-15 | 2 | 実装コミット 2 件（9002040 `release.yml` の checkout に `persist-credentials: false` とコメント、2d00e80 build-packaging.md と状態ファイル）。`actionlint` ok、`composer verify` green（PHPCS / PHPStan / PHPUnit 670 件）。JS の変更なしで build は省略。範囲外の件は Issue #113（Version 1.0.5）で起票 |
| 2026-12-15 | 3 | review-loop R1: APPROVE（Critical / High なし。自己レビュー + 独立レビュー〔Fable〕）。R1-1（Medium、実走が未確認）は試しのタグで。R1-2（コメントとルールの言い切りが強い）・R1-3（試しのタグの手順を最上位へ）・R1-4（失敗時の片付け）・R1-6（開始日）は自分の記述なので Low でも修正（11e6980・cee4600）。R1-X1（ジョブの分割、Medium）・R1-X2〜X4・R1-L5（Low）は backlog |
| 2026-12-15 12:05 | 3 | 試しのタグ（ユーザー承認）: `v0.0.0-issue108` を cee4600 に push → run 49452194296 green（https://github.com/shinobiashi/saai-knowledge/actions/runs/49452194296）。Release に `saai-knowledge.zip`（231,442 バイト）、checkout のログに `persist-credentials: false` と「Removing auth」（`--unset-all http.https://github.com/.extraheader`、`npm ci` より前）。試しの Release は一時的に Latest。`gh release delete --yes --cleanup-tag` で Release とリモートのタグを削除（ローカルのタグも gh が削除）、Latest は自動で v1.0.4 に戻り、draft も残っていない。ルールに反映し、backlog R1-X1（issue-100）を解消に |
| 2026-12-15 | 3 | review-loop R2: **APPROVE**（R1 の Medium〔R1-1〕は試しの run で解消、新規 Critical / High なし。自己検証 + 独立検証）。新規 Low 3 件（R2-1 ジョブの分割を `release.yml` / `release-woo.yml` で書き分け、R2-2 失敗時のローカルのタグの削除、R2-3 R1.md の記録）はこの差分自身の記述なので修正。ループ終了 |
| 2026-12-15 12:18 | 4 | 初回 push（HEAD 62921d2、T=2026-12-15T03:17:47Z）、PR #114 作成（マイルストーン Version 1.0.5、`Closes #108`） |
| 2026-12-15 12:31 | 6-7 | G1: CI green（62921d2）の後に両 bot へ依頼（Codex は @codex review、Copilot は gh pr edit で登録確認）。Codex「Didn't find any major issues」で収束。Copilot はスレッド 2 件（G1-1 R2.md の修正後HEAD が未記入、G1-2 状態ファイルの PR 欄）、レビュー本文 2 本も同じ 2 件。どちらも記録の正確さで、手元で直していたものを 2fc549c で修正 |
| 2026-12-15 12:32 | 7 | G1 の記録（fa21c07）を push、G1-1・G1-2 に返信して Resolve、ラウンドのサマリをコメント |
| 2026-12-15 12:47 | 6-7 | G2: CI green（fa21c07）の後に Copilot へ依頼（Codex は収束済み）。新規スレッド 0、レビュー本文「Needs a closer look」に 1 件（G2-1: 試しの run が途中で落ちたときの draft を消す手順が無い）→ 3abbbf9 で修正。ワークフローは変わらないので試しのタグはやり直さない |
| 2026-12-15 12:48 | 7 | G2 の記録（00e541b）を push、ラウンドのサマリをコメント（G2-1 はスレッドが無いのでサマリに） |
| 2026-12-15 13:00 | 6-7 | G3: CI green（00e541b）の後に Copilot へ依頼（3 回目）。新規スレッド 0、レビュー本文「Needs a closer look」に 1 件（G3-1: 同じジョブの npm ci・ビルドから後続の Release アクションへの干渉。ジョブの分割の確認）。backlog R1-X1（issue-108）と同じ既知の範囲外の点なので保留。Copilot は上限 |
| 2026-12-15 13:05 | 8 | 最終報告（final-report.md） |
