<?php /** @var \MF\View $this */ ?>
<article class="post">
  <?php if ($post['sponsored']): ?><p class="pr-label"><span>PR</span>この記事にはプロモーション（広告）が含まれます。</p><?php endif; ?>
  <h1 class="post-title"><?= $this->e($post['title']) ?></h1>
  <p class="post-meta">
    <?php if ($post['published_ts'] !== null): ?><span>公開日：<time datetime="<?= $this->e($post['published_at']) ?>"><?= $this->date($post['published_ts']) ?></time></span><?php endif; ?>
    <?php if ($post['updated_ts'] !== null): ?><span>更新日：<time datetime="<?= $this->e($post['updated_at']) ?>"><?= $this->date($post['updated_ts']) ?></time></span><?php endif; ?>
    <span><a class="cat-label" href="/category/<?= $this->e($post['category']) ?>/"><?= \MF\Icons::svg($site->categoryIcon($post['category'])) ?><?= $this->e($catName) ?></a></span>
  </p>
  <?php if ($preview): ?>
  <div class="preview-info">
    <p>status: <?= $this->e($post['status']) ?> ／ published_at: <?= $this->e($post['published_at'] ?? '未設定') ?> ／ quality: <?= $this->e($post['quality_total']) ?></p>
    <?php if ($post['errors'] !== []): ?><ul><?php foreach ($post['errors'] as $er): ?><li><?= $this->e($er) ?></li><?php endforeach; ?></ul><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php $summary = $post['summary'] ?? []; if ($summary !== []): ?>
  <section class="summary" aria-label="この記事でわかること">
    <p class="summary-title"><?= \MF\Icons::svg('list') ?>この記事でわかること</p>
    <ul><?php foreach ($summary as $s): ?><li><?= \MF\Icons::svg('check') ?><span><?= $this->e($s) ?></span></li><?php endforeach; ?></ul>
  </section>
  <?php endif; ?>
  <?= $slots['top'] ?>
  <?php if (count($toc) >= 2): ?>
  <nav class="toc" aria-label="目次">
    <p class="toc-title">目次</p>
    <ol>
      <?php foreach ($toc as $t): ?><li class="toc-h<?= (int)$t['level'] ?>"><a href="#<?= $this->e($t['id']) ?>"><?= $this->e($t['text']) ?></a></li><?php endforeach; ?>
    </ol>
  </nav>
  <?php endif; ?>
  <div class="post-body">
<?= $html /* Markdown::render（セーフモード）でエスケープ済み */ ?>
  </div>
  <?php if ($post['sources'] !== []): ?>
  <section class="sources">
    <h2>参考にした情報</h2>
    <ul><?php foreach ($post['sources'] as $s): ?><li><a href="<?= $this->url($s) ?>" rel="noopener<?= $post['sponsored'] ? ' sponsored' : '' ?>"><?= $this->e($s) ?></a></li><?php endforeach; ?></ul>
  </section>
  <?php endif; ?>
  <?php if ($post['tags'] !== []): ?>
  <ul class="tags"><?php foreach ($post['tags'] as $tag): ?><li><a href="/tag/<?= $this->e(rawurlencode($tag)) ?>/"><?= $this->e($tag) ?></a></li><?php endforeach; ?></ul>
  <?php endif; ?>
  <?= $slots['bottom'] ?>
</article>
<?php if ($related !== []): ?>
<section class="related">
  <h2>関連記事</h2>
  <ul class="cards">
  <?php foreach ($related as $p) { include __DIR__ . '/_card.php'; } ?>
  </ul>
</section>
<?php endif; ?>
