# dev-cycle 最終報告: issue-50-export-download-paging

## 開発内容

- タスク: Issue #50（無料版 1.1.0）— RAG エクスポートの管理画面ダウンロードのメモリを頭打ちにする
- PR: #130 <https://github.com/shinobiashi/saai-knowledge/pull/130>
- 計画の要約: 200 件ずつ `(post_modified_gmt, ID)` の位置で辿ってレコードを作り、`php://temp` に溜め、全件できてから送る（JSONL・CSV とも）。途中の失敗は今までどおり 500
- 結果（約 21KB の KB 記事、ピークの増分）: 2000 件で 206.8MB → 22.9MB。500 件でも 22.9MB。ファイルの中身は main と一致

| コミット | メッセージ |
| --- | --- |
| f0b00cb | fix: bound the memory of the RAG export download |
| 29dadad | docs: record the RAG export download paging |
| 20625f0 | fix: page the export download without trusting the total |
| 70e97a6 | docs: record the review of the export download paging |
| 6ad194d | fix: keep PHP's own compression of the export download |
| f94daf6 | docs: record dev-cycle gate round 1 |
| 055813c | docs: record dev-cycle gate round 2 |

- 設計ドキュメントからの逸脱: なし（`docs/DESIGN.md` §7.4 に書き足した）
- Issue の文面との違い: 都度フラッシュせず、全件できてから送る（計画時のユーザー判断）。`paged` ではなく位置で辿る
- 計画に無かった変更: `/export` の最初のページも、続きの有無を総数ではなく 1 件余分に読んで決める（R1-1。通常の応答は変わらない）。`Heading_Anchors::forget()` を追加

## review-loop（PR 前）

| ラウンド | 指摘 | 修正 | backlog |
| --- | --- | --- | --- |
| R1 | Medium 4 件（うち 3 件はこの差分の退行） | 4 | 0 |
| R2 | Low 1 件 → APPROVE | 1 | 0 |

R2 の後、push の前に、`zlib.output_compression` の圧縮が外れる退行を見つけて直した（6ad194d）。

## Codex / Copilot ゲート

| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
| --- | --- | --- | --- | --- | --- |
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 1 | 0 | 1 | 未収束 |
| G2 | Copilot | 1 | 0 | 1 | 未収束 |
| G3 | Copilot | 1 | 0 | 1 | 上限 |

### 修正した指摘

なし

### 修正しなかった指摘

| ID | bot | 重大度 | 理由 | スレッド |
| --- | --- | --- | --- | --- |
| G1-1 | Copilot | 誤検知 | 並びを `post_modified_gmt, ID` に固定しているので、重複した行は必ず隣り合い、`[A, B, A]` にならない（実測） | [解決済み（Copilot）](https://github.com/shinobiashi/saai-knowledge/pull/130#discussion_r5045580074) |
| G2-1 | Copilot | Low | 無料版の `languages/` は配布されず、読み込まれもしない。翻訳は translate.wordpress.org から配られる | [解決済み（Copilot）](https://github.com/shinobiashi/saai-knowledge/pull/130#discussion_r5045786312) |
| G3-1 | Copilot | 誤検知 | 未読の投稿は必ずカーソルの後ろにあり、更新で付く現在時刻はカーソルの時刻より前にならない（モデルで 30 万回確認）。更新日時が未来の投稿だけが例外 | [解決済み（Copilot）](https://github.com/shinobiashi/saai-knowledge/pull/130#discussion_r5045877450) |

## 品質ゲート

- CI: 055813c で green（[PHP Quality](https://github.com/shinobiashi/saai-knowledge/actions/runs/51578829520)・[JS Quality](https://github.com/shinobiashi/saai-knowledge/actions/runs/51578829595)）
- 品質チェック（6ad194d の内容。以後は記録だけ）: PHPCS 0 件、PHPStan エラーなし、PHPUnit 831 件、E2E 32 件、配布 ZIP の Plugin Check はエラー・警告 0
- 実 HTTP（wp-env、2000 件）: 本文が main のコードの出力と一致（20625f0）。圧縮・出力バッファの 4 条件でも本文は同じで、ピークは約 32MB（6ad194d の内容）
- 見た目: 対象外（画面の表示と文言は変えていない）
- マージ後の確認（2026-12-25、f004909。使い捨てのコンテナで WordPress 7.2・PHP 8.3、約 21KB の KB 記事 2000 件、実 HTTP）
  - 永続オブジェクトキャッシュ（Redis Object Cache 3.1.2・Predis）: JSONL・CSV とも、ドロップインなしの出力と一致。ピークは 26〜29MB で、件数が増えても変わらない。Redis のほかのキーは消えず、直前の更新・ゴミ箱・カテゴリーの変更も反映された。REST `/export` のカーソルでの全件取得も一致
  - `flush_runtime` に対応しないドロップイン（上のドロップインから対応の宣言を外したもの。配布版の Memcached 4.0.0 も宣言していない）: JSONL だけ測り、出力は一致。メモリは 200 件ごとに約 5MB 増え、2000 件でピーク 73MB（DESIGN.md §7.4 に書いた制約のとおり）
  - 一時ディレクトリ（1MB・4MB の tmpfs で満杯、書き込み権限なし）: JSONL・CSV とも 500 とエラー文だけで、ファイルは出ず、一時ファイルも残らない。例外は、権限が無く、かつ `display_errors` が有効なとき。PHP の警告が先に出るので、エラー画面のステータスが 200 になる（ファイルは出ない）

## 次にできること（人間の判断）

- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`
- 保留分を直す場合: `/dev-cycle fix G3-1`
- 無料版の `languages/` を残すかどうか: backlog の R1-X2（issue-61）・G2-1（issue-50）
