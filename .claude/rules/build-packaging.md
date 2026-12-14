---
paths:
  - "**/package.json"
  - "**/package-lock.json"
  - "composer.{json,lock}"
  - ".github/workflows/**"
  - "bin/**"
  - "plugins/*/readme.txt"
  - "plugins/*/changelog.txt"
  - "plugins/*/webpack.config.js"
  - "plugins/*/.wordpress-org/**"
---

# ビルド・パッケージング・配布 ZIP

- `composer.json` の `config.platform.php` は必ずプロジェクトの最小PHP要件（8.2.0）に固定する。外すと `composer.lock` が開発機のPHPバージョンに引きずられ、8.2/8.3環境で `composer install` が壊れうる（doctrine/instantiatorで実際に発生）。
- macOSでの `npm ci` 成功はLinux CI（`ci-js.yml`）での成功を保証しない。`fsevents`（macOS専用のオプション依存。`@wordpress/scripts` 経由でplaywright/jest-haste-map/webpack-dev-serverなどが要求）のOS別解決エントリは、ローカルの `npm install` 実行のたびに `package-lock.json` から意図せずdropされ、Linux上の `npm ci` の厳密な整合性チェックだけが失敗する状態になりうる（実際に3回連続で再発）。`package.json`/`package-lock.json` を触った後は、`docker run --rm -v "$(pwd)":/work -w /work node:24 bash -c "npm ci"` で `ci-js.yml` と同じNode版のLinuxコンテナで実際に検証してからpushする。また、macOSローカルでは `npm run lint:js` が `unrs-resolver` のネイティブバインディング欠落（コード起因ではない環境問題）で失敗することがある。その場合も同じDockerコンテナで `npm ci && npm run lint:js` を実行して判定する。
- `@wordpress/scripts` の `wp-scripts plugin-zip` は、`package.json` に `files` フィールドが無いと WordPress Plugin Handbook のベストプラクティスに基づくハードコードされたグロブ（`admin/**`, `build/**`, `includes/**`, `languages/**`, `public/**` + `{name}.php`/`uninstall.php`等の個別ファイルのみ）にフォールバックする。`templates/`・`assets/` のような他の実行時必須ディレクトリはこのグロブに含まれず、実際にビルドしたZIPから黙って欠落する（`unzip -l` で中身を確認しないと気づけない）。カスタムの実行時ディレクトリを持つプラグインでは、`package.json` に明示的な `files` 配列（npmの `files` フィールド、`npm-packlist` 経由で解決される）を必ず設定し、CIでもZIPを実際に組み立てて必須ディレクトリの存在を検証する（「入っていること」だけでなく「入っていないこと」の検証も同じ場所に置く）。なお `files` に列挙しなくても npm-packlist が `package.json` を常に含めるため、ZIPには必ず入る。
- Plugin Check は**配布ZIPを展開したディレクトリ**に対して実行する（`wp plugin check <展開先> --slug=saai-knowledge`）。ソースディレクトリに直接かけると `tests/`・`.eslintrc.js`・生成済み `saai-knowledge.zip` 由来のエラー（`compressed_files` / `hidden_files` / `Offloading` 等）が並ぶが、いずれも `files` により配布物へ含まれず審査対象外なので、実物との切り分けが付かない。既定では一部のチェックしか走らないため `--categories=general,plugin_repo,security,performance,accessibility --include-experimental` を付ける。`Domain Path` が実在しないディレクトリを指す場合は `plugin_header_nonexistent_domain_path` で警告される。結果は終了コードでも文言でも判定できない。エラーがあっても exit 0 を返し、メッセージはサイトの言語で出る（dev サイトは日本語）。`--format=csv` を付け、type 列（`ERROR` / `WARNING`。ロケールに関係なく英語）の行を数える。終了コードが 0 以外なら Plugin Check 自体が動いていない。`release-free.sh zip`（`.claude/skills/release-free/scripts/`）はこの方法で判定する。
- `10up/action-wordpress-plugin-deploy` の `BUILD_DIR` にプラグインのソースディレクトリを直接指定すると、`package.json` の `files`（npm-packlist）を一切参照せず、そのディレクトリ配下を丸ごとSVN trunkに同期する。`src/`・`tests/`・`.wordpress-org/`（本来は別の `ASSETS_DIR` でSVNの `assets/` に渡すマーケティング素材）まで公開リポジトリに紛れ込むため、事前に `wp-scripts plugin-zip` でビルド・検証済みのZIPを展開したディレクトリを `BUILD_DIR` に指定する（`deploy-wporg.yml` が確立パターン）。
- リリースのワークフロー（`release.yml`・`release-woo.yml`）は `contents: write` のトークンを持つので、checkout は `persist-credentials: false` にし、トークンは使う手順にだけ渡す（`release-woo.yml` は gh を使う手順の `env:`、`release.yml` は `softprops/action-gh-release` の `token` 入力。既定は `github.token` で、API で Release を作るので git の資格情報は要らない）。checkout の既定（`persist-credentials: true`）ではトークンが `.git/config` に残り、`npm ci` のインストールスクリプトやビルドなど第三者のコードが走る手順から読めて、タグ・Release・コードに書き込めてしまう（有料版の draft なら Publish できる）。無料版は 1.0.4 までこの状態でリリースしていた（#108）。
- 有料版の配布 ZIP は `woo-v<x.y.z>` タグの push で `release-woo.yml` が組み、**draft** Release に保管する（#100）。
  - このリポジトリは public なので、有料版の ZIP を public な Release や Actions の artifact（public リポジトリでは GitHub にログインした誰でもダウンロードできる）に置かない。`ci-js.yml` の build ジョブも ZIP を検証するだけで残さない。
  - draft は書き込み権限のある人にしか見えない。Publish しない。`release-woo.yml` は最後に、Release が draft であることと、各添付の URL がログインしていない curl（`-L` なし）に 404 を返すことを確かめる（公開されていれば 302）。添付の URL は `gh release view woo-v<x.y.z> --json assets --jq '.assets[].url'` で Release から取る。タグ名で組み立てた `releases/download/woo-v<x.y.z>/…` は Release が無くても 404 なので、確かめたことにならない。
  - タグのコミットが main に無くても ZIP は組む（PR ブランチで試せるように）が、`::warning::` を出し、Release の本文の先頭に CAUTION を付ける。
  - ZIP には各ファイルの更新時刻が入る。同じファイルから組み直せば一致するが、CI は checkout とビルドのたびに時刻が変わるので、同じコミットでも run ごとに別の ZIP になる。アップロードした ZIP の控えを 1 つに保つため、同じ版の ZIP は差し替えず、中身を変えたらパッチ版を上げる。タグは `woo-v<x.y.z>` だけで、`verify-woo-zip.sh --tag` が版数の後ろに何か付いたタグを拒否し、ワークフローは Release が既にあるタグを拒否する。
  - `release.yml` の `v*` は `woo-v*` に一致しない（先頭から照合する）ので、無料版と有料版のリリースは混ざらない。
  - ファイル名は `saai-knowledge-for-woocommerce.zip` のまま、版数を付けない（Vendor Dashboard はスラッグとの一致を求める）。版数はタグと Release で表す。
  - `release-woo.yml`（や `release.yml`）を変えたら、マージ前に PR ブランチのコミットへ試しのタグを付けて動かす（タグの push で走る run は、そのコミットにあるワークフローファイルを使う）。成功（`woo-v<今の版>`）と失敗（版数違いのタグ）の両方を見て、draft とタグは消す。タグの push・削除は明示の承認を取る（PR #101）。ゲートの修正でワークフローが変わったら試し直す（既存 Release の確認は gh の文言 `release not found` に頼るので、ランナーの gh で確かめる）。`release.yml` は draft ではなく公開の Release を作り、`make_latest` を指定していないので試しの Release も一時的に Latest になる（watcher への通知は消しても取り消せない）。既存とも次の版とも重ならないタグ（`v0.0.0-issue<番号>` など。`v<次の版>` は使わない）で動かし、`saai-knowledge.zip` が付いたことを見たら `gh release delete <タグ> --yes --cleanup-tag` とローカルのタグの削除で片付け、`gh api repos/{owner}/{repo}/releases/latest --jq .tag_name` が元の版に戻ったことを確かめる（#108）。
- `plugins/saai-knowledge/.wordpress-org/icon-128x128.png` / `icon-256x256.png` は [shinobiashi/saai-brand](https://github.com/shinobiashi/saai-brand) の書き出し（対応表は同リポジトリの `products.json`）なので、ここで直接差し替えない。saai-brand 側で直し、`npm run sync -- saai-knowledge ../saai-knowledge` でコピーしてからこちらで PR にする（#99。バナー `banner-*.png` は対象外）。`.wordpress-org/` が WordPress.org に届くのは `deploy-wporg.yml` を実行したときだけで、このワークフローは `v<version>` タグを checkout するため、送られるのはそのタグ時点の素材。マージ済みのアイコンは、それを含む次の版のデプロイで初めて掲載に出る（既存の版で再実行しても古いまま。assets だけを送るワークフローは無い）。
- リリース前に最新の WordPress / WooCommerce で確かめるときは `npx wp-env start --update` で起動し直す。`--update` を付けないと、前に取得した core と `.wp-env.json` の ZIP（WooCommerce）を使い回す（1.0.3 の確認では最新の 11.2.1 に対し 11.2.0 のままだった）。dev・tests の両方の版数と WordPress.org の最新版との照合は `release-free.sh latest --env` で行う。WP-CLI（cli・tests-cli のベースの `wordpress:cli`）は `--update` でも取り直さないので、CI と同じ版にそろえるには先に `docker pull wordpress:cli` を実行する（`.claude/rules/testing.md`、#105）。ただし版数なしの URL（`downloads.wordpress.org/plugin/<slug>.zip`）は `Stable tag` の版ではなく trunk を返すので、WooCommerce がベータ版になりうる（2026-12-13 は 11.4.0-beta.2。安定版は `<slug>.latest-stable.zip`、直すのは #110）。それまでは、リリースの確認を gitignore 済みの `.wp-env.override.json` で `woocommerce.<x.y.z>.zip` に固定して行う（`plugins` は配列ごと置き換わるので、すべてのプラグインを並べる。終わったら消す）。
- `readme.txt` の Upgrade Notice は 1 版あたり 300 文字以内（WordPress.org の readme 規定）。`release-free.sh check <x.y.z>` が文字数（バイト数ではない）で数える。
