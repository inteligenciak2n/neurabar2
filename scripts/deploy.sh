#!/usr/bin/env bash
#
# Deploy do NeuraBar para EC2 Ubuntu via rsync (stack nativa; só o Soketi
# permanece em Docker). Ver deploy.md (runbook completo).
#
# Fluxo:
#   1. build local do frontend (Vite, carrega .env.production, Node v22.15.0)
#      — a EC2 não precisa de Node;
#   2. rsync do código (sem node_modules/vendor/storage/.env/tests e sem a
#      landing page, que tem script próprio: deploy-lp.sh) para
#      /var/www/neurabar/releases/<timestamp>;
#   3. na EC2: composer install --no-dev, links shared (.env/storage/
#      resources/translations), storage:link/assets:link,
#      db:migrate-all (saas + bancos operacionais), caches de
#      config/rotas/eventos, restart dos workers e reload do PHP-FPM;
#   4. o symlink `current` só é trocado no final, em caso de sucesso;
#   5. limpeza das releases antigas (mantém a atual + KEEP_RELEASES-1).
#
# O Soketi não é tocado por este script: ele roda em Docker
# (compose.soketi.yaml) e é atualizado manualmente na release ativa
# (ver seção "Soketi em Docker" do deploy.md).
#
# Uso:
#   ./deploy.sh                  # deploy completo (build local + rsync)
#   ./deploy.sh --skip-front     # pula o build local do frontend
#   ./deploy.sh --rollback       # volta para a release imediatamente anterior
#
set -euo pipefail

# ---------------- configuração ----------------
SSH_USER="${SSH_USER:-neurabar}"
SSH_HOST="${SSH_HOST:-neurabar-deploy}"
SSH_PORT="${SSH_PORT:-22}"
REMOTE_BASE="${REMOTE_BASE:-/var/www/neurabar}"
KEEP_RELEASES="${KEEP_RELEASES:-3}"
DEPLOY_BRANCH="${DEPLOY_BRANCH:-main}"
PHP_BIN="${PHP_BIN:-php8.5}"
COMPOSER_BIN="${COMPOSER_BIN:-/usr/local/bin/composer}"
FPM_SERVICE="${FPM_SERVICE:-php8.5-fpm}"
NODE_VERSION="${NODE_VERSION:-v22.15.0}"

# Health check após o deploy. Vazio = não verifica (útil no primeiro deploy,
# antes de DNS/TLS apontarem para a EC2).
HEALTHCHECK_URL="${HEALTHCHECK_URL:-https://app.neurabar.com/up}"

if ! [[ "${KEEP_RELEASES}" =~ ^[1-9][0-9]*$ ]]; then
    echo "KEEP_RELEASES inválido: '${KEEP_RELEASES}' (inteiro >= 1)." >&2
    exit 1
fi

# raiz do repositório: scripts/ -> ../
REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
APP_DIR="${APP_DIR:-${REPO_ROOT}}"

MODO="${1:-}"

case "${MODO}" in
    "" | "--skip-front" | "--rollback") ;;
    *)
        echo "Uso: $0 [--skip-front|--rollback]" >&2
        exit 1
        ;;
esac

SSH_OPTS=(-p "${SSH_PORT}" -o ConnectTimeout=15 -o ServerAliveInterval=30)
REMOTO=("${SSH_USER}@${SSH_HOST}")

# ---------------- rollback ----------------
# O rollback atua apenas no servidor: troca o symlink `current` para a release
# imediatamente anterior, limpa os caches (inclusive views compiladas, que
# ficam no storage compartilhado), reinicia os workers e recarrega o PHP-FPM.
if [[ "${MODO}" == "--rollback" ]]; then
    ssh "${SSH_OPTS[@]}" "${REMOTO[@]}" bash -s <<REMOTE
set -euo pipefail
cd "${REMOTE_BASE}/releases"
ANTERIOR="\$(ls -1t | sed -n 2p)"
if [[ -z "\${ANTERIOR}" ]]; then
    echo "Não há release anterior para voltar." >&2
    exit 1
fi
ln -sfn "${REMOTE_BASE}/releases/\${ANTERIOR}" "${REMOTE_BASE}/current"
"${PHP_BIN}" "${REMOTE_BASE}/current/artisan" optimize:clear
"${PHP_BIN}" "${REMOTE_BASE}/current/artisan" queue:restart
sudo -n systemctl reload "${FPM_SERVICE}"
echo "rollback para: \${ANTERIOR}"
REMOTE
    exit 0
fi

# ---------------- validação da branch ----------------
# Deploy só sai da branch principal; o rollback atua apenas no servidor.
verificar_branch() {
    local atual
    atual="$(git -C "${REPO_ROOT}" branch --show-current)"
    if [[ "${atual}" != "${DEPLOY_BRANCH}" ]]; then
        echo "Deploy abortado: branch atual '${atual:-<detached HEAD>}' != '${DEPLOY_BRANCH}'." >&2
        exit 1
    fi
}

verificar_branch

# ---------------- validações local/remota ----------------
if [[ ! -f "${APP_DIR}/artisan" ]]; then
    echo "artisan não encontrado em ${APP_DIR}; confira APP_DIR." >&2
    exit 1
fi

echo "==> validando ambiente remoto em ${REMOTO[*]}"
if ! ssh "${SSH_OPTS[@]}" "${REMOTO[@]}" \
    "test -d '${REMOTE_BASE}/shared' \
        && test -f '${REMOTE_BASE}/shared/.env' \
        && command -v '${PHP_BIN}' >/dev/null \
        && test -x '${COMPOSER_BIN}'"; then
    cat >&2 <<EOF
Erro: ambiente remoto incompleto. Confirme no servidor:
  - ${REMOTE_BASE}/shared/.env existe (seção ".env" do deploy.md);
  - ${PHP_BIN} e ${COMPOSER_BIN} instalados.
EOF
    exit 1
fi

# `sudo -n -l` lista as regras sem prompt quando o sudoers é NOPASSWD;
# um `sudo -n true` falharia aqui porque o sudoers permite apenas o reload.
if ! ssh "${SSH_OPTS[@]}" "${REMOTO[@]}" 'sudo -n -l >/dev/null 2>&1'; then
    cat >&2 <<'EOF'
Erro: o usuário remoto precisa de sudo sem prompt para recarregar o
PHP-FPM. Configure o sudoers (seção "Usuário de deploy" do deploy.md).
EOF
    exit 1
fi

# ---------------- build do frontend (local) ----------------
# O Vite roda em modo production e carrega .env.production automaticamente
# (vite.config.js usa loadEnv com prefixo vazio). Garanta que o arquivo
# exista localmente com os valores de produção (VITE_PUSHER_* etc.).
if [[ "${MODO}" == "--skip-front" ]]; then
    echo "==> pulando build do frontend (usa public/build existente)"
else
    if [[ "$(node --version)" != "${NODE_VERSION}" ]]; then
        echo "Erro: o build do frontend exige Node ${NODE_VERSION}; instalado: $(node --version)." >&2
        echo "Use o nvm (ver .nvmrc na raiz do repositório):" >&2
        echo "  nvm install ${NODE_VERSION#v} && nvm use" >&2
        exit 1
    fi
    echo "==> build do frontend (local; Node $(node --version), Vite usa .env.production)"
    (
        cd "${APP_DIR}"
        npm ci --ignore-scripts && npm run build
    )
fi

RELEASE="$(date -u +%Y%m%dT%H%M%SZ)"
REMOTE_RELEASE="${REMOTE_BASE}/releases/${RELEASE}"

# ---------------- rsync ----------------
echo "==> rsync para ${REMOTO[*]}:${REMOTE_RELEASE}/"
ssh "${SSH_OPTS[@]}" "${REMOTO[@]}" "mkdir -p '${REMOTE_RELEASE}'"

rsync -az --delete \
    --exclude='.git' \
    --exclude='.github' \
    --exclude='node_modules' \
    --exclude='vendor' \
    --exclude='storage' \
    --exclude='.env' \
    --exclude='.env.*' \
    --exclude='temp.env' \
    --exclude='enviroment' \
    --exclude='tests' \
    --exclude='bootstrap/cache' \
    --exclude='compose.yaml' \
    --exclude='compose.prod.yaml' \
    --exclude='Dockerfile.frontend' \
    --exclude='Dockerfile.prod' \
    --exclude='docker' \
    --exclude='sail' \
    --exclude='docs' \
    --exclude='scripts' \
    --exclude='landingpage' \
    --exclude='.vscode' \
    --exclude='.idea' \
    --exclude='.phpunit.result.cache' \
    --exclude='phpunit.xml' \
    --exclude='.dockerignore' \
    --exclude='.claude' \
    --exclude='.agents' \
    --exclude='.mcp.json' \
    --exclude='public/hot' \
    --exclude='public/storage' \
    -e "ssh ${SSH_OPTS[*]}" \
    "${APP_DIR}/" "${REMOTO[*]}:${REMOTE_RELEASE}/"

# ---------------- passos remotos ----------------
echo "==> composer install + migrate + ativação"
ssh "${SSH_OPTS[@]}" "${REMOTO[@]}" bash -s <<REMOTE
set -euo pipefail
cd "${REMOTE_RELEASE}"

# 1. links compartilhados ANTES do Composer: o package:discover do
#    post-autoload-dump boota a aplicação, e os providers leem a config —
#    sem o .env, o guard do gateway de pagamento (AppServiceProvider)
#    aborta o install.
echo "==> [remoto] links de shared/"
ln -sfn "${REMOTE_BASE}/shared/.env" .env
rm -rf storage
ln -sfn "${REMOTE_BASE}/shared/storage" storage

# Traduções são dados mutáveis em produção (a aplicação edita esses JSONs em
# runtime), por isso vivem em shared/. O primeiro deploy semeia com o conteúdo
# versionado; deploys seguintes não sobrescrevem o que a aplicação editou.
if [ ! -e "${REMOTE_BASE}/shared/translations" ] || \
   [ -z "\$(ls -A '${REMOTE_BASE}/shared/translations' 2>/dev/null)" ]; then
    mkdir -p "${REMOTE_BASE}/shared/translations"
    cp -a resources/translations/. "${REMOTE_BASE}/shared/translations/"
fi
rm -rf resources/translations
ln -sfn "${REMOTE_BASE}/shared/translations" resources/translations

# 2. dependências PHP (sem dev). O package:discover do Composer
#    (post-autoload-dump) também exige bootstrap/cache presente e gravável.
echo "==> [remoto] composer install"
mkdir -p bootstrap/cache
"${PHP_BIN}" "${COMPOSER_BIN}" install \
    --no-dev --optimize-autoloader --no-interaction --prefer-dist

# 3. código legível pelo PHP-FPM (grupo www-data) e cache gravável
echo "==> [remoto] permissões"
chgrp -R www-data .
find . -type d -exec chmod 750 {} +
find . -type f -exec chmod 640 {} +
chmod 750 artisan
mkdir -p bootstrap/cache
chmod -R ug+rwX,g+s bootstrap/cache

# 4. links públicos. O link do assets:link aponta para a release (caminho
#    absoluto) e vive no storage compartilhado: refazer a cada deploy.
echo "==> [remoto] storage:link + assets:link"
"${PHP_BIN}" artisan storage:link --force
rm -f storage/app/public/assets
"${PHP_BIN}" artisan assets:link

# 5. migrations (banco central saas + bancos operacionais)
echo "==> [remoto] db:migrate-all --force"
"${PHP_BIN}" artisan db:migrate-all --force

# 6. caches otimizados. Views ficam de fora de propósito: são compiladas sob
#    demanda, para nunca vazar views de uma release na outra via storage
#    compartilhado.
echo "==> [remoto] optimize --except=views"
"${PHP_BIN}" artisan optimize --except=views

# 7. ativação atômica
echo "==> [remoto] ativação do symlink current"
ln -sfn "${REMOTE_RELEASE}" "${REMOTE_BASE}/current"

# 8. processos: os workers do Supervisor respawnam no código novo; o reload
#    do PHP-FPM limpa o opcache (validate_timestamps=0).
echo "==> [remoto] queue:restart + reload do PHP-FPM"
"${PHP_BIN}" artisan queue:restart
sudo -n systemctl reload "${FPM_SERVICE}"

# 9. limpeza de releases antigas: mantém a atual (alvo de current) e as
#    KEEP_RELEASES-1 mais recentes das demais. Nomes são timestamps UTC.
echo "==> [remoto] limpeza de releases antigas"
cd "${REMOTE_BASE}/releases"
ATUAL="\$(basename "\$(readlink -f "${REMOTE_BASE}/current")")"
{ ls -1 | sort -r | grep -vxF "\${ATUAL}" || true; } | tail -n +${KEEP_RELEASES} | xargs -r rm -rf

echo "deploy concluído: ${REMOTE_BASE}/current -> releases/${RELEASE}"
REMOTE

# ---------------- health check ----------------
if [[ -n "${HEALTHCHECK_URL}" ]]; then
    echo "==> health check em ${HEALTHCHECK_URL}"
    if ! curl -fsS --retry 5 --retry-delay 2 "${HEALTHCHECK_URL}" >/dev/null; then
        cat >&2 <<EOF
Erro: o deploy terminou, mas o health check falhou (${HEALTHCHECK_URL}).
Para voltar para a release anterior: $0 --rollback
EOF
        exit 1
    fi
fi

echo "==> pronto: ${HEALTHCHECK_URL:-veja a aplicação no navegador}"
