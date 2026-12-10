<?php /** @var \MF\View $this */ ?>
<h1 class="list-heading">カテゴリ一覧</h1>
<ul class="cat-list">
<?php foreach ($site->categories() as $slug => $name): ?>
  <li><a class="cat-label" href="/category/<?= $this->e($slug) ?>/"><?= \MF\Icons::svg($site->categoryIcon((string)$slug)) ?><?= $this->e($name) ?></a> <span class="count">（<?= $this->e($counts[$slug] ?? 0) ?>）</span></li>
<?php endforeach; ?>
</ul>
<?php if ($tags !== []): ?>
<h2 class="list-heading">タグ</h2>
<ul class="tags">
<?php foreach ($tags as $tag => $n): ?>
  <li><a href="/tag/<?= $this->e(rawurlencode((string)$tag)) ?>/"><?= $this->e($tag) ?></a></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
