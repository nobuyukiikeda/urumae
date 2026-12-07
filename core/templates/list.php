<?php /** @var \MF\View $this */ ?>
<?php if ($isHome && $page === 1 && $site->str('concept') !== ''): ?>
<section class="intro"><p><?= $this->e(trim(preg_replace('/\s+/u', ' ', $site->str('concept')) ?? '')) ?></p></section>
<?php endif; ?>
<h1 class="list-heading"><?= $this->e($heading) ?></h1>
<?php if ($posts === []): ?>
<p>まだ記事がありません。</p>
<?php else: ?>
<ul class="cards">
<?php foreach ($posts as $p) { include __DIR__ . '/_card.php'; } ?>
</ul>
<?php endif; ?>
<?php if ($pages > 1): ?>
<nav class="pager" aria-label="ページ送り">
  <?php if ($page > 1): ?><a rel="prev" href="<?= $this->url($basePath . ($page - 1 > 1 ? '?page=' . ($page - 1) : '')) ?>">← 前へ</a><?php endif; ?>
  <span><?= $this->e($page) ?> / <?= $this->e($pages) ?></span>
  <?php if ($page < $pages): ?><a rel="next" href="<?= $this->url($basePath . '?page=' . ($page + 1)) ?>">次へ →</a><?php endif; ?>
</nav>
<?php endif; ?>
