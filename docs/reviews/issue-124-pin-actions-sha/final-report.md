# dev-cycle 最終報告: issue-124-pin-actions-sha

## 開発内容

- タスク: Issue #124（無料版 1.0.6）— 書き込みのトークン・secrets を受け取るジョブのアクションを完全なコミット SHA で固定し、Dependabot（github-actions）で更新する
- PR: #126 <https://github.com/shinobiashi/saai-knowledge/pull/126>（`Closes #124`、マイルストーン Version 1.0.6）
- 承認された計画の要約（ユーザー判断 2026-12-22）
  - 固定の範囲は Issue どおり: `release.yml` の `release`、`release-woo.yml`、`deploy-wporg.yml` の `SVN Deploy`。build ジョブと CI はタグのまま
  - Dependabot はタグのままのジョブの更新も受け、`groups` で 1 本の PR にまとめる（週 1 回、cooldown 7 日）
  - `release.yml` の `build` と `release-woo.yml` から npm のキャッシュを外す（`package-manager-cache: false`）
  - `release-woo.yml` の先頭のコメントの言い過ぎを直す（backlog R1-X3（issue-108））
- コミット

| sha | メッセージ |
| --- | --- |
| 27c0175 | ci: pin actions in jobs with write tokens or secrets to commit SHAs |
| aeba72f | docs: record the SHA pinning and Dependabot rule for workflows |
| 35882a1 | docs: record the trial runs for the pinned actions |
| 63f3a2c | docs: fill gaps in the Dependabot rule found in review round 1 |
| 0f0b143 | docs: narrow what is unverified about Dependabot's tag updates |
| 8223ada | docs: record review-loop rounds 1 and 2 for #124 |
| f2b4e60 | docs: record PR #126 in the dev-cycle state for #124 |
| 7d35284 | docs: correct the log times in the #124 dev-cycle state |
| bc16558 | docs: record dev-cycle gate round 1 |

- 設計ドキュメントからの逸脱: なし（DESIGN.md・DEVELOPMENT-PLAN.md に該当の項目は無い）
- 進め方の変更（計画で承認）: 実装をコミットした後、review-loop の前にブランチを push して試しを行った（#115・#119 と同じ）。タグの push・削除と dispatch は、1 回ごとにコマンドを示して承認を取った

## review-loop（PR 前）

| ラウンド | 指摘 | 修正 | backlog |
| --- | --- | --- | --- |
| R1 | Low 8 件 + 対象外 2 件（Critical / High / Medium なし） | 6（R1-1〜R1-6） | 2（R1-L1・R1-L2（issue-124）） |
| R2 | Low 2 件（R1 の修正で入った記述） | 2（R2-1・R2-2） | 0 |

## Codex / Copilot ゲート

| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
| --- | --- | --- | --- | --- | --- |
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 1 | 1 | 0 | 未収束 |
| G2 | Copilot | 0 | 0 | 0 | 収束 |

### 修正した指摘

| ID | bot | 重大度 | 内容 | コミット | スレッド |
| --- | --- | --- | --- | --- | --- |
| G1-1 | Copilot | Low | `dev-cycle.md` のログの 4 行の時刻が、記録しているコミット・push の時刻と合わず、順が乱れていた | 7d35284 | なし（[レビュー本文](https://github.com/shinobiashi/saai-knowledge/pull/126#pullrequestreview-6455122933)） |

### 修正しなかった指摘（PR 上で未解決のまま残してある）

なし（未解決のスレッドは 0 件）。Copilot の 4 本のレビューはどれも「Needs a closer look」だが本文は「No open issues」で、理由は PR 本文の「未確認」（マージ後の Dependabot・本番の `svn commit`）だけ。

## 品質ゲート

- 試しの run（ワークフローを最後に変えたコミット aeba72f。以後ワークフローは変わっていない: `git diff --quiet aeba72f -- .github/workflows`）
  - `release.yml`: `v0.0.0-issue124` → run 50990819042 green、`release-trial.sh check` DONE
  - `release-woo.yml`: `woo-v1.0.0` → run 50990830741 green（draft・添付 2 つ・SHA-256・未ログインに 404）、`woo-v0.0.0` → run 50990843134 は版数違いで想定どおり失敗
  - `deploy-wporg.yml`: `version=1.0.5` の dispatch → run 50990844127 green、`already published` で終わり `Committed revision` なし、SVN は r3881237 のまま
  - 4 本とも「Set up job」で固定した SHA がダウンロードされ、`GITHUB_TOKEN Permissions` は以前と同じ。npm のキャッシュの復元・保存なし
  - 片付け: 試しの Release・draft・タグを消し、`release-trial.sh clean` は 3 つとも DONE（Latest は v1.0.5）
- CI: bc16558 で green（[JS Quality](https://github.com/shinobiashi/saai-knowledge/actions/runs/51004259575)・[PHP Quality](https://github.com/shinobiashi/saai-knowledge/actions/runs/51004259588)）
- 品質チェック: `composer verify` green（PHPUnit 670 件。0f0b143）、`actionlint` ok、`.github/dependabot.yml` は SchemaStore の `dependabot-2.0.json` で VALID
- 見た目: 対象外（ワークフロー・設定・ドキュメントだけの変更）

## 次にできること（人間の判断）

- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`
- マージ後に確認すること（PR 本文の「未確認」）
  - Insights → Dependency graph → Dependabot で、`.github/dependabot.yml` が読まれていること
  - 最初の Dependabot の PR の中身: `@v5` を書き換えた後の参照の形、同じアクションを SHA のジョブとタグのジョブの両方で使うときの更新のされ方、groups で 1 本になるか。確かめたら `.claude/rules/build-packaging.md` の未確認の項を書き直す
  - 最初の Dependabot の PR はリリースのワークフローに触れるので、マージ前に試しのタグ・試しの実行が要る（同じルールの項）
  - rsync・`svn commit` まで通るかは、1.0.6 の本番のデプロイで確かめる（#119 の分と一緒）
- backlog に送った指摘: R1-L1・R1-L2（issue-124）（ワークフローのコメントの言い回し。次にそのワークフローを変えるときに）
