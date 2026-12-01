<?php
/**
 * Inicialização para scripts de linha de comando (testes e dados de demonstração): sobe o GLPI e abre uma sessão
 * do usuário "glpi" (Super-Admin) com o direito do plugin carregado.
 */
$root = getenv('GLPI_ROOT') ?: '/var/www/glpi';
chdir($root);
require $root . '/vendor/autoload.php';
$kernel = new Glpi\Kernel\Kernel('production');
$kernel->boot();
define('CHAMADOS_CLI', true);
global $DB, $CFG_GLPI;

$user = new User();
$user->getFromDBbyName('glpi');
$auth = new Auth();
$auth->auth_succeded = true;
$auth->user = $user;
Session::init($auth);
$_SESSION['glpi_currenttime'] = date('Y-m-d H:i:s');
Session::changeActiveEntities(0, true);
$_SESSION['glpiactiveprofile'][GlpiPlugin\Chamados\Access::$rightname] = (int) (ProfileRight::getProfileRights($_SESSION['glpiactiveprofile']['id'], [GlpiPlugin\Chamados\Access::$rightname])[GlpiPlugin\Chamados\Access::$rightname] ?? 0);
$uid = 'ch-cli-' . bin2hex(random_bytes(6));
$_SESSION['login_session_uid'] = $uid;
$_SESSION['valid_id'] = session_id();
if ($DB->tableExists('glpi_users_sessions')) {
    $DB->insert('glpi_users_sessions', ['users_id' => (int) $user->getID(), 'login_session_uid' => $uid, 'session_file' => 'sess_ch_cli', 'ip_address' => '127.0.0.1', 'user_agent' => 'chamados-cli',
        'auth_type' => 1, 'created_at' => date('Y-m-d H:i:s'), 'last_activity_at' => date('Y-m-d H:i:s')]);
    register_shutdown_function(fn () => $DB->delete('glpi_users_sessions', ['login_session_uid' => $uid]));
}
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/plugins/chamados/front/x.php';
