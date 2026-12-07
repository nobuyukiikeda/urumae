<?php
declare(strict_types=1);

namespace MF;

/**
 * 広告枠（SPEC 6.4）。
 * none：何も出力しない（ローダーのスクリプトも出さない）。
 * minimal：記事下に1枠。本文がおよそ4,000字を超える記事に限り、2つ目の h2 の直前に1枠追加。
 * standard：記事上・記事中・記事下の3枠。
 * 自動広告・アンカー・ビネットは使わない（コード側では手動ユニットだけを置く。管理画面側でも自動広告を OFF にすること）。
 */
final class Ads
{
    public const MINIMAL_MIDDLE_CHARS = 4000;

    public function __construct(private Site $site)
    {
    }

    public function enabled(): bool
    {
        return $this->site->adsMode() !== 'none' && $this->client() !== '';
    }

    private function client(): string
    {
        $c = $this->site->str('ads.adsense_client');
        return preg_match('/^ca-pub-\d+$/u', $c) ? $c : '';
    }

    /** <head> に出すローダー */
    public function headScript(): string
    {
        if (!$this->enabled()) {
            return '';
        }
        return '<script async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client='
            . View::esc($this->client()) . '" crossorigin="anonymous"></script>' . "\n";
    }

    /**
     * 記事ページの枠を位置ごとに返す。
     * @param array<string,mixed> $post char_count を含む
     * @return array{top:string,middle:string,bottom:string}
     */
    public function slotsFor(array $post): array
    {
        $slots = ['top' => '', 'middle' => '', 'bottom' => ''];
        if (!$this->enabled()) {
            return $slots;
        }
        $mode = $this->site->adsMode();
        if ($mode === 'minimal') {
            $slots['bottom'] = $this->slot('bottom');
            if ((int)($post['char_count'] ?? 0) > self::MINIMAL_MIDDLE_CHARS) {
                $slots['middle'] = $this->slot('middle');
            }
        } elseif ($mode === 'standard') {
            $slots['top'] = $this->slot('top');
            $slots['middle'] = $this->slot('middle');
            $slots['bottom'] = $this->slot('bottom');
        }
        return $slots;
    }

    private function slot(string $pos): string
    {
        $unit = $this->site->str('ads.slots.' . $pos);
        $unitAttr = preg_match('/^\d+$/u', $unit) ? ' data-ad-slot="' . View::esc($unit) . '"' : '';
        return '<aside class="ad-slot ad-' . View::esc($pos) . '" aria-label="スポンサーリンク">'
            . '<p class="ad-label">スポンサーリンク</p>'
            . '<ins class="adsbygoogle" style="display:block;min-height:250px" data-ad-client="' . View::esc($this->client()) . '"'
            . $unitAttr . ' data-ad-format="rectangle" data-full-width-responsive="false"></ins>'
            . '<script>(adsbygoogle=window.adsbygoogle||[]).push({});</script>'
            . '</aside>';
    }
}
