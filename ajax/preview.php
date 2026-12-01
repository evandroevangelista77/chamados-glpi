<?php

/**
 * Pré-visualização de um anexo do chamado (planilha, Word, PowerPoint, texto, e-mail, zip): ?docid=N&tickets_id=M.
 * A permissão é a do próprio GLPI (Document::canViewFile, a mesma do document.send.php) e o documento precisa estar
 * ligado ao chamado ou a uma resposta dele. Devolve JSON {ok, kind, html, note, name, size}.
 */

use GlpiPlugin\Chamados\Access;
use GlpiPlugin\Chamados\FilePreview;

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: private, no-store');
Session::checkLoginUser();
$out = function (array $r, int $code = 200): void {
    http_response_code($code);
    echo json_encode($r, JSON_UNESCAPED_UNICODE);
};

if (!Access::canUse()) {
    $out(['ok' => false, 'note' => 'Sem acesso à Central de Chamados.'], 403);
    return;
}
$docId = (int) ($_GET['docid'] ?? 0);
$tid = (int) ($_GET['tickets_id'] ?? 0);
$doc = new Document();
$ticket = new Ticket();
if ($docId <= 0 || $tid <= 0 || !$doc->getFromDB($docId) || !$ticket->getFromDB($tid) || !$ticket->can($tid, READ)
    || !$doc->canViewFile(['itemtype' => Ticket::class, 'items_id' => $tid])) {
    $out(['ok' => false, 'note' => 'Você não pode ver este arquivo.'], 403);
    return;
}

// o documento é deste chamado (direto ou de um acompanhamento, tarefa ou solução dele)?
global $DB;
$sub = fn (string $table, array $where) => array_column(iterator_to_array($DB->request(['SELECT' => ['id'], 'FROM' => $table, 'WHERE' => $where])), 'id') ?: [0];
$linked = countElementsInTable('glpi_documents_items', ['documents_id' => $docId, 'OR' => [
    ['itemtype' => 'Ticket', 'items_id' => $tid],
    ['itemtype' => 'ITILFollowup', 'items_id' => $sub('glpi_itilfollowups', ['itemtype' => 'Ticket', 'items_id' => $tid])],
    ['itemtype' => 'TicketTask', 'items_id' => $sub('glpi_tickettasks', ['tickets_id' => $tid])],
    ['itemtype' => 'ITILSolution', 'items_id' => $sub('glpi_itilsolutions', ['itemtype' => 'Ticket', 'items_id' => $tid])],
]]);
if (!$linked) {
    $out(['ok' => false, 'note' => 'Este arquivo não é deste chamado.'], 404);
    return;
}

$name = (string) ($doc->fields['filename'] ?: $doc->fields['name']);
$path = GLPI_DOC_DIR . '/' . $doc->fields['filepath'];
$r = FilePreview::render($path, $name);
$out($r + ['name' => $name, 'size' => is_file($path) ? Toolbox::getSize((int) filesize($path)) : '']);
