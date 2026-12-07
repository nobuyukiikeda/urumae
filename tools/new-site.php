<?php
// 使い方: php tools/new-site.php <slug>
// sites/_template をコピーして sites/<slug> を作る。preview_token はランダムに生成する。
declare(strict_types=1);
require dirname(__DIR__) . '/core/php_check.php';
require __DIR__ . '/_cli.php';

[$pos] = mf_args($argv);
$slug = $pos[0] ?? '';
if (!preg_match(MF\Site::SLUG_RE, $slug)) {
    mf_fail('使い方: php tools/new-site.php <slug>（英小文字・数字・ハイフン）');
}
$src = MF_ROOT . '/sites/_template';
$dst = MF_ROOT . '/sites/' . $slug;
if (file_exists($dst)) {
    mf_fail("既にあります: sites/{$slug}");
}

$copy = static function (string $from, string $to) use (&$copy): void {
    mkdir($to, 0755, true);
    foreach (scandir($from) ?: [] as $f) {
        if ($f === '.' || $f === '..') {
            continue;
        }
        is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
    }
};
$copy($src, $dst);

$yml = (string)file_get_contents("$dst/site.yml");
$yml = str_replace(['__SLUG__', '__TOKEN__'], [$slug, bin2hex(random_bytes(24))], $yml);
file_put_contents("$dst/site.yml", $yml);

echo "作成しました: sites/{$slug}\n";
echo "次に site.yml（name、domain、categories など）と content/pages を編集してください。\n";
