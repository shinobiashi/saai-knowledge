# dev-cycle 最終報告: issue-113-ci-read-only-token

## 開発内容

- タスク: Issue #113（1.0.5）— `ci-js.yml` / `ci-php.yml` のジョブが、リポジトリ既定の書き込み権限のトークンを受け取る
- PR: [#118](https://github.com/shinobiashi/saai-knowledge/pull/118)
- 計画の要約: 2 つのワークフローに `permissions: contents: read` を足し、checkout に `persist-credentials: false` を付ける。`deploy-wporg.yml` の checkout もそろえる（ユーザー判断）。ルールに CI のトークンの決まりを書く
- 設計ドキュメントからの逸脱: なし

| コミット | メッセージ |
| --- | --- |
| 7e2bc72 | fix: give the CI workflows a read-only token |
| 7a6f6a1 | docs: record the CI token rule and start the cycle for #113 |
| 455c778 | docs: narrow what the CI token comments and rule claim |
| b59d9de・b02c05c | 記録（review-loop R1、PR 番号） |

## review-loop（PR 前）

| ラウンド | 指摘 | 修正 | backlog |
| --- | --- | --- | --- |
| R1 | APPROVE（Low 4、範囲外 Low 2） | Low 4（この差分自身の記述） | 範囲外 2（R1-X1・R1-X2（issue-113）） |

計画中に見つけた範囲外の Plan-X1（issue-113、Medium）も backlog に書いた。

## Codex / Copilot ゲート

| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
| --- | --- | --- | --- | --- | --- |
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 0 | 0 | 0 | 収束 |

## 受け入れ条件

| 条件 | 結果 |
| --- | --- |
| `ci-js.yml` / `ci-php.yml` のジョブが書き込み権限のトークンを受け取らない | PR の run の 12 ジョブすべてで `Contents: read` と `Metadata: read` だけ（変更前は `Contents: write` ほか）。main への push の run はマージ後に確かめる |
| PR の CI（Lint・Build・E2E・PHPUnit のマトリクス）が green のまま | green（E2E 32 passed、PHPUnit は 6 通りとも 670 件） |

## 品質ゲート

- CI: b02c05c で PHP・JS とも green。`composer verify` green（PHPUnit 670 件）、`actionlint` ok
- 見た目: 対象外（表示に関わる変更なし）

## 次にできること（人間の判断）

- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`。PR 本文の「マージ後に確認する項目」（main への push の run のトークンの権限）もそこで確かめる
- `deploy-wporg.yml` の checkout は、1.0.5 のデプロイのときに確かめる
- Plan-X1（issue-113、Medium）の判断: `deploy-wporg.yml` は `npm ci`・ビルドと SVN の資格情報を使う手順が同じジョブにある。#115（`release.yml` のジョブの分割）と同じ形なので、一緒に直すか別の Issue にするか
- リポジトリの既定を Read にする設定（Settings → Actions → General → Workflow permissions）。5 つのワークフローがすべて `permissions:` を明示したので、マージ後なら変えてもこの 5 つには影響しない。今後 `permissions:` を書き忘れたワークフローへの備えになる
