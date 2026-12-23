# dev-cycle 最終報告: issue-52-export-tombstones

## 判断をお願いする点

マージの前に、次の 3 点を見てください。どれも計画には無かった、利用側に見える決定です。

1. **日時の書式が 2 つのルートで違う**: `/export/deleted` の日時（`deleted_at`・`complete_since`・`X-SAAI-Complete-Since`）は UTC で末尾に `Z` を付けた（`2026-12-23T04:05:06Z`）。`/export` の `updated_at` は 1.0 からの書式（UTC、`Z` なし）のまま。`complete_since` は利用側が自分の時刻と比べる値で、オフセットの無い日時はローカル時刻と読まれることがあるため（R1-2）。揃えるなら `updated_at` を変えることになり、既存の利用側に影響する
2. **`/export/deleted` は 90 日より前を返さない**: `modified_after` を付けても付けなくても、下限は「現在 − 90 日」になる（G3-1）。計画では、`modified_after` なしで履歴の全件を見られる想定だった。全件は「90 日以内の全件」になる
3. **同期の途中で対象に入った投稿は、次回の同期に出る**: 予約投稿の自動公開などが同期の途中で起き、カーソルが通過済みなら、その回には出ない（G1-1。保留）。同じ回で返すには `/export` の並びとカーソルを変える必要があり、計画の「並び・カーソルは変えない」に反する。スレッドは未解決のまま残してある

## 開発内容

- タスク: Issue #52（無料版 1.1.0）。RAG エクスポートの増分同期に、削除・非公開化の通知を足す。backlog Plan-X1（予約投稿の同期漏れ）も同じ仕組みで直す
- PR: #129 <https://github.com/shinobiashi/saai-knowledge/pull/129>
- 承認された計画の要約:
  - 新しいルート `GET /saai-knowledge/v1/export/deleted`（既存の `/export` の応答は変えない）
  - 専用テーブル `{prefix}saai_export_log` に、エクスポートの対象から外れた / 入った投稿を 1 投稿 1 行で持つ。保持は 90 日
  - `/export?modified_after=` が、その時刻以降に対象に入った投稿も返す（投稿の更新日は書き換えない）
  - `complete_since` で「いつ以降の一覧が完全か」を返し、それより前の `modified_after` を使う利用側はフル同期する

### コミット

| sha | メッセージ |
| --- | --- |
| d0db148 | feat: tell RAG export clients what left the export, and what entered it |
| cfbe541 | docs: close the export tombstone backlog entries and record dev-cycle state |
| b96cf39 | fix: empty the export log when it starts over |
| 431827a | fix: stop the export log whenever a change went unrecorded |
| c66a074 | docs: record review-loop R1 for the export tombstones |
| 758c411 | fix: restart the export log on activation even if its start stays |
| bc771e9 | docs: record review-loop R2 for the export tombstones |
| 9ffa539 | docs: note a two-failure activation path in the export log backlog |
| 0cdf429 | test: pin that a post published behind the cursor arrives next sync |
| b36e76e | docs: record dev-cycle gate round 1 |
| 5d2f07e | fix: record what the stored post says, not the hook that ran last |
| 0f27789 | docs: record dev-cycle gate round 2 |
| 8755194 | fix: never list removed content older than the retention |
| e7b59ac | docs: record dev-cycle gate round 3 |
| 63e052a | docs: state the 90-day bound of the removed list in the REST contract |

### 計画から変えた点

上の 3 点のほかに、次を変えた。どれも `docs/DESIGN.md` §3.6・§7.4 に書いてある。

- **履歴を止めてやり直す**（R1-1・R2-1）: 記録できなかった変更があったとき（行の書き込みの失敗、履歴が動いていない間の変更、有効化の途中の失敗）は、履歴を空にして現在時刻からやり直す。`complete_since` が進むので、利用側はフル同期する
- **行に書く向きは、保存されている投稿から決める**（G2-1）: フックは出入りがあったことだけを伝え、`removed` / `published` のどちらを書くかは、その時点の投稿テーブルから読む
- 投稿タイプを対象外のものに変えたときは、変える前のタイプで記録する
- `Test_Export` / `Test_Export_Log` の `tear_down()` で REST サーバーを手放す（全体のテストが tests サイトのメモリ上限に達したため）

Issue のたたき台からの変更（別ルート、前後を比べる `post_updated` が中心）は、計画で承認済み。

## review-loop（PR 前）

| ラウンド | 判定 | 指摘 | 修正 | backlog |
| --- | --- | --- | --- | --- |
| R1 | CHANGES REQUESTED | 10（Medium 2、Low 8） | 6（Medium 2、Low 4） | 4 |
| R2 | APPROVE | 8（Medium 1、Low 7） | 3（Medium 1、Low 2） | 4 |

R2 の残る 1 件（投稿の書き込みとフックの間でプロセスが終わる場合）は、既知の制約として `docs/DESIGN.md` §7.4 に書いた。

## Codex / Copilot ゲート

| ラウンド | 対象 | bot | 新規指摘 | 修正 | 保留 | 状態 |
| --- | --- | --- | --- | --- | --- | --- |
| G1 | 9ffa539 | Codex | 0 | — | — | 収束 |
| G1 | 9ffa539 | Copilot | 1 | 0 | 1 | 未収束 |
| G2 | b36e76e | Copilot | 1 | 1 | 0 | 未収束 |
| G3 | 0f27789 | Copilot | 1 | 1 | 0 | 上限（3 回目の依頼でも新規指摘があった） |

- **Codex が見たのは 9ffa539 まで**。G1 で収束したので、以後は依頼していない。0cdf429（テストと設計の追記）・5d2f07e（G2-1 の修正）・8755194（G3-1 の修正）は Codex のレビューを受けていない
- **Copilot は各コミットを見ている**: 5d2f07e は G3 のレビュー 2 本（0f27789）が、8755194 は push への自動レビュー 1 本（e7b59ac、2026-12-23 21:06 UTC）が対象にした。最後の 1 本は新規指摘なし。見出しは「Needs a closer look」で、理由は下の「未確認」の 2 点（マルチサイトでのサイトの削除、永続オブジェクトキャッシュ）。開いている指摘は G1-1 だけ
- **G3-1 の場所は推定**: スレッドが無く、レビュー本文の見出し 1 行（「保持期間の契約に反して古い削除 ID を無期限に公開し得る」）から、コードを読んで `Export_Log::removed()` と決めた。レビュー: <https://github.com/shinobiashi/saai-knowledge/pull/129#pullrequestreview-6486643494>

### 修正した指摘

| ID | bot | 重大度 | 内容 | コミット | スレッド |
| --- | --- | --- | --- | --- | --- |
| G2-1 | Copilot | Medium（bot は High） | 同じ投稿を 2 つのリクエストが続けて変えると、遅れて走ったフックが古い出入りで新しい行を上書きする。提案の `changed_gmt` の比較は、日時がフックの実行時刻なので効かない。行に書く向きを、書き込む時点で保存されている投稿から決めるようにした | 5d2f07e | <https://github.com/shinobiashi/saai-knowledge/pull/129#discussion_r5034682877> |
| G3-1 | Copilot | Medium | 期限切れの行は書き込みのときにだけ消すので、公開も撤回も無いサイトでは `/export/deleted` に出続ける。一覧の下限を、`modified_after` と「現在 − 90 日」の遅いほうにした | 8755194 | スレッドなし（上のレビュー本文） |

### 修正しなかった指摘（PR 上で未解決のまま残してある）

| ID | bot | 重大度 | 理由 | スレッド |
| --- | --- | --- | --- | --- |
| G1-1 | Copilot | Low（bot は High） | 設計どおり。次回の同期は「前回の開始時刻から数分前」から取るので必ず届く。テストと `docs/DESIGN.md` §7.4 に固定した（0cdf429）。同じ回で返すには並びとカーソルの変更が要る | <https://github.com/shinobiashi/saai-knowledge/pull/129#discussion_r5034216985> |

## 品質ゲート

- CI: green（e7b59ac。PHP Quality <https://github.com/shinobiashi/saai-knowledge/actions/runs/51437358002>、JS Quality <https://github.com/shinobiashi/saai-knowledge/actions/runs/51437357965>）。この報告のコミットの CI は、push の後に確かめる
- 品質チェック（8755194。最後にコードを変えたコミット）: PHPUnit 766 件（2696 assertions）、PHPCS 0 件、PHPStan No errors、配布 ZIP の Plugin Check はエラー・警告 0
- ミューテーション: 対策を 1 つずつ外す 23 種をすべて検出（8755194）
- dev サイトの実際の HTTP: ゴミ箱・下書き・完全削除・パスワード・再公開・予約公開・JSONL と CORS・カーソル・テーブルの作り直し・有効化でのやり直し・期限切れの行。確かめたコミットは PR 本文の「テスト内容」に書いてある
- 既存の E2E: 32 件 green（手元は c66a074、CI は e7b59ac）
- 見た目: 対象外（画面の表示と文言を変えていない）

### 未確認

- マルチサイト（サイトを削除するとテーブルが残る〔R1-L5〕。アンインストールが片付けるのは現在のサイトだけ〔R1-X2〕。ネットワーク有効化で `complete_since` が進むのは有効化したサイトだけ）
- 永続オブジェクトキャッシュ（Redis / Memcached）のあるサイト。止めた履歴がキャッシュの競合で「動いている」に戻ることがありえる（R2-L1）
- 実際の WordPress.org の更新。`init` でテーブルを作る経路は、スキーマのオプションを消して確かめたが、1.0.5 からの更新そのものは流していない（1.1.0 のリリース前確認で）

## backlog に送ったもの（`docs/review-backlog.md`、10 件、すべて Low）

R1-L5・R1-L6・R1-X1・R1-X2、R2-L1・R2-L2・R2-L3・R2-X1、G1-1、G2-1。

G2-1 は、同じ投稿への同時の保存で、履歴の行が投稿の状態とずれる経路が 2 つ残る件（古い内容で保存して前の状態に戻した場合、保存された投稿を読んでから行を書くまでの間）。どちらも、その投稿が次に出入りしたときに直る。

## 次にできること（人間の判断）

- 上の「判断をお願いする点」の 3 点
- 保留分の修正: `/dev-cycle fix G1-1` または `/fix-copilot-review 129`
- Codex に G2・G3 の修正も見せるなら、PR に `@codex review` を投稿する（このサイクルでは依頼していない）
- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`
- post-merge で `.claude/rules/` に足す候補:
  - テストケースが REST サーバーを抱えたままだと、全体のテストがメモリ上限に達する（`testing.md`）
  - dev サイトは `WP_DEBUG` の出力で、REST のエラーのステータスが 200 に見えることがある（確かめるなら tests サイトか、本文の `code` を見る）
  - 行を期限で消す仕組みは、読む側でも期限で切る（書き込みが無ければ消えない。`markdown-export.md`）
  - テストに固定の日付を書くと、期限のある仕組みでは日が経つと落ちる（`testing.md`）
- `composer analyze` が「PHPStan 2.x is available」と案内する（今回は上げていない）
