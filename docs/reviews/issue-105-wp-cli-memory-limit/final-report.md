# dev-cycle 最終報告: issue-105-wp-cli-memory-limit

## 開発内容

- タスク: Issue #105。CI の E2E ジョブが wp-env の起動（afterStart の `wp rewrite structure --hard`）で PHP のメモリ不足になり、E2E が 1 件も走らない
- PR: #106 https://github.com/shinobiashi/saai-knowledge/pull/106

### 原因

1. **WP-CLI 3.0.0（2026-12-01）が、ブート後の `memory_limit=-1` をやめた**（wp-cli/wp-cli#6207）。
   - WooCommerce の `WC_CLI_Runner::after_wp_load` は、WordPress を読み込む WP-CLI のコマンドのたびに REST のルート一覧を組み立てる（ピーク約 138MB）。これが 128M を超えた。
   - `plugin` / `theme` だけは、3.0 の既定のコンテキスト `auto` で admin（256M）になる。そのため `rewrite` で初めて落ちた。
2. **（最初の CI で判明）** WP-CLI 3.0 の admin コンテキストは `admin_init` まで走る。
   - WooCommerce は新規インストールのとき、`admin_init` でセットアップ画面へリダイレクトして `exit` する。
   - そのため wp-env の有効化のうち、WooCommerce の直後の有料版だけが exit 0 で飛ばされ、有料版の E2E 9 件が落ちた。

### 承認された計画の要約

- `.wp-env.json` の `config` に `WP_MEMORY_LIMIT: 256M` を足す。
- 理由は `.claude/rules/testing.md` に残す。
- 完了条件は「CI の E2E ジョブが green」。

### 計画外（ユーザー判断でこの PR に含めた）

- afterStart で有料版も有効にし、afterStart のスクリプトの WP-CLI を `--context=cli` で走らせる。
- 手で戻す手順（rules・release-free スキル）にも `--context=cli` を付ける。

### コミット

| sha | メッセージ |
| --- | --- |
| 6ed6acc | ci: raise WP_MEMORY_LIMIT for wp-env so WP-CLI 3 commands fit |
| 7c1b588 | docs: record why wp-env needs WP_MEMORY_LIMIT under WP-CLI 3 |
| 1d929d0 | docs: load the WP-CLI 3 memory note when editing .wp-env.json |
| 4d89814 | docs: record review-loop R1 for #105 |
| 085cba8 | ci: activate the add-on in afterStart and keep WP-CLI out of admin_init |
| d03cccb | docs: note WooCommerce's redirect swallowing WP-CLI 3 admin commands |
| 69bd63e | docs: record the add-on activation fix in the #105 dev-cycle log |

### 設計ドキュメントからの逸脱

なし。`docs/DESIGN.md` の対象外。`.wp-env.json` の変更は計画承認で合意済み。

## review-loop（PR 前）

| ラウンド | 指摘 | 修正 | backlog |
| --- | --- | --- | --- |
| R1（APPROVE） | Critical / High / Medium 0、Low 5、対象外 1 | Low 4（R1-L1〜L4。rules の記述の正確さと `paths`） | 2（R1-L5、R1-X1） |

- 2 つ目の修正（085cba8・d03cccb）は、review-loop の後の CI の red への対応です。dev-cycle の Step 5 の手順で直し、G1 のレビューを受けています。

## Codex / Copilot ゲート

| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
| --- | --- | --- | --- | --- | --- |
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 1（本文のみ） | 0（対応済み。PR 本文を更新） | 0 | 収束 |

### 修正した指摘

なし。

### 修正しなかった指摘（PR 上で未解決のまま残してある）

なし。G1-1 は対応済みで、返信先のスレッドが無い本文のみの指摘。

## 品質ゲート

- CI: https://github.com/shinobiashi/saai-knowledge/actions/runs/49091379928 green（69bd63e。Lint JS・Lint CSS・Build・**E2E 32 passed**）。
  - E2E が CI で走ったのは 2026-11-22 以来で、WP 7.2・安定版の WooCommerce・WP-CLI 3.0.1 の組み合わせでは初めて。
- 品質チェック: green。
  - PHPCS・PHPStan、PHPUnit 666 件、`npm run build`、手元の E2E 32 件、shellcheck
- 手元での再現:
  - WP-CLI 3.0 のメモリの挙動を `--require` のフックで再現した。修正前は OOM、修正後は `wp rewrite structure --hard` が親・子とも 256M で通る（ピーク 138.2MB / 134.0MB）。
  - 有料版を無効にして `_wc_activation_redirect` を置いた tests サイトで、afterStart のスクリプトが有料版を有効にすることを確認した。
- 見た目: 対象外（表示に関わる変更なし）

## 次にできること（人間の判断）

- マージ（GitHub 上で人間が行う）。マージ後は `/post-merge`。
  - main の CI（E2E を含む）が green に戻ることを確認する。
  - backlog の R1-L5 を確認する。リリース前確認（release-free の `prep`）で、`wp plugin check` が WP-CLI 3 の admin コンテキストの 256M で足りるかを見る。足りなければ `.wp-env.json` に `WP_MAX_MEMORY_LIMIT` を足す。
- 手元の wp-env は WP-CLI 2.12.0 のイメージのまま。WP-CLI 3 にそろえるなら、`docker pull wordpress:cli` の後に `npx wp-env start --update`（`.claude/rules/testing.md`）。
- 1.0.4 のリリースは、この PR のマージ後に進められる（MEMORY の予定どおり）。
