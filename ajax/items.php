<?php

/**
 * Busca de itens para vincular ao chamado pela ficha (equipamentos, softwares...): ?itemtype=Computer&q=nome
 * Devolve até 50 itens que a pessoa pode ver, nas entidades ativas, em JSON [{id, name}].
 */

use GlpiPlugin\Chamados\Access;

header('Content-Type: application/json; charset=utf-8');
Session::checkLoginUser();
global $CFG_GLPI, $DB;
$type = (string) ($_GET['itemtype'] ?? '');
if (!Access::canUse() || !in_array($type, $CFG_GLPI['ticket_types'] ?? [], true) || !($item = getItemForItemtype($type)) || !$type::canView()) {
    echo json_encode(['ok' => false, 'items' => []]);
    return;
}
$table = $type::getTable();
$where = [];
if ($item->isEntityAssign()) {
    $where += getEntitiesRestrictCriteria($table, '', '', $item->maybeRecursive());
}
if ($item->maybeDeleted()) {
    $where["$table.is_deleted"] = 0;
}
if ($item->maybeTemplate()) {
    $where["$table.is_template"] = 0;
}
$q = trim((string) ($_GET['q'] ?? ''));
if ($q !== '') {
    $where[] = ['OR' => ["$table.name" => ['LIKE', '%' . $q . '%']] + (ctype_digit($q) ? ["$table.id" => (int) $q] : [])];
}
$out = [];
foreach ($DB->request(['SELECT' => ["$table.id", "$table.name"], 'FROM' => $table, 'WHERE' => $where, 'ORDER' => "$table.name", 'LIMIT' => 50]) as $r) {
    $out[] = ['id' => (int) $r['id'], 'name' => ($r['name'] !== '' && $r['name'] !== null ? $r['name'] : '#' . $r['id'])];
}
echo json_encode(['ok' => true, 'items' => $out]);
