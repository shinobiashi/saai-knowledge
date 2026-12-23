# dev-cycle 状態: issue-52-export-tombstones

- CI: あり
- 記録: docs/reviews/issue-52-export-tombstones/
- タスク: Issue #52（無料版 1.1.0）— RAG エクスポートの増分同期に、削除・非公開化の通知（`/export/deleted`）を足す。backlog Plan-X1（issue-53、予約投稿の同期漏れ）も同じ変更履歴テーブルで扱う
- 開始: 2026-12-23
- PR: #129 <https://github.com/shinobiashi/saai-knowledge/pull/129>
- 現在のステップ: 完了（最終報告済み。マージは人間が行う）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`、モデルは Fable 5.2（ユーザー了承）
- Copilot: 依頼 3 回 / 上限（3 回目でも新規指摘 1 件。再依頼しない。修正の後の自動レビュー〔e7b59ac〕は新規指摘なし）
- Codex: 依頼 1 回 / 収束（G1 で新規指摘なし）

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-23 21:27 | 0-1 | main 4c76d9e から開始。計画承認。ユーザー判断 4 件: (1) Plan-X1 は変更履歴で一緒に扱う（投稿の更新日は書き換えない）、(2) 削除の一覧は別ルート `/export/deleted`、(3) 保持期間は 90 日（専用テーブル、期限切れは書き込みのときに消す。WP-Cron なし）、(4) Fable 5.2 のまま実装・ゲートまで進める。計画で足した契約: `complete_since`（この時刻より前の `modified_after` はフル同期） |
| 2026-12-23 | 2 | 実装コミット d0db148（コード・テスト・DESIGN・readme）と、backlog・開発計画・この記録の `docs:` コミット。新規 `Export_Log`（テーブル `saai_export_log`・3 フック・`removed()`・`complete_since()`）、`Export` に `/export/deleted` と「その時刻以降に対象に入った投稿」の条件、`Plugin::activate()`・`uninstall.php`、DESIGN.md §3.4・§3.6・§7.4・§8.1、DESIGN-HOOKS-API.md §6、readme.txt。計画からの追加: (a) 作成に失敗したら 1 時間おきに試す（`retry:<時刻>`）、(b) オプションは残りテーブルだけが無いサイトは、最初に失敗したクエリがオプションを消して次のリクエストで作り直す、(c) 行の書き込みに失敗したら履歴をやり直す（`complete_since` が進む）、(d) 投稿タイプを変えたときは前のタイプで `removed` を記録、(e) テストケースが REST サーバーを抱えたままだと全体のテストがメモリ上限（256M）に達したので、`Test_Export` / `Test_Export_Log` の `tear_down()` でプロパティを null に戻す（main は 228.5MB、変更後は 142.5MB） |
| 2026-12-23 | 2 | 品質チェック green: PHPCS 0 件、PHPStan（`--memory-limit=3G`）No errors、PHPUnit 747 件（2577 assertions）、build 成功。対策を 1 つずつ外すミューテーション 30 種（フック 3 つ・`OR` の条件・カーソル・500・ready の確認・投稿タイプ・パスワード・`complete_since`・期限切れの削除・`since`・有効化・アンインストール・書き込み失敗時のやり直し など）はすべてテストが検出 |
| 2026-12-23 | 2 | 実 HTTP（dev サイト 10030、Asia/Tokyo）: ゴミ箱・下書き・完全削除（ゴミ箱から / 公開中から）・パスワード付与が `/export/deleted` に出て、再公開・一度も公開されていない投稿・公開中の投稿は出ない。予約投稿は `wp cron event run publish_future_post` の前は `/export?modified_after=` に出ず、後は古い `updated_at` のまま出る。JSONL は 1 行 1 件で、`Origin` 付きでも CORS ヘッダー（`X-SAAI-Next-Cursor, X-SAAI-Complete-Since` の公開を含む）が付く。`per_page=2` のカーソル連結は 1 ページ取得（5 行）と一致。HEAD は本文なし、不正なカーソルは 400 |
| 2026-12-23 | 2 | 更新の経路（dev サイト）: スキーマのオプションを消すと次のリクエストで戻り `since` は変わらない / テーブルなし + `retry:` では `/export` は 200・`/export/deleted` は `saai_export_log_unavailable` / オプション `1` + テーブルなしでは最初の増分リクエストが `saai_export_query_failed`、次のリクエストで作り直されて 200、`complete_since` が現在時刻に進む。アンインストール（tests サイト、プラグイン停止・別プロセスで `uninstall.php`）: テーブル・オプション 2 つ・投稿が消える。注: dev サイトは `WP_DEBUG` の表示でエラー時の HTTP ステータスが 200 になる（本文は 500 のエラー JSON。#53 の失敗経路と同じ既存の挙動） |
| 2026-12-23 | 2 | 配布 ZIP を展開したディレクトリへの Plugin Check（`release-free.sh zip`）: エラー・警告 0（`$wpdb->replace()` の NoCaching の警告 1 件に、理由付きの `phpcs:ignore` を足した後） |
| 2026-12-23 | 2-5 | 見た目: 対象外（管理画面・フロントの表示と文言を変えない。翻訳対象の文字列は REST の引数の説明とエラー文だけ）。既存の E2E 32 件 green（作業ツリー、行の書き込み失敗時の修正を入れる前。その修正は `Export_Log::record()` の失敗経路だけ） |
| 2026-12-23 | 2 | 追加の修正（review-loop の前）: 履歴をやり直すとき（有効化・行の書き込みの失敗・`since` が無い）に、行もすべて消す。残すと、記録の無い間に再び公開された投稿の `removed` の行が、公開中の投稿を `/export/deleted`（`modified_after` なし）に出し続ける。テストを先に足して再現（3 件失敗）→ 修正後 green、ミューテーション 5 種を検出。dev サイトで、ゴミ箱 → プラグイン停止 → 公開に戻す → 有効化の後、一覧が空になり `complete_since` が現在時刻に進むことを確認。品質チェック green（PHPUnit 750 件・2606 assertions、PHPStan No errors、PHPCS 0 件）、配布 ZIP の Plugin Check はエラー・警告 0 |
| 2026-12-23 23:03 | 3 | review-loop R1（対象 main...b96cf39）: CHANGES REQUESTED。Medium 2 件を修正（431827a）。R1-1 = 失敗経路で、記録できなかった変更があるのに履歴が「完全」と答える（有効化の最初の失敗・読み取りの失敗の後の再試行待ち・止まった後のプロセス）→ 履歴は開始日時があるときだけ動く、という不変条件に。R1-2 = `complete_since`・`deleted_at`・`X-SAAI-Complete-Since` に `Z` を付ける（**計画に無い契約の変更。PR 本文に書く**。`updated_at` は変えない）。この PR が書いた文言の誤り 4 件（R1-L1〜L4）もその場で修正。backlog へ 4 件（R1-L5・R1-L6・R1-X1・R1-X2）。PHPUnit 757 件、ミューテーション 12 種を検出、Plugin Check 0 件、dev サイトの実 HTTP で確認 |
| 2026-12-23 23:41 | 3 | review-loop R2（対象 b96cf39...c66a074）: **APPROVE**。R1-1・R1-2 は解消（ミューテーション 12 種を c66a074 で検出、サブエージェントはスタブで 20,000 通りの操作の並びを流して違反 0）。新規 Medium 1 件（R2-1: 有効化のやり直しが、開始日時を消すクエリの成功だけに懸かっていた）と、R1 で足した関数の Low 1 件（R2-2: 夏時間のあるサイトで日時が 1 時間ずれる）、文言 1 件（R2-3）を修正（758c411。2 件とも実 DB のテストで再現してから）。backlog へ 3 件（R2-L1・R2-L2・R2-X1）。PHPUnit 759 件（2658 assertions）、PHPStan No errors、PHPCS 0 件、Plugin Check 0 件、ミューテーション 14 種を検出。既存の E2E 32 件 green（c66a074 で実行。以後の変更は `install()` の条件と日時の書式だけ）。見た目の測り直しは対象外（表示・画面の文言に変更なし） |
| 2026-12-23 23:50 | 3 | R2 の後の確認: tests DB のテーブルを消してから全体のテスト（CI と同じ状態）759 件 green（bc771e9）。dev サイトで、ゴミ箱 → プラグイン停止 → 公開に戻す → 有効化の後、`/export/deleted` が空・`complete_since` が現在時刻・投稿は `/export` に出ることを WP-CLI と実 HTTP で確認（bc771e9）。有効化で 2 つのクエリが続けて失敗する経路を backlog に追記（R2-L3） |
| 2026-12-23 23:52 | 4 | 初回 push（HEAD 9ffa539、T = 2026-12-23T14:47:58Z）、PR #129 を作成（マイルストーン Version 1.1.0）。この記録は G1 の記録と一緒にコミットする（間に push を挟むと、PR 作成時に届く Copilot のスレッドが G1 の `T` より前になるため） |
| 2026-12-24 00:23 | 5-7 | CI green（9ffa539、workflow 2 本）。G1: Codex は指摘なし（収束）。Copilot は 1 件（G1-1: 同期の途中で公開された予約投稿は、カーソルが通過済みならその回に出ない）。保留（設計どおり。次回の同期の起点は今回の開始時刻より前なので必ず届く）。コードは変えず、この挙動をテストと DESIGN.md §7.4 に固定（0cdf429）。PHPUnit 760 件 green。見た目の測り直しは対象外（テストとドキュメントだけ） |
| 2026-12-24 05:37 | 5-7 | CI green（b36e76e）。G2（Copilot だけ。T = 2026-12-23T15:24:01Z）: 新規 1 件（G2-1: 同じ投稿への同時の更新で、遅れて届いた古いイベントが新しい行を上書きする）。修正（5d2f07e）: 行に書く向きを、書き込む時点で保存されている投稿から決める。bot の提案（`changed_gmt` の比較）は、日時がフックの実行時刻なので効かない。テスト 5 件を先に書いて失敗を確認。PHPUnit 765 件、PHPStan No errors、PHPCS 0 件、Plugin Check 0 件、ミューテーション 21 種を検出、dev サイトの実 HTTP で確認。残る 2 経路は backlog G2-1（issue-52）と DESIGN §7.4 (e)。見た目の測り直しは対象外。Codex は 9ffa539 で収束しており、この修正は見ていない |
| 2026-12-24 06:01 | 5-7 | CI green（0f27789）。G3（Copilot の 3 回目 = 最後。T = 2026-12-23T20:37:16Z）: スレッドは無く、本文の見出しに 1 件（G3-1: 期限切れの行が、書き込みの無いサイトでは `/export/deleted` に出続ける）。修正（8755194）: 一覧の下限を `modified_after` と「現在 − 90 日」の遅いほうに。一覧のテストの固定の日付を相対の日付に変更（夏時間のテストは来年の日付）。PHPUnit 766 件、PHPStan No errors、PHPCS 0 件、Plugin Check 0 件、ミューテーション 23 種を検出、dev サイトの実 HTTP で確認。見た目の測り直しは対象外。Copilot は上限、Codex は G1 で収束（G2・G3 の修正は見ていない） |
| 2026-12-24 06:10 | 8 | CI green（e7b59ac）。修正の push への Copilot の自動レビュー 1 本（6486962254）は新規指摘なし（理由は PR 本文の「未確認」の 2 点）。`docs/DESIGN.md` §7.4 に、一覧が 90 日より前を返さないことを追記（63e052a）。最終報告（`final-report.md`）。判断待ち: 日時の `Z`、90 日の下限、G1-1（同期の途中の公開）。Codex は 9ffa539 までしか見ていない |
