# dev-cycle 状態: issue-116-release-trial-script

- CI: あり（PR の CI は `bin/release-trial.sh` を動かさない。テストは手元だけ〔ユーザー判断〕。ワークフローは変えないので、試しのタグは要らない）
- 記録: docs/reviews/issue-116-release-trial-script/
- タスク: Issue #116（1.0.6）— リリースのワークフローを試すタグの確認と片付けを `bin/release-trial.sh` にまとめる
- 開始: 2026-12-21
- PR: #122 https://github.com/shinobiashi/saai-knowledge/pull/122
- 現在のステップ: 完了（最終報告済み。マージ待ち）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- Copilot: 依頼 3 回 / 上限（G3 でも新規指摘あり）
- Codex: 依頼 1 回 / 収束（G1 で新規指摘なし）

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-21 14:10 | 0 | main a39eda4 から開始。作業ツリー clean、wp-env は起動済み。shellcheck 0.11・gh 2.102・/bin/bash 3.2。`woo-v1.0.0` には前の試しの run が 2 つ（4dd6eec・8503bef）残り、`v1.0.5` は注釈付きのタグ（タグのオブジェクト 88b550e、run の headSha 70b4f1b） |
| 2026-12-21 14:23 | 1 | 計画承認。ユーザー判断: テストは手元だけ（`.github/workflows/` は変えない）、`plan woo` は本番のタグを検出して止まるだけ、CLAUDE.md には足さない |
| 2026-12-21 14:33 | 2 | 実装。`bin/release-trial.sh`（plan / check / clean）、`bin/release-trial-test.sh`（46 件。/bin/bash 3.2 と bash 5 で全件 pass）、build-packaging.md の試しのタグの項。shellcheck 0.11 で警告なし、markdownlint（`-c .markdownlint.jsonc`）OK。実際の GitHub に読み取りだけで: `clean v1.0.4` / `clean v1.0.5` は exit 2、`clean v0.0.0-issue108` と `clean woo-v1.0.0` は DONE（Latest v1.0.5）、`check v1.0.5` は DONE。途中で見つけて直したもの: pipefail の下で `unzip -l \| grep -q` が SIGPIPE で偽になる（`grep -c` に）、途中で呼んだ `finish` が FAIL なしのとき止まらない（テストで検出。`exit 0` を追加）。テストの変異（スクリプトに削除のコマンドを足す）での検出確認は auto mode の分類器に止められたので行っていない |
| 2026-12-21 15:57 | 3 | review-loop R1: 自己レビュー + 独立レビュー（Fable）。Medium 4 件（`q` の失敗を「該当なし」と読む、タグが origin に無いと `check` が前の試しの run で通る、`check` が公開の有料版 Release に削除を勧める、失敗の経路のテストが無い）を 1584248 で修正。Low 10 件を backlog へ（R1-L6 は R1-1 の修正で解消）。テスト 65 件 pass。実物で `check woo-v0.0.0 --expect-failure` はタグが無いので NG（以前は DONE） |
| 2026-12-21 16:18 | 3 | review-loop R2: **APPROVE**。R1 の 4 件はすべて解消（自己検証の変異 16 件がすべて CAUGHT、独立検証〔Fable〕も同じ判定）。新規の Medium 1 件（`check` で JSON が読めない場合のテスト）と Low 1 件（ヘッダーの exit 2 の説明）を 80fb371 で修正（追加の変異 3 件も CAUGHT）。Low 2 件を backlog へ。テスト 67 件 pass。review-loop は合計 2 ラウンド、修正 6 件、backlog 12 件 |
| 2026-12-21 16:19 | 4 | 初回 push（HEAD 874d4a8、T=2026-12-21T07:18:57Z）、PR #122 を作成（マイルストーン Version 1.0.6）。実物で `plan free 116`・`plan woo 116` を読み取りだけで実行し、どちらも計画どおりのコマンドを表示（タグは付けていない） |
| 2026-12-21 16:24 | 5 | CI red（run 50750243044）: PHPUnit の 6 ジョブが「Install WordPress test suite」で、`develop.svn.wordpress.org` の 504 Gateway Time-out により落ちた（PHPCS・PHPStan は green）。この PR は PHP に触れず、手元からも SVN がタイムアウトする。依頼は出ていない（`--wait-ci` が exit 3）。SVN が戻るのを待って `gh run rerun --failed` し、G1 をやり直す |
| 2026-12-21 16:47 | 5 | SVN が戻ったので `gh run rerun 50750243044 --failed`。CI green |
| 2026-12-21 17:00 | 6・7 | G1: Codex は指摘なし（収束）。Copilot はスレッド 1 件 + 本文 2 本（PR 作成時の自動レビューと依頼への応答。本文は backlog の R1-L2・R1-L5・R1-L9 と同じ内容）。G1-1（build-packaging.md の手順 3）・G1-2（ローカルのタグだけを根拠に有料版の Release を消しうる）・G1-3（`plan woo` が main 上の HEAD にタグのコマンドを出す）を 3b7731b で修正、G1-4（権限の無いトークンでは draft が見えない）は保留。テスト 70 件 pass、追加のガードの変異 2 件は CAUGHT。push T=2026-12-21T08:04:26Z、返信・Resolve・まとめを投稿 |
| 2026-12-21 17:28 | 6・7 | G2（Copilot のみ）: スレッドなし、本文 2 本に 1 行ずつの指摘。G2-1（`check` のタグが表示のコマンドに確かめずに入る。Low だが 1 行で直る）・G2-2（`plan woo` が origin/main の取得失敗と merge-base のエラーで素通り）を 1cff372 で修正。テスト 75 件 pass、変異 4 件 CAUGHT。push T=2026-12-21T08:26:18Z、まとめを投稿 |
| 2026-12-21 17:50 | 6・7 | G3（Copilot のみ、3 回目）: スレッドなし、本文 3 本に 1 行ずつの指摘。G3-1（`shasum` だけで SHA-256 を取る）を 58671aa で修正、G3-2（公開の有料版 Release に draft に戻すコマンドを出す。設計どおり）・G3-3（実際の gh での確認が読み取りだけ。#115 で確かめる）は保留。テスト 76 件 pass、変異 1 件 CAUGHT。push T=2026-12-21T08:48:39Z、まとめを投稿。Copilot は上限なので再依頼しない |
| 2026-12-21 18:00 | 8 | 58671aa・e7ec719 の CI green。最終報告を final-report.md に書いて完了 |
