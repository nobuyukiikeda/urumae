<?php
declare(strict_types=1);

namespace MF;

/**
 * schedule：validate を通過し quality が合格している draft に、
 * 1日 publish_per_day 本ずつ日付を割り振って published にする。予約済みの日は空き枠だけ使う。
 * 並び順は ideas.yml の order（小さいほど先）、無ければファイル名順。
 * site.yml の launch.date の日だけ launch.count 本まで（launch.date が今日より前なら使わない）。
 */
final class Scheduler
{
    public function __construct(private Site $site, private PostRepository $repo)
    {
    }

    /**
     * @return list<array{file:string,slug:string,title:string,published_at:string}>
     */
    public function plan(string $startDate, string $time, ?int $now = null): array
    {
        $now ??= time();
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/u', $startDate) || !strtotime($startDate)) {
            throw new \InvalidArgumentException('--start は YYYY-MM-DD で指定してください');
        }
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/u', $time)) {
            throw new \InvalidArgumentException('--time は HH:MM で指定してください');
        }
        if ($startDate < date('Y-m-d', $now)) {
            throw new \InvalidArgumentException('--start は今日以降の日付にしてください');
        }

        $posts = $this->repo->rebuild();
        $threshold = $this->site->qualityThreshold();
        $perDay = $this->site->publishPerDay();

        // 既に published の日ごとの本数
        $used = [];
        foreach ($posts as $p) {
            if ($p['status'] === 'published' && $p['published_ts'] !== null) {
                $d = date('Y-m-d', $p['published_ts']);
                $used[$d] = ($used[$d] ?? 0) + 1;
            }
        }

        $candidates = array_values(array_filter($posts, static fn($p) =>
            $p['status'] === 'draft' && $p['errors'] === [] && $p['quality_total'] >= $threshold));
        // ideas.yml の order（書く順・公開する順）が付いた記事を先に小さい順で。それ以外はファイル名順
        $order = (new Ideas($this->site))->orderBySlug();
        $rank = static fn(array $p): int => $order[$p['slug']] ?? PHP_INT_MAX;
        usort($candidates, static fn($a, $b) => [$rank($a), $a['file']] <=> [$rank($b), $b['file']]);

        // launch.date の日だけ launch.count 本まで。今日より前の launch.date は使わない
        $today = date('Y-m-d', $now);
        $launch = $this->site->launch();

        $plan = [];
        $day = new \DateTimeImmutable($startDate . ' ' . $time . ':00');
        foreach ($candidates as $p) {
            for ($guard = 0; $guard < 3660; $guard++) {
                $d = $day->format('Y-m-d');
                if (($used[$d] ?? 0) < $this->site->dayLimit($d, $today)) {
                    break;
                }
                $day = $day->modify('+1 day');
            }
            $d = $day->format('Y-m-d');
            $n = $used[$d] ?? 0;
            // 1日に複数本のときは1時間ずつずらす。初日（launch.date）は同じ時刻に出すため1分ずつ（並び順を決めるため）
            $isLaunch = $launch !== null && $d === $launch['date'] && $this->site->dayLimit($d, $today) > $perDay;
            $at = $day->modify('+' . $n . ($isLaunch ? ' minute' : ' hour'));
            $used[$d] = ($used[$d] ?? 0) + 1;
            $plan[] = ['file' => $p['file'], 'slug' => $p['slug'], 'title' => $p['title'], 'published_at' => $at->format('c')];
        }
        return $plan;
    }

    /** @param list<array{file:string,published_at:string}> $plan */
    public function apply(array $plan): void
    {
        foreach ($plan as $row) {
            $abs = $this->site->dir . '/' . $row['file'];
            $raw = (string)file_get_contents($abs);
            $new = FrontMatter::updateFields($raw, ['status' => 'published', 'published_at' => $row['published_at']]);
            file_put_contents($abs, $new, LOCK_EX);
        }
        $this->repo->rebuild();
    }
}
