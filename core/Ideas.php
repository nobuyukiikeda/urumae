<?php
declare(strict_types=1);

namespace MF;

use Symfony\Component\Yaml\Yaml;

/**
 * sites/<slug>/ideas.yml（記事ネタのストック）の読み書き。
 * plan-ideas / write-articles スキルは、このファイルを直接編集せず tools/ideas.php を使う。
 */
final class Ideas
{
    public const STATUSES = ['idea', 'writing', 'done', 'failed'];
    public const LAYERS = ['顕在', '潜在'];
    /** 書き出すときの項目の並び */
    public const FIELDS = ['id', 'title', 'keyword', 'angle', 'layer', 'category', 'type', 'reader', 'status', 'slug', 'reason', 'created'];
    /** タイトル案の文字がこの割合以上ほかに含まれていたら「要確認」（tools/similar の coverage） */
    public const COVERAGE_WARN = 0.5;

    private const DEFAULT_HEADER = "# 記事ネタのストック（plan-ideas が追記し、write-articles が使う）\n"
        . "# 直接編集せず php tools/ideas.php を使う。status: idea → writing → done | failed\n";

    public function __construct(private readonly Site $site)
    {
    }

    public function file(): string
    {
        return $this->site->dir . '/ideas.yml';
    }

    /** @return list<array<string,mixed>> id 順。id が無いものには採番する */
    public function load(): array
    {
        $file = $this->file();
        if (!is_file($file)) {
            return [];
        }
        $data = Yaml::parseFile($file) ?? [];
        $list = is_array($data) ? (array)($data['ideas'] ?? []) : [];
        $ideas = [];
        $max = 0;
        foreach ($list as $row) {
            if (is_array($row)) {
                $max = max($max, (int)($row['id'] ?? 0));
            }
        }
        foreach ($list as $row) {
            if (!is_array($row) || Text::trim((string)($row['title'] ?? '')) === '') {
                continue;
            }
            if ((int)($row['id'] ?? 0) <= 0) {
                $row['id'] = ++$max;
            }
            $row['id'] = (int)$row['id'];
            $row['status'] = in_array($row['status'] ?? 'idea', self::STATUSES, true) ? $row['status'] : 'idea';
            $ideas[] = $row;
        }
        usort($ideas, static fn($a, $b) => $a['id'] <=> $b['id']);
        return $ideas;
    }

    /** @param list<array<string,mixed>> $ideas */
    public function save(array $ideas): void
    {
        $file = $this->file();
        $header = self::DEFAULT_HEADER;
        if (is_file($file)) {
            $lines = [];
            foreach (explode("\n", str_replace("\r\n", "\n", (string)file_get_contents($file))) as $line) {
                if (!str_starts_with($line, '#')) {
                    break;
                }
                $lines[] = $line;
            }
            if ($lines !== []) {
                $header = implode("\n", $lines) . "\n";
            }
        }
        usort($ideas, static fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);
        $out = $header . ($ideas === [] ? "ideas: []\n" : "ideas:\n");
        foreach ($ideas as $idea) {
            $row = [];
            foreach (self::FIELDS as $k) {
                if (isset($idea[$k]) && $idea[$k] !== '') {
                    $row[$k] = $idea[$k];
                }
            }
            foreach ($idea as $k => $v) { // 知らない項目も消さない
                if (!array_key_exists($k, $row) && $v !== null && $v !== '') {
                    $row[$k] = $v;
                }
            }
            $out .= '  - ' . Yaml::dump($row, 0) . "\n";
        }
        $tmp = $file . '.tmp';
        if (file_put_contents($tmp, $out, LOCK_EX) === false || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException("書き込めません: {$file}");
        }
    }

    /** @param list<array<string,mixed>> $ideas */
    public static function find(array $ideas, int $id): ?int
    {
        foreach ($ideas as $i => $idea) {
            if ((int)$idea['id'] === $id) {
                return $i;
            }
        }
        return null;
    }

    /**
     * 既存の記事（draft 含む）とネタから、タイトル案に似ているものを返す。
     * @param list<array<string,mixed>>|null $ideas
     * @return list<array{kind:string,id:string,status:string,title:string,keyword:string,score:float,jaccard:float}>
     */
    public function similar(string $title, ?array $ideas = null, ?int $excludeIdea = null, ?string $excludeSlug = null, float $min = 0.3): array
    {
        $rows = [];
        foreach ((new PostRepository($this->site))->all() as $p) {
            if ($excludeSlug !== null && $p['slug'] === $excludeSlug) {
                continue;
            }
            $rows[] = ['kind' => 'post', 'id' => $p['slug'], 'status' => $p['status'], 'title' => $p['title'], 'keyword' => $p['keyword']];
        }
        foreach ($ideas ?? $this->load() as $idea) {
            if ($excludeIdea !== null && (int)$idea['id'] === $excludeIdea) {
                continue;
            }
            if ($excludeSlug !== null && ($idea['slug'] ?? null) === $excludeSlug) {
                continue;
            }
            $rows[] = ['kind' => 'idea', 'id' => '#' . $idea['id'], 'status' => (string)$idea['status'],
                'title' => (string)$idea['title'], 'keyword' => (string)($idea['keyword'] ?? '')];
        }
        foreach ($rows as &$r) {
            $r['score'] = round(Similarity::coverage($title, $r['title']), 3);
            $r['jaccard'] = round(Similarity::score($title, $r['title']), 3);
        }
        unset($r);
        $rows = array_values(array_filter($rows, static fn($r) => $r['score'] >= $min || $r['jaccard'] >= $min));
        usort($rows, static fn($a, $b) => [$b['score'], $b['jaccard']] <=> [$a['score'], $a['jaccard']]);
        return $rows;
    }

    /** validate がタイトル類似でエラーにする基準 */
    public function hardThreshold(): float
    {
        return (float)$this->site->get('validate.similarity_title', Validator::DEFAULTS['similarity_title']);
    }

    /**
     * keywords.yml のキーワードごとに、記事とネタの数を数える。
     * @return list<array{category:string,kw:string,priority:string,posts:int,ideas:array<string,int>,angles:list<string>}>
     */
    public function coverage(): array
    {
        $kwFile = $this->site->dir . '/keywords.yml';
        $data = is_file($kwFile) ? (Yaml::parseFile($kwFile) ?? []) : [];
        $postsByKw = [];
        $anglesByKw = [];
        foreach ((new PostRepository($this->site))->all() as $p) {
            $k = self::normKw($p['keyword']);
            $postsByKw[$k] = ($postsByKw[$k] ?? 0) + 1;
            if ($p['angle'] !== '') {
                $anglesByKw[$k][] = $p['angle'];
            }
        }
        $ideasByKw = [];
        foreach ($this->load() as $idea) {
            $k = self::normKw((string)($idea['keyword'] ?? ''));
            $ideasByKw[$k][$idea['status']] = ($ideasByKw[$k][$idea['status']] ?? 0) + 1;
            if (!empty($idea['angle']) && $idea['status'] !== 'done') {
                $anglesByKw[$k][] = (string)$idea['angle'];
            }
        }
        $out = [];
        foreach ((array)($data['keywords'] ?? []) as $cat => $list) {
            foreach ((array)$list as $row) {
                $kw = is_array($row) ? (string)($row['kw'] ?? '') : (string)$row;
                if (Text::trim($kw) === '') {
                    continue;
                }
                $k = self::normKw($kw);
                $out[] = [
                    'category' => (string)$cat,
                    'kw' => $kw,
                    'priority' => is_array($row) ? (string)($row['priority'] ?? 'mid') : 'mid',
                    'posts' => $postsByKw[$k] ?? 0,
                    'ideas' => $ideasByKw[$k] ?? [],
                    'angles' => array_values(array_unique($anglesByKw[$k] ?? [])),
                ];
            }
        }
        return $out;
    }

    /** @return list<string> keywords.yml の angles */
    public function angles(): array
    {
        $kwFile = $this->site->dir . '/keywords.yml';
        $data = is_file($kwFile) ? (Yaml::parseFile($kwFile) ?? []) : [];
        return array_values(array_map('strval', (array)($data['angles'] ?? [])));
    }

    public static function normKw(string $kw): string
    {
        return preg_replace('/[\s\x{3000}]+/u', ' ', Text::trim(mb_convert_kana($kw, 'asKV', 'UTF-8'))) ?? $kw;
    }
}
