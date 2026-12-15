# dev-cycle 最終報告: issue-110-wp-env-stable-woocommerce

## 開発内容

- タスク: Issue #110（1.0.5）— wp-env の WooCommerce が安定版ではなく trunk を取る
- PR: [#117](https://github.com/shinobiashi/saai-knowledge/pull/117)
- 計画の要約: `.wp-env.json` の 4 プラグインを `<slug>.latest-stable.zip#/<slug>.zip` にする。CI の E2E ジョブに版を出すステップを足す。回避策の記述を、URL の形の理由と開発中の版で試す手順に置き換える
- Issue の案との違い: `woocommerce.latest-stable.zip` だけだと、wp-env がディレクトリ名を `woocommerce.latest-stable` にして有料版を有効化できないので、フラグメントを付けた
- 設計ドキュメントからの逸脱: なし

| コミット | メッセージ |
| --- | --- |
| 90950ea | fix: run wp-env on the stable WooCommerce release |
| 4052e92 | docs: explain the stable plugin URLs in .wp-env.json |
| 3fe205f | fix: skip the update check when logging plugin versions in CI |
| 5a873ef・f374a52 | 記録（review-loop R1、PR 番号） |

## review-loop（PR 前）

| ラウンド | 指摘 | 修正 | backlog |
| --- | --- | --- | --- |
| R1 | APPROVE（Low 3、範囲外 Low 1） | Low 3（この差分自身の記述・コマンド） | 範囲外 1（R1-X1（issue-110）） |

## Codex / Copilot ゲート

| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
| --- | --- | --- | --- | --- | --- |
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 0 | 0 | 0 | 収束 |

## 受け入れ条件

| 条件 | 結果 |
| --- | --- |
| `npx wp-env start --update` が安定版の WooCommerce で走る（`release-free.sh latest --env` が OK） | 手元で確認。dev・tests とも WordPress 7.2、WooCommerce 11.3.2 |
| CI の E2E が安定版の WooCommerce で走る | run 49520216330 のログで WooCommerce 11.3.2、有料版も有効 |
| CI の E2E が green | 32 passed |

## 品質ゲート

- CI: f374a52 で PHP・JS とも green。`composer verify` green（PHPUnit 670 件）、手元の E2E 32 passed
- 見た目: 対象外（表示に関わる変更なし）

## 次にできること（人間の判断）

- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`
- 共有スキル（`~/Dev/claude-skills` の `wc-wp-env`・`wp-e2e-playwright`・`wc-block-development`）の `.wp-env.json` の例も版数なしの URL のまま。`woo-marketplace-content` の例は `latest-stable.zip` だけで、ディレクトリ名がずれる形
- 手元の dev サイトの DB は、WooCommerce 11.4.0-beta.2 で更新された状態（`woocommerce_version`）のまま。安定版の DB に戻すには `npx wp-env clean development` が要るが、サイトの内容が消える
