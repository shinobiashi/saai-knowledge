# dev-cycle 状態: issue-119-deploy-split-jobs

- CI: あり（ただし `deploy-wporg.yml` は手動実行でだけ走るので、PR の CI はこの変更を確かめない。ブランチから公開済みの版 1.0.5 を指定した試しの実行で確かめる）
- 記録: docs/reviews/issue-119-deploy-split-jobs/
- タスク: Issue #119（無料版 1.0.6）— `deploy-wporg.yml` を、ZIP を作る `build`（資格情報なし）と SVN へデプロイする `deploy`（setup-node・`npm ci` なし）のジョブに分ける（backlog Plan-X1（issue-113））
- 開始: 2026-12-21
- PR: 未作成
- 現在のステップ: 2（実装）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- 順序の変更（計画で承認）: 実装のコミットの後、review-loop の前にブランチを push し、試しの実行をする（#115 と同じ）。試しの実行は auto-commit の範囲外で、実行のたびに承認を取る
- Copilot: 依頼 0 回
- Codex: 依頼 0 回

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-21 22:50 | 0 | main 490bcfe から開始。作業ツリー clean、wp-env は起動済み（10030〜10033）。`.nvmrc` なし。`10up/action-wordpress-plugin-deploy@stable` はブランチで、2.3.0 と同じコミット 54bd289。`deploy.sh` は SVN の checkout の後、`tags/$VERSION` があれば `BUILD_DIR` から何も写さずに終わる（`already published`）。`VERSION` が空なら `GITHUB_REF` に落ちる。SVN の last-changed-revision は r3881237、`tags/1.0.5/` は 200 |
| 2026-12-21 23:00 | 1 | 計画承認。ユーザー判断: (1) `@stable` の SHA 固定は #124 に回す、(2) `build` の `cache: 'npm'` は `deploy-wporg.yml` だけ外す（`release.yml` は #124 の試しのタグのときに揃えるか決める）。試しの版は 1.0.5（今の trunk と同じ） |
