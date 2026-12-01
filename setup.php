<?php

/**
 * Plugin "Central de Chamados" para GLPI 11 e 12.
 *
 * Padroniza a interface de chamados com o layout dos plugins OAK: painel com indicadores e Tabela principal
 * (estilo monday) no lugar da lista nativa, e uma ficha do chamado com contexto (SLA, tempo, histórico do
 * requerente), linha do tempo e ações rápidas. Toda gravação passa pelas classes do GLPI (regras, SLA,
 * notificações e direitos continuam valendo). O formulário nativo continua a um clique ("Editar no GLPI").
 */

use Glpi\Plugin\Hooks;
use GlpiPlugin\Chamados\Access;
use GlpiPlugin\Chamados\Native;

define('PLUGIN_CHAMADOS_VERSION', '0.13.0');
define('PLUGIN_CHAMADOS_MIN_GLPI', '11.0.0');
define('PLUGIN_CHAMADOS_MAX_GLPI', '12.0.99');

function plugin_init_chamados(): void
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['chamados'] = true;

    // aba do plugin em Administração → Perfis (regra do CLAUDE.md dos plugins)
    Plugin::registerClass(GlpiPlugin\Chamados\ProfileTab::class, ['addtabon' => [Profile::class]]);
    Plugin::registerClass(Access::class);

    // sessões abertas antes da instalação (ou de uma atualização) recarregam o direito do plugin
    if (isset($_SESSION['glpiactiveprofile']['id'])
        && (!isset($_SESSION['glpiactiveprofile'][Access::$rightname]) || ($_SESSION['ch_rights_ver'] ?? '') !== PLUGIN_CHAMADOS_VERSION)) {
        $rights = ProfileRight::getProfileRights($_SESSION['glpiactiveprofile']['id'], [Access::$rightname]);
        $_SESSION['glpiactiveprofile'][Access::$rightname] = (int) ($rights[Access::$rightname] ?? 0);
        $_SESSION['ch_rights_ver'] = PLUGIN_CHAMADOS_VERSION;
    }

    if (!Plugin::isPluginActive('chamados')) {
        return;
    }

    // menu Assistência → "Central de Chamados"
    $PLUGIN_HOOKS[Hooks::MENU_TOADD]['chamados'] = ['helpdesk' => Access::class];

    // lista e formulário nativos levam à Central (configurável); "?nativo=1" abre a tela do GLPI
    $PLUGIN_HOOKS[Hooks::POST_INIT]['chamados'] = 'plugin_chamados_post_init';
    // faixa "Abrir na Central de Chamados" no formulário nativo e tema leve nas telas nativas de chamado
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_FORM]['chamados'] = 'plugin_chamados_pre_item_form';
    $PLUGIN_HOOKS[Hooks::ADD_CSS]['chamados'] = ['css/native.css'];
    // motivos de pendência: abre/encerra o período quando o status muda, venha de onde vier
    $PLUGIN_HOOKS[Hooks::ITEM_UPDATE]['chamados'] = [Ticket::class => 'plugin_chamados_ticket_status'];
    $PLUGIN_HOOKS[Hooks::ITEM_ADD]['chamados'] = [Ticket::class => 'plugin_chamados_ticket_status'];
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['chamados'] = [Ticket::class => 'plugin_chamados_ticket_purge'];

    // Portal OAK (Central de Ajuda): cartão do sistema e atalhos do assistente
    $PLUGIN_HOOKS['ajuda_apps']['chamados'] = fn () => [[
        'key' => 'chamados', 'name' => 'Central de Chamados',
        'desc' => 'Fila de chamados com SLA, indicadores e ficha completa do atendimento.',
        'url' => '/plugins/chamados/front/painel.php', 'icon' => 'ti-ticket', 'color' => '#0ea5e9',
        'group' => 'atendimento', 'right' => Access::$rightname,
        'keywords' => ['abrir chamado', 'fila de chamados', 'meus chamados', 'chamados atrasados', 'sla do chamado', 'atender chamado', 'responder chamado', 'chamado sem técnico'],
        'shortcuts' => [
            ['label' => 'Abrir chamado', 'url' => '/plugins/chamados/front/novo.php', 'keywords' => ['abrir chamado', 'novo chamado', 'registrar chamado', 'criar chamado']],
            ['label' => 'Meus chamados', 'url' => '/plugins/chamados/front/painel.php?tech=me', 'keywords' => ['meus chamados', 'chamados atribuídos a mim']],
            ['label' => 'Chamados atrasados', 'url' => '/plugins/chamados/front/painel.php?status=late', 'keywords' => ['chamados atrasados', 'sla estourado', 'fora do prazo']],
            ['label' => 'Chamados sem técnico', 'url' => '/plugins/chamados/front/painel.php?status=noassign', 'keywords' => ['sem técnico', 'sem responsável', 'chamado parado']],
        ],
    ]];

    // assistente da Central de Ajuda: orientação de uso da ficha ("onde está o anexo?", "como ponho pendente?",
    // "não consigo enviar"). Responde antes do status por número; usa o chamado aberto na tela, quando há.
    $PLUGIN_HOOKS['ajuda_assist']['chamados'] = fn () => \GlpiPlugin\Chamados\Assistente::registration();
}

function plugin_chamados_post_init(): void
{
    try {
        Native::onRequest();
    } catch (\Throwable $e) {
    }
}

function plugin_chamados_pre_item_form(array $params): void
{
    try {
        Native::banner($params['item'] ?? null);
    } catch (\Throwable $e) {
    }
}

function plugin_version_chamados(): array
{
    return [
        'name'         => 'Central de Chamados',
        'version'      => PLUGIN_CHAMADOS_VERSION,
        'author'       => 'Evandro Evangelista',
        'license'      => 'GPLv3+',
        'homepage'     => 'https://github.com/evandroevangelista77',
        'requirements' => [
            'glpi' => ['min' => PLUGIN_CHAMADOS_MIN_GLPI, 'max' => PLUGIN_CHAMADOS_MAX_GLPI],
            'php'  => ['min' => '8.1'],
        ],
    ];
}

function plugin_chamados_check_prerequisites(): bool
{
    return true;
}

function plugin_chamados_check_config($verbose = false): bool
{
    return true;
}
