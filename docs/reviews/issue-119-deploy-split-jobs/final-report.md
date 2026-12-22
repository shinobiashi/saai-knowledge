# dev-cycle 最終報告: issue-119-deploy-split-jobs

## 開発内容

- タスク: Issue #119（無料版 1.0.6）
  - `deploy-wporg.yml` を、ZIP を作る `Build ZIP`（資格情報なし）と、SVN へデプロイする `SVN Deploy`（setup-node・`npm ci` なし）のジョブに分ける
  - backlog Plan-X1（issue-113、Medium）
- PR: #125 https://github.com/shinobiashi/saai-knowledge/pull/125（マイルストーン Version 1.0.6、`Closes #119`）
- 承認された計画: #115 の `release.yml` と同じ形にした。ユーザー判断は 2 つ
  - `10up/action-wordpress-plugin-deploy@stable` の SHA 固定は #124 に回す
  - npm のキャッシュは `deploy-wporg.yml` の build だけ外す（`release.yml` は #124 で揃えるか決める）
- 計画からの追加:
  - 試しのログで、setup-node v5 が `packageManager` があると npm のキャッシュを自動で使うことが分かった。そこで `package-manager-cache: false` を足した（1e8d382）
  - review-loop R1-3 で、2 つのジョブが checkout したタグのコミットを照合するようにした（75f324f）
- 順序の変更（計画で承認）: 実装のコミットの後、review-loop の前にブランチを push して試しの実行をした
- 設計ドキュメントからの逸脱: 無し

| sha | メッセージ |
| --- | --- |
| 456c4bc | ci: split deploy-wporg.yml into build and SVN deploy jobs |
| 41e9974 | docs: describe the split deploy-wporg.yml and how to trial it |
| 1e8d382 | ci: turn off setup-node's automatic npm cache in the deploy build job |
| 75f324f | fix: check deploy-wporg.yml's two checkouts are the same commit |
| a81098b | docs: record review-loop R1 and the second deploy trial for #119 |
| 75a44d5 | docs: record review-loop R2 for #119 |
| d78a4c0 | docs: record PR #125 in the dev-cycle state for #119 |
| 9bd38f5 | docs: record dev-cycle gate round 1 |
| （このコミット） | docs: record dev-cycle final report |

## review-loop（PR 前）

| ラウンド | 指摘 | 修正 | backlog |
| --- | --- | --- | --- |
| R1 | Medium 1・Low 7（APPROVE） | 4（R1-1 は試しのやり直し、R1-2〜R1-4 は 75f324f） | 4（R1-L1・R1-L2・R1-X1・R1-X2（issue-119）） |
| R2 | 新規なし（R1-1〜R1-4 すべて解消、APPROVE） | 0 | 0 |

## Codex / Copilot ゲート

| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
| --- | --- | --- | --- | --- | --- |
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 0（本文 2 本は「Needs a closer look」+「No open issues」。本番の確認の依頼のみ） | 0 | 0 | 収束 |

Copilot は、依頼していない次の 2 つのコミットにもレビューした。どちらも「Needs a closer look」+「No open issues」で、理由は同じ（本番の 1.0.6 でしか確かめられない経路の人の確認）。スレッドは 0 件。

- PR の作成時の 75a44d5（21:28）
- G1 の記録の 9bd38f5（21:44）

### 修正した指摘

なし（ゲートでの指摘なし）。

### 修正しなかった指摘（PR 上で未解決のまま残してある）

なし。backlog に送った review-loop の指摘は次の 4 つ。

| ID | 重大度 | 内容 |
| --- | --- | --- |
| R1-L1（issue-119） | Low | #124 の本文の表が分割前のまま（`download-artifact@v8` が無く、もう走らない `setup-node@v5` が残る）。`release.yml` の build の npm キャッシュの判断も #124 に無い |
| R1-L2（issue-119） | Low | 展開した木の symlink・`.svn` / `.git` を拒まない（多重防御の余地） |
| R1-X1（issue-119） | Low | 10up が、資格情報のある手順の中で svn を apt で入れる |
| R1-X2（issue-119） | Low | `concurrency:` が無い |

## 品質ゲート

- CI: G1 の d78a4c0（[PHP Quality 50902890963](https://github.com/shinobiashi/saai-knowledge/actions/runs/50902890963)・[JS Quality 50902890993](https://github.com/shinobiashi/saai-knowledge/actions/runs/50902890993)〔E2E を含む〕）と、G1 の記録の 9bd38f5（[PHP Quality 50905973185](https://github.com/shinobiashi/saai-knowledge/actions/runs/50905973185)・[JS Quality 50905973481](https://github.com/shinobiashi/saai-knowledge/actions/runs/50905973481)）で green。ただし PR の CI は `deploy-wporg.yml` を動かさない
- 品質チェック: `actionlint`（全ワークフロー）ok、`composer verify` green（PHPCS / PHPStan / PHPUnit 670 件。75f324f の修正の後に実行）
- 試しの実行（ユーザーの承認を取って、ブランチから公開済みの版 1.0.5 を指定）:
  - [50820689841](https://github.com/shinobiashi/saai-knowledge/actions/runs/50820689841)（41e9974）: green。artifact の ZIP を展開した中身は v1.0.5 の Release の ZIP と同じ（101 ファイル）
  - [50900404491](https://github.com/shinobiashi/saai-knowledge/actions/runs/50900404491)（75f324f = 最後のワークフロー）: green。内容は下の表
- 見た目: 対象外（ワークフローとドキュメントだけ）

2 回目の試しの実行（50900404491）で確かめたこと:

| 項目 | 結果 |
| --- | --- |
| トークンの権限 | 両ジョブとも `Contents: read` / `Metadata: read` |
| `Build ZIP` の npm のキャッシュ | setup-node の `with:` に `package-manager-cache: false`。キャッシュの復元・保存なし |
| タグのコミット | 両ジョブとも 70b4f1b |
| SHA-256 | build と deploy で一致 |
| `SVN Deploy` で走ったもの | setup-node・`npm ci` なし |
| 10up の手順の終わり | `already published` で終了、`Committed revision` なし |
| SVN | last-changed-revision は r3881237 のまま |

> [!IMPORTANT]
> **未確認**: 次の 3 つが通るかは、1.0.6 の本番のデプロイで初めて確かめられる。
>
> - `BUILD_DIR` から trunk への rsync
> - assets の同期
> - `svn commit`
>
> 公開済みの版では、`deploy.sh` が `BUILD_DIR` から何も写さずに終わる。

## 次にできること（人間の判断）

- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`
- 1.0.6 の `release-free ship` で `deploy-wporg.yml` を本番で実行したとき、次の 3 つを見る（PR 本文の「マージ後に確認する項目」）
  - `Copying files from build directory`
  - `Committed revision`
  - `release-free.sh verify 1.0.6`
- R1-L1（issue-119）: #124 の本文の表と対応方針を、分割後の形に直すか（GitHub への書き込み）
  - `SVN Deploy` の `checkout@v5`・`download-artifact@v8`・`10up@stable`
  - `release.yml` の build の npm キャッシュ
- 次の Issue は #124（SHA 固定と Dependabot）
