<?php
declare(strict_types=1);

namespace MF;

/**
 * 記事の読み込みと公開判定。
 * 公開判定は isPublic() の1か所だけで行い、一覧・詳細・検索・sitemap・RSS・関連記事はすべて published() を通す。
 *
 * 判定はローカルだけで行い、結果（cache/index.json と state/live.json）をサーバーにアップロードする。
 * - validate は rebuild()（build-index・validate・schedule、開発モードでの自動再生成）でだけ実行し、結果を index.json に持たせる
 * - 公開を止めるエラー（errors）を持つのは、state/live.json に載っていない記事（draft・予約中・初回公開前）だけ
 * - live.json に載っている記事（一度公開状態になった記事）にエラーが出ても表示は続け、warnings に「公開中のため表示を継続」として入れる
 * - 本番モード（Env::isDevelopment() が false）では rebuild しない。index.json が無い・読めないときは IndexUnavailable（fail closed）
 * - サーバー側の判定は isPublic() の「errors が空・status=published・published_at <= 現在時刻」だけ
 */
final class PostRepository
{
    public const INDEX_VERSION = 5;
    public const LIVE_PREFIX = '公開中のため表示を継続：';

    private Site $site;
    private int $now;
    private bool $autoRebuild;
    /** @var list<array<string,mixed>>|null */
    private ?array $index = null;
    /** @var list<array{slug:string,errors:list<string>}> */
    private array $pageErrors = [];

    /**
     * @param bool|null $autoRebuild null なら Env::isDevelopment() に従う（開発：自動再生成、本番：しない）
     */
    public function __construct(Site $site, ?int $now = null, ?bool $autoRebuild = null)
    {
        $this->site = $site;
        $this->now = $now ?? time();
        $this->autoRebuild = $autoRebuild ?? Env::isDevelopment();
    }

    // ------------------------------------------------------------------
    // 公開判定（唯一の判定箇所）
    // ------------------------------------------------------------------

    /**
     * status=published かつ published_at <= 現在時刻、かつ公開を止めるエラー（index の errors）がないこと。
     * errors は rebuild() で「未公開の記事」にだけ付く（公開済みの記事のエラーは warnings に回る）。
     * @param array<string,mixed> $post
     */
    public static function isPublic(array $post, int $now): bool
    {
        return ($post['status'] ?? '') === 'published'
            && isset($post['published_ts'])
            && is_int($post['published_ts'])
            && $post['published_ts'] <= $now
            && empty($post['errors']);
    }

    /**
     * 公開中の記事（新しい順）。
     * @return list<array<string,mixed>>
     */
    public function published(int $now): array
    {
        $out = array_values(array_filter($this->all(), static fn(array $p) => self::isPublic($p, $now)));
        usort($out, static fn(array $a, array $b) => [$b['published_ts'], $a['slug']] <=> [$a['published_ts'], $b['slug']]);
        return $out;
    }

    /**
     * 詳細表示用。公開中でなければ null（→ 404）。
     * $preview=true のときだけ draft・未来日付・エラーありも返す。
     * @return array<string,mixed>|null
     */
    public function find(string $slug, int $now, bool $preview = false): ?array
    {
        if (!preg_match(Site::SLUG_RE, $slug)) {
            return null;
        }
        if (!$preview) {
            foreach ($this->published($now) as $p) {
                if ($p['slug'] === $slug) {
                    return $this->withBody($p);
                }
            }
            return null;
        }
        foreach ($this->all() as $p) {
            if ($p['slug'] === $slug) {
                return $this->withBody($p);
            }
        }
        return null;
    }

    /** @return list<array<string,mixed>> */
    public function byCategory(string $cat, int $now): array
    {
        return array_values(array_filter($this->published($now), static fn($p) => $p['category'] === $cat));
    }

    /** @return list<array<string,mixed>> */
    public function byTag(string $tag, int $now): array
    {
        return array_values(array_filter($this->published($now), static fn($p) => in_array($tag, $p['tags'], true)));
    }

    /**
     * タイトル・description・タグの部分一致（スペース区切りは AND）。
     * @return list<array<string,mixed>>
     */
    public function search(string $q, int $now): array
    {
        $words = array_values(array_filter(preg_split('/[\s\x{3000}]+/u', mb_strtolower(Text::trim($q), 'UTF-8')) ?: [], static fn($w) => $w !== ''));
        if ($words === []) {
            return [];
        }
        return array_values(array_filter($this->published($now), static function (array $p) use ($words): bool {
            $hay = mb_strtolower($p['title'] . "\n" . $p['description'] . "\n" . implode("\n", $p['tags']), 'UTF-8');
            foreach ($words as $w) {
                if (!str_contains($hay, $w)) {
                    return false;
                }
            }
            return true;
        }));
    }

    /**
     * 関連記事：同じタグ1つにつき2点、同じカテゴリで1点。
     * @param array<string,mixed> $post
     * @return list<array<string,mixed>>
     */
    public function related(array $post, int $now, int $limit = 4): array
    {
        $scored = [];
        foreach ($this->published($now) as $i => $p) {
            if ($p['slug'] === $post['slug']) {
                continue;
            }
            $score = 2 * count(array_intersect($p['tags'], $post['tags'])) + ($p['category'] === $post['category'] ? 1 : 0);
            if ($score > 0) {
                $scored[] = [$score, -$i, $p];
            }
        }
        rsort($scored);
        return array_map(static fn($s) => $s[2], array_slice($scored, 0, $limit));
    }

    /** @return array<string,int> タグ => 公開記事数 */
    public function tagCounts(int $now): array
    {
        $out = [];
        foreach ($this->published($now) as $p) {
            foreach ($p['tags'] as $t) {
                $out[$t] = ($out[$t] ?? 0) + 1;
            }
        }
        arsort($out);
        return $out;
    }

    // ------------------------------------------------------------------
    // 読み込みと index.json
    // ------------------------------------------------------------------

    /**
     * 内部リンクの先が、この時刻に公開中か（存在しない・draft・予約中・ブロック中なら false）。
     * 本文の表示時に Markdown::render に渡し、非公開の記事へのリンクを外す。
     * @return callable(string):bool
     */
    public function linkable(int $now): callable
    {
        $public = [];
        foreach ($this->all() as $p) {
            if (self::isPublic($p, $now)) {
                $public[$p['slug']] = true;
            }
        }
        return static fn(string $slug): bool => isset($public[$slug]);
    }

    /** 全記事（draft・未来日付・エラーありを含む）のメタ情報 */
    public function all(): array
    {
        if ($this->index === null) {
            $this->index = $this->loadIndex();
        }
        return $this->index;
    }

    /** @param array<string,mixed> $post */
    public function withBody(array $post): array
    {
        $raw = (string)@file_get_contents($this->site->dir . '/' . $post['file']);
        [, $body] = FrontMatter::parse($raw);
        $post['body'] = $body;
        return $post;
    }

    public function indexFile(): string
    {
        return $this->site->cacheDir() . '/index.json';
    }

    /** @return list<array<string,mixed>> */
    private function loadIndex(): array
    {
        if (!$this->autoRebuild) {
            // 本番：作り直さない。無い・読めない・形式が古いときは記事を出さない（fail closed）
            $data = $this->readIndexFile();
            if ($data === null) {
                throw new IndexUnavailable('index.json が無いか読めません。ローカルで php tools/build-index.php '
                    . $this->site->slug . ' を実行してアップロードしてください');
            }
            $this->pageErrors = $data['page_errors'] ?? [];
            return $data['posts'];
        }
        $file = $this->indexFile();
        if (is_file($file) && filemtime($file) >= $this->contentMtime()) {
            $data = $this->readIndexFile();
            if ($data !== null) {
                $this->pageErrors = $data['page_errors'] ?? [];
                return $data['posts'];
            }
        }
        return $this->rebuild();
    }

    /** @return array<string,mixed>|null */
    private function readIndexFile(): ?array
    {
        $file = $this->indexFile();
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string)file_get_contents($file), true);
        return is_array($data) && ($data['version'] ?? 0) === self::INDEX_VERSION && is_array($data['posts'] ?? null)
            ? $data : null;
    }

    /**
     * 全記事を読み直して validate し、index.json と state/live.json を書き出す（validate を実行するのはここだけ）。
     * ローカル（CLI・開発モード）専用。本番では呼ばない。
     * @return list<array<string,mixed>>
     */
    public function rebuild(): array
    {
        $now = $this->now;
        $posts = $this->parseAll();

        // state/live.json に載っている記事＝一度公開状態になった記事
        $state = new LiveState($this->site);
        $filesBySlug = [];
        foreach ($posts as $p) {
            $filesBySlug[$p['slug']][] = $p['file'];
        }
        $live = [];
        foreach ($state->all() as $slug => $row) {
            if (!isset($filesBySlug[$slug])) {
                $state->remove($slug); // 記事ファイルを消したときだけ削除
                continue;
            }
            // ファイルを移動（年のフォルダの変更など）していたら記録を付け替える
            $file = in_array($row['file'], $filesBySlug[$slug], true) ? $row['file'] : $filesBySlug[$slug][0];
            $state->setFile($slug, $file);
            $live[$file] = true;
        }

        $results = Validator::validate($this->site, $posts, $live);
        $index = [];
        foreach ($posts as $p) {
            unset($p['body'], $p['meta']);
            $errors = $results[$p['file']]['errors'] ?? [];
            $warnings = $results[$p['file']]['warnings'] ?? [];
            if (isset($live[$p['file']]) && $errors !== []) {
                foreach ($errors as $e) {
                    $warnings[] = self::LIVE_PREFIX . $e;
                }
                $errors = [];
            }
            $p['errors'] = $errors;
            $p['warnings'] = $warnings;
            $index[] = $p;
            // 公開日を過ぎ、エラーのない published 記事を live.json に追加する
            if (!$state->has($p['slug']) && $errors === [] && $p['status'] === 'published'
                && $p['published_ts'] !== null && $p['published_ts'] <= $now && preg_match(Site::SLUG_RE, $p['slug'])) {
                $state->add($p['slug'], $p['file'], (string)$p['published_at']);
            }
        }
        $state->save();
        $this->pageErrors = Validator::validatePages($this->pageSlugs());

        $dir = $this->site->cacheDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $json = json_encode(['version' => self::INDEX_VERSION, 'built_at' => date('c', $now), 'posts' => $index,
            'page_errors' => $this->pageErrors],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        // 書き込みに失敗したら黙って続けず例外にする（空の index.json を作らない）
        $tmp = $this->indexFile() . '.' . getmypid() . '.tmp';
        if (file_put_contents($tmp, $json) === false || !rename($tmp, $this->indexFile())) {
            @unlink($tmp);
            throw new \RuntimeException('index.json を書き込めません: ' . $this->indexFile());
        }
        $this->index = $index;
        return $index;
    }

    /**
     * content/posts の全ファイルを解析（body 付き）。
     * @return list<array<string,mixed>>
     */
    public function parseAll(): array
    {
        $out = [];
        foreach ($this->postFiles() as $file) {
            $out[] = $this->parseFile($file);
        }
        return $out;
    }

    /** @return list<string> 絶対パス */
    public function postFiles(): array
    {
        $dir = $this->site->postsDir();
        if (!is_dir($dir)) {
            return [];
        }
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && strtolower($f->getExtension()) === 'md') {
                $files[] = str_replace('\\', '/', $f->getPathname());
            }
        }
        sort($files);
        return $files;
    }

    /** content/ と site.yml のうち最も新しい更新時刻（ファイル削除も検知するためディレクトリも見る） */
    public function contentMtime(): int
    {
        $max = max((int)@filemtime($this->site->dir . '/site.yml'), (int)@filemtime($this->site->dir . '/state/live.json'));
        $pages = $this->site->pagesDir();
        if (is_dir($pages)) {
            $max = max($max, (int)filemtime($pages), ...array_map('filemtime', glob($pages . '/*.md') ?: [$pages]));
        }
        $dir = $this->site->postsDir();
        if (is_dir($dir)) {
            $max = max($max, (int)filemtime($dir));
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($it as $f) {
                $max = max($max, (int)$f->getMTime());
            }
        }
        return $max;
    }

    /** @return array<string,mixed> */
    public function parseFile(string $abs): array
    {
        $raw = (string)file_get_contents($abs);
        [$meta, $body, $error] = FrontMatter::parse($raw);
        $rel = ltrim(substr(str_replace('\\', '/', $abs), strlen($this->site->dir)), '/');
        $pub = FrontMatter::toTimestamp($meta['published_at'] ?? null);
        $upd = FrontMatter::toTimestamp($meta['updated_at'] ?? null);
        $quality = is_array($meta['quality'] ?? null) ? $meta['quality'] : [];
        $total = isset($quality['total']) && is_numeric($quality['total'])
            ? (int)$quality['total']
            : array_sum(array_map('intval', array_intersect_key($quality, array_flip(['intent', 'originality', 'accuracy', 'readability']))));
        $headings = Markdown::headings($body);
        return [
            'file' => $rel,
            'slug' => (string)($meta['slug'] ?? pathinfo($abs, PATHINFO_FILENAME)),
            'title' => (string)($meta['title'] ?? ''),
            'description' => (string)($meta['description'] ?? ''),
            'category' => (string)($meta['category'] ?? ''),
            'tags' => array_values(array_unique(array_filter(array_map(static fn($t) => Text::trim((string)$t), (array)($meta['tags'] ?? [])), static fn($t) => $t !== ''))),
            'type' => (string)($meta['type'] ?? ''),
            'status' => (string)($meta['status'] ?? ''),
            'published_ts' => $pub,
            'published_at' => $pub === null ? null : date('c', $pub),
            'updated_ts' => $upd,
            'updated_at' => $upd === null ? null : date('c', $upd),
            'keyword' => (string)($meta['keyword'] ?? ''),
            'angle' => (string)($meta['angle'] ?? ''),
            'sources' => array_values(array_filter(array_map(static fn($s) => Text::trim((string)$s), (array)($meta['sources'] ?? [])), static fn($s) => $s !== '')),
            // 記事冒頭の「この記事でわかること」（任意）
            'summary' => array_values(array_filter(array_map(static fn($s) => Text::trim(is_scalar($s) ? (string)$s : ''), (array)($meta['summary'] ?? [])), static fn($s) => $s !== '')),
            'quality' => $quality,
            'quality_total' => $total,
            'sponsored' => ($meta['sponsored'] ?? false) === true,
            'noindex' => ($meta['noindex'] ?? false) === true,
            'h2' => array_values(array_map(static fn($h) => $h['text'], array_filter($headings, static fn($h) => $h['level'] === 2))),
            'char_count' => Markdown::charCount($body),
            'links' => Markdown::internalLinks($body, $this->site->host()),
            'parse_error' => $error,
            'meta' => $meta,
            'body' => $body,
        ];
    }

    // ------------------------------------------------------------------
    // 固定ページ
    // ------------------------------------------------------------------

    /** content/pages にあるファイル名（拡張子なし）。slug として不正なものも含む */
    public function pageSlugs(): array
    {
        return array_map(static fn($f) => pathinfo($f, PATHINFO_FILENAME), glob($this->site->pagesDir() . '/*.md') ?: []);
    }

    /** @return list<array{slug:string,errors:list<string>}> 固定ページの validate 結果（rebuild 時に計算） */
    public function pageErrors(): array
    {
        $this->all();
        return $this->pageErrors;
    }

    /** @return array<string,mixed>|null */
    public function page(string $slug): ?array
    {
        if (!preg_match(Site::SLUG_RE, $slug) || in_array($slug, Validator::RESERVED_PAGE_SLUGS, true)) {
            return null;
        }
        $file = $this->site->pagesDir() . '/' . $slug . '.md';
        if (!is_file($file)) {
            return null;
        }
        [$meta, $body] = FrontMatter::parse((string)file_get_contents($file));
        return [
            'slug' => $slug,
            'title' => (string)($meta['title'] ?? $slug),
            'description' => (string)($meta['description'] ?? ''),
            'order' => (int)($meta['order'] ?? 100),
            'updated_ts' => FrontMatter::toTimestamp($meta['updated_at'] ?? null) ?? (int)filemtime($file),
            'body' => $body,
        ];
    }

    /** @return list<array<string,mixed>> */
    public function pages(): array
    {
        $out = [];
        foreach (glob($this->site->pagesDir() . '/*.md') ?: [] as $f) {
            $p = $this->page(pathinfo($f, PATHINFO_FILENAME));
            if ($p !== null) {
                unset($p['body']);
                $out[] = $p;
            }
        }
        usort($out, static fn($a, $b) => [$a['order'], $a['slug']] <=> [$b['order'], $b['slug']]);
        return $out;
    }
}
