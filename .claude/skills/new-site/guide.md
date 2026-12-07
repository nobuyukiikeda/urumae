# new-site の書き方の基準

## site.yml
- concept：「誰に」「何を」「どんな立場で」を2〜3文で。売り込みの言葉（最安・No.1 など）は使わない
- personas：顕在層＝すでに行動を決めていて具体的な答えを探す人。潜在層＝きっかけがあって気になり始めた人
- neutrality_rules：紹介料・広告で中立性が揺らぎやすいテーマなら必ず書く（ランキング禁止、業者名は事実＋出典のみ など）
- ymyl：お金・健康・法律の判断に直結するテーマが中心なら true（全記事が research＝出典必須になる）
- research_categories：価格・相場・税金・法律・トラブル・仕様を扱うカテゴリを入れる
- categories：slug は英小文字とハイフン。5〜8個。記事が10本以上入りそうな粒度にする
- style：です・ます調、結論を先に、数値には出典、モデルケースの明示、は基本として入れる

## keywords.yml
- 1キーワード＝1記事の主題になる粒度（「金 買取」より「切れたネックレス 買取」）
- 最初の30本はロングテール中心。激戦の大キーワードは priority: low で残しておく
- angles（切り口）は雛形のままでよい。サイトに合う切り口があれば足す

## 固定ページ
- about（運営者情報）に必ず入れる文：
  「当サイトの記事は、AIを活用して調査・作成しています。出典の記載や内容の自動チェックなど、当サイトの基準を満たした記事のみを公開しています。」
  人が確認・監修していると読める表現は書かない
- 中立の立場で運営するサイトなら、about に「特定の事業者とは関係がない、中立の立場で運営している」ことを書く
- 使える差し込み：{{site.name}} {{site.url}} {{site.domain}} {{operator.name}} {{operator.contact}}
  {{operator.related_businesses}} {{ads.policy}} {{analytics.policy}}
- 固定ページの slug に posts、category、tag、tools、search、sitemap.xml、rss などの予約語を使わない
