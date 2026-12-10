<?php
declare(strict_types=1);

namespace MF;

use Symfony\Component\Yaml\Yaml;

/**
 * 1つのサイト（sites/<slug>/）の設定とパス。
 */
final class Site
{
    public const SLUG_RE = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /** @var array<string,mixed> */
    public array $config;
    public string $dir;
    public string $slug;

    /** @param array<string,mixed>|null $config テスト用に設定を直接渡せる */
    public function __construct(string $dir, ?array $config = null)
    {
        $this->dir = rtrim(str_replace('\\', '/', $dir), '/');
        if ($config === null) {
            $file = $this->dir . '/site.yml';
            if (!is_file($file)) {
                throw new \RuntimeException("site.yml が見つかりません: {$file}");
            }
            $config = Yaml::parseFile($file) ?? [];
        }
        $this->config = $config;
        $this->slug = (string)($config['slug'] ?? basename($this->dir));
    }

    public static function load(string $slug): self
    {
        if (!preg_match(self::SLUG_RE, $slug)) {
            throw new \InvalidArgumentException("slug は英小文字・数字・ハイフンのみです: {$slug}");
        }
        $dir = MF_ROOT . '/sites/' . $slug;
        if (!is_dir($dir)) {
            throw new \RuntimeException("サイトがありません: sites/{$slug}");
        }
        return new self($dir);
    }

    public function get(string $path, mixed $default = null): mixed
    {
        $cur = $this->config;
        foreach (explode('.', $path) as $key) {
            if (!is_array($cur) || !array_key_exists($key, $cur)) {
                return $default;
            }
            $cur = $cur[$key];
        }
        return $cur ?? $default;
    }

    public function str(string $path, string $default = ''): string
    {
        $v = $this->get($path, $default);
        return is_scalar($v) ? Text::trim((string)$v) : $default;
    }

    public function name(): string
    {
        return $this->str('name', $this->slug);
    }

    public function baseUrl(): string
    {
        $domain = $this->str('domain');
        if ($domain === '') {
            return '';
        }
        // canonical・OGP・sitemap・RSS・JSON-LD の URL はリクエストから判定せず、常に https://<domain> で組み立てる
        // （さくらは前段のプロキシで SSL を終端するため、PHP からは https かどうかを正しく判定できない）
        $domain = preg_replace('#^[a-z]+://#iu', '', $domain) ?? $domain;
        return 'https://' . rtrim($domain, '/');
    }

    public function host(): string
    {
        return (string)parse_url($this->baseUrl() ?: 'https://localhost', PHP_URL_HOST);
    }

    /** @return array<string,string> slug => name */
    public function categories(): array
    {
        $out = [];
        foreach ((array)$this->get('categories', []) as $c) {
            if (is_array($c) && isset($c['slug'])) {
                $out[(string)$c['slug']] = (string)($c['name'] ?? $c['slug']);
            }
        }
        return $out;
    }

    /** カテゴリのアイコン名（site.yml の categories[].icon。Icons にない名前や未指定なら空文字） */
    public function categoryIcon(string $slug): string
    {
        foreach ((array)$this->get('categories', []) as $c) {
            if (is_array($c) && (string)($c['slug'] ?? '') === $slug) {
                $icon = (string)($c['icon'] ?? '');
                return Icons::has($icon) ? $icon : '';
            }
        }
        return '';
    }

    public function categoryName(string $slug): string
    {
        return $this->categories()[$slug] ?? $slug;
    }

    /** @return array<string,array<string,mixed>> slug => tool 定義 */
    public function tools(): array
    {
        $out = [];
        foreach ((array)$this->get('tools', []) as $t) {
            if (is_array($t) && isset($t['slug']) && preg_match(self::SLUG_RE, (string)$t['slug'])) {
                $out[(string)$t['slug']] = $t;
            }
        }
        return $out;
    }

    /**
     * 出典必須（research 扱い）かどうか。
     * type=research、ymyl=true のサイト、research_categories に含まれるカテゴリ。
     * @param array<string,mixed> $post
     */
    public function requiresSources(array $post): bool
    {
        if (($post['type'] ?? '') === 'research') {
            return true;
        }
        if ($this->get('ymyl', false) === true) {
            return true;
        }
        $rc = array_map('strval', (array)$this->get('research_categories', []));
        return in_array((string)($post['category'] ?? ''), $rc, true);
    }

    public function publishPerDay(): int
    {
        return max(1, (int)$this->get('publish_per_day', 1));
    }

    /**
     * 初日だけ公開本数を増やす例外（site.yml の launch: { date: YYYY-MM-DD, count: N }）。
     * 書式が正しくなければ null（Validator::siteWarnings で警告する）。
     * @return array{date:string,count:int}|null
     */
    public function launch(): ?array
    {
        $l = $this->get('launch');
        if (!is_array($l)) {
            return null;
        }
        $d = $l['date'] ?? null;
        // YAML は引用符なしの日付を UTC 0時のタイムスタンプとして読む
        if (is_int($d)) {
            $d = gmdate('Y-m-d', $d);
        }
        if ($d instanceof \DateTimeInterface) {
            $d = $d->format('Y-m-d');
        }
        $c = $l['count'] ?? null;
        if (!is_string($d) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !strtotime($d) || !is_int($c) || $c < 1) {
            return null;
        }
        return ['date' => $d, 'count' => $c];
    }

    /**
     * その日に公開できる本数。launch.date の日だけ launch.count（publish_per_day より少なければ publish_per_day）。
     * $today を渡すと、launch.date が $today より前のときは例外を使わない（新しい割り振り用）。
     */
    public function dayLimit(string $day, ?string $today = null): int
    {
        $perDay = $this->publishPerDay();
        $l = $this->launch();
        if ($l === null || $day !== $l['date'] || ($today !== null && $l['date'] < $today)) {
            return $perDay;
        }
        return max($perDay, $l['count']);
    }

    public function qualityThreshold(): int
    {
        return (int)$this->get('quality_threshold', 15);
    }

    public function previewToken(): string
    {
        return $this->str('preview_token');
    }

    public function primaryColor(): string
    {
        $c = $this->str('theme.primary_color', '#334155');
        return preg_match('/^#[0-9a-fA-F]{3,8}$/u', $c) ? $c : '#334155';
    }

    public function adsMode(): string
    {
        $m = $this->str('ads.mode', 'none');
        return in_array($m, ['none', 'minimal', 'standard'], true) ? $m : 'none';
    }

    public function postsDir(): string
    {
        return $this->dir . '/content/posts';
    }

    public function pagesDir(): string
    {
        return $this->dir . '/content/pages';
    }

    public function toolsDir(): string
    {
        return $this->dir . '/content/tools';
    }

    public function cacheDir(): string
    {
        return $this->dir . '/cache';
    }
}
