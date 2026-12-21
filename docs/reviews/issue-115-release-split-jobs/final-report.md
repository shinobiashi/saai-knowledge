# dev-cycle 最終報告: issue-115-release-split-jobs

## 開発内容

- タスク: Issue #115（無料版 1.0.6、backlog R1-X1（issue-108））— `release.yml` の `npm ci`・ビルドと、`contents: write` のトークンを受け取る Release の作成が同じジョブにあり、依存パッケージのコードが後の手順に手を出せる
- PR: #123 https://github.com/shinobiashi/saai-knowledge/pull/123（`Closes #115`、マイルストーン Version 1.0.6）
- 承認された計画: `build`（`contents: read`。ZIP を artifact に置き、SHA-256 を output に）と `release`（`contents: write`。checkout・setup-node なし。artifact の SHA-256 を照合して `gh release create`）に分ける。`softprops/action-gh-release@v2` は `gh release create` に置き換える（backlog R1-X2（issue-108））。試しのタグ `v0.0.0-issue115` で確かめる。順序の変更: 実装のコミットの後、review-loop の前にブランチを push して試しを走らせた
- 設計ドキュメントからの逸脱: なし

| sha | メッセージ |
| --- | --- |
| c4b14c7 | ci: split release.yml into a read-only build job and a release job |
| dd3e986 | docs: describe the split release.yml jobs in the rules and release-free |
| 9f01e83 | docs: record the release.yml trial run for #115 |
| c20a627 | docs: make the release.yml recovery steps safe with two jobs |
| 035b236 | docs: record review-loop R1 for #115 |
| b6a0978 | docs: page through all releases when looking for a leftover draft |
| 2321528 | docs: record review-loop R2 for #115 |
| 91f1607 | docs: fill in the review-loop results in the #115 records |
| 80f915a | docs: note PR #123 in the #115 dev-cycle state |
| 743dc40 | docs: record dev-cycle gate round 1 |

## review-loop（PR 前）

| ラウンド | 指摘 | 修正 | backlog |
| --- | --- | --- | --- |
| R1 | APPROVE。Critical / High / Medium 0、Low 4（自己 + 独立レビュー）、範囲外 2 | Low 4（この差分の記述: 残った draft を id で消す、rerun で artifact が取れないとき、build で落ちたときのタグの消し方、build の npm キャッシュの経路） | 3（R1-L1・R1-X1・R1-X2（issue-115）） |
| R2 | APPROVE（R1 の 4 件すべて解消）、新規 Low 2 | Low 2（`--paginate`、記録の正確さ） | 0 |

## Codex / Copilot ゲート

| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
| --- | --- | --- | --- | --- | --- |
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 1（依頼したレビューは 0 件。G1 の後に 743dc40 へ依頼なしで届いた本文に 1 件） | 0 | 1 | 未収束 |
| G2 | Copilot | 1（スレッド。本文 2 本も同じ 1 件） | 1 | 0 | 未収束 |
| G3 | Copilot | 2（本文だけ。スレッド 0） | 0 | 2 | 上限（3 回目。再依頼しない） |

### 修正した指摘

| ID | bot | 重大度 | 内容 | コミット | スレッド |
| --- | --- | --- | --- | --- | --- |
| G2-1 | Copilot | Low | 最終報告が G1-1 の保留と G2 の状態を反映していない | 3626b52 | https://github.com/shinobiashi/saai-knowledge/pull/123#discussion_r5000224694 |

### 修正しなかった指摘（PR 上で未解決のまま残してある）

| ID | bot | 重大度 | 理由 | スレッド |
| --- | --- | --- | --- | --- |
| G1-1 | Copilot | Low | 公開の直後にランナーが止まると公開済みの Release が残り、やり直しは gh が断るので落ちる。Release と ZIP は揃っていて壊れるものは無く、ship の手順 5 で気づける。backlog G1-1（issue-115） | レビュー本文 https://github.com/shinobiashi/saai-knowledge/pull/123#pullrequestreview-6438898284 |
| G3-1 | Copilot | Low | 書き込みのジョブの `actions/download-artifact@v8` を SHA で固定していない。既出（backlog R1-X2（issue-115））。GitHub 自身のアクションで、置き換えた softprops（第三者・可変のタグ）より狭い。固定するかはリポジトリ全体で決める | レビュー本文 https://github.com/shinobiashi/saai-knowledge/pull/123#pullrequestreview-6439220566 |
| G3-2 | Copilot | — | 「G3 が依頼中・G1-1 が未確認」というゲートの状態についての本文で、コードへの指摘ではない。G3 の記録で依頼中は終わり、G1-1 は G1.md に理由がある | レビュー本文 https://github.com/shinobiashi/saai-knowledge/pull/123#pullrequestreview-6439303379 |

## 品質ゲート

- CI: 各ゲートの依頼の前（80f915a・a0c6246・54ed5ad）に PHP Quality・JS Quality とも green。最後の記録のコミットも `--ci-only` で green を確かめる（PR の CI は `release.yml` を動かさない）
- `release.yml` の実走: 試しのタグ `v0.0.0-issue115`（dd3e986。以後 `.github/` は不変）→ run 50773886159 green。Build ZIP は `Contents: read`、Create GitHub Release は `Contents: write` で、release ジョブの手順は download-artifact・照合・`gh release create` だけ。SHA-256 は build のログ・release の照合・Release の添付・artifact で一致。Release は v1.0.5 と同じ形（タイトル = タグ、generated notes、公開、作成者 github-actions[bot]）。annotation なし。Release とタグは削除済みで、`bin/release-trial.sh clean` が DONE（Latest は v1.0.5 に戻った）
- 品質チェック: `actionlint` ok、`composer verify` green（PHPUnit 670 件）。PHP・JS のコードは変わらない
- 見た目: 対象外

## 次にできること（人間の判断）

- 書き込みのジョブの `actions/download-artifact@v8` を SHA で固定するか（G3-1 = backlog R1-X2（issue-115）。リポジトリの `actions/*` は全部タグなので、するなら全体で）
- 保留の G1-1（公開の直後にランナーが止まったときの SKILL.md の 1 行）を直すなら `/dev-cycle fix G1-1`
- backlog の issue-115 の行: R1-L1（`build` の `cache: 'npm'` を外すか。#119 の `deploy-wporg.yml` の分割で一緒に判断）、R1-X1（タグのコミットが main に無くても公開の Release を作る）、R1-X2（書き込みのジョブの `actions/download-artifact@v8` の可変タグ）
- `release-woo.yml` の同じ経路（書き込みのトークンと依存パッケージのコードが同じジョブ）は未起票（R1-X1（issue-108）の woo 側。有料版の ZIP は artifact に置けない）
- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`。1.0.6 の本番のタグの run でも、2 ジョブで ZIP が付くことを `release-free` の `ship` で確かめる
