# dev-cycle 状態: issue-108-release-persist-credentials

- CI: あり（ただし `release.yml` はタグの push でだけ走るので、PR の CI はこの変更を確かめない。試しのタグで確かめる）
- 記録: docs/reviews/issue-108-release-persist-credentials/
- タスク: Issue #108（無料版 1.0.5）— `release.yml` の checkout に `persist-credentials: false` を付け、`contents: write` のトークンを `npm ci`・ビルドから読めないようにする（backlog R1-X1（issue-100））
- 開始: 2026-12-15
- PR: 未作成
- 現在のステップ: 2（実装）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- Copilot: 依頼 0 回
- Codex: 依頼 0 回

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-14 | 0 | main 670d230 から開始。作業ツリー clean、wp-env は起動済み（10030〜10033）。`softprops/action-gh-release@v2` の `token` 既定は `github.token`（API で Release を作るので git の資格情報は不要）、`make_latest` は未指定（API の既定 `true`）、immutable releases は無効。範囲外: リポジトリの既定のトークン権限が write で、`ci-js.yml` / `ci-php.yml` に `permissions:` が無い |
| 2026-12-15 | 1 | 計画承認。ユーザー判断: (1) 確かめ方は試しのタグ（`v0.0.0-issue108`。push・Release とタグの削除はその時点で承認を取る）、(2) CI の既定トークン権限は別 Issue（Version 1.0.5）で起票 |
