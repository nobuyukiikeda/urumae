<?php
declare(strict_types=1);

namespace MF;

/**
 * リクエストを処理して Response を返す（echo しないのでテストから呼べる）。
 */
final class App
{
    public const PER_PAGE = 10;

    private PostRepository $repo;
    private View $view;
    private Ads $ads;
    private int $now;

    /**
     * @param bool|null $development null なら Env::isDevelopment()。false（本番）では index.json を作り直さない
     */
    private bool $development;

    public function __construct(private Site $site, ?int $now = null, ?bool $development = null)
    {
        $this->now = $now ?? time();
        $this->development = $development ?? Env::isDevelopment();
        $this->repo = new PostRepository($site, $this->now, $this->development);
        $this->view = new View();
        $this->ads = new Ads($site);
    }

    /**
     * 本番で、site.yml の domain 以外のホスト名（初期ドメイン、www 付きなど）や、初期ドメイン経由のパス
     * （/media-factory/sites/<slug>/public/...）で来たアクセスを、https://<domain> の同じパスへ 301 で転送する。
     * 開発モードと、domain が未設定のときは転送しない。転送が不要なら null。
     * @param array<string,mixed> $server $_SERVER（HTTP_HOST・REQUEST_URI・SCRIPT_NAME を使う）
     */
    public function canonicalRedirect(array $server): ?Response
    {
        if ($this->development || $this->site->str('domain') === '') {
            return null;
        }
        $want = strtolower($this->site->host());
        $host = strtolower((string)($server['HTTP_HOST'] ?? ''));
        $host = preg_replace('/:\d+$/u', '', $host) ?? $host;
        $uri = (string)($server['REQUEST_URI'] ?? '/');
        $path = (string)parse_url($uri, PHP_URL_PATH);
        $query = (string)parse_url($uri, PHP_URL_QUERY);
        // front controller（public/index.php）より上のパス。独自ドメインなら空、初期ドメイン経由なら /media-factory/sites/<slug>/public
        $prefix = rtrim(str_replace('\\', '/', dirname((string)($server['SCRIPT_NAME'] ?? '/index.php'))), '/.');
        $viaPrefix = $prefix !== '' && ($path === $prefix || str_starts_with($path, $prefix . '/'));
        if ($host === $want && !$viaPrefix) {
            return null;
        }
        $rest = $viaPrefix ? substr($path, strlen($prefix)) : $path;
        if ($rest === '' || $rest === '/index.php') {
            $rest = '/';
        }
        $location = $this->site->baseUrl() . $rest . ($query !== '' ? '?' . $query : '');
        return new Response(301, '', ['Location' => $location, 'Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function repo(): PostRepository
    {
        return $this->repo;
    }

    /** @param array<string,mixed> $query */
    public function handle(string $method, string $uri, array $query = []): Response
    {
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            return new Response(405, 'Method Not Allowed', ['Content-Type' => 'text/plain; charset=UTF-8', 'Allow' => 'GET, HEAD']);
        }
        $path = rawurldecode((string)parse_url($uri, PHP_URL_PATH));
        if ($path === '' || !mb_check_encoding($path, 'UTF-8') || str_contains($path, "\0") || str_contains($path, '..')) {
            return $this->notFound();
        }
        [$route, $args] = Router::match($path);
        $q = static fn(string $k): string => isset($query[$k]) && is_string($query[$k]) ? $query[$k] : '';
        try {
            return $this->dispatch($route, $args, $q, $query);
        } catch (IndexUnavailable $e) {
            return $this->unavailable($e);
        }
    }

    /** @param array<string,string> $args @param array<string,mixed> $query */
    private function dispatch(string $route, array $args, \Closure $q, array $query): Response
    {
        return match ($route) {
            'home' => $this->home($this->pageNum($q('page'))),
            'post' => $this->post($args['p'], $q('preview')),
            'categories' => $this->categories(),
            'category' => $this->category($args['p'], $this->pageNum($q('page'))),
            'tag' => $this->tag($args['p'], $this->pageNum($q('page'))),
            'search' => $this->search(mb_substr(Text::trim($q('q')), 0, 100, 'UTF-8')),
            'tool' => $this->tool($args['p'], $query),
            'page' => $this->page($args['p']),
            'sitemap' => $this->sitemap(),
            'robots' => $this->robots(),
            'feed' => $this->feed(),
            'css' => $this->css(),
            'redirect' => new Response(301, '', ['Location' => $args['p']]),
            default => $this->notFound(),
        };
    }

    private function pageNum(string $v): int
    {
        return ctype_digit($v) && (int)$v >= 1 && (int)$v <= 10000 ? (int)$v : 1;
    }

    // ------------------------------------------------------------------

    private function home(int $page): Response
    {
        return $this->listing($this->repo->published($this->now), $page, [
            'heading' => '新着記事',
            'title' => $this->site->name() . ($this->site->str('tagline') !== '' ? '｜' . $this->site->str('tagline') : ''),
            'description' => Text::oneLine($this->site->str('concept')),
            'path' => '/',
            'crumbs' => [],
            'isHome' => true,
        ]);
    }

    private function category(string $slug, int $page): Response
    {
        $cats = $this->site->categories();
        if (!isset($cats[$slug])) {
            return $this->notFound();
        }
        return $this->listing($this->repo->byCategory($slug, $this->now), $page, [
            'heading' => $cats[$slug],
            'title' => $cats[$slug] . '｜' . $this->site->name(),
            'description' => $cats[$slug] . 'の記事一覧',
            'path' => '/category/' . $slug . '/',
            'crumbs' => [['カテゴリ', '/category/'], [$cats[$slug], '/category/' . $slug . '/']],
        ]);
    }

    private function tag(string $tag, int $page): Response
    {
        $posts = $this->repo->byTag($tag, $this->now);
        if ($posts === []) {
            return $this->notFound();
        }
        $path = '/tag/' . rawurlencode($tag) . '/';
        return $this->listing($posts, $page, [
            'heading' => '「' . $tag . '」の記事',
            'title' => $tag . 'の記事一覧｜' . $this->site->name(),
            'description' => $tag . 'に関する記事の一覧',
            'path' => $path,
            'crumbs' => [['タグ：' . $tag, $path]],
        ]);
    }

    /** @param list<array<string,mixed>> $posts */
    private function listing(array $posts, int $page, array $opt): Response
    {
        $total = count($posts);
        $pages = max(1, (int)ceil($total / self::PER_PAGE));
        if ($page > $pages) {
            return $this->notFound();
        }
        $slice = array_slice($posts, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $canonical = $opt['path'] . ($page > 1 ? '?page=' . $page : '');
        $body = $this->view->render('list', [
            'site' => $this->site,
            'heading' => $opt['heading'],
            'posts' => $slice,
            'page' => $page,
            'pages' => $pages,
            'basePath' => $opt['path'],
            'isHome' => $opt['isHome'] ?? false,
        ]);
        return $this->layout($body, [
            'title' => $page > 1 ? $opt['title'] . '（' . $page . 'ページ目）' : $opt['title'],
            'description' => $opt['description'],
            'path' => $canonical,
            'crumbs' => $opt['crumbs'],
        ]);
    }

    private function categories(): Response
    {
        $counts = [];
        foreach ($this->repo->published($this->now) as $p) {
            $counts[$p['category']] = ($counts[$p['category']] ?? 0) + 1;
        }
        $body = $this->view->render('categories', ['site' => $this->site, 'counts' => $counts,
            'tags' => $this->repo->tagCounts($this->now)]);
        return $this->layout($body, [
            'title' => 'カテゴリ一覧｜' . $this->site->name(),
            'description' => $this->site->name() . 'のカテゴリ一覧',
            'path' => '/category/',
            'crumbs' => [['カテゴリ', '/category/']],
        ]);
    }

    private function search(string $q): Response
    {
        $results = $q === '' ? [] : $this->repo->search($q, $this->now);
        $body = $this->view->render('search', ['site' => $this->site, 'q' => $q, 'posts' => $results]);
        return $this->layout($body, [
            'title' => ($q !== '' ? '「' . $q . '」の検索結果' : 'サイト内検索') . '｜' . $this->site->name(),
            'description' => 'サイト内検索',
            'path' => '/search/',
            'robots' => 'noindex,follow',
            'crumbs' => [['検索', '/search/']],
            'q' => $q,
        ]);
    }

    private function post(string $slug, string $previewParam): Response
    {
        $token = $this->site->previewToken();
        $preview = $token !== '' && $previewParam !== '' && hash_equals($token, $previewParam);
        $post = $this->repo->find($slug, $this->now, $preview);
        if ($post === null) {
            return $this->notFound();
        }
        $isPreviewOnly = !PostRepository::isPublic($post, $this->now);
        // 非公開の記事へのリンクは文字だけにする（プレビューでは点線で印を付ける）
        $md = Markdown::render($post['body'], $post['sponsored'], $this->site->host(), $this->repo->linkable($this->now), $preview || $isPreviewOnly);
        $slots = $this->ads->slotsFor($post);
        $html = Markdown::insertBeforeSecondH2($md['html'], $slots['middle']);
        $catName = $this->site->categoryName($post['category']);
        $path = '/posts/' . $post['slug'] . '/';
        $url = $this->abs($path);

        $jsonld = [
            [
                '@context' => 'https://schema.org',
                '@type' => 'Article',
                'headline' => $post['title'],
                'description' => $post['description'],
                'datePublished' => $post['published_at'],
                'dateModified' => $post['updated_at'] ?? $post['published_at'],
                'mainEntityOfPage' => $url,
                'author' => ['@type' => 'Organization', 'name' => $this->operatorName()],
                'publisher' => ['@type' => 'Organization', 'name' => $this->operatorName()],
            ],
            $this->breadcrumbLd([[$catName, '/category/' . $post['category'] . '/'], [$post['title'], $path]]),
        ];

        $body = $this->view->render('post', [
            'site' => $this->site,
            'post' => $post,
            'html' => $html,
            'toc' => $md['toc'],
            'slots' => $slots,
            'catName' => $catName,
            'related' => $this->repo->related($post, $this->now),
            'preview' => $isPreviewOnly,
        ]);
        $robots = ($isPreviewOnly || $preview || $post['noindex']) ? 'noindex,nofollow' : null;
        $res = $this->layout($body, [
            'title' => $post['title'] . '｜' . $this->site->name(),
            'description' => $post['description'],
            'path' => $path,
            'ogType' => 'article',
            'robots' => $robots,
            'jsonld' => $jsonld,
            'crumbs' => [[$catName, '/category/' . $post['category'] . '/'], [$post['title'], $path]],
            'preview' => $isPreviewOnly,
            'adsHead' => true,
        ]);
        if ($robots !== null) {
            $res->headers['X-Robots-Tag'] = 'noindex, nofollow';
        }
        if ($preview) {
            $res->headers['Cache-Control'] = 'no-store';
        }
        return $res;
    }

    private function page(string $slug): Response
    {
        $page = $this->repo->page($slug);
        if ($page === null) {
            return $this->notFound();
        }
        $md = Markdown::render($page['body'], false, $this->site->host(), $this->repo->linkable($this->now));
        $html = $this->pagePlaceholders($md['html']);
        $body = $this->view->render('page', ['site' => $this->site, 'page' => $page, 'html' => $html]);
        return $this->layout($body, [
            'title' => $page['title'] . '｜' . $this->site->name(),
            'description' => $page['description'] !== '' ? $page['description'] : $page['title'],
            'path' => '/' . $slug . '/',
            'crumbs' => [[$page['title'], '/' . $slug . '/']],
        ]);
    }

    /** 固定ページ内の {{...}} を site.yml の値（エスケープ済み）に置き換える */
    private function pagePlaceholders(string $html): string
    {
        $contact = $this->site->str('operator.contact_url');
        $contactHtml = preg_match('#^https?://#u', $contact)
            ? '<p><a class="button" href="' . View::esc($contact) . '" rel="noopener">お問い合わせフォームを開く</a></p>'
            : '<p class="notice">お問い合わせフォームは現在準備中です。</p>';
        $related = array_filter(array_map('strval', (array)$this->site->get('operator.related_businesses', [])), 'strlen');
        $relatedHtml = $related === []
            ? '<p>当サイトの運営者は、記事で扱う分野の特定の事業者と資本関係、業務提携、広告契約を持っていません。</p>'
            : '<ul>' . implode('', array_map(static fn($r) => '<li>' . View::esc($r) . '</li>', $related)) . '</ul>';
        $map = [
            '{{site.name}}' => View::esc($this->site->name()),
            '{{site.domain}}' => View::esc($this->site->str('domain')),
            // URL は Parsedown の自動リンクと混ざらないよう、プレースホルダーごと <a> に置き換える
            '{{site.url}}' => '<a href="' . View::esc($this->site->baseUrl() . '/') . '">' . View::esc($this->site->baseUrl() . '/') . '</a>',
            '{{operator.name}}' => View::esc($this->operatorName()),
            '{{operator.contact}}' => $contactHtml,
            '{{operator.related_businesses}}' => $relatedHtml,
            '{{ads.policy}}' => $this->ads->enabled()
                ? '<p>当サイトは Google AdSense による広告を掲載しています。広告枠には「スポンサーリンク」と表示しています。</p>'
                : '<p>当サイトは現在、広告を掲載していません。掲載を始める場合は、このページで内容をお知らせします。</p>',
            '{{analytics.policy}}' => $this->site->str('analytics.ga4_id') !== ''
                ? '<p>当サイトはアクセス解析に Google アナリティクス（GA4）を使っています。</p>'
                : '<p>アクセス解析ツールを導入した場合は、このページで内容をお知らせします。</p>',
        ];
        // Parsedown は {{ }} を <p>{{...}}</p> として出すので、段落ごと置き換える
        foreach ($map as $k => $v) {
            $html = str_replace(['<p>' . $k . '</p>', $k], [$v, $v], $html);
        }
        return $html;
    }

    /** @param array<string,mixed> $query */
    private function tool(string $slug, array $query): Response
    {
        $tools = $this->site->tools();
        $file = $this->site->toolsDir() . '/' . $slug . '.php';
        if (!isset($tools[$slug]) || !is_file($file)) {
            return $this->notFound();
        }
        $tool = $tools[$slug];
        $view = $this->view;
        $site = $this->site;
        $run = static function () use ($file, $view, $site, $query, $tool): string {
            $e = static fn($v): string => View::esc($v);
            ob_start();
            try {
                include $file;
            } finally {
                $out = (string)ob_get_clean();
            }
            return $out;
        };
        $inner = $run();
        $body = $this->view->render('tool', ['site' => $this->site, 'tool' => $tool, 'inner' => $inner]);
        return $this->layout($body, [
            'title' => (string)$tool['name'] . '｜' . $this->site->name(),
            'description' => (string)($tool['description'] ?? $tool['name']),
            'path' => '/tools/' . $slug . '/',
            'crumbs' => [[(string)$tool['name'], '/tools/' . $slug . '/']],
        ]);
    }

    /** index.json が無い・読めない（本番）：記事を出さずに 503（fail closed） */
    private function unavailable(IndexUnavailable $e): Response
    {
        error_log('[media-factory] ' . $this->site->slug . ': ' . $e->getMessage());
        $body = '<article class="post"><h1 class="post-title">ただいま記事を表示できません</h1>'
            . '<div class="post-body"><p>サイトの更新作業中です。しばらくしてから、もう一度お試しください。</p></div></article>';
        $res = $this->layout($body, [
            'title' => 'メンテナンス中｜' . $this->site->name(),
            'description' => '',
            'path' => null,
            'robots' => 'noindex,nofollow',
            'crumbs' => [],
        ]);
        $res->status = 503;
        $res->headers['Retry-After'] = '3600';
        $res->headers['Cache-Control'] = 'no-store';
        return $res;
    }

    public function notFound(): Response
    {
        $body = $this->view->render('404', ['site' => $this->site]);
        $res = $this->layout($body, [
            'title' => 'ページが見つかりません｜' . $this->site->name(),
            'description' => '',
            'path' => null,
            'robots' => 'noindex,follow',
            'crumbs' => [],
        ]);
        $res->status = 404;
        return $res;
    }

    // ------------------------------------------------------------------
    // 自動生成
    // ------------------------------------------------------------------

    private function sitemap(): Response
    {
        $urls = [['/', null]];
        $posts = $this->repo->published($this->now);
        foreach ($this->site->categories() as $slug => $_) {
            $urls[] = ['/category/' . $slug . '/', null];
        }
        foreach ($posts as $p) {
            if (!$p['noindex']) {
                $urls[] = ['/posts/' . $p['slug'] . '/', $p['updated_ts'] ?? $p['published_ts']];
            }
        }
        foreach ($this->repo->pages() as $p) {
            $urls[] = ['/' . $p['slug'] . '/', $p['updated_ts']];
        }
        foreach ($this->site->tools() as $slug => $_) {
            if (is_file($this->site->toolsDir() . '/' . $slug . '.php')) {
                $urls[] = ['/tools/' . $slug . '/', null];
            }
        }
        $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($urls as [$path, $ts]) {
            $x .= '  <url><loc>' . View::esc($this->abs($path)) . '</loc>'
                . ($ts ? '<lastmod>' . date('c', $ts) . '</lastmod>' : '') . "</url>\n";
        }
        $x .= "</urlset>\n";
        return new Response(200, $x, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    private function robots(): Response
    {
        $t = "User-agent: *\nAllow: /\nDisallow: /search/\n\nSitemap: " . $this->abs('/sitemap.xml') . "\n";
        return new Response(200, $t, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    private function feed(): Response
    {
        $posts = array_slice($this->repo->published($this->now), 0, 20);
        $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom"><channel>' . "\n"
            . '<title>' . View::esc($this->site->name()) . '</title>'
            . '<link>' . View::esc($this->abs('/')) . '</link>'
            . '<description>' . View::esc($this->site->str('tagline')) . '</description>'
            . '<language>ja</language>'
            . '<atom:link href="' . View::esc($this->abs('/feed.xml')) . '" rel="self" type="application/rss+xml"/>' . "\n";
        foreach ($posts as $p) {
            $u = $this->abs('/posts/' . $p['slug'] . '/');
            $x .= '<item><title>' . View::esc($p['title']) . '</title>'
                . '<link>' . View::esc($u) . '</link><guid>' . View::esc($u) . '</guid>'
                . '<pubDate>' . date(DATE_RSS, $p['published_ts']) . '</pubDate>'
                . '<description>' . View::esc($p['description']) . "</description></item>\n";
        }
        $x .= "</channel></rss>\n";
        return new Response(200, $x, ['Content-Type' => 'application/rss+xml; charset=UTF-8']);
    }

    private function css(): Response
    {
        $file = __DIR__ . '/assets/style.css';
        return new Response(200, (string)file_get_contents($file), [
            'Content-Type' => 'text/css; charset=UTF-8',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    // ------------------------------------------------------------------

    /** @param array<string,mixed> $opt */
    private function layout(string $content, array $opt): Response
    {
        $crumbs = $opt['crumbs'] ?? [];
        $jsonld = $opt['jsonld'] ?? ($crumbs !== [] ? [$this->breadcrumbLd($crumbs)] : []);
        $html = $this->view->render('layout', [
            'site' => $this->site,
            'content' => $content,
            'title' => $opt['title'],
            'description' => Text::truncate(Text::trim((string)$opt['description']), 160),
            'canonical' => $opt['path'] === null ? null : $this->abs($opt['path']),
            'robots' => $opt['robots'] ?? null,
            'ogType' => $opt['ogType'] ?? 'website',
            'jsonld' => $jsonld,
            'crumbs' => $crumbs,
            'preview' => $opt['preview'] ?? false,
            'adsHead' => ($opt['adsHead'] ?? false) ? $this->ads->headScript() : '',
            'pages' => $this->repo->pages(),
            'q' => $opt['q'] ?? '',
            'cssVersion' => (string)@filemtime(__DIR__ . '/assets/style.css'),
        ]);
        return new Response(200, $html);
    }

    /** @param list<array{0:string,1:string}> $crumbs */
    private function breadcrumbLd(array $crumbs): array
    {
        $items = [['@type' => 'ListItem', 'position' => 1, 'name' => 'ホーム', 'item' => $this->abs('/')]];
        foreach ($crumbs as $i => [$name, $path]) {
            $items[] = ['@type' => 'ListItem', 'position' => $i + 2, 'name' => $name, 'item' => $this->abs($path)];
        }
        return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items];
    }

    private function abs(string $path): string
    {
        return $this->site->baseUrl() . $path;
    }

    private function operatorName(): string
    {
        return $this->site->str('operator.name', $this->site->name());
    }
}
