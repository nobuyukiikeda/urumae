<?php /** @var \MF\View $this */ ?>
<li class="card">
  <a href="/posts/<?= $this->e($p['slug']) ?>/">
    <span class="card-title"><?= $this->e($p['title']) ?></span>
    <span class="card-meta"><time datetime="<?= $this->e($p['published_at']) ?>"><?= $this->date($p['published_ts']) ?></time>
      <span class="cat-label"><?= \MF\Icons::svg($site->categoryIcon($p['category'])) ?><?= $this->e($site->categoryName($p['category'])) ?></span></span>
    <?php if ($p['description'] !== ''): ?><span class="card-desc"><?= $this->e($p['description']) ?></span><?php endif; ?>
  </a>
</li>
