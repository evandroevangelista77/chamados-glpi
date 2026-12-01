<?php

namespace GlpiPlugin\Chamados;

/**
 * Ligação com as telas nativas de chamado.
 *  - Lista (front/ticket.php sem parâmetros, o item do menu) → painel da Central.
 *  - Formulário (front/ticket.form.php?id=N) → ficha da Central.
 *  - Criar chamado (front/ticket.form.php sem parâmetros) → "Novo chamado" da Central.
 * "?nativo=1" abre a tela do GLPI; no formulário a escolha vale 30 minutos para aquele chamado, para que salvar
 * no GLPI (que volta para ticket.form.php?id=N) continue no formulário nativo. Usuários da interface simplificada,
 * criação de chamado com parâmetros (vinda de um item, de um modelo), POST e links com aba forçada nunca são desviados.
 */
class Native
{
    private const NATIVE_TTL = 1800;

    public static function onRequest(): void
    {
        if (PHP_SAPI === 'cli' || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            return;
        }
        global $CFG_GLPI;
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $root = (string) ($CFG_GLPI['root_doc'] ?? '');
        if ($root !== '' && str_starts_with($path, $root)) {
            $path = substr($path, strlen($root));
        }
        if ($path !== '/front/ticket.php' && $path !== '/front/ticket.form.php') {
            return;
        }
        if (!Access::canUse()) {
            return;
        }
        $target = null;
        if ($path === '/front/ticket.php') {
            if (isset($_GET['nativo'])) {
                return;
            }
            if (!$_GET && Settings::get('replace_list') === '1') {
                $target = Menu::url('/front/painel.php');
            }
        } else {
            $id = (int) ($_GET['id'] ?? 0);
            if ($id <= 0) {
                // criar chamado sem nenhum parâmetro (botão "+" do GLPI) → "Novo chamado" da Central
                if (!$_GET && Settings::get('replace_new') === '1' && \Session::haveRight('ticket', CREATE)) {
                    $target = Menu::url('/front/novo.php');
                }
            } elseif (isset($_GET['nativo'])) {
                $_SESSION['ch_native'][$id] = time();
                return;
            } else {
                $recent = (int) ($_SESSION['ch_native'][$id] ?? 0) > time() - self::NATIVE_TTL;
                $extra = array_diff(array_keys($_GET), ['id']);
                if (!$recent && !$extra && Settings::get('replace_form') === '1') {
                    $target = Menu::ticketUrl($id);
                }
            }
        }
        if ($target !== null) {
            // Html::redirect lança exceção e aqui ainda não há o kernel para tratá-la: redireciona direto
            header('Location: ' . $target, true, 302);
            exit;
        }
    }

    /** Faixa no topo do painel de campos do formulário nativo, com o caminho de volta para a ficha. */
    public static function banner($item): void
    {
        if (!$item instanceof \Ticket || $item->isNewItem() || Settings::get('native_banner') !== '1' || !Access::canUse()) {
            return;
        }
        $id = (int) $item->getID();
        echo "<div class='ch-native-bar'><span><i class='ti ti-layout-dashboard me-1'></i>Você está no formulário nativo do GLPI.</span>"
            . "<a class='btn btn-sm btn-primary' href='" . Ui::e(Menu::ticketUrl($id)) . "'><i class='ti ti-arrow-back-up me-1'></i>Voltar à ficha</a></div>";
    }
}
