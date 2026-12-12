<?php
/**
 * Содержимое вкладки «Подсказки снабжения»: /local/ajax/riai_advice.php?purchase=34187
 *   purchase — ID элемента закупки (из адреса карточки /crm/type/132/details/34187/), не номер в названии
 *   &refresh=1 — пересчитать без кэша;  &debug=1 — диагностика (какие подзаявки и позиции нашлись)
 * Вкладку в карточку добавляет обработчик из init_riai.php — он и вызывает этот файл.
 */
define('NO_KEEP_STATISTIC', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Crm\Service\Container;
use Bitrix\Main\Loader;

const RIAI_PURCHASE_TYPE = 132;   // Закупки
const RIAI_REQUEST_TYPE  = 183;   // Запрос поставщику
const RIAI_COLUMNS       = 8;     // сколько поставщиков показывать столбцами в матрице (сервер отдаёт до 8)
const RIAI_COLUMNS_MORE  = 6;     // правый блок «другие поставщики и аналоги»
// Создавать ли вместе с запросом «Позиции предложения» (список 20) с пустой ценой по всем позициям закупки.
// Включите, если сейчас их заводят вручную; не включайте, если их уже создаёт бизнес-процесс.
const RIAI_CREATE_OFFER_ROWS = false;

header('Content-Type: text/html; charset=UTF-8');
global $USER;
$purchaseId = (int)($_GET['purchase'] ?? 0);
if (!$USER->IsAuthorized() || !Loader::includeModule('crm') || !Loader::includeModule('iblock') || $purchaseId <= 0) {
    http_response_code(403);
    die('Нет доступа');
}
// Ошибки — текстом во вкладку, а не пустой экран
set_exception_handler(function (\Throwable $e) {
    echo '<div style="color:#a0662b">Ошибка вкладки подсказок: ' . htmlspecialcharsbx($e->getMessage())
        . ' <span style="color:#80868e">(' . htmlspecialcharsbx(basename($e->getFile())) . ':' . $e->getLine() . ')</span></div>';
});
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        echo '<div style="color:#a0662b">Ошибка вкладки подсказок: ' . htmlspecialcharsbx($e['message'])
            . ' (' . htmlspecialcharsbx(basename($e['file'])) . ':' . $e['line'] . ')</div>';
    }
});

// Права на чтение закупки (в разных версиях Битрикса метод называется по-разному)
$perms = Container::getInstance()->getUserPermissions();
if (method_exists($perms, 'item')) {
    $canRead = $perms->item()->canRead(RIAI_PURCHASE_TYPE, $purchaseId);
} elseif (method_exists($perms, 'checkReadPermissions')) {
    $canRead = $perms->checkReadPermissions(RIAI_PURCHASE_TYPE, $purchaseId);
} else {
    $canRead = true;
}
if (!$canRead) {
    http_response_code(403);
    die('Нет доступа к закупке');
}
if (!class_exists('RiaiAdvice')) {
    die('<div style="color:#a0662b">Не подключён RiaiAdvice.php — проверьте init_riai.php и папку lib/</div>');
}

/**
 * Позиции закупки: [['id'=>, 'name'=>, 'qty'=>, 'unit'=>], ...]
 * ЗАМЕНИТЕ на ту же выборку, что строит вкладку «Позиции закупок».
 * Ниже — пример: Закупка → её подзаявки (164) → позиции списка 15 по полю «Подзаявка» (PROPERTY_66).
 */
function riaiPurchasePositions(int $purchaseId): array
{
    $factory = Container::getInstance()->getFactory(164);
    $subIds = [];
    foreach ($factory->getItems(['select' => ['ID'], 'filter' => ['=PARENT_ID_' . RIAI_PURCHASE_TYPE => $purchaseId]]) as $item) {
        $subIds[] = $item->getId();
    }
    if (!$subIds) {
        return [];
    }
    $values = [];
    foreach ($subIds as $id) {                       // привязка к CRM может храниться в разных форматах
        $values[] = 'T' . dechex(164) . '_' . $id;
        $values[] = $id;
    }
    $res = CIBlockElement::GetList(['ID' => 'ASC'], ['IBLOCK_ID' => 15, 'PROPERTY_66' => $values], false, false,
        ['ID', 'NAME', 'PROPERTY_60', 'PROPERTY_89', 'PROPERTY_111']);
    $out = [];
    while ($el = $res->Fetch()) {
        $out[$el['ID']] = ['id' => (int)$el['ID'], 'name' => $el['NAME'],
                           'qty' => $el['PROPERTY_60_VALUE'], 'unit' => $el['PROPERTY_89_VALUE'],
                           'weight' => $el['PROPERTY_111_VALUE']];   // «Вес за ед.» — для пересчёта в ₽/кг
    }
    return array_values($out);
}

$positions = riaiPurchasePositions($purchaseId);

// ---------- уже созданные запросы поставщикам этой закупки: компания => запрос ----------
function riaiExistingRequests(int $purchaseId): array
{
    $out = [];
    $f = Container::getInstance()->getFactory(RIAI_REQUEST_TYPE);
    foreach ($f->getItems(['select' => ['ID', 'TITLE', 'COMPANY_ID'],
                           'filter' => ['=PARENT_ID_' . RIAI_PURCHASE_TYPE => $purchaseId]]) as $it) {
        if ($it->getCompanyId()) {
            $out[(int)$it->getCompanyId()] = ['id' => $it->getId(), 'title' => $it->getTitle()];
        }
    }
    return $out;
}

// ---------- действие: создать запрос поставщику ----------
if (($_POST['action'] ?? '') === 'create_request') {
    header('Content-Type: application/json; charset=UTF-8');
    $companyId = (int)($_POST['company'] ?? 0);
    if (!check_bitrix_sessid() || $companyId <= 0) {
        die(json_encode(['ok' => false, 'error' => 'Сессия устарела, обновите страницу']));
    }
    $exists = riaiExistingRequests($purchaseId);
    if (isset($exists[$companyId])) {
        die(json_encode(['ok' => true, 'id' => $exists[$companyId]['id'], 'existed' => true,
                         'url' => '/crm/type/' . RIAI_REQUEST_TYPE . '/details/' . $exists[$companyId]['id'] . '/']));
    }
    $company = \Bitrix\Crm\CompanyTable::getById($companyId)->fetch();
    $factory = Container::getInstance()->getFactory(RIAI_REQUEST_TYPE);
    $item = $factory->createItem([
        'TITLE'          => 'Запрос: ' . ($company['TITLE'] ?? ('компания ' . $companyId)),
        'COMPANY_ID'     => $companyId,
        'PARENT_ID_' . RIAI_PURCHASE_TYPE => $purchaseId,
        'ASSIGNED_BY_ID' => (int)$USER->GetID(),
    ]);
    $res = $factory->getAddOperation($item)->launch();   // проверяет права и запускает роботов/БП как обычно
    if (!$res->isSuccess()) {
        die(json_encode(['ok' => false, 'error' => implode('; ', $res->getErrorMessages())]));
    }
    $reqId = $item->getId();
    if (RIAI_CREATE_OFFER_ROWS) {
        $el = new CIBlockElement();
        foreach ($positions as $p) {
            $el->Add(['IBLOCK_ID' => 20, 'NAME' => $p['name'], 'PROPERTY_VALUES' => [
                73 => 'T' . dechex(RIAI_REQUEST_TYPE) . '_' . $reqId,   // Запрос
                74 => $p['id'],                                          // Позиция
            ]]);
        }
    }
    die(json_encode(['ok' => true, 'id' => $reqId,
                     'url' => '/crm/type/' . RIAI_REQUEST_TYPE . '/details/' . $reqId . '/']));
}

if (!empty($_GET['debug'])) {   // диагностика: что нашлось на каждом шаге
    echo '<pre style="font-size:12px">';
    $factory = Container::getInstance()->getFactory(164);
    $subs = $factory->getItems(['select' => ['ID', 'TITLE'], 'filter' => ['=PARENT_ID_' . RIAI_PURCHASE_TYPE => $purchaseId]]);
    echo "Подзаявки закупки {$purchaseId} (по связи «родитель»): " . count($subs) . "\n";
    foreach ($subs as $it) echo '  ' . $it->getId() . ' ' . $it->getTitle() . "\n";
    echo "\nПоля-привязки подзаявок:\n";
    foreach ($factory->getFieldsCollection() as $f) {
        if (in_array($f->getType(), ['crm', 'crm_entity'], true) || strpos($f->getName(), 'PARENT_ID_') === 0) {
            echo '  ' . $f->getName() . ' (' . $f->getType() . ') ' . $f->getTitle() . "\n";
        }
    }
    echo "\nНайдено позиций: " . count($positions) . "\n";
    foreach (array_slice($positions, 0, 10) as $p) echo '  ' . $p['id'] . ' ' . $p['name'] . ' — ' . $p['qty'] . ' ' . $p['unit'] . "\n";
    echo "\nКак хранится «Подзаявка» (PROPERTY_66) у последних позиций списка 15:\n";
    $rs = CIBlockElement::GetList(['ID' => 'DESC'], ['IBLOCK_ID' => 15, '!PROPERTY_66' => false], false, ['nTopCount' => 5], ['ID', 'NAME', 'PROPERTY_66']);
    while ($el = $rs->Fetch()) echo '  ' . $el['ID'] . ' ' . $el['NAME'] . ' → «' . $el['PROPERTY_66_VALUE'] . "»\n";
    echo '</pre>';
    die();
}
// воронка закупки («завод»): по ней сервер делит подсказки на левый и правый блоки
$purchaseItem = Container::getInstance()->getFactory(RIAI_PURCHASE_TYPE)->getItem($purchaseId);
$categoryId = $purchaseItem ? (int)$purchaseItem->getCategoryId() : null;
$tPortal = microtime(true) - $_SERVER['REQUEST_TIME_FLOAT'];   // выборка позиций на портале
$tApi = microtime(true);
$r = RiaiAdvice::get($purchaseId, $positions, 8, !empty($_GET['refresh']), $categoryId ?: null,
    ['user' => ['id' => (int)$USER->GetID(), 'name' => trim($USER->GetFullName()) ?: $USER->GetLogin()]]);
$tApi = microtime(true) - $tApi;
if (empty($r['ok'])) {
    die('<div style="color:#a0662b">' . htmlspecialcharsbx($r['error'] ?? 'Ошибка') . '</div>');
}
$existing = riaiExistingRequests($purchaseId);

// ---------- помощники отрисовки ----------
$h = fn($s) => htmlspecialcharsbx((string)$s);
$lnkCompany  = fn($id) => "/crm/company/details/{$id}/";
$lnkRequest  = fn($id) => '/crm/type/' . RIAI_REQUEST_TYPE . "/details/{$id}/";
$lnkPurchase = fn($id) => '/crm/type/' . RIAI_PURCHASE_TYPE . "/details/{$id}/";
$money = fn($p, $d = 0) => number_format((float)$p, $d, ',', ' ');
$priceHtml = function ($o) use ($h, $money) {        // «950 ₽/меш. ≈ 38 ₽/кг»
    if (!$o || !$o['price']) return '<span class="riai-muted">без цены</span>';
    $d = $o['price'] < 100 ? 2 : 0;
    $s = $money($o['price'], $d) . ' ₽' . ($o['unit'] ? '/' . $h(rtrim($o['unit'], '.')) : '');
    if ($o['unit_price'] && $o['base_unit'] && $o['base_unit'] !== rtrim((string)$o['unit'], '.')) {
        $s .= ' <span class="riai-muted">≈ ' . $money($o['unit_price'], 2) . ' ₽/' . $h($o['base_unit']) . '</span>';
    }
    return $s;
};
$reqLink = fn($o) => $o['request_id']
    ? '<a href="' . $lnkRequest($o['request_id']) . '" target="_blank">' . $h($o['request_title'] ?: 'Запрос ' . $o['request_id']) . '</a>'
    : '—';
$num = [];
foreach ($r['positions'] as $i => $p) $num[$p['id']] = $i + 1;

// Столбцы подбирает сервер так, чтобы у каждой позиции были свои поставщики (сначала лучший у каждой, потом вторые…)
$byId = [];
foreach ($r['suppliers'] as $s) $byId[$s['company_id']] = $s;
$cols = [];
foreach (array_slice($r['columns'] ?? [], 0, RIAI_COLUMNS) as $cid) {
    if (isset($byId[$cid])) $cols[] = $byId[$cid];
}
$nMain = count($cols);
// правый блок: другие поставщики той же позиции и аналоги (другой завод/марка)
foreach (array_slice($r['columns_more'] ?? [], 0, RIAI_COLUMNS_MORE) as $cid) {
    if (isset($byId[$cid])) $cols[] = $byId[$cid];
}
$nMore = count($cols) - $nMain;
$morePool = $r['more_pool'] ?? 'cells';
// ячейка столбца: левый блок — история своей воронки, правый — других воронок
$cellOf = fn($i, $s, $pid) => ($i < $nMain ? ($s['cells'][$pid] ?? null) : ($s[$morePool][$pid] ?? null));
$catName = $r['category']['name'] ?? null;
$titleMain = $catName ? 'Предложения ' . $catName : 'Предложения этой воронки';
$titleMore = 'Предложения других заводов';
$sepCls = fn($i) => $i === $nMain ? ' riai-sep' : '';
// лучшая цена в строке (считаем по обоим блокам) (за базовую единицу, только сопоставимые)
$rowBest = [];
foreach ($r['positions'] as $p) {
    foreach ($cols as $i => $s) {
        $c = $cellOf($i, $s, $p['id']);
        if ($c && empty($c['analog']) && $c['comparable'] && $c['unit_price'] !== null
            && (!isset($rowBest[$p['id']]) || $c['unit_price'] < $rowBest[$p['id']])) {
            $rowBest[$p['id']] = $c['unit_price'];
        }
    }
}
$box = 'riai-box-' . $purchaseId;
?>
<style>
.riai{font-size:13px;line-height:1.45;color:#1f2d3d}
.riai table{border-collapse:collapse;background:#fff;width:100%}
.riai th,.riai td{border:1px solid #e1e5ea;padding:6px 8px;vertical-align:top;text-align:left}
.riai th{background:#f5f7f9;font-weight:600;color:#525c69}
.riai .riai-wrap{position:relative;margin-top:26px}
.riai .riai-scroll{overflow-x:auto;max-width:100%;border:1px solid #e1e5ea;scroll-behavior:smooth;scrollbar-width:thin}
.riai .riai-scroll::-webkit-scrollbar{height:8px}.riai .riai-scroll::-webkit-scrollbar-thumb{background:#c9ced6;border-radius:4px}
.riai .riai-fade{position:absolute;top:1px;bottom:1px;width:60px;pointer-events:none;transition:opacity .2s;z-index:4}
.riai .riai-fade.r{right:1px;background:linear-gradient(to right,rgba(255,255,255,0),#fff)}
.riai .riai-fade.l{left:341px;background:linear-gradient(to left,rgba(255,255,255,0),#fff);opacity:0}
.riai .riai-arr{position:absolute;top:120px;width:38px;height:38px;border-radius:50%;border:1px solid #f3c6d6;background:#fdeef4;
  display:flex;align-items:center;justify-content:center;cursor:pointer;font-size:22px;line-height:1;color:#c2477a;z-index:5;
  box-shadow:0 2px 8px rgba(194,71,122,.18);transition:opacity .2s,background .15s;user-select:none}
.riai .riai-arr:hover{background:#f9d9e6;color:#a8325f}
.riai .riai-arr.r{right:10px}.riai .riai-arr.l{left:350px;opacity:0;pointer-events:none}
.riai .riai-more{position:absolute;right:4px;top:-22px;font-size:12px;color:#c2477a;cursor:pointer;transition:opacity .2s}
.riai .riai-more:hover{text-decoration:underline}
.riai table.riai-h{width:100%;border-collapse:collapse;font-size:12px;margin:0}
.riai table.riai-h td{border:1px solid #e1e5ea;padding:2px 5px;text-align:center;white-space:nowrap}
.riai table.riai-h tr.y td{background:#e3f4dc;color:#2b6a1c}
.riai table.riai-h tr.n td{background:#fdf3d6;color:#7a5a0c}
.riai table.riai-h a{color:inherit;text-decoration:underline}
.riai .riai-hn{text-align:left;color:#525c69;font-size:11px;margin:4px 0 1px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.riai .riai-lg{display:inline-block;width:10px;height:10px;border-radius:2px;vertical-align:-1px}
.riai .riai-lg.y{background:#c5e8b7}.riai .riai-lg.n{background:#f7e3a3}
.riai .riai-matrix{width:auto;min-width:100%;border-collapse:separate;border-spacing:0}
.riai .riai-matrix td.c,.riai .riai-matrix th.c{text-align:center;min-width:170px;max-width:220px}
/* колонки «Позиция» и «Кол-во» остаются на месте при прокрутке вправо */
.riai .riai-matrix .riai-fix1{position:sticky;left:0;z-index:2;background:#fff;box-sizing:border-box;
  width:260px;min-width:260px;max-width:260px;overflow-wrap:anywhere}
.riai .riai-matrix .riai-fix2{position:sticky;left:260px;z-index:2;background:#fff;box-sizing:border-box;
  width:80px;min-width:80px;max-width:80px;
  box-shadow:4px 0 6px -4px rgba(0,0,0,.15)}
.riai .riai-matrix th.riai-fix1,.riai .riai-matrix th.riai-fix2{background:#f5f7f9;z-index:3}
.riai .riai-hist{overflow-x:auto;max-width:100%}
.riai .riai-matrix .riai-sep{border-left:3px solid #9aa5b1}
.riai .riai-matrix th.riai-grp{text-align:center;font-weight:600;color:#525c69;background:#eef2f5}
.riai .riai-matrix th.riai-grp2{background:#fbf6ef;color:#a0662b}
.riai .riai-matrix tr.sep td{background:#fafbfc}
.riai .riai-muted{color:#80868e}
.riai .riai-best{color:#2b8a3e;font-weight:700}
.riai .riai-sel{color:#2b8a3e}
.riai .riai-small{font-size:12px}
.riai .riai-analog{color:#a0662b}
.riai .riai-cat{display:inline-block;margin-top:8px;padding:2px 10px;border-radius:4px;background:#fff;
  border:1px solid #e1e5ea;color:#333;font-weight:400;font-size:13px;border-bottom:1px dashed #a8adb4}
.riai h3{font-size:15px;margin:22px 0 8px}
.riai .note{background:#f5f7f9;padding:8px 10px;border-radius:4px;margin-bottom:10px;color:#525c69}
</style>
<div class="riai" id="<?= $box ?>">
<div style="margin-bottom:8px">
  <button type="button" class="ui-btn ui-btn-light-border ui-btn-xs" onclick="(function(b){
      var box=document.getElementById('<?= $box ?>'); b.disabled=true; b.textContent='Обновляю…';
      BX.ajax({url:'/local/ajax/riai_advice.php?purchase=<?= $purchaseId ?>&refresh=1', method:'GET', dataType:'html', timeout:120,
        onsuccess:function(html){ BX.html(box.parentNode, html); }, onfailure:function(){ b.disabled=false; b.textContent='Ошибка, ещё раз'; }});
  })(this)">Обновить подсказки</button>
  <span class="riai-muted riai-small">История закупок на <?= $h($r['updated']) ?>.
  Цены — из прошлых предложений; <span class="riai-best">зелёным</span> — лучшая в строке, ✓ — предложение выбирали.</span>
</div>

<?php if (!$nMain && $nMore && $catName): ?>
<div class="note">В воронке «<?= $h($catName) ?>» эти позиции раньше не запрашивали — ниже подсказки из других воронок.</div>
<?php endif; ?>
<?php if (!$cols): ?>
<div class="note">По истории предложить некого — позиции закупки раньше не встречались.</div>
<?php else: ?>
<div class="riai-wrap" id="<?= $box ?>-w">
<?php $hidden = max(0, count($cols) - 3); ?>
<span class="riai-more" data-d="1"><?= $hidden ? 'ещё поставщики →' : '' ?></span>
<div class="riai-scroll">
<table class="riai-matrix">
<tr>
  <th class="riai-fix1" rowspan="2">Позиция</th><th class="riai-fix2" rowspan="2">Кол-во</th>
  <?php if ($nMain): ?><th class="riai-grp" colspan="<?= $nMain ?>"><?= $h($titleMain) ?></th><?php endif; ?>
  <?php if ($nMore): ?><th class="riai-grp riai-grp2 riai-sep" colspan="<?= $nMore ?>"><?= $h($titleMore) ?></th><?php endif; ?>
</tr>
<tr>
  <?php foreach ($cols as $i => $s): ?>
  <th class="c<?= $sepCls($i) ?>"><a href="<?= $lnkCompany($s['company_id']) ?>" target="_blank"><?= $h($s['company']) ?></a><?php if ($i >= $nMain):
      $cats = [];
      foreach ($r['positions'] as $p) {
          $c = $cellOf($i, $s, $p['id']);
          $cn = $c && !empty($c['category_id']) ? ($r['categories'][$c['category_id']] ?? null) : null;
          if ($cn) $cats[$cn] = true;
      }
      foreach (array_keys($cats) as $cn): ?><div><span class="riai-cat"><?= $h($cn) ?></span></div><?php endforeach;
  endif; ?></th>
  <?php endforeach; ?>
</tr>
<?php foreach ($r['positions'] as $p): ?>
<tr>
  <td class="riai-fix1"><?= $num[$p['id']] ?>. <?= $h($p['name']) ?>
    <?php if (!empty($p['type'])): ?><div class="riai-muted riai-small"><?= $h($p['type']) ?></div><?php endif; ?></td>
  <td class="riai-fix2"><?= $h($p['qty']) ?> <?= $h($p['unit']) ?></td>
  <?php foreach ($cols as $i => $s): $c = $cellOf($i, $s, $p['id']);
      $isBest = $c && empty($c['analog']) && $c['comparable'] && $c['unit_price'] !== null && isset($rowBest[$p['id']]) && $c['unit_price'] == $rowBest[$p['id']]; ?>
  <td class="c<?= $sepCls($i) ?>">
    <?php if (!$c): ?><span class="riai-muted riai-small" title="В истории нет запросов этому поставщику по этой позиции">не запрашивали</span>
    <?php else: ?>
      <span class="<?= $isBest ? 'riai-best' : ($c['comparable'] ? '' : 'riai-muted') ?>"
            title="<?= $c['comparable'] ? '' : 'Другая единица — напрямую не сравнивать' ?>"><?= $priceHtml($c) ?></span><?= $c['selected'] ? ' <span class="riai-sel">✓</span>' : '' ?>
      <div class="riai-muted riai-small"><?= $h($c['date']) ?></div>
      <?php if (!empty($c['analog'])): ?><div class="riai-small riai-analog" title="Цена за другой товар того же типа">аналог: <?= $h($c['position']) ?></div><?php endif; ?>
    <?php endif; ?>
  </td>
  <?php endforeach; ?>
</tr>
<?php endforeach; ?>
<tr>
  <td class="riai-fix1">Где была эта цена
    <div class="riai-small riai-muted" style="margin-top:4px"><span class="riai-lg y">&nbsp;</span> выбрали
      <span class="riai-lg n">&nbsp;</span> не выбрали</div></td><td class="riai-fix2"></td>
  <?php foreach ($cols as $i => $s): ?>
  <td class="c riai-small<?= $sepCls($i) ?>"><?php
      // мини-таблица: № запроса | дата | цена; зелёный — выбрали, жёлтый — нет
      $pool = $i < $nMain ? 'cells' : $morePool;
      $many = count($r['positions']) > 1;
      $out = '';
      foreach ($r['positions'] as $p) {
          $c = $cellOf($i, $s, $p['id']);
          if (!$c) continue;
          $rows = $s['hist'][$pool][$p['id']] ?? [$c];
          $t = '';
          foreach ($rows as $o) {
              $no = $o['request_id']
                  ? '<a href="' . $lnkRequest($o['request_id']) . '" target="_blank" title="' . $h($o['request_title']) . '">' . (int)$o['request_id'] . '</a>'
                  : '—';
              $pr = $o['price'] ? $money($o['price'], $o['price'] < 100 ? 2 : 0) : '—';
              $tip = $o['purchase_id'] ? ' title="Закупка ' . (int)$o['purchase_id'] . '"' : '';
              $t .= '<tr class="' . ($o['selected'] ? 'y' : 'n') . '"' . $tip . '><td>' . $no . '</td><td>' . $h($o['date']) . '</td><td>' . $pr . '</td></tr>';
          }
          $short = mb_strlen($p['name']) > 24 ? rtrim(mb_substr($p['name'], 0, 22)) . '…' : $p['name'];
          $out .= ($many ? '<div class="riai-hn" title="' . $h($p['name']) . '">' . $num[$p['id']] . '. ' . $h($short) . '</div>' : '') . '<table class="riai-h">' . $t . '</table>';
      }
      echo $out;
  ?></td>
  <?php endforeach; ?>
</tr>
<tr>
  <td class="riai-fix1">Надёжность</td><td class="riai-fix2"></td>
  <?php foreach ($cols as $i => $s): ?>
  <td class="c riai-small<?= $sepCls($i) ?>">
    Брали: <b><?= (int)$s['wins'] ?></b> из <?= (int)$s['offers'] ?> предложений<br>
    Лучшая цена: <b><?= (int)$s['best_count'] ?></b> из <?= (int)$s['priced_count'] ?> конкурсов
  </td>
  <?php endforeach; ?>
</tr>
<tr>
  <td class="riai-fix1"></td><td class="riai-fix2"></td>
  <?php foreach ($cols as $i => $s): $ex = $existing[(int)$s['company_id']] ?? null; ?>
  <td class="c<?= $sepCls($i) ?>">
    <?php if ($ex): ?>
      <button type="button" class="ui-btn ui-btn-xs ui-btn-light" disabled>Запрос создан</button>
      <div class="riai-small"><a href="<?= $lnkRequest($ex['id']) ?>" target="_blank"><?= $h($ex['title'] ?: 'Запрос ' . $ex['id']) ?></a></div>
    <?php else: ?>
      <button type="button" class="ui-btn ui-btn-xs ui-btn-primary" onclick="(function(b){
          b.disabled=true; b.textContent='Создаю…';
          BX.ajax({url:'/local/ajax/riai_advice.php?purchase=<?= $purchaseId ?>', method:'POST', dataType:'json', timeout:60,
            data:{action:'create_request', company:<?= (int)$s['company_id'] ?>, sessid:BX.bitrix_sessid()},
            onsuccess:function(res){
              if(res && res.ok){ b.textContent='Запрос создан'; b.className='ui-btn ui-btn-xs ui-btn-light';
                var a=document.createElement('div'); a.className='riai-small';
                a.innerHTML='<a href=&quot;'+res.url+'&quot; target=&quot;_blank&quot;>открыть запрос</a>'; b.parentNode.appendChild(a); }
              else { b.disabled=false; b.textContent='Создать запрос'; alert((res && res.error) || 'Не удалось создать запрос'); }
            },
            onfailure:function(){ b.disabled=false; b.textContent='Создать запрос'; alert('Не удалось создать запрос'); }});
      })(this)">Создать запрос</button>
    <?php endif; ?>
  </td>
  <?php endforeach; ?>
</tr>
</table>
</div>
<div class="riai-fade l"></div><div class="riai-fade r"></div>
<div class="riai-arr l" data-d="-1" title="Назад">&#8249;</div>
<div class="riai-arr r" data-d="1" title="Ещё поставщики">&#8250;</div>
</div>
<script>
(function(){
  var w = document.getElementById('<?= $box ?>-w'); if (!w) return;
  var sc = w.querySelector('.riai-scroll'), q = function(c){ return w.querySelector(c); };
  function upd(){
    var max = sc.scrollWidth - sc.clientWidth, x = sc.scrollLeft, end = x >= max - 4, start = x <= 4;
    if (max <= 4) { end = true; start = true; }
    [['.riai-fade.r', end], ['.riai-arr.r', end], ['.riai-more', end], ['.riai-fade.l', start], ['.riai-arr.l', start]]
      .forEach(function(a){ var el = q(a[0]); if (!el) return; el.style.opacity = a[1] ? 0 : 1; el.style.pointerEvents = a[1] ? 'none' : ''; });
    q('.riai-fade.r').style.pointerEvents = 'none'; q('.riai-fade.l').style.pointerEvents = 'none';
  }
  w.querySelectorAll('[data-d]').forEach(function(el){
    el.addEventListener('click', function(){ sc.scrollBy({left: (+el.getAttribute('data-d')) * 2 * 250, behavior: 'smooth'}); });
  });
  sc.addEventListener('scroll', upd); window.addEventListener('resize', upd); upd(); setTimeout(upd, 300);
})();
</script>
<?php if (count($r['suppliers']) > count($cols)): ?>
<div class="riai-muted riai-small" style="margin-top:4px">Ещё поставщиков в истории: <?= count($r['suppliers']) - count($cols) ?> — см. аналоги ниже.</div>
<?php endif; ?>
<?php endif; ?>

<?php foreach ($r['positions'] as $p): ?>
<h3><?= $num[$p['id']] ?>. <?= $h($p['name']) ?> <span class="riai-muted">— <?= $h($p['qty']) ?> <?= $h($p['unit']) ?></span></h3>
<?php if (!empty($p['type'])): ?><div class="riai-muted riai-small" style="margin:-4px 0 6px">Тип: <?= $h($p['type']) ?></div><?php endif; ?>
<?php if (empty($p['type_suppliers'])): ?><div class="note">Аналогов того же типа в истории нет.</div><?php endif; ?>
<?php if (!empty($p['type_suppliers'])): ?>
<div style="margin:10px 0 4px"><b>Аналоги того же типа</b> <span class="riai-muted riai-small">— кто возил другие марки/модели «<?= $h(array_slice(explode(' › ', $p['type']), -1)[0]) ?>»</span></div>
<div class="riai-hist"><table>
<tr><th>Поставщик</th><th>Что возил</th><th>Предложений</th><th>Брали</th><th>Последнее предложение</th></tr>
<?php foreach ($p['type_suppliers'] as $t): $o = $t['last']; ?>
<tr>
  <td><a href="<?= $lnkCompany($t['company_id']) ?>" target="_blank"><?= $h($t['company']) ?></a></td>
  <td class="riai-small"><?= implode('<br>', array_map($h, $t['items'])) ?></td>
  <td><?= (int)$t['offers'] ?></td>
  <td><?= (int)$t['wins'] ?></td>
  <td><?= $o ? $priceHtml($o) . ' <span class="riai-muted">· ' . $h($o['date']) . ' · ' . $h($o['position']) . '</span><br>' . $reqLink($o) : '—' ?></td>
</tr>
<?php endforeach; ?>
</table></div>
<?php endif; ?>
<?php endforeach; ?>
<?php $tm = $r['timing'] ?? []; ?>
<div class="riai-muted riai-small" style="margin-top:14px">Время: портал <?= number_format($tPortal, 1, ',', '') ?> с,
  сервер подсказок <?= number_format($tApi, 1, ',', '') ?> с<?php if ($tm): ?>
  (типы <?= $h($tm['types'] ?? '—') ?>, поиск <?= $h($tm['search'] ?? '—') ?>, аналоги <?= $h($tm['analogs'] ?? '—') ?>)<?php endif; ?><?= isset($tm['cached']) ? ' · из кэша' : '' ?></div>
</div>
