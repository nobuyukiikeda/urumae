<?php
declare(strict_types=1);

namespace MF;

/**
 * Markdown → HTML。
 * - Parsedown のセーフモード：本文中の生 HTML はすべてエスケープ、javascript: などの危険な URL は無効化
 * - h2/h3 に id を付け、目次を作る
 * - sponsored の記事では外部リンクに rel="sponsored" を付ける
 */
final class Markdown extends \Parsedown
{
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
