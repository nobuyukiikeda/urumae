<?php /** @var \MF\View $this */ ?>
<article class="post tool">
  <h1 class="post-title"><?= $this->e($tool['name'] ?? '') ?></h1>
  <div class="post-body">
<?= $inner /* content/tools/*.php の出力（ツール側でエスケープする） */ ?>
  </div>
</article>
