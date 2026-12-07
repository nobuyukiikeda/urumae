<?php
declare(strict_types=1);

namespace MF;

/**
 * 本番の URL に実際にリクエストを送って、公開後の状態を確かめる（tools/smoke-test.php）。
 * 通信は fetch に任せる（テストでは代役を渡す）。リダイレクトは追わない。
 *
 * fetch(string $url): array{status:int, location:?string, body:string, error:?string}
 *   status は通信できなかったとき 0。location は Location ヘッダー（無ければ null）。
 */
final class SmokeTest
{
    /** 中身が返ってきたら「漏れている」とみなす文字列 */
    private const LEAK_MARKERS = ['<?php', 'preview_token', 'live_since', '"built_at"', 'neutrality_rules', 'declare(strict_types'];

    /** @var list<array{ok:?bool,item:string,url:string,detail:string}> */
    private array $rows = [];
    /** @var callable(string):array{status:int,location:?string,body:string,error:?string} */
    private $fetch;

    /**
     * @param callable(string):array{status:int,location:?string,body:string,error:?string} $fetch
     * @param string|null $initialUrl 初期ドメイン経由のキットのルート（例: https://acct.sakura.ne.jp/media-factory）。未設定ならその確認は飛ばす
     */
    public function __construct(private Site $site, callable $fetch, private ?string $initialUrl = null, ?int $now = null)
    {
        $this->fetch = $fetch;
        $this->now = $now ?? time();
        $this->initialUrl = $initialUrl === null || trim($initialUrl) === '' ? null : rtrim(trim($initialUrl), '/');
    }

    private int $now;

    /** @return list<array{ok:?bool,item:string,url:string,detail:string}> ok=null は確認できず飛ばした項目 */
    public function run(): array
    {
        $this->rows = [];
        $base = $this->site->baseUrl();
        if ($base === '') {
            $this->add(false, 'site.yml の domain', '', 'domain が空です');
            return $this->rows;
        }
        $repo = new PostRepository($this->site, $this->now, false);
        $posts = $repo->all();
        $public = array_values(array_filter($posts, fn($p) => PostRepository::isPublic($p, $this->now)));
        usort($public, static fn($a, $b) => $b['published_ts'] <=> $a['published_ts']);
        $post = $public[0] ?? null;
        $tagged = array_values(array_filter($public, static fn($p) => $p['tags'] !== []))[0] ?? null;

        // ---- 1. https の各ページが 200 ----
        $pages = [['トップ', '/']];
        if ($post !== null) {
            $pages[] = ['記事', '/posts/' . $post['slug'] . '/'];
            $pages[] = ['カテゴリ', '/category/' . $post['category'] . '/'];
        }
        if ($tagged !== null) {
            $pages[] = ['タグ', '/tag/' . rawurlencode($tagged['tags'][0]) . '/'];
        }
        $pages[] = ['検索', '/search/?q=' . rawurlencode($tagged['tags'][0] ?? '金')];
        foreach ($this->site->tools() as $tool) {
            $pages[] = ['ツール', '/tools/' . $tool['slug'] . '/'];
        }
        $pages[] = ['sitemap.xml', '/sitemap.xml'];
        $pages[] = ['robots.txt', '/robots.txt'];
        $bodies = [];
        foreach ($pages as [$item, $path]) {
            $r = $this->get($base . $path);
            $this->add($r['status'] === 200, $item . ' が 200', $base . $path, $this->describe($r));
            $bodies[$path] = $r['body'];
        }
        if ($post === null) {
            $this->add(null, '記事・カテゴリ・タグ', '', '公開中の記事がないため確かめていません');
        }

        // ---- 2. http → https の 301 が1回だけ ----
        foreach (array_unique(['/', $post !== null ? '/posts/' . $post['slug'] . '/' : '/']) as $path) {
            $http = 'http://' . substr($base, strlen('https://')) . $path;
            $r = $this->get($http);
            $want = $base . $path;
            if ($r['status'] !== 301 || $r['location'] !== $want) {
                $this->add(false, 'http → https の 301', $http, $this->describe($r) . "（期待: 301 → {$want}）");
                continue;
            }
            $r2 = $this->get($want);
            $this->add($r2['status'] === 200, 'http → https の 301 が1回だけ（転送先が 200）', $http,
                '301 → ' . $want . ' → ' . $this->describe($r2));
        }

        // ---- 3. 初期ドメイン経由は本来のドメインへ 301 ----
        $slug = basename($this->site->dir);
        if ($this->initialUrl === null) {
            $this->add(null, '初期ドメイン経由の転送・非公開ファイル', '', 'INITIAL_URL（--initial-url）が未設定のため確かめていません');
        } else {
            $paths = ['/'];
            if ($post !== null) {
                $paths[] = '/posts/' . $post['slug'] . '/';
            }
            foreach ($paths as $path) {
                $url = $this->initialUrl . '/sites/' . $slug . '/public' . $path;
                $r = $this->get($url);
                $want = $base . $path;
                $this->add($r['status'] === 301 && $r['location'] === $want, '初期ドメイン経由 → 本来のドメインへ 301', $url,
                    $this->describe($r) . "（期待: 301 → {$want}）");
            }
            // ---- 4. 非公開のファイルが見えない ----
            foreach ([
                '/core/bootstrap.php', '/vendor/autoload.php', '/tools/validate.php',
                "/sites/{$slug}/site.yml", "/sites/{$slug}/state/live.json", "/sites/{$slug}/cache/index.json",
                "/sites/{$slug}/content/pages/about.md",
            ] as $path) {
                $this->forbidden($this->initialUrl . $path);
            }
        }
        $this->forbidden($base . '/.htaccess');

        // ---- 5. 404 になるべき URL ----
        $this->expect404('存在しない記事', $base . '/posts/smoke-test-no-such-post-' . substr(md5((string)$this->now), 0, 6) . '/');
        $hidden = array_values(array_filter($posts, fn($p) => $p['status'] === 'published' && !PostRepository::isPublic($p, $this->now)
            && !str_starts_with($p['slug'], DeployCheck::SAMPLE_PREFIX)));
        if ($hidden === []) {
            $this->add(null, '予約中・ブロック中の記事が 404', '', '該当する記事がありません');
        }
        foreach (array_slice($hidden, 0, 3) as $p) {
            $this->expect404(($p['errors'] !== [] ? 'ブロック中' : '予約中') . 'の記事', $base . '/posts/' . $p['slug'] . '/');
        }
        $samples = array_values(array_filter($posts, static fn($p) => str_starts_with($p['slug'], DeployCheck::SAMPLE_PREFIX)));
        if ($samples === []) {
            $this->add(null, 'サンプル記事が 404', '', 'サンプル記事はありません（削除済み）');
        }
        foreach ($samples as $p) {
            $this->expect404('サンプル記事', $base . '/posts/' . $p['slug'] . '/');
        }

        // ---- 6. 広告 none なら広告のタグが出ない ----
        if ($this->site->adsMode() === 'none') {
            foreach (['/' => 'トップ', ($post !== null ? '/posts/' . $post['slug'] . '/' : null) => '記事'] as $path => $item) {
                if ($path === '' || !isset($bodies[$path])) {
                    continue;
                }
                $leak = str_contains($bodies[$path], 'adsbygoogle') || str_contains($bodies[$path], 'googlesyndication');
                $this->add(!$leak, "広告 none：{$item}に adsbygoogle が無い", $base . $path, $leak ? '広告のタグが含まれています' : 'なし');
            }
        } else {
            $this->add(null, '広告のタグ', '', "ads.mode が {$this->site->adsMode()} のため確かめていません");
        }
        return $this->rows;
    }

    /** @param list<array{ok:?bool}> $rows */
    public static function failed(array $rows): int
    {
        return count(array_filter($rows, static fn($r) => $r['ok'] === false));
    }

    private function forbidden(string $url): void
    {
        $r = $this->get($url);
        $leak = '';
        foreach (self::LEAK_MARKERS as $m) {
            if (str_contains($r['body'], $m)) {
                $leak = $m;
                break;
            }
        }
        $ok = in_array($r['status'], [403, 404], true) && $leak === '';
        $this->add($ok, '中身が見えない（403 か 404）', $url, $this->describe($r) . ($leak !== '' ? "（中身が返っています: {$leak}）" : ''));
    }

    private function expect404(string $item, string $url): void
    {
        $r = $this->get($url);
        $this->add($r['status'] === 404, $item . 'が 404', $url, $this->describe($r));
    }

    /** @return array{status:int,location:?string,body:string,error:?string} */
    private function get(string $url): array
    {
        $r = ($this->fetch)($url);
        return ['status' => (int)($r['status'] ?? 0), 'location' => $r['location'] ?? null, 'body' => (string)($r['body'] ?? ''), 'error' => $r['error'] ?? null];
    }

    /** @param array{status:int,location:?string,error:?string} $r */
    private function describe(array $r): string
    {
        if ($r['status'] === 0) {
            return '接続できません' . ($r['error'] ? "：{$r['error']}" : '');
        }
        return 'HTTP ' . $r['status'] . ($r['location'] !== null ? ' → ' . $r['location'] : '');
    }

    private function add(?bool $ok, string $item, string $url, string $detail): void
    {
        $this->rows[] = ['ok' => $ok, 'item' => $item, 'url' => $url, 'detail' => $detail];
    }
}
