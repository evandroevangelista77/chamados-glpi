<?php

namespace GlpiPlugin\Chamados;

use Session;

/**
 * Direito "plugin_chamados" (Perfis → Central de Chamados):
 *   READ: usa o painel e a ficha do chamado (o que cada um vê e pode fazer nos chamados segue os direitos nativos do GLPI);
 *   CONFIGURE (1024): configuração (substituir a lista e o formulário nativos).
 */
class Access extends Base
{
    public const CONFIGURE = 1024;

    public static function getTypeName($nb = 0)
    {
        return 'Central de Chamados';
    }

    public static function getTable($classname = null)
    {
        return 'glpi_tickets';
    }

    public static function getIcon()
    {
        return 'ti ti-layout-dashboard';
    }

    public static function getMenuName()
    {
        return 'Central de Chamados';
    }

    public static function getMenuContent()
    {
        if (!self::canUse()) {
            return false;
        }
        return [
            'title' => 'Central de Chamados',
            'page'  => '/plugins/chamados/front/painel.php',
            'icon'  => 'ti ti-layout-dashboard',
        ];
    }

    public static function logged(): bool
    {
        return (int) Session::getLoginUserID() > 0;
    }

    public static function isHelpdesk(): bool
    {
        return Session::getCurrentInterface() === 'helpdesk';
    }

    /** Pode usar a Central: interface padrão, direito do plugin e alguma leitura de chamados no GLPI. */
    public static function canUse(): bool
    {
        return self::logged() && !self::isHelpdesk() && (bool) Session::haveRight(self::$rightname, READ)
            && Session::haveRightsOr('ticket', [\Ticket::READALL, \Ticket::READMY, \Ticket::READGROUP, \Ticket::READASSIGN, \Ticket::OWN]);
    }

    public static function canConfigure(): bool
    {
        return self::logged() && !self::isHelpdesk() && (bool) Session::haveRight(self::$rightname, self::CONFIGURE);
    }

    public static function require(bool $cond): void
    {
        if (!$cond) {
            throw new \Glpi\Exception\Http\AccessDeniedHttpException();
        }
    }
}
