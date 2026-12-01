<?php

namespace GlpiPlugin\Chamados;

use Session;

/** Endereços e cabeçalho/rodapé das telas do plugin. */
class Menu
{
    public static function url(string $path): string
    {
        global $CFG_GLPI;
        return $CFG_GLPI['root_doc'] . '/plugins/chamados' . $path;
    }

    public static function ticketUrl(int $id, string $anchor = ''): string
    {
        return self::url('/front/ficha.php?id=' . $id) . $anchor;
    }

    /** Formulário nativo do GLPI (sem passar pela Central). */
    public static function nativeUrl(int $id): string
    {
        global $CFG_GLPI;
        return $CFG_GLPI['root_doc'] . '/front/ticket.form.php?id=' . $id . '&nativo=1';
    }

    public static function nativeListUrl(): string
    {
        global $CFG_GLPI;
        return $CFG_GLPI['root_doc'] . '/front/ticket.php?nativo=1';
    }

    public static function header(string $title): void
    {
        \Html::header($title, '', 'helpdesk', strtolower(Access::class));
        $css = dirname(__DIR__) . '/public/css/chamados.css';
        echo "<link rel='stylesheet' href='" . Ui::e(self::url('/css/chamados.css') . '?v=' . PLUGIN_CHAMADOS_VERSION . '-' . @filemtime($css)) . "'>";
        echo self::script('drawer.js') . self::script('chamados.js');
    }

    public static function script(string $file): string
    {
        $f = dirname(__DIR__) . '/public/js/' . $file;
        return \Html::script(self::url('/js/' . $file), ['version' => PLUGIN_CHAMADOS_VERSION . '-' . (is_file($f) ? filemtime($f) : 0)], false);
    }

    public static function footer(): void
    {
        echo Drawer::flush();
        \Html::footer();
    }

    public static function csrf(): string
    {
        return \Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken()]);
    }

    /** Formulário POST de uma ação enviado a front/action.php ($confirm vira data-confirm, sem JS inline por causa da CSP). */
    public static function actionForm(string $do, array $hidden, string $buttonHtml, string $class = 'd-inline', string $confirm = ''): string
    {
        $h = '';
        foreach ($hidden as $k => $v) {
            $h .= "<input type='hidden' name='" . Ui::e($k) . "' value='" . Ui::e($v) . "'>";
        }
        return "<form method='post' action='" . Ui::e(self::url('/front/action.php')) . "' class='$class'" . ($confirm !== '' ? " data-confirm='" . Ui::e($confirm) . "'" : '') . '>'
            . self::csrf() . "<input type='hidden' name='do' value='" . Ui::e($do) . "'>$h$buttonHtml</form>";
    }

    public static function guard(bool $cond = true): void
    {
        Session::checkLoginUser();
        Access::require($cond);
    }
}
