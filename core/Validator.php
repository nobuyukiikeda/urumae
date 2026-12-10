<?php
declare(strict_types=1);

namespace MF;

/**
 * validate のチェック（SPEC 8 章）。CLI・index 生成・テストで共用する。
 * エラーのある記事は公開対象から外れる（PostRepository::isPublic）。
 */
final class Validator
{
    public const REQUIRED = ['title', 'slug', 'description', 'category', 'type', 'status'];
    /** セルフチェックの4項目（各5点） */
    public const QUALITY_ITEMS = ['intent', 'originality', 'accuracy', 'readability'];

    /** 実体験を装う表現（警告） */
    public const EXPERIENCE_PATTERNS = [
        '/(?:実際に|自分で|私も|僕も)?(?:使って|試して|売って|買って|行って|頼んで)みた(?![いくらけ])/u',
        '/(?:私|わたし|僕|筆者|自分)(?:が|は|も)(?:実際に)?(?:売|買|使|試|頼|行)(?:った|いました|ってみ)/u',
        '/私の場合/u',
        '/(?:体験談|口コミ|クチコミ|利用者の声|お客様の声|レビューでは)/u',
        '/[（(]\s*\d{2}代\s*[・\/／]?\s*(?:男性|女性|主婦|会社員)/u',
    ];

    /** 中立性ルールに反しそうな表現（警告） */
    public const NEUTRALITY_PATTERNS = [
        '/おすすめ(?:の)?(?:業者|店|買取店|サービス)/u',
        '/ランキング/u',
        '/今が売り時/u',
        '/(?:絶対に|必ず)(?:高く|損しない|得する)/u',
        '/(?:一番|最も)高く買い取ってくれる/u',
    ];

    public const DEFAULTS = [
        'similarity_title' => 0.6,
        'similarity_headings' => 0.7,
        'min_chars' => 1000,        // 記事単位：これ未満は「短すぎる」警告（length: short でも下回らない）
        'standard_chars' => 2000,   // サイト単位：これ以上を standard 以上の記事として数える
        'standard_ratio' => 0.5,    // サイト単位：公開済み＋予約中のうち standard 以上がこの割合未満なら警告
        'min_h2' => 3,
    ];

    /** site.yml の validate: で上書きした閾値 */
    public static function options(Site $site): array
    {
        return array_merge(self::DEFAULTS, array_filter((array)$site->get('validate', []), 'is_numeric'));
    }

    /**
     * サイト単位の警告（公開やデプロイは止めない）。
     * @param list<array<string,mixed>> $posts index.json の記事（errors・char_count を含む）
     * @return list<string>
     */
    public static function siteWarnings(Site $site, array $posts): array
    {
        $opt = self::options($site);
        $out = [];
        if ($site->get('launch') !== null && $site->launch() === null) {
            $out[] = 'site.yml の launch の書式が正しくないため、初日の例外を使いません（launch: { date: YYYY-MM-DD, count: 1 以上の整数 }）';
        }
        return array_merge($out, self::standardRatioWarnings($site, $posts, $opt));
    }

    /**
     * @param list<array<string,mixed>> $posts
     * @param array<string,mixed> $opt
     * @return list<string>
     */
    private static function standardRatioWarnings(Site $site, array $posts, array $opt): array
    {
        $shown = array_values(array_filter($posts, static fn($p) => ($p['status'] ?? '') === 'published'
            && ($p['published_ts'] ?? null) !== null && ($p['errors'] ?? []) === []));
        if ($shown === []) {
            return [];
        }
        $std = count(array_filter($shown, static fn($p) => (int)($p['char_count'] ?? 0) >= $opt['standard_chars']));
        $ratio = $std / count($shown);
        if ($ratio >= $opt['standard_ratio']) {
            return [];
        }
        return [sprintf('公開済み＋予約中の %d 本のうち、%s字以上の記事が %d 本（%d%%）で、%d%% 未満です。短い記事ばかりにならないよう、standard・long の記事を増やしてください',
            count($shown), number_format((int)$opt['standard_chars']), $std, (int)round($ratio * 100), (int)round($opt['standard_ratio'] * 100))];
    }

    /**
     * 公開中の記事から、非公開（draft・予約中・ブロック中）の記事へのリンク。表示時はリンクを外して文字だけにしている。
     * 警告にもエラーにもしない情報（リンク先が公開されると自動でリンクになる）。存在しない slug は validate の警告で扱う。
     * @param list<array<string,mixed>> $posts index.json の記事
     * @return list<array{file:string,slug:string,to:string,state:string}>
     */
    public static function pendingLinks(array $posts, int $now): array
    {
        $bySlug = [];
        foreach ($posts as $p) {
            $bySlug[$p['slug']] ??= $p;
        }
        $out = [];
        foreach ($posts as $p) {
            if (!PostRepository::isPublic($p, $now)) {
                continue;
            }
            foreach ($p['links'] ?? [] as $to) {
                $q = $bySlug[$to] ?? null;
                if ($q === null || PostRepository::isPublic($q, $now)) {
                    continue;
                }
                $state = ($q['errors'] ?? []) !== [] ? 'ブロック中' : ($q['status'] !== 'published' ? 'draft' : '予約中（' . date('Y-m-d H:i', (int)$q['published_ts']) . '）');
                $out[] = ['file' => $p['file'], 'slug' => $p['slug'], 'to' => $to, 'state' => $state];
            }
        }
        return $out;
    }

    /**
     * ほかのサイトの domain へのリンク（サイト単位の警告。公開やデプロイは止めない）。
     * サイトは売却時に1つずつ切り出すので、サイトどうしの相互リンクは原則として作らない。
     * 記事（draft・予約を含む）・固定ページ・ツールページ・site.yml の原文から、//<domain> の形の URL を探す。
     * @param array<string,string> $others slug => host（Sites::domains。自分のサイトが含まれていても無視する）
     * @return list<string>
     */
    public static function crossSiteLinks(Site $site, array $others): array
    {
        $own = preg_replace('/^www\./u', '', strtolower($site->host())) ?? '';
        $hosts = [];
        foreach ($others as $slug => $host) {
            if ($slug !== $site->slug && $host !== '' && $host !== $own) {
                $hosts[$slug] = $host;
            }
        }
        if ($hosts === []) {
            return [];
        }
        $files = [];
        foreach ([$site->postsDir() => 'md', $site->pagesDir() => 'md', $site->toolsDir() => 'php'] as $dir => $ext) {
            if (!is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                /** @var \SplFileInfo $f */
                if ($f->isFile() && strtolower($f->getExtension()) === $ext) {
                    $files[] = str_replace('\\', '/', $f->getPathname());
                }
            }
        }
        sort($files);
        if (is_file($site->dir . '/site.yml')) {
            $files[] = $site->dir . '/site.yml';
        }
        $out = [];
        foreach ($files as $abs) {
            $text = (string)file_get_contents($abs);
            foreach ($hosts as $slug => $host) {
                if (preg_match('#//(?:www\.)?' . preg_quote($host, '#') . '(?![a-z0-9.-])#iu', $text)) {
                    $rel = ltrim(substr($abs, strlen($site->dir)), '/');
                    $out[] = "ほかのサイト（{$slug}：{$host}）へのリンクがあります：{$rel}（サイトどうしの相互リンクは原則として作りません）";
                }
            }
        }
        return $out;
    }

    /** 固定ページに使えない slug（ルーティングで予約しているパス・自動生成ファイル） */
    public const RESERVED_PAGE_SLUGS = [
        'posts', 'post', 'category', 'categories', 'tag', 'tags', 'tools', 'tool', 'search', 'assets',
        'sitemap', 'sitemap.xml', 'robots', 'robots.txt', 'feed', 'feed.xml', 'rss', 'rss.xml', 'atom',
        'ads.txt', 'index', 'index.php', 'page', 'preview', 'admin', 'wp-admin', 'wp-login.php', 'cache', 'content',
    ];

    /**
     * 固定ページの slug チェック。
     * @param list<string> $slugs content/pages のファイル名（拡張子なし）
     * @return list<array{slug:string,errors:list<string>}>
     */
    public static function validatePages(array $slugs): array
    {
        $out = [];
        foreach ($slugs as $slug) {
            $errors = [];
            if (!preg_match(Site::SLUG_RE, $slug)) {
                $errors[] = "固定ページの slug は英小文字・数字・ハイフンのみです（{$slug}）";
            }
            if (in_array(strtolower($slug), self::RESERVED_PAGE_SLUGS, true)) {
                $errors[] = "固定ページの slug「{$slug}」は予約済みのパスと衝突します。別の名前にしてください";
            }
            if ($errors !== []) {
                $out[] = ['slug' => $slug, 'errors' => $errors];
            }
        }
        return $out;
    }

    /**
     * @param list<array<string,mixed>> $posts PostRepository::parseFile の結果（body 付き）
     * @param array<string,true> $live 既に公開済みの記事（file => true）。判定順で先に並べ、類似・重複・本数超過のエラーが付かないようにする
     * @return array<string,array{errors:list<string>,warnings:list<string>}> file => 結果
     */
    public static function validate(Site $site, array $posts, array $live = []): array
    {
        $opt = self::options($site);
        $cats = $site->categories();
        $threshold = $site->qualityThreshold();
        $perDay = $site->publishPerDay();
        $result = [];
        foreach ($posts as $p) {
            $result[$p['file']] = ['errors' => [], 'warnings' => []];
        }
        $err = static function (array $p, string $msg) use (&$result): void {
            $result[$p['file']]['errors'][] = $msg;
        };
        $warn = static function (array $p, string $msg) use (&$result): void {
            $result[$p['file']]['warnings'][] = $msg;
        };

        // 判定順：公開済み → 公開日時の早いもの → draft、同順位はファイル名。
        // 後から来た方（published_at が新しい・未公開の方）だけに「重複・類似・超過」のエラーを付ける
        usort($posts, static function (array $a, array $b) use ($live): int {
            $ga = isset($live[$a['file']]) ? 0 : 1;
            $gb = isset($live[$b['file']]) ? 0 : 1;
            $ta = ($a['status'] ?? '') === 'published' && $a['published_ts'] !== null ? $a['published_ts'] : PHP_INT_MAX;
            $tb = ($b['status'] ?? '') === 'published' && $b['published_ts'] !== null ? $b['published_ts'] : PHP_INT_MAX;
            return [$ga, $ta, $a['file']] <=> [$gb, $tb, $b['file']];
        });

        $allSlugs = [];
        foreach ($posts as $p) {
            $allSlugs[$p['slug']] = true;
        }
        $seenSlugs = [];
        $perDayCount = [];
        $earlier = [];
        foreach ($posts as $p) {
            if ($p['parse_error'] !== null) {
                $err($p, $p['parse_error']);
                continue;
            }
            $meta = $p['meta'];

            // 必須項目
            foreach (self::REQUIRED as $k) {
                if (!isset($meta[$k]) || $meta[$k] === '' || $meta[$k] === []) {
                    $err($p, "必須項目 {$k} がありません");
                }
            }
            if (!in_array($p['status'], ['draft', 'published'], true)) {
                $err($p, "status は draft か published です（{$p['status']}）");
            }
            if (!in_array($p['type'], ['research', 'column'], true)) {
                $err($p, "type は research か column です（{$p['type']}）");
            }
            if ($p['status'] === 'published' && $p['published_ts'] === null) {
                $err($p, 'published なのに published_at がありません');
            }

            // slug
            if (!preg_match(Site::SLUG_RE, $p['slug'])) {
                $err($p, "slug は英小文字・数字・ハイフンのみです（{$p['slug']}）");
            } elseif ($p['slug'] !== pathinfo($p['file'], PATHINFO_FILENAME)) {
                $err($p, "slug とファイル名が一致しません（{$p['slug']}）");
            }
            if (isset($seenSlugs[$p['slug']])) {
                $err($p, "slug が重複しています（{$seenSlugs[$p['slug']]} と同じ）");
            } else {
                $seenSlugs[$p['slug']] = $p['file'];
            }

            // カテゴリ
            if ($p['category'] !== '' && !isset($cats[$p['category']])) {
                $err($p, "category が site.yml に定義されていません（{$p['category']}）");
            }

            // 冒頭の「この記事でわかること」と本文の囲み
            $summary = $p['summary'] ?? [];
            if (isset($meta['summary']) && !is_array($meta['summary'])) {
                $warn($p, 'summary は箇条書き（YAML のリスト）で書いてください');
            } elseif (count($summary) > 5) {
                $warn($p, sprintf('summary が多すぎます（%d 項目。3〜4項目が目安）', count($summary)));
            }
            foreach ($summary as $s) {
                if (mb_strlen($s, 'UTF-8') > 60) {
                    $warn($p, 'summary の1項目が長すぎます（60字まで）：「' . mb_substr($s, 0, 20, 'UTF-8') . '…」');
                }
            }
            foreach (Markdown::unknownCallouts($p['body']) as $t) {
                $warn($p, "囲みの種類 [!{$t}] は使えません（" . implode('・', array_keys(Markdown::CALLOUTS)) . '）');
            }

            // 出典
            if ($site->requiresSources($p) && $p['sources'] === []) {
                $err($p, 'research 扱いの記事なのに sources が空です');
            }
            foreach ($p['sources'] as $s) {
                if (!preg_match('#^https?://#u', $s)) {
                    $warn($p, "sources に URL でない値があります（{$s}）");
                }
            }

            // 品質
            if ($p['quality_total'] < $threshold) {
                $err($p, "quality.total が合格ライン未満です（{$p['quality_total']} < {$threshold}）");
            }
            $scores = [];
            foreach (self::QUALITY_ITEMS as $k) {
                $v = $p['quality'][$k] ?? null;
                if ($v === null || $v === '') {
                    continue;
                }
                if (!is_int($v) || $v < 0 || $v > 5) {
                    $err($p, "quality.{$k} は 0〜5 の整数です（" . (is_scalar($v) ? (string)$v : '?') . '）');
                    continue;
                }
                $scores[$k] = $v;
            }
            if (count($scores) === count(self::QUALITY_ITEMS) && isset($p['quality']['total'])
                && (int)$p['quality']['total'] !== array_sum($scores)) {
                $err($p, sprintf('quality.total（%d）が4項目の合計（%d）と一致しません', (int)$p['quality']['total'], array_sum($scores)));
            }

            // 類似（先に並ぶ記事と比べる）
            $tg = Similarity::bigrams($p['title']);
            $hg = Similarity::bigrams(implode('', $p['h2']));
            foreach ($earlier as $q) {
                $ts = Similarity::jaccard($tg, $q['tg']);
                if ($ts >= $opt['similarity_title']) {
                    $err($p, sprintf('タイトルが %s と似ています（類似度 %.2f）', $q['slug'], $ts));
                    continue;
                }
                if (count($p['h2']) >= 3 && count($q['h2']) >= 3) {
                    $hs = Similarity::jaccard($hg, $q['hg']);
                    if ($hs >= $opt['similarity_headings']) {
                        $err($p, sprintf('見出し構成が %s と似ています（類似度 %.2f）', $q['slug'], $hs));
                    }
                }
            }
            $earlier[] = ['slug' => $p['slug'], 'tg' => $tg, 'hg' => $hg, 'h2' => $p['h2']];

            // 1日の公開本数
            if ($p['status'] === 'published' && $p['published_ts'] !== null) {
                $day = date('Y-m-d', $p['published_ts']);
                $perDayCount[$day] = ($perDayCount[$day] ?? 0) + 1;
                // launch.date の日は launch.count まで。過ぎた後も、その日に公開した記事は有効のまま
                // （割り振り直しに効かないことは Scheduler 側で守る）
                $limit = $site->dayLimit($day);
                if ($perDayCount[$day] > $limit) {
                    $err($p, $limit > $perDay
                        ? "{$day} の公開本数が launch.count（{$limit}）を超えています"
                        : "{$day} の公開本数が publish_per_day（{$perDay}）を超えています");
                }
            }

            // ---- 警告 ----
            if ($p['char_count'] < $opt['min_chars']) {
                $warn($p, sprintf('本文が短すぎます（%s字 < %s字）', number_format($p['char_count']), number_format((int)$opt['min_chars'])));
            }
            if (count($p['h2']) < $opt['min_h2']) {
                $warn($p, sprintf('h2 が少なめです（%d < %d）', count($p['h2']), $opt['min_h2']));
            }
            foreach ($p['links'] ?? [] as $to) {
                if (!isset($allSlugs[$to])) {
                    $warn($p, "リンク先の記事がありません：/posts/{$to}/（slug の誤り、または削除された記事）");
                }
            }
            $text = $p['title'] . "\n" . $p['body'];
            foreach (self::EXPERIENCE_PATTERNS as $re) {
                if (preg_match($re, $text, $m)) {
                    $warn($p, "実体験を装う表現の疑い：「{$m[0]}」");
                }
            }
            foreach (array_merge(self::NEUTRALITY_PATTERNS, self::sitePatterns($site)) as $re) {
                if (preg_match($re, $text, $m)) {
                    $warn($p, "neutrality_rules に反しそうな表現：「{$m[0]}」");
                }
            }
            if (!$site->requiresSources($p) && $p['sources'] === [] && self::hasUnhedgedNumber($p['body'])) {
                $warn($p, '出典のない数値があります。出典を付けるか「目安」と書いてください');
            }
        }
        return $result;
    }

    /** site.yml の validate.neutrality_words（任意）を正規表現に */
    private static function sitePatterns(Site $site): array
    {
        $out = [];
        foreach ((array)$site->get('validate.neutrality_words', []) as $w) {
            if (is_string($w) && $w !== '') {
                $out[] = '/' . preg_quote($w, '/') . '/u';
            }
        }
        return $out;
    }

    /** 金額・割合を含む文で「目安」「程度」などのぼかしがないものがあるか */
    private static function hasUnhedgedNumber(string $body): bool
    {
        foreach (preg_split('/(?<=[。\n])/u', $body) ?: [] as $sentence) {
            if (preg_match('/\d[\d,.]*\s*(?:円|%|％|万円)/u', $sentence)
                && !preg_match('/目安|程度|前後|くらい|ほど|例えば|たとえば|モデルケース|想定例|計算例/u', $sentence)) {
                return true;
            }
        }
        return false;
    }
}
