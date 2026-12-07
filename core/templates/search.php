<?php /** @var \MF\View $this */ ?>
<h1 class="list-heading">サイト内検索</h1>
<form class="search-form" action="/search/" method="get" role="search">
  <label for="q" class="sr-only">キーワード</label>
  <input id="q" type="search" name="q" value="<?= $this->e($q) ?>" placeholder="例：刻印、ネックレス" maxlength="100">
  <button type="submit">検索</button>
</form>
<?php if ($q !== ''): ?>
<p class="search-summary">「<?= $this->e($q) ?>」の検索結果：<?= $this->e(count($posts)) ?>件</p>
<?php if ($posts !== []): ?>
<ul class="cards">
<?php foreach ($posts as $p) { include __DIR__ . '/_card.php'; } ?>
</ul>
<?php endif; ?>
<?php endif; ?>
