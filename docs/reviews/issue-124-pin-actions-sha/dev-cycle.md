# dev-cycle 状態: issue-124-pin-actions-sha

- CI: あり（ただし `release.yml`・`release-woo.yml` はタグの push で、`deploy-wporg.yml` は手動実行でだけ走るので、PR の CI はこの変更を確かめない。試しのタグと、公開済みの版 1.0.5 を指定した試しの実行で確かめる。Dependabot はマージ後でないと確かめられない）
- 記録: docs/reviews/issue-124-pin-actions-sha/
- タスク: Issue #124（無料版 1.0.6）— 書き込み・secrets を持つジョブのアクションを SHA で固定し、Dependabot（github-actions）で更新する（backlog R1-X2（issue-115））
- 開始: 2026-12-22
- PR: #126 <https://github.com/shinobiashi/saai-knowledge/pull/126>
- 現在のステップ: 8（完了。最終報告は final-report.md）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- 順序の変更（計画で承認）: 実装のコミットの後、review-loop の前にブランチを push し、試しを行う（#115・#119 と同じ）。タグの push・削除と dispatch は auto-commit の範囲外で、1 回ごとに承認を取る
- Copilot: 依頼 2 回 / 収束（G2 で新規指摘なし）
- Codex: 依頼 1 回 / 収束（G1 で新規指摘なし）

## 計画のときのユーザー判断（2026-12-22）

1. Dependabot はタグのままのジョブ（CI・build ジョブ）の更新も受け、groups で 1 本の PR にまとめる
2. `cache: 'npm'` は `release.yml` の `build` と `release-woo.yml` の両方から外す（backlog R1-L1（issue-115）・R1-X1（issue-113））
3. `release-woo.yml` の先頭のコメントを直す（backlog R1-X3（issue-108））
4. 固定の範囲は Issue どおり（`release.yml` の `release`・`release-woo.yml`・`deploy-wporg.yml` の `SVN Deploy`。build ジョブ・CI はタグのまま）

## 固定した値

| ファイル / ジョブ | アクション | 前 | 後 |
| --- | --- | --- | --- |
| `deploy-wporg.yml` / `SVN Deploy` | `actions/checkout` | `@v5` | `@fbc6f3992d24b796d5a048ff273f7fcc4a7b6c09 # v5.1.0` |
| 〃 | `actions/download-artifact` | `@v8` | `@9000827ccba6bdab643e8b6fd33ac0654aef8333 # v8.0.2` |
| 〃 | `10up/action-wordpress-plugin-deploy` | `@stable` | `@54bd289b8525fd23a5c365ec369185f2966529c2 # 2.3.0` |
| `release.yml` / `release` | `actions/download-artifact` | `@v8` | `@9000827ccba6bdab643e8b6fd33ac0654aef8333 # v8.0.2` |
| `release-woo.yml` / `release` | `actions/checkout` | `@v5` | `@fbc6f3992d24b796d5a048ff273f7fcc4a7b6c09 # v5.1.0` |
| 〃 | `actions/setup-node` | `@v5` | `@a0853c24544627f65ddf259abe73b1d18a591444 # v5.0.0` |

どれもコミットの直前（2026-12-22）に引き直し、今のタグ・ブランチ（`v5`・`v8`・`setup-node v5`・`stable`）と同じコミットだった（動きは変わらない）。

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-22 11:40 | 0 | main 116df9c から開始。作業ツリー clean、wp-env は起動済み（10030〜10033）。`.nvmrc` なし。最新は checkout v7.0.1・setup-node v7.2.0・download-artifact v8.0.2・upload-artifact v7.0.2・10up 2.3.0（`stable` = 54bd289 = 2.3.0）。10up は composite で `deploy.sh` だけを走らせる（中で `uses:` しない）。origin に `woo-v*` のタグも試しのタグも無い。Dependabot の `exclude-paths` が github-actions で効くかは公式文書に記載が無い |
| 2026-12-22 12:30 | 1 | 計画承認（上のユーザー判断 1〜4） |
| 2026-12-22 15:23 | 2 | 実装コミット 27c0175（ワークフロー 3 本の固定・npm キャッシュ・release-woo.yml の先頭のコメント・`.github/dependabot.yml`）。`actionlint` ok、`dependabot.yml` は SchemaStore の `dependabot-2.0.json` で VALID（キーを崩すと拒否されることも確認）。ルール・backlog・CLAUDE.md の表（build-packaging.md の `paths` に `.github/dependabot.yml` を足した）は次のコミット。markdownlint は main と同じ既存の 9 件だけ、`composer verify` green（PHPCS / PHPStan / PHPUnit 670 件） |
| 2026-12-22 15:27 | 2 | 2 つ目のコミット aeba72f（build-packaging.md・CLAUDE.md の表・backlog・状態ファイル）。初回 push（PR なし、HEAD aeba72f、T=2026-12-22T06:27:05Z）。`release-trial.sh plan free 124`・`plan woo 124` は DONE |
| 2026-12-22 15:30 | 2 | 試し（ユーザー承認: タグ `v0.0.0-issue124`・`woo-v1.0.0`・`woo-v0.0.0` の push と、`deploy-wporg.yml` の dispatch。直前に SVN の `tags/1.0.5/` 200・last-changed-revision r3881237）。4 本とも aeba72f で、結果は想定どおり。**固定した SHA**: 各ジョブの「Set up job」の `Download action repository` が、`Create GitHub Release` は `download-artifact@9000827…`、release-woo は `checkout@fbc6f39…`・`setup-node@a0853c2…`、`SVN Deploy` は `checkout@fbc6f39…`・`download-artifact@9000827…`・`10up/action-wordpress-plugin-deploy@54bd289…`。タグのままの `Build ZIP`（2 本）は `checkout@v5`・`setup-node@v5`・`upload-artifact@v7` で、checkout・setup-node は固定したものと同じ SHA に解決された（`upload-artifact` は固定していない）。**権限**: `Create GitHub Release`・release-woo は `Contents: write`、`Build ZIP`（2 本）・`SVN Deploy` は `Contents: read`（いずれも `Metadata: read`） |
| 2026-12-22 15:30 | 2 | `release.yml` run 50990819042 green（<https://github.com/shinobiashi/saai-knowledge/actions/runs/50990819042>）: `release-trial.sh check v0.0.0-issue124` DONE（公開・ZIP 添付・`saai-knowledge.php` あり）。`build` の setup-node の `with:` に `package-manager-cache: false`、npm のキャッシュの復元・保存の行なし（「Found in cache」は Node 本体のツールキャッシュ）。checkout は「Removing auth」 |
| 2026-12-22 15:30 | 2 | `release-woo.yml`: 成功 run 50990830741 green（<https://github.com/shinobiashi/saai-knowledge/actions/runs/50990830741>）で `check woo-v1.0.0` DONE（draft、添付 2 つ、SHA-256 一致、`verify-woo-zip.sh --tag` 通過、添付は未ログインに 404、本文の先頭に CAUTION）。失敗 run 50990843134（<https://github.com/shinobiashi/saai-knowledge/actions/runs/50990843134>）は `Verify release ZIP against the tag` で「Tag woo-v0.0.0 does not match the ZIP's version (1.0.0)」、`check --expect-failure` DONE（Release なし）。どちらも setup-node の `with:` に `package-manager-cache: false`、npm のキャッシュの行なし |
| 2026-12-22 15:31 | 2 | `deploy-wporg.yml` run 50990844127 green（<https://github.com/shinobiashi/saai-knowledge/actions/runs/50990844127>）: `Build ZIP` の setup-node は `package-manager-cache: false`、キャッシュの行なし。タグのコミットは両ジョブとも `70b4f1b1…`。SHA-256 は build = deploy の照合（`fc180e9f…2d6f`）。展開の後の確認は `Stable tag 1.0.5`。`SVN Deploy` に setup-node・`npm ci` なし。10up は `BUILD_DIR is /home/runner/work/_temp/wporg-deploy/saai-knowledge` → `ℹ︎ Version 1.0.5 of plugin saai-knowledge was already published` で終了、`Committed revision` なし、annotation 0、実行の後も SVN の last-changed-revision は r3881237 |
| 2026-12-22 15:55 | 2 | 片付け（ユーザー承認）: `gh release delete v0.0.0-issue124 --yes --cleanup-tag`・`gh release delete woo-v1.0.0 --yes --cleanup-tag`・`git push origin :refs/tags/woo-v0.0.0` と `git tag -d woo-v0.0.0`。`release-trial.sh clean` は 3 つとも DONE（Release・origin のタグ・手元のタグなし、Latest は v1.0.5） |
| 2026-12-22 16:25 | 3 | review-loop R1: **APPROVE**（Critical / High / Medium なし。自己レビュー + 独立レビュー）。Low のうちこの差分の R1-1〜R1-6 を修正（ドキュメントだけ: build-packaging.md に、固定したアクションにはアラートが出ないこと・急ぐ修正の手順・Dependabot の PR の見方〔タグの側から SHA を引く・composite の中の `uses:`・メジャー更新での版に依存する記述・CI だけの PR は試し不要・本番の woo タグの後の試し方は未定〕・同じ行のコメントを Dependabot が書き換えることの文書を足し、`dependabot.yml` の「next major version」を直し、backlog の R1-X1（issue-113）を解消・G3-3（issue-116）の有料版を確認済みに）。ワークフローのコメントの R1-L1・R1-L2（issue-124）は、試しの後なので backlog。ワークフローは aeba72f（試しの版）から変わっていない（`git diff --quiet aeba72f -- .github/workflows`）。`actionlint` ok、`dependabot.yml` VALID、markdownlint は backlog の既存 9 件だけ |
| 2026-12-22 16:33 | 3 | review-loop R2: **APPROVE**（R1-1〜R1-6 はすべて解消。新規は Low 2 件で、どちらも R1 の修正で入った記述: R2-1 `@v5` の上げ先は文書に「最新の版」とあるので、未確認を書き換えた後の参照の形に絞った。R2-2 メジャー更新でのワークフローのコメントの修正は試しの前に、を足した）。修正 0f0b143（ドキュメント・`dependabot.yml` のコメントだけ。ワークフローは aeba72f から変わっていない）。`composer verify` green（PHPUnit 670 件）、`actionlint` ok、`dependabot.yml` VALID。スナップショットは clean 済み。review-loop の合計: 2 ラウンド、指摘 Low 8 件（修正 8、backlog 2〔R1-L1・R1-L2（issue-124）〕、対象外 2 件は記録のみ） |
| 2026-12-22 16:34 | 4 | `gate-round.sh push`（HEAD=8223ada、T=2026-12-22T07:34:22Z）。PR #126 を作成（`Closes #124`、マイルストーン Version 1.0.6）。PR 作成時の Copilot のレビューは、G1 の前にこの T で `status` と `pulls/126/reviews` を見る |
| 2026-12-22 16:35 | 4 | 状態ファイルの記録のコミット f2b4e60 を push（T=2026-12-22T07:35:09Z） |
| 2026-12-22 16:49 | 7 | G1（`request-gate-review.sh --request-codex --wait-ci`。CI green の後に依頼）: Codex は新規 0 件で収束。Copilot はレビュー本文 2 本（スレッドなし）で、1 本目の要約のログの時刻の乱れを G1-1（Low）として 7d35284 で修正。2 本とも「Needs a closer look」の理由は、PR 本文の「未確認」（マージ後の Dependabot・本番の `svn commit`）だけ。詳細は G1.md |
| 2026-12-22 16:50 | 7 | G1 の修正 7d35284 と記録 bc16558 を push（T=2026-12-22T07:50:52Z）。G1 のサマリを PR に投稿 |
| 2026-12-22 17:20 | 7 | G2（`--copilot-only --wait-ci`）: Copilot は bc16558 にレビュー本文 2 本、どちらも「No open issues」で、「Needs a closer look」の理由は PR 本文の「未確認」だけ → 収束。両 bot が収束したので Step 8 へ。詳細は G2.md |
| 2026-12-22 17:21 | 8 | 最終報告（final-report.md） |
