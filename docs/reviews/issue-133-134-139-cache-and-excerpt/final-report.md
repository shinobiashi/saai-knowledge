# dev-cycle 最終報告: issue-133-134-139-cache-and-excerpt

## 開発内容

- タスク: Issue #133・#134・#139（無料版 1.1.1）
- PR: #141 <https://github.com/shinobiashi/saai-knowledge/pull/141>
- 計画の要約: 同期パターンを含む投稿の Markdown はキャッシュしない。llms.txt・用語集の索引・KB サイドバーのキャッシュは言語ごとに分け、全言語をまとめて無効にする（`Locale_Cache`）。検索の抜粋は、その投稿を現在の投稿にして作る（`Post_Context`）

| コミット | メッセージ |
| --- | --- |
| b3e5bdd | chore: bump SAAI Knowledge to 1.1.1 |
| 0780d76 | fix: render Markdown with synced patterns uncached |
| 2188ef0 | fix: keep cached lists separate for each language |
| 57e607e | fix: set the current post while building search excerpts |
| 4a0c8ab | docs: record the per-locale cache and the search excerpt context |
| 3410e81 | fix: don't cache lists built for editor previews |
| 23efbb1 | docs: record the review of the cache and excerpt fixes |
| 552578d | docs: record dev-cycle gate round 1 |

- 設計ドキュメントからの逸脱: なし（`docs/DESIGN.md` §4.4・§7.2・§7.3 に書き足した）

### 計画に無かった変更（確認してほしい点）

3410e81 は、差分の前からあった不具合の修正で、計画には無かった。エディターのプレビューで作った全言語の一覧が公開側に出る（Polylang で再現）。#134 と同じ症状で、直さないと Changelog の記述と食い違うため、この PR に入れた。代償として、REST と管理画面（`admin-ajax.php` を含む）では一覧を毎回作り直す（R2-L2）。独立したコミットなので、単独で取り消せる。

## review-loop（PR 前）

| ラウンド | 指摘 | 修正 | backlog |
| --- | --- | --- | --- |
| R1 | Medium 1 件・Low 2 件・誤検知 1 件 | 1 | 1 |
| R2 | Low 2 件 → APPROVE | 0 | 2 |

## Codex / Copilot ゲート

| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
| --- | --- | --- | --- | --- | --- |
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 1 | 0 | 1 | 未収束 |
| G2 | Copilot | 0 | 0 | 0 | 収束 |

### 修正した指摘

なし。

### 修正しなかった指摘

| ID | bot | 重大度 | 理由 | スレッド |
| --- | --- | --- | --- | --- |
| G1-1 | Copilot | 誤検知 | `the_post` は、コアの `setup_postdata()` 自身が発火する。足すと二重になる | <https://github.com/shinobiashi/saai-knowledge/pull/141#discussion_r5057434475> |

## 品質ゲート

- 品質チェック（3410e81。以後のコミットはドキュメントだけ）: PHPCS・PHPStan・PHPUnit 855 件・E2E 32 件・ビルドが green
- CI: 552578d で green
- 単一言語のサイトの応答（検索 REST・llms.txt・Markdown・`/kb/`・`/glossary/`）は main と一致
- Polylang の実 HTTP（552578d）: エディターのプレビューの後の公開側、言語ごとの一覧、変更の反映
- 見た目（wp-visual-diff）: 対象外（単一言語の HTML・CSS・文言は変えていない）
- 未確認: WPML、実際の会員制プラグイン、永続オブジェクトキャッシュ

## 次にできること（人間の判断）

- 日本語版の llms.txt の URL（R0-X2）: Polylang で言語を URL のディレクトリで分けると、`/ja/kb/llms.txt` は 404 のまま（1.0.0 から）。日本語の一覧は `/?saai_llms_index=1&lang=ja` でだけ開ける。Issue にして直すか、Changelog の文を狭めるか
- backlog の起票: `/backlog-issue`（この PR の分は R0-X1・R0-X2・R1-L1・R2-L1・R2-L2。すべて Low）
- マージ → `/post-merge` → 1.1.1 のリリース準備（`release-free` の `prep`）
