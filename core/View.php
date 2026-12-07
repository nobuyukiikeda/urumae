<?php
declare(strict_types=1);

namespace MF;

/**
 * テンプレートの描画。テンプレート内では $this->e() で必ずエスケープする。
 */
final class View
{
    private string $dir;

    public function __construct(?string $dir = null)
    {
        $this->dir = $dir ?? __DIR__ . '/templates';
    }

    public static function esc(mixed $v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    public function e(mixed $v): string
    {
        return self::esc($v);
    }

    /** URL 属性用：http(s) と相対パス以外は捨てる */
    public function url(string $u): string
    {
        $u = Text::trim($u);
        if ($u === '' || preg_match('#^(https?://|/(?!/)|\?|\#)#iu', $u)) {
            return self::esc($u);
        }
        return '#';
    }

    /** JSON-LD 用（</script> を壊さないよう < > & をエスケープ） */
    public function json(mixed $v): string
    {
        return (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
    }

    public function date(?int $ts, string $fmt = 'Y年n月j日'): string
    {
        return $ts === null ? '' : self::esc(date($fmt, $ts));
    }

    /** @param array<string,mixed> $vars */
    public function render(string $template, array $vars = []): string
    {
        if (!preg_match('/^[a-z0-9_-]+$/u', $template)) {
            throw new \InvalidArgumentException('bad template');
        }
        extract($vars, EXTR_SKIP);
        ob_start();
        try {
            include $this->dir . '/' . $template . '.php';
        } finally {
            $out = (string)ob_get_clean();
        }
        return $out;
    }
}
