<?php
declare(strict_types=1);

namespace MF;

/**
 * 線画の小さなアイコン（24×24、stroke=currentColor）。外部ファイルを読まずにインラインの SVG で出す。
 * - カテゴリのアイコン：site.yml の categories[].icon に下の名前を書く
 * - 本文の囲み（> [!POINT] など）の見出しアイコン
 * どれも自作の単純な図形で、外部のアイコンセットは使っていない。
 */
final class Icons
{
    /** @var array<string,string> 名前 => SVG の中身 */
    private const PATHS = [
        // カテゴリ用
        'chart'    => '<polyline points="3 17 9 11 13 15 21 7"/><polyline points="15 7 21 7 21 13"/>',
        'search'   => '<circle cx="11" cy="11" r="7"/><line x1="16.5" y1="16.5" x2="21" y2="21"/>',
        'scale'    => '<line x1="12" y1="3" x2="12" y2="20"/><line x1="7" y1="20" x2="17" y2="20"/><line x1="4" y1="6" x2="20" y2="6"/><path d="M4 6 1.5 13a2.5 2.5 0 0 0 5 0z"/><path d="M20 6l-2.5 7a2.5 2.5 0 0 0 5 0z"/>',
        'ring'     => '<circle cx="12" cy="14.5" r="6.5"/><path d="M9.5 3h5l1.5 2.5-4 3-4-3z"/>',
        'box'      => '<rect x="3" y="4" width="18" height="5" rx="1"/><path d="M5 9v10a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V9"/><line x1="10" y1="13" x2="14" y2="13"/>',
        'document' => '<path d="M6 3h9l4 4v14H6z"/><polyline points="15 3 15 7 19 7"/><line x1="9" y1="12" x2="16" y2="12"/><line x1="9" y1="16" x2="16" y2="16"/>',
        'alert'    => '<path d="M12 3.5 2.5 20h19z"/><line x1="12" y1="10" x2="12" y2="14"/><line x1="12" y1="17" x2="12" y2="17.01"/>',
        'folder'   => '<path d="M3 6a1 1 0 0 1 1-1h5l2 2h9a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1z"/>',
        // 囲み用
        'bulb'     => '<path d="M9 18h6"/><path d="M10 21h4"/><path d="M12 3a6 6 0 0 0-3.8 10.6c.6.6.8 1.3.8 2.4h6c0-1.1.2-1.8.8-2.4A6 6 0 0 0 12 3z"/>',
        'info'     => '<circle cx="12" cy="12" r="9"/><line x1="12" y1="11" x2="12" y2="16"/><line x1="12" y1="8" x2="12" y2="8.01"/>',
        'calc'     => '<rect x="5" y="3" width="14" height="18" rx="2"/><rect x="8" y="6" width="8" height="3"/><line x1="8.5" y1="13" x2="8.51" y2="13"/><line x1="12" y1="13" x2="12.01" y2="13"/><line x1="15.5" y1="13" x2="15.51" y2="13"/><line x1="8.5" y1="17" x2="8.51" y2="17"/><line x1="12" y1="17" x2="12.01" y2="17"/><line x1="15.5" y1="17" x2="15.51" y2="17"/>',
        'check'    => '<polyline points="4 12.5 9.5 18 20 6"/>',
        'list'     => '<line x1="9" y1="6" x2="20" y2="6"/><line x1="9" y1="12" x2="20" y2="12"/><line x1="9" y1="18" x2="20" y2="18"/><polyline points="3.5 6 4.5 7 6.5 5"/><polyline points="3.5 12 4.5 13 6.5 11"/><polyline points="3.5 18 4.5 19 6.5 17"/>',
    ];

    public static function has(string $name): bool
    {
        return isset(self::PATHS[$name]);
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::PATHS);
    }

    /** 装飾用のインライン SVG（aria-hidden）。知らない名前なら空文字 */
    public static function svg(string $name, string $class = 'icon'): string
    {
        if (!isset(self::PATHS[$name])) {
            return '';
        }
        return '<svg class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '" viewBox="0 0 24 24" width="1em" height="1em" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
            . self::PATHS[$name] . '</svg>';
    }
}
