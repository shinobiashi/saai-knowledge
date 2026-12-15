# dev-cycle 状態: issue-113-ci-read-only-token

- CI: あり（PR の run は PR ブランチのワークフローファイルで走るので、`ci-js.yml` / `ci-php.yml` の変更は PR の CI で確かめられる。`deploy-wporg.yml` は走らない）
- 記録: docs/reviews/issue-113-ci-read-only-token/
- タスク: Issue #113（1.0.5）— `ci-js.yml` / `ci-php.yml` のジョブが書き込み権限の `GITHUB_TOKEN` を受け取らないようにする
- 開始: 2026-12-15
- PR: 未作成
- 現在のステップ: 2（実装）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- Copilot: 依頼 0 回
- Codex: 依頼 0 回

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-15 | 0 | main d908ac6 から開始。作業ツリー clean、wp-env は起動済み（10030〜10033）。変更前の main の run 49558916354（JS Quality）・49558916402（PHP Quality）は、全ジョブが `Contents: write` を含むトークンを受け取り、checkout は `persist-credentials: true`。`shivammathur/setup-php` は `github-token` の既定を composer の `auth.json` に書く（`add_tools.sh` の `set_composer_auth_helper`）。10up の `deploy.sh` は `BUILD_DIR` があれば git を使わない |
| 2026-12-15 | 1 | 計画承認。ユーザー判断: `deploy-wporg.yml` の checkout にも `persist-credentials: false` を付ける（確かめるのは 1.0.5 のデプロイのとき）。リポジトリの既定を Read に変える設定は範囲外 |
| 2026-12-15 | 2 | 実装。`actionlint` ok、`composer verify` green（PHPCS / PHPStan / PHPUnit 670 件）。JS・CSS の変更なしでビルドと E2E は CI で確かめる。範囲外の Plan-X1（`deploy-wporg.yml` のジョブの構成、Medium）を backlog に追記 |
