# dev-cycle 最終報告: issue-120-release-1-0-5

## 開発内容

- タスク: Issue #120（Version 1.0.5）— 無料版 1.0.5 のリリース準備（readme.txt の Upgrade Notice、最新版での動作確認、配布 ZIP の Plugin Check）
- PR: #121 https://github.com/shinobiashi/saai-knowledge/pull/121
- 進め方: `release-free prep` で作った PR #121（db4d607）に、ユーザー判断で Step 3（review-loop）から合流した。計画・実装・PR の作成は `release-free prep` で済んでいた
- コミット:

| sha | メッセージ |
| --- | --- |
| db4d607 | Prepare the 1.0.5 release: Upgrade Notice |
| c89dd1b | fix: match the 1.0.5 Upgrade Notice wording to the changelog |
| 9f455c8 | docs: record review-loop R1 for #120 |

- 設計ドキュメントからの逸脱: なし（コードの変更なし）

## review-loop（PR 後に実施）

| ラウンド | 指摘 | 修正 | backlog |
| --- | --- | --- | --- |
| R1（APPROVE） | Low 2（R1-1・R1-2） | 2（c89dd1b） | 0 |

## Codex / Copilot ゲート

| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
| --- | --- | --- | --- | --- | --- |
| G1 | Copilot | 0 | 0 | 0 | 収束 |
| G1 | Codex | 0 | 0 | 0 | 収束 |

### 修正した指摘

| ID | bot | 重大度 | 内容 | コミット | スレッド |
| --- | --- | --- | --- | --- | --- |
| R1-1 | review-loop | Low | 「inline code with a run of backticks」→「two or more backticks in a row」（区切りが 3 つ以上になるのはコードに 2 つ以上続くバッククォートがあるときだけ） | c89dd1b | — |
| R1-2 | review-loop | Low | 「a code block follows inline code in a list item」に「directly」を足した（Changelog と実装に合わせる） | c89dd1b | — |

### 修正しなかった指摘

なし

## 品質ゲート

- CI（9f455c8）: [JS Quality](https://github.com/shinobiashi/saai-knowledge/actions/runs/50684186628)（E2E 32 passed を含む）・[PHP Quality](https://github.com/shinobiashi/saai-knowledge/actions/runs/50684186598)（PHPUnit 6 通り）すべて green
- ローカル（R1 の修正の後）: `release-free.sh check 1.0.5` DONE（Upgrade Notice 293 字）、配布 ZIP の Plugin Check はエラー・警告とも 0、`composer verify` green（PHPUnit 670 件・2141 アサーション）
- 見た目: 対象外（readme.txt の文だけ）

## 次にできること（人間の判断）

- マージ（GitHub 上で人間が行う）
- マージ後は `release-free ship 1.0.5`: マージコミットの CI → `check 1.0.5 --tag` → `v1.0.5` タグの push → `deploy-wporg.yml` を `version=1.0.5` で手動実行 → `verify 1.0.5`。デプロイの run で `deploy-wporg.yml` の checkout が `persist-credentials: false`（#113）で動くことも確かめる
- その後 `/post-merge`
