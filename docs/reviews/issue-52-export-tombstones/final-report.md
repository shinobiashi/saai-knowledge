# dev-cycle 最終報告: issue-52-export-tombstones

## 判断をお願いした点（3 点とも決定済み）

どれも計画には無かった、利用側に見える決定。2026-12-24 にユーザーが 1 件ずつ判断した。

1. **（決定済み）日時の書式を 2 つのルートで揃える。`/export` の `updated_at` にも `Z` を付ける**（b05b643）: `/export/deleted` の日時（`deleted_at`・`complete_since`・`X-SAAI-Complete-Since`）は、UTC で末尾に `Z` を付けていた（R1-2。`complete_since` は利用側が自分の時刻と比べる値で、オフセットの無い日時はローカル時刻と読まれることがあるため）。`/export` の `updated_at` は 1.0 からの書式（UTC、`Z` なし）だった。選択肢は「このまま（推奨として提示）」「`updated_at` にも `Z` を付ける」「新しいルートから `Z` を外す」で、ユーザーは 2 つ目を選んだ
   - `updated_at` は `2026-12-23T04:05:06` から `2026-12-23T04:05:06Z` になる。表す時刻は同じだが、公開済みの項目の文字列が変わるので、固定の書式で読む利用側は直す必要がある（readme の 1.1.0 の Changelog に書いた）
   - 同じレコードを使う、管理画面のダウンロード（JSONL / CSV の `updated_at` 列）と、`saai_export_record` のコールバックに渡る値も変わる。計画の「管理画面のダウンロードは変えない」からの変更で、確認ゲートで名指しして承認を得た
   - `modified_after` は今までどおり、`Z` の有無・オフセットのどれも受け付ける
   - 夏時間のあるサイトで `updated_at` が 1 時間ずれる不具合（backlog R2-X1。1.0 から）も、同じ変更で直った
2. **（決定済み）`/export/deleted` は 90 日より前を返さない。このままにする**: `modified_after` を付けても付けなくても、下限は「現在 − 90 日」（G3-1）。計画では、`modified_after` なしで履歴の全件を見られる想定だった。全件は「90 日以内の全件」になる。選択肢は「このまま（推奨として提示）」「保持期間を 180 日に」「365 日に」「読むときの制限を外す」で、ユーザーは 1 つ目を選んだ。90 日より長く空けた利用側は、`complete_since` を見てフル同期する
3. **（決定済み）同期の途中で対象に入った投稿は、同じ回の末尾で返す**: 最終報告の時点では保留（次回の同期に出る）だったが、ユーザーの判断で修正した（`/dev-cycle fix G1-1`、d38329f）。計画の「並び・カーソルは変えない」からの変更で、`/export` の応答の末尾は `updated_at` の昇順でなくなり、同じ `id` が 1 回の同期に 2 回出ることがある（下の「計画から変えた点」）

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
| 13fa021 | docs: record dev-cycle final report |
| d38329f | fix: return posts that enter the export during a cursor sync at its end |
| c89e3c1 | fix: take the time a post entered off before other plugins see it |
| 8219ab9 | docs: record dev-cycle fix of G1-1 and its independent review |
| b05b643 | fix: write the export's updated_at as the stored UTC time, with a Z |
| e15ef47 | docs: record the two decisions left open by the dev-cycle final report |
| 36d67ec | docs: say when a single page of the export reads the log |
| dd7f9a4 | docs: record the Copilot finding on the design sentence and its fix |
| d3d1207 | fix: stop the export log before a missing table is created |
| 2b37c35 | docs: record the Copilot finding on a retried install and its fix |
| 84640ec | docs: say why a restart of the export log cannot leave a wrong row |

### 計画から変えた点

上の 3 点のほかに、次を変えた。どれも `docs/DESIGN.md` §3.6・§7.4 に書いてある。

- **履歴を止めてやり直す**（R1-1・R2-1）: 記録できなかった変更があったとき（行の書き込みの失敗、履歴が動いていない間の変更、有効化の途中の失敗）は、履歴を空にして現在時刻からやり直す。`complete_since` が進むので、利用側はフル同期する
  - テーブルが無いときは、作る前に開始日時を消す（A2-1、d3d1207）。テーブルを作った直後に処理が途切れても、次のインストールが履歴をやり直す。開始日時を消すクエリが失敗し、その後の処理も途切れたときだけ、古い開始日時が残る（既知の制約。`docs/DESIGN.md` §3.6）
- **行に書く向きは、保存されている投稿から決める**（G2-1）: フックは出入りがあったことだけを伝え、`removed` / `published` のどちらを書くかは、その時点の投稿テーブルから読む
- **カーソルの同期を 2 つの部分にした**（G1-1、d38329f。ユーザーが承認）: 更新日時の並びを最後まで返した後、同期を始めた時刻以降に対象に入った投稿を、対象に入った順に返す。カーソルは同期を始めた時刻を持ち回り、末尾の部分は別の形のカーソルで辿る。利用側に見える変化:
  - 応答の末尾は `updated_at` の昇順でなくなり、同じ `id` が 1 回の同期に 2 回出ることがある（`id` で上書き）
  - `/export` と `/export/deleted` は、それぞれ自分のカーソルだけを受ける（互いのカーソルと、開始時刻の無い形は 400。カーソルは 1.1.0 で入ったもので、公開前）
  - 末尾の部分を読めなかったときは、同期の終わりではなく 500。テーブルを移さなかったサイト移行では、`modified_after` なしのカーソルの同期でも、最後のページで 1 回 500 になる
  - 履歴が動いていない間は末尾の部分が無く、最後のページで終わる。最後のページを返した後に対象に入った投稿などは、今までどおり次回の同期に出る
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
| fix | 13fa021 | —（再依頼なし） | — | 1（G1-1） | 0 | 最終報告の後、ユーザーの判断で修正（d38329f） |
| 自動 | e15ef47 | Copilot（依頼なし。push への自動レビュー、Review effort: Lite） | 1（A1-1） | 1 | 0 | 「Changes recommended」。設計ドキュメントの 1 文を修正 |
| 自動 | dd7f9a4 | Copilot（依頼なし。push への自動レビュー、Review effort: Lite） | 1（A2-1） | 1 | 0 | 「Changes recommended」。書かれた経路は再現せず、隣の経路で再現したので修正 |
| 自動 | 2b37c35 | Copilot（依頼なし。push への自動レビュー、Review effort: Lite） | 1（A3-1） | 0 | 1 | 「Changes recommended」。割り込みを再現して確かめ、害は無いと判断して保留（ユーザー判断） |

- **Codex が見たのは 9ffa539 まで**。G1 で収束したので、以後は依頼していない。0cdf429（テストと設計の追記）・5d2f07e（G2-1 の修正）・8755194（G3-1 の修正）・d38329f（G1-1 の修正）・c89e3c1（独立レビューへの対応）・b05b643（`updated_at` の書式）は Codex のレビューを受けていない
- **Copilot が依頼に応えて見たのは 0f27789 まで。その後は push への自動レビュー**: 5d2f07e は G3 のレビュー 2 本（0f27789）が、8755194 は push への自動レビュー 1 本（e7b59ac、2026-12-23 21:06 UTC）が対象にした。最後の 1 本は新規指摘なし。見出しは「Needs a closer look」で、理由は下の「未確認」の 2 点（マルチサイトでのサイトの削除、永続オブジェクトキャッシュ）。最終報告の push（13fa021）への自動レビューも新規指摘なしで、開いている指摘として G1-1 だけを挙げていた。その G1-1 は d38329f で修正し、未解決のスレッドは無い
- **d38329f（G1-1 の修正）以降のコミットは、Codex は見ていない。Copilot は push への自動レビューだけ**: `fix` では再依頼しない（Copilot への依頼は G3 で上限の 3 回に達している）。自動レビューは、d38329f の push ではクォータ不足でレビューなし、c89e3c1・8219ab9 の push には届かず、e15ef47・dd7f9a4・2b37c35 の push に 1 本ずつ届いた（<https://github.com/shinobiashi/saai-knowledge/pull/129#pullrequestreview-6490359576>、<https://github.com/shinobiashi/saai-knowledge/pull/129#pullrequestreview-6490600309>、<https://github.com/shinobiashi/saai-knowledge/pull/129#pullrequestreview-6492345703>）。どれも Review effort が Lite で、新規指摘が 1 件ずつ（A1-1・A2-1・A3-1。下の表）。**3 本続けて新規指摘が出ているので、収束はしていない**。d38329f・c89e3c1・b05b643 の変更をどこまで見たかは、レビューからは分からない。b05b643（公開済みの項目の書式を変える）と d3d1207（A2-1 の修正）は、独立レビューも受けていない（確認ゲートでそう伝えた）。**この記録の push にも自動レビューが届く見込みで、届いた指摘は確かめて報告するだけにする**（返信・修正・追加の push はしない。Critical / High と判断したものだけ、修正するかを聞く。2026-12-24 のユーザー判断）。その結果は PR のコメントと PR 本文に書く（この記録には入らない）
- **G3-1 の場所は推定**: スレッドが無く、レビュー本文の見出し 1 行（「保持期間の契約に反して古い削除 ID を無期限に公開し得る」）から、コードを読んで `Export_Log::removed()` と決めた。レビュー: <https://github.com/shinobiashi/saai-knowledge/pull/129#pullrequestreview-6486643494>

### 修正した指摘

| ID | bot | 重大度 | 内容 | コミット | スレッド |
| --- | --- | --- | --- | --- | --- |
| G2-1 | Copilot | Medium（bot は High） | 同じ投稿を 2 つのリクエストが続けて変えると、遅れて走ったフックが古い出入りで新しい行を上書きする。提案の `changed_gmt` の比較は、日時がフックの実行時刻なので効かない。行に書く向きを、書き込む時点で保存されている投稿から決めるようにした | 5d2f07e | <https://github.com/shinobiashi/saai-knowledge/pull/129#discussion_r5034682877> |
| G1-1 | Copilot | Low（bot は High） | カーソルで辿っている途中に公開された予約投稿などが、その回の同期に出ない。G1 では設計どおりとして保留し（0cdf429 でテストと設計に固定）、最終報告の後にユーザーの判断で修正した。カーソルの同期を 2 つの部分にし、更新日時の並びの後に、同期を始めてから対象に入った投稿を続ける | d38329f | <https://github.com/shinobiashi/saai-knowledge/pull/129#discussion_r5034216985> |
| A1-1 | Copilot（自動レビュー） | Low | `docs/DESIGN.md` §7.4 の「`cursor` なしで 1 ページに収まった応答は…履歴も読まない」が実装と合わない、という指摘。主張は 2 つで、(a)「1 ページに収まった最初の応答にも `next_cursor` が付くので、利用側は辿る必要がある」は当たらない（コードは `next_cursor` を作らず、dev サイトの実際の応答も `null`。`modified_after` の有無どちらでも）。(b)「`modified_after` を付けた最初のリクエストは 1 ページでも履歴を読む」は当たっている。動作に問題は無く、文の「履歴も読まない」を、(2) の有無の確認のことだと分かるように直した（ユーザーが「直して解決する」を選択） | 36d67ec | <https://github.com/shinobiashi/saai-knowledge/pull/129#discussion_r5041509927> |
| A2-1 | Copilot（自動レビュー） | Medium | 「テーブルの作成に失敗した後、やり直しで成功すると、古い開始日時のまま履歴が完全として再開する」という指摘。書かれた経路（`dbDelta()` がテーブルを作れずに終わる → 1 時間後に成功）は再現しない（やり直しの時点でテーブルが無いので、履歴は現在時刻からやり直される。テストを足して、修正前のコードで通ることを確認）。隣の経路は再現した: テーブルは作れたが、その直後にインストールが終わった（作成後の確認が接続の断で失敗、リクエストの打ち切り）とき、新しい空のテーブルと古い開始日時が残り、次のインストールが行の無い期間を含んだまま再開する。条件は狭い（古い開始日時が残ったままテーブルが無く、スキーマのオプションも現行でない状態 = テーブルを移さなかったサイト移行でそのオプションも失われた場合、かつ直後の中断、かつ次の試行まで対象の出入りが無い）。修正: テーブルが無いときは、テーブルに触る前に開始日時を消す（有効化と同じ扱い）。条件を 1 つのフラグにまとめ、テストを 3 件追加 | d3d1207 | <https://github.com/shinobiashi/saai-knowledge/pull/129#discussion_r5041715843> |
| G3-1 | Copilot | Medium | 期限切れの行は書き込みのときにだけ消すので、公開も撤回も無いサイトでは `/export/deleted` に出続ける。一覧の下限を、`modified_after` と「現在 − 90 日」の遅いほうにした | 8755194 | スレッドなし（上のレビュー本文） |

### 修正しなかった指摘（PR 上で未解決のまま残してある）

| ID | bot | 重大度 | 理由 | スレッド |
| --- | --- | --- | --- | --- |
| A3-1 | Copilot（自動レビュー） | Low（bot は「重大」） | 「履歴が動いているかの確認（`is_ready()`）と行の書き込みの間に、別のリクエストによる履歴の停止・やり直しが割り込むと、古い変更が新しい履歴に混ざり、誤った公開・撤回の通知が出る」という指摘。割り込みを再現する一時的なテスト（確認と読み取りの間で `install( true )` を走らせる）で確かめた: 行は新しい履歴に書かれるが、書かれるのは書き込む時点で保存されている投稿の状態と書き込み時刻なので正しく（G2-1 の仕組み）、削除の一覧とエクスポートは一致した。テストが再現したのは割り込みの順序の 1 つ。投稿の読み取りと書き込みの間に同じ投稿が再度変わる順序は backlog の G2-1 の (2)。行の日時が新しい開始日時の直前になる順序もあるが、その出入りは開始日時より前で、フル同期が運ぶ。bot の求める対策（世代を条件にした書き込み）は並行処理の設計変更で、害を確認できていないので入れない。`docs/DESIGN.md` §3.6 に理由を 1 文足し（84640ec）、backlog に送った（2026-12-24 のユーザー判断） | <https://github.com/shinobiashi/saai-knowledge/pull/129#discussion_r5043165335> |

G1-1 は `/dev-cycle fix G1-1` で修正し、上の表へ移した。

## `fix G1-1` の独立レビュー（d38329f）

d38329f は、どちらの bot も見ていない（上の節）。そこで、実装者と文脈を共有しないサブエージェント 1 体に、このコミットだけを敵対的にレビューさせた（リポジトリは読み取り専用。疑った点は一時テストを流して確かめる）。

- 結果: Critical / High は 0 件。Medium 2 件（どちらもテストの強度）、Low 2 件。4 件とも対応した（c89e3c1）
- サブエージェントが「実行で確認した」と報告したこと（こちらでは流し直していない）:
  - ページの間に公開・日付をさかのぼった新規作成・更新・ゴミ箱・復元・パスワードの付け外しをランダムに挟んだ同期 900 回（うち 602 回が末尾の部分まで進む）。対象の投稿の欠落、対象外の投稿の混入、終わらない同期、200 以外の応答は無かった
  - 変わった形のカーソル（ID 0、18 桁の ID、0001 年・9999 年の日時）はすべて 200 で、DB のエラーも無い
  - 行を重複させる JOIN を足すプラグイン、`posts_results` で行を差し替えるプラグインがあっても、末尾の部分を欠けも重複もなく辿れる

| ID | 重大度 | 内容 | 対応 |
| --- | --- | --- | --- |
| IR-1 | Medium | `test_the_end_of_a_sync_leaves_the_posts_as_they_are` のオブジェクトキャッシュの確認は落ちえなかった（公開のフックが先にきれいな写しをキャッシュに入れ、後からは上書きされない） | 末尾の部分を読む前に `clean_post_cache()` し、渡された投稿をキャッシュするプラグインの代役（`posts_results` のコールバック）を置いて、キャッシュの中身を直接確かめる。エクスポート自身はここでキャッシュに書かないので、代役が無いと落ちえない |
| IR-2 | Medium | `test_the_end_of_a_sync_has_only_what_is_in_the_export` の「外れた投稿」「パスワード付き」は、クエリの条件ではなく履歴の行で落ちていた（末尾の部分が履歴だけを信じる実装でも通る） | 履歴の行は `published` のまま、投稿を SQL で直接下書き・パスワード付きにしたケースを足した |
| IR-3 | Low | 対象に入った日時が、クエリが終わるまで投稿に付いたままで、ほかのプラグインの `posts_results` / `the_posts` のコールバックに渡る | 読んだ直後（`posts_results` の最初のコールバック）に外す。テストはこの 2 つのフックでも確かめる |
| IR-4 | Low | 末尾の部分を辿っている間に更新された投稿は、その回には出ない（次回の同期に出る）。`docs/DESIGN.md` §7.4 の「同期中に更新された投稿はもう一度出る」と合っていなかった | 文書を直した。コードは変えない（欠落ではない） |

## 品質ゲート

- CI: green（2b37c35。PHP Quality <https://github.com/shinobiashi/saai-knowledge/actions/runs/51528976493>、JS Quality <https://github.com/shinobiashi/saai-knowledge/actions/runs/51528976643>）。その後のコミット（84640ec とこの記録）は文書だけで、CI は push の後に確かめて PR 本文に書く
- 品質チェック（d3d1207。最後にコードを変えたコミット）: PHPUnit 808 件（2889 assertions。履歴テーブルの無い DB からの実行を含む）、PHPCS 0 件、PHPStan No errors、配布 ZIP の Plugin Check はエラー・警告 0
- 時刻に依る失敗が無いことの確認: エクスポートのテスト 170 件を、d38329f で 12 回、独立レビューへの対応の後に 8 回続けて流し、すべて green
- ミューテーション: 対策を 1 つずつ外す 61 種をすべて検出（d3d1207。G1-1 の修正の 28 種 + それまでの 23 種 + 独立レビューの指摘を名指す 3 種 + `updated_at` の書式の 3 種 + A2-1 の 4 種〔テーブルが無いことを「やり直す」に数えない、有効化を数えない、テーブルに触る前に止めない、テーブルが無いときだけ後から止める〕）。A2-1 の最初の修正では 3 種が未検出になった（同じ結果になる 2 つの条件が並び、既存のテストがどちらで通っているかを区別できなくなった）。条件を 1 つのフラグにまとめ、開始日時を消すクエリが一度失敗する場合のテストを足して、すべて検出に戻した。IR-1 は、日時を外す場所を d38329f の位置へ戻すと、キャッシュの確認とフックの確認のどちらでも落ちることを確かめた
- dev サイトの実際の HTTP: ゴミ箱・下書き・完全削除・パスワード・再公開・予約公開・JSONL と CORS・カーソル・テーブルの作り直し・有効化でのやり直し・期限切れの行。確かめたコミットは PR 本文の「テスト内容」に書いてある。G1-1 の修正（d38329f）では、`per_page=1` でカーソルを辿る途中に、カーソルより前の位置の予約投稿を公開し、最後のページの `next_cursor`（JSONL では `X-SAAI-Next-Cursor`）が末尾の部分を指して、次のページでその投稿が届くことを確かめた。c89e3c1 では実際の HTTP を流し直していない（応答を変えない変更で、PHPUnit は REST のディスパッチを通している）。b05b643 では、`/export` の JSON と JSONL の `updated_at` が `Z` 付きで返ること、その値を `modified_after` に戻すと同じ投稿が先頭に返ること、`/export/deleted` の日時は変わらないことを確かめた
- 既存の E2E: 32 件 green（手元は c66a074、CI は d38329f）
- 見た目: 対象外（画面の表示と文言を変えていない）

### 未確認

- マルチサイト（サイトを削除するとテーブルが残る〔R1-L5〕。アンインストールが片付けるのは現在のサイトだけ〔R1-X2〕。ネットワーク有効化で `complete_since` が進むのは有効化したサイトだけ）
- 永続オブジェクトキャッシュ（Redis / Memcached）のあるサイト。止めた履歴がキャッシュの競合で「動いている」に戻ることがありえる（R2-L1）
- 実際の WordPress.org の更新。`init` でテーブルを作る経路は、スキーマのオプションを消して確かめたが、1.0.5 からの更新そのものは流していない（1.1.0 のリリース前確認で）

## backlog に送ったもの（`docs/review-backlog.md`、10 件、すべて Low）

R1-L5・R1-L6・R1-X1・R1-X2、R2-L1・R2-L2・R2-L3、G2-1、G1-X1、A3-1。G1-1 と R2-X1（`updated_at` の夏時間の 1 時間のずれ）は修正したので、backlog の行を解消にした。

G1-X1 は、G1-1 の修正の途中で見つけた範囲外の 1 件。大文字で書いたパス（`/EXPORT?format=jsonl`）では JSONL にならず JSON が返る（WordPress はパスの大文字・小文字を区別せずにルートを選ぶが、JSONL の出力はパスの文字列で判定している。main にもある 1.0 からの挙動）。

G2-1 は、同じ投稿への同時の保存で、履歴の行が投稿の状態とずれる経路が 2 つ残る件（古い内容で保存して前の状態に戻した場合、保存された投稿を読んでから行を書くまでの間）。どちらも、その投稿が次に出入りしたときに直る。

## 次にできること（人間の判断）

- 保留にした A3-1 を直すなら `/dev-cycle fix A3-1`（スレッドは未解決のまま残してある）
- 1.1.0 のリリース準備（`release-free` の `prep`）で、Upgrade Notice に次の 2 つを入れる: `updated_at` の末尾に `Z` が付くこと（固定の書式で読む利用側は直す）、更新したら利用側は 1 回フル同期すること。Upgrade Notice は `prep` で書く決まりなので、ここでは readme の Changelog にだけ書いた
- Codex に G2・G3 の修正、G1-1 の修正（d38329f・c89e3c1）、`updated_at` の書式の変更（b05b643）、A2-1 の修正（d3d1207）も見せるなら、PR に `@codex review` を投稿する（このサイクルでは依頼していない）
- Copilot に通常のレビュー（Lite でないもの）を依頼するなら、`gh pr edit 129 --add-reviewer @copilot`（`fix` では再依頼していない。push への自動レビューは Lite で、直近 3 本とも新規指摘が 1 件ずつ出ている。次に届いた分は、確かめて報告するだけにした）
- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`
- post-merge で `.claude/rules/` に足す候補:
  - テストケースが REST サーバーを抱えたままだと、全体のテストがメモリ上限に達する（`testing.md`）
  - dev サイトは `WP_DEBUG` の出力で、REST のエラーのステータスが 200 に見えることがある（確かめるなら tests サイトか、本文の `code` を見る）
  - 行を期限で消す仕組みは、読む側でも期限で切る（書き込みが無ければ消えない。`markdown-export.md`）
  - テストに固定の日付を書くと、期限のある仕組みでは日が経つと落ちる（`testing.md`）
  - REST のルートをパスの文字列（`$request->get_route()`）で見分けると、大文字で書いたパスで外れる。ルートごとにコールバックを分ける（`wordpress-core.md`）
  - 「その時刻以降」を秒単位の日時で比べるテストは 1 秒の中で走るので、境界が包含だと、直前に作った行も「以降」に入る（`testing.md`）
  - 投稿を公開するとフックがきれいな写しをオブジェクトキャッシュに入れ、後からの `update_post_caches()` は上書きしない（`wp_cache_add`）。「キャッシュに残らない」を見るテストは、先に `clean_post_cache()` しないと落ちえない（`testing.md`）
  - 「条件 A でも B でも落ちる」テストは、どちらで落ちているかを確かめる（履歴の行で落ちていて、クエリの条件を外しても通るテストがあった。`testing.md`）
  - 途中で終わりうる複数手順の処理（テーブルの作成 → 確認 → 状態の更新）では、「やり直しが要る」印を、失敗しうる最初の手順の前に付ける。後で付けると、途中で途切れた状態を次の実行が「正常」と読む（`Export_Log::install()`、A2-1。`wordpress-core.md`）
  - レビューの指摘は、書かれた経路が再現しなくても、同じ結論になる隣の経路をテストで探してから誤検知と決める（A2-1 は書かれた経路が再現せず、隣の経路が再現した）
  - `mysql_to_rfc3339()` は渡した値をサイトのタイムゾーンで読み、オフセットを落として返す。UTC の列（`*_gmt`）を渡すと、夏時間に入る日の存在しない 1 時間が 1 時間先にずれ、`Z` も付かない。UTC の値は自分で書式にする（`Export::utc_datetime()`。`markdown-export.md`）
- `composer analyze` が「PHPStan 2.x is available」と案内する（今回は上げていない）
