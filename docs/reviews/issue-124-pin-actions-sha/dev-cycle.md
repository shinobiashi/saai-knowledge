# dev-cycle 状態: issue-124-pin-actions-sha

- CI: あり（ただし `release.yml`・`release-woo.yml` はタグの push で、`deploy-wporg.yml` は手動実行でだけ走るので、PR の CI はこの変更を確かめない。試しのタグと、公開済みの版 1.0.5 を指定した試しの実行で確かめる。Dependabot はマージ後でないと確かめられない）
- 記録: docs/reviews/issue-124-pin-actions-sha/
- タスク: Issue #124（無料版 1.0.6）— 書き込み・secrets を持つジョブのアクションを SHA で固定し、Dependabot（github-actions）で更新する（backlog R1-X2（issue-115））
- 開始: 2026-12-22
- PR: 未作成
- 現在のステップ: 2（実装コミット済み。試しの前）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- 順序の変更（計画で承認）: 実装のコミットの後、review-loop の前にブランチを push し、試しを行う（#115・#119 と同じ）。タグの push・削除と dispatch は auto-commit の範囲外で、1 回ごとに承認を取る
- Copilot: 依頼 0 回
- Codex: 依頼 0 回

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
| 2026-12-22 12:50 | 2 | 実装コミット 27c0175（ワークフロー 3 本の固定・npm キャッシュ・release-woo.yml の先頭のコメント・`.github/dependabot.yml`）。`actionlint` ok、`dependabot.yml` は SchemaStore の `dependabot-2.0.json` で VALID（キーを崩すと拒否されることも確認）。ルール・backlog・CLAUDE.md の表（build-packaging.md の `paths` に `.github/dependabot.yml` を足した）は次のコミット。markdownlint は main と同じ既存の 9 件だけ、`composer verify` green（PHPCS / PHPStan / PHPUnit 670 件） |
