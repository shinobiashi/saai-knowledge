# dev-cycle 最終報告: issue-108-release-persist-credentials

## 開発内容

- タスク: Issue #108（無料版 1.0.5、backlog R1-X1（issue-100））— `release.yml` の checkout が `contents: write` のトークンを `.git/config` に残し、`npm ci`・ビルドから読める
- PR: #114 https://github.com/shinobiashi/saai-knowledge/pull/114（`Closes #108`、マイルストーン Version 1.0.5）
- 承認された計画: `actions/checkout@v5` に `persist-credentials: false`、build-packaging.md のトークンの決まりを両方のリリースのワークフローに、backlog の状態欄の更新。確かめ方はユーザー判断で試しのタグ（`v0.0.0-issue108`）。範囲外の CI の既定トークン権限はユーザー判断で別 Issue（#113）
- 設計ドキュメントからの逸脱: なし

| sha | メッセージ |
| --- | --- |
| 9002040 | ci: stop release.yml's checkout from keeping the write token |
| 2d00e80 | docs: apply the release token rule to release.yml and note its trial tag |
| 11e6980 | ci: state what release.yml's persist-credentials does and does not close |
| cee4600 | docs: record review-loop R1 for #108 |
| 29b6ed4 | docs: record the release.yml trial run for #108 |
| 62921d2 | docs: record review-loop R2 for #108 |
| 2fc549c | docs: fill in the R2 commit and the PR in the #108 records |
| fa21c07 | docs: record dev-cycle gate round 1 |
| 3abbbf9 | docs: say how to delete a draft left by a failed release.yml trial |
| 00e541b | docs: record dev-cycle gate round 2 |
| 2c82e59 | docs: record dev-cycle gate round 3 |

## review-loop（PR 前）

| ラウンド | 指摘 | 修正 | backlog |
| --- | --- | --- | --- |
| R1 | Medium 1・Low 6（自己 + 独立レビュー）、範囲外 4 | Medium 1（試しのタグで実走）、Low 5（この差分自身の記述・手順） | 範囲外 4（Medium 1・Low 3）、Low 1 |
| R2 | APPROVE（R1 すべて解消）、新規 Low 3 | Low 3（この差分自身の記述） | 0 |

## Codex / Copilot ゲート

| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
| --- | --- | --- | --- | --- | --- |
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 2 | 2 | 0 | 未収束 |
| G2 | Copilot | 1（レビュー本文） | 1 | 0 | 未収束 |
| G3 | Copilot | 1（レビュー本文） | 0 | 1 | 上限 |

### 修正した指摘

| ID | bot | 重大度 | 内容 | コミット | スレッド |
| --- | --- | --- | --- | --- | --- |
| G1-1 | Copilot | Low | R2.md の修正後HEAD に sha が無い | 2fc549c | https://github.com/shinobiashi/saai-knowledge/pull/114#discussion_r4923769346 |
| G1-2 | Copilot | Low | 状態ファイルが「PR: 未作成」のまま | 2fc549c | https://github.com/shinobiashi/saai-knowledge/pull/114#discussion_r4923769387 |
| G2-1 | Copilot | Low | 試しの run が途中で落ちたときに残る draft を消す手順が無い | 3abbbf9 | レビュー本文 https://github.com/shinobiashi/saai-knowledge/pull/114#pullrequestreview-6344010146 |

### 修正しなかった指摘

| ID | bot | 重大度 | 理由 | スレッド |
| --- | --- | --- | --- | --- |
| G3-1 | Copilot | Medium | 同じジョブの `npm ci`・ビルドから後続の Release アクションへ干渉できる（ジョブの分割の確認）。review-loop の R1-X1（issue-108）として backlog 済みの範囲外の点。起票するかは人間の判断 | レビュー本文 https://github.com/shinobiashi/saai-knowledge/pull/114#pullrequestreview-6344123699 |

## 品質ゲート

- CI: 00e541b で PHP Quality https://github.com/shinobiashi/saai-knowledge/actions/runs/49457749303・JS Quality https://github.com/shinobiashi/saai-knowledge/actions/runs/49457749299 ともに green（ただし PR の CI は `release.yml` を動かさない）
- `release.yml` の実走: 試しのタグ `v0.0.0-issue108`（cee4600。以後ワークフローは不変）→ run 49452194296 green。Release に `saai-knowledge.zip`、checkout のログに「Removing auth」（`npm ci` より前）。Release とタグは削除済み、Latest は自動で v1.0.4 に戻った
- 品質チェック: `actionlint` ok、`composer verify` green（PHPUnit 670 件）。PHP・JS のコードは変わらない
- 見た目: 対象外

## 次にできること（人間の判断）

- backlog R1-X1（issue-108）/ G3-1: `release.yml` を build（`contents: read`、ZIP を artifact に）と release（`contents: write`）のジョブに分けるかどうかを決め、分けるなら Version 1.0.5 か以降で起票する。`release-woo.yml` は有料版の ZIP を artifact に置けないので別に考える
- 範囲外で起票済み: #113（`ci-js.yml` / `ci-php.yml` のトークン権限、Version 1.0.5）
- Copilot は「上限」（3 回目の依頼でも、既知の backlog の点を挙げた）。再確認は不要だが、望むなら `/fix-copilot-review 114`
- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`。1.0.5 の本番のタグの `release.yml` の run でも ZIP が付くことを `release-free` の `ship` で確かめる
