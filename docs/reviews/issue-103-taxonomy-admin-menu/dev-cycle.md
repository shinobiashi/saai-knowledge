# dev-cycle 状態: issue-103-taxonomy-admin-menu

- CI: あり
- 記録: docs/reviews/issue-103-taxonomy-admin-menu/
- タスク: Issue #103（無料版）— 管理画面のメニューにカテゴリー（`saai_category`）・タグ（`saai_tag`）の管理画面が出ない不具合を直す。「SAAI Knowledge」の下に「カテゴリー」「タグ」を足し、一覧・編集画面での選択状態を合わせる
- 開始: 2026-12-04
- PR: #104 https://github.com/shinobiashi/saai-knowledge/pull/104
- 現在のステップ: 完了（最終報告: final-report.md）
- モード: `auto-commit`（確認ゲートなし。ラウンド報告のみ）、Codex は `--request-codex`
- Copilot: 依頼 3 回（G1 は PR 作成時の自動レビュー） / 収束（G3 で新規指摘なし）
- Codex: 依頼 1 回 / 収束（G2 で新規指摘なし）

## ログ

| 日時(JST) | ステップ | 内容 |
| --- | --- | --- |
| 2026-12-04 18:40 | 0 | main 542b447 から開始。作業ツリー clean、wp-env は起動済み（10030 / 10031） |
| 2026-12-04 18:50 | 1 | 計画承認。URL の `post_type` は `saai_kb`、位置は用語集の後・RAG Export の前、権限はタクソノミーの `manage_terms`、実装は `Taxonomies`。PHPUnit（新規 `test-taxonomy-admin-menu.php`）と E2E（新規 `taxonomy-admin-menu.spec.js`。管理者・編集者・投稿者）、DESIGN §5、readme 1.0.4 の Changelog |
| 2026-12-13 14:40 | 2 | `resume`（別セッションの実装が未コミットで残っていた。wp-env 再起動、dev の DB を 7.2 に update-db）。計画外の追加を確認: トップレベルメニューの capability を `manage_options` → `edit_posts`（`Settings::MENU_CAPABILITY`）。dev で編集者として確認し、`manage_options` では FAQ / KB / 用語集の一覧がすべて拒否され、変更後は 200・設定は 403。ユーザー判断で**この PR に含める**（DESIGN §5・readme 1.0.4 の記述も含む）。E2E は計画の `taxonomy-admin-menu.spec.js` ではなく `admin-menu.spec.js`（一覧の確認を含むため） |
| 2026-12-13 15:02 | 2 | 品質チェック green: PHPCS（`--no-cache` でも）、PHPStan、PHPUnit 665 件、`npm run build`、`lint:js`、spec の `lint-js`、E2E 31 件（`admin-menu.spec.js` 3 件を含む）。dev（ja）で管理者・編集者のメニューの並び・訳・選択状態（`edit-tags.php` / `term.php`、`post_type=saai_faq` でも）と、編集者の編集画面の「並び順」欄を確認。実装を 4 コミットに分けて commit |
| 2026-12-13 15:29 | 3 | review-loop: R1 は Medium 2 件（R1-1: トップレベルのコールバックで編集者が `edit.php?page=` から設定画面を読み込めた、R1-2: `show_ui` / `show_in_menu` を見ていない）を修正。Low 5 件・対象外 1 件は backlog（R1-L5 の readme の記述は修正）。R2 で APPROVE（ミューテーション 3 件 CAUGHT、dev でも CAUGHT。R2-1 Low はテストの後片付けを `clone` に直した）。ユーザーが AskUserQuestion で commit・push・PR 作成を許可 |
| 2026-12-13 15:29 | 4 | 初回 push（HEAD 2966959、T=2026-12-13T06:29:25Z）、PR #104 作成 |
| 2026-12-13 15:45 | 5 | CI の E2E が wp-env の起動（afterStart）で失敗。WordPress 7.2 で既定のテーマが `ipsum` になり、`bin/wp-env-prune-default-themes.sh` が有効なテーマを削除しようとして止まった（PR のコードとは無関係。何も依頼していない）。ユーザー判断でこの PR に別コミットで修正（残す対象に無いテーマが有効なら先に twentytwentyfive を有効にする）。手元で `probe-ipsum` を有効にして確認 |
| 2026-12-13 15:47 | 7 | G1: Copilot の自動レビュー（2966959）で新規 1 件（G1-1 寄稿者の E2E）→ 修正（cee3439、R1-L5 も解消）。Codex は CI が red で未依頼。auto-commit で push |
| 2026-12-13 16:00 | 5 | G2 の CI（76311b7）も E2E が wp-env の起動で失敗。テーマの段は通り、次の `wp rewrite structure --hard`（dev 側）が PHP のメモリ不足（128MB、`class-wp-rest-server.php:1871`）。再実行（attempt 2）でも同じ。手元では成功。ユーザー判断で別 Issue（#105）にし、CI が red のまま G2 を依頼（`--wait-ci` なし、T=2026-12-13T06:47:38Z） |
| 2026-12-13 16:06 | 7 | G2: Codex は指摘なし（収束）。Copilot は本文のみで 1 件（G2-1、メニューに出さないタクソノミーの画面の選択状態）→ 本体の `edit-tags.php` / `term.php` と同じ挙動なので保留・backlog。修正なし。Copilot は未収束なので記録用コミットの push 後に 3 回目を依頼 |
| 2026-12-13 16:14 | 7 | G3: Copilot（3 回目）は新規指摘なし。本文は既知の CI の失敗（#105）だけ → 収束 |
| 2026-12-13 16:17 | 8 | 手元の E2E 32 件 green。最終報告を書いて完了 |
| 2026-12-13 16:20 | 8 | 最終報告の「次にできること」を直した（#105 はテーマの修正 a3baa96 に依存するので、main から切ったブランチでは直せない）。ログの時刻を、コミット・push・レビューの実際の時刻に合わせて直した |
