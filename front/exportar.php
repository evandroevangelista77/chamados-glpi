<?php

/**
 * Exportação da lista do painel: ?fmt=xlsx|pdf, com os mesmos filtros da tela (todos os chamados do filtro, não só a
 * página). ?all=1 exporta todas as colunas disponíveis; sem ele, as colunas que a pessoa escolheu para a tela.
 * Só chamados que o perfil pode ver (mesma regra do painel).
 */

use GlpiPlugin\Chamados\Access;
use GlpiPlugin\Chamados\Export;
use GlpiPlugin\Chamados\Tickets;

Session::checkLoginUser();
Access::require(Access::canUse());
@set_time_limit(300);
$fmt = ($_GET['fmt'] ?? '') === 'pdf' ? 'pdf' : 'xlsx';
if (($_GET['fmt'] ?? '') === 'xlsx_all') {
    $_GET['all'] = 1;
}
$f = Tickets::filters($_GET);
$author = getUserName((int) Session::getLoginUserID());
$all = !empty($_GET['all']);

if ($fmt === 'pdf') {
    $bytes = Export::pdf($f, $all, $author);
    $type = 'application/pdf';
} else {
    $bytes = Export::xlsx($f, $all, $author);
    $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
}
header('Content-Type: ' . $type);
header('Content-Disposition: attachment; filename="' . Export::filename($fmt) . '"');
header('Content-Length: ' . strlen($bytes));
header('Cache-Control: private, no-store');
echo $bytes;
