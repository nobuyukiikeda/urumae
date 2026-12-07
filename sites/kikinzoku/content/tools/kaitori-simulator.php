<?php
/**
 * 貴金属 買取額シミュレーター
 * 共通レイアウトの中で include される。使える変数：$query（GET）、$site、$tool、$e（エスケープ関数）
 * 計算はサーバー側で行う（JS なし）。入力値は保存しない。相場の自動取り込みはしない。
 */
declare(strict_types=1);

$grades = [
    '金' => ['K24' => 1.0, 'K22' => 0.916, 'K18' => 0.75, 'K14' => 0.585, 'K10' => 0.417],
    'プラチナ' => ['Pt1000' => 1.0, 'Pt950' => 0.95, 'Pt900' => 0.9, 'Pt850' => 0.85],
    '銀' => ['SV1000' => 1.0, 'SV925' => 0.925],
];
$base = ['金' => 'K24（純金）', 'プラチナ' => 'Pt1000（純プラチナ）', '銀' => 'SV1000（純銀）'];
$flat = [];
foreach ($grades as $metal => $list) {
    foreach ($list as $g => $ratio) {
        $flat[$g] = ['metal' => $metal, 'ratio' => $ratio];
    }
}

$str = static fn(string $k): string => isset($query[$k]) && is_string($query[$k]) ? trim($query[$k]) : '';
$num = static function (string $v): ?float {
    $v = str_replace([',', '，', ' '], '', mb_convert_kana($v, 'n', 'UTF-8'));
    return preg_match('/^\d{1,7}(\.\d{1,3})?$/', $v) ? (float)$v : null;
};

$grade = $str('grade');
$weightIn = $str('weight');
$priceIn = $str('price');
$submitted = $grade !== '' || $weightIn !== '' || $priceIn !== '';
$errors = [];
$result = null;
if ($submitted) {
    if (!isset($flat[$grade])) {
        $errors[] = '品位を選んでください。';
    }
    $weight = $num($weightIn);
    if ($weight === null || $weight <= 0 || $weight > 100000) {
        $errors[] = '重量は 0 より大きい数値（g）で入力してください。';
    }
    $price = $num($priceIn);
    if ($price === null || $price <= 0 || $price > 1000000) {
        $errors[] = '相場は 0 より大きい数値（円/g）で入力してください。';
    }
    if ($errors === []) {
        $g = $flat[$grade];
        $gross = $price * $g['ratio'] * $weight;
        $result = ['grade' => $grade, 'metal' => $g['metal'], 'ratio' => $g['ratio'], 'weight' => $weight,
            'price' => $price, 'gross' => $gross];
    }
}
$yen = static fn(float $v): string => number_format((int)floor($v)) . '円';
?>
<p>品位（金なら K18 など）と重さ、その日の相場を入れると、買取額の目安と、手数料の違いで受け取る金額がどう変わるかを比べられます。</p>

<form class="tool-form" method="get" action="/tools/kaitori-simulator/">
  <div>
    <label for="grade">品位</label>
    <select id="grade" name="grade" required>
      <option value="">選んでください</option>
      <?php foreach ($grades as $metal => $list): ?>
      <optgroup label="<?= $e($metal) ?>">
        <?php foreach ($list as $g => $_): ?>
        <option value="<?= $e($g) ?>"<?= $g === $grade ? ' selected' : '' ?>><?= $e($g) ?></option>
        <?php endforeach; ?>
      </optgroup>
      <?php endforeach; ?>
    </select>
  </div>
  <div>
    <label for="weight">重量（g） <span class="hint">はかりで量った重さ。宝石が付いている場合は、宝石の分を除いた重さの目安</span></label>
    <input id="weight" name="weight" inputmode="decimal" value="<?= $e($weightIn) ?>" placeholder="例：10.5" required>
  </div>
  <div>
    <label for="price">当日の相場（円/g） <span class="hint">金は K24、プラチナは Pt1000、銀は SV1000 の1gあたりの買取価格を入力</span></label>
    <input id="price" name="price" inputmode="decimal" value="<?= $e($priceIn) ?>" placeholder="相場の公表ページで確認した金額" required>
  </div>
  <div><button type="submit">計算する</button></div>
</form>

<?php if ($errors !== []): ?>
<div class="result error" role="alert">
  <?php foreach ($errors as $msg): ?><p><?= $e($msg) ?></p><?php endforeach; ?>
</div>
<?php elseif ($result !== null): ?>
<section class="result" aria-live="polite">
  <p>買取額の目安（手数料を差し引く前）</p>
  <p class="big"><?= $e($yen($result['gross'])) ?></p>
  <p class="hint">計算式：相場 <?= $e(number_format($result['price'], 2)) ?>円/g × 純度 <?= $e(rtrim(rtrim(number_format($result['ratio'] * 100, 1), '0'), '.')) ?>%（<?= $e($result['grade']) ?>）× <?= $e(rtrim(rtrim(number_format($result['weight'], 3), '0'), '.')) ?>g</p>
  <table>
    <thead><tr><th>手数料</th><th>差し引かれる額</th><th>受け取る金額の目安</th></tr></thead>
    <tbody>
      <?php foreach ([0, 5, 10, 15] as $fee): $cut = $result['gross'] * $fee / 100; ?>
      <tr><td><?= $e($fee) ?>%</td><td><?= $e($yen($cut)) ?></td><td><strong><?= $e($yen($result['gross'] - $cut)) ?></strong></td></tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endif; ?>

<h2>使うときの注意</h2>
<ul>
  <li>表示される金額は、計算の考え方を示すための<strong>目安</strong>です。実際の買取額とは異なります。</li>
  <li>多くの業者は K18 や Pt900 などの品位ごとに買取価格を公表しています。純度をそのまま掛けた金額より低いことがあるため、売る予定の業者の品位別の価格も確認してください。</li>
  <li>手数料の呼び方や計算方法（精錬費、査定料、振込手数料など）は業者によって違います。見積もりの際に、差し引かれる費用の内訳を確認しましょう。</li>
  <li>宝石や石座の付いた品物、メッキ（GP）や金張り（GF）は、この計算どおりにはなりません。刻印の意味は「<a href="/tools/kokuin-hayamihyo/">刻印の早見表</a>」で確認できます。</li>
</ul>

<h2>相場の確認先</h2>
<p>当日の相場は、貴金属を扱う会社の公表ページで確認できます。表示されている金額が「販売価格」か「買取価格」かに注意して入力してください。</p>
<ul>
  <li><a href="https://gold.tanaka.co.jp/commodity/souba/" rel="noopener">田中貴金属工業：本日の地金価格</a></li>
</ul>
<p class="hint">当サイトは相場の数値を自動で取り込んでいません。ここに挙げたリンクは確認先の一例で、特定の業者での売却を勧めるものではありません。</p>
