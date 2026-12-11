<?php
/**
 * Testes da Central de Chamados: filtros, indicadores, agrupamento, SLA, ações da ficha (pelas classes do GLPI),
 * desvio das telas nativas e renderização das telas. Cria e remove o próprio chamado (prefixo "Teste CH").
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php plugins/chamados/tests/smoke.php
 */
require dirname(__DIR__) . '/tools/cli.php';

use GlpiPlugin\Chamados\{Access, Pending, Settings, Tickets};

$fail = 0;
$ok = function (string $label, bool $v) use (&$fail): void { echo ($v ? 'OK   ' : 'FALHA') . " $label\n"; $fail += $v ? 0 : 1; };
$root = getenv('GLPI_ROOT') ?: '/var/www/glpi';
$me = (int) Session::getLoginUserID();

$ok('administrador usa a Central e configura', Access::canUse() && Access::canConfigure());

// ---------------------------------------------------------------- chamado de teste (atrasado e sem técnico)
$tag = 'Teste CH ' . random_int(1000, 9999);
$tk = new Ticket();
$id = (int) $tk->add(['name' => "$tag Impressora do financeiro", 'content' => '<p>Não imprime desde ontem.</p>', 'entities_id' => 0, 'type' => 1, 'urgency' => 4, 'impact' => 4,
    '_users_id_requester' => $me, 'date' => date('Y-m-d H:i:s', time() - 3 * DAY_TIMESTAMP), 'time_to_resolve' => date('Y-m-d H:i:s', time() - DAY_TIMESTAMP)]);
$tk->getFromDB($id);
$ok("chamado de teste criado (#$id)", $id > 0);
// o GLPI pode atribuir por regra; para o teste ele precisa nascer sem técnico
$DB->delete('glpi_tickets_users', ['tickets_id' => $id, 'type' => CommonITILActor::ASSIGN]);
$DB->delete('glpi_groups_tickets', ['tickets_id' => $id, 'type' => CommonITILActor::ASSIGN]);
$DB->update('glpi_tickets', ['status' => 1, 'time_to_resolve' => date('Y-m-d H:i:s', time() - DAY_TIMESTAMP)], ['id' => $id]);
$tk->getFromDB($id);

$f = Tickets::filters(['q' => $tag]);
$k = Tickets::kpis($f);
$ok("indicadores filtrados: 1 aberto, 1 novo, 1 atrasado, 1 sem técnico ({$k['open']}/{$k['1']}/{$k['late']}/{$k['noassign']})", $k['open'] === 1 && $k['1'] === 1 && $k['late'] === 1 && $k['noassign'] === 1);
$ok('busca pelo número acha o chamado', isset(Tickets::rows(Tickets::filters(['q' => "#$id"]))[$id]));
$ok('situação "atrasados" inclui o chamado', isset(Tickets::rows(Tickets::filters(['q' => $tag, 'status' => 'late']))[$id]));
$ok('situação "fechados" não inclui', !isset(Tickets::rows(Tickets::filters(['q' => $tag, 'status' => 'closed30']))[$id]));
$row = Tickets::rows($f)[$id];
$ok('SLA estourado (' . Tickets::slaPct($row) . '%) e texto "Atrasado"', Tickets::isLate($row) && Tickets::slaPct($row) > 100 && str_starts_with(Tickets::dueText($row), 'Atrasado'));
$ok('agrupamento por prazo coloca em "Atrasados"', Tickets::groupOf($row, 'sla', [])[1] === 'Atrasados');
$ok('agrupamento por técnico coloca em "Sem técnico"', Tickets::groupOf($row, 'tech', [])[1] === 'Sem técnico');
$ok('total geral de indicadores calculado', Tickets::kpis(Tickets::filters([]))['open'] >= 1);

// ---------------------------------------------------------------- ações da ficha (front/action.php)
$post = function (array $data) use ($root): ?string {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $data;
    $err = null;
    ob_start();
    try { include $root . '/plugins/chamados/front/action.php'; } catch (Throwable $e) { $err = get_class($e); }
    ob_end_clean();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
    return $err;
};
$post(['do' => 'take', 'tickets_id' => $id]);
$ok('Assumir: técnico atribuído e status em atendimento', countElementsInTable('glpi_tickets_users', ['tickets_id' => $id, 'users_id' => $me, 'type' => CommonITILActor::ASSIGN]) === 1
    && (int) (new Ticket())->getById($id)->fields['status'] === 2);
$post(['do' => 'followup', 'tickets_id' => $id, 'content' => "Olá, já estou verificando.\nRetorno em breve."]);
$ok('acompanhamento gravado como HTML com quebra de linha', countElementsInTable('glpi_itilfollowups', ['itemtype' => 'Ticket', 'items_id' => $id, 'content' => ['LIKE', '%verificando.<br%']]) === 1);
$post(['do' => 'task', 'tickets_id' => $id, 'content' => 'Troca do toner', 'actiontime' => 1800, 'state' => 2]);
$ok('tarefa gravada com 30 min', countElementsInTable('glpi_tickettasks', ['tickets_id' => $id, 'actiontime' => 1800]) === 1);
// ---------------------------------------------------------------- motivos de pendência
$ok('tabelas dos motivos criadas, com os padrões', Pending::installed() && count(Pending::reasons(false)) >= 5);
$DB->insert(Pending::T_REASONS, ['name' => "$tag Motivo", 'color' => '#123456', 'icon' => 'ti-tool', 'rank' => 999, 'require_text' => 1, 'is_active' => 1]);
$rid = (int) $DB->insertId();
$refresh = new ReflectionProperty(Pending::class, 'cache');
$refresh->setAccessible(true);
$refresh->setValue(null, null);
$post(['do' => 'pending', 'tickets_id' => $id, 'reason_id' => $rid, 'content' => '']);
$ok('motivo que pede justificativa recusa texto vazio', (int) (new Ticket())->getById($id)->fields['status'] === 2);
$post(['do' => 'pending', 'tickets_id' => $id, 'reason_id' => $rid, 'content' => 'Aguardando o toner chegar']);
$cur = Pending::current([$id])[$id] ?? null;
$ok('Pendente com motivo: status, período aberto e acompanhamento no histórico', (int) (new Ticket())->getById($id)->fields['status'] === 4 && $cur && (int) $cur['reasons_id'] === $rid
    && countElementsInTable('glpi_itilfollowups', ['itemtype' => 'Ticket', 'items_id' => $id, 'content' => ['LIKE', "%$tag Motivo%"]]) === 1);
$_GET = ['q' => $tag, 'status' => '4', 'by' => 'pend'];
ob_start();
include $root . '/plugins/chamados/front/painel.php';
$phtml = ob_get_clean();
$ok('painel mostra a coluna Pendência com o motivo, o tempo e a gaveta do detalhe, agrupado por motivo', str_contains($phtml, 'ch-pend-cell') && str_contains($phtml, "data-drawer='p$id'")
    && str_contains($phtml, "Pendente · $tag Motivo") && str_contains($phtml, 'Aguardando o toner chegar'));
$ok('painel filtra pelo motivo', isset(Tickets::rows(Tickets::filters(['q' => $tag, 'status' => '4', 'pend' => $rid]))[$id]) && !Tickets::rows(Tickets::filters(['q' => $tag, 'status' => '4', 'pend' => -1])));
[$fhtml] = (function () use ($root, $id) { $_GET = ['id' => $id]; ob_start(); include $root . '/plugins/chamados/front/ficha.php'; return [ob_get_clean()]; })();
$ok('ficha mostra o selo do motivo e o histórico de pendências', str_contains($fhtml, "Pendente · $tag Motivo") && str_contains($fhtml, 'ch-pend-item now'));
$post(['do' => 'resume', 'tickets_id' => $id]);
$ok('ao retomar, o período do motivo é encerrado', !Pending::current([$id]) && count(Pending::history($id)) === 1 && Pending::history($id)[0]['date_end'] !== null);
$tk->getFromDB($id);
$tk->update(['id' => $id, 'status' => 4]);
$ok('Pendente por outra tela (nativa) abre período "sem motivo"', (int) (Pending::current([$id])[$id]['reasons_id'] ?? -1) === 0);
$tk->update(['id' => $id, 'status' => 2]);
$post(['do' => 'reason_delete', 'id' => $rid]);
$ok('motivo já usado é desativado, não excluído', (int) ($DB->request(['FROM' => Pending::T_REASONS, 'WHERE' => ['id' => $rid]])->current()['is_active'] ?? 9) === 0);
$DB->delete(Pending::T_PERIODS, ['tickets_id' => $id]);
$DB->delete(Pending::T_REASONS, ['id' => $rid]);
$refresh->setValue(null, null);

$post(['do' => 'pending', 'tickets_id' => $id, 'reason_id' => (int) array_key_first(Pending::reasons()), 'content' => 'Aguardando retorno']);
$ok('Pendente', (int) (new Ticket())->getById($id)->fields['status'] === 4);
$post(['do' => 'resume', 'tickets_id' => $id]);
$ok('Retomar', (int) (new Ticket())->getById($id)->fields['status'] === 2);
$post(['do' => 'update', 'tickets_id' => $id, 'urgency' => 2, 'impact' => 2, 'type' => 2, 'status' => 2, 'priority' => (int) (new Ticket())->getById($id)->fields['priority']]);
$t2 = (new Ticket())->getById($id)->fields;
$ok('classificação: urgência/impacto/tipo alterados e prioridade recalculada', (int) $t2['urgency'] === 2 && (int) $t2['impact'] === 2 && (int) $t2['type'] === 2 && (int) $t2['priority'] < 4);
$post(['do' => 'followup', 'tickets_id' => $id, 'content' => 'Pode me mandar um print?', 'then_pending' => (int) array_key_first(Pending::reasons())]);
$ok('acompanhamento com "Aguardar retorno" deixa o chamado Pendente', (int) (new Ticket())->getById($id)->fields['status'] === 4);
$post(['do' => 'resume', 'tickets_id' => $id]);
$post(['do' => 'observer', 'tickets_id' => $id, 'users_id' => $me]);
$post(['do' => 'observer', 'tickets_id' => $id, 'users_id' => $me]);
$ok('Acompanhar: observador adicionado uma vez só', countElementsInTable('glpi_tickets_users', ['tickets_id' => $id, 'users_id' => $me, 'type' => CommonITILActor::OBSERVER]) === 1);
// ---------------------------------------------------------------- campos do chamado, atores e itens pela ficha
$post(['do' => 'fields', 'tickets_id' => $id, 'name' => "$tag Impressora do financeiro (andar 2)", 'content' => '<p>Não imprime desde ontem.</p>', 'time_to_own' => date('Y-m-d\TH:i', time() + DAY_TIMESTAMP)]);
$t3 = (new Ticket())->getById($id)->fields;
$ok('Campos do chamado: título e prazo de 1º atendimento gravados, descrição igual não é regravada', str_ends_with($t3['name'], '(andar 2)') && $t3['time_to_own'] !== null && $t3['content'] === $tk->fields['content']);
$post(['do' => 'actor_add', 'tickets_id' => $id, 'role' => 'requester', 'users_id' => $me]);
$grp = (int) ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_groups', 'LIMIT' => 1])->current()['id'] ?? 0);
$post(['do' => 'actor_add', 'tickets_id' => $id, 'role' => 'assign', 'groups_id' => $grp]);
$gl = (int) ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_groups_tickets', 'WHERE' => ['tickets_id' => $id, 'groups_id' => $grp, 'type' => CommonITILActor::ASSIGN]])->current()['id'] ?? 0);
$ok('Atores: grupo técnico adicionado', $grp === 0 || $gl > 0);
if ($gl) {
    $post(['do' => 'actor_del', 'tickets_id' => $id, 'link' => 'group', 'link_id' => $gl]);
    $ok('Atores: grupo técnico retirado', !countElementsInTable('glpi_groups_tickets', ['id' => $gl]));
}
$comp = (int) ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_computers', 'WHERE' => ['is_deleted' => 0, 'is_template' => 0], 'LIMIT' => 1])->current()['id'] ?? 0);
if ($comp) {
    $post(['do' => 'item_add', 'tickets_id' => $id, 'itemtype' => 'Computer', 'items_id' => $comp]);
    $il = (int) ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_items_tickets', 'WHERE' => ['tickets_id' => $id, 'itemtype' => 'Computer', 'items_id' => $comp]])->current()['id'] ?? 0);
    $ok('Itens: computador vinculado pela ficha', $il > 0);
    $post(['do' => 'item_del', 'tickets_id' => $id, 'link_id' => $il]);
    $ok('Itens: computador desvinculado', !countElementsInTable('glpi_items_tickets', ['id' => $il]));
}
$_GET = ['itemtype' => 'Computer', 'q' => ''];
ob_start();
include $root . '/plugins/chamados/ajax/items.php';
$json = json_decode((string) ob_get_clean(), true);
$ok('busca de itens (ajax) responde em JSON', ($json['ok'] ?? false) === true && is_array($json['items']));

// agrupamento dos campos adicionais sem "header": pelos grupos da configuração (padrão = campos da produção), o resto em "Outros"
$secs = \GlpiPlugin\Chamados\ExtraFields::sections([
    1 => ['name' => 'statusdoatendimentofield', 'label' => 'Status do Atendimento', 'type' => 'dropdown'],
    2 => ['name' => 'aceitedoparceirofield', 'label' => 'Aceite do Parceiro', 'type' => 'datetime'],
    3 => ['name' => 'campoqualquerfield', 'label' => 'Campo qualquer', 'type' => 'text'],
]);
$ok('campos adicionais sem cabeçalho são agrupados pela configuração', array_column($secs, 0) === ['Atendimento', 'Parceiro', 'Outros']);
$secs = \GlpiPlugin\Chamados\ExtraFields::sections([1 => ['name' => 'h', 'label' => 'Bloco A', 'type' => 'header'], 2 => ['name' => 'x', 'label' => 'X', 'type' => 'text']]);
$ok('com cabeçalho do Fields, o agrupamento segue os cabeçalhos', array_column($secs, 0) === ['Bloco A']);

// ---------------------------------------------------------------- campos adicionais (plugin Fields), se houver bloco para chamados
$xf = \GlpiPlugin\Chamados\ExtraFields::blocks((new Ticket())->getById($id) ?: new Ticket());
if (!\GlpiPlugin\Chamados\ExtraFields::available()) {
    $ok('sem o plugin Fields, os campos adicionais ficam de fora sem erro', $xf === [] && \GlpiPlugin\Chamados\ExtraFields::newTicketHtml() === '');
} elseif ($xf) {
    $b = $xf[0];
    $text = array_values(array_filter($b['fields'], fn ($f) => $f['type'] === 'text' && !(int) $f['is_readonly']))[0] ?? null;
    if ($text && $b['right'] > READ) {
        $post(['do' => 'xfields', 'tickets_id' => $id, 'c_id' => (int) $b['c']['id'], $text['name'] => "$tag valor extra"]);
        $again = \GlpiPlugin\Chamados\ExtraFields::blocks((new Ticket())->getById($id));
        $ok('campos adicionais: valor gravado pelo Fields a partir da ficha', ($again[0]['values'][$text['name']] ?? '') === "$tag valor extra");
    }
    [$xhtml] = (function () use ($root, $id) { $_GET = ['id' => $id]; ob_start(); include $root . '/plugins/chamados/front/ficha.php'; return [ob_get_clean()]; })();
    $ok('ficha mostra o bloco de campos adicionais com o editor do Fields', str_contains($xhtml, 'ch-xf-card') && str_contains($xhtml, "name='do' value='xfields'"));
}

$post(['do' => 'followup', 'tickets_id' => $id, 'content' => '']);
$ok('acompanhamento vazio é recusado', countElementsInTable('glpi_itilfollowups', ['itemtype' => 'Ticket', 'items_id' => $id]) === 4);

// anexo junto com a resposta (sem texto: vira "Segue anexo.")
$pref = uniqid('', true) . '_';
file_put_contents(GLPI_TMP_DIR . '/' . $pref . 'teste-anexo.txt', "anexo de teste\n");
$docsBefore = countElementsInTable('glpi_documents_items', ['itemtype' => 'ITILFollowup']) + countElementsInTable('glpi_documents_items', ['itemtype' => 'Ticket', 'items_id' => $id]);
$post(['do' => 'followup', 'tickets_id' => $id, 'content' => '', '_filename' => [$pref . 'teste-anexo.txt'], '_prefix_filename' => [$pref], '_tag_filename' => ['']]);
$fupId = (int) ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_itilfollowups', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $id, 'content' => ['LIKE', '%Segue anexo.%']], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current()['id'] ?? 0);
$docsAfter = countElementsInTable('glpi_documents_items', ['itemtype' => 'ITILFollowup']) + countElementsInTable('glpi_documents_items', ['itemtype' => 'Ticket', 'items_id' => $id]);
$ok("acompanhamento só com anexo é aceito (\"Segue anexo.\") e o documento fica no chamado (#$fupId)", $fupId > 0 && $docsAfter > $docsBefore);
$pref2 = uniqid('', true) . '_';
file_put_contents(GLPI_TMP_DIR . '/' . $pref2 . 'print-tarefa.txt', "tarefa\n");
$post(['do' => 'task', 'tickets_id' => $id, 'content' => 'Troquei o cabo, segue foto', 'actiontime' => 900, 'state' => 2, '_filename' => [$pref2 . 'print-tarefa.txt'], '_prefix_filename' => [$pref2], '_tag_filename' => ['']]);
$taskId = (int) ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_tickettasks', 'WHERE' => ['tickets_id' => $id, 'content' => ['LIKE', '%segue foto%']], 'LIMIT' => 1])->current()['id'] ?? 0);
$ok("tarefa com anexo gravada com o documento (#$taskId)", $taskId > 0 && countElementsInTable('glpi_documents', ['filename' => 'print-tarefa.txt']) >= 1);
// imagem anexada a um acompanhamento aparece em miniatura na linha do tempo, com pré-visualização
$pref3 = uniqid('', true) . '_';
file_put_contents(GLPI_TMP_DIR . '/' . $pref3 . 'print-erro.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
$post(['do' => 'followup', 'tickets_id' => $id, 'content' => 'Segue o print do erro', '_filename' => [$pref3 . 'print-erro.png'], '_prefix_filename' => [$pref3], '_tag_filename' => ['']]);
$fupImg = (int) ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_itilfollowups', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $id, 'content' => ['LIKE', '%print do erro%']], 'LIMIT' => 1])->current()['id'] ?? 0);
$fh = (function () use ($root, $id) { $_GET = ['id' => $id]; ob_start(); try { include $root . '/plugins/chamados/front/ficha.php'; } catch (Throwable $e) { echo $e->getMessage(); } return ob_get_clean(); })();
$ok('linha do tempo: imagem em miniatura com pré-visualização e arquivo em cartão com Baixar',
    str_contains($fh, "class='ch-att-img'") && str_contains($fh, "data-ch-preview='image'") && str_contains($fh, 'print-erro.png')
    && str_contains($fh, "class='ch-att-file'") && str_contains($fh, 'teste-anexo.txt') && substr_count($fh, 'print-erro.png') === 8);   // 8 = na faixa "Anexos do chamado" e no acompanhamento (4 cada: título, nome, alt e legenda), sem repetir como documento solto
$ok('anexos sempre à vista: faixa "Anexos do chamado" abaixo da descrição, com a origem, e o atalho "N anexos" no topo', str_contains($fh, "id='ch-anexos'") && str_contains($fh, 'Anexos do chamado') && str_contains($fh, "href='#ch-anexos'") && str_contains($fh, 'acompanhamento de '));
(new ITILFollowup())->delete(['id' => $fupImg], true);
foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_documents', 'WHERE' => ['filename' => 'print-erro.png']]) as $d) {
    (new Document())->delete(['id' => $d['id']], true);
}
// pré-visualização de outros formatos (planilha, Word, PowerPoint, texto, e-mail, zip)
use GlpiPlugin\Chamados\FilePreview;
$pv = GLPI_TMP_DIR . '/chpv_' . uniqid();
@mkdir($pv);
$book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
$book->getActiveSheet()->setTitle('Custos')->fromArray([['Item', 'Valor'], ['Toner', 350.5], ['Cabo', 20]]);
$book->createSheet()->setTitle('Resumo')->setCellValue('A1', 'Total')->setCellValue('B1', '=SUM(Custos!B2:B3)');
(new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save("$pv/planilha.xlsx");
file_put_contents("$pv/dados.csv", "Nome;Setor\nAna;TI\nBruno;RH\n");
$mkzip = function (string $file, array $entries) { $z = new ZipArchive(); $z->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE); foreach ($entries as $n => $c) { $z->addFromString($n, $c); } $z->close(); };
$W = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
$mkzip("$pv/relatorio.docx", ['word/document.xml' => "<?xml version='1.0'?><w:document $W><w:body>"
    . '<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Relatório de visita</w:t></w:r></w:p>'
    . '<w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Equipamento:</w:t></w:r><w:r><w:t xml:space="preserve"> impressora HP</w:t></w:r></w:p>'
    . '<w:tbl><w:tr><w:tc><w:p><w:r><w:t>Peça</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>Qtd</w:t></w:r></w:p></w:tc></w:tr><w:tr><w:tc><w:p><w:r><w:t>Toner</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>2</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
    . '</w:body></w:document>']);
$A = 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"';
$mkzip("$pv/apresentacao.pptx", ['ppt/slides/slide1.xml' => "<?xml version='1.0'?><p:sld $A><a:p><a:r><a:t>Plano de migração</a:t></a:r></a:p><a:p><a:r><a:t>Fase 1: inventário</a:t></a:r></a:p></p:sld>",
    'ppt/slides/slide2.xml' => "<?xml version='1.0'?><p:sld $A><a:p><a:r><a:t>Cronograma</a:t></a:r></a:p></p:sld>"]);
$mkzip("$pv/ata.odt", ['content.xml' => '<?xml version="1.0"?><office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"><office:body><office:text><text:h>Ata da reunião</text:h><text:p>Decidimos trocar o switch.</text:p></office:text></office:body></office:document-content>']);
file_put_contents("$pv/log.txt", mb_convert_encoding("Ação concluída às 10h\n", 'Windows-1252', 'UTF-8'));
file_put_contents("$pv/config.json", '{"servidor":"srv01","porta":443}');
file_put_contents("$pv/mensagem.eml", "From: Fornecedor <f@ex.com>\r\nTo: ti@oak.com\r\nSubject: =?UTF-8?B?" . base64_encode('Orçamento do toner') . "?=\r\nContent-Type: multipart/mixed; boundary=\"XX\"\r\n\r\n--XX\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nSegue o or=C3=A7amento.\r\n--XX\r\nContent-Type: application/pdf; name=\"orc.pdf\"\r\nContent-Disposition: attachment; filename=\"orc.pdf\"\r\n\r\nxxx\r\n--XX--\r\n");
$mkzip("$pv/pacote.zip", ['leia-me.txt' => 'oi', 'fotos/a.jpg' => 'x']);
file_put_contents("$pv/desenho.dwg", 'binario');
$chk = [
    ['planilha.xlsx', fn ($r) => $r['kind'] === 'sheet' && str_contains($r['html'], 'Custos') && str_contains($r['html'], 'Resumo') && str_contains($r['html'], 'Toner') && str_contains($r['html'], '370.5')],
    ['dados.csv', fn ($r) => str_contains($r['html'], '<th>Nome</th>') && str_contains($r['html'], '<td>Bruno</td>')],
    ['relatorio.docx', fn ($r) => str_contains($r['html'], '<h3>Relatório de visita</h3>') && str_contains($r['html'], '<b>Equipamento:</b>') && str_contains($r['html'], '<td>Toner</td>')],
    ['apresentacao.pptx', fn ($r) => str_contains($r['html'], 'Slide 1') && str_contains($r['html'], 'Plano de migração') && str_contains($r['html'], 'Cronograma') && str_contains($r['note'], '2 slides')],
    ['ata.odt', fn ($r) => str_contains($r['html'], 'Ata da reunião') && str_contains($r['html'], 'trocar o switch')],
    ['log.txt', fn ($r) => str_contains($r['html'], 'Ação concluída')],
    ['config.json', fn ($r) => str_contains($r['html'], '&quot;porta&quot;: 443')],
    ['mensagem.eml', fn ($r) => str_contains($r['html'], 'Orçamento do toner') && str_contains($r['html'], 'Segue o orçamento.') && str_contains($r['html'], 'orc.pdf')],
    ['pacote.zip', fn ($r) => str_contains($r['html'], 'fotos/a.jpg')],
];
foreach ($chk as [$file, $test]) {
    $r = FilePreview::render("$pv/$file", $file);
    $ok("pré-visualização de $file" . ($r['ok'] ? '' : ' — ' . $r['note']), $r['ok'] && $test($r));
}
$rx = FilePreview::render("$pv/desenho.dwg", 'desenho.dwg');
$ok('formato sem pré-visualização avisa e manda baixar', !$rx['ok'] && str_contains($rx['note'], 'Baixar') && FilePreview::kind('desenho.dwg') === '');
$ok('tipos: vídeo, áudio, planilha, imagem, pdf', FilePreview::kind('a.mp4') === 'video' && FilePreview::kind('a.mp3') === 'audio' && FilePreview::kind('a.xlsx') === 'doc' && FilePreview::kind('a.png') === 'image' && FilePreview::kind('a.PDF') === 'pdf');
$ok('texto do arquivo nunca vira HTML ativo', !str_contains(FilePreview::render((function () use ($pv) { file_put_contents("$pv/x.txt", '<script>alert(1)</script>'); return "$pv/x.txt"; })(), 'x.txt')['html'], '<script>'));
// pelo endereço da ficha (com a permissão do GLPI): planilha anexada a um acompanhamento
$pref4 = uniqid('', true) . '_';
copy("$pv/planilha.xlsx", GLPI_TMP_DIR . '/' . $pref4 . 'planilha.xlsx');
$post(['do' => 'followup', 'tickets_id' => $id, 'content' => 'Planilha de custos', '_filename' => [$pref4 . 'planilha.xlsx'], '_prefix_filename' => [$pref4], '_tag_filename' => ['']]);
$xdoc = (int) ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_documents', 'WHERE' => ['filename' => 'planilha.xlsx'], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current()['id'] ?? 0);
$ajax = function (array $get) use ($root) { $_GET = $get; ob_start(); try { include $root . '/plugins/chamados/ajax/preview.php'; } catch (Throwable $e) { echo json_encode(['ok' => false, 'note' => $e->getMessage()]); } return json_decode((string) ob_get_clean(), true) ?: []; };
$j = $ajax(['docid' => $xdoc, 'tickets_id' => $id]);
$ok('endereço de pré-visualização abre a planilha do chamado', !empty($j['ok']) && str_contains((string) ($j['html'] ?? ''), 'Toner') && ($j['name'] ?? '') === 'planilha.xlsx');
$j2 = $ajax(['docid' => $xdoc, 'tickets_id' => $id2 ?? 999999999]);
$ok('o mesmo arquivo não abre por outro chamado', empty($j2['ok']));
$fh2 = (function () use ($root, $id) { $_GET = ['id' => $id]; ob_start(); try { include $root . '/plugins/chamados/front/ficha.php'; } catch (Throwable $e) {} return ob_get_clean(); })();
$ok('ficha mostra "Ver" na planilha', (bool) preg_match("/data-ch-preview='doc' data-name='planilha\\.xlsx' data-doc='$xdoc'/", $fh2));
foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_itilfollowups', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $id, 'content' => ['LIKE', '%Planilha de custos%']]]) as $f) {
    (new ITILFollowup())->delete(['id' => $f['id']], true);
}
(new Document())->delete(['id' => $xdoc], true);
array_map('unlink', glob("$pv/*"));
@rmdir($pv);
// orientação de uso da ficha (ajuda nesta tela e assistente)
use GlpiPlugin\Chamados\Guide;
$gq = [
    'onde estão os anexos do chamado?' => 'anexos', 'não acho o anexo' => 'anexos', 'como anexo um print?' => 'anexar', 'quero mandar um arquivo para o cliente' => 'anexar',
    'onde vejo o status?' => 'status_onde', 'onde vejo o sla' => 'sla_onde', 'o sla estourou, e agora?' => 'sla_estourado', 'por que o prazo não anda no fim de semana' => 'sla_parado',
    'como ponho o chamado pendente aguardando fornecedor' => 'pendente', 'como respondo o cliente' => 'responder', 'não consigo enviar a resposta' => 'erro_enviar',
    'o anexo não abre' => 'erro_anexo', 'como solucionar o chamado' => 'solucionar', 'como mudar a categoria' => 'categoria', 'como adicionar um observador' => 'pessoas',
    'o cliente recusou a solução' => 'reabrir', 'não acho o chamado na lista' => 'erro_nao_acho', 'como registrar o tempo gasto' => 'tarefa', 'resposta privada o cliente vê?' => 'privado',
    'o que significa planejado' => 'status_significado', 'como exportar para excel' => 'painel_exportar', 'não consigo assumir' => 'erro_assumir',
];
$miss = [];
foreach ($gq as $q => $want) {
    if (($got = Guide::match($q)) !== $want) {
        $miss[] = "\"$q\" → " . ($got ?: '—') . " (esperado $want)";
    }
}
$ok('ajuda entende ' . (count($gq) - count($miss)) . ' de ' . count($gq) . ' perguntas' . ($miss ? ': ' . implode('; ', $miss) : ''), !$miss);
$ok('fora da ficha, só responde quando a pergunta fala de chamado', Guide::answer('onde eu abro o Avisos?') === null && Guide::answer('Como trocar de área (entidade) no GLPI') === null && Guide::answer('onde vejo os anexos do chamado?') !== null);
$ok('status por número fica com o assistente (não vira orientação)', Guide::match('status do chamado 1097') === '' && Guide::match('quanto é 2 mais 2') === '');
$ga = Guide::answer('onde estão os anexos?', $id);
$ok('resposta usa os dados do chamado aberto e oferece "Mostrar na tela"', $ga && str_contains($ga[0], 'Este chamado tem') && ($ga[1][0]['event'] ?? '') === 'ch:guide' && str_contains($ga[1][0]['url'], '#guia=anexos'));
$gs = Guide::answer('onde vejo o sla', $id);
$ok('SLA com o prazo real deste chamado', $gs && (str_contains($gs[0], 'Atrasado') || str_contains($gs[0], 'Vence') || str_contains($gs[0], 'sem prazo') || str_contains($gs[0], 'não tem prazo') || str_contains($gs[0], 'No prazo') || str_contains($gs[0], 'Fora do prazo')));
$tours = Guide::tours();
$ok('passos de "Mostrar na tela" para ' . count($tours) . ' assuntos', count($tours) >= 30 && isset($tours['anexos']['steps'][1]['sel']));
$fh3 = (function () use ($root, $id) { $_GET = ['id' => $id]; ob_start(); try { include $root . '/plugins/chamados/front/ficha.php'; } catch (Throwable $e) {} return ob_get_clean(); })();
$ok('ficha tem o botão "Ajuda", a gaveta com os assuntos e os passos em JSON', str_contains($fh3, "data-drawer='guia'") && str_contains($fh3, "id='ch-guide-data'") && str_contains($fh3, 'Onde estão os anexos do chamado') && str_contains($fh3, "data-ch-guide='anexar'"));
if (Plugin::isPluginActive('ajuda') && class_exists(\GlpiPlugin\Ajuda\Integrations::class) && method_exists(\GlpiPlugin\Ajuda\Integrations::class, 'context')) {
    $ok('assistente da Central de Ajuda na ficha com o chamado no contexto', str_contains($fh3, 'data-ctx=') && str_contains($fh3, '&quot;ticket&quot;:' . $id));
    \GlpiPlugin\Ajuda\Integrations::setContext(['ticket' => $id, 'screen' => 'ficha']);
    $ia = \GlpiPlugin\Ajuda\Integrations::enabled('chamados_guia') ? \GlpiPlugin\Ajuda\Integrations::answer('onde vejo os anexos?') : null;
    $ok('assistente responde "onde vejo os anexos?" pela orientação da ficha (ligada em "O assistente conversa com")', $ia && $ia[2] === 'chamados_guia' && str_contains($ia[0], 'Anexos do chamado'));
    $is = \GlpiPlugin\Ajuda\Integrations::answer('status do chamado ' . $id);
    $ok('"status do chamado N" continua com o status do assistente', $is && $is[2] === 'chamados');
    \GlpiPlugin\Ajuda\Integrations::setContext([]);
}

// volta a contagem de acompanhamentos para os testes seguintes
(new ITILFollowup())->delete(['id' => $fupId], true);
(new TicketTask())->delete(['id' => $taskId], true);
foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_documents', 'WHERE' => ['filename' => ['teste-anexo.txt', 'print-tarefa.txt']]]) as $d) {
    (new Document())->delete(['id' => $d['id']], true);
}
[$fhtml] = [(function () use ($root, $id) { $_GET = ['id' => $id]; ob_start(); try { include $root . '/plugins/chamados/front/ficha.php'; } catch (Throwable $e) {} return ob_get_clean(); })()];
$ok('caixa de resposta tem o campo de anexos (arrastar e colar)', str_contains($fhtml, "class='ch-reply-files'") && (bool) preg_match('/pasteZone\s*: \$\(.#ch.{0,8}reply.{0,8}text/', $fhtml));

// ---------------------------------------------------------------- telas
$render = function (string $file, array $get = []) use ($root): array {
    $_GET = $get;
    ob_start();
    $err = null;
    try { include $root . '/plugins/chamados/front/' . $file; } catch (Throwable $e) { $err = get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(); }
    return [ob_get_clean(), $err];
};
foreach ([
    'painel.php' => [[], 'ch-table-main'], 'painel.php?q' => [['q' => $tag, 'by' => 'sla'], "$tag Impressora"], 'painel.php?tech' => [['by' => 'tech', 'status' => 'all'], 'ch-grp'],
    'painel.php?prio' => [['by' => 'priority'], 'Agrupar por'], 'ficha.php' => [['id' => $id], 'Troca do toner'], 'config.php' => [[], 'Lista de chamados abre o painel'],
] as $key => [$get, $needle]) {
    [$html, $err] = $render(explode('?', $key)[0], $get);
    $bad = $err || preg_match('/(Fatal error|Warning:|Notice:|Deprecated:|Uncaught|Stack trace)/', $html) || stripos($html, $needle) === false;
    $ok("tela $key" . ($err ? " — $err" : (stripos($html, $needle) === false ? " — falta \"$needle\"" : '')), !$bad);
}
// ---------------------------------------------------------------- colunas escolhidas e exportação
use GlpiPlugin\Chamados\{Columns, Export};
$hadCols = Columns::customized();
$prevCols = Columns::chosen();
$cat = Columns::catalog();
$ok('catálogo tem as colunas da visão clássica (' . count($cat) . ')', count(array_intersect(['urgency', 'impact', 'origin', 'location', 'tto', 'takeinto', 'solvedate', 'n_fu', 'satisfaction', 'validation', 'techg', 'obs'], array_keys($cat))) === 12);
Columns::save([]);
$ok('sem escolha usa o padrão (' . implode(',', Columns::chosen()) . ')', Columns::chosen() === Columns::defaults() || Columns::chosen() === Columns::DEFAULT);
$mine = ['category', 'urgency', 'impact', 'origin', 'n_fu', 'status', 'naoexiste'];
$saved = Columns::save($mine);
$ok('escolha grava na ordem e ignora chave inválida', $saved === array_slice($mine, 0, 6) && Columns::chosen() === $saved && Columns::customized());
$rowsT = Tickets::rows(Tickets::filters(['q' => $tag, 'status' => 'all']));
$ctxT = Columns::load($rowsT, array_keys($cat));
$tt = $rowsT[$id];
$ok('valores: urgência "' . Columns::text('urgency', $tt, $ctxT) . '", acompanhamentos ' . Columns::text('n_fu', $tt, $ctxT) . ', requerente "' . Columns::text('req', $tt, $ctxT) . '"',
    Columns::text('urgency', $tt, $ctxT) === ([5 => 'Muito alta', 4 => 'Alta', 3 => 'Média', 2 => 'Baixa', 1 => 'Muito baixa'][(int) $tt['urgency']] ?? '?') && (int) Columns::text('n_fu', $tt, $ctxT) >= 1 && Columns::text('req', $tt, $ctxT) !== '' && Columns::text('status', $tt, $ctxT) !== '');
$allOk = true;
foreach (array_keys($cat) as $ck) {
    try { Columns::text($ck, $tt, $ctxT, true); Columns::cell($ck, $tt, $ctxT); } catch (Throwable $e) { $allOk = false; echo "   coluna $ck: " . $e->getMessage() . "\n"; }
}
$ok('todas as ' . count($cat) . ' colunas desenham sem erro', $allOk);
[$html, $err] = $render('painel.php', ['q' => $tag, 'status' => 'all']);
foreach (['Origem', 'Acompanhamentos', 'Colunas da tabela', 'exportar.php'] as $needle) {
    if (!str_contains($html, $needle)) {
        echo "   painel sem \"$needle\"\n";
    }
}
$ok('painel com as colunas escolhidas, gaveta "Colunas" e menu Exportar' . ($err ? " — $err" : ''), !$err && str_contains($html, 'Origem') && str_contains($html, 'Acompanhamentos') && str_contains($html, 'Colunas da tabela')
    && str_contains($html, 'exportar.php') && str_contains($html, "value='pdf'") && str_contains($html, "ch-col-names'><span>Categoria</span><span>Urgência</span>"));
$fx = Tickets::filters(['q' => $tag, 'status' => 'all']);
$xl = Export::xlsx($fx, false, 'Teste');
$tmpx = tempnam(GLPI_TMP_DIR, 'chtest');
file_put_contents($tmpx, $xl);
$book = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpx);
$sh = $book->getSheetByName('Chamados');
$hd = $sh->rangeToArray('A5:I5')[0];
$titles = array_column($sh->rangeToArray('B6:B30'), 0);
$ok('Excel: cabeçalho ' . implode('|', array_filter($hd)) . ', chamado de teste, tabela do Excel e aba Resumo', str_starts_with($xl, 'PK') && $hd[0] === 'Nº' && $hd[3] === 'Categoria' && $hd[8] === 'Status'
    && (bool) array_filter($titles, fn ($x) => str_starts_with((string) $x, "$tag Impressora")) && $book->getSheetByName('Resumo') !== null && count($sh->getTableCollection()) === 1
    && str_contains((string) $sh->getCell('A6')->getHyperlink()->getUrl(), 'ficha.php?id='));
$xlAll = Export::xlsx($fx, true, 'Teste');
file_put_contents($tmpx, $xlAll);
$shAll = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpx)->getSheetByName('Chamados');
$cAll = $shAll->getHighestDataColumn(5);
$dateCol = array_search('Aberto em', $shAll->rangeToArray('A5:' . $cAll . '5')[0], true);
$ok('Excel: "Aberto em" é data de verdade', $dateCol !== false && is_numeric($shAll->getCell(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($dateCol + 1) . '6')->getValue()));
$ok("Excel completo tem todas as colunas (até $cAll)", \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($cAll) === count($cat) + 3);
@unlink($tmpx);
$pdf = Export::pdf($fx, false, 'Teste');
$ok('PDF da lista gerado (' . round(strlen($pdf) / 1024) . ' KB)', str_starts_with($pdf, '%PDF') && strlen($pdf) > 5000);
$pdfAll = Export::pdf(Tickets::filters(['status' => 'all']), true, 'Teste');
$ok('PDF com todas as colunas e todos os chamados (' . round(strlen($pdfAll) / 1024) . ' KB)', str_starts_with($pdfAll, '%PDF'));

// ---------------------------------------------------------------- período e filtros extras
$ok('período "mês" vira o intervalo do mês', Tickets::periodRange(Tickets::filters(['period' => 'M2026-10'])) === ['2026-10-01 00:00:00', '2026-11-01 00:00:00']);
$ok('período inválido é ignorado', Tickets::filters(['period' => 'xx'])['period'] === '');
$ok('chamado de 3 dias atrás entra em "últimos 7 dias" e não em "mais antigos que 30 dias"',
    isset(Tickets::rows(Tickets::filters(['q' => $tag, 'status' => 'all', 'period' => '7d']))[$id]) && !isset(Tickets::rows(Tickets::filters(['q' => $tag, 'status' => 'all', 'period' => 'o30']))[$id]));
$d3 = date('Y-m-d', time() - 3 * DAY_TIMESTAMP);
$ok('período personalizado (de/até) pega o dia da abertura', isset(Tickets::rows(Tickets::filters(['q' => $tag, 'status' => 'all', 'period' => 'custom', 'from' => $d3, 'to' => $d3]))[$id]));
$ok('filtro por requerente', isset(Tickets::rows(Tickets::filters(['q' => $tag, 'status' => 'all', 'req' => $me]))[$id]) && !Tickets::rows(Tickets::filters(['q' => $tag, 'status' => 'all', 'req' => 999999])));
$ok('filtro por entidade (com as de baixo)', isset(Tickets::rows(Tickets::filters(['q' => $tag, 'status' => 'all', 'ent' => 0]))[$id]));
$ord = Tickets::ordered(Tickets::filters(['status' => 'all', 'sort' => 'oldest', 'by' => 'status']), Tickets::rows(Tickets::filters(['status' => 'all', 'sort' => 'oldest']), 200), [], []);
$firstIds = reset($ord)['ids'];
$okOrder = true;
for ($i = 1; $i < count($firstIds); $i++) {
    $okOrder = $okOrder && strtotime(Tickets::rows(Tickets::filters(['q' => '#' . $firstIds[$i - 1], 'status' => 'all']))[$firstIds[$i - 1]]['date'] ?? 'now') <= strtotime(Tickets::rows(Tickets::filters(['q' => '#' . $firstIds[$i], 'status' => 'all']))[$firstIds[$i]]['date'] ?? 'now');
    if ($i > 5) break;
}
$ok('ordem "mais antigos primeiro"', $okOrder);
$xp = Export::xlsx(Tickets::filters(['q' => $tag, 'status' => 'all', 'period' => 'l3']), false, 'Teste');
$tmpp = tempnam(GLPI_TMP_DIR, 'chtest');
file_put_contents($tmpp, $xp);
$a3 = (string) \PhpOffice\PhpSpreadsheet\IOFactory::load($tmpp)->getSheetByName('Chamados')->getCell('A3')->getValue();
@unlink($tmpp);
$ok('Excel mostra o período no topo', str_contains($a3, 'Período: Últimos 3 meses'));
[$html, $err] = $render('painel.php', ['period' => 'l3']);
$ok('painel com período, "Mais filtros" e "Extrair relatório"' . ($err ? " — $err" : ''), !$err && str_contains($html, 'Últimos 3 meses') && str_contains($html, 'Mais filtros') && str_contains($html, 'Extrair relatório') && str_contains($html, "name='dfield'"));

Columns::save($hadCols ? $prevCols : []);

[$html] = $render('ficha.php', ['id' => $id]);
$ok('ficha mostra a linha do tempo, a resposta e as ações', str_contains($html, 'ch-tl-item') && str_contains($html, 'ch-reply collapsed') && str_contains($html, 'Abrir no GLPI'));
$ok('ficha traz os campos editáveis, atores com retirar e itens/anexos', str_contains($html, "id='ch-fields'") && str_contains($html, "value='actor_del'") && str_contains($html, "id='ch-card-items'") && str_contains($html, "value='attach'"));
$ok('ficha enxuta: cabeçalho com prazo estourado, três colunas, próxima ação, prazos e mudanças de status na linha do tempo', str_contains($html, 'ch-head-due late') && str_contains($html, 'ch-ficha3') && str_contains($html, 'ch-nx') && str_contains($html, 'ch-card-people') && str_contains($html, 'ch-card-prazos') && !str_contains($html, "class='ch-steps'")
    && str_contains($html, 'mudou o status de') && str_contains($html, 'data-ch-insert') && str_contains($html, "data-ch-tl='event'"));
$post(['do' => 'solution', 'tickets_id' => $id, 'content' => 'Toner trocado.']);
$ok('Solução: chamado solucionado', (int) (new Ticket())->getById($id)->fields['status'] === 5);
[$html] = $render('ficha.php', ['id' => $id]);
$ok('ficha do solucionado não oferece Assumir', !str_contains($html, 'ti-hand-grab'));
$ok('logo depois de solucionar, a ficha oferece o PDF do atendimento (uma vez)', str_contains($html, 'Baixar PDF do atendimento') && !isset($_SESSION['ch_pdf_offer'][$id]));

// ---------------------------------------------------------------- PDF do atendimento (padrão OAK)
$pdf = \GlpiPlugin\Chamados\TicketPdf::build((new Ticket())->getById($id), 'Teste');
$ok('PDF do chamado de teste é gerado (%PDF, ' . round(strlen($pdf) / 1024) . ' KB)', str_starts_with($pdf, '%PDF') && strlen($pdf) > 20000);
$demo = (new Ticket())->getById(1088);
if ($demo && !$demo->isNewItem()) {
    $pdf1088 = \GlpiPlugin\Chamados\TicketPdf::build($demo, 'Teste');
    $ok('PDF do #1088 é gerado (%PDF, ' . round(strlen($pdf1088) / 1024) . ' KB)', str_starts_with($pdf1088, '%PDF'));
    @file_put_contents(sys_get_temp_dir() . '/chamado-1088-amostra.pdf', $pdf1088);
}
$docsBefore = countElementsInTable('glpi_documents_items', ['itemtype' => 'Ticket', 'items_id' => $id]);
Settings::set(['pdf_attach' => '1']);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['id' => $id, 'anexar' => 1];
$_REQUEST = $_POST;
ob_start();
try { include $root . '/plugins/chamados/front/pdf.php'; } catch (Throwable $e) { }
$out = ob_get_clean();
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = $_REQUEST = [];
Settings::set(['pdf_attach' => '0']);
$ok('com "anexar" ligado, o PDF baixado no fechamento vira documento do chamado', str_starts_with($out, '%PDF') && countElementsInTable('glpi_documents_items', ['itemtype' => 'Ticket', 'items_id' => $id]) === $docsBefore + 1);

// ---------------------------------------------------------------- novo chamado (front/novo.php + do=create)
$catId = (int) (new ITILCategory())->add(['name' => "$tag Categoria", 'entities_id' => 0, 'is_recursive' => 1, 'is_incident' => 1, 'is_request' => 0]);
[$html, $err] = $render('novo.php');
$ok('tela Novo chamado' . ($err ? " — $err" : ''), !$err && str_contains($html, 'data-ch-new') && str_contains($html, "$tag Categoria") && str_contains($html, 'Prioridade calculada')
    && !preg_match('/(Fatal error|Warning:|Notice:|Deprecated:)/', $html));
if (Plugin::isPluginActive('ajuda') && class_exists(\GlpiPlugin\Ajuda\Embed::class)) {
    $ok('assistente da Central de Ajuda na tela (fora do formulário) e botão com o contexto', str_contains($html, 'data-aj-fab') && str_contains($html, "data-inline-ticket='1'")
        && str_contains($html, 'data-ajuda-ask') && strpos($html, 'data-aj-pop') > strrpos($html, '</form>'));
}
$ok('categoria só de incidente marcada para o filtro por tipo', (bool) preg_match("/value='$catId' data-types='1' data-ents='[0-9,]*0/", $html));
$before = countElementsInTable('glpi_tickets');
$post(['do' => 'create', 'name' => '', 'content' => '', 'urgency' => 3, 'impact' => 3]);
$ok('abertura sem título nem descrição é recusada e o rascunho fica guardado', countElementsInTable('glpi_tickets') === $before && isset($_SESSION['ch_new_draft']));
[$html] = $render('novo.php');
$ok('rascunho volta para a tela e é consumido', !isset($_SESSION['ch_new_draft']));
$post(['do' => 'create', 'name' => "$tag Aberto pela Central", 'content' => '<p>Monitor piscando</p>', 'entities_id' => 0, 'type' => 1, 'itilcategories_id' => $catId,
    'urgency' => 4, 'impact' => 4, 'requester' => $me, 'observer' => $me, 'tech' => $me]);
$newId = (int) ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_tickets', 'WHERE' => ['name' => "$tag Aberto pela Central"], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current()['id'] ?? 0);
$nt = $newId ? (new Ticket())->getById($newId)->fields : [];
$ok('chamado aberto com categoria, tipo e prioridade da matriz', $newId > 0 && (int) $nt['itilcategories_id'] === $catId && (int) $nt['type'] === 1
    && (int) $nt['priority'] === Ticket::computePriority(4, 4));
$ok('requerente, observador e técnico gravados', countElementsInTable('glpi_tickets_users', ['tickets_id' => $newId, 'users_id' => $me, 'type' => CommonITILActor::REQUESTER]) === 1
    && countElementsInTable('glpi_tickets_users', ['tickets_id' => $newId, 'type' => CommonITILActor::OBSERVER]) === 1
    && countElementsInTable('glpi_tickets_users', ['tickets_id' => $newId, 'type' => CommonITILActor::ASSIGN]) === 1);
$post(['do' => 'create', 'name' => "$tag Sem técnico", 'content' => 'x', 'entities_id' => 0, 'type' => 1, 'urgency' => 3, 'impact' => 3, 'requester' => $me]);
$noTech = (int) ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_tickets', 'WHERE' => ['name' => "$tag Sem técnico"], 'LIMIT' => 1])->current()['id'] ?? 0);
$xfNew = array_values(array_filter(\GlpiPlugin\Chamados\ExtraFields::blocks(new Ticket()), fn ($b) => $b['right'] > READ));
$xfText = $xfNew ? (array_values(array_filter($xfNew[0]['fields'], fn ($f) => $f['type'] === 'text' && !(int) $f['is_readonly']))[0] ?? null) : null;
if ($xfText) {
    [$nhtml] = $render('novo.php');
    $ok('Novo chamado mostra os campos adicionais do Fields', str_contains($nhtml, 'ch-xf-new') && str_contains($nhtml, $xfText['name']));
    $post(['do' => 'create', 'name' => "$tag Com campo extra", 'content' => 'x', 'entities_id' => 0, 'type' => 1, 'urgency' => 3, 'impact' => 3, 'requester' => $me, $xfText['name'] => "$tag extra na abertura"]);
    $xfId = (int) ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_tickets', 'WHERE' => ['name' => "$tag Com campo extra"], 'LIMIT' => 1])->current()['id'] ?? 0);
    $xfVals = $xfId ? (\GlpiPlugin\Chamados\ExtraFields::blocks((new Ticket())->getById($xfId))[0]['values'] ?? []) : [];
    $ok('campo adicional preenchido na abertura fica gravado', ($xfVals[$xfText['name']] ?? '') === "$tag extra na abertura");
    $xfId && (new Ticket())->delete(['id' => $xfId], true);
}
[$html] = $render('ficha.php', ['id' => $noTech]);
$ok('ficha de chamado incompleto mostra os avisos (ninguém assumiu, sem categoria)', $noTech > 0 && str_contains($html, "data-drawer='avisos'") && str_contains($html, 'Ninguém assumiu') && stripos($html, 'sem categoria') !== false);
$ok('ficha sem resposta mostra o estado vazio útil', str_contains($html, 'Ninguém respondeu ainda') && str_contains($html, 'data-ch-focus'));
foreach ([$newId, $noTech] as $x) {
    $x && (new Ticket())->delete(['id' => $x], true);
}
(new ITILCategory())->delete(['id' => $catId], true);

// ---------------------------------------------------------------- desvio das telas nativas
$ok('configuração padrão desvia lista, formulário e abertura', Settings::get('replace_list') === '1' && Settings::get('replace_form') === '1' && Settings::get('replace_new') === '1');

// ---------------------------------------------------------------- SLA pelo calendário (seg–sex 08–17, caso "sexta 17:01")
use GlpiPlugin\Chamados\{BusinessTime, SlaCheck};
$cal = new Calendar();
$cid = (int) $cal->add(['name' => "$tag seg-sex 08-17", 'entities_id' => 0, 'is_recursive' => 1]);
for ($d = 1; $d <= 5; $d++) {
    (new CalendarSegment())->add(['calendars_id' => $cid, 'entities_id' => 0, 'day' => $d, 'begin' => '08:00:00', 'end' => '17:00:00']);
}
$hol = (int) (new Holiday())->add(['name' => "$tag feriado", 'entities_id' => 0, 'is_recursive' => 1, 'begin_date' => '2030-12-25', 'end_date' => '2030-12-25', 'is_perpetual' => 1]);
(new Calendar_Holiday())->add(['calendars_id' => $cid, 'holidays_id' => $hol]);
$slm = new SLM();
$slmId = (int) $slm->add(['name' => "$tag SLM", 'entities_id' => 0, 'is_recursive' => 1, 'calendars_id' => $cid]);
$sla4 = (int) (new SLA())->add(['name' => "$tag 4h", 'slms_id' => $slmId, 'entities_id' => 0, 'is_recursive' => 1, 'type' => SLM::TTR, 'number_time' => 4, 'definition_time' => 'hour']);
BusinessTime::reset();
$fri = '2026-11-27 17:01:00';
$sim = SlaCheck::simulate($sla4, $fri, 0);
$ok("simulador: sexta 17:01 + 4 h úteis vence segunda 12:00 ({$sim['due']}) e começa segunda 08:00 ({$sim['starts']})", $sim['due'] === '2026-11-30 12:00:00' && $sim['starts'] === '2026-11-30 08:00:00');
$fake = ['date' => $fri, 'time_to_resolve' => $sim['due'], 'status' => 2, 'slas_id_ttr' => $sla4, 'entities_id' => 0, 'sla_waiting_duration' => 0];
$ok('no sábado e no domingo o prazo consumido continua 0%', BusinessTime::slaPct($fake, strtotime('2026-11-28 10:00:00')) == 0 && BusinessTime::slaPct($fake, strtotime('2026-11-29 23:00:00')) == 0);
$ok('segunda 10:00 = 50% do prazo (2 de 4 h úteis)', BusinessTime::slaPct($fake, strtotime('2026-11-30 10:00:00')) == 50.0);
$ok('restam 4 h úteis no fim de semana', BusinessTime::remaining($fake, strtotime('2026-11-28 12:00:00')) === 4 * HOUR_TIMESTAMP);
$ok('feriado perpétuo (25/12) não conta', BusinessTime::seconds($cid, strtotime('2026-12-25 08:00:00'), strtotime('2026-12-25 17:00:00')) === 0);
// chamado real com esse SLA
$tk2 = new Ticket();
$id2 = (int) $tk2->add(['name' => "$tag sexta", 'content' => 'x', 'entities_id' => 0, 'date' => $fri, 'slas_id_ttr' => $sla4]);
$tk2->getFromDB($id2);
$ok('GLPI grava o prazo do chamado em segunda 12:00', $tk2->fields['time_to_resolve'] === '2026-11-30 12:00:00');
// armadilha: nível com calendário zerado enquanto o SLM mostra o calendário
$DB->update('glpi_slas', ['calendars_id' => 0], ['id' => $sla4]);
$found = array_filter(SlaCheck::levels(), fn ($f) => str_contains($f['title'], "$tag 4h") && $f['fix']);
$ok('diagnóstico acha o nível com calendário diferente do SLM', count($found) === 1);
$DB->update('glpi_tickets', ['time_to_resolve' => '2026-11-27 21:01:00', 'status' => 2], ['id' => $id2]);
$DB->update('glpi_slas', ['calendars_id' => $cid], ['id' => $sla4]);
$ok('diagnóstico acha o chamado com prazo 24×7 gravado', isset(SlaCheck::mismatches()[$id2]));
$ok('recalcular regrava segunda 12:00', SlaCheck::recalc($id2) && (new Ticket())->getById($id2)->fields['time_to_resolve'] === '2026-11-30 12:00:00');
[$html, $err] = $render('sla.php', ['sim' => 1, 'sim_sla' => $sla4, 'sim_start' => '2026-11-27T17:01']);
$ok('tela do diagnóstico com o simulador' . ($err ? " — $err" : ''), !$err && str_contains($html, 'segunda, 30/11/2026 12:00') && str_contains($html, 'Chamados com prazo divergente'));
$DB->update('glpi_calendars', ['cache_duration' => '[0,1,1,1,1,1,0]'], ['id' => $cid]);
$sim2 = SlaCheck::simulate($sla4, $fri, 0);
$ok('diagnóstico acha o cache do calendário desatualizado (e ele muda o prazo: ' . $sim2['due'] . ')', $sim2['due'] !== '2026-11-30 12:00:00' && count(array_filter(SlaCheck::calendars(), fn ($f) => ($f['fix']['calendar'] ?? 0) === $cid)) === 1);
$tk2->delete(['id' => $id2], true);
(new SLA())->delete(['id' => $sla4], true);
$slm->delete(['id' => $slmId], true);
$cal->delete(['id' => $cid], true);
(new Holiday())->delete(['id' => $hol], true);


// ---------------------------------------------------------------- vencimento, pendente desde e SLA pausado
$sp = new Ticket();
$spid = (int) $sp->add(['name' => "$tag SLA pausado", 'content' => 'teste de pausa', 'entities_id' => 0, 'time_to_resolve' => date('Y-m-d H:i:s', strtotime('+3 days'))]);
$sp->getFromDB($spid);
$render = function () use ($root, $spid) { $_GET = ['id' => $spid]; ob_start(); try { include $root . '/plugins/chamados/front/ficha.php'; } catch (Throwable $e) {} return ob_get_clean(); };
$h = $render();
$ok('ficha mostra "Vence em <data e hora>" e quanto falta', str_contains($h, 'Vence em <b>' . Tickets::dt($sp->fields['time_to_resolve']) . '</b>') && str_contains($h, 'faltam') && !str_contains($h, 'Pendente desde'));
$ok('SLA em andamento enquanto o chamado corre', Tickets::slaState($sp->fields)[0] === 'SLA em andamento' && !Tickets::isPaused($sp->fields));
$sp->update(['id' => $spid, 'status' => 4]);
$sp->getFromDB($spid);
$h = $render();
$ok('pendente: o SLA fica pausado e não conta como atrasado', Tickets::isPaused($sp->fields) && !Tickets::isLate($sp->fields) && str_starts_with(Tickets::dueText($sp->fields), 'SLA pausado · restam') && Tickets::slaState($sp->fields)[0] === 'SLA pausado');
$ok('ficha pendente: "Pendente desde <data>", "SLA pausado" e a data do prazo', str_contains($h, 'Pendente desde <b>' . Tickets::dt($sp->fields['begin_waiting_date']) . '</b>') && str_contains($h, 'SLA pausado') && str_contains($h, "class='ch-head-sla'") && str_contains($h, 'Vence em <b>'));
$ok('prazos: relógio de solução pausado e card de pendência na ficha', str_contains($h, 'data-timer') && str_contains($h, "data-state='pause'") && str_contains($h, 'ch-card-pend') && str_contains($h, 'Retomar'));
$ok('lateral: Vence em, Pendente desde e Situação do SLA', str_contains($h, '<dt>Vence em</dt>') && str_contains($h, '<dt>Pendente desde</dt>') && str_contains($h, '<dt>Situação do SLA</dt>'));
// prazo já passado, mas o chamado parou antes de vencer: continua pausado e não atrasado
$DB->update('glpi_tickets', ['begin_waiting_date' => date('Y-m-d H:i:s', strtotime('-5 days')), 'time_to_resolve' => date('Y-m-d H:i:s', strtotime('-1 day'))], ['id' => $spid]);
$sp->getFromDB($spid);
$ok('prazo passou durante a pendência: não é atraso (parou antes de vencer)', !Tickets::isLate($sp->fields) && Tickets::slaState($sp->fields)[0] === 'SLA pausado');
$late = Tickets::statusWhere('late');
$ok('filtro "atrasados" não traz o pendente que parou antes de vencer', !countElementsInTable('glpi_tickets', array_merge([['glpi_tickets.id' => $spid]], $late)));
$DB->update('glpi_tickets', ['begin_waiting_date' => date('Y-m-d H:i:s', strtotime('-1 hour')), 'time_to_resolve' => date('Y-m-d H:i:s', strtotime('-2 days'))], ['id' => $spid]);
$sp->getFromDB($spid);
$ok('parou depois de vencido: segue atrasado e o filtro traz', Tickets::isLate($sp->fields) && Tickets::slaState($sp->fields)[0] === 'SLA pausado (já vencido)' && countElementsInTable('glpi_tickets', array_merge([['glpi_tickets.id' => $spid]], Tickets::statusWhere('late'))) === 1);
$sp->delete(['id' => $spid], true);

// ---------------------------------------------------------------- limpeza
$tk->delete(['id' => $id], true);
$ok('chamado de teste removido', !countElementsInTable('glpi_tickets', ['id' => $id]));
echo $fail ? "\n$fail FALHA(S)\n" : "\nTudo certo.\n";
exit($fail ? 1 : 0);
