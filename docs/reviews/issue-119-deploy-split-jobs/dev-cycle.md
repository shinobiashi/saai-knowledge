# dev-cycle 状態: issue-119-deploy-split-jobs

- CI: あり（ただし `deploy-wporg.yml` は手動実行でだけ走るので、PR の CI はこの変更を確かめない。ブランチから公開済みの版 1.0.5 を指定した試しの実行で確かめる）
- 記録: docs/reviews/issue-119-deploy-split-jobs/
- タスク: Issue #119（無料版 1.0.6）— `deploy-wporg.yml` を、ZIP を作る `build`（資格情報なし）と SVN へデプロイする `deploy`（setup-node・`npm ci` なし）のジョブに分ける（backlog Plan-X1（issue-113））
- 開始: 2026-12-21
- PR: #125 https://github.com/shinobiashi/saai-knowledge/pull/125
- 現在のステップ: 完了（最終報告済み。マージは人間）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- 順序の変更（計画で承認）: 実装のコミットの後、review-loop の前にブランチを push し、試しの実行をする（#115 と同じ）。試しの実行は auto-commit の範囲外で、実行のたびに承認を取る
- Copilot: 依頼 1 回 / 収束（G1 でスレッド 0、本文は「No open issues」で本番の確認の依頼のみ）
- Codex: 依頼 1 回 / 収束（G1 で「Didn't find any major issues」）

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-21 22:50 | 0 | main 490bcfe から開始。作業ツリー clean、wp-env は起動済み（10030〜10033）。`.nvmrc` なし。`10up/action-wordpress-plugin-deploy@stable` はブランチで、2.3.0 と同じコミット 54bd289。`deploy.sh` は SVN の checkout の後、`tags/$VERSION` があれば `BUILD_DIR` から何も写さずに終わる（`already published`）。`VERSION` が空なら `GITHUB_REF` に落ちる。SVN の last-changed-revision は r3881237、`tags/1.0.5/` は 200 |
| 2026-12-21 23:00 | 1 | 計画承認。ユーザー判断: (1) `@stable` の SHA 固定は #124 に回す、(2) `build` の `cache: 'npm'` は `deploy-wporg.yml` だけ外す（`release.yml` は #124 の試しのタグのときに揃えるか決める）。試しの版は 1.0.5（今の trunk と同じ） |
| 2026-12-21 23:08 | 2 | 実装コミット 2 件（456c4bc `deploy-wporg.yml` の分割、41e9974 build-packaging.md・release-free の SKILL.md・backlog・状態ファイル）。`actionlint` ok、`composer verify` green（PHPCS / PHPStan / PHPUnit 670 件）。展開の後の確認の手順は手元の ZIP で 3 通り（一致 / 版違い / 本体なし）を流して期待どおり。初回 push（PR なし、HEAD 41e9974、T=2026-12-21T14:08:47Z）。Obsidian の release-free のノートを更新 |
| 2026-12-21 23:19 | 2 | 試しの実行 1 回目（ユーザー承認）: 直前に SVN の `tags/1.0.5/` が 200・last-changed-revision r3881237 を確認し、10up の手順が main と同じことを示した。`gh workflow run deploy-wporg.yml --ref issue-119-deploy-split-jobs -f version=1.0.5` → run 50820689841 green（https://github.com/shinobiashi/saai-knowledge/actions/runs/50820689841、41e9974）。`GITHUB_TOKEN Permissions` は両ジョブとも `Contents: read` / `Metadata: read`、checkout は両ジョブとも「Removing auth」。`Build ZIP`: checkout → Stable tag の照合 → setup-node → `npm ci` → build → ZIP → upload-artifact、npm のキャッシュの復元・保存なし（1 分 23 秒）。`SVN Deploy`: checkout → download-artifact → SHA-256 の照合 → 展開の後の確認（`Stable tag 1.0.5`）→ 10up（setup-node・`npm ci` なし、18 秒）。SHA-256 は build のログ = deploy の照合 = artifact（`c3057b57…d43c`）。10up の `env:` は main と同じ値で、`BUILD_DIR is /home/runner/work/_temp/wporg-deploy/saai-knowledge`、`ℹ︎ Version 1.0.5 of plugin saai-knowledge was already published` で終了。ログに `Committed revision` なし、実行の後も SVN の last-changed-revision は r3881237。annotation なし。artifact の ZIP を展開した中身は v1.0.5 の Release の ZIP と同じ（101 ファイル。ZIP の SHA-256 はファイル時刻で違う） |
| 2026-12-21 23:30 | 2 | 試しのログで setup-node v5 の `package-manager-cache: true`（既定）を見つけた。`package.json` に `packageManager` があると、`cache` を書かなくても npm のキャッシュを自動で使う（setup-node の action.yml。今は `packageManager` が無いので効いていない）。ユーザー判断の「build は npm のキャッシュを使わない」を `packageManager` の有無に頼らないよう、`package-manager-cache: false` を足した。ワークフローが変わったので、review-loop の後に最後のワークフローで試しの実行をやり直す（承認を取り直す） |
| 2026-12-21 23:45 | 3 | review-loop R1: **APPROVE**（Critical / High なし。自己レビュー + 独立レビュー）。R1-1（Medium、最後のワークフローが試しを通っていない）は試しのやり直しで解消する。Low のうちこの差分の R1-2（build-packaging.md の `devEngines` の誤り）・R1-3（2 つのジョブが別々にタグを解決する。タグを付け替えてから `SVN Deploy` だけやり直すと ZIP と素材のコミットがずれる → `Build ZIP` が checkout したコミットを出し、`SVN Deploy` が照合）・R1-4（SKILL.md の照合で落ちたときの次の手）を修正（75f324f）。R1-L1（#124 の本文が分割前のまま）・R1-L2（展開した木の symlink・`.svn` を拒まない）・R1-X1（10up が資格情報のある手順で svn を apt で入れる）・R1-X2（`concurrency:` なし）は backlog。`actionlint` ok、`composer verify` green。75f324f を push（T=2026-12-21T14:42:29Z）。Obsidian の release-free のノートに R1 の修正を反映 |
| 2026-12-22 06:15 | 3 | 試しの実行 2 回目（ユーザー承認。承認まで 6 時間あいたので、直前に branch・origin の HEAD 75f324f・SVN の `tags/1.0.5/` 200・r3881237・`v1.0.5` = 70b4f1b を確かめ直した）: run 50900404491 green（https://github.com/shinobiashi/saai-knowledge/actions/runs/50900404491、75f324f）。`GITHUB_TOKEN Permissions` は両ジョブとも `Contents: read` / `Metadata: read`、「Removing auth」も両ジョブ。`Build ZIP`（1 分 30 秒）の setup-node の `with:` は `package-manager-cache: false`、npm のキャッシュの復元・保存なし。タグのコミットは両ジョブとも `70b4f1b1…`（`Check the tag is the commit build used` が通った）。SHA-256 は build = deploy の照合（`89727501…984d`）。展開の後の確認は `Stable tag 1.0.5`。`SVN Deploy`（12 秒）に setup-node・`npm ci` なし。`already published` で終了、`Committed revision` なし、SVN の last-changed-revision は r3881237 のまま。annotation なし |
| 2026-12-22 06:24 | 3 | review-loop R2: **APPROVE**（R1-1〜R1-4 すべて解消、新規指摘なし。自己レビュー + 独立レビュー）。ループ終了 |
| 2026-12-22 06:25 | 4 | push（HEAD 75a44d5、T=2026-12-21T21:25:05Z）、PR #125 作成（マイルストーン Version 1.0.6、`Closes #119`）。状態ファイルの PR 欄を記録用のコミットで更新 |
| 2026-12-22 06:26 | 5-6 | 記録の push（HEAD d78a4c0、T=2026-12-21T21:25:52Z）。初回 push の T（21:25:05Z）で `gate-threads.sh status` → 未解決 0・Copilot の本文 0。`request-gate-review.sh 125 --since 21:25:52Z --request-codex --wait-ci` で G1 を依頼（CI の green を待ってから） |
| 2026-12-22 06:41 | 6-7 | G1: CI green（d78a4c0。PHP Quality 50902890963・JS Quality 50902890993）の後に両 bot へ依頼（Copilot は pending reviewer で登録確認、Codex は @codex review）。Copilot はスレッド 0、本文 2 本（21:31・21:35）とも「Needs a closer look / No open issues」で、理由は本番の 1.0.6 でしか確かめられない経路の人の確認だけ（PR 本文に「未確認」として記載済み）。Codex は「Didn't find any major issues」。両 bot 収束で修正なし |
| 2026-12-22 06:43 | 7 | G1 の記録（9bd38f5）を push（T=2026-12-21T21:42:09Z）、ラウンドのサマリをコメント（未解決 0） |
| 2026-12-22 06:47 | 8 | 9bd38f5 の CI green（PHP Quality 50905973185・JS Quality 50905973481）。Copilot は依頼なしで 75a44d5（PR 作成時、21:28）と 9bd38f5（21:44）にもレビューしたが、どちらも「Needs a closer look / No open issues」で理由は G1 と同じ。スレッド 0。最終報告（final-report.md） |
