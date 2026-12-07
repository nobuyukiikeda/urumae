<?php
declare(strict_types=1);

namespace MF;

/**
 * sites/<slug>/state/live.json：一度「公開状態」になった記事の記録（git で管理し、サーバーにもアップロードする）。
 *
 * - 追加：rebuild（build-index・validate・schedule、開発時の自動再生成）で、published_at が過去でエラーのない記事を追加する
 * - 削除：記事ファイルが無くなった（その slug のファイルが1つも無い）ときだけ
 * - 用途：ここに載っている記事は、後からエラーになっても表示を続ける（エラーは警告として報告する）
 *
 * ローカルで作ったものをそのままアップロードする前提。サーバー側で書き換えることはない（本番は rebuild しない）。
 */
final class LiveState
{
    public const VERSION = 1;

    /** @var array<string,array{live_since:string,file:string}> slug => 記録 */
    private array $posts = [];
    private string $loadedJson = '';

    public function __construct(private Site $site)
    {
        $file = $this->file();
        if (is_file($file)) {
            $this->loadedJson = (string)file_get_contents($file);
            $data = json_decode($this->loadedJson, true);
            if (!is_array($data) || !is_array($data['posts'] ?? null)) {
                throw new \RuntimeException("state/live.json が読めません: {$file}");
            }
            foreach ($data['posts'] as $slug => $row) {
                if (is_string($slug) && is_array($row) && isset($row['file'], $row['live_since'])) {
                    $this->posts[$slug] = ['live_since' => (string)$row['live_since'], 'file' => (string)$row['file']];
                }
            }
        }
    }

    public function file(): string
    {
        return $this->site->dir . '/state/live.json';
    }

    /** @return array<string,array{live_since:string,file:string}> */
    public function all(): array
    {
        return $this->posts;
    }

    public function has(string $slug): bool
    {
        return isset($this->posts[$slug]);
    }

    public function add(string $slug, string $file, string $liveSince): void
    {
        $this->posts[$slug] = ['live_since' => $liveSince, 'file' => $file];
    }

    public function setFile(string $slug, string $file): void
    {
        if (isset($this->posts[$slug])) {
            $this->posts[$slug]['file'] = $file;
        }
    }

    public function remove(string $slug): void
    {
        unset($this->posts[$slug]);
    }

    /** 変わったときだけ書き出す（git の差分を増やさない） */
    public function save(): void
    {
        ksort($this->posts);
        $json = json_encode([
            'version' => self::VERSION,
            'note' => '一度公開状態になった記事の記録。build-index・validate・schedule が更新する。手で編集しない。記事ファイルを消したときだけ削除される。',
            'posts' => (object)$this->posts,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        if ($json === $this->loadedJson) {
            return;
        }
        $dir = dirname($this->file());
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $tmp = $this->file() . '.' . getmypid() . '.tmp';
        if (file_put_contents($tmp, $json) === false || !rename($tmp, $this->file())) {
            throw new \RuntimeException('state/live.json を書き込めません: ' . $this->file());
        }
        $this->loadedJson = $json;
    }
}
