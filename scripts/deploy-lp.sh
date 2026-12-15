#!/usr/bin/env bash
#
# Deploy da landing page estática (landingpage/) para a EC2 via rsync +
# releases/symlink. Sem build, sem Composer e sem migration — a ativação é
# apenas a troca do symlink `current`. Ver deploy.md (runbook completo).
#
# Uso:
#   ./deploy-lp.sh            # publica uma release nova
#   ./deploy-lp.sh --rollback # volta para a release imediatamente anterior
#
set -euo pipefail

# ---------------- configuração ----------------
SSH_USER="${SSH_USER:-neurabar}"
SSH_HOST="${SSH_HOST:-neurabar}"
SSH_PORT="${SSH_PORT:-22}"
REMOTE_BASE_LP="${REMOTE_BASE_LP:-/var/www/neurabar-lp}"
KEEP_RELEASES="${KEEP_RELEASES:-3}"
DEPLOY_BRANCH="${DEPLOY_BRANCH:-main}"

if ! [[ "${KEEP_RELEASES}" =~ ^[1-9][0-9]*$ ]]; then
    echo "KEEP_RELEASES inválido: '${KEEP_RELEASES}' (inteiro >= 1)." >&2
    exit 1
fi

# raiz do repositório: scripts/ -> ../
REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
LP_DIR="${LP_DIR:-${REPO_ROOT}/landingpage}"

MODO="${1:-}"

case "${MODO}" in
    "" | "--rollback") ;;
    *)
        echo "Uso: $0 [--rollback]" >&2
        exit 1
        ;;
esac

SSH_OPTS=(-p "${SSH_PORT}" -o ConnectTimeout=15 -o ServerAliveInterval=30)
REMOTO=("${SSH_USER}@${SSH_HOST}")

# ---------------- rollback ----------------
# O rollback atua apenas no servidor: troca o symlink `current` para a release
# imediatamente anterior. Não há passo de PHP-FPM nem cache para a LP.
if [[ "${MODO}" == "--rollback" ]]; then
    ssh "${SSH_OPTS[@]}" "${REMOTO[@]}" bash -s <<REMOTE
set -euo pipefail
cd "${REMOTE_BASE_LP}/releases"
ANTERIOR="\$(ls -1t | sed -n 2p)"
if [[ -z "\${ANTERIOR}" ]]; then
    echo "Não há release anterior para voltar." >&2
    exit 1
fi
ln -sfn "${REMOTE_BASE_LP}/releases/\${ANTERIOR}" "${REMOTE_BASE_LP}/current"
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

# ---------------- validação local ----------------
if [[ ! -f "${LP_DIR}/index.html" ]]; then
    echo "index.html não encontrado em ${LP_DIR}; confira LP_DIR." >&2
    exit 1
fi

# ---------------- rsync ----------------
RELEASE="$(date -u +%Y%m%dT%H%M%SZ)"
REMOTE_RELEASE="${REMOTE_BASE_LP}/releases/${RELEASE}"

echo "==> rsync da landing page para ${REMOTO[*]}:${REMOTE_RELEASE}/"
ssh "${SSH_OPTS[@]}" "${REMOTO[@]}" "mkdir -p '${REMOTE_RELEASE}'"

rsync -az --delete \
    --exclude='.git' \
    --exclude='.github' \
    -e "ssh ${SSH_OPTS[*]}" \
    "${LP_DIR}/" "${REMOTO[*]}:${REMOTE_RELEASE}/"

# ---------------- ativação e limpeza ----------------
ssh "${SSH_OPTS[@]}" "${REMOTO[@]}" bash -s <<REMOTE
set -euo pipefail

# conteúdo estático público: leitura para qualquer um (o Nginx roda como
# www-data e precisa enxergar os arquivos); escrita só do owner
chmod -R u+rwX,go+rX "${REMOTE_RELEASE}"

# o symlink é a única ativação: só troca no final, em caso de sucesso
ln -sfn "${REMOTE_RELEASE}" "${REMOTE_BASE_LP}/current"

cd "${REMOTE_BASE_LP}/releases"
ATUAL="\$(basename "\$(readlink -f "${REMOTE_BASE_LP}/current")")"
{ ls -1 | sort -r | grep -vxF "\${ATUAL}" || true; } | tail -n +${KEEP_RELEASES} | xargs -r rm -rf

echo "deploy concluído: ${REMOTE_BASE_LP}/current -> releases/${RELEASE}"
REMOTE

echo "==> pronto: https://neurabar.com"
