<?php

/**
 * PDF do atendimento (padrão OAK) de um chamado: ?id=N. Vale para quem pode ver o chamado.
 * Com "anexar o PDF ao chamado" ligado na Configuração e POST anexar=1 (aviso pós-solução), o PDF também vira documento do chamado.
 * Não conflita com o plugin "pdf" (aba PDF export): é outro botão, com outro layout.
 */

use GlpiPlugin\Chamados\Access;
use GlpiPlugin\Chamados\Settings;
use GlpiPlugin\Chamados\TicketPdf;

Session::checkLoginUser();
Access::require(Access::canUse());
$id = (int) ($_REQUEST['id'] ?? 0);
$ticket = new Ticket();
if ($id <= 0 || !$ticket->getFromDB($id) || !$ticket->can($id, READ)) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
$pdf = TicketPdf::build($ticket, getUserName((int) Session::getLoginUserID()));
$name = TicketPdf::filename($ticket);

// só por POST (com o token CSRF que o GLPI confere); por GET apenas baixa
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['anexar']) && Settings::get('pdf_attach') === '1' && $ticket->can($id, UPDATE)) {
    // grava como documento do chamado pelo caminho de upload do GLPI (pasta temporária + _filename)
    $prefix = uniqid('', true) . '_';
    if (@file_put_contents(GLPI_TMP_DIR . '/' . $prefix . $name, $pdf) !== false) {
        $ticket->update(['id' => $id, '_filename' => [$prefix . $name], '_prefix_filename' => [$prefix], '_tag_filename' => ['']]);
    }
}

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: private, no-store');
echo $pdf;
