# dev-cycle 最終報告: issue-116-release-trial-script

## 開発内容

- タスク: #116 試しのタグの確認と片付けを `bin/release-trial.sh` にまとめる / PR #122 https://github.com/shinobiashi/saai-knowledge/pull/122
- 計画の要約: `bin/release-trial.sh` に `plan <free|woo> <Issue 番号>`・`check <タグ> [--expect-failure]`・`clean <タグ>` を作る。どれもコマンドを表示するだけで、タグの push・削除は承認を取ってから手で実行する。gh・git・curl の偽物で確かめるテスト `bin/release-trial-test.sh` を手元だけで走らせる（`.github/workflows/` は変えない）。`.claude/rules/build-packaging.md` の試しのタグの項を、スクリプトの使い方に置き換える。`plan woo` は本番のタグがあれば止まるだけ。CLAUDE.md には足さない
- コミット:

| sha | メッセージ |
| --- | --- |
| 4e7f0f0 | chore: add bin/release-trial.sh for trial release tags |
| f5fcdc4 | docs: use bin/release-trial.sh for trial release tags |
| 1584248 | fix: stop release-trial.sh on unreadable answers and missing trial tags |
| 1f41513 | docs: record review-loop round 1 |
| 80fb371 | test: cover check stopping on unreadable answers |
| 874d4a8 | docs: record review-loop round 2 |
| 3b7731b | fix: refuse add-on trial clean-ups that cannot be told from a release |
| b09a394 | docs: record dev-cycle gate round 1 |
| 1cff372 | fix: stop plan woo without a fresh origin/main and refuse odd tag names |
| 4d94a4a | docs: record dev-cycle gate round 2 |
| 58671aa | fix: take the add-on ZIP's SHA-256 with sha256sum where there is one |
| e7ec719 | docs: record dev-cycle gate round 3 |

- 設計ドキュメントからの逸脱: なし（リリースの道具だけ）。Issue との違いは 2 つ: 失敗用のタグを `woo-v0.0.0` にした（#100 は `woo-v9.9.9`）、`clean` が受け付ける無料版のタグを `v0.0.0-issue<N>` だけに絞った

## review-loop（PR 前）

| ラウンド | 指摘 | 修正 | backlog |
| --- | --- | --- | --- |
| R1 | Medium 4（R1-1〜R1-4）、Low 11 | Medium 4（1584248）。R1-L6 は R1-1 の修正で解消 | Low 10 |
| R2 | 新規 Medium 1・Low 3（R2-1〜R2-4） | R2-1・R2-2（80fb371） | Low 2（R2-3・R2-4） |

R2 で APPROVE。変異は R2 で 19 件すべて CAUGHT。

## Codex / Copilot ゲート

| ラウンド | bot | 新規指摘 | 修正 | 保留 | 状態 |
| --- | --- | --- | --- | --- | --- |
| G1 | Codex | 0 | 0 | 0 | 収束 |
| G1 | Copilot | 4（スレッド 1・本文 3） | 3 | 1 | 未収束 |
| G2 | Copilot | 2（本文のみ） | 2 | 0 | 未収束 |
| G3 | Copilot | 3（本文のみ） | 1 | 2 | 上限（3 回目でも新規指摘あり） |

G2・G3 の Copilot の本文は、どれも 1 行の要約だけで「No open issues」だった。何を指しているかは、コードを読んで特定した。

### 修正した指摘

| ID | bot | 重大度 | 内容 | コミット | スレッド |
| --- | --- | --- | --- | --- | --- |
| G1-1 | Copilot | Low（この PR の記述の誤り） | build-packaging.md の「draft だけ残っても同じ手順で片付く」が有料版では成り立たない | 3b7731b | https://github.com/shinobiashi/saai-knowledge/pull/122#discussion_r4998105041 |
| G1-2 | Copilot（本文） | Medium | ローカルのタグだけを根拠に、有料版の Release を消すコマンドを出しうる（R1-L2） | 3b7731b | 本文のみ |
| G1-3 | Copilot（本文） | Medium | `plan woo` が main 上の HEAD に本番の名前のタグのコマンドを出す（R1-L5） | 3b7731b | 本文のみ |
| G2-1 | Copilot（本文） | Low（新しいコードで 1 行） | `check` のタグが、確かめずに表示のコマンドに入る | 1cff372 | 本文のみ |
| G2-2 | Copilot（本文） | Medium | `plan woo` が、origin/main の取得失敗と merge-base のエラーで G1-3 のガードを素通りする | 1cff372 | 本文のみ |
| G3-1 | Copilot（本文） | Medium | 有料版の ZIP の SHA-256 を `shasum` だけで取る（`sha256sum` しか無い環境で誤って FAIL） | 58671aa | 本文のみ |

### 修正しなかった指摘（PR 上で未解決のまま残してある）

スレッドの付いた保留は無い（G1-1 のスレッドは修正して Resolve 済み）。保留はどれもレビュー本文の指摘で、理由はラウンドのまとめのコメントに書いた。

| ID | bot | 重大度 | 理由 | スレッド |
| --- | --- | --- | --- | --- |
| G1-4 | Copilot（本文） | Low | 権限の無いトークンでは draft が見えず、`clean` が残りに気づかない。見落とすのは公開されない draft だけで、試しのタグを push した人は権限を持つ。backlog R1-L9（issue-116） | 本文のみ |
| G3-2 | Copilot（本文） | 誤検知 | 公開された有料版の Release に draft に戻すコマンドを出すのは設計どおり（有料版の Release は本番でも draft で保管する） | 本文のみ |
| G3-3 | Copilot（本文） | Low | 実際の gh での確認が読み取りだけ。タグの push から片付けまでは #115 の試しで確かめる | 本文のみ |

## 品質ゲート

- CI: green。最後の修正 58671aa は PHP Quality https://github.com/shinobiashi/saai-knowledge/actions/runs/50763540571 ・JS Quality https://github.com/shinobiashi/saai-knowledge/actions/runs/50763540553 、G3 の記録 e7ec719 は PHP Quality https://github.com/shinobiashi/saai-knowledge/actions/runs/50763692560 ・JS Quality https://github.com/shinobiashi/saai-knowledge/actions/runs/50763692535 。初回の run 50750243044 は PHPUnit の準備で `develop.svn.wordpress.org` が 504 を返して落ち、落ちたジョブの再実行で green（コードとは無関係）
- 品質チェック: `/bin/bash bin/release-trial-test.sh` 76 件 pass（`/bin/bash` 3.2 と bash 5.3）、`shellcheck bin/release-trial.sh bin/release-trial-test.sh` 警告なし。このテストは CI では走らない（計画どおり）
- 実際の GitHub に対する読み取りだけの確認（タグは push していない）: `clean v1.0.4`・`clean v1.0.5` は exit 2 で断る、`clean v0.0.0-issue108` は DONE、`check v1.0.5` は DONE、`plan free 116`・`plan woo 116` は期待どおりのコマンドを表示
- 見た目: 対象外（表示に関わらない）

## 次にできること（人間の判断）

- マージ（GitHub 上で人間が行う）→ マージ後は `/post-merge`
- 最初の実際の利用は #115 の試しのタグ。そこで `plan`・`check`・`clean` を本物のタグで通し、G3-3 を確かめる
- 保留分・backlog（issue-116 の Low）の扱い: `/dev-cycle fix <ID>` か、別の Issue にまとめる
- Codex は収束、Copilot は上限で終えた（どちらも「未確認」ではないので、後日の再確認は必須ではない）
- Copilot は依頼しなくても push ごとにレビューするようになっている（1cff372 へのレビューは依頼の前に届いた）。e7ec719 とこの記録のコミットにも届くことがあるので、気になるなら後で `/fix-copilot-review 122` で見る（依頼回数には数えない）
