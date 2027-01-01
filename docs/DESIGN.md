# SAAI Knowledge — 基礎設計書

作成日: 2026-07-05 / ステータス: v1.0（2026-07-05 最新API ファクトチェック反映済み）

詳細設計: [自動リンクエンジン](DESIGN-AUTOLINK.md) / [公開フックAPI契約](DESIGN-HOOKS-API.md) / 開発計画: [DEVELOPMENT-PLAN.md](DEVELOPMENT-PLAN.md)

## 1. プロダクト概要

| 項目 | 内容 |
| --- | --- |
| 無料版 | **SAAI Knowledge**（slug: `saai-knowledge`）— WordPress.org で配布 |
| 有料版 | **SAAI Knowledge for WooCommerce**（slug: `saai-knowledge-for-woocommerce`）— WooCommerce.com Marketplace で販売 |
| 提供機能（無料） | FAQ / Knowledge Base / 用語集（Glossary）の3コンテンツタイプ、KB 2カラムレイアウト、用語自動リンク＋ツールチップ、ライブ検索 |
| 提供機能（有料） | FAQ・KB記事・用語を WooCommerce の商品／商品カテゴリーに紐づけ、商品ページへ表示 |
| エディター | Gutenberg（ブロックエディター）専用。`show_in_rest => true` |
| 動作要件 | WordPress 6.9+（有料版は 7.1+。§6.3）/ PHP 8.2+ / （有料版）WooCommerce L-2 ポリシー準拠（最新版と直近2メジャー） |
| テーマ対応 | ブロックテーマ・クラシックテーマ両対応 |
| 販売・更新 | 有料版のライセンス認証・アップデート配信は WooCommerce.com Marketplace に委譲（自前ライセンスサーバーなし） |

### 設計原則

1. **無料版は単体で完結** — WordPress.org ガイドライン準拠（機能制限による釣り禁止）。有料版は「WooCommerce 連携」という独立した価値を追加するアドオン。
2. **アドオンは基盤のフックのみに依存** — 無料版が公開する actions/filters/サービス経由で拡張し、内部実装に触れない。
3. **セキュリティファースト** — sanitize on input / escape on output、nonce + capability の二重チェック、`$wpdb->prepare()`。
4. **フロントは Interactivity API** — アコーディオン・ツリー開閉・ライブ検索・スクロールスパイを `@wordpress/interactivity` で統一（WP 6.9+ 前提なので全面採用）。

---

## 2. プラグイン構成（2プラグイン体制）

```text
saai-knowledge/                     ← 無料版（WordPress.org）
saai-knowledge-for-woocommerce/     ← 有料版アドオン（WooCommerce.com）
```

- 有料版は起動時に無料版の存在・バージョンをチェックし、未インストールなら管理画面に通知を出して機能を停止（fatal にしない）。
- 有料版は WooCommerce 未有効時も同様に安全に停止。HPOS・Cart/Checkout Blocks 対応を `FeaturesUtil::declare_compatibility()` で宣言。

### リポジトリ構成（モノレポ）

```text
saai-knowledge/                  (リポジトリルート = 現ディレクトリ)
├── docs/                        設計・仕様ドキュメント
├── plugins/
│   ├── saai-knowledge/
│   └── saai-knowledge-for-woocommerce/
├── .wp-env.json                 ローカル開発環境（両プラグイン + WooCommerce をマウント)
├── composer.json                PHPCS / PHPStan / PHPUnit（ルートで共有）
├── package.json                 @wordpress/scripts（workspaces で各プラグインをビルド）
└── .github/workflows/           CI（lint / test / build / deploy）
```

配布時は各プラグインディレクトリを個別に ZIP 化。WordPress.org へは無料版のみ SVN デプロイ。

---

## 3. データモデル

プレフィックスは `saai_`（フック・オプション・メタすべて統一）。

### 3.1 カスタム投稿タイプ

| Post Type | 用途 | 主な設定 |
| --- | --- | --- |
| `saai_faq` | FAQ（1投稿 = 1つのQ&A。タイトル=質問、本文=回答） | `public: true`, `has_archive: true`, `hierarchical: false`, `supports: title, editor, excerpt, revisions, custom-fields`, `show_in_rest: true`, `menu_icon: dashicons-editor-help` |
| `saai_kb` | Knowledge Base 記事 | 同上 + `page-attributes`（`menu_order` でサイドバー内の並び順を制御） |
| `saai_glossary` | 用語（タイトル=用語、本文=定義） | `public: true`, `has_archive: true`, `hierarchical: false`, `supports: title, editor, excerpt, revisions, custom-fields`, `show_in_rest: true` |

### 3.2 タクソノミー

| Taxonomy | 対象 | 設定 |
| --- | --- | --- |
| `saai_category` | `saai_faq` + `saai_kb` **共通** | `hierarchical: true`, `show_in_rest: true`, `show_admin_column: true` |
| `saai_tag` | `saai_faq` + `saai_kb`（任意付加） | `hierarchical: false`。v1では登録のみ・UI最小限 |

- **KB サイドバーのツリー = `saai_category` の階層そのもの**。ターム＝セクション、記事は所属タームの下に `menu_order` 順で並ぶ。
- タームメタ `saai_order`（ターム自体の表示順）、`saai_icon`（任意）を持つ。
- 用語集はタクソノミーを使わず、**読みがな（`saai_reading`）による五十音／A–Z 索引**でグルーピング。

### 3.3 ポストメタ

| メタキー | 対象 | 用途 |
| --- | --- | --- |
| `saai_reading` | glossary | 読みがな（日本語の五十音索引・ソート用）。空なら `remove_accents(title)` でフォールバック |
| `saai_synonyms` | glossary | 別表記・略語（自動リンクのマッチ対象。改行区切り） |
| `saai_no_autolink` | 全CPT + page/post | この投稿内では自動リンクを無効化するフラグ |
| `saai_linked_products` | faq / kb / glossary（**有料版**） | 紐づけ商品ID（1商品 = 1メタ行で複数保存 → `meta_query` を高速に） |
| `saai_linked_product_cats` | 同上（**有料版**） | 紐づけ商品カテゴリー term_id（同上） |

有料版の紐づけをコンテンツ側メタに持たせる理由: 「この商品に紐づく FAQ」は `WP_Query` の meta_query 一発で取得でき、商品側のデータ（HPOS等）に依存しない。商品編集画面には逆引きUI（後述）を提供する。

### 3.4 オプション

`saai_knowledge_settings`（単一オプション、配列、autoload: yes / 小さく保つ）:
スラッグ設定（kb/faq/glossary ベース）、自動リンク対象 post type・1記事あたり最大リンク数・同一用語は初出のみ、KBハブページID、アーカイブ表示件数、構造化データ on/off、アンインストール時のデータ削除 on/off。

RAG エクスポートの変更履歴（§3.6・§7.4）は、設定とは別に 2 つのオプションを持つ（1.1.0）。

| オプション | autoload | 内容 |
| --- | --- | --- |
| `saai_export_log_schema` | yes | 入っているテーブルのスキーマ版数。作成に失敗している間は `retry:<次に試す時刻>` |
| `saai_export_log_since` | yes | 履歴がこの日時（UTC）以降は完全。無い間は履歴が止まっている（§3.6）。テーブルを作ったとき、プラグインを有効化したとき、記録できなかった変更があった後に、現在時刻にする |

### 3.5 URL 設計（スラッグは設定で変更可）

```text
/kb/                        KBハブ（アーカイブ: 検索バー + カテゴリータイル）
/kb/{article-slug}/         KB記事（2カラム）
/knowledge-category/{term}/ カテゴリーアーカイブ（2カラム・記事一覧）
/faq/                       FAQアーカイブ（カテゴリー別アコーディオン）
/glossary/                  用語集索引（五十音 / A–Z タブ）
/glossary/{term-slug}/      用語個別ページ
```

CPT 登録変更時のみ `flush_rewrite_rules()`（有効化時 + スラッグ設定変更時に deferred flush）。

### 3.6 専用テーブル

`{$wpdb->prefix}saai_export_log`（1.1.0、Issue #52）。RAG エクスポート（§7.4）の対象から外れた投稿と、対象に入った投稿を、1 投稿 1 行で持つ。このプラグインの専用テーブルはこれだけ。

| 列 | 型 | 内容 |
| --- | --- | --- |
| `post_id` | `bigint(20) unsigned`、主キー | 投稿 ID。1 投稿 1 行で、最後の出入りだけを持つ |
| `post_type` | `varchar(20)` | 投稿タイプ（外れたときは、外れる前のもの）。完全削除の後は投稿から引けないので、`types` の絞り込みにこの列を使う |
| `event` | `varchar(10)` | `removed`（対象から外れた）/ `published`（対象に入った） |
| `changed_gmt` | `datetime` | その出入りの日時（UTC） |

- 索引は `KEY event_changed (event, changed_gmt, post_id)`。削除の一覧、`modified_after` の「その時刻以降に対象に入った投稿」、カーソルの同期の末尾（§7.4 の「同期の途中で対象に入った投稿」）が、この順で読む。
- フック（`post_updated`・`transition_post_status`・`deleted_post`）は、出入りがあったことと、外れる前の投稿タイプを伝える。行に書く向き（`removed` / `published`）は、**書き込む時点で保存されている投稿**を投稿テーブルから読んで決める（`Export_Log::record()`。投稿が無ければ `removed`）。フックは自分の書き込みより後に走るので、その間に別のリクエストが同じ投稿を変えていると、遅れて届いた古い出入りが新しい行を上書きする（公開中の投稿が削除の一覧に出る、撤回した投稿が一覧に出ない。PR #129 の Copilot の指摘）。`get_post()` は使わない（オブジェクトキャッシュには、そのプロセス自身の書き込み後の写しが入っている）。読み取りに失敗したら、フックの向きのまま書く（出入りは記録されるので、履歴は止めない）。行の日時を比べて古いほうを捨てる方式にしないのは、日時がフックの実行時刻で、遅れて届いた古い出入りのほうが新しくなるため。履歴が動いているかの確認（`is_ready()`）と書き込みの間に、別のリクエストが履歴を止めてやり直しても、行は書き込む時点の投稿の状態の写しなので、新しい履歴に書かれる行は正しい（出来事の再生ではない。利用側は `id` で上書き・削除するだけで、新しい開始日時より前の出入りはフル同期が運ぶ。世代を条件にした書き込みにはしない。PR #129 の Copilot の指摘 A3-1）。
- 投稿メタやオプションに持たせない理由: 完全削除された投稿にはメタが残らない。オプションの配列にすると、一括でゴミ箱へ移すときに 1 件ごとに配列全体を書き直す。
- 作るのは `init`（`saai_export_log_schema` が合わないか、`saai_export_log_since` が無いときに `dbDelta()`。止まった履歴の再開もこの経路）と有効化のとき。WordPress.org の自動更新は有効化フックを通らないので、`init` の経路が要る。作成に失敗したら 1 時間おきに試す。
- 履歴が動いているのは、スキーマ版数が合い、かつ `saai_export_log_since` があるときだけ（`Export_Log::is_ready()`。どちらも autoload なのでクエリは増えない）。動いていない間は何も書かず、`/export` は履歴を使わずに動き、`/export/deleted` は 500 を返す。オプションは残ったままテーブルだけが無い（テーブルを移さなかったサイト移行）ときは、最初に失敗したクエリが `saai_export_log_since` を消し（読み取りの失敗では、テーブルが無いことを確かめてから）、次のリクエストがテーブルを作って履歴をやり直す。
- **記録できなかった変更があったら、`saai_export_log_since` を消して履歴を止める**（`Export_Log::stop()`）。行の書き込みに失敗したときと、履歴が動いていない間（作成の再試行を待つ 1 時間、止まった後の同じプロセスの残り）にエクスポートの対象が出入りしたとき。次のリクエストのインストールが、行を空にして現在時刻からやり直す（`complete_since` が進み、利用側はフル同期する）。開始日時を残したまま再開すると、記録の無い時間が「完全」な履歴の中に入ってしまう（Issue #52 の R1-1）。消すのは DB の値で、自分のプロセスが見ているオプションのキャッシュでは判断しない（止まっている間に始まったプロセスは、別のリクエストがやり直した後も記録しないので、新しい開始日時も消す）。作成の失敗そのものでは止めない（再試行までに出入りが無ければ、履歴は完全なまま）。読み取りの失敗でも、テーブルが残っている限り履歴は変えない。
- 履歴をやり直すとき（有効化・`saai_export_log_since` が無い・テーブルを作り直した）は、行もすべて消す。有効化のときと、テーブルが無いときは、テーブルに触る前に `saai_export_log_since` を消す（テーブルを読めずに終わっても、テーブルを作った直後にリクエストが途切れても、次のリクエストが続きをやる。開始日時を残すと、次のインストールが「テーブルはある・開始日時もある」と見て、行の無い期間を含んだまま履歴を再開する。PR #129 の Copilot の指摘 A2-1）。消すクエリ自体が失敗しても（`delete_option()` は「無い」と区別しない）、行を消す前にもう一度消し、最後に現在時刻で上書きする。消すクエリが 2 回とも失敗し、その後の処理も途切れた（行を消せなかった、テーブルを作った直後に途切れた）ときだけ、古い開始日時が残る（既知の制約）。記録の無い間に再び公開された投稿には `removed` の行が残っていて、そのままだと公開中の投稿を削除の一覧に出し続ける。やり直す前の行が要る利用側（`modified_after` が新しい `complete_since` より前）は、どのみちフル同期する。行を消せなかったら、`saai_export_log_since` を消したまま次のインストールでやり直す（それまで `/export/deleted` は 500）。
- 90 日より前の行は、行を書くときに消す（1 リクエストに 1 回。常駐プロセスでは 1 時間に 1 回。WP-Cron は使わない）。読むときも、90 日より前の行は返さない（`/export/deleted` の下限は、`modified_after` と「現在 − 90 日」の遅いほう）。公開も撤回も無いサイトでは行が書かれず、期限切れの行が消されないまま、認証なしのルートに出続けるため（PR #129 の Copilot の指摘）。
- 「アンインストール時のデータ削除」が有効なら、`uninstall.php` がテーブルを DROP し、2 つのオプションを消す。

---

## 4. フロントエンド設計

### 4.1 KB 2カラムレイアウト（developer.woocommerce.com/docs 型）

```text
┌────────────┬──────────────────────────┬────────────┐
│ 左サイドバー   │  記事本文                    │ 右: ページ内目次 │
│ (カテゴリツリー) │  パンくず / タイトル / 本文      │ (見出しから生成) │
│ 検索ボックス   │                           │ スクロールスパイ │
└────────────┴──────────────────────────┴────────────┘
       ← モバイルでは左右ともドロワー / アコーディオンに折りたたみ
```

- **左サイドバー**: `saai_category` ツリー + 各タームの記事リンク。現在記事の祖先タームを自動展開。Interactivity API で開閉。
- **右目次**: サーバーサイドで `parse_blocks()` して `core/heading`（h2/h3）を抽出、無IDの見出しにはアンカーを付与してレンダリング。スクロールスパイで現在位置をハイライト。※TOCブロックはWPコアに存在しない（Gutenberg experimentalのまま）ため自前実装で確定。
- **ブロックテーマ**: `register_block_template( 'saai-knowledge//single-saai_kb', [...] )`（WP 6.7+ API・現行仕様確認済み）でプラグインからブロックテンプレートを登録。ユーザーはサイトエディターで上書き可能（DB保存で保持）。テーマが同名テンプレートを持つ場合はテーマ優先になる点に注意。
- **クラシックテーマ**: `template_include` でプラグイン同梱の PHP テンプレート（`do_blocks()` でブロックを描画）にフォールバック。テーマに `saai-knowledge/single-saai_kb.php` があればそちらを優先。

### 4.2 提供ブロック（無料版）

| ブロック | 内容 |
| --- | --- |
| `saai-knowledge/kb-sidebar` | カテゴリー×記事ツリー（dynamic / Interactivity API） |
| `saai-knowledge/kb-toc` | ページ内目次 + スクロールスパイ |
| `saai-knowledge/faq-list` | FAQアコーディオン。アコーディオンUIは**コア Accordion ブロック（WP 6.9で追加）のマークアップ/スタイルを内部利用**し自作しない。属性: カテゴリー・件数・並び順・カテゴリー別グルーピング（FAQアーカイブテンプレートが使用。各FAQは表示順で最初のカテゴリーに属し、未分類は末尾の「Other」グループへ）。`FAQPage` JSON-LD を自動出力（1リクエストにつき最初のブロックのみ。Google の「FAQPage は1ページ1つ」ガイドラインに従う） |
| `saai-knowledge/glossary-index` | 五十音 / A–Z 索引 |
| `saai-knowledge/search` | 横断ライブ検索ボックス（対象タイプを属性で選択） |
| `saai-knowledge/breadcrumbs` | KB用パンくず（`BreadcrumbList` JSON-LD） |

全ブロック dynamic（`render.php`）。クラシックテーマ利用者向けに同等のショートコード（`[saai_faq]`, `[saai_kb_sidebar]` 等）を薄いラッパーとして提供。

### 4.3 用語自動リンク／ツールチップ

- `the_content`（priority 遅め）で本文HTMLを走査し、用語（タイトル + `saai_synonyms`）の初出をツールチップ付きリンクに置換。
- **辞書はキャッシュ**: 公開中の用語一覧をオブジェクトキャッシュ／transient に保持し、用語の保存時に無効化。
- **除外**: 見出し・`a`・`code`/`pre`・ショートコード出力・自身の用語ページ。HTML 操作は `preg_split` ベースの軽量トークナイザー（タグ/テキスト分割 + 除外要素の深度スタック）で行い、タグを壊さない。`WP_HTML_Tag_Processor` はテキストノード置換 API を持たないため不採用（詳細: DESIGN-AUTOLINK.md §4）。
- ツールチップの中身は用語の excerpt（なければ本文冒頭の 55 単位。和文などは1文字、英文などは1語を1単位とし、サイトの言語によらない。DESIGN-AUTOLINK.md §2.2）。ホバー／タップで Interactivity API 表示、リンク先は用語ページ。
- **既知の制約**（Issue #135）: 会員制プラグインなどが `the_content` で本文を差し替えても、次の出力は `post_content` を直接読むので反映されない。readme.txt の FAQ に、制約と回避方法を書いてある。
  - 用語の抜粋（ツールチップと、用語ページの DefinedTerm の `description`）。手動の抜粋を入れるか、両方に効く `saai_glossary_excerpt` フィルター（1.2.0、Issue #138。契約は DESIGN-HOOKS-API.md §3.2）で差し替える。ツールチップの辞書は全閲覧者で共有するキャッシュなので、作るときに `the_content` は通せない（作った閲覧者に見える本文が全員に配られる）。フィルターはキャッシュの外で、表示のたびに掛ける
  - FAQ 一覧の回答（表示と FAQPage）。別の本文の描画中に呼ばれるため、`the_content` を通さない設計（`Faq_List::render_answer()`）。パスワード保護の FAQ は一覧に出ない。`saai_faq_query_args` でも除ける
  - KB の目次の見出し。`saai_kb_toc_items` で差し替える
- 設定で対象 post type（既定: post, page, saai_kb, saai_faq）・最大リンク数を制御。投稿単位で `saai_no_autolink` により無効化可。
- 辞書取得に `saai_autolink_dictionary` フィルターを用意 → **有料版がここに商品コンテキストを注入**する。

### 4.4 ライブ検索

- REST: `GET /saai-knowledge/v1/search?query=...&types=faq,kb,glossary&per_page=10`
- `permission_callback: __return_true`（公開コンテンツのみ、`post_status: publish` 固定）。入力は `sanitize_text_field`、出力はタイトル・タイプ・URL・抜粋のみの最小スキーマ。
- 抜粋は `get_the_excerpt()`（手動の抜粋が無ければ `the_content` を通る）で作る。そのあいだ、結果の投稿を現在の投稿にする（`Post_Context::run()`。`$GLOBALS['post']` と postdata を設定し、終わったら例外のときも戻す）。REST には現在の投稿が無いので、設定しないと、`get_the_ID()` や引数なしの `get_post()` で投稿を判定する会員制プラグインの制限が効かず、本文の先頭が抜粋に出る（Issue #139）。
- フロントは Interactivity API + debounce。結果はタイプ別にグルーピング表示。

### 4.5 構造化データ

- FAQ表示ブロック → `FAQPage` / 用語ページ → `DefinedTerm` / パンくず → `BreadcrumbList`。設定でオフ可能（SEOプラグインとの重複対策）。

---

## 5. 管理画面設計（無料版）

- **管理メニュー**: 「設定 > SAAI Knowledge」ではなく、トップレベルメニュー「SAAI Knowledge」の下に、設定・3CPT・カテゴリー・タグ・RAG エクスポートを集約する。並びは 設定 → FAQ → KB → 用語集 → カテゴリー → タグ → RAG エクスポート。設定画面は Settings API（`register_setting` + sanitize_callback）。設定と RAG エクスポートの capability は `manage_options`。
  - トップレベルの項目自体の capability は `edit_posts`。WordPress 本体は、入れ子にした CPT の一覧（`edit.php?post_type=…`）へのアクセスを、トップレベルの項目の capability で判定する（`user_can_access_admin_page()` に `edit.php` と一致するサブメニューが無いため）。1.0.3 までは `manage_options` だったので、編集者・投稿者・寄稿者は一覧を開けなかった（#103）。設定画面は `manage_options` のまま。トップレベルの項目にはコールバックを付けず、`render_page()` は `manage_options` のサブメニューからだけフックする（トップレベルに付けると `edit_posts` を持つ全員にフックされ、`edit.php?page=<スラッグ>` から開けてしまう）。それ以外のユーザーは本体が拒否し、`render_page()` でも確かめる。
  - カテゴリー・タグは `Taxonomies` が `add_submenu_page()` で足す。本体は `show_in_menu` に親メニューのスラッグを渡した CPT にはタクソノミーのサブメニューを作らないため、1.0.3 まではメニューに出ていなかった（#103）。URL は `edit-tags.php?taxonomy=<tax>&post_type=saai_kb`（`post_type` は一覧の「件数」列のリンク先になる）。capability はタクソノミーの `manage_terms`（既定 `manage_categories`。管理者・編集者）。一覧・編集画面では `parent_file` / `submenu_file` フィルターでメニューの選択状態を合わせる。
- **記事の並び替え**: v1 は `page-attributes`（order 属性）+ 管理一覧の order カラム。v1.x でカテゴリー内ドラッグ&ドロップUIを検討。
- **エディター拡張**: 用語CPTに「読みがな」「別表記」パネル（`PluginDocumentSettingPanel` + `register_post_meta`）。
- capability は標準 `post` 相当をマッピング（`capability_type: post`）。カスタム capability は v1 では導入しない。

---

## 6. 有料版（SAAI Knowledge for WooCommerce）

### 6.1 紐づけ UI（双方向）

1. **コンテンツ側**（FAQ / KB / 用語の編集画面）: サイドバーパネル「Linked Products」で商品・商品カテゴリーを検索して複数選択。→ `saai_linked_products` / `saai_linked_product_cats` に保存。
2. **商品側**（商品編集画面）: メタボックス「SAAI Knowledge」で、この商品（＋所属カテゴリー）に紐づく FAQ/KB/用語を一覧表示・その場で追加/解除（実体はコンテンツ側メタを更新する逆引きUI）。カテゴリー経由の紐づけは「そのカテゴリーの全商品に効く」ため商品側では読み取り専用で表示し、経由カテゴリー名を添える。

「商品に対する表示対象」の解決ルール: `商品IDに直接紐づくもの ∪ 商品の所属カテゴリー（祖先含む）に紐づくもの`。重複排除・`menu_order` 順（同値は title 順）。祖先方向にのみ辿るので、親カテゴリーへの紐づけは子孫カテゴリーの商品まで自動的に覆う。実装は `Link_Resolver` 単一クラスで、WooCommerce の関数（`wc_get_product()` 等）を使わず core の `get_the_terms()`（オブジェクトタームキャッシュ経由。M5-3 で `wp_get_object_terms()` から変更）/ `get_ancestors()` / `WP_Query` だけで組む（PHPUnit が WooCommerce 不在のまま `product` / `product_cat` のスタンドインで本番と同じ経路を検証できる）。

#### 検索 API（2026-09-24 に wp-env 実機で確認して決定）

商品・商品カテゴリーの検索は **core REST の `/wp/v2/product` と `/wp/v2/product_cat`**（`@wordpress/core-data` の `getEntityRecords` 経由）を使う。**クエリには `context: 'view'` を明示する**: core-data は投稿タイプ・タクソノミーのエンティティを既定で `context=edit` で取得し、その場合 core のコントローラーは `edit_products` / 商品カテゴリーの編集権限を要求するため、Editor では 403（`rest_forbidden_context`）になる（2026-10-10 に wp-env で実測。商品ブロックのピッカー〔Issue #23〕とコンテンツ側パネル〔Issue #71〕の両方で明示している。どちらも Editor ロールの E2E で固定）。WooCommerce が両者を `show_in_rest: true` で登録しているため追加エンドポイントは不要。**WooCommerce 自身の `/wc/v3/products` は使わない**: 読み取り権限が `read_private_products`（既定で administrator / shop_manager のみ）なので、`edit_posts` は持つが商品権限を持たない Editor では検索が 403 になり UI が壊れる。

**紐づけ済みの商品の名前**は、商品を編集できる人（商品の投稿タイプの `cap->edit_posts`）のときだけ `status: 'any'` を付けて引く（Issue #152）。付けないと core は公開中の商品しか返さず、下書き商品（発売前の準備で、商品側のメタボックスから紐づける）が「表示できません」になる。権限の無い人（Editor）に付けると、core はクエリ全体を 400（`rest_forbidden_status`）で断り、公開中の商品の名前まで消える。権限は core の `sanitize_post_statuses()` と同じ条件で、サーバーが判定して JS に渡す（`Content_Editor::script_config()`）。公開中でない商品には、名前に状態（下書きなど）を添える。Editor には、下書き商品は「表示できません」のまま（名前を返すルートを自前で作ると、未公開の商品名が見えてしまう）。「商品を追加」の検索に出るのは、どの人でも公開中の商品だけ。

#### 有料版の REST 名前空間

`saai-knowledge-woo/v1`（無料版の `saai-knowledge/v1` とは別）。商品側メタボックス専用で、コンテンツ側パネルはこれを使わない。

| ルート | 用途 | 認可 |
| --- | --- | --- |
| `GET /products/{id}/linked-content` | 逆引き一覧（`direct` / `inherited`。`inherited` は経由カテゴリーも返す） | 商品への `edit_post` |
| `POST /products/{id}/linked-content` | 直接紐づけを追加（body: `content_id`）。冪等（既存なら 200、新規なら 201）。保存できなければ 500（`saai_woo_link_not_saved`） | 商品への `edit_post` かつコンテンツへの `edit_post` |
| `DELETE /products/{id}/linked-content/{content_id}` | 直接紐づけを解除。冪等（無ければ 200）。解除できなければ 500（`saai_woo_link_not_removed`） | 同上 |
| `GET /content-search` | FAQ/KB/用語のタイトル検索（下書き含む）。編集できるものだけを返す（`edit_others_posts` を持つ人にはほかの人の投稿も出る。持たない人は自分の投稿だけ） | `edit_posts` |

書き込み系の本命の認可は**コンテンツ投稿への `edit_post`**（更新するメタ行はコンテンツ側に属するため）。商品側の一覧は `post_status: any` で下書き・非公開も拾い、`read_post` で閲覧可否を1件ずつ再確認する（`has_password` の既定除外も管理UI経路では解除する。そうしないとパスワード保護コンテンツのリンクを商品画面から解除できなくなる）。

**権限境界についての注意**: 商品側ルートが要求する商品への `edit_post` は「この画面からこのルートに到達できるか」を制御するだけで、**リンクそのものの権限境界ではない**。同じメタは core の `/wp/v2/saai_faq/{id}` に `meta.saai_linked_products` を投げれば書けてしまい、そこで問われるのはコンテンツへの `edit_post` だけだからである（実機で確認済み）。つまり**このプラグインのコンテンツを編集できる者は、任意の商品に紐づけられる**。これは意図した設計で、`edit_products` を要求すると「商品権限を持たない Editor でも FAQ を商品に紐づけられる」という core REST 採用の前提と矛盾する。M5-3 以降で `edit_products` を実効的な配置権限と見なしてはならない。

メタ値の規約: どちらのキーも1値1メタ行（`single: false`）で、値は正の整数。ここでいう「1値1行」は**保存形式の規約**（シリアライズ配列ではなく値ごとに行を持つ）であって、行の一意性の保証ではない。`wp_postmeta` に一意制約は無く、追加は read→add の2段階なので、同一 (投稿, 商品) への同時 POST では一時的に重複行が生まれうる。ただし読み取り経路はすべて重複を畳み（`Link_Resolver::meta_ids()` の `array_unique`、`WP_Query` の `GROUP BY`）、`unlink_product()` は一致する行を全て削除するため、状態は自然に解消する（`Test_Woo_Link_Resolver::test_duplicate_rows_are_harmless_and_self_healing()` で固定）。サニタイズは `absint` ではなく `max( 0, (int) $value )`（`absint` は `-3` を `3` という別の有効なIDに化けさせるため）で、不正値は 0 に落ちる。0 や、商品・タームが後から削除されて残った ID は「どの商品にも解決しない無害な値」として扱い、読み取り時に落とす（勝手に行を消さない）。UI 側も未解決の ID を黙って捨てず「表示できません — 非公開または削除済み」と表示する。

### 6.2 商品ページ表示（自動挿入 + ブロック提供の両輪）

前提（2026-09-24 に WooCommerce 11.1.2 のソースと wp-env 実機で再確認して 2026-07 時点の記述を訂正し、2026-10-09 の M5-3 着手時に WC 11.2.0 / WP 7.1.3 で再検証してサイトエディターの挙動をさらに訂正）:

- Woo 同梱の blockified テンプレート `templates/templates/blockified/single-product.html` の `wp:woocommerce/product-details` は**自己終了形＝innerBlocks 無し**。`ProductDetails::render()` は innerBlocks が空なら `render_legacy_block()` へ落ち、`woocommerce_output_product_data_tabs()` 経由で**クラシックのタブを描画する**。つまり**未カスタマイズのブロックテーマでもアコーディオンは出ない**。
- **サイトエディターで単一商品テンプレートを開いて保存しただけではアコーディオンにならない。** `ProductDetails` のエディター側（`edit.tsx`）は `hasInnerBlocks || wasBlockJustInserted` のときだけ innerBlocks テンプレート（`core/accordion` の item として `woocommerce/product-description` / `product-specifications` / `product-reviews`）を適用し、それ以外は legacy タブのプレビューを表示するだけ（実機でも開いただけでは保存ボタンが活性化しない）。アコーディオンになるのは、マーチャントが Product Details ブロックを**新しく挿入**（既存ブロックを削除して入れ直す、独自テンプレートに配置する）して保存した場合。2026-09-24 の「保存すると展開される」は誤りだった。
- 展開後のアコーディオンのブロック名は **WP 6.9 以上では `core/accordion`**。`woocommerce/accordion-group` は WP 6.8 以下向けのフォールバックで、6.9+ ではインサーターから外れ、エディターに非推奨バナーが出る（WC 10.5〜10.6 の変更）。本プラグインは WP 6.9+ 必須なので anchor は `core/accordion` 側になる。
- Product Details への項目追加には Woo 公式の専用フィルター **`woocommerce_product_details_hooked_blocks`**（@since WC 10.0）がある。`[ [ 'title' => ..., 'content' => ブロックマークアップ ], ... ]` を返すと、Woo 側が両 anchor 名の `last_child` へ Block Hooks を張り、item マークアップの差異も吸収する。**自前で `hooked_block_types` を書かない。**

**決定（M5-3 / Issue #22、2026-10-09）: FAQ セクションは `woocommerce_product_tabs` のみで実装する**（当初の選択肢 (A)）。理由:

1. 1 実装で 3 ケース全部に届く。クラシック = `single-product/tabs/tabs.php`、未カスタマイズのブロックテーマ = `render_legacy_block()` → `woocommerce_output_product_data_tabs()`、アコーディオン化済みテンプレート = `ProductDetails::inject_compatible_tabs()` がサードパーティのタブを `core/accordion-item` へ変換して差し込む（互換レイヤー）。wp-env で 3 ケースとも FAQ が**ちょうど 1 回**出ることを確認済み。
2. hooked block はアコーディオン化済みテンプレートにしか効かず、商品ごとに内容が変わるので動的ブロック（Issue #23 の `product-faq`）が前提になる。
3. 両方へ登録すると 1. の互換レイヤーと二重表示になる。

サイトエディターで FAQ 項目を並べ替え・削除したい要望が出たら、Issue #23 のブロックを前提に `woocommerce_product_details_hooked_blocks` 併用（互換レイヤー側のタブを抑止する排他制御付き）を別 Issue で検討する。

| 機能 | クラシックテーマ | ブロックテーマ（blockified） |
| --- | --- | --- |
| FAQセクション | `woocommerce_product_tabs` で「FAQ」タブ（priority 25: legacy タブでは Additional information と Reviews の間。アコーディオン化済みテンプレートでは互換レイヤーが変換したタブをネイティブ項目の後ろへ追記するため、FAQ は Reviews の後になる）。本文は無料版の公開ブロック `saai-knowledge/faq-list` を `render_block()` に渡し、`saai_faq_query_args` で紐づけ FAQ の `post__in`（`Link_Resolver` の順序）に絞る | 同じフック。未カスタマイズなら legacy タブとして、アコーディオン化済みなら互換レイヤーが accordion item に変換して描画 |
| 関連KBセクション | `woocommerce_after_single_product_summary`（priority 12: タブ 10 とアップセル 15 の間）に「Related documentation」見出し + リンク一覧（`<section class="saai-woo-related-kb">`。CSS は持たずテーマに任せる） | 同左フック（`SingleProductTemplateCompatibility` が `product-details` の直後へマップ）。任意の位置に置くなら手動配置ブロック `product-docs`（下記） |
| 用語ツールチップ | 有料版が自前の `the_content` フック（priority 50）と `woocommerce_short_description`（priority 20）から `$plugin->autolinker()->process()` を呼び、`saai_autolink_dictionary` で紐づけ用語だけに絞る。`$context` に紐づけ用語 ID の指紋を入れてキャッシュを正しくミスさせる（`saai_autolink_post_types` に `product` は加えない。理由は DESIGN-AUTOLINK.md §6） | 同左。短い説明は `core/post-excerpt` / `woocommerce/product-summary` の `render_block_{name}` で描画後 HTML に掛ける |

実装上の注意:

- WooCommerce は表示中の商品を `$GLOBALS['product']` に保持し、`the_post` アクション（`wc_setup_product_data()`）で商品以外の投稿が来ると unset する。FAQ 回答の描画（無料版 `Faq_List` の `setup_postdata()`）がこれを踏むため、有料版はタブ本文の描画前後で `$GLOBALS['product']` をスナップショット・復元する（復元しないと同じタブ一覧の直後に描画される Reviews タブが `$product->get_review_count()` で fatal になる。実機で発生）。無料版も 1.0.2 から、回答の描画後に直前の投稿で `setup_postdata()` をかけ直して `the_post` を再発火する（`wp_reset_postdata()` と同じ規約。Issue #68）。有料版のスナップショットは、対応範囲に含む無料版 1.0.2 未満（`SAAI_WOO_MIN_BASE_VERSION` は 1.0.0）のために残す。
- 商品タブの faq-list は `category` 属性にマーカー `saai-woo-product-tab` を渡して描画する（クエリ制限側で `tax_query` を外すので一覧は変わらない）。無料版の FAQPage JSON-LD スロットは「正規化属性 + 文脈投稿」の署名で判定し同一署名は再クレームできるため、商品説明内の既定属性 faq-list とタブが同じ署名になると FAQPage が 2 つ出る。マーカーで署名を分け、先に描画された側（説明が先）だけがページ唯一の FAQPage を出す。
- 「紐づけのない商品では何も出ない」が受け入れ条件なので、紐づけ FAQ / KB が 0 件ならタブ・セクション自体を追加しない（空のタブは出さない）。用語も紐づけが無ければ辞書が空になり、無料版の `Tooltip` が資材を読み込まない。
- 「単一商品ページで、かつ描画対象が表示中の商品自身」の判定は `Product_Context::current_product_id()` に集約し、FAQ タブ・関連 KB・短い説明の 3 経路がそれを使う（REST の block-renderer プレビュー・管理画面・同一ページ下部の Product Collection が回す他商品を除外する）。長い説明だけは別で、有料版自身の `the_content` フック（無料版エンジンの経路と同じく管理画面・REST・フィードはスキップ）が、商品本文が描画される文脈全般（検索結果や `core/post-content` を持つ Product Collection を含む）で、その商品の紐づけ用語だけに絞って処理する。WooCommerce 関数（`is_product()` / `wc_get_product()`）は使わず core 関数だけで組み、`Link_Resolver` と同じくスタンドインの `product` で PHPUnit できるようにする。
- ※ Product Details の hooked block は `content` が `init` 時に固定される静的マークアップなので、将来併用する場合は商品ごとに内容が変わるものを dynamic block で指定する。また空判定（`hide_empty_accordion_items()`）のため panel が1回余分にレンダーされるので、その dynamic block は副作用なしで複数回描画できる必要がある。
- ※ `@woocommerce/product-editor`（管理画面のブロック製品エディター）は WC 11.0 で削除済みのため**一切依存しない**（管理UIは従来のメタボックス/エディターサイドバーで実装）。

自動挿入は**設定でそれぞれ on/off 可能**（無料版の設定画面に `saai_settings_sections` で「WooCommerce」セクションを追加: `wc_product_faq_tab` / `wc_product_kb_links` / `wc_product_tooltips`、既定はすべて on。値は無料版の `saai_knowledge_settings` オプションに同居し、有料版は読み取り専用で扱う — DESIGN-HOOKS-API.md §6）。加えて手動配置用ブロック + 同等ショートコードを提供する（次節）。

#### 手動配置ブロック（M5-4 / Issue #23）

| ブロック | ショートコード | 出力 |
| --- | --- | --- |
| `saai-knowledge/product-faq` | `[saai_product_faq]` | 紐づけ FAQ を無料版の公開ブロック `faq-list` で描画（アコーディオン・FAQPage JSON-LD を再実装しない。FAQ タブと同じ `render_block()` + `saai_faq_query_args` 経路） |
| `saai-knowledge/product-docs` | `[saai_product_docs]` | 紐づけ KB 記事のリンク一覧（`<ul class="saai-woo-product-docs__list">`） |
| `saai-knowledge/product-glossary` | `[saai_product_glossary]` | 紐づけ用語のリンク + 定義の `<dl class="saai-woo-product-glossary__list">` |

- **属性**: `productId`（number、既定 0 = 文脈から解決。ショートコードは `product_id` で、数値でない値は未指定扱い — `12abc` を 12 にしない。負値も未指定扱い）、`showTitle`（boolean、既定 true。ショートコードは `show_title` で `true/false`・`yes/no`・`on/off`・`1/0` を受け付け、空を含めそれ以外は既定値）。見出しは h2 固定で文言は翻訳可能な既定値（FAQ / Related documentation / Glossary）。v1 では文言の編集属性は持たない。ブロックカテゴリーは `woocommerce`。
- **商品の解決順**（`Product_Context::for_block()`）: `productId` 属性 → ブロック文脈の `postId`（単一商品テンプレート、Product Collection / Query Loop の各商品、エディターの商品プレビュー）→ 表示中の単一商品ページ（`Product_Context::current_product_id()`）。いずれも `product` 投稿タイプでなければ何も出さない（属性が商品以外を指すときは文脈へフォールバックしない）。アーカイブ・検索・投稿ページのルートに置いたブロックは、WordPress が先頭の結果をグローバル `$post`（＝既定の `postId` 文脈）へプライムする罠があるため、`queryId` 文脈が無い限り `postId` を使わない（無料版のブロックと同じ既知の制約: `queryId` は「query ブロックの子孫」しか証明しない）。
- **紐づけ 0 件なら見出しごと何も出さない**。単一商品テンプレートは全商品で共有されるため、空の見出しを残さない。エディターでは ServerSideRender の `EmptyResponsePlaceholder` で「どの商品の何を表示するか」を説明する（サイトエディターのテンプレート編集は `post_id` を渡さないので常にこちら）。
- **自動挿入の設定トグルとは独立**（手動配置は明示的な意思）。同じ商品ページで自動挿入と併用すると二重表示になるため、ブロックの設定パネルに設定画面での無効化を案内する。描画内容は `Product_Sections` に集約し、自動挿入（`Product_Page`）と同じものを出す。
- **FAQPage JSON-LD**: faq-list の `category` に商品ごとのマーカー `saai-woo-product-faq-{商品ID}` を渡し、FAQ タブ（`saai-woo-product-tab`）・他商品の product-faq と署名を分ける。同じページでは先に描画された 1 つだけが FAQPage を出す（比較ページで複数商品の product-faq を並べても 1 つ）。同じ商品の product-faq を同じページに 2 回置いた場合は同一署名なので両方が出す（無料版の faq-list を同じ属性で 2 回置いたときと同じ扱い）。
- **用語の定義**はプレーンテキストで、無料版ツールチップと同じ規則（手動抜粋、無ければ本文先頭 55 単位）に `strip_shortcodes()` を加えたもの。単位の数え方は無料版 `Plain_Excerpt`（DESIGN-AUTOLINK.md の `excerpt`）と同じで、サイトの言語によらず文章の文字種で数える（和文などは1文字、英文などは空白区切りの1語）。有料版は無料版の内部クラスを呼べないので `SAAI\KnowledgeWoo\Plain_Excerpt` に複製し、両クラスの定数と `trim_words()` / `plain_text()` のコード（空白・コメントを除く）、抜粋の長さ（無料版の `WORDS` と `Product_Sections::DEFINITION_WORDS`）を比べるテストでずれを検出する（Issue #89）。ツールチップがこの数え方になったのは無料版 1.0.3 からで、対応範囲（`SAAI_WOO_MIN_BASE_VERSION` は 1.0.0）の無料版 1.0.2 以前と組むと、ツールチップは core の `wp_trim_words()` で切られ、日本語サイトの英語の定義などで商品ページの定義と食い違う。正しいのは有料版の側なので、無料版の版数による切り替えも最低版数の引き上げもしない（無料版の更新で揃う。PR #98 G1-1）。`the_content` は通さない（定義内のブロック・ショートコードを商品ページで実行しない）。ツールチップで既に公開している文と同じなので新たな露出は無い。無料版の `saai_glossary_excerpt` フィルターをここでも掛けるので、ツールチップで差し替えた・空にした抜粋は商品ページでも同じになる（Issue #138）。空の定義は、用語名だけを出す。定義はデコード済みなので、残っている文字参照（`&lt;` など）は書いた人が文字として書いたもの。`esc_html()` は文字参照をそのまま通すので、定義だけは二重にエスケープして（`Blocks::plain_text()`）書いたとおりに出す（Issue #152。タイトルは文字参照を含んで届くので `Blocks::text()`）。無料版のツールチップは `esc_attr()` のままで、同じ定義が `<` と出る。ページ本文に置いた場合、定義文中の用語は無料版の自動リンクの対象になる（通常の本文と同じ挙動）。
- `product-docs` / `product-glossary` のタイトル・定義と各ブロックの見出しは、エスケープ（タイトルと見出しは `Blocks::text()`、定義は `Blocks::plain_text()`）に加えて `[` / `]` を `&#91;` / `&#93;` にする。本文（商品説明・固定ページ）に置いたブロックの出力には `the_content` の `do_shortcode()`（priority 11）が `do_blocks()`（priority 9）の後に掛かるため、そのままだと定義の手動抜粋の `[x]` や、本文の `[[x]]`（`strip_shortcodes()` が `[x]` に戻す）が実行される。`product-faq` の質問・回答は無料版 faq-list の出力で対象外（無料版の faq-list を本文に置いたときと同じ挙動）。
- 出力は公開・パスワードなしのコンテンツのみ（`Link_Resolver` の既定）。商品自体は ID しか寄与しないので、商品の公開状態は問わない。
- フロント用 JS/CSS は持たない（関連 KB セクションと同じくテーマに任せる。FAQ のアコーディオンは core/accordion の資材がそのまま読み込まれる）。Product Details の hooked block として将来使う場合の「副作用なしで複数回描画できる」要件は満たす（FAQPage は同一署名の再クレームで 1 つに収まる）。
- ビルド: 有料版も `@wordpress/scripts` でビルドする（`plugins/saai-knowledge-for-woocommerce/package.json`。ルートの workspaces が拾う）。lint 対象は `src/` と `assets/css/`。既存の手書き管理画面 JS（`assets/js/`）は lint 対象外のまま（review-backlog R1-B2）。

### 6.3 Marketplace 要件

- ライセンス・更新: WooCommerce.com サブスクリプション機構に委譲する。Woo ヘッダー（`Woo:`）は Marketplace がアップロード時に付けるもので、プラグイン側では書かない（手で付けると QIT Validation の警告対象。[Validation](https://qit.woo.com/docs/managed-tests/validation/)）。
- HPOS 互換宣言、WooCommerce L-2 バージョンポリシー（最新と直近 2 メジャー。最新 11.4 に対して `WC requires at least: 11.2`。下限はヘッダーと実行時チェックの `SAAI_WOO_MIN_WC_VERSION` で揃える）、QIT（Quality Insights Toolkit）テストのパス。
- WordPress 要件は 7.1 以上（2026-12-31 判断。それまでは無料版と同じ 6.9）。WordPress の最新と直近 1 メジャー（7.2 / 7.1）に絞る。WooCommerce 11.4 自体も WordPress 7.1 以上が必須。無料版は 6.9 のまま。
- PHP 要件は 8.2 のまま。提出要件の「Products must support PHP 7.4+ as a minimum (PHP 8.3+ strongly recommended)」は「最低要件を 7.4 以上にする」と読む（2026-10-10 判断。申請時に窓口で確認する）。
- 配布物: `readme.txt`（無いと QIT Validation が失敗）・`changelog.txt`（[公式書式](https://developer.woocommerce.com/docs/extensions/core-concepts/changelog-txt/)の `YYYY-MM-DD - version x.y.z` 見出しと `* Added - …` 等の項目。書式違いも、最新エントリとヘッダーの `Version` の食い違いも、アップロード拒否の理由になる。WordPress.org の readme 風の `= x.y.z =` ではない）・`languages/`（§8.3）。中身とバージョンの一致（ヘッダー・`SAAI_KNOWLEDGE_WOO_VERSION`・readme の Stable tag・changelog）は `bin/verify-woo-zip.sh` が検証し、CI の build ジョブで流す。
- 配布 ZIP の保管: `woo-v<x.y.z>` タグの push で `release-woo.yml` が ZIP を組み、`verify-woo-zip.sh --tag` で検証して、sha256 と一緒に **draft** の GitHub Release に保管する（リポジトリが public なので公開しない）。WooCommerce.com へアップロードするのはこの ZIP で、同じ版の ZIP は差し替えない（中身を変えたらパッチ版を上げる。Issue #100）。
- 申請前のローカル確認（Plugin Check・QIT のローカル環境での互換マトリクス）の手順と結果は `docs/MARKETPLACE-PREFLIGHT.md`。
- 無料版の `saai_` フック群のみに依存し、無料版更新で壊れない互換ポリシー（無料版はフックの後方互換を semver で保証）。

---

## 7. AI可読性とデータエクスポート

FAQ を生成AIクローラーに発見されやすくし、サイト独自のカスタマーサポートAI（RAG）のデータ源として使いやすくするための設計。2026-07 追加。

### 7.1 基本原則

- **1 Q&A = 1 URL**: FAQ 個別ページは質問を `<h1>`、回答本文を直下に置き、1ページで回答が完結する構造にする。個別ページに `QAPage`、一覧に `FAQPage` の JSON-LD。
- **SSR 必須**: アコーディオン等の折りたたみ UI でも、中身は常に初期 HTML に完全に含める。JS（Interactivity API）の役割は開閉のみ。多くの AI クローラーは JS を実行しないため、これを M2/M3 の受け入れ条件とする。

### 7.2 llms.txt 戦略（3層 — v1 は第1層+第2層のみ）

ルート `/llms.txt` はサイトに1つの単一リソースであり、主要SEOプラグイン（Yoast / AIOSEO / Rank Math 等）が既に生成機能を持つため、**自前でルートを取り合わない**。

| 層 | 内容 | スコープ |
| --- | --- | --- |
| 第1層（主軸） | SEOプラグイン連携: 実装時に Yoast SEO・Rank Math のソースコードを直接確認したところ、いずれも「サードパーティが新しいセクションを注入できるフィルター」は持たない。掲載は各プラグイン自身の仕組みで決まる——Yoast は「indexable な post type」判定（`public: true` の CPT は既定で対象）、Rank Math/AIOSEO は各プラグインの llms.txt 設定画面で post type をチェックする方式——ため、無料版は3CPTを `public: true` で登録している以上、追加コード無しでどのプラグインでも「対象に選べる」状態になる。無料版が実装するのは、選ばれた際の**説明文の穴埋め**のみ: Yoast の `wpseo_llmstxt_link_description`、Rank Math の `rank_math/llms_txt/post_description`、AIOSEO の `aioseo_llms_post_description` を（対象プラグインが実際に有効な場合のみ）フックし、プラグイン側が空文字を渡してきた時だけ自プラグインの抜粋で埋める（`Llms_Txt_Adapter`） | v1 |
| 第2層 | 自名前空間の Markdown インデックス: 衝突しない自プラグイン配下の URL（例: `/{kb-base}/llms.txt`）に FAQ/KB/用語集の全項目一覧を Markdown で常時提供。サイトオーナーや他プラグインの llms.txt からリンクしてもらう受け皿（`Llms_Index`）。最長1時間のキャッシュは言語（`get_locale()`）ごとに分ける（下記） | v1 |
| 第3層 | ルート `/llms.txt` の自前生成: デフォルトOFF + 物理ファイル/既知プラグインの競合検知 + Site Health チェック | **バックログ**（v1 では実装しない） |

設定画面の「AI Readability」セクションにある単一トグル（既定 ON）が、Markdown 出力・第1層・第2層の3つ全てをまとめて制御する。

第2層の一覧・用語集の索引・KB サイドバーのキャッシュは、`Locale_Cache` で共通にする（Issue #134）。

- transient は言語ごとに1つ。多言語プラグインは投稿の取得・タイトル・URL を言語で変えるので、1つにすると最初に開かれた言語の一覧がほかの言語にも出る
- 無効化は全言語に効かせる。ほかの言語の transient は列挙できないので、世代（一意な値。autoload しない option）を書き換え、保存時の世代と違う値は使わない
- 世代は値に入れ、キーには入れない（使われない行を増やさない）。一覧を作る前に読むので、作っている間に保存された変更も次の読み取りで反映される
- REST と管理画面のリクエストでは読み書きしない。エディターのブロックのプレビューには言語の指定が無く、Polylang は投稿を絞らないのに `get_locale()` は既定の言語を返すので、保存すると全言語の混ざった一覧が既定の言語のページに出る
- 閲覧者ごとに取得する投稿を変える会員制プラグイン（`pre_get_posts`）では、今も全員で共有する（既知の限界。backlog の Codex-R2-1）

第2層の URL の規則は 2 本登録する（Issue #142。`Llms_Index::add_rewrite_rule()`）。Polylang で言語を URL のディレクトリで分けたとき、`/ja/{kb-base}/llms.txt` でもその言語の一覧を返すため。

| 順 | 規則 | 行き先 |
| --- | --- | --- |
| 1 | `^{kb-base}/llms\.txt$` | `index.php?saai_llms_index=1` |
| 2 | `{kb-base}/llms\.txt$` | `index.php?saai_llms_index=1&post_type=saai_kb` |

- Polylang が言語の接頭辞を付けるのは、翻訳対象の投稿タイプのアーカイブなど、知っている規則だけ。2 本目は `post_type=` があるので KB のアーカイブと同じ扱いになる
- 1 本にまとめない。Polylang で既定の言語にも接頭辞を付ける設定にすると、Polylang はアーカイブの規則（2 本目を含む）の接頭辞なしの形を消すので、`/{kb-base}/llms.txt` が 404 になる。先頭の `^` は WordPress が照合のときに付けるため、2 本は同じパスに一致し、接頭辞の無い URL は常に 1 本目が受ける。その設定で接頭辞の無い URL がどの言語の一覧を返すかは、Polylang が閲覧者ごとに決める（Cookie、ブラウザーの言語〔Polylang で検出を ON にしたときだけ〕、既定の言語の順）
- `saai_kb` を Polylang の翻訳対象にしていなければ、`/ja/{kb-base}/` と同じく、接頭辞付きの llms.txt も無い
- 設定で AI Readability を OFF にすると、接頭辞の無い URL はトップページ、接頭辞付きの URL はその言語の KB の一覧になる（規則は設定に関係なく登録し、`maybe_serve()` だけが設定を見る）
- サブドメインで言語を分ける形式では、1 本目だけで足りる

### 7.3 Markdown 出力

- FAQ / KB / 用語の個別ページを `?format=markdown` でクリーンな Markdown として取得可能にする（テーマのマークアップを含まない、タイトル + 本文 + メタ情報のみ。キャッシュあり）。本文に同期パターン（`core/block`）がある投稿はキャッシュしない。パターンは別の投稿（`wp_block`）で、更新しても、それを使う投稿は保存されず、キャッシュを消すきっかけが無いため（Issue #133）。
- 第2層インデックスの各項目からこの Markdown 表現へリンクする。
- Markdown 化するときのエスケープ（本文のテキスト・タイトル・ターム名・サイト名・画像の alt。`Markdown_Converter::escape_text()`）: Markdown 記法の文字（`` \ ` * _ [ ] { } ``）はバックスラッシュでエスケープする。`{` / `}` は Python-Markdown の attr_list（`extra` に含まれる）が見出しの末尾やインライン要素の直後の `{: … }` を属性リストとして読み（markdown-it-attrs など同種の拡張も `{…}` を同じように読む）、本文に文字として書かれた `{: onclick=… }` がイベントハンドラ属性になるため（`\{` は CommonMark・Python-Markdown・Markdown.pl・PHP Markdown のいずれでもエスケープとして扱われる。Issue #82）。行頭に来るテキスト（段落・リスト項目・引用の各行の先頭に加え、`<div>` 直下や `<br>`・ブロックの後のテキスト）は、見出しの `#`・リストの `-` / `+`・罫線の `---`・番号付きリストの `1.`・チルダのフェンス `~~~` もエスケープする（`<span>` などインライン要素で包まれていても同じ）。`~~~` は先頭の `~` を `&#126;` にする（Python-Markdown は `\~` をエスケープとして扱わない。本文の `~~~` で開いたフェンスが後ろのコードブロックの中の `~~~` で閉じると、コード例の残りが生の HTML になるため。Codex レビュー G3-2）。番号は数字ではなく区切りの `.` / `)` の前にバックスラッシュを置く（数字の前のバックスラッシュはエスケープにならず、そのまま表示される。Issue #81 の Codex レビュー G2-1）。加えて、文字としての `<` / `>` は常に `&lt;` / `&gt;` にし、`&` は文字参照の形（`&name;` / `&#123;` / `&#x1F;`）のときだけ `&amp;` にする。本文に文字として書かれた `<script>` や `&copy;` を、生の HTML を許可して描画する利用側が HTML・文字参照として読まないようにするため（Issue #79）。`\<` / `\&` のバックスラッシュエスケープは CommonMark でしか効かない（Markdown.pl・PHP Markdown・Python-Markdown では `\<script>` が生の要素になる）ので、どの方言でも文字として描画される文字参照を使う。コードスパン・コードブロックは対象外（Markdown はそこで HTML も文字参照も解釈しないので、エスケープすると文字どおり出てしまう）。エスケープ関数にはデコード済みのプレーンテキストを渡す（ターム名は保存時に HTML エスケープされているので、デコードしてから渡す）。制御文字 U+0002 / U+0003（STX / ETX）は、テキストからもコード（インラインコード・コードブロックの中身）からも除く（`strip_parser_markers()`）。Python-Markdown は解析の前に入力からこの2文字を消すので、残すと消えた後の形が出力と食い違い、行頭に置いた `&#2;` が後ろの `~~~` や長いコードスパンを行頭のエスケープから隠し、バッククォートの間に置いたものが2つの並びをつないで区切りやフェンスの長さを足りなくして、コード例の `<script>` が生の HTML になったため（Issue #107 の review-loop）。測る前・連結する前の各断片から除く（出力の最後で除くと、それ自体がバッククォートの並びをつなぐ）。本文の `&#2;` は kses と `the_content` を通り、DOM に残るかは libxml2 の版による（2.13 は HTML の解析で落とし、2.15 は残す）。llms.txt 第2層と RAG エクスポートの `content_markdown` も同じ変換を通る。
- コードブロック（`<pre>`）は CommonMark のフェンス（```` ``` ````）で出し、フェンスと見出しは行頭（0 桁目）から始める（引用・インライン構文などの中では1行のコードスパンにする。次の項目）。`the_content` のブロック間の改行のように、出力が行頭に来る空白だけのテキストノードは出力しない（HTML でも行頭の空白は表示されない。行の途中の空白は残す）。ブロック要素の直前に地のインライン要素（Custom HTML ブロックの文字列や `<span>`、リンク付き画像の後の `<figcaption>` など）があるときは、空行を補ってブロックを新しい行から始める。補わないと `` stray ``` `` のようにフェンスが行の途中から始まり、CommonMark でもコード例の `<script>` が生の要素になる。コードブロックを含む要素の前には、インライン要素であっても空行を補う（`<ins>` やカスタム要素で包まれたコードも行頭から始めるため。`href` のあるリンクと強調は除く。中のコードはコードスパンになるので、空行は文を割るだけになる）。それ以外のブロックは、インライン要素（`<a>`・`<strong>`・`<span>` など）の中では空行を補わない（空行はリンクや強調を2つに割るので、Custom HTML のカード `<a><div>…</div><div>…</div></a>` などは従来どおり1行に続ける）。CommonMark は行頭の空白3つまでを許すが、Python-Markdown は `fenced_code` / `extra` 拡張があってもフェンスと ATX 見出しを行頭でしか認識しない。そのため空白が付くとコードが Markdown として読まれ、コード例の `<script>` が生の要素になる（Issue #81）。フェンスを解釈しない描画系（拡張なしの Python-Markdown・Markdown.pl など）ではコードの中身が HTML として読まれるので、HTML にする利用側がサニタイズする（readme で案内）。インデント（4 スペース）のコードブロックは使わない。リストの直後では前の項目の続きと読まれ、CommonMark でも中身が生の HTML になるため。描画の確認は `bin/markdown-render-check.sh` で行う。
- 引用（`<blockquote>`）の中、リンク（`href` のある `<a>`）・強調（`<strong>` / `<b>`・`<em>` / `<i>`）・`<summary>`・見出しの中、リスト項目・表のセルの中のコードブロックは、フェンスではなく1行のコードスパンで出す。区切りのバッククォートはコードの中の最長の連続より長くする（`render_code_fence()` / `render_inline_code()`）。改行は空白になり、複数行のコードの構造は失われる。Python-Markdown は引用の中のフェンスを `fenced_code` / `extra` があっても読まず、リンク・強調の中では閉じフェンスの後ろに `](…)` / `**` が続いてフェンスが閉じず、リンク・見出しの先頭では `` [``` `` / `` ## ``` `` がフェンスを開かないため、空行を含むコード例の `<script>` が生の要素になった（リンク・見出しの先頭は CommonMark でも。Issue #94）。コードスパンは5つの描画系すべてが読む。引用の中は `<pre>` をコードスパンだけの段落にし（その引用がリスト項目・表のセル・リンクなどの中にあれば、その行に畳まれる）、それ以外はその要素の中身の空白の並びを1つの空白に畳む（フェンスがそのままコードスパンになる。前後はその要素の構文なので、コードスパンが行頭に来たり外のバッククォートと続いたりしない）。`href` の無い `<a>`（アンカー）は構文を書かないので `<span>` と同じく中身をそのまま通し、コードはフェンスのまま。空の（空白だけの）コードは何も出さない（`` `` `` はコードスパンではなく2つのバッククォートの並びで、同じ行の後ろのコードスパンの `` `` `` と対になって、そのコードの残りを生の HTML にする）。インデント（4 スペース）のコードは引用の中でも使わない。同じ引用の中でリストの後にあると項目の続きと読まれ、リスト項目や表のセルの中で1行に畳まれると区切りが残らず、どちらも生の HTML になるため。
- コードスパン・フェンスのバッククォートが、次のコードスパン・フェンスのバッククォートと空白なしで続くときは、間に空白を1つ補う（`Markdown_Converter::backtick_separator()`）。隣り合うインラインの `<code>`（`<code>a</code><code>b``…</code>` が `` `a````b``…``` `` になった）や、リスト項目の中のインラインの `<code>` の直後の `<pre>`（項目の子は空行で区切られず、畳まれたフェンスがコードスパンの直後に続いた）は、1つの長いバッククォートの並びになってどの区切りも閉じず、コードの残りの `<script>` が生の HTML になったため（Issue #107）。出力の文字列からは、文字のバッククォート（`` \` ``）と、`\` で終わるコードの閉じ区切り（`` `a\` ``。コードスパンの中ではバックスラッシュがエスケープにならない）を区別できないので、文字のバッククォートの直後のインラインコードにも空白が入る（見た目が空白1つ変わるだけ）。
- 行頭（0 桁目）に来る、3つ以上のバッククォートで始まるコードスパン（コードに `` `` `` を含むインラインの `<code>`）の前には `&#32;` を置く（`escape_code_span_line_start()`。`convert_children()` が行頭に置くインライン要素に掛けるので、段落の先頭・`<br>` の後・`<div>` 直下を含む）。Python-Markdown の fenced_code は、そうした行が `}` で終わるか、`hl_lines=` の値が `"` / `'` で閉じる（閉じの引用符は後ろの行でもよい）と、```` ``` {attrs} ```` / ```` ``` hl_lines="…" ```` の開きフェンスとして読み（コードスパンの閉じのバッククォートが属性や hl_lines の値に収まる）、次の本物のフェンスで閉じて、その後ろのコードブロックを Markdown として読んだため（Issue #107。CommonMark はバッククォートのフェンスの info string にバッククォートを許さないので影響しない）。区切りのバッククォートは文字参照にできず（長さが変わって閉じなくなる）、行頭の空白は出力の trim で消えるので、段落の先頭や改行の直後で HTML が表示しない空白を文字参照で置く（`~~~` の `&#126;` と同じ考え方）。フェンス（バッククォートの直後が改行）、`<li>` 直下と表のセル（`<td>` / `<th>`）直下のインライン、引用の中の `<pre>` から作るコードスパンには付けない（行は項目・引用・表の印で始まり 0 桁目にならない。リスト項目・引用の中ではフェンスが `` ``` `` で始まるコードスパンになる）。ブロック要素（段落・見出し・`<summary>`・引用・`<div>` など）の中身の先頭に来るインラインには、`convert_children()` が行頭とみなすので、リスト項目・引用・表のセルの中でも付く（要らないが、表示されない）。
- 1行で完結する構文（見出し・インラインコード・リンク・画像）に入れる値には改行を残さない。改行で行が割れると、続きが行頭として Markdown の構文（フェンス・見出しなど）を始めたり、空行で段落が終わってコードスパンが閉じなくなったりして、本文の `<img onerror>` やコード例の `<script>` が生の HTML になる（Issue #84。インラインコードは CommonMark を含む全描画系で起きた）。インラインコードは改行を空白にする（CommonMark はコードスパンの中の改行を空白として表示するので、見た目は変わらない）。リンク・画像の行き先（`markdown_link_destination()`。llms.txt の URL も通る）は ASCII のタブ・改行を取り除く（`<…>` 形式は改行を含められない。ブラウザが使う WHATWG の URL パーサーも取り除くので、行き先は変わらない）。画像の alt は本文のテキストと同じく空白の並びを1つの空白に畳む。タイトル・サイト名（`Markdown_Output` / `Llms_Index`）、ターム名（`Markdown_Output` の Category 行。ターム名の `&#10;` は保存時に除かれず、デコードすると改行になる）、RAG エクスポートの `sections` の見出し行は改行を空白にする。コードブロックの中身は `\r\n` / `\r` を `\n` に揃える（引用は各行に `> ` を付け、表のセルは改行を空白にするが、描画系は単独の CR も改行として読むので、CR の後ろが引用・表の外に出る）。
- 加工用フィルター: `saai_markdown_output`（DESIGN-HOOKS-API.md §3.5）。

### 7.4 RAG エクスポート

- REST: `GET /saai-knowledge/v1/export?types=faq,kb,glossary&format=jsonl|json&modified_after={ISO8601}&per_page=N&cursor={前の応答の next_cursor}`
  - 1レコード: `{ id, type, title, content_markdown, content_plain, categories, tags, url, updated_at }`（公開コンテンツのみ）
    - `updated_at` は更新日時（`post_modified_gmt`）で、UTC、末尾に `Z` を付ける（`2026-12-23T04:05:06Z`。`/export/deleted` の日時と同じ書式）。1.0〜1.0.5 は `Z` なし（`2026-12-23T04:05:06`。WordPress 本体の REST API の `modified_gmt` と同じ流儀）だった。表す時刻は同じだが、文字列は変わるので、固定の書式で読む利用側は直す必要がある（PR #129、2026-12-24 のユーザー判断）。`Z` の無い日時はローカル時刻と読まれることがあり（JavaScript の `Date` など）、2 つのルートで書式が違うと同じパーサーで読めないため
    - 保存した UTC の値をそのまま書式にする。1.0〜1.0.5 の `mysql_to_rfc3339()` はサイトのタイムゾーンで読み直すので、夏時間のあるサイトでは、夏時間に入る日の存在しない 1 時間に当たる値が 1 時間先にずれていた（backlog R2-X1（issue-52））
    - `saai_export_record` のコールバックに渡る値と、管理画面のダウンロード（JSONL / CSV の `updated_at` 列）も同じ値になる（同じレコードを書き出すため）
    - `modified_after` は `Z` の有無・オフセットのどれも受け付け、オフセットの無い値は UTC と読む（1.0 から同じ）
  - `content_plain` は全文検索・embedding 用のプレーンテキスト（`Markdown_Converter::to_plain_text()`）。Markdown 記法を含まず、ブロック境界は空行、表のセルは空白で区切る。`the_content` 出力の HTML 文字参照（wptexturize の `&#8217;`、`&amp;` 等）はタグ除去の後にデコードする（本文の `&lt;br&gt;` は `<br>` という文字列として残る）。そのため `title` と同じく、HTML に差し込むときのエスケープは利用側が行う。同じタグ除去を共有する、DOMDocument が無い環境の Markdown 変換のフォールバック（`fallback_plain_text()`）はデコードしない（出力が Markdown で、CommonMark では文字参照がそのまま文字を表すため。Issue #49）
  - `modified_after` で増分同期に対応（サポートAI側の再取り込みを差分だけにできる）。境界は包含。次回は**前回の同期を始めた時刻から数分引いた時刻**を渡し、`id` で重複を除く。数分引くのは、利用側との時計のずれと、更新日時が付いてから DB に書かれるまでの遅れを吸収するため（応答の `Date` ヘッダーは使わない。nginx では検索の後の時刻になる）。最後に受け取った `updated_at` は起点にしない（この遅れを吸収できず、更新日時が未来の投稿があると起点が未来へ飛ぶ）
  - `modified_after` は、その時刻以降に更新された投稿に加えて、**その時刻以降にエクスポートの対象に入った投稿**も返す（Issue #52。変更履歴 §3.6 の `published` の行）。更新日時が動かないまま公開される投稿があるため: 予約投稿（core は `wp_publish_post()` で `post_status` だけを書き換えて公開する）と、日付をさかのぼって新規作成した投稿（インポート・REST の `date`。更新日時は投稿日時と同じになる）。エディターや REST で下書きから公開に戻した投稿は更新日時も進むので、今までも返っていた。これらは自分の（古い）`updated_at` のまま、並びの先頭側に出る。投稿の更新日時は書き換えない（画面・Markdown 出力・構造化データの更新日を変えないため）。履歴が動いていない間（テーブルを作れないサイト、止まってから次のリクエストがやり直すまで。§3.6）は、更新日時だけで判定する
  - 複数ページの同期は `cursor` で辿る（Issue #53）。並びは `(post_modified_gmt, ID)` の昇順で、カーソルは最後に返した行の位置を指し、その後ろだけを返す。この並びを最後まで返した後に、同期を始めてから対象に入った投稿が続く（下の「同期の途中で対象に入った投稿」）。`page` は件数のオフセットなので、同期中に取得済みの投稿が更新されて末尾へ移ると、未取得の投稿が前へ詰まって飛ばされる。`page` / `per_page` は後方互換のために残す
    - `cursor` なしの応答にも `next_cursor` が入るので、最初のリクエストから切り替えられる。最後のページでは `null`。JSONL は本文がレコードだけなので `X-SAAI-Next-Cursor` ヘッダーで返す（JSON にも付く。最後のページでは付かない。CORS で読めるよう公開ヘッダーにも足す）
    - カーソルは利用側には不透明な文字列。**1 回の同期の中だけで使い**、次回の起点には使わない（同じ秒に後から保存された小さい ID の投稿が、通過済みの位置に入る）。ほかのパラメーターは変えずに渡す
    - カーソルの中身は 2 種類（日時はどれも UTC の `YYYYMMDDhhmmss`）。更新日時の並びの位置は `{更新日時}-{ID}-{同期を始めた時刻}`、同期の途中で対象に入った投稿の並びの位置は `p{対象に入った日時}-{ID}`。`/export/deleted` のカーソル（`{外れた日時}-{ID}`）とは形が違い、互いのカーソルは 400 にする（同期を始めた時刻の無いカーソルを受けると、途中で対象に入った投稿を返さないまま同期が終わる）。検証はルートごとのコールバックで分ける（WordPress はパスの大文字・小文字を区別せずにルートを選ぶが、リクエストが持つパスは送られたままなので、パスの文字列では見分けない）
    - **同期の途中で対象に入った投稿**（予約投稿の自動公開、日付をさかのぼった新規作成）は、自分の古い更新日時の位置に並ぶので、カーソルがそこを通過済みだと更新日時の並びには出ない。そこで、カーソルの同期を 2 つの部分に分け、同じ回の末尾で返す（PR #129 の G1-1）
      - (1) 更新日時の並びを最後まで返す（今までどおり）(2) その最後のページで、**同期を始めた時刻以降に対象に入った投稿**（変更履歴 §3.6 の `published` の行。始めた秒を含む）があれば `next_cursor` を返し、続くページでそれらを `(対象に入った日時, ID)` の昇順で返す。無ければ今までどおり `null` で終わる
      - 同期を始めた時刻は、`cursor` なしの最初のリクエストがクエリを流す前に取り、カーソルに入れて引き継ぐ（履歴の行と同じ PHP の時計）。`cursor` なしで 1 ページに収まった応答は 1 回の読み取りなので、`next_cursor` は `null` で、(2) は無い。(2) の有無を確かめるための履歴の読み取りもしない（管理画面のダウンロードも同じ）。`modified_after` を付けた応答は、1 ページでも、その条件のために履歴を読む（上の「その時刻以降にエクスポートの対象に入った投稿」）
      - (2) は (1) と同じクエリに履歴の行を結合して返す。公開中・パスワードなし・`types`・`modified_after` の条件はそのまま掛かるので、対象に入った後でまた外れた投稿や、別のタイプの投稿は出ない。(2) のカーソルの日時も、並べたのと同じ 1 回の読み取りから取る（後から引くと、その間に出入りした投稿の新しい日時がカーソルに入り、間の投稿を飛ばす）。その日時は投稿のフィールドではないので、読んだ直後（`posts_results` の最初）に投稿から外す。ほかのプラグインの `posts_results` / `the_posts` のコールバック、`saai_export_record` に渡す投稿、オブジェクトキャッシュには残さない
      - **同じ投稿が 1 回の同期に 2 回出ることがある**: カーソルより後ろの位置に入った投稿は (1) と (2) の両方に出る。同期を始めた秒に公開された投稿も、最初のページと (2) に出る（境界は包含。除くと、最初のクエリの直後の同じ秒に公開された投稿が欠ける）。利用側は `id` で上書きする。重複は消さない（「更新日時が同期の開始より前」で絞ると、同期中に保存された下書きが後から `wp_publish_post()` されたときに落ちる）
      - **(2) のレコードは `updated_at` の昇順ではない**（古い `updated_at` のレコードが末尾に続く）。利用側は応答全体が `updated_at` の昇順であることを前提にしない
      - 履歴が動いていない間（§3.6）は (2) が無く、(1) の最後のページで終わる（1.1.0 より前と同じで、途中で対象に入った投稿は届かない）。その間 `/export/deleted` は 500 で、履歴をやり直した後は `complete_since` が進むので、利用側はフル同期する。同期の途中で履歴がやり直された（それまでの行が消えた）ときも同じ。(2) のカーソルが来たのに履歴が動いていなければ、空のページと `null` を返す
      - 読めなかったときは 500（`saai_export_query_failed`）: 最後のページでの (2) の有無の確認、(2) のクエリ、(2) の行に対象に入った日時が付いていないとき（完成した SQL を他のプラグインが書き換えた）。「(2) は無い」「ここで終わり」と答えると、途中で対象に入った投稿が黙って欠ける。履歴のテーブルが無かったとき（テーブルを移さなかったサイト移行。§3.6）は、`modified_after` なしの同期でも最後のページで 1 回 500 になり、そこで履歴が止まる。同じリクエストのやり直しは、(2) の無い最後のページとして終わる
      - **それでも次回の同期に回るもの**: 最後のページを返した後に対象に入った投稿、(2) のページの最後の行と同じ秒に、それより小さい ID で後から対象に入った投稿、複数台の構成でサーバーの時計がずれていて、同期を始めた時刻より前の時刻で履歴に書かれた投稿、(1) の最後のページを返した後に更新された投稿（(2) が返すのは対象に入った投稿で、更新された投稿ではない）。どれも次回の同期に出る（次回の起点は今回の開始時刻より前で、対象に入った・更新されたのはその後なので、上の「その時刻以降に対象に入った投稿」か、更新日時の条件に当たる）。利用側が起点を「同期を終えた時刻」にすると届かない
    - `cursor` を渡した応答には `page` / `total_items` / `total_pages` と `X-WP-Total` / `X-WP-TotalPages` が無い（残り件数になり、同じ名前で意味が変わるため）。`page` を一緒に渡しても無視する。不正なカーソルは 400（無視すると最初から、空の応答にすると同期の終わりに見える）
    - 並び・カーソルの条件・LIMIT は、SQL の句を決める最後のフック（`posts_clauses_request` の `PHP_INT_MAX`）でまとめて決める。`posts_pre_query` での結果の差し替えも、このクエリでは受け付けない。完成した SQL 全体を書き換えるフック（`posts_request`・`query`）は対象外で、並びや条件を消すプラグインとの併用は保証しない。ほかのプラグインの並び替えや `posts_per_page` の上書きが後から効くと、カーソルの同期では投稿が欠けるため。DB のクエリが失敗したら 500（`saai_export_query_failed`）を返す（空の応答は同期の終わりに見える。`cursor` なしと管理画面のダウンロードも同じ）
    - 更新日時の並びを辿っている間に更新された投稿は、新しい内容で後ろのページにもう一度出る。`id` で上書きする。その並びの最後のページを返した後に更新された投稿は、その回には出ず、次回の同期に出る（上の「それでも次回の同期に回るもの」）
    - カーソルの日時は、並び替えに使ったのと同じ 1 回の読み取りから取る。core の既定（ID だけ先に読み、投稿は後からオブジェクトキャッシュを通して読む）と WP_Query のクエリキャッシュは、この間に更新された投稿の新しい日時をカーソルに入れて未取得の投稿を飛ばすので、このクエリでは使わない
  - KB 記事は h2 単位のセクション配列 `sections: [ { heading, anchor, content_markdown } ]` を併せて出力（チャンク化しやすく）。各セクションの `content_markdown` は `## ` の見出し行から始まり、見出しの改行はその行では空白になる（§7.3）。`heading` はプレーンテキストのまま（改行も残す。`anchor` は Heading_Anchors のこのテキストとの照合で決まる）
  - JSONL は1行1レコード（埋め込みパイプラインの標準形式）
- 削除・非公開化の一覧（Issue #52）: `GET /saai-knowledge/v1/export/deleted?types=faq,kb,glossary&format=jsonl|json&modified_after={ISO8601}&per_page=N&cursor={前の応答の next_cursor}`
  - エクスポートの対象から外れた投稿を返す。対象とは、3 つの投稿タイプのどれかで、公開中で、パスワードが無いこと（`/export` が返す条件と同じ。`Export_Log::is_exportable()` の 1 か所で判定する）。外れる経路は、ゴミ箱・完全削除・下書き / レビュー待ち / 非公開 / 予約に戻す・パスワードを付ける・投稿タイプを変える。これが無いと、外れた投稿は `/export` の応答から消えるだけで、利用側は「変更なし」と区別できず、撤回した回答を出し続ける
  - `/export` の応答に配列を足さず、別のルートにした理由: JSONL は本文がレコードだけで、配列を置く場所が無い。削除の一覧は件数も並びもレコードと別なので、1 つのカーソルでは辿れない。既存の応答の形を変えずに済む
  - JSON: `{ per_page, next_cursor, complete_since, deleted: [ { id, type, deleted_at } ] }`。JSONL は 1 行 1 件で、`X-SAAI-Next-Cursor` と `X-SAAI-Complete-Since` をヘッダーで返す（JSON にも付く。どちらも CORS の公開ヘッダーに足す）。日時（`deleted_at`・`complete_since`・`X-SAAI-Complete-Since`）は UTC で、末尾に `Z` を付ける（`2026-12-23T04:05:06Z`）。保存した値をそのまま書式にする（`mysql_to_rfc3339()` はサイトのタイムゾーンで読み直すので、夏時間に入る日の 1 時間がずれる）。`complete_since` は利用側が自分の時刻と比べる値で、オフセットの無い日時はローカル時刻と読まれることがあるため（JavaScript の `Date` など。Issue #52 の R1-2）。`/export` の `updated_at` も 1.1.0 から同じ書式（上の「1レコード」）
  - 理由（ゴミ箱か下書きか）・タイトル・URL は返さない。認証なしのエンドポイントに編集上の状態を出さないため。**一度も対象に入ったことのない投稿（下書きのままゴミ箱へ入れた、など）は記録もしない**
  - 再び公開された投稿は一覧から消える（1 投稿 1 行で、その行が `published` に変わる）。利用側がレコードを取り込んだ後で一覧を適用しても、公開中の投稿を消さない
  - パラメーターの意味は `/export` と同じ（`modified_after` は包含で UTC、`cursor` は不透明で 1 回の同期の中だけ、不正なら 400。`/export` のカーソルも不正として 400）。`page` は無い。並びは `(外れた日時, ID)` の昇順。90 日より前に外れた投稿は、`modified_after` を付けても付けなくても返さない（§3.6）
  - `complete_since`: この日時以降は一覧が完全。**`modified_after` がこれより前なら、空の一覧は「削除なし」を意味しない**ので、利用側はフル同期する（`modified_after` なしで全件を取り、応答に無い `id` を手元から消す）。値は、履歴を取り始めた日時（`saai_export_log_since`。テーブルを作ったとき、最後に有効化したとき、記録できなかった変更があってやり直したとき）と、現在から保持期間の 90 日を引いた日時の、遅いほう。プラグインが停止している間の変更は記録されないので、有効化のたびに現在時刻へ進める。記録できなかった変更があったとき（§3.6）も進める。進めるときは、それより前の行もすべて消す（§3.6）。`/export` の「その時刻以降に対象に入った投稿」も同じ履歴を読むので、同じ境界が当てはまる
  - 一覧を読めないとき（履歴が動いていない・クエリの失敗）は 500（`saai_export_log_unavailable`）。空の一覧は「削除なし」に見えるため
  - 利用側の増分同期の手順: (1) 同期を始める時刻を控え、前回のその時刻から数分引いたものを `T` とする (2) `/export?modified_after=T` をカーソルで `next_cursor` が無くなるまで辿り、`id` で上書きする（同じ `id` が 2 回出ることがあり、末尾のレコードは `updated_at` の順ではない） (3) `/export/deleted?modified_after=T` を最後まで辿り、その `id` を手元から消す (4) `complete_since` が `T` より後なら、フル同期をやり直す。(2) → (3) の順にする（(3) の後で公開に戻った投稿は、次回の (2) に出る）
  - 記録するフックは 3 つで、管理画面に限らず登録する（REST・WP-CLI・cron の予約公開・ゴミ箱の自動削除も通る）。`post_updated` は前後の投稿を比べる（`wp_trash_post()` もここを通る）。`transition_post_status` は `post_updated` の出ない 2 つ（公開での新規作成と `wp_publish_post()`）を拾う。`deleted_post` はゴミ箱を経ない完全削除（REST の `force=true` など）を拾う。ゴミ箱の投稿を完全削除しても、日時はゴミ箱に入れたときのまま
  - **既知の制約**: 次の変更は記録されない。(a) フックを通らない変更（SQL の直接の書き換え、`set_post_type()`、投稿の書き込みとフックの間でプロセスが終わったとき）(b) エクスポート対象の投稿タイプどうしの付け替え（`types` で絞っている利用側に、前のタイプのレコードが残る）(c) 1.1.0 より前の変更と、プラグイン停止中の変更（この 2 つは `complete_since` が示す）(d) 有効化フックを通らずにプラグインが読み込まれなかった間の変更。`complete_since` にも出ない: 管理画面の「更新」リンクからの 1 件ずつの更新（core が有効化フックなしで停止し、更新の後に戻すまでの数秒）、リカバリーモードでの一時停止、`wp --skip-plugins`、デプロイでプラグインのディレクトリが無い間。 (e) 同じ投稿への同時の保存のうち、別のリクエストの書き込みより前に読んだ内容で保存し、前の状態に戻したもの（WordPress の保存は投稿全体を書き戻す。戻した側のフックには、状態が変わっていないように見える）。保存された投稿を読んでから行を書くまでの間に割り込んだ変更も同じ。どちらも、その投稿が次に出入りしたときに直る。会員制プラグインなどが `/export` のクエリを絞って隠している公開中の投稿も、この履歴では対象として扱うので、外れたときに ID・タイプ・日時が一覧に出る（タイトルと本文は出ない）。マルチサイトでネットワーク有効化したとき、`complete_since` が進むのは有効化を実行したサイトだけ。タームの名前の変更（review-backlog Codex-1）と、有料版の商品側の変更（下の「既知の制約」）は、今までどおり検知しない
- 管理画面からも同内容を JSONL / CSV でダウンロード可能にする（非エンジニア向け）。全件の書き出しなので、削除の一覧は付けない。1 ファイル最大 5000 件（`MAX_DOWNLOAD_ITEMS`）で、超えたときは `X-SAAI-Export-Truncated: 1` と `X-SAAI-Export-Total-Items` を付ける
  - 200 件ずつ読んでレコードを作り、一時ストリーム（`php://temp`。2MB を超えた分はサーバーの一時ディレクトリのファイル。リクエストが終われば PHP が消す）に溜め、**全件できてから送る**（Issue #50）。1.0 は全件のレコードを配列に作っていたので、件数に比例してメモリを使った。1 ページごとに、投稿・メタ・タームの実行時キャッシュ（`wp_cache_flush_runtime()`。対応していないオブジェクトキャッシュのドロップインでは消せず、その分は増える）と、見出しのメモ（`Heading_Anchors::forget()`）を空にする。ページに分けるだけでは、これらが残って減らない
  - ページごとに送らない理由: 送り始めた後の失敗（DB のエラー、本文のショートコードの Fatal など）は 500 にできず、途中で切れたファイルが完全なものに見える。CSV は、`saai_export_record` が足す列（有料版の `products` など。紐づけのあるレコードにだけ付く）が全件を見るまで決まらず、見出し行を先に書けない
  - 送る前に、開いている出力バッファは中身ごと捨てる（残すと、ファイル全体がメモリに載りうる。紛れ込んだ出力もファイルに混ざる）。`zlib.output_compression` の圧縮だけは、少しずつ流すので残す。プラグインが `ob_gzhandler` で掛けた圧縮は外れる（圧縮せずに送る）
  - どのページの失敗も 500 で、ファイルは出ない。一時ストリームに書けないとき（ディスクの空き・権限）も 500（`saai_export_spool_failed`）
  - ページは件数のオフセットではなく、`/export` のカーソルと同じ `(post_modified_gmt, ID)` の位置で辿る。作っている間に更新された投稿は並びの末尾にもう一度出るが、レコードも作り直さず、2 度は書かない（1 投稿 1 レコード。先に書いた内容のまま。描画のたびに自分の投稿を更新するプラグインがあっても終わる）。続きがあるかは、総数ではなく 1 件余分に読んで決める（総数はほかのプラグインが `no_found_rows` や `found_posts` で変えうる。`/export` の最初のページも同じ）。作っている間に公開された投稿は、その位置を通過済みなら入らない。変更履歴（§3.6）は読まない
  - **既知の制約**: 全件できるまで 1 バイトも送らないので、時間のかかるサイトでは、プロキシや Web サーバーのタイムアウト（nginx の既定は 60 秒）に掛かりうる（1.0 から同じ）。その場合は `/export` をカーソルで辿る
- レコード加工用フィルター: `saai_export_record` — **有料版がここで商品ID / SKU / 商品カテゴリーを付与**し、「商品を認識するサポートAI」（この商品に紐づくFAQだけを検索対象にする等）の構築を可能にする。
- 有料版が付与するキー（M5-6 / Issue #27、`Export_Metadata`）:
  - `products: [ { id, sku, name } ]` / `product_categories: [ { id, slug, name } ]`。FAQ・KB・用語のどれにも付く
  - 中身はコンテンツに保存された紐づけ（`saai_linked_products` / `saai_linked_product_cats`。§6.1）そのもの。カテゴリーを商品へ展開したり祖先を足したりはしない。「商品 X に効くコンテンツ = `products` に X を含む ∪ `product_categories` に X の所属カテゴリー（祖先含む）を含む」（§6.1 の解決規則）は利用側で適用する
  - エンドポイントは認証なしなので、出す商品は**公開中かつパスワードなし**のものだけ（下書き・非公開・予約・ゴミ箱・削除済み・商品以外の ID は黙って落とし、名前や SKU を漏らさない）。カテゴリーは `product_cat` に実在するタームだけ
  - キーはそれぞれ、解決できた要素が 1 つ以上あるときだけ追加する（空配列は出さない）。紐づけの無いコンテンツのレコードは無料版単体と完全に同じ形になる（後方互換）
  - `sku` は `_sku` メタ（無ければ `""`。WC REST と同じ）。`name` は無料版の `title` と同じく `get_the_title()`（wptexturize 込み。`'` は `’` になるなど WC REST の名前と完全一致はしない）の HTML 文字参照をデコードしたプレーンテキスト。`slug` は core REST と同じく保存値そのまま（非 ASCII はパーセントエンコード）。並び順は保存順（重複は畳む）
  - 管理画面の CSV では、両キーを `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES` の JSON 文字列にして渡す（無料版の CSV は入れ子の配列を既定の `wp_json_encode()` でセルにするため、日本語の商品名が `\uXXXX` になる）。JSON / JSONL は配列のまま
  - **既知の制約**: `modified_after` はコンテンツの `post_modified_gmt` で判定するため、商品画面のメタボックスからの紐づけ追加・解除（メタ行の追加・削除だけで投稿を保存しない）、商品名・SKU の変更、商品の非公開化・削除は増分同期で検知されない（エディターのサイドバーからの紐づけは投稿の保存を伴うので検知される）。商品側の変更を確実に反映するには定期的にフル同期する。タームの名前変更（review-backlog Codex-1）と同じ扱い

### 7.5 バックログ（v1 スコープ外）

- 第3層: ルート `/llms.txt` 自前生成（競合検知 + Site Health チェック付き）
- WordPress Abilities API + MCP アダプター対応（FAQ検索・取得を ability 登録し、AIエージェントがサイトへ直接照会できる形）

---

## 8. コード構造

### 8.1 無料版

```text
plugins/saai-knowledge/
├── saai-knowledge.php            # ブートストラップ（ヘッダー + 定数 + オートローダ + Plugin::boot()）
├── uninstall.php                 # 設定で有効時のみデータ削除（投稿・ターム・オプション・専用テーブル）
├── includes/                     # namespace SAAI\Knowledge\（PSR-4, WPCS準拠のファイル名）
│   ├── class-plugin.php          # サービス初期化・フック登録の起点
│   ├── PostTypes/                # CPT・タクソノミー・メタ登録
│   ├── Blocks/                   # ブロック登録（block.json ベース）
│   ├── Frontend/                 # テンプレートローダー / 自動リンク / 構造化データ
│   ├── Rest/                     # 検索エンドポイント
│   ├── Admin/                    # 設定画面・管理カラム
│   └── Compat/                   # クラシックテーマ用テンプレート等
├── src/                          # JSソース（blocks/*, view.js は Interactivity API store）
├── build/                        # wp-scripts ビルド成果物
├── templates/                    # ブロックテンプレート(.html) + クラシック用(.php)
└── languages/                    # 翻訳の作業用（.po が正）。無料版の配布ZIPには同梱しない
```

- ファイルロード時の副作用禁止。すべて `plugins_loaded` / `init` 以降のフックで登録。
- 管理専用コードは `is_admin()` 配下でのみロード。
- RAG エクスポートの変更履歴（`Export_Log`、§3.6）の記録は、管理画面の外でも登録する（REST・WP-CLI・cron からの公開や削除も記録するため）。
- 有料版向け公開API: `saai_register_content_location`（表示位置追加）、`saai_autolink_dictionary`、`saai_kb_sidebar_items`、`saai_search_results` 等のフィルターを最初から設計に含める。

### 8.2 品質・CI

- **PHPCS**: WordPress-Extra + WordPress-Docs（`.phpcs.xml.dist`、prefix/text-domain チェック有効）
- **PHPStan**: level 6〜 + szepeviktor/phpstan-wordpress（有料版は WooCommerce stubs）
- **PHPUnit**: WP_UnitTestCase（CPT登録・自動リンク・検索REST・紐づけ解決ロジック）
- **Playwright E2E**: wp-env 上で KB レイアウト表示・アコーディオン・ライブ検索・（有料版）商品タブ
- **GitHub Actions**: lint / test マトリクス（PHP 8.2–8.4 × WP 6.9–latest）、タグ push で ZIP 生成（無料版は `v*` → GitHub Release、有料版は `woo-v*` → draft Release）、無料版は WP.org SVN デプロイ

### 8.3 i18n

- Text Domain = 各プラグインスラッグ。`wp i18n make-pot` / `make-json`（ブロックJS用）の手順は `bin/i18n-build.sh` にまとめる。
- **無料版（WordPress.org 配布）**: `load_plugin_textdomain()` は呼ばない（WP 4.6 以降不要で、審査の指摘対象）。翻訳は translate.wordpress.org が生成する言語パック（`WP_LANG_DIR/plugins/`）から自動ロードされる。`languages/` は配布ZIPに同梱しない（`package.json` の `files` から除外し、`ci-js.yml` で混入を検知）。リポジトリの `languages/saai-knowledge-ja.po` は GlotPress へインポートする元データとして維持する。
- **有料版（WooCommerce.com 配布）**: WordPress.org の言語パック配信対象外なので、`load_plugin_textdomain()` による自前ロードを維持し、`languages/` に `.pot` と日本語訳（`.po` / `.mo` / `.l10n.php` / スクリプトごとの JSON）を同梱する。生成は `bin/i18n-build-woo.sh`（`src/shared/*.js` は 3 ブロックすべての `index.js` にバンドルされるので、`make-json --use-map` で 3 つに対応付ける）。`Domain Path: /languages` は停止中のプラグイン一覧の翻訳に要るので残す。Plugin Check は `load_plugin_textdomain()` を非推奨として警告するが、WordPress.org 配布向けの指摘なので許容する。

---

## 9. マイルストーン

| フェーズ | 内容 |
| --- | --- |
| **M1: 基盤** | モノレポ雛形・wp-env・CI、CPT/タクソノミー/メタ登録、テンプレートローダー（両テーマ対応の骨格） |
| **M2: KB コア** | 2カラムレイアウト（sidebar / toc ブロック + Interactivity API）、パンくず、KBハブ |
| **M3: FAQ + 用語集** | FAQアコーディオン + FAQPage schema、用語索引・自動リンク・ツールチップ |
| **M4: 検索 + 仕上げ** | ライブ検索（REST + UI）、設定画面、uninstall、i18n、readme.txt → **WordPress.org 申請** |
| **M5: 有料版** | 紐づけメタ + 双方向UI、商品ページ表示3種 + ブロック、HPOS/QIT 対応 → **WooCommerce.com 申請** |

## 10. 主なリスクと対策

- **自動リンクのパフォーマンス**: 用語数が多いサイトで `the_content` 処理が重くなる → 辞書キャッシュ + 対象 post type 限定 + プロファイリングを M3 の完了条件に含める。
- **テーマ互換（2カラム）**: テーマのコンテンツ幅制約と衝突しやすい → テンプレート上書き手段（サイトエディター / テーマ内 PHP）を必ず残し、CSS はコンテナクエリーベースで自己完結させる。
- **WP.org スラッグ審査**: `saai-knowledge` の商標・既存プラグイン重複を申請前に確認。
- **Woo ブロックテンプレートの過渡期**: 商品ページの blockified 化状況に応じてフック挿入とブロック配置の両対応を維持（本設計は両輪前提なので吸収可能）。
