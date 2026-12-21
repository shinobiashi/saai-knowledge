# dev-cycle 状態: issue-119-deploy-split-jobs

- CI: あり（ただし `deploy-wporg.yml` は手動実行でだけ走るので、PR の CI はこの変更を確かめない。ブランチから公開済みの版 1.0.5 を指定した試しの実行で確かめる）
- 記録: docs/reviews/issue-119-deploy-split-jobs/
- タスク: Issue #119（無料版 1.0.6）— `deploy-wporg.yml` を、ZIP を作る `build`（資格情報なし）と SVN へデプロイする `deploy`（setup-node・`npm ci` なし）のジョブに分ける（backlog Plan-X1（issue-113））
- 開始: 2026-12-21
- PR: 未作成
- 現在のステップ: 3（review-loop の前。試しの実行 1 回目は済み、`package-manager-cache: false` を足したので、review-loop の後に最後のワークフローでもう一度試す）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- 順序の変更（計画で承認）: 実装のコミットの後、review-loop の前にブランチを push し、試しの実行をする（#115 と同じ）。試しの実行は auto-commit の範囲外で、実行のたびに承認を取る
- Copilot: 依頼 0 回
- Codex: 依頼 0 回

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-21 22:50 | 0 | main 490bcfe から開始。作業ツリー clean、wp-env は起動済み（10030〜10033）。`.nvmrc` なし。`10up/action-wordpress-plugin-deploy@stable` はブランチで、2.3.0 と同じコミット 54bd289。`deploy.sh` は SVN の checkout の後、`tags/$VERSION` があれば `BUILD_DIR` から何も写さずに終わる（`already published`）。`VERSION` が空なら `GITHUB_REF` に落ちる。SVN の last-changed-revision は r3881237、`tags/1.0.5/` は 200 |
| 2026-12-21 23:00 | 1 | 計画承認。ユーザー判断: (1) `@stable` の SHA 固定は #124 に回す、(2) `build` の `cache: 'npm'` は `deploy-wporg.yml` だけ外す（`release.yml` は #124 の試しのタグのときに揃えるか決める）。試しの版は 1.0.5（今の trunk と同じ） |
| 2026-12-21 23:08 | 2 | 実装コミット 2 件（456c4bc `deploy-wporg.yml` の分割、41e9974 build-packaging.md・release-free の SKILL.md・backlog・状態ファイル）。`actionlint` ok、`composer verify` green（PHPCS / PHPStan / PHPUnit 670 件）。展開の後の確認の手順は手元の ZIP で 3 通り（一致 / 版違い / 本体なし）を流して期待どおり。初回 push（PR なし、HEAD 41e9974、T=2026-12-21T14:08:47Z）。Obsidian の release-free のノートを更新 |
| 2026-12-21 23:19 | 2 | 試しの実行 1 回目（ユーザー承認）: 直前に SVN の `tags/1.0.5/` が 200・last-changed-revision r3881237 を確認し、10up の手順が main と同じことを示した。`gh workflow run deploy-wporg.yml --ref issue-119-deploy-split-jobs -f version=1.0.5` → run 50820689841 green（https://github.com/shinobiashi/saai-knowledge/actions/runs/50820689841、41e9974）。`GITHUB_TOKEN Permissions` は両ジョブとも `Contents: read` / `Metadata: read`、checkout は両ジョブとも「Removing auth」。`Build ZIP`: checkout → Stable tag の照合 → setup-node → `npm ci` → build → ZIP → upload-artifact、npm のキャッシュの復元・保存なし（1 分 23 秒）。`SVN Deploy`: checkout → download-artifact → SHA-256 の照合 → 展開の後の確認（`Stable tag 1.0.5`）→ 10up（setup-node・`npm ci` なし、18 秒）。SHA-256 は build のログ = deploy の照合 = artifact（`c3057b57…d43c`）。10up の `env:` は main と同じ値で、`BUILD_DIR is /home/runner/work/_temp/wporg-deploy/saai-knowledge`、`ℹ︎ Version 1.0.5 of plugin saai-knowledge was already published` で終了。ログに `Committed revision` なし、実行の後も SVN の last-changed-revision は r3881237。annotation なし。artifact の ZIP を展開した中身は v1.0.5 の Release の ZIP と同じ（101 ファイル。ZIP の SHA-256 はファイル時刻で違う） |
| 2026-12-21 23:30 | 2 | 試しのログで setup-node v5 の `package-manager-cache: true`（既定）を見つけた。`package.json` に `packageManager` があると、`cache` を書かなくても npm のキャッシュを自動で使う（setup-node の action.yml。今は `packageManager` が無いので効いていない）。ユーザー判断の「build は npm のキャッシュを使わない」を `packageManager` の有無に頼らないよう、`package-manager-cache: false` を足した。ワークフローが変わったので、review-loop の後に最後のワークフローで試しの実行をやり直す（承認を取り直す） |
