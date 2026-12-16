# Runbook — Implantação em EC2 (Ubuntu 26.04, stack nativa + Soketi em Docker)

> Implantação do NeuraBar em uma EC2 AWS com Ubuntu 26.04 LTS rodando a stack
> **nativamente** (sem Docker para a aplicação): PHP-FPM 8.5 + Nginx +
> PostgreSQL + Redis + Supervisor. A única exceção é o **Soketi** (WebSocket),
> que permanece em container pela facilidade de instalação e execução. O
> frontend (Vite) é compilado **na máquina local** (Node v22.15.0) e o deploy
> envia apenas o necessário via **rsync**, no modelo releases + symlink
> `current` com rollback.

## 0. Visão geral

| Componente | Onde roda | Observação |
|---|---|---|
| Aplicação Laravel 12 (PHP 8.5) | EC2 — PHP-FPM + Nginx | código em `/var/www/neurabar/current` (symlink de release) |
| SPA (Vue/Inertia) | build local → `public/build` via rsync | a EC2 **não precisa de Node**; build exige Node v22.15.0 local |
| Aplicação | `app.neurabar.com` | SPA + API na mesma origem; `/up` é o health check |
| Landing page | `neurabar.com` e `www.neurabar.com` | estática, em `/var/www/neurabar-lp/current` (releases próprias) |
| WebSocket (Soketi) | container Docker, `127.0.0.1:6001` | publicado como WSS pelo Nginx em `/app/*` e `/apps/*` |
| PostgreSQL | EC2, `127.0.0.1:5432` | 3 bancos: `laravel_saas` + `operation_default_1` + `operation_default_2`; role `neurabar` com `CREATEDB` |
| Redis | EC2, `127.0.0.1:6379` | filas, cache e sessão (com senha) |
| Filas | Supervisor (`neurabar-worker`, 2 processos) | `queue:work redis --queue=default,broadcasts,payments` |
| Agendador | cron do usuário `neurabar` | `schedule:run` a cada minuto |
| TLS | Let's Encrypt via certbot + Nginx | um certificado SAN: `neurabar.com`, `www` e `app` |
| Arquivos mutáveis | `/var/www/neurabar/shared/` | `.env`, `storage` e `resources/translations` (JSONs editados em runtime) |

Pré-requisitos locais (máquina de deploy): `rsync`, `ssh`, `curl` e Node
**v22.15.0** (o repositório traz `.nvmrc`; com `nvm`, rode `nvm use`).

---

## 1. Recursos AWS

1. **EC2** x86_64 (recomendado: `t3.large`, 2 vCPU/8 GB; `t3.medium` serve para
   beta) — PHP-FPM, Postgres, Redis, 2 workers de fila e o container do Soketi.
   Disco EBS `gp3` 30 GB. Ubuntu **26.04 LTS**.
2. **Elastic IP** associado à instância (IP estável para DNS e firewall).
3. **Security Group**: entrada `22` (somente o seu IP), `80`/`443` (0.0.0.0).
   **Não** abrir 5432, 6379 nem 6001 — todos escutam só em `127.0.0.1`.
4. **DNS**: três registros A apontando para o Elastic IP:
   - `neurabar.com`
   - `www.neurabar.com` (CNAME para `neurabar.com` também serve)
   - `app.neurabar.com`
5. **E-mail**: um SMTP real (reset de senha, notificações) — credenciais no
   `.env`.
6. **Asaas**: gateway de pagamento das assinaturas — credenciais no `.env`.
7. (Opcional) **AWS**: credenciais usadas pelo serviço de tradução da aplicação
   (`AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`), se for usado em produção.

---

## 2. Base do SO

```bash
# dentro da EC2
sudo apt update && sudo apt upgrade -y
sudo timedatectl set-timezone America/Sao_Paulo
sudo hostnamectl set-hostname neurabar-prod

# swap de 2 GB (folga para o composer install em instâncias menores)
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile
sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab

# firewall: só 22, 80 e 443
sudo ufw allow OpenSSH
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw enable
sudo ufw status verbose
```

Confirme a arquitetura antes de prosseguir (o Soketi exige x86_64):

```bash
test "$(dpkg --print-architecture)" = amd64 \
    || { echo 'ERRO: esta stack exige EC2 x86_64/amd64'; exit 1; }
uname -m   # deve imprimir x86_64
```

---

## 3. Stack do SO (PHP 8.5, Composer, Nginx, Postgres, Redis, Supervisor, Docker)

O Ubuntu 26.04 já fornece **PHP 8.5 no repositório oficial** — não é
necessário PPA. A aplicação declara compatibilidade com PHP `^8.2`, e o 8.5
está dentro dessa faixa. O servidor **não precisa de Node.js** (o build do
Vite é local).

```bash
sudo apt update
sudo DEBIAN_FRONTEND=noninteractive apt upgrade -y
sudo apt install -y \
    ca-certificates curl git unzip rsync \
    nginx postgresql redis-server supervisor \
    docker.io docker-compose-v2 \
    certbot python3-certbot-nginx \
    php8.5-fpm php8.5-cli php8.5-common php8.5-pgsql \
    php8.5-mbstring php8.5-xml php8.5-curl php8.5-zip \
    php8.5-bcmath php8.5-gd php8.5-intl php8.5-redis

php8.5 -m | grep -E 'pdo_pgsql|redis|gd|bcmath|intl|zip|mbstring|opcache'
```

> No Ubuntu 26.04 **não existe** o pacote `php8.5-opcache`: o OPcache é
> embutido no PHP 8.5 do Ubuntu (basta confirmar que `opcache` aparece no
> `php8.5 -m`). Também não use `ppa:ondrej/php` — o PPA publica pacotes apenas
> para 22.04/24.04.

Instale o Composer validando o instalador:

```bash
cd /tmp
EXPECTED_CHECKSUM="$(curl -fsSL https://composer.github.io/installer.sig)"
curl -fsSL https://getcomposer.org/installer -o composer-setup.php
ACTUAL_CHECKSUM="$(php8.5 -r "echo hash_file('sha384', 'composer-setup.php');")"
test "$EXPECTED_CHECKSUM" = "$ACTUAL_CHECKSUM"
sudo php8.5 composer-setup.php --install-dir=/usr/local/bin --filename=composer
rm composer-setup.php
composer --version
```

```bash
sudo systemctl enable --now php8.5-fpm postgresql redis-server supervisor nginx docker
sudo systemctl --no-pager --full status php8.5-fpm postgresql redis-server supervisor nginx docker
```

### Ajustes do PHP-FPM

Mantenha o pool PHP como `www-data` — o código das releases pertence ao grupo
`www-data` justamente para o pool ler os arquivos. Crie
`/etc/php/8.5/fpm/conf.d/99-neurabar.ini`:

```ini
expose_php = Off
memory_limit = 256M
upload_max_filesize = 20M
post_max_size = 24M
max_execution_time = 60
date.timezone = America/Sao_Paulo

opcache.enable = 1
opcache.memory_consumption = 256
opcache.interned_strings_buffer = 16
opcache.max_accelerated_files = 20000
opcache.validate_timestamps = 0
opcache.revalidate_freq = 0
```

```bash
sudo php-fpm8.5 -t
sudo systemctl restart php8.5-fpm
sudo systemctl --no-pager --full status php8.5-fpm
```

Com `opcache.validate_timestamps=0`, o PHP-FPM precisa ser recarregado após
cada deploy — o `scripts/deploy.sh` faz isso automaticamente. Como cada release
tem caminho próprio, o opcache não serve código velho de uma release na nova.

O teste de configuração precisa de `sudo`: a config global abre
`/var/log/php8.5-fpm.log` (`root:root`, modo `0600`), e `php-fpm8.5 -t` como
usuário comum retorna `Permission denied` mesmo com a config correta. Para
diagnosticar falhas:

```bash
sudo php-fpm8.5 -tt
sudo journalctl -u php8.5-fpm --since '10 minutes ago' --no-pager
```

---

## 4. PostgreSQL

A aplicação usa três databases iniciais e provisiona novos databases para
tenants dedicados. A role `neurabar` precisa de `CREATEDB`; ela não precisa de
`SUPERUSER`, `CREATEROLE` ou `REPLICATION`:

```bash
sudo -u postgres psql
```

Substitua a senha e execute:

```sql
CREATE ROLE neurabar LOGIN CREATEDB PASSWORD 'SUBSTITUA_POR_UMA_SENHA_DB_FORTE';
CREATE DATABASE laravel_saas OWNER neurabar ENCODING 'UTF8';
CREATE DATABASE operation_default_1 OWNER neurabar ENCODING 'UTF8';
CREATE DATABASE operation_default_2 OWNER neurabar ENCODING 'UTF8';
\q
```

Se a role já existir, conceda a capacidade sem recriá-la:

```bash
sudo -u postgres psql -c 'ALTER ROLE neurabar WITH CREATEDB;'
```

Confirme que o serviço não está público e teste o login:

```bash
sudo -u postgres psql -tAc "SHOW listen_addresses;"
sudo ss -lntp | grep ':5432'
psql -h 127.0.0.1 -U neurabar -d laravel_saas -c 'select current_database();'
sudo -u postgres psql -tAc \
    "SELECT rolname, rolcreatedb, rolsuper, rolcreaterole FROM pg_roles WHERE rolname = 'neurabar';"
```

O listener deve estar limitado a `localhost`/`127.0.0.1`; o resultado da role é
`neurabar | t | f | f`.

> `CREATEDB` aumenta o impacto de um eventual vazamento das credenciais da
> aplicação. Mantenha o PostgreSQL restrito ao loopback, use uma senha exclusiva
> e monitore a criação de databases. Não conceda `SUPERUSER` como atalho.

---

## 5. Redis

Edite `/etc/redis/redis.conf` e garanta estas diretivas:

```conf
bind 127.0.0.1 ::1
protected-mode yes
port 6379
requirepass SUBSTITUA_POR_UMA_SENHA_REDIS_FORTE
appendonly yes
appendfsync everysec
```

```bash
sudo systemctl restart redis-server
redis-cli -h 127.0.0.1 -a 'SUBSTITUA_POR_UMA_SENHA_REDIS_FORTE' ping
sudo ss -lntp | grep ':6379'
```

O comando deve retornar `PONG`, com listener apenas no loopback.

---

## 6. Usuário de deploy e diretórios

Crie um usuário dedicado para o deploy. O diretório home é o próprio
`/var/www/neurabar`, de onde saem `releases/`, `shared/` e o symlink `current`:

```bash
sudo useradd --system \
    --home /var/www/neurabar \
    --shell /bin/bash \
    --create-home \
    neurabar
sudo usermod -aG www-data neurabar

sudo mkdir -p /var/www/neurabar/{releases,shared}
sudo mkdir -p /var/www/neurabar/shared/storage/framework/{cache/data,sessions,views}
sudo mkdir -p /var/www/neurabar/shared/storage/{logs,app/private,app/public}
sudo mkdir -p /var/www/neurabar/shared/translations

# O PHP-FPM (www-data) precisa ATRAVESSAR o home para servir
# current/public/index.php: grupo www-data no home, sem direito de listar (710)
sudo chown neurabar:www-data /var/www/neurabar
sudo chmod 710 /var/www/neurabar

sudo chown -R neurabar:neurabar /var/www/neurabar/releases
sudo chown -R neurabar:www-data /var/www/neurabar/shared
sudo chmod -R ug+rwX,g+s /var/www/neurabar/shared

# base da landing page (deploy próprio, seção 10)
sudo install -d -m 755 -o neurabar -g neurabar /var/www/neurabar-lp
```

O que fica em `shared/` e por quê:

- `shared/.env`: configuração única, sobrevive a todos os deploys (seção 7);
- `shared/storage`: uploads, logs, sessões, cache e views compiladas;
- `shared/translations`: os JSONs de tradução são **dados mutáveis** — o
  serviço de tradução da aplicação os edita em runtime, então não podem viver
  dentro de uma release (que é descartada na limpeza).

O grupo `www-data` com escrita (`g+rwX`) e o bit setgid (`g+s`) fazem o PHP-FPM
(pool `www-data`) e os workers (usuário `neurabar`, membro do grupo) escreverem
nos mesmos arquivos sem depender de ACLs.

Acesso SSH: copie sua chave pública para o usuário de deploy.

```bash
sudo install -d -o neurabar -g neurabar -m 700 /var/www/neurabar/.ssh
sudo tee -a /var/www/neurabar/.ssh/authorized_keys \
    >/dev/null <<< 'ssh-ed25519 AAAA...'
sudo chown neurabar:neurabar /var/www/neurabar/.ssh/authorized_keys
sudo chmod 600 /var/www/neurabar/.ssh/authorized_keys
```

Na sua máquina, crie a entrada `~/.ssh/config`:

```text
Host neurabar
    HostName <IP-ou-DNS-da-EC2>
    User neurabar
    Port 22
    IdentityFile ~/.ssh/id_ed25519
```

Os comandos das seções seguintes assumem o usuário `neurabar`. Duas formas de
executá-los no servidor:

- **SSH como `neurabar`** (recomendado): `ssh neurabar` e os `cd`/`php8.5
  artisan` funcionam normalmente;
- **a partir do usuário admin** (`ubuntu`): `sudo -u neurabar -s` (abre um
  shell como `neurabar`) ou um comando avulso com
  `sudo -u neurabar bash -c 'cd /var/www/neurabar/current && ...'`.
  `sudo cd` **não existe** (`cd` é builtin do shell), e o home
  `/var/www/neurabar` é `710` — o admin não o atravessa sem `sudo -u`.

Sudo mínimo: o deploy só precisa recarregar o PHP-FPM. Crie
`/etc/sudoers.d/neurabar-deploy`:

```bash
echo 'neurabar ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.5-fpm' \
    | sudo tee /etc/sudoers.d/neurabar-deploy
sudo chmod 440 /etc/sudoers.d/neurabar-deploy
sudo visudo -c
```

Não conceda Docker ao usuário de deploy: `docker compose` equivale a root, e o
deploy não precisa dele (o Soketi é operado manualmente, seção 9).

---

## 7. `.env` de produção

Crie **uma vez** em `/var/www/neurabar/shared/.env`. Gere os segredos antes do
primeiro deploy. A chave Laravel precisa existir já no `.env` — gere no formato
`base64:`:

```bash
php8.5 -r 'echo "base64:", base64_encode(random_bytes(32)), PHP_EOL;'   # APP_KEY
openssl rand -hex 32                                                    # PUSHER_APP_KEY
openssl rand -hex 32                                                    # PUSHER_APP_SECRET
```

Use este bloco como base. Preserve também as variáveis de e-mail, AWS, Asaas,
LaraOwl e demais integrações da aplicação. Nunca versione o `.env`.

```dotenv
APP_NAME=NeuraBar
APP_ENV=production
APP_KEY=base64:SUBSTITUA_PELA_CHAVE_GERADA_ACIMA
APP_DEBUG=false
APP_URL=https://app.neurabar.com
LANDING_PAGE_URL=https://neurabar.com
APP_LOCALE=pt_BR
APP_FALLBACK_LOCALE=pt_BR
APP_MAINTENANCE_DRIVER=file
TRUSTED_PROXIES=127.0.0.1

LOG_CHANNEL=stack
LOG_STACK=single
LOG_LEVEL=warning

DB_CONNECTION=saas
DB_HOST=127.0.0.1
DB_PORT=5432
DB_USERNAME=neurabar
DB_PASSWORD="SUBSTITUA_PELA_SENHA_DO_POSTGRES"
DB_SSLMODE=prefer
DB_SAAS_DATABASE=laravel_saas
DB_OP_DEFAULT_1_DATABASE=operation_default_1
DB_OP_DEFAULT_2_DATABASE=operation_default_2

REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD="SUBSTITUA_PELA_SENHA_DO_REDIS"
REDIS_PORT=6379
REDIS_DB=0
REDIS_CACHE_DB=1
CACHE_STORE=redis
SESSION_DRIVER=redis
SESSION_LIFETIME=120
SESSION_ENCRYPT=true
SESSION_DOMAIN=app.neurabar.com
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
QUEUE_CONNECTION=redis
REDIS_QUEUE=default
REDIS_QUEUE_RETRY_AFTER=180

BROADCAST_CONNECTION=pusher
PUSHER_APP_ID=neurabar
PUSHER_APP_KEY="SUBSTITUA_POR_UMA_CHAVE_ALEATORIA"
PUSHER_APP_SECRET="SUBSTITUA_POR_UM_SEGREDO_ALEATORIO"
PUSHER_HOST=127.0.0.1
PUSHER_PORT=6001
PUSHER_SCHEME=http

FILESYSTEM_DISK=local
```

Ajuste as permissões para o PHP-FPM (grupo `www-data`) ler e o usuário de
deploy editar:

```bash
sudo chown neurabar:www-data /var/www/neurabar/shared/.env
sudo chmod 640 /var/www/neurabar/shared/.env
```

> As variáveis `VITE_*` (por exemplo `VITE_PUSHER_HOST=app.neurabar.com`,
> `VITE_PUSHER_PORT=443`, `VITE_PUSHER_SCHEME=https`) entram no bundle **no
> build local** e vêm do `.env.production` da máquina de deploy (seção 8),
> não do `.env` do servidor.

Não altere a `APP_KEY` depois que houver dados: isso invalida sessões e dados
criptografados existentes.

---

## 8. Primeiro deploy (aplicação)

Na sua máquina (não no servidor), confirme os pré-requisitos do build:

- Node.js **v22.15.0** e `npm` instalados. O repositório traz `.nvmrc` com a
  versão exata — com `nvm`, rode `nvm use` na raiz do repositório; o
  `scripts/deploy.sh` recusa build com outra versão de Node;
- o arquivo `.env.production` existe na raiz do repositório local com os
  valores de produção (`VITE_PUSHER_HOST=app.neurabar.com`,
  `VITE_PUSHER_PORT=443`, `VITE_PUSHER_SCHEME=https`, `VITE_PUSHER_APP_KEY`,
  `VITE_PUSHER_APP_CLUSTER`); o Vite o carrega automaticamente em modo
  production;
- acesso SSH ao host `neurabar` (seção 6);
- `rsync` e `curl` instalados.




O primeiro deploy é o próprio `scripts/deploy.sh` — ele faz build local,
rsync, Composer, links de `shared/`, migrations, caches e a ativação do
symlink `current`. Como o Nginx/TLS ainda não existem, desative o health check
desta execução:

```bash
cd <seu-checkout-do-repositório>
HEALTHCHECK_URL= scripts/deploy.sh
```

O que acontece nesta ordem:

1. **Local:** build do Vite (`npm ci --ignore-scripts && npm run build`),
   gerando `public/build` com as variáveis de produção.
2. **rsync** do código para `/var/www/neurabar/releases/<timestamp>/`,
   excluindo `node_modules`, `vendor`, `storage`, `.env*`, `tests`,
   `bootstrap/cache`, `docs`, a `landingpage` (tem deploy próprio, seção 10),
   arquivos Docker e similares. Sobem apenas código + assets compilados (o
   `public/build` recém-gerado inclusive).
3. **Na EC2:** `composer install --no-dev --optimize-autoloader`; links de
   `shared/.env`, `shared/storage` e `shared/translations` (no primeiro
   deploy, as traduções versionadas são copiadas para `shared/` — deploys
   seguintes não sobrescrevem o que a aplicação editou); permissões do grupo
   `www-data`; `storage:link` e `assets:link`; `db:migrate-all --force`
   (banco central saas + bancos operacionais); `config:cache`, `route:cache`
   e `event:cache` (views são compiladas sob demanda, para nunca vazar views
   de uma release na outra via storage compartilhado).
4. **Ativação:** o symlink `current` só é trocado no final, em caso de
   sucesso; em seguida os workers reiniciam (`queue:restart`, o Supervisor os
   respawna) e o PHP-FPM é recarregado.

Se algo falhar antes da troca do symlink, a release anterior (ou nenhuma, no
primeiro deploy) continua no ar — basta corrigir e rodar de novo.

Valide no servidor, antes de configurar o restante da stack:

```bash
cd /var/www/neurabar/current
php8.5 artisan about --only=environment
php8.5 artisan db:show --database=saas
ls -l /var/www/neurabar/current
ls -l storage resources/translations   # devem apontar para shared/
```

---

## 9. Soketi em Docker

Somente o Soketi roda em container. O arquivo versionado `compose.soketi.yaml`
(dentro de cada release) fixa a plataforma `linux/amd64` (com digest), publica
a porta apenas em `127.0.0.1:6001` e configura reinício automático. PostgreSQL,
Redis, Nginx, PHP-FPM, Laravel e workers continuam nativos.

> Rode esta seção **após** o primeiro deploy (seção 8), que cria a primeira
> release e o symlink `current` — o compose vive dentro da release ativa.
>
> **Quem executa**: os comandos com `sudo docker`/`sudo nano` abaixo são do
> **usuário admin** (`ubuntu`), não do `neurabar` — o usuário de deploy
> intencionalmente não tem sudo para Docker (seção 6). Como o home da
> aplicação é `710`, use sempre o **caminho absoluto** do compose: o `sudo`
> roda como root e atravessa o diretório sem depender de `cd`.

Remova instalações nativas anteriores do Soketi, se existirem:

```bash
sudo supervisorctl stop neurabar-soketi 2>/dev/null || true
sudo rm -f /etc/supervisor/conf.d/neurabar-soketi.conf
sudo supervisorctl reread
sudo supervisorctl update
sudo npm uninstall -g @soketi/soketi || true
sudo rm -rf /opt/soketi /opt/node-v18.20.8
```

Crie o arquivo de credenciais do container. Use exatamente os mesmos valores
de `PUSHER_APP_ID`, `PUSHER_APP_KEY` e `PUSHER_APP_SECRET` do `shared/.env`:

```bash
sudo mkdir -p /etc/neurabar
sudo nano /etc/neurabar/soketi.env
```

```dotenv
SOKETI_DEBUG=0
SOKETI_HOST=0.0.0.0
SOKETI_PORT=6001
SOKETI_METRICS_SERVER_PORT=9601
SOKETI_DEFAULT_APP_ID=neurabar
SOKETI_DEFAULT_APP_KEY=SUBSTITUA_PELA_MESMA_PUSHER_APP_KEY
SOKETI_DEFAULT_APP_SECRET=SUBSTITUA_PELO_MESMO_PUSHER_APP_SECRET
```

Proteja as credenciais e suba o container. O compose vive dentro da release
ativa; use sempre o caminho via `current` (absoluto):

```bash
sudo chown root:root /etc/neurabar/soketi.env
sudo chmod 600 /etc/neurabar/soketi.env

sudo docker compose -f /var/www/neurabar/current/compose.soketi.yaml pull
sudo docker compose -f /var/www/neurabar/current/compose.soketi.yaml up -d
sudo docker compose -f /var/www/neurabar/current/compose.soketi.yaml ps
sudo docker compose -f /var/www/neurabar/current/compose.soketi.yaml logs --tail=100 soketi
```

Confirme a arquitetura do container e o bind local:

```bash
SOKETI_CONTAINER="$(sudo docker compose -f /var/www/neurabar/current/compose.soketi.yaml ps -q soketi)"
sudo docker inspect "$SOKETI_CONTAINER" \
    --format '{{.Platform}} {{.State.Status}} {{.RestartCount}}'
sudo ss -lntp | grep ':6001'
```

O resultado esperado contém `linux running 0`, e a porta `6001` deve aparecer
somente em `127.0.0.1`.

A imagem está fixada por digest: uma alteração na tag remota não modifica
produção silenciosamente. Para atualizar, troque o digest no repositório (a
próxima release trará o novo `compose.soketi.yaml`) e rode o `pull` + `up -d`
acima na release ativa. O deploy **não** mexe no Soketi — operação manual
intencional, para o container não depender do ciclo de releases.

---

## 10. Deploy da landing page

A landing page é estática e tem script próprio, com releases e rollback (sem
build, sem Composer e sem migration). O diretório base `/var/www/neurabar-lp`
já foi criado na seção 6. Na sua máquina:

```bash
scripts/deploy-lp.sh            # publica uma release nova
scripts/deploy-lp.sh --rollback # volta para a release imediatamente anterior
```

O script copia `landingpage/` para `/var/www/neurabar-lp/releases/<timestamp>/`,
torna os arquivos legíveis por todos (conteúdo estático público — o Nginx roda
como `www-data`), troca o symlink `current` só no final e limpa as releases
antigas (mantém a atual mais as duas anteriores; a apontada por `current`
nunca é removida). O symlink é a única ativação: não há passo de PHP-FPM nem
cache para a LP. No rollback sem release anterior, o script falha
explicitamente.

Variáveis: `SSH_USER`, `SSH_HOST`, `SSH_PORT` e `REMOTE_BASE_LP` (padrão
`/var/www/neurabar-lp`); `KEEP_RELEASES` (padrão 3).

---

## 11. Supervisor (workers de fila)

Crie `/etc/supervisor/conf.d/neurabar-worker.conf`:

```ini
[program:neurabar-worker]
process_name=%(program_name)s_%(process_num)02d
directory=/var/www/neurabar/current
command=/usr/bin/php8.5 artisan queue:work redis --queue=default,broadcasts,payments --sleep=3 --tries=3 --timeout=120 --max-time=3600
user=neurabar
numprocs=2
autostart=true
autorestart=true
startsecs=5
stopasgroup=true
killasgroup=true
stopwaitsecs=3600
redirect_stderr=true
stdout_logfile=/var/www/neurabar/shared/storage/logs/worker.log
stdout_logfile_maxbytes=20MB
stdout_logfile_backups=5
environment=APP_ENV="production"
```

O `directory` aponta para o symlink `current`: quando o Supervisor respawna um
worker (automaticamente após o `queue:restart` do deploy), o processo nasce na
release nova. O log fica no storage compartilhado para sobreviver às releases.

`REDIS_QUEUE_RETRY_AFTER=180` deve ser maior que `--timeout=120`, evitando que
um job ainda em execução seja liberado duas vezes.

```bash
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl restart neurabar-worker:*
sudo supervisorctl status
```

Os workers devem estar `RUNNING`.

---

## 12. Scheduler (cron)

Abra `sudo crontab -u neurabar -e` e adicione uma única entrada:

```cron
* * * * * cd /var/www/neurabar/current && /usr/bin/php8.5 artisan schedule:run >> /dev/null 2>&1
```

```bash
sudo -u neurabar bash -c 'cd /var/www/neurabar/current && php8.5 artisan schedule:list'
```

---

## 13. Nginx + SSL

Primeiro use HTTP para emitir o certificado sem referenciar arquivos TLS que
ainda não existem:

```bash
sudo mkdir -p /var/www/letsencrypt/.well-known/acme-challenge
sudo chown -R www-data:www-data /var/www/letsencrypt
sudo nano /etc/nginx/sites-available/neurabar
```

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name neurabar.com www.neurabar.com;
    root /var/www/neurabar-lp/current;
    index index.html;

    location ^~ /.well-known/acme-challenge/ {
        root /var/www/letsencrypt;
    }

    location / {
        try_files $uri $uri/ /index.html;
    }
}

server {
    listen 80;
    listen [::]:80;
    server_name app.neurabar.com;
    root /var/www/neurabar/current/public;
    index index.php;

    location ^~ /.well-known/acme-challenge/ {
        root /var/www/letsencrypt;
    }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
    }

    location ~ /\. {
        deny all;
    }
}
```

```bash
sudo ln -sfn /etc/nginx/sites-available/neurabar /etc/nginx/sites-enabled/neurabar
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t
sudo systemctl reload nginx

sudo certbot certonly \
    --webroot --webroot-path /var/www/letsencrypt \
    -d neurabar.com -d www.neurabar.com -d app.neurabar.com \
    --email contato@neurabar.com --agree-tos --no-eff-email
```

O modo `certonly --webroot` emite o certificado sem alterar o virtual host e
pode não copiar o snippet TLS do plugin Nginx para `/etc/letsencrypt`. Instale
explicitamente o template fornecido pelo pacote `python3-certbot-nginx` e gere
os parâmetros Diffie-Hellman localmente:

```bash
CERTBOT_OPTIONS_SOURCE="$(dpkg -L python3-certbot-nginx | grep '/options-ssl-nginx.conf$' | head -n 1)"
test -n "$CERTBOT_OPTIONS_SOURCE" && test -f "$CERTBOT_OPTIONS_SOURCE" && echo "ok"

sudo install -o root -g root -m 644 "$CERTBOT_OPTIONS_SOURCE" /etc/letsencrypt/options-ssl-nginx.conf
if ! sudo test -s /etc/letsencrypt/ssl-dhparams.pem; then
    sudo openssl dhparam -out /etc/letsencrypt/ssl-dhparams.pem 2048
fi
sudo chown root:root /etc/letsencrypt/ssl-dhparams.pem
sudo chmod 644 /etc/letsencrypt/ssl-dhparams.pem
```

A geração do DH pode levar alguns minutos e só precisa ser feita se o arquivo
ainda não existir.

### 13.1 Configuração final completa do Nginx

Antes de ativar o virtual host, ajuste os limites globais em
`/etc/nginx/nginx.conf` (preserve os demais includes e blocos existentes):

```nginx
worker_processes auto;
worker_rlimit_nofile 65535;

events {
    worker_connections 10000;
    multi_accept on;
}
```

Valide também o limite efetivo de um **worker** após recarregar o Nginx (o
master herda o limite do systemd; o `worker_rlimit_nofile` vale para os
workers):

```bash
sudo nginx -t
sudo systemctl reload nginx
NGINX_MASTER="$(cat /run/nginx.pid)"
WORKER="$(pgrep -P "${NGINX_MASTER}" | head -n 1)"
grep 'Max open files' "/proc/${WORKER}/limits"
```

O soft limit do worker deve ser `65535`.

Substitua todo `/etc/nginx/sites-available/neurabar` por:

```nginx
map $http_upgrade $connection_upgrade {
    default upgrade;
    '' close;
}

server {
    listen 80;
    listen [::]:80;
    server_name neurabar.com www.neurabar.com app.neurabar.com;

    location ^~ /.well-known/acme-challenge/ {
        root /var/www/letsencrypt;
    }

    location / {
        return 301 https://$host$request_uri;
    }
}

server {
    listen 443 ssl;
    listen [::]:443 ssl;
    http2 on;
    server_name neurabar.com www.neurabar.com;

    ssl_certificate /etc/letsencrypt/live/neurabar.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/neurabar.com/privkey.pem;
    include /etc/letsencrypt/options-ssl-nginx.conf;
    ssl_dhparam /etc/letsencrypt/ssl-dhparams.pem;

    root /var/www/neurabar-lp/current;
    index index.html;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;

    location / {
        try_files $uri $uri/ /index.html;
    }

    location ~ /\. {
        deny all;
    }
}

server {
    listen 443 ssl;
    listen [::]:443 ssl;
    http2 on;
    server_name app.neurabar.com;

    ssl_certificate /etc/letsencrypt/live/neurabar.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/neurabar.com/privkey.pem;
    include /etc/letsencrypt/options-ssl-nginx.conf;
    ssl_dhparam /etc/letsencrypt/ssl-dhparams.pem;

    root /var/www/neurabar/current/public;
    index index.php;
    client_max_body_size 20m;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;

    location ~ ^/(app|apps)/ {
        proxy_pass http://127.0.0.1:6001;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $connection_upgrade;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_cache_bypass $http_upgrade;
        proxy_read_timeout 86400s;
        proxy_send_timeout 86400s;
    }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
        fastcgi_read_timeout 120s;
    }

    location ~* \.(?:css|js|jpg|jpeg|gif|png|svg|webp|ico|woff2?)$ {
        expires 7d;
        access_log off;
        try_files $uri /index.php?$query_string;
    }

    location ~ /\. {
        deny all;
    }
}
```

> Nginx ≥ 1.25 (o Ubuntu 26.04 traz o 1.28) deprecou `listen ... http2`: use a
> diretiva `http2 on;` separada. O formato antigo funciona, mas emite warning
> no `nginx -t`.

Antes de testar o Nginx, confirme que todos os arquivos referenciados pelo
virtual host existem:

```bash
sudo test -f /etc/letsencrypt/live/neurabar.com/fullchain.pem && echo "ok"
sudo test -f /etc/letsencrypt/live/neurabar.com/privkey.pem && echo "ok"
sudo test -f /etc/letsencrypt/options-ssl-nginx.conf && echo "ok"
sudo test -f /etc/letsencrypt/ssl-dhparams.pem && echo "ok"
sudo nginx -t
sudo systemctl reload nginx
sudo certbot renew --dry-run
systemctl list-timers certbot.timer
```

---

## 14. Validação do primeiro deploy

Como usuário de deploy (`ssh neurabar`), os comandos artisan:

```bash
cd /var/www/neurabar/current
php8.5 artisan about --only=environment
php8.5 artisan db:show --database=saas
php8.5 artisan schedule:list
```

Como usuário admin (`ubuntu`), os serviços e o HTTP:

```bash
sudo supervisorctl status
sudo nginx -t
curl -fsS https://app.neurabar.com/up
curl -fsSI https://neurabar.com
curl -fsSI https://www.neurabar.com
```

O endpoint `/up` deve retornar HTTP `200`. Valide também login e sessão, assets
sem 404, um evento WebSocket, um job de fila, e-mail e integrações externas.

Logs (admin):

```bash
sudo tail -f /var/www/neurabar/shared/storage/logs/laravel.log
sudo tail -f /var/www/neurabar/shared/storage/logs/worker.log
sudo docker compose -f /var/www/neurabar/current/compose.soketi.yaml logs -f soketi
sudo journalctl -u nginx -u php8.5-fpm -u postgresql -u redis-server -f
```

Critérios de conclusão:

- Serviços iniciam automaticamente após reboot.
- PostgreSQL, Redis e a porta publicada do Soketi escutam somente no loopback.
- `releases/`, `shared/` e `current` existem em `/var/www/neurabar` e em
  `/var/www/neurabar-lp`; `shared/.env` tem permissão `640 neurabar:www-data`.
- Os três databases estão migrados e possuem backup restaurável.
- Workers `default`, `broadcasts` e `payments` estão `RUNNING` em PHP 8.5.
- Scheduler consta no crontab de `neurabar` e em `schedule:list`.
- WebSocket conecta por `wss://app.neurabar.com/app/...`.
- Certbot renova os certificados sem erro.
- Nenhum segredo está versionado e nenhuma porta interna está pública.

---

## 15. Deploys seguintes e rollback

Rode **na sua máquina**, a partir da branch `main`:

```bash
scripts/deploy.sh                  # deploy completo (build local + rsync)
scripts/deploy.sh --skip-front     # pula o build local do frontend
scripts/deploy.sh --rollback       # volta para a release imediatamente anterior

scripts/deploy-lp.sh               # landing page: release nova
scripts/deploy-lp.sh --rollback    # landing page: release anterior
```

O health check do deploy da aplicação roda por padrão contra
`https://app.neurabar.com/up` e falha o deploy (com a sugestão de rollback) se
a aplicação não responder. Os padrões podem ser sobrescritos:

```bash
SSH_HOST=neurabar \
KEEP_RELEASES=3 \
HEALTHCHECK_URL=https://app.neurabar.com/up \
scripts/deploy.sh
```

Deploys recorrentes **não sobrescrevem** as traduções editadas pela aplicação:
`shared/translations` só é semeado quando está vazio (primeiro deploy).

O rollback da aplicação troca `current` para a release imediatamente anterior,
limpa os caches (`optimize:clear`, inclusive views compiladas no storage
compartilhado), reinicia os workers (`queue:restart`) e recarrega o PHP-FPM. O
Soketi não é tocado. A release restaurada lê o `.env` atual do `shared/` — se o
`.env` mudou desde então, o comportamento volta no código, não na configuração.
O rollback da landing page apenas troca o symlink.

Faça backup antes de migrations destrutivas. Não execute Composer, NPM ou
Artisan como `root` no servidor; o deploy roda como o usuário `neurabar`.

Limpeza automática: cada deploy mantém a release atual mais as duas anteriores
(`KEEP_RELEASES=3`). Para remover releases manualmente, apague apenas
diretórios em `releases/` que não sejam o alvo de `current`:

```bash
readlink -f /var/www/neurabar/current    # qual release da aplicação está ativa
readlink -f /var/www/neurabar-lp/current # qual release da landing page está ativa
```

---

## 16. Backup e operação

Exemplo de backup manual:

```bash
sudo install -d -o root -g root -m 700 /var/backups/neurabar
cd /var/backups/neurabar
DATE="$(date +%F-%H%M%S)"

PGPASSWORD='SENHA' pg_dump -h 127.0.0.1 -U neurabar -Fc laravel_saas \
    > "laravel_saas-${DATE}.dump"
PGPASSWORD='SENHA' pg_dump -h 127.0.0.1 -U neurabar -Fc operation_default_1 \
    > "operation_default_1-${DATE}.dump"
PGPASSWORD='SENHA' pg_dump -h 127.0.0.1 -U neurabar -Fc operation_default_2 \
    > "operation_default_2-${DATE}.dump"
```

Prefira `~/.pgpass` com permissão `600` para automação. Inclua no backup também
`/var/www/neurabar/shared/.env` e `/etc/neurabar/soketi.env`. Envie os backups
para outro servidor ou object storage e teste periodicamente a restauração.

```bash
# Estado
sudo systemctl status nginx php8.5-fpm postgresql redis-server supervisor docker
sudo supervisorctl status

# Soketi — comandos do usuário admin (sudo), caminho absoluto do compose
sudo docker compose -f /var/www/neurabar/current/compose.soketi.yaml ps
sudo docker compose -f /var/www/neurabar/current/compose.soketi.yaml logs --tail=100 soketi
sudo docker compose -f /var/www/neurabar/current/compose.soketi.yaml pull
sudo docker compose -f /var/www/neurabar/current/compose.soketi.yaml up -d

# Workers, falhas e caches — como usuário de deploy (ssh neurabar)
sudo -u neurabar bash -c 'cd /var/www/neurabar/current && php8.5 artisan queue:restart'
sudo -u neurabar bash -c 'cd /var/www/neurabar/current && php8.5 artisan queue:failed'
sudo -u neurabar bash -c 'cd /var/www/neurabar/current && php8.5 artisan optimize:clear'
sudo -u neurabar bash -c 'cd /var/www/neurabar/current && php8.5 artisan optimize --except=views'
```

---

## 17. Troubleshooting rápido

| Sintoma | Verificar |
|---|---|
| `cd /var/www/neurabar/current` → "Permission denied" como `ubuntu` | esperado: o home é `710 neurabar:www-data`; use `sudo -u neurabar -s` ou `ssh neurabar` (seção 6) |
| Nginx devolve 403/404 depois de configurado | `/var/www/neurabar` precisa ser atravessável pelo PHP-FPM: `sudo chown neurabar:www-data /var/www/neurabar && sudo chmod 710 /var/www/neurabar` (seção 6) |
| SPA em branco / "Unable to locate file in Vite manifest" | `public/build/manifest.json` não subiu; rode o deploy sem `--skip-front` |
| WebSocket não conecta (`wss://.../app/...`) | Soketi parado (`docker compose -f compose.soketi.yaml ps`); `PUSHER_*` do `shared/.env` divergentes de `/etc/neurabar/soketi.env`; proxy `/app|/apps` ausente no Nginx |
| Soketi em restart loop | `soketi.env` ausente/incorreto (`env_file` absoluto em `compose.soketi.yaml`); logs: `docker compose -f compose.soketi.yaml logs soketi` |
| Worker parado | `sudo supervisorctl status`; `queue:restart` no fim do deploy faz o Supervisor respawnar no `current` novo |
| Uploads somem após deploy | `public/storage` deve apontar para `storage/app/public` (storage → `shared/`); rode `php8.5 artisan storage:link --force` |
| `/storage/assets/...` quebrado | o link de `assets:link` aponta para a release (caminho absoluto) e vive no storage compartilhado; rode `rm -f storage/app/public/assets && php8.5 artisan assets:link` na release ativa |
| Traduções não persistem entre deploys | `resources/translations` deve ser symlink para `shared/translations`, gravável pelo grupo `www-data` |
| Coluna/tabela inexistente em produção | migrações não rodadas: `cd /var/www/neurabar/current && php8.5 artisan db:migrate-all --force` (saas + operacionais) |
| Sessões invalidadas de repente | `APP_KEY` trocada no `shared/.env`; não alterar depois de haver dados |
| 419 no login | sessão/CSRF; recarregar a página de login |
| E-mail não chega | credenciais SMTP no `shared/.env` (`MAIL_*`) |
| `/up` responde 500 | log em `shared/storage/logs/laravel.log`; `php8.5 artisan about --only=environment` |
| 502 no `app.` | PHP-FPM parado (`systemctl status php8.5-fpm`) ou pool/socket errado no Nginx (`/run/php/php8.5-fpm.sock`) |
| `sudo -n -l` falha no deploy | sudoers `neurabar-deploy` ausente (seção 6); o deploy precisa de reload do PHP-FPM sem prompt |
| Rollback falha ("Não há release anterior") | menos de duas releases em `releases/`; faça um deploy novo antes de tentar |
| Landing page mostra página antiga | `readlink -f /var/www/neurabar-lp/current` e rodar `scripts/deploy-lp.sh`; 301 do apex pode ficar em cache do navegador (aba anônima) |

---

## Apêndice — versionamento

| Peça | Versão | Fonte |
|---|---|---|
| Ubuntu | 26.04 LTS | AMI oficial |
| PHP | 8.5 (opcache embutido) | repositório oficial do Ubuntu |
| PostgreSQL | 18 | repositório do Ubuntu |
| Redis | 8.x | repositório do Ubuntu |
| Nginx | 1.28+ | repositório do Ubuntu |
| Docker + Compose v2 | docker.io + docker-compose-v2 | repositório do Ubuntu |
| Soketi | `latest-16-alpine` fixada por digest | `compose.soketi.yaml` (versionado) |
| Node (local) | v22.15.0 | `.nvmrc` na raiz do repositório |
