---
paths:
  - "**/*.md"
---

# Markdown 規約（docs/ などのドキュメント）

- テーブル区切り行は `| --- |` 形式（スペースあり）。
- フェンスコードブロックは言語指定必須（図やツリーは `text`）。
- 手元の lint は `npx markdownlint -c .markdownlint.jsonc <ファイル>`。markdownlint-cli 0.31.1 は `-c` を付けないとリポジトリの `.markdownlint.jsonc` を読まず、MD013（行の長さ）を全行に出す。`docs/review-backlog.md` には前からの指摘があるので、変える前の main と件数を比べる。
