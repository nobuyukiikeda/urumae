<?php
declare(strict_types=1);

namespace MF;

/**
 * validate --deploy の判定（アップロードしてよいか）。
 *
 * アップロードを止める（blockers）のは次のどれかがあるときだけ：
 * - 公開中の記事のエラー（「公開中のため表示を継続」の警告）
 * - 固定ページの slug の衝突など、固定ページのエラー
 * - index.json の生成に失敗した、または読めない
 * - 今回のデプロイで表示されなくなる記事：前回デプロイした index.json の控えでは
 *   「ブロックされておらず status=published」だったのに、今回はブロックされる記事
 *   （live.json に記録される前にサーバー側で表示が始まった記事を、編集ミスで消す事故を防ぐ）
 *
 * - サンプル記事（slug が sample- で始まる）が status=published になっている（tools/remove-samples で消す）
 *
 * draft・予約中の記事のエラーは一覧に出すだけで、アップロードは止めない（index.json で止まっているため公開されない）。
 */
final class DeployCheck
{
    /** サンプル記事の slug の接頭辞。本番には出さない */
    public const SAMPLE_PREFIX = 'sample-';

    /**
     * @param string|null $lastDeployedIndex 前回デプロイした index.json の控え。無ければ比較しない
     * @return array{
     *   ok: bool,
     *   blockers: list<array{type:string,target:string,reasons:list<string>}>,
     *   pending: list<array{target:string,status:string,reasons:list<string>}>,
     *   notices: list<array{target:string,reasons:list<string>}>,
     *   compared: bool
     * }
     */
    public static function run(Site $site, ?string $lastDeployedIndex, ?int $now = null): array
    {
        $now ??= time();
        $blockers = [];
        $pending = [];
        $notices = [];

        // 1. index.json を作り直し、本番と同じ読み方で読めることを確かめる
        try {
            (new PostRepository($site, $now, true))->rebuild();
            $prod = new PostRepository($site, $now, false);
            $posts = $prod->all();
            $pageErrors = $prod->pageErrors();
        } catch (\Throwable $e) {
            $blockers[] = ['type' => 'index', 'target' => 'cache/index.json', 'reasons' => ['index.json を生成できない、または読めません：' . $e->getMessage()]];
            return ['ok' => false, 'blockers' => $blockers, 'pending' => [], 'notices' => [], 'compared' => false];
        }

        // 2. 公開中の記事のエラー（警告に回したもの）
        foreach ($posts as $p) {
            $live = array_values(array_filter($p['warnings'], static fn($w) => str_starts_with($w, PostRepository::LIVE_PREFIX)));
            if ($live !== []) {
                $blockers[] = ['type' => 'live_error', 'target' => $p['file'], 'reasons' => $live];
            }
            if ($p['errors'] !== []) {
                $pending[] = ['target' => $p['file'], 'status' => self::state($p, $now), 'reasons' => $p['errors']];
            }
        }

        // 2b. サンプル記事を本番に出さない（予約中・エラーでも published なら止める）
        foreach ($posts as $p) {
            if (str_starts_with($p['slug'], self::SAMPLE_PREFIX) && $p['status'] === 'published') {
                $blockers[] = ['type' => 'sample', 'target' => $p['file'], 'reasons' => [
                    'サンプル記事が status=published です。php tools/remove-samples.php ' . $site->slug . ' で削除するか、status を draft にしてください']];
            }
        }

        // 3. 固定ページのエラー
        foreach ($pageErrors as $pe) {
            $blockers[] = ['type' => 'page', 'target' => 'content/pages/' . $pe['slug'] . '.md', 'reasons' => $pe['errors']];
        }

        // 4. 前回デプロイ時は表示できたのに、今回ブロックされる記事
        $compared = false;
        if ($lastDeployedIndex !== null && is_file($lastDeployedIndex)) {
            $last = json_decode((string)file_get_contents($lastDeployedIndex), true);
            if (!is_array($last) || !is_array($last['posts'] ?? null)) {
                $blockers[] = ['type' => 'index', 'target' => $lastDeployedIndex, 'reasons' => ['前回デプロイした index.json の控えが読めません。控えを確認するか削除してください']];
            } else {
                $compared = true;
                $current = [];
                foreach ($posts as $p) {
                    $current[$p['slug']] ??= $p;
                }
                foreach ($last['posts'] as $q) {
                    if (!is_array($q) || ($q['status'] ?? '') !== 'published' || !empty($q['errors']) || !isset($q['slug'])) {
                        continue; // 前回もブロック済み・draft
                    }
                    $p = $current[$q['slug']] ?? null;
                    if ($p === null) {
                        $notices[] = ['target' => (string)($q['file'] ?? $q['slug']), 'reasons' => ['記事ファイルが無くなりました（削除）']];
                    } elseif ($p['errors'] !== []) {
                        $blockers[] = ['type' => 'newly_blocked', 'target' => $p['file'], 'reasons' => $p['errors']];
                    } elseif ($p['status'] !== 'published') {
                        $notices[] = ['target' => $p['file'], 'reasons' => ['status を ' . $p['status'] . ' に変更しました']];
                    }
                }
            }
        }

        return ['ok' => $blockers === [], 'blockers' => $blockers, 'pending' => $pending, 'notices' => $notices, 'compared' => $compared];
    }

    /** @param array<string,mixed> $p */
    private static function state(array $p, int $now): string
    {
        if ($p['status'] !== 'published') {
            return 'draft';
        }
        return $p['published_ts'] !== null && $p['published_ts'] > $now ? '予約中' : '初回公開前';
    }

    /** 前回デプロイした index.json の控えの場所 */
    public static function lastDeployedPath(Site $site): string
    {
        return MF_ROOT . '/deploy/last-deployed/' . $site->slug . '.index.json';
    }
}
