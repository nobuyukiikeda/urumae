<?php
declare(strict_types=1);

namespace MF;

/**
 * Markdown → HTML。
 * - Parsedown のセーフモード：本文中の生 HTML はすべてエスケープ、javascript: などの危険な URL は無効化
 * - h2/h3 に id を付け、目次を作る
 * - sponsored の記事では外部リンクに rel="sponsored" を付ける
 * - 引用の1行目が [!POINT] などなら、アイコン付きの囲みにする（CALLOUTS）
 *     > [!WARN] GPは地金として売れません
 *     > 本文…
 *   [!TYPE] の後ろは囲みの見出し（省略すると種類の名前）。知らない種類はふつうの引用のまま
 */
final class Markdown extends \Parsedown
{
    /** 囲みの種類 => [見出しの既定値, アイコン] */
    public const CALLOUTS = [
        'POINT'   => ['ポイント', 'bulb'],
        'NOTE'    => ['補足', 'info'],
        'WARN'    => ['注意', 'alert'],
        'EXAMPLE' => ['計算例', 'calc'],
        'CHECK'   => ['チェック', 'check'],
    ];
    private const CALLOUT_RE = '/^\[!([A-Za-z]+)\][ \t]*(.*)$/u';

    /** @var list<array{level:int,id:string,text:string}> */
    private array $toc = [];
    private int $headingSeq = 0;
    private bool $sponsored = false;
    private string $siteHost = '';
    /** @var (callable(string):bool)|null 内部リンク（/posts/<slug>/）の先が公開中か。false ならリンクを外して文字だけにする */
    private $linkable = null;
    private bool $markPending = false;
    /** @var list<string> 本文中の内部リンク先の slug */
    private array $internal = [];

    public function __construct()
    {
        $this->setSafeMode(true);
        $this->setBreaksEnabled(false);
    }

    /**
     * @return array{html:string,toc:list<array{level:int,id:string,text:string}>,h2:list<string>}
     */
    public static function render(string $markdown, bool $sponsored = false, string $siteHost = '', ?callable $linkable = null, bool $markPending = false): array
    {
        $md = new self();
        $md->sponsored = $sponsored;
        $md->siteHost = strtolower($siteHost);
        $md->linkable = $linkable;
        $md->markPending = $markPending;
        $html = $md->text($markdown);
        // チェックリスト（- [ ] 項目）：先頭の [ ] を外し、四角の印を付ける（CSS の .task）
        $html = preg_replace('#<li>(\s*<p>)?\[[ xX]\][ \t]+#u', '<li class="task">$1', $html) ?? $html;
        $h2 = [];
        foreach ($md->toc as $t) {
            if ($t['level'] === 2) {
                $h2[] = $t['text'];
            }
        }
        return ['html' => $html, 'toc' => $md->toc, 'h2' => $h2, 'links' => array_values(array_unique($md->internal))];
    }

    /**
     * 本文中の内部リンク（/posts/<slug>/。自サイトの絶対 URL を含む）の slug 一覧。index 生成・validate 用
     * @return list<string>
     */
    public static function internalLinks(string $markdown, string $siteHost = ''): array
    {
        return self::render($markdown, false, $siteHost)['links'];
    }

    /** href が自サイトの記事ページなら slug を返す */
    public static function postSlugFromHref(string $href, string $siteHost = ''): ?string
    {
        $parts = parse_url($href);
        if ($parts === false || !isset($parts['path'])) {
            return null;
        }
        $host = strtolower((string)($parts['host'] ?? ''));
        if ($host !== '' && $host !== strtolower($siteHost) && $host !== 'www.' . strtolower($siteHost)) {
            return null;
        }
        if ($host === '' && isset($parts['scheme'])) {
            return null;
        }
        return preg_match('#^/posts/([a-z0-9]+(?:-[a-z0-9]+)*)/?$#u', $parts['path'], $m) ? $m[1] : null;
    }

    /** 見出しだけを素早く取り出す（index 生成・validate 用） */
    public static function headings(string $markdown): array
    {
        $out = [];
        $inFence = false;
        foreach (preg_split('/\R/u', $markdown) ?: [] as $line) {
            if (preg_match('/^\s{0,3}(```|~~~)/u', $line)) {
                $inFence = !$inFence;
                continue;
            }
            if (!$inFence && preg_match('/^(#{2,3})\s+(.+?)\s*#*\s*$/u', $line, $m)) {
                $out[] = ['level' => strlen($m[1]), 'text' => self::plain($m[2])];
            }
        }
        return $out;
    }

    /** Markdown を素のテキストに（文字数カウント・抜粋用） */
    public static function plain(string $md): string
    {
        $s = preg_replace('/```.*?```/su', '', $md) ?? $md;
        $s = preg_replace('/!\[[^\]]*\]\([^)]*\)/u', '', $s) ?? $s;
        $s = preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $s) ?? $s;
        $s = preg_replace('/^\s{0,3}(#{1,6}|>|[-*+]|\d+\.)\s*/mu', '', $s) ?? $s;
        $s = preg_replace('/^\[![A-Za-z]+\][ \t]*/mu', '', $s) ?? $s;
        $s = str_replace(['**', '__', '`', '|'], '', $s);
        $s = preg_replace('/^[\s:\-]+$/mu', '', $s) ?? $s;
        return trim($s);
    }

    public static function charCount(string $md): int
    {
        return mb_strlen(preg_replace('/\s+/u', '', self::plain($md)) ?? '', 'UTF-8');
    }

    protected function blockHeader($Line)
    {
        $block = parent::blockHeader($Line);
        if (!is_array($block)) {
            return $block;
        }
        $name = $block['element']['name'] ?? '';
        if ($name === 'h2' || $name === 'h3') {
            $id = 'h-' . (++$this->headingSeq);
            $block['element']['attributes'] = ['id' => $id];
            $text = (string)($block['element']['text'] ?? '');
            $this->toc[] = ['level' => (int)substr($name, 1), 'id' => $id, 'text' => self::plain($text)];
        }
        return $block;
    }

    /** 空行をはさんだ引用は Parsedown ではつながるが、囲みの前後では別のブロックに分ける */
    protected function blockQuoteContinue($Line, array $Block)
    {
        if (isset($Block['interrupted']) && $Line['text'][0] === '>') {
            $first = (string)($Block['element']['text'][0] ?? '');
            $next = (string)preg_replace('/^>[ ]?/', '', $Line['text']);
            if (preg_match(self::CALLOUT_RE, $first) || preg_match(self::CALLOUT_RE, $next)) {
                return null;
            }
        }
        return parent::blockQuoteContinue($Line, $Block);
    }

    /** 引用の1行目が [!TYPE] なら囲みにする */
    protected function blockQuoteComplete($Block)
    {
        $lines = $Block['element']['text'] ?? [];
        if (!is_array($lines) || $lines === [] || !preg_match(self::CALLOUT_RE, (string)$lines[0], $m)) {
            return $Block;
        }
        $type = strtoupper($m[1]);
        if (!isset(self::CALLOUTS[$type])) {
            return $Block;
        }
        [$label, $icon] = self::CALLOUTS[$type];
        $title = trim($m[2]) !== '' ? trim($m[2]) : $label;
        $body = array_slice($lines, 1);
        while ($body !== [] && trim((string)$body[0]) === '') {
            array_shift($body);
        }
        $children = [[
            'name' => 'p',
            'attributes' => ['class' => 'callout-title'],
            'handler' => 'elements',
            'text' => [
                ['name' => 'span', 'attributes' => ['class' => 'callout-icon'], 'rawHtml' => Icons::svg($icon), 'allowRawHtmlInSafeMode' => true],
                ['name' => 'span', 'handler' => 'line', 'text' => $title],
            ],
        ]];
        if ($body !== []) {
            $children[] = ['name' => 'div', 'attributes' => ['class' => 'callout-body'], 'handler' => 'lines', 'text' => $body];
        }
        $Block['element'] = [
            'name' => 'div',
            'attributes' => ['class' => 'callout callout-' . strtolower($type)],
            'handler' => 'elements',
            'text' => $children,
        ];
        return $Block;
    }

    /**
     * 本文中の [!TYPE] のうち、CALLOUTS にない種類（validate 用）
     * @return list<string>
     */
    public static function unknownCallouts(string $markdown): array
    {
        preg_match_all('/^\s{0,3}>[ ]?\[!([A-Za-z]+)\]/mu', $markdown, $m);
        return array_values(array_unique(array_filter($m[1], static fn($t) => !isset(self::CALLOUTS[strtoupper($t)]))));
    }

    protected function inlineLink($Excerpt)
    {
        $link = parent::inlineLink($Excerpt);
        if (!is_array($link)) {
            return $link;
        }
        $href = (string)($link['element']['attributes']['href'] ?? '');
        $slug = self::postSlugFromHref($href, $this->siteHost);
        if ($slug !== null) {
            $this->internal[] = $slug;
            if ($this->linkable !== null && !($this->linkable)($slug)) {
                // リンク先が非公開：公開されるまでリンクを外して文字だけにする（公開されると次の表示から自動でリンクになる）
                $link['element']['name'] = 'span';
                $link['element']['attributes'] = $this->markPending
                    ? ['class' => 'link-pending', 'title' => 'リンク先は非公開のため、公開されるまでリンクを外しています']
                    : [];
                if ($link['element']['attributes'] === []) {
                    unset($link['element']['attributes']);
                }
            }
            return $link;
        }
        $host = strtolower((string)parse_url($href, PHP_URL_HOST));
        if ($host !== '' && $host !== $this->siteHost) {
            $rel = ['noopener'];
            if ($this->sponsored) {
                array_unshift($rel, 'sponsored');
            }
            $link['element']['attributes']['rel'] = implode(' ', $rel);
        }
        return $link;
    }

    protected function inlineUrl($Excerpt)
    {
        $link = parent::inlineUrl($Excerpt);
        if (is_array($link) && $this->sponsored) {
            $link['element']['attributes']['rel'] = 'sponsored noopener';
        }
        return $link;
    }

    /**
     * 2つ目の h2 の直前に HTML を差し込む。h2 が2つ未満なら差し込まない。
     */
    public static function insertBeforeSecondH2(string $html, string $insert): string
    {
        if ($insert === '') {
            return $html;
        }
        $first = strpos($html, '<h2');
        if ($first === false) {
            return $html;
        }
        $second = strpos($html, '<h2', $first + 3);
        if ($second === false) {
            return $html;
        }
        return substr($html, 0, $second) . $insert . substr($html, $second);
    }
}
