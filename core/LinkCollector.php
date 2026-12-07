<?php
declare(strict_types=1);

namespace MF;

/**
 * 記事（draft・予約を含む全件）・固定ページ・ツールページから外部リンクを集める（check-links 用）。
 */
final class LinkCollector
{
    public function __construct(private Site $site)
    {
    }

    /**
     * @return array<string,list<string>> URL => 出現場所の一覧
     */
    public function collect(): array
    {
        $repo = new PostRepository($this->site);
        $app = new App($this->site);
        $found = [];
        $add = static function (string $url, string $where) use (&$found): void {
            $found[$url] ??= [];
            if (!in_array($where, $found[$url], true)) {
                $found[$url][] = $where;
            }
        };

        foreach ($repo->all() as $p) {
            $post = $repo->withBody($p);
            $where = $p['file'] . '（' . $p['status'] . '）';
            foreach ($this->extract(Markdown::render($post['body'], false, $this->site->host())['html']) as $u) {
                $add($u, $where);
            }
            foreach ($p['sources'] as $u) {
                if (preg_match('#^https?://#iu', $u)) {
                    $add($u, $where . ' sources');
                }
            }
        }
        foreach ($repo->pages() as $pg) {
            foreach ($this->extract($app->handle('GET', '/' . $pg['slug'] . '/')->body) as $u) {
                $add($u, 'content/pages/' . $pg['slug'] . '.md');
            }
        }
        foreach (array_keys($this->site->tools()) as $slug) {
            if (is_file($this->site->toolsDir() . '/' . $slug . '.php')) {
                foreach ($this->extract($app->handle('GET', '/tools/' . $slug . '/')->body) as $u) {
                    $add($u, 'content/tools/' . $slug . '.php');
                }
            }
        }
        ksort($found);
        return $found;
    }

    /** HTML から自サイト以外の http(s) リンクを取り出す */
    public function extract(string $html): array
    {
        preg_match_all('/\shref="(https?:\/\/[^"]+)"/iu', $html, $m);
        $out = [];
        $self = strtolower($this->site->host());
        foreach ($m[1] as $raw) {
            $u = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (strtolower((string)parse_url($u, PHP_URL_HOST)) !== $self) {
                $out[$u] = true;
            }
        }
        return array_keys($out);
    }
}
