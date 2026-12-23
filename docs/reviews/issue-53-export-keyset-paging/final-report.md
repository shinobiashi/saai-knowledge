# dev-cycle 最終報告: issue-53-export-keyset-paging
## 開発内容
- タスク: Issue #53 / PR #128 https://github.com/shinobiashi/saai-knowledge/pull/128
- RAG エクスポートの REST に `cursor` / `next_cursor` を追加し、同期中の更新で未取得の投稿が飛ばされないようにした。無料版を 1.1.0 に bump
- 計画から変えた点: 次回の起点は、`Date` ヘッダーではなく「開始時刻から数分引いた時刻」（ユーザー判断）
- 計画に無かった修正: `Origin` 付き JSONL の CORS ヘッダー、DB エラー時の 500（どちらも以前からの不具合）
- 設計ドキュメントからの逸脱: なし（DESIGN.md §7.4 を更新）

- 5b7ab88 feat: add cursor paging to the RAG export endpoint
- 7335458 chore: bump SAAI Knowledge to 1.1.0
- 5be3a43 fix: serve the JSONL export after core's CORS headers
- cba0175 fix: keep a cursor sync complete when plugins or the database interfere
- 158f72c refactor: drop a redundant duplicate check and record the review
- cae9556 fix: make the export query's order and size final on every page
- bed340d docs: record dev-cycle gate round 1
- 3272ab9 test: cover a failed count query and an emptied first page
- 46dec9e docs: record dev-cycle gate round 2
- 2be6910 fix: keep the export query's filters on

## review-loop（PR 前）
| ラウンド | 指摘 | 修正 | backlog |
|---|---|---|---|
| R1 | 11（High 2・Medium 4・Low 5） | 8 | 3 |
| R2 | 2（Low） | 1 | 1 |

## Codex / Copilot ゲート
| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
|---|---|---|---|---|---|
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 5 | 4 | 1 | 未収束 |
| G2 | Copilot | 3 | 2（テスト・文書のみ） | 1 | 未収束 |
| G3 | Copilot | 1 | 1 | 0 | 上限 |

### 修正した指摘
| ID | 重大度 | 内容 | コミット | スレッド |
|---|---|---|---|---|
| G1-1 | Medium | 最初のページにも `per_page` を強制 | cae9556 | https://github.com/shinobiashi/saai-knowledge/pull/128#discussion_r5027554683 |
| G1-2 | Medium | `split_the_query` を最後の優先度で無効化 | cae9556 | https://github.com/shinobiashi/saai-knowledge/pull/128#discussion_r5027554704 |
| G1-3 | Medium | `posts_pre_query` の短絡を受け付けない | cae9556 | https://github.com/shinobiashi/saai-knowledge/pull/128#discussion_r5027554732 |
| G1-5 | Low | 句を決める最後のフックへ移す | cae9556 | https://github.com/shinobiashi/saai-knowledge/pull/128#discussion_r5027583125 |
| G2-2 | 誤検知 | 最初のページが空にされる場合のテストを追加 | 3272ab9 | https://github.com/shinobiashi/saai-knowledge/pull/128#discussion_r5027900053 |
| G2-3 | Low | SQL 全体の書き換えは非対応と明記 | 3272ab9 | https://github.com/shinobiashi/saai-knowledge/pull/128#discussion_r5027944422 |
| G3-1 | Medium | `suppress_filters` を戻す | 2be6910 | https://github.com/shinobiashi/saai-knowledge/pull/128#discussion_r5028019754 |

### 修正しなかった指摘（理由を返信済み）
| ID | 理由 | スレッド |
|---|---|---|
| G1-4 | 誤検知。検証はサニタイズより先に走り、HTTP でも 400 | https://github.com/shinobiashi/saai-knowledge/pull/128#discussion_r5027554760 |
| G2-1 | 誤検知。件数クエリの失敗は今のコードで 500（テストを追加） | https://github.com/shinobiashi/saai-knowledge/pull/128#discussion_r5027899998 |

## 品質ゲート
- PHPCS / PHPStan / ビルド: エラーなし、PHPUnit 703 件 green（2be6910）
- E2E: ローカルで 32 件 green（158f72c）。以後の変更はエクスポートのクエリだけで、CI でも実行している
- 見た目: 管理画面を 1280 / 390px で変更前後に撮影し、差は案内の 1 文だけ（7335458。以後、画面の出力に変更なし）
- 未確認: 永続オブジェクトキャッシュのある環境と、実在の並び替え・検索プラグインとの組み合わせ（同じフックを使うテストで代用）

## 次にできること（人間の判断）
- マージ → `/post-merge`
- 予約投稿が増分同期から漏れうる件（backlog Plan-X1）を #52 と一緒に扱うか
