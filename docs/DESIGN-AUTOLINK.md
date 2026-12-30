# 詳細設計: 用語自動リンクエンジン

親ドキュメント: `DESIGN.md` 4.3 / 対象フェーズ: M3 / ステータス: Draft v1

本文中に登場する用語集の用語を自動検出し、ツールチップ付きリンクに置換するエンジンの詳細設計。**日本語には単語境界（`\b`）が存在しない**ため、マッチング戦略が本設計の中心課題。

## 1. 要件（再掲 + 詳細化）

- 対象: 設定で指定した post type（既定: `post`, `page`, `saai_kb`, `saai_faq`）の `the_content`。
- 用語のタイトルと別表記（`saai_synonyms`）にマッチ。**同一用語は初出のみ**、1記事あたり最大リンク数（既定 20、設定可）。
- 除外: 見出し（h1–h6）・`a`・`code`/`pre`/`kbd`/`samp`・`script`/`style`・`button`・自身の用語ページ・`saai_no_autolink` メタが立っている投稿。
- 出力: 用語ページへのリンク + ツールチップ（excerpt）。HTMLを壊さない。エスケープ徹底。
- パフォーマンス: キャッシュヒット時の追加コスト目安 +10ms 以内（用語500件）。

## 2. 辞書（Dictionary）

### 2.1 エントリー形状（公開契約 — `saai_autolink_dictionary` フィルターの入出力）

```php
[
    'post_id'  => 123,               // 用語投稿ID
    'url'      => 'https://.../glossary/ssl/',
    'label'    => 'SSL',             // 正規名（タイトル）
    'patterns' => [ 'SSL', 'Secure Sockets Layer' ], // タイトル + synonyms
    'excerpt'  => '通信を暗号化する…', // ツールチップ本文（プレーンテキスト）
]
```

`excerpt` は、表示の直前に `saai_glossary_excerpt` フィルター（1.2.0）を通る。このフィルターの結果は辞書に入らない（§2.3）。

### 2.2 構築と正規化

- 公開中（`publish`）の `saai_glossary` 全件から構築。
- 正規化: NFKC 相当（`Normalizer` クラスが使える場合。なければ全角英数→半角の簡易変換にフォールバック）+ ラテン文字は case-insensitive 比較。**本文側とパターン側を同じ正規化関数に通す**（実装は1関数に集約: `Normalizer::normalize()` ラッパー）。
- パターンは**文字数の降順（longest-first）**で並べる。「WooCommerce Subscriptions」と「WooCommerce」が両方あるとき長い方が先に勝つ。
- 上限: 辞書は 2,000 パターンまで（超過分は文字数降順で切り捨て + 管理画面に注意表示）。
- `excerpt`: 手動の抜粋、無ければ本文の先頭 55 単位（`Plain_Excerpt`。用語ページの DefinedTerm の description と共通）。単語の間に空白を入れない文字（漢字・かな・タイ文字など、和文の句読点と全角形）は1文字、それ以外は空白で区切られた1続き（英単語など）を1単位と数え、単位の境目で切る。数えるのはタグを除いて文字参照をデコードした後のテキスト（`&nbsp;` は空白、`&#x3042;` はかなとして数える。デコードは1回だけ）。core の `wp_trim_words()` はサイトの言語の数え方に従うので、`ja` サイトでは英文を 55 文字で単語の途中から切り、`en` サイトでは空白の無い和文をまったく短くしなかった（Issue #56）。その数え方はフィルターでは変えられず（`WP_Locale::init()` が一度だけ保存し、`wp_get_word_count_type()` にフィルターも無い）、変えられたとしても和文と英文の混ざった文章はどちらの数え方でも扱えない。パスワード保護された用語の `excerpt` は空にする（辞書は全閲覧者で共有するので、閲覧者の Cookie で結果が変わる `post_password_required()` では判定しない。空の `excerpt` ではツールチップを出さない。リンクは同義語で張られる。フロントエンドではタイトルに core の「保護中: 」が付くので、タイトルではほぼ一致しない）。`the_content` で本文を差し替えるプラグインの制限は反映しない（既知の制約と回避方法は DESIGN.md §4.3）。

### 2.3 キャッシュ

| レイヤー | 実装 | 無効化 |
| --- | --- | --- |
| 辞書 | オプション `saai_autolink_dict`（autoload: no）+ オブジェクトキャッシュ。リビジョン（プラグインの版数 + 世代番号 `saai_dict_generation`）を併せて保存 | `save_post_saai_glossary` / 用語の削除・ステータス変更で世代番号をインクリメントし再構築。プラグインを更新すると版数が変わるので一度だけ再構築する（辞書の作り方を変えた版を、用語を編集しなくても反映するため。1.0.3 の `excerpt` で導入） |
| 処理済み本文 | オブジェクトキャッシュのみ、1時間（キー: `saai_al_{キャッシュ形式の版}_{md5(リビジョン + 最大リンク数 + 投稿 ID + post_modified_gmt + 本文の md5 + context)}`。投稿が無ければ投稿 ID と post_modified_gmt の代わりに `raw`） | キー自体がリビジョンを含むため明示削除不要 |

`saai_glossary_excerpt` フィルターの結果は、どちらのレイヤーにも入れない（Issue #138）。どちらも全閲覧者で共有し、辞書には期限も無いので、閲覧者ごとの値が他の人に出たり、後から足したコールバックが用語を保存するまで効かなかったりする。処理済み本文には、抜粋の位置に置き札を入れた HTML と、リンクした用語の ID → フィルター前の抜粋を保存し、`process()` が返す直前に、キャッシュのヒット・ミスによらず置き札を抜粋に置き換える（`fill_excerpts()`）。フィルターを呼ぶのは実際にリンクした用語（既定で最大 20 件）だけで、投稿は 1 回のクエリでまとめて読む。コールバックが無ければ投稿も読まない。

処理済み本文をポストメタに永続化**しない**（コンテンツの二重保存・stale リスク回避）。永続オブジェクトキャッシュがない環境では毎回計算になるが、エンジン単体で十分速くする（§5）。

## 3. マッチング戦略（本設計の核心）

### 3.1 スクリプト境界ヒューリスティック

`\b` の代替として、**マッチ候補の両端の文字と、その外側に隣接する文字の「文字種クラス」が同じ場合はマッチを棄却**する。

| 文字種クラス | 定義（Unicode プロパティ） | 例 |
| --- | --- | --- |
| `latin` | `[\p{Latin}\p{N}_]` | SSL, API, HTTP2 |
| `kanji` | `\p{Han}` | 保証, 決済 |
| `katakana` | `[\p{Katakana}ー]` | クーポン, サーバー |
| `hiragana` | `\p{Hiragana}` | （用語の端に来ることは稀） |

判定ルール:

1. **latin 端**: 隣接が latin なら棄却。`\b` 相当（「API」は「APIs」「WEBAPI」にマッチしない）。
2. **kanji 端**: 隣接が kanji なら棄却。→「保証」は「保証書」「品質保証」に**マッチしない**（複合語の一部と判断）。「保証は」「保証を」にはマッチする（助詞はひらがな = 別クラス）。
3. **katakana 端**: 隣接が katakana・長音符なら棄却。→「クーポン」は「クーポンコード」にマッチしない。
4. **hiragana 端**: 棄却**しない**（例:「お問い合わせ」+ 助詞「は」を棄却すると再現率が下がりすぎるため）。

誤検出と取りこぼしのバランスは完璧にはならないため、逃げ道を用意する:

- 「保証書」も用語として登録されていれば longest-first で正しくそちらが勝つ（利用者への推奨運用としてドキュメント化）。
- サイト単位の調整: `saai_autolink_match_rejected` フィルター（マッチ棄却の最終判定を上書き可能）。
- 投稿単位: `saai_no_autolink` メタ。

### 3.2 走査アルゴリズム

1. パターンを先頭文字の文字種でグループ化し、グループごとに **1本の合成正規表現**（`u` フラグ、longest-first の alternation、`preg_quote` 済み）にコンパイルする。latin グループのみ `i` フラグ。
2. テキストセグメント（§4）ごとに `preg_match_all( PREG_OFFSET_CAPTURE )` で候補を収集 → スクリプト境界判定 → 採用リストへ。
3. 採用済み範囲と重なる候補は棄却（同一セグメント内の重複防止）。用語ごとの初出管理は post 全体で1つの `used[post_id]` セットで行う。
4. 採用候補を**後ろから前へ**置換（オフセットずれ防止）。`mb_*` ではなくバイトオフセット（PREG_OFFSET_CAPTURE はバイト単位）で `substr_replace`。

### 3.3 置換後のマークアップ

```html
<a href="{url}" class="saai-term"
   data-wp-interactive="saai-knowledge/tooltip"
   data-wp-init="callbacks.initTooltipListeners"
   data-wp-on--mouseenter="actions.show" data-wp-on--focus="actions.show"
   data-wp-on--mouseleave="actions.hide" data-wp-on--blur="actions.hide"
   data-wp-on--touchstart="actions.handleTouchStart"
   data-wp-on--click="actions.handleClick"
   data-saai-term-id="{post_id}" data-saai-tooltip="{excerpt}"
   aria-describedby="saai-tooltip">{元のテキストそのまま}</a>
```

- ツールチップ本体はページに **1つのシングルトン要素**（`#saai-tooltip`, `role="tooltip"`, `hidden` 属性で初期非表示）を footer に出力し（`Tooltip::render()`、`wp_footer` の**既定優先度**）、表示時に該当用語の excerpt を差し込む（excerpt は `data-saai-tooltip` 属性に `esc_attr` で埋め込み。JSON を script タグで持たない。埋め込むのはキャッシュの後。§2.3）。footer 出力・スクリプトモジュール（`saai-knowledge/tooltip`）・スタイルの enqueue（`Tooltip::maybe_enqueue_assets()`）は、`Autolinker::has_rendered_links()`（そのリクエストで実際にリンクを1件でも生成したか）が true の場合のみ行う — ほとんどのページは自動リンクを生成しないため。優先度は既定のまま据え置く: いずれのフックでも、WordPress core 自身がこの enqueue を実際に印字する経路（`WP_Script_Modules` の各印字メソッド、スタイルの late-capture である `script-loader.php`）は既定〜優先度20に固定されており、より遅い優先度から enqueue するとどちらの印字経路にも間に合わず出力自体が消える（実機検証で確認済み）。
  `maybe_enqueue_assets()` 自体のフック先はテーマ種別で分岐する（`wp_footer` 一本ではない）: ブロックテーマでは `wp_head`、クラシックテーマでは従来どおり `wp_footer`。WordPress 6.9.0（本プラグインの最低要件）の `WP_Script_Modules::add_hooks()` は importmap（`print_import_map()`）をリクエストにつき1回だけ、ブロックテーマなら `wp_head`、クラシックテーマなら `wp_footer` で印字し、その中身（`get_import_map()`）はその時点で enqueue 済みのモジュールが依存する `@wordpress/interactivity` 等のみを含む（enqueue が印字より後だと importmap に載らず、2つ目の importmap は仕様上ブラウザに無視される）。モジュール本体の `<script type="module">` タグ自体は `print_enqueued_script_modules()` がテーマ種別によらず常に `wp_footer` でも印字するため出力は消えないが、ブロックテーマで importmap 印字（`wp_head`）より後に enqueue すると、ページ内に他の Interactivity API ブロックが無い限り importmap に `@wordpress/interactivity` のエントリが無く、`view.js` の bare specifier import が解決できずツールチップ機能が丸ごと沈黙して壊れる（`wp-includes/class-wp-script-modules.php` のソースで確認済み）。ブロックテーマは `wp_head()` 実行前に `get_the_block_template_html()` でテンプレート全体（本文中の自動リンクを含む）を描画し終えている（`template-canvas.php`）ため `has_rendered_links()` は `wp_head` 時点で確定しており、待つ理由がない。クラシックテーマは逆に `wp_head` 時点でメインループ未実行のため `has_rendered_links()` が確定せず、従来どおり `wp_footer` を使う。`wp_is_block_theme()` は `plugins_loaded`（`Plugin::register_services()` のタイミング）でも信頼できる。
- `data-wp-on--touchstart="actions.handleTouchStart"` + `data-wp-on--click="actions.handleClick"`: 一部のモバイルブラウザは1回のタップで `mouseenter`/`focus` も合成発火するため、クリック時点の「ツールチップが非表示か」だけでは実際のタップ起点かを判定できない。`touchstart`（実タップにしか発火せず、常に `click` より先に届く）でアンカーに一時マークを付け（1500ms で自己失効。`click` は指を離した時点で届くため、動かさずに1秒超保持する程度のゆっくりしたタップでも間に合う幅を確保しつつ、タッチがスクロール/ドラッグに化けて `click` が来ない場合の残留を打ち切る）、`click` はそのマークの有無で「タッチの1タップ目（`preventDefault()` + `stopPropagation()` して表示のみ — カード全体をクリック領域にするラッパーなど、外側に別のクリックハンドラーがある場合でもそちらへ伝播させて遷移させない）」「タッチの2タップ目（マークが既に消費済み→遷移）」「マウス/キーボード（マークなし→常に即遷移）」を判別する。1タップ目で表示済みマーク（`saaiTapConfirmed`）を立てる際も15秒で自己失効させる — タッチ環境では `mouseleave`/`blur` が確実に発火するとは限らず（触れた後スクロールで離れる等）、失効させないと「表示済み」状態が残り続け、しばらく後に戻ってきた1タップ目が誤って「2タップ目」として即遷移してしまう。5秒だと `entry_excerpt()` のフォールバック（本文55語まで）を実際に読み切る前に失効し、読み終えて意図的に2タップ目を押したユーザーが「新規1タップ目」として再度ツールチップを表示されてしまうため、読み終える時間を確保できる長さにしている。
- `data-wp-init="callbacks.initTooltipListeners"`: ページ内のどれか1つの用語リンクがハイドレートした時点で、`document` への Esc キー（`keydown`）リスナーを1度だけ登録する（モジュールスコープのフラグで重複登録を防止）。押下時はシングルトン要素を非表示に戻す。
- シングルトン要素の `id` はアンカーの `data-saai-term-id`（用語の投稿ID）から生成しない — 同じ用語が複数記事から自動リンクされるページ（アーカイブ等）では同一 `data-saai-term-id` を持つアンカーが複数存在しうるため、代わりにページ全体で1つのカウンターから発番する（DOM上の既存idとの衝突もチェックする）。
- ツールチップはビューポートの上下左右いずれもはみ出さないようクランプする（横方向は `left` を再計算、縦方向は下に収まらない場合のみアンカー上側へフリップ）。ビューポート幅によるキャップは `positionTooltip()` が `document.documentElement.clientWidth` から `max-width` をインラインで設定して行う（CSS側の `max-width: 20rem` はJS実行前の静的フォールバックに過ぎない）。CSS `vw` 単位は使わない — `100vw` は縦スクロールバーの占有幅を含むため、スクロールバーがある環境では `clientWidth` と食い違い、幅キャップが横方向クランプの想定より広くなってしまう。`.saai-tooltip` は `box-sizing: border-box` を明示する — グローバルなborder-boxリセットを持たないテーマ配下では既定の `content-box` になり、`max-width`（JS設定分もCSS静的値も）がコンテンツ幅のみを制限してpaddingを含まなくなるため、`offsetWidth` がキャップを超えて右端がはみ出す。
- excerpt が空（本文もタイトルのみのスタブ用語等）の場合、`show()` は何もしない（空のバブルを出さない）。`handleClick` も同じ条件でタップをインターセプトしない — インターセプトだけしてツールチップを出さないと、遷移もツールチップ表示もされない行き止まりになるため。
- アニメーションは行わない（`hidden` 属性による表示/非表示の切り替えのみ）ため `prefers-reduced-motion` を考慮する対象がない。

## 4. HTML 安全な走査（タグを壊さない）

`WP_HTML_Tag_Processor` はテキストノードの置換 API を持たないため、**軽量トークナイザー**方式を採用:

1. `preg_split( '/(<(?:[^"\'>]++|"[^"]*+"|\'[^\']*+\')*+>)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE )` でタグ/テキストのセグメント列に分割。単純な `[^>]*+` は引用符付き属性値内の `>`（例: `<span title="x > API">`）もタグ終端と誤認し、属性値の残りをテキストセグメントとして誤って走査対象にしてしまう（属性値内へのリンク挿入によるマークアップ破壊）ため、引用符を認識する形にする。
2. タグセグメントで除外要素の**深度スタック**を管理（`<code>` で push、`</code>` で pop。void 要素・自己終了は無視）。`a` タグも同様にスタック管理（リンク内リンク防止）。
3. スタックが空のテキストセグメントのみ §3.2 の走査対象にする。
4. コメント・CDATA・`<script>`/`<style>` の中身はタグとして分割されないケースがあるため、事前に `<script>…</script>`・`<style>…</style>`・`<!-- … -->` をプレースホルダー退避 → 最後に復元。

実装時に `WP_HTML_Processor` にテキスト置換 API が追加されていればそちらへ移行する（M3 着手時に再確認。トークナイザーは interface `Saai_Content_Walker` の背後に隠して差し替え可能にする）。

注意: テキストセグメントには HTML エンティティ（`&amp;` 等）が生のまま含まれる。エンティティを含む用語（例: `AT&T`）対応として、パターン側のみ `&` → `&amp;` 等の変換を掛けた変種も alternation に含める（本文側はデコードしない — オフセットが狂うため）。

## 5. 実行フローとパフォーマンス

```text
the_content (priority 50)
  └ 早期 return 判定（軽い順）:
      is_admin() / feed / REST → skip
      対象 post type でない → skip
      saai_no_autolink → skip
      自身が saai_glossary → skip
      辞書が空 → skip
      オブジェクトキャッシュ hit → キャッシュ返却
  └ エンジン実行 → キャッシュ保存 → 返却
```

- 計測基準（M3 完了条件）: 用語500件・本文 3,000 文字で、キャッシュミス時 50ms 以内 / ヒット時 1ms 以内。
- 正規表現は 1 リクエスト内で static キャッシュ（コンパイル1回）。
- `preg_*` が `PREG_BACKTRACK_LIMIT_ERROR` 等で失敗したら**元の本文をそのまま返す**（絶対に本文を失わない）。`preg_last_error()` をチェックし、失敗時のみ `error_log`。

## 6. 有料版との接続

- 商品ページ（`product` post type）は無料版の対象外。有料版は `saai_autolink_dictionary` で「その商品に紐づく用語のみ」に辞書を絞り込む（context に `post_id` / `post_type` が渡る）。**`saai_autolink_post_types` に `product` を加えることはしない**（M5-3 で方針変更、2026-10-09）: 無料版エンジンの描画結果キャッシュのキーは「投稿・辞書世代・`$context`」を畳み込むが、辞書フィルターが返した集合は含まない。商品ごとの紐づけ用語の集合は商品投稿にも用語投稿の保存にも触れずに変わる（商品側メタボックスは `add_post_meta()` / `delete_post_meta()` だけで書く）ため、無料版の `the_content` 経路に任せると永続オブジェクトキャッシュ下で紐づけ変更前の HTML が最大 1 時間返り続ける（Codex レビュー、PR #67）。有料版は長い説明も自前の `the_content` フック（priority 50、admin / feed / REST は無料版と同じくスキップ）から `process()` を呼び、3 経路すべての `$context` に紐づけ用語 ID の指紋（`saai_woo_terms`: 昇順の int[]）を入れて、紐づけ変更をキャッシュミスにする。辞書フィルターは context の指紋があればそれを使い（再クエリしない）、無ければ（第三者が商品 context で呼んだ場合）自分で解決する。トグル ON の間は `saai_autolink_post_types` から `product` を取り除き（PHP_INT_MAX）、第三者が加えても無料版の経路が指紋なしのキーで二重に処理しないようにする。
- WooCommerce の説明文フィルター（short description 等）への適用は有料版側で該当フィルターに同エンジンを接続（エンジンは `$plugin->autolinker()->process( string $html, array $context ): string` として単体で呼べる公開サービス。DESIGN-HOOKS-API.md §5）。
- 短い説明の経路はテーマで異なる（2026-10-09 に WC 11.2 の wp-env で確認）。クラシックテンプレートは `single-product/short-description.php` の `woocommerce_short_description` フィルター。ブロックテーマの同梱テンプレートは `core/post-excerpt` ブロック（`__woocommerceNamespace` 属性はエディター側の目印で、PHP 側に対応するフィルター経路は無い）で、WC 独自の `woocommerce/product-summary` ブロックもある。有料版は前者をフィルター（priority 20、WC 自身の `do_blocks`/`wptexturize` の後）で、後者 2 つを `render_block_{name}` で描画後 HTML に対して掛ける。ただし `woocommerce_short_description` は WC の汎用整形関数 `wc_format_content()` も経由する（可変商品の variation 説明 = JSON に埋め込まれ後から jQuery が DOM へ挿入するためハイドレートされない、Featured Product / Featured Category / Category Description ブロック = 別オブジェクトの文章、カート行の商品データ等）。これらは表示中商品の短い説明ではないので、`debug_backtrace()` で `wc_format_content` を関数名で照合して除外する（`doing_filter( 'woocommerce_format_content' )` は内側のフィルターが先に評価されるため使えない）。既知の制約: テーマが `single-product/short-description.php` をオーバーライドして `wc_format_content( $post->post_excerpt )` 経由で出力していると、表示中商品の短い説明までスキップされる（WC 標準テンプレートと Storefront は `apply_filters()` を直接呼ぶので該当しない）。いずれも「単一商品ページで、かつその描画対象が表示中の商品自身」のときだけ（同じページ下部の Product Collection が回す他商品や REST・管理画面には掛けない）。長い説明は両テーマとも `the_content` を通る（WooCommerce の説明タブが `the_content()` を呼ぶ）ので、有料版自身の `the_content` フック（priority 50）から同じ `process()` を指紋付き context で呼ぶ（上述のとおり `saai_autolink_post_types` に `product` は加えない）。紐づけ用語が無い商品では有料版がエンジンを呼ばないため、ツールチップの資材も読み込まれない。

## 7. テスト計画（PHPUnit）

| カテゴリ | ケース |
| --- | --- |
| マッチング | latin 境界（API / APIs）、kanji 境界（保証 / 保証書 / 保証は）、katakana 境界（クーポン / クーポンコード）、longest-first（WooCommerce Subscriptions vs WooCommerce）、初出のみ、最大リンク数、全角/半角・大文字小文字の正規化 |
| HTML 安全性 | 見出し・リンク内・code/pre 内で置換されない、属性値内のテキストが対象にならない、script/style/コメント退避、壊れた HTML 入力で例外を出さない |
| キャッシュ | 用語保存で世代番号が上がり再構築される、キャッシュキーが post 更新で変わる |
| フェイルセーフ | preg エラー時に原文が返る、辞書 0 件で no-op |
| パフォーマンス | 500用語 × 3,000字の実行時間アサーション（CI では閾値緩め） |
