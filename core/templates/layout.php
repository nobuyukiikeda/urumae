<?php
/** @var \MF\View $this */
/** @var \MF\Site $site */
$ga4 = $site->str('analytics.ga4_id');
$ga4 = preg_match('/^G-[A-Z0-9]+$/u', $ga4) ? $ga4 : '';
$gsc = $site->str('analytics.gsc_verification');
$logo = $site->str('theme.logo_text', $site->name());
?><!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $this->e($title) ?></title>
<?php if ($description !== ''): ?><meta name="description" content="<?= $this->e($description) ?>">
<?php endif; ?>
<?php if ($robots !== null): ?><meta name="robots" content="<?= $this->e($robots) ?>">
<?php endif; ?>
<?php if ($canonical !== null && $robots === null): ?><link rel="canonical" href="<?= $this->e($canonical) ?>">
<?php endif; ?>
<meta property="og:site_name" content="<?= $this->e($site->name()) ?>">
<meta property="og:title" content="<?= $this->e($title) ?>">
<meta property="og:type" content="<?= $this->e($ogType) ?>">
<?php if ($canonical !== null): ?><meta property="og:url" content="<?= $this->e($canonical) ?>">
<?php endif; ?>
<?php if ($description !== ''): ?><meta property="og:description" content="<?= $this->e($description) ?>">
<?php endif; ?>
<meta property="og:locale" content="ja_JP">
<meta name="twitter:card" content="summary">
<?php if ($gsc !== ''): ?><meta name="google-site-verification" content="<?= $this->e($gsc) ?>">
<?php endif; ?>
<link rel="stylesheet" href="/assets/style.css?v=<?= $this->e($cssVersion) ?>">
<style>:root{--primary:<?= $this->e($site->primaryColor()) ?>}</style>
<link rel="alternate" type="application/rss+xml" title="<?= $this->e($site->name()) ?>" href="/feed.xml">
<?php foreach ($jsonld as $ld): ?><script type="application/ld+json"><?= $this->json($ld) ?></script>
<?php endforeach; ?>
<?php if ($ga4 !== ''): ?><script async src="https://www.googletagmanager.com/gtag/js?id=<?= $this->e($ga4) ?>"></script>
<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config',<?= $this->json($ga4) ?>);</script>
<?php endif; ?>
<?= $adsHead ?>
</head>
<body>
<?php if ($preview): ?><div class="preview-bar">プレビュー表示中（未公開の記事です。検索エンジンには表示されません）</div>
<?php endif; ?>
<header class="site-header">
  <div class="wrap">
    <a class="logo" href="/"><?= $this->e($logo) ?></a>
    <?php if ($site->str('tagline') !== ''): ?><p class="tagline"><?= $this->e($site->str('tagline')) ?></p><?php endif; ?>
  </div>
  <nav class="cat-nav" aria-label="カテゴリ">
    <ul class="wrap">
      <?php foreach ($site->categories() as $slug => $name): ?>
      <li><a href="/category/<?= $this->e($slug) ?>/"><?= \MF\Icons::svg($site->categoryIcon((string)$slug)) ?><?= $this->e($name) ?></a></li>
      <?php endforeach; ?>
    </ul>
  </nav>
</header>
<main class="wrap">
<?php if ($crumbs !== []): ?>
<nav class="breadcrumb" aria-label="パンくずリスト"><ol>
  <li><a href="/">ホーム</a></li>
  <?php foreach ($crumbs as $i => [$name, $path]): ?>
  <li><?php if ($i === count($crumbs) - 1): ?><span aria-current="page"><?= $this->e($name) ?></span><?php else: ?><a href="<?= $this->url($path) ?>"><?= $this->e($name) ?></a><?php endif; ?></li>
  <?php endforeach; ?>
</ol></nav>
<?php endif; ?>
<?= $content ?>
</main>
<footer class="site-footer">
  <div class="wrap">
    <form class="search-form" action="/search/" method="get" role="search">
      <label for="footer-q" class="sr-only">サイト内検索</label>
      <input id="footer-q" type="search" name="q" value="<?= $this->e($q) ?>" placeholder="キーワードで検索" maxlength="100">
      <button type="submit">検索</button>
    </form>
    <?php $tools = $site->tools(); if ($tools !== []): ?>
    <p class="footer-head">ツール</p>
    <ul class="footer-links">
      <?php foreach ($tools as $slug => $t): ?><li><a href="/tools/<?= $this->e($slug) ?>/"><?= $this->e($t['name'] ?? $slug) ?></a></li><?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <ul class="footer-links">
      <li><a href="/category/">カテゴリ一覧</a></li>
      <?php foreach ($pages as $p): ?><li><a href="/<?= $this->e($p['slug']) ?>/"><?= $this->e($p['title']) ?></a></li><?php endforeach; ?>
    </ul>
    <p class="copyright">&copy; <?= $this->e(date('Y')) ?> <?= $this->e($site->name()) ?></p>
  </div>
</footer>
</body>
</html>
