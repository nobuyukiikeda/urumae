<?php
declare(strict_types=1);

namespace MF;

/**
 * sites/ の下にあるサイトの一覧と、作業対象のサイトの決め方（tools の slug 省略）。
 *
 * slug の優先順位：
 *   1. 引数の slug
 *   2. ルートの .mf-site（tools/use-site.php で記録する。git 管理外）
 *   3. sites/ にサイトが1つしかなければ、それ
 *   4. どれもなければエラー
 */
final class Sites
{
    public const STATE_FILE = '.mf-site';

    public const SOURCE_ARG = 'arg';
    public const SOURCE_FILE = 'file';
    public const SOURCE_ONLY = 'only';

    /**
     * site.yml のあるサイトの slug（_template など _ で始まるフォルダは除く）。
     * @return list<string>
     */
    public static function slugs(string $root): array
    {
        $out = [];
        foreach (glob(rtrim($root, '/\\') . '/sites/*/site.yml') ?: [] as $yml) {
            $slug = basename(dirname($yml));
            if (!str_starts_with($slug, '_') && preg_match(Site::SLUG_RE, $slug)) {
                $out[] = $slug;
            }
        }
        sort($out);
        return $out;
    }

    public static function stateFile(string $root): string
    {
        return rtrim($root, '/\\') . '/' . self::STATE_FILE;
    }

    /** .mf-site に記録した slug（無ければ null） */
    public static function remembered(string $root): ?string
    {
        $f = self::stateFile($root);
        if (!is_file($f)) {
            return null;
        }
        $slug = trim((string)file_get_contents($f));
        return $slug === '' ? null : $slug;
    }

    public static function remember(string $root, string $slug): void
    {
        self::assertExists($root, $slug);
        if (file_put_contents(self::stateFile($root), $slug . "\n") === false) {
            throw new \RuntimeException('書き込めません: ' . self::STATE_FILE);
        }
    }

    public static function forget(string $root): bool
    {
        $f = self::stateFile($root);
        return !is_file($f) || unlink($f);
    }

    /**
     * 作業対象のサイトを決める。決まらなければ RuntimeException。
     * @return array{slug:string,source:string}
     */
    public static function resolve(?string $arg, string $root): array
    {
        if ($arg !== null && $arg !== '') {
            return ['slug' => $arg, 'source' => self::SOURCE_ARG];
        }
        $remembered = self::remembered($root);
        if ($remembered !== null) {
            try {
                self::assertExists($root, $remembered);
            } catch (\RuntimeException $e) {
                throw new \RuntimeException(self::STATE_FILE . " に記録したサイト「{$remembered}」がありません。"
                    . 'php tools/use-site.php <slug> で選び直してください' . self::listNote($root));
            }
            return ['slug' => $remembered, 'source' => self::SOURCE_FILE];
        }
        $slugs = self::slugs($root);
        if (count($slugs) === 1) {
            return ['slug' => $slugs[0], 'source' => self::SOURCE_ONLY];
        }
        if ($slugs === []) {
            throw new \RuntimeException('サイトがありません（sites/<slug>/site.yml）。php tools/new-site.php <slug> で作ってください');
        }
        throw new \RuntimeException('作業対象のサイトが決まっていません。slug を指定するか、'
            . 'php tools/use-site.php <slug> で選んでください' . self::listNote($root));
    }

    /** 決め方の説明（表示用） */
    public static function sourceLabel(string $source): string
    {
        return match ($source) {
            self::SOURCE_FILE => self::STATE_FILE . ' で選択中',
            self::SOURCE_ONLY => 'sites/ にあるサイトが1つだけのため',
            default => '引数で指定',
        };
    }

    /**
     * サイトごとのホスト名（site.yml の domain。未設定・example.* は除く）。
     * @return array<string,string> slug => host
     */
    public static function domains(string $root): array
    {
        $out = [];
        foreach (self::slugs($root) as $slug) {
            try {
                $host = strtolower((new Site(rtrim($root, '/\\') . '/sites/' . $slug))->host());
            } catch (\Throwable) {
                continue;
            }
            if ($host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) !== false
                || preg_match('/(^|\.)example(\.[a-z]+)?$/u', $host)) {
                continue;
            }
            $out[$slug] = preg_replace('/^www\./u', '', $host) ?? $host;
        }
        return $out;
    }

    private static function assertExists(string $root, string $slug): void
    {
        if (!preg_match(Site::SLUG_RE, $slug) || str_starts_with($slug, '_')) {
            throw new \RuntimeException("slug は英小文字・数字・ハイフンのみです: {$slug}");
        }
        if (!is_file(rtrim($root, '/\\') . "/sites/{$slug}/site.yml")) {
            throw new \RuntimeException("サイトがありません: sites/{$slug}" . self::listNote($root));
        }
    }

    private static function listNote(string $root): string
    {
        $slugs = self::slugs($root);
        return $slugs === [] ? '' : '（サイト: ' . implode(', ', $slugs) . '）';
    }
}
