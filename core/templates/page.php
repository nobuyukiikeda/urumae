<?php /** @var \MF\View $this */ ?>
<article class="post page">
  <h1 class="post-title"><?= $this->e($page['title']) ?></h1>
  <div class="post-body">
<?= $html /* Markdown::render（セーフモード）でエスケープ済み */ ?>
  </div>
</article>
