#!/usr/bin/env bash
# Envia o plugin ao GLPI do laboratório e instala/atualiza.
#   tools/deploy-lab.sh                      → GLPI 12 do lab (/var/www/glpi)
#   GLPI_DIR=/var/www/glpi11test tools/deploy-lab.sh   → GLPI 11 de teste
#   tools/deploy-lab.sh outro@host           → outro servidor
set -euo pipefail
HOST="${1:-evandro@192.168.0.45}"
DIR="${GLPI_DIR:-/var/www/glpi}"
HERE="$(cd "$(dirname "$0")/.." && pwd)"
cd "$HERE"
COPYFILE_DISABLE=1 tar --exclude='.DS_Store' --exclude='docs' -czf - . | ssh "$HOST" "sudo rm -rf $DIR/plugins/chamados.new && sudo mkdir -p $DIR/plugins/chamados.new && sudo tar -xzmf - -C $DIR/plugins/chamados.new && sudo rm -rf $DIR/plugins/chamados && sudo mv $DIR/plugins/chamados.new $DIR/plugins/chamados && sudo chown -R www-data:www-data $DIR/plugins/chamados"
ssh "$HOST" "cd $DIR && for f in \$(find plugins/chamados -name '*.php'); do php -l \"\$f\" >/dev/null || echo \"ERRO em \$f\"; done; sudo -u www-data php bin/console plugin:install chamados --username=glpi -n 2>&1 | tail -3; sudo -u www-data php bin/console plugin:activate chamados 2>&1 | tail -2"
