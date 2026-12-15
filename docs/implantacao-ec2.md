# Runbook — Implantação em EC2 (Ubuntu 24.04, tudo nativo, sem Docker)

> Implantação do NotaFlows em uma EC2 AWS com Ubuntu 24.04 LTS rodando **tudo
> nativamente** (sem Docker): PHP-FPM + Nginx + PostgreSQL 18 + Redis 7 +
> Cosmian KMS (`.deb` com systemd) + Supervisor. O frontend (Vite) é compilado
> **na máquina local** e o deploy envia apenas o necessário via **rsync**.

## 0. Visão geral

| Componente | Onde roda | Observação |
|---|---|---|
| Aplicação Laravel 13 (PHP 8.5) | EC2 — PHP-FPM + Nginx | código em `/var/www/notaflows/current` (symlink de release) |
| SPA (Vue/Vite) | build local → `public/build` via rsync | a EC2 **não precisa de Node** |
| Web (shell + login) | `web.nota-flows.com` | `/app`, `/entrar`, `/senha`, `/status`, `/horizon` |
| API + OAuth | `api.nota-flows.com` | `/api/v1/*`, `/oauth/*` (CORS habilitado p/ a origem web) |
| PostgreSQL 18 | EC2, `127.0.0.1:5432` | papéis `app_runtime`/`app_admin_readonly`/`app_operador` são criados pelas próprias migrations |
| Redis 7 | EC2, `127.0.0.1:6379` | filas, cache, sessão, Horizon |
| Cosmian KMS 5.26.0 | EC2, `127.0.0.1:9998` | pacote `.deb` nativo + systemd (sem Docker) |
| Object Storage fiscal | AWS S3 (`notaflows-fiscal`) | Object Lock COMPLIANCE, versionamento, SSE-S3 AES256 |
| Filas + agendador | Supervisor (`horizon` + `schedule:work`) | |
| TLS | Let's Encrypt via certbot + Nginx | um certificado SAN: web + api |

Pré-requisitos locais: `rsync`, `ssh`, Node ≥ 22 (para o `npm run build`).

---

## 1. Recursos AWS

1. **EC2** (recomendado para beta: `t3.large`, 2 vCPU/8 GB, x86_64 — o Horizon
   sobe até 10 workers `padrao` + 2 workers fiscais em produção, além de
   PHP-FPM, Postgres, Redis e KMS). Disco EBS `gp3` 30 GB. Ubuntu **24.04 LTS**.
2. **Elastic IP** associado à instância (IP estável para DNS e firewall).
3. **Security Group**: entrada `22` (somente o seu IP), `80`/`443` (0.0.0.0).
   **Não** abrir 5432, 6379 nem 9998 — todos escutam só em `127.0.0.1`.
4. **DNS**: dois registros A apontando para o Elastic IP:
   - `web.nota-flows.com`
   - `api.nota-flows.com`
5. **S3**: bucket fiscal (seção 7) + usuário IAM restrito.
6. **SES** (recomendado para e-mail transacional — reset de senha, alertas) ou
   outro SMTP real. Em produção o mailer `log`/`array` é **bloqueado por guard**.

---

## 2. Base do SO

```bash
# dentro da EC2
sudo apt update && sudo apt upgrade -y
sudo timedatectl set-timezone America/Sao_Paulo
sudo hostnamectl set-hostname notaflows-prod

# swap de 2 GB (folga para o composer install em instâncias menores)
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile
sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
```

---

## 3. PostgreSQL 18 (repositório PGDG)

```bash
sudo install -d /usr/share/postgresql-common/pgdg
sudo curl -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc \
  --fail https://www.postgresql.org/media/keys/ACCC4CF8.asc
echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt noble-pgdg main" \
  | sudo tee /etc/apt/sources.list.d/pgdg.list
sudo apt update
sudo apt install -y postgresql-18
```

Criar o banco, o **papel owner** e os papéis da aplicação. O `owner` gerencia
objetos do banco, mas não pode conceder `BYPASSRLS`; portanto o papel
`app_admin_readonly` deve ser provisionado como `postgres`. O próprio `owner`
precisa do atributo `BYPASSRLS`: a função `SECURITY DEFINER`
`public.criar_organizacao` — o único caminho de INSERT em `organizacoes`, que
tem `FORCE ROW LEVEL SECURITY` e nenhuma política de INSERT — executa com os
privilégios do dono da função. Em dev o owner é superuser (burla RLS); em
produção o `BYPASSRLS` reproduz esse comportamento. Sem ele, o provisionamento
de organizações falha com `42501 new row violates row-level security policy
for table "organizacoes"`:

```bash
sudo -u postgres psql <<'SQL'
CREATE ROLE notaflows_owner LOGIN PASSWORD '<senha-forte-owner>'
  NOSUPERUSER BYPASSRLS CREATEROLE NOCREATEDB;
CREATE ROLE app_runtime LOGIN PASSWORD '<DB_RUNTIME_PASSWORD>'
  NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB;
CREATE ROLE app_admin_readonly LOGIN PASSWORD '<DB_ADMIN_RO_PASSWORD>'
  NOSUPERUSER BYPASSRLS NOCREATEROLE NOCREATEDB;
CREATE ROLE app_operador LOGIN PASSWORD '<DB_OPERADOR_PASSWORD>'
  NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB;
-- PostgreSQL 16+: CREATEROLE não altera papéis criados por outro usuário;
-- as migrations redefinem as senhas, então o owner precisa da ADMIN OPTION.
GRANT app_runtime, app_admin_readonly, app_operador
  TO notaflows_owner WITH ADMIN OPTION, INHERIT FALSE, SET FALSE;
CREATE DATABASE notaflows OWNER notaflows_owner
  ENCODING 'UTF8' LC_COLLATE 'C.UTF-8' LC_CTYPE 'C.UTF-8' TEMPLATE template0;
SQL
```

Postgres 18 escuta em `127.0.0.1` por padrão; não alterar. (Backup/PITR:
`docs/runbooks/postgres-pitr.md`.)

---

## 4. Redis 7

```bash
sudo apt install -y redis-server
sudo sed -i 's/^# requirepass .*/requirepass 2315a0051f1a143c050d39ccb2795d40245b41bf88b73a1811e195736065938d/' /etc/redis/redis.conf
sudo systemctl restart redis-server
redis-cli -a '2315a0051f1a143c050d39ccb2795d40245b41bf88b73a1811e195736065938d' ping   # deve responder PONG
```

`bind 127.0.0.1` já é o padrão do pacote; não alterar.

---

## 5. PHP 8.5 + Composer + PHP-FPM

O app exige PHP **^8.5** (Laravel 13) e as extensões `pcntl`/`posix` (Horizon),
`pdo_pgsql`, `redis` (client `phpredis`), `gd` (sped-da), `soap`, `bcmath`,
`intl`, `gmp`, `zip`, etc. Ubuntu 24.04 não tem PHP 8.5 no repositório oficial:
usar o PPA do Ondřej.

```bash
sudo add-apt-repository -y ppa:ondrej/php
sudo apt update
sudo apt install -y \
  php8.5-fpm php8.5-cli \
  php8.5-curl php8.5-dom php8.5-mbstring php8.5-xml php8.5-zip \
  php8.5-bcmath php8.5-gd php8.5-intl php8.5-gmp \
  php8.5-pgsql php8.5-soap php8.5-redis

# Composer
curl -sS https://getcomposer.org/installer | sudo php -- \
  --install-dir=/usr/local/bin --filename=composer

php8.5 -m | grep -E 'pcntl|posix|pdo_pgsql|redis|gd|soap'
```

### Ajustes do PHP-FPM

Em `/etc/php/8.5/fpm/pool.d/www.conf`:

```ini
user = notaflows
group = notaflows
listen = /run/php/php8.5-fpm.sock
listen.owner = notaflows
listen.group = www-data
listen.mode = 0660
catch_workers_output = yes
pm = dynamic
pm.max_children = 15
pm.start_servers = 4
pm.min_spare_servers = 2
pm.max_spare_servers = 8
php_admin_value[upload_max_filesize] = 25M
php_admin_value[post_max_size] = 26M
```

sudo groupadd --system notaflows
sudo useradd --system \
  --gid notaflows \
  --home-dir /var/www/notaflows \
  --shell /usr/sbin/nologin \
  --comment "NotaFlows app user" \
  notaflows

sudo usermod -aG www-data notaflows

    sudo chown -R notaflows:www-data /var/www/notaflows
    sudo find /var/www/notaflows -type d -exec chmod 755 {} \;
    sudo find /var/www/notaflows -type f -exec chmod 644 {} \;
    sudo chmod -R 775 /var/www/notaflows/storage /var/www/notaflows/bootstrap/cache

Em `/etc/php/8.5/fpm/php.ini`: `memory_limit = 512M` e conferir
`opcache.enable=1`. Em `/etc/php/8.5/cli/php.ini`: `memory_limit = 512M`
(workers do Horizon). Reiniciar: `sudo systemctl restart php8.5-fpm`.

`catch_workers_output = yes` é obrigatório: sem ele, o stderr dos workers (o
destino do canal de log `json` da aplicação) é descartado em `/dev/null` e
os erros das requisições **não aparecem** em `/var/log/php8.5-fpm.log`.

---

## 6. KMS Cosmian nativo (`.deb`, sem Docker)

O projeto fixa a versão **5.26.0** (mesma do `compose.yaml`). O pacote DEB
instala binário + serviço systemd e roda como usuário `kms` sem privilégios.

```bash
cd /tmp
wget https://package.cosmian.com/kms/5.26.0/deb/amd64/non-fips/static/cosmian-kms-server-non-fips-static-openssl_5.26.0_amd64.deb
wget https://package.cosmian.com/kms/5.26.0/deb/amd64/non-fips/static/cosmian-kms-server-non-fips-static-openssl_5.26.0_amd64.deb.asc
wget https://package.cosmian.com/kms/5.26.0/deb/amd64/non-fips/static/cosmian-kms-public.asc

gpg --import cosmian-kms-public.asc
gpg --verify cosmian-kms-server-non-fips-static-openssl_5.26.0_amd64.deb.asc \
  cosmian-kms-server-non-fips-static-openssl_5.26.0_amd64.deb
# Deve imprimir: gpg: Good signature ...

sudo apt install -y ./cosmian-kms-server-non-fips-static-openssl_5.26.0_amd64.deb
sudo cosmian_kms --version
```

1. Em `/etc/cosmian/kms.toml`, deixe o servidor HTTP **somente em loopback**:

   ```toml
   [http]
   port = 9998
   hostname = "127.0.0.1"
   ```

2. Anote o diretório de dados (seção `[database]` do `kms.toml`; no pacote DEB
   costuma ser `/var/lib/cosmian`). É **lá** que mora a chave mestra — sem
   backup dele, todos os envelopes de certificado ficam ilegíveis
   (ver `custodia-kms.md`).

3. Subir e conferir:

   ```bash
   sudo systemctl enable --now cosmian_kms
   systemctl status cosmian_kms
   curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:9998/
   ```

4. **Backup** do estado (semanal, com o serviço parado, fora do host, cifrado):

   ```bash
   sudo systemctl stop cosmian_kms
   sudo tar czf /tmp/kms-$(date -u +%F).tgz -C /var/lib/cosmian .
   sudo systemctl start cosmian_kms
   # cifre e envie o artefato para fora da EC2 (S3 privado com KMS AWS, por ex.)
   ```

   (Adaptação do `docs/runbooks/scripts/backup-kms.sh`, que hoje assume volume
   Docker.)

Com `COSMIAN_KMS_URL=http://127.0.0.1:9998` e `COSMIAN_KMS_VERIFY_SSL=false`
(loopback), a aplicação fala com o KMS exatamente como em dev. Se no futuro
quiser TLS+auth no KMS, ajuste `COSMIAN_KMS_VERIFY_SSL=true` e
`COSMIAN_KMS_API_KEY` (ver `custodia-kms.md`).

---

## 7. S3 fiscal (Object Lock COMPLIANCE)

amzn-notaflows-bucket-539903982282-us-east-2-an


O bucket fiscal **não** usa o disco `s3` do `config/filesystems.php`: usa a
configuração dedicada `ARMAZENAMENTO_*` (`config/armazenamento.php`), que exige
Object Lock, versionamento e **SSE-S3 AES256** (SSE-KMS **não** é suportado
pela verificação do app).

```bash
# na sua máquina (aws cli)
aws s3api create-bucket --bucket notaflows-fiscal --region sa-east-1 \
  --create-bucket-configuration LocationConstraint=sa-east-1 \
  --object-lock-enabled-for-bucket

aws s3api put-object-lock-configuration --bucket notaflows-fiscal \
  --object-lock-configuration '{
    "ObjectLockEnabled": "Enabled",
    "Rule": { "DefaultRetention": { "Mode": "COMPLIANCE", "Years": 6 } }
  }'

aws s3api put-bucket-versioning --bucket notaflows-fiscal \
  --versioning-configuration Status=Enabled

aws s3api put-bucket-encryption --bucket notaflows-fiscal \
  --server-side-encryption-configuration \
  '{"Rules":[{"ApplyServerSideEncryptionByDefault":{"SSEAlgorithm":"AES256"}}]}'
```

Replicação cross-region é recomendada pelo runbook (`ARMAZENAMENTO_EXIGIR_REPLICACAO=true`
quando houver regra `Enabled`); pode ficar `false` no início.

### Usuário IAM da aplicação

A política pronta e revisada está em `api/docker/minio/politica-app-producao.json`
(sem `Delete*`, `PutObjectRetention`, `Bypass*` nem `PutBucket*` — exatamente a
allow-list exigida pelo checklist de `armazenamento-fiscal.md`):

```bash
aws iam create-user --user-name notaflows-app
aws iam put-user-policy --user-name notaflows-app \
  --policy-name notaflows-app-s3 \
  --policy-document file://api/docker/minio/politica-app-producao.json
aws iam create-access-key --user-name notaflows-app
# guarde AccessKeyId/SecretAccessKey -> ARMAZENAMENTO_ACCESS_KEY_ID / _SECRET_ACCESS_KEY
```

**Nenhuma** credencial admin (`ARMAZENAMENTO_ADMIN_*`) existe em produção.

---

## 8. Usuário e diretórios da aplicação

```bash
sudo useradd --system --create-home --shell /bin/bash notaflows
sudo mkdir -p /var/www/notaflows/{releases,shared}
sudo -u notaflows mkdir -p /var/www/notaflows/shared/storage/framework/{cache,sessions,views}
sudo -u notaflows mkdir -p /var/www/notaflows/shared/storage/logs
sudo mkdir -p /var/log/notaflows
sudo chown -R notaflows:notaflows /var/www/notaflows /var/log/notaflows
# storage compartilhado SEMPRE do notaflows (recebe .env-adjacente, chaves
# Passport, storage:link etc.; owner errado = "Permission denied" em
# passport:keys e falhas silenciosas de escrita em runtime):
sudo chown -R notaflows:notaflows /var/www/notaflows/shared/storage
sudo chmod -R u+rwX /var/www/notaflows/shared/storage
```

- Deploy por **SSH como `notaflows`** (chave pública): `sudo -u notaflows ssh-keygen`
  e copie sua chave para `~notaflows/.ssh/authorized_keys`.
- `sudoers` mínimo para o reload do PHP-FPM no deploy:

  ```bash
  echo 'notaflows ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.5-fpm' \
    | sudo tee /etc/sudoers.d/notaflows-deploy
  ```

---

## 9. `.env` de produção

Criar **uma vez** em `/var/www/notaflows/shared/.env` (chown `notaflows`, chmod
`600`). Gere os segredos **antes** do primeiro deploy:

```bash
# APP_KEY
openssl rand -base64 32
# WEBHOOKS_CHAVE_CRIPTOGRAFIA (base64 de 32 bytes)
php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
# SPA_CLIENT_ID (UUID v4)
cat /proc/sys/kernel/random/uuid
```

```ini
APP_NAME=NotaFlows
APP_ENV=production
APP_DEBUG=false
APP_URL=https://web.nota-flows.com
APP_TIMEZONE=America/Sao_Paulo
APP_LOCALE=pt_BR

# ---------- Separação web/api ----------
# Cookie de sessão compartilhado entre os subdomínios: o login acontece no
# web.*, mas o /oauth/authorize roda no api.* e precisa enxergar a sessão.
SESSION_DOMAIN=.nota-flows.com
# Origem da API para a CSP do shell (CabecalhosDoSpa). O build do SPA usa o
# mesmo valor via VITE_API_ORIGEM (ver seção 11).
SPA_API_ORIGEM=https://api.nota-flows.com
# Origens permitidas no CORS da API (config/cors.php)
CORS_ORIGENS_PERMITIDAS=https://web.nota-flows.com
# Conteúdo versionado de docs/api/ copiado para dentro da release pelo deploy
DOCS_API_PATH=/var/www/notaflows/current/docs/api

# Canal json já existe em config/logging.php (JsonFormatter + mascaramento)
LOG_CHANNEL=json
LOG_STACK=json
LOG_LEVEL=warning

# ---------- Banco (Postgres 18 local) ----------
# Conexão padrão do app (runtime, sem BYPASSRLS)
DB_CONNECTION=pgsql_runtime
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=notaflows
# Credenciais owner usadas apenas por `artisan migrate --database=pgsql`
DB_USERNAME=notaflows_owner
DB_PASSWORD=<senha-owner>
DB_RUNTIME_USERNAME=app_runtime
DB_RUNTIME_PASSWORD=<escolha-uma-senha-forte>
DB_ADMIN_RO_USERNAME=app_admin_readonly
DB_ADMIN_RO_PASSWORD=<escolha-uma-senha-forte>
DB_OPERADOR_USERNAME=app_operador
DB_OPERADOR_PASSWORD=<escolha-uma-senha-forte>

# ---------- Redis ----------
SESSION_DRIVER=redis
CACHE_STORE=redis
QUEUE_CONNECTION=redis
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=<senha-redis>
REDIS_QUEUE=padrao

# ---------- E-mail (SES ou SMTP real; log/array são bloqueados em produção) ----------
MAIL_MAILER=smtp
MAIL_HOST=email-smtp.sa-east-1.amazonaws.com
MAIL_PORT=587
MAIL_ENCRYPTION=tls
MAIL_USERNAME=<ses-smtp-user>
MAIL_PASSWORD=<ses-smtp-pass>
MAIL_FROM_ADDRESS=no-reply@nota-flows.com
MAIL_FROM_NAME=NotaFlows

# ---------- Cliente OAuth do SPA ----------
SPA_CLIENT_ID=<uuid-gerado>
SPA_REDIRECT_URIS=https://web.nota-flows.com/app/entrar/retorno

# ---------- Webhooks ----------
WEBHOOKS_CHAVE_CRIPTOGRAFIA=<base64-32-bytes>
WEBHOOKS_PERMITE_HTTP_LOCAL=false

# ---------- Object Storage fiscal (S3 real) ----------
ARMAZENAMENTO_BUCKET=notaflows-fiscal
ARMAZENAMENTO_REGION=sa-east-1
ARMAZENAMENTO_ENDPOINT=
ARMAZENAMENTO_ENDPOINT_PUBLICO=
ARMAZENAMENTO_PATH_STYLE=false
ARMAZENAMENTO_ACCESS_KEY_ID=<iam-access-key>
ARMAZENAMENTO_SECRET_ACCESS_KEY=<iam-secret>
ARMAZENAMENTO_RETENCAO_MODO=COMPLIANCE
ARMAZENAMENTO_RETENCAO_ANOS=6
ARMAZENAMENTO_EXIGIR_REPLICACAO=false

# ---------- KMS Cosmian ----------
COSMIAN_KMS_URL=http://127.0.0.1:9998
COSMIAN_KMS_API_KEY=
COSMIAN_KMS_VERIFY_SSL=false
COSMIAN_KMS_KEY_ID=

# ---------- Fiscal ----------
FISCAL_SOAP_TMP=/dev/shm/notaflows-soap
FISCAL_SOAP_EXIGE_TMPFS=true
FISCAL_PRODUCAO_HABILITADA=true

# ---------- Cobrança ----------
COBRANCA_ATIVA=false
STRIPE_MODO=producao

TELESCOPE_ENABLED=false
```

> `ARMAZENAMENTO_ENDPOINT` vazio = endpoint real da AWS (o cliente S3 só usa
> endpoint customizado quando preenchido). `DB_RUNTIME_PASSWORD` etc. podem
> nascer com qualquer valor não vazio: a migration de papéis (`criar_papeis_banco`)
> **substitui** as senhas pelos valores do `.env` na primeira execução.

---

## 10. Primeiro deploy

O `deploy.sh` (seção 11) faz tudo: rsync do código + `public/build` já
compilado, `composer install --no-dev`, links shared, migrate, cache e ativação
do symlink `current`. O primeiro deploy é o próprio `deploy.sh` — **basta o
`shared/.env` existir antes** (seção 9).

Após o primeiro deploy, rode o bootstrap **uma vez** (como `notaflows`, no
release ativo):

```bash
cd /var/www/notaflows/current


sudo -u notaflows php8.5 artisan passport:keys

# Chaves RSA do Passport (assinatura dos tokens OAuth). Gerar UMA vez: caem
# em shared/storage via symlink e sobrevivem às releases. Sem elas, o login
# falha com 500 no /oauth/authorize ("Key path ... does not exist").
# Rotação: passport:keys --force (invalida tokens antigos).
sudo -u notaflows php8.5 artisan passport:keys

# Cliente OAuth do SPA (idempotente). Se trocar SPA_REDIRECT_URIS depois
# (ex.: subdomínio web), rode este comando de novo para atualizar o cliente.
sudo -u notaflows php8.5 artisan autenticacao:criar-cliente-spa

# Conferir bucket/política S3
sudo -u notaflows php8.5 artisan armazenamento:verificar-configuracao

# Publicar regras RTC (layout de cálculo) — mesma carga do setup dev/E2E
sudo -u notaflows php8.5 artisan fiscal:rtc-publicar --arquivo=database/data/rtc/2026.1.json
sudo -u notaflows php8.5 artisan fiscal:rtc-publicar --arquivo=database/data/rtc/2027.1.json

# Chave mestra do KMS: imprime o kid e NÃO grava em disco
sudo -u notaflows php8.5 artisan certificados:provisionar-chave
```

Copie o `kid` impresso para `COSMIAN_KMS_KEY_ID` no `shared/.env` e recarregue
a configuração:

```bash
php8.5 artisan config:clear && php8.5 artisan config:cache
```

---

## 11. Deploy via rsync (script)

Script versionado em `docs/runbooks/scripts/deploy.sh`. Edite as 4 primeiras
variáveis (`SSH_USER`, `SSH_HOST`, `SSH_PORT`, `REMOTE_BASE`) e rode **na sua
máquina**:

```bash
docs/runbooks/scripts/deploy.sh            # deploy normal (build local + rsync)
VITE_API_ORIGEM=https://api.nota-flows.com docs/runbooks/scripts/deploy.sh
                                           # build apontando a SPA para a API separada
docs/runbooks/scripts/deploy.sh --skip-front   # pula o build local
docs/runbooks/scripts/deploy.sh --rollback     # volta para a release anterior
```

> `VITE_API_ORIGEM` precisa estar definido **na hora do build local** (o valor
> é embutido no bundle). Esqueceu? Rode de novo sem `--skip-front`. Em dev/E2E
> a variável fica vazia e a SPA continua usando caminhos relativos.

O que o script faz:

1. **Local:** `npm ci --ignore-scripts && npm run build` (produz `public/build`).
2. **rsync** de `api/` para `/var/www/notaflows/releases/<timestamp>/`,
   excluindo `node_modules`, `vendor`, `storage`, `.env*`, `tests`, `e2e`,
   `docker`, `build`, `carga`, `.git` etc. — sobem **apenas** código + assets
   compilados.
3. **Na EC2:** `composer install --no-dev --optimize-autoloader`, links
   `shared/.env` e `shared/storage`, `migrate --force --database=pgsql`
   (owner), `config:cache route:cache view:cache event:cache`,
   `horizon:terminate`, reload do PHP-FPM e limpeza das releases antigas
   (mantém a atual + 2 anteriores).
4. O symlink `current` **só troca no final**, em caso de sucesso — releases
   novas = caminho novo = sem opcache velho.

Se algo falhar antes da troca do symlink, a versão anterior segue no ar.

### 11.1 Deploy da LP

A landing page é estática e tem script próprio, com releases e rollback (sem
build, sem Composer e sem migration):

no servidor
```bash
sudo install -d -m 700 -o notaflows -g notaflows /var/www/notaflows-lp
```

no local
```bash
docs/runbooks/scripts/deploy-lp.sh            # publica uma release nova
docs/runbooks/scripts/deploy-lp.sh --rollback # volta para a release anterior
```

Variáveis: `SSH_USER`, `SSH_HOST`, `SSH_PORT` e `REMOTE_BASE_LP`
(padrão `/var/www/notaflows-lp`); `KEEP_RELEASES` (padrão 3) mantém a release atual mais as `KEEP_RELEASES-1` mais recentes; a apontada por `current` nunca é removida.
O script copia `landing-page/` para `releases/<timestamp>/`, troca o symlink
`current` só no final e falha explicitamente no rollback se não houver release
anterior. O symlink é a única ativação: não há passo de PHP-FPM nem cache da
aplicação para a LP.

---

## 12. Nginx + SSL (subdomínios web/api)


```bash
sudo apt install nginx
```

A separação é feita **no Nginx** por `server_name`, com dois `server` blocks
apontando para a **mesma** aplicação (config em
`docs/runbooks/scripts/notaflows.nginx.conf`):

- `api.nota-flows.com` → responde `/api/*`, `/oauth/*`, `/up`, `/docs/*`, `/build/*`
  e os assets estáticos (logo/favicons);
- `web.nota-flows.com` → responde o shell (`/app`), `/entrar`, `/senha`,
  `/status`, `/horizon`; `/api` e `/oauth` respondem 404 aqui.

SSL com Let's Encrypt — **um certificado SAN para os dois nomes**. Os blocos 443
do arquivo já referenciam os certificados, então o certificado precisa existir
**antes** de ativar a configuração (senão o `nginx -t` falha). Pré-requisitos:
DNS `A` de `web.` e `api.` apontando para a EC2 e a porta 80 liberada no Security
Group. O desafio usa o site padrão do Nginx (`/var/www/html`) ainda ativo:

```bash
sudo apt install -y certbot
sudo mkdir -p /var/www/html
sudo certbot certonly --webroot -w /var/www/html \
  -d web.nota-flows.com -d api.nota-flows.com
# renova sozinho (timer do systemd); confira: systemctl list-timers | grep certbot
```

Só então ative a configuração:

```bash
sudo cp docs/runbooks/scripts/notaflows.nginx.conf \
  /etc/nginx/sites-available/notaflows.conf
sudo ln -s /etc/nginx/sites-available/notaflows.conf /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

### 12.1 O que muda além do Nginx (CORS, sessão, CSP)

Separar em subdomínios deixa as chamadas do SPA **cross-origin**; o Nginx
sozinho não resolve. Os ajustes (já aplicados no código) são:

| Peça | Ajuste | Onde |
|---|---|---|
| CORS da API | `config/cors.php` (novo): paths `api/*` e `oauth/*`, origem permitida via `CORS_ORIGENS_PERMITIDAS`, e `exposed_headers` para `X-Request-Id`/`Retry-After` (o SPA lê esses cabeçalhos) | servidor |
| Sessão | `SESSION_DOMAIN=.nota-flows.com`: o login roda no `web.*`, mas o `/oauth/authorize` roda no `api.*` e precisa do cookie | `.env` |
| CSP do shell | `CabecalhosDoSpa` adiciona `SPA_API_ORIGEM` ao `connect-src` (as demais diretivas seguem estritas) | servidor |
| Build do SPA | `VITE_API_ORIGEM=https://api.nota-flows.com` na hora do `npm run build`; a SPA passa a chamar `/api/v1/*`, `/oauth/authorize` e `/oauth/token` no subdomínio api | build local (seção 11) |
| Cliente OAuth | `SPA_REDIRECT_URIS=https://web.nota-flows.com/app/entrar/retorno` + `autenticacao:criar-cliente-spa` | `.env` + bootstrap |

Fluxo do login com subdomínios (funciona porque o cookie de sessão cobre os
dois hosts):

1. SPA em `web` redireciona o navegador para `api/oauth/authorize` (navegação,
   não `fetch` — não passa por CORS);
2. se não autenticado, o app redireciona para `web/entrar`: o
   `redirectGuestsTo` (em `bootstrap/app.php`) gera o destino na origem web
   (`APP_URL`) quando o host da requisição é outro — `route('entrar')` usaria o
   host atual (`api.*`) e `/entrar` não responde lá;
3. login feito, a sessão (cookie `.nota-flows.com`) é visível no `api` e o
   authorize devolve o código para `web/app/entrar/retorno`;
4. a troca do código por token (`/oauth/token`) e as chamadas `/api/v1/*` são
   `fetch` cross-origin — daí o CORS e o `connect-src`.

O certificado é emitido antes da ativação (webroot) e os blocos 80 respondem ao
desafio ACME e redirecionam o resto para HTTPS; a renovação automática usa o
mesmo webroot. A CSP estrita do shell continua definida pela aplicação
(`CabecalhosDoSpa`) — não duplicar CSP no Nginx.

### 12.2 LP no apex (nota-flows.com)

O apex tem bloco Nginx próprio, separado dos subdomínios web/api. Como nos
blocos web/api, emita o certificado **antes** de ativar o arquivo (DNS já
propagado, abaixo):

```bash
sudo certbot certonly --webroot -w /var/www/html \
  -d nota-flows.com -d www.nota-flows.com
sudo cp docs/runbooks/scripts/notaflows-lp.nginx.conf \
  /etc/nginx/sites-available/notaflows-lp.conf
sudo ln -s /etc/nginx/sites-available/notaflows-lp.conf /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
```

DNS (criar no registrador do domínio; preencha o IP real da EC2 na T7.9):

- `A nota-flows.com → <IP_DA_EC2>`
- `CNAME www.nota-flows.com → nota-flows.com.`

O certificado é **separado** do SAN web/api; confira a renovação:

```bash
systemctl list-timers | grep certbot
```

O bloco serve `index.html`, assets e robots de forma estática; só
`/submit.php` vai ao PHP-FPM. O proxy lê `PRECADASTROS_API_URL` do ambiente
(padrão `https://api.nota-flows.com`); para sobrescrever no servidor, defina
`env[PRECADASTROS_API_URL] = https://api.nota-flows.com` no pool do PHP-FPM e
recarregue o serviço. Não há CSP nova na LP (pendência registrada na fase-7).

### 12.3 Páginas de erro próprias e ocultação da versão do nginx

Nenhum dos três domínios expõe a página padrão do nginx (`404 Not Found —
nginx/1.24.0 (Ubuntu)`). Todos os blocos usam `server_tokens off` (some a
versão do cabeçalho `Server` e do rodapé das páginas de erro) e páginas de
erro próprias:

| Domínio | 404 | 403/50x | Onde mora o conteúdo |
|---|---|---|---|
| `api.nota-flows.com` | `application/json` problem+json (RFC 9457, mesmo formato do `Problema.php`): `/erros/404.json` | `/erros/erro.json` (50x) | `api/public/erros/` (sobe com o `deploy.sh`) |
| `web.nota-flows.com` | `/erros/404.html` | `/erros/403.html` e `/erros/erro.html` | `api/public/erros/` (sobe com o `deploy.sh`) |
| `nota-flows.com` (LP) | `/404.html` | `/erro.html` | `landing-page/` (sobe com o `deploy-lp.sh`) |

No `web.*` o `error_page` do nginx só cobre o que ele responde sozinho
(`/api`/`/oauth` bloqueados, assets ausentes, arquivos ocultos negados,
PHP-FPM fora); 404 em rotas do app continuam renderizados pelo Laravel.
**Ordem de aplicação**: rode o `deploy.sh` (sobe `public/erros/`) e o
`deploy-lp.sh` (sobe os 404 da LP) **antes** de trocar os confs do nginx —
senão o `error_page` aponta para arquivos que ainda não existem. Depois:

```bash
sudo cp docs/runbooks/scripts/notaflows.nginx.conf \
  /etc/nginx/sites-available/notaflows.conf
sudo cp docs/runbooks/scripts/notaflows-lp.nginx.conf \
  /etc/nginx/sites-available/notaflows-lp.conf
sudo nginx -t && sudo systemctl reload nginx
```

---

## 13. Supervisor (filas + agendador)

```bash
sudo apt install -y supervisor
sudo cp docs/runbooks/scripts/supervisor-horizon.conf \
  docs/runbooks/scripts/supervisor-scheduler.conf /etc/supervisor/conf.d/
sudo supervisorctl reread && sudo supervisorctl update
sudo supervisorctl status
```

- `notaflows-horizon` → `php8.5 artisan horizon` (filas `padrao`, `fiscal-nfe`,
  `fiscal-nfse`, `webhooks` conforme `config/horizon.php`).
- `notaflows-scheduler` → `php8.5 artisan schedule:work` (roda a agenda do
  `routes/console.php` — RTC, particionamento, webhooks, cobrança etc.).
  Alternativa: cron `* * * * * php8.5 .../artisan schedule:run`.

O painel do Horizon fica em `/horizon`; o gate em
`app/Providers/HorizonServiceProvider.php` nasce **vazio** (ninguém acessa em
produção até você incluir o e-mail do admin na lista `viewHorizon`).

---

## 14. Dados iniciais e credenciais (seed, admin, revendedor, emissor)

Os comandos/fluxos **já existem** no app — não é preciso criar nada novo. A
primeira leva de dados (cliente OAuth do SPA, regras RTC e chave mestra do KMS)
já rodou no bootstrap do primeiro deploy (seção 10); aqui ficam o restante dos
dados seed e as credenciais do primeiro dia, na ordem de dependência:

```
admin de plataforma  →  revendedor  →  emissor (organização cliente)
```

### 14.1 Dados seed (preços e municípios NFS-e)

> ⚠️ **Não** rode `php artisan db:seed` em produção: o `DatabaseSeeder` cria
> usuários e organizações fictícias (`joao@notaflows.local`, "Acme Ltda"…)
> para dev local. Em produção entram apenas os comandos abaixo, idempotentes.

```bash
cd /var/www/notaflows/current

# Preços e planos de cobrança (conexão owner, mesmo com config em cache).
# SEM isso não existe plano vigente: o provisionamento de qualquer
# organização (inclusive o emissor da seção 14.4) avisa no log
# `cobranca.assinatura_nao_criada` e a org fica sem plano/tetos.
sudo -u notaflows php8.5 artisan cobranca:publicar-precos \
  --arquivo=database/data/cobranca/2026.1.json

# Município NFS-e nacional: tabela global, escrita sempre pela conexão owner
# (pgsql). O comando troca a conexão internamente — funciona mesmo com a
# config em cache:
sudo -u notaflows php8.5 artisan fiscal:nfse-municipio 4113700 \
  --nome="LONDRINA" --uf=PR --homologacao=1 --producao=1
```

Habilite **apenas** os municípios aprovados para o ambiente (a lista de
produção é decisão da fase 13); repita o comando para cada um
(`--homologacao`/`--producao` são independentes e o upsert é idempotente).
Importação em lote de aderentes: `fiscal:nfse-importar-municipios` — mesma
exigência de conexão padrão owner (ver `docs/runbooks/operacao-nfse.md`).
Preços/planos: `docs/runbooks/cobranca.md`. As regras RTC 2026.1/2027.1 já
foram publicadas na seção 10.

### 14.2 Admin de plataforma

```bash
# cria a organização + usuário dono pelo canal de varejo (imprime o UUID da org)
# obs.: informe um CNPJ válido no lugar do exemplo
sudo -u notaflows php8.5 /var/www/notaflows/current/artisan \
  organizacoes:provisionar-varejo \
  "Organização Administrativa" "46.887.210/0001-44" "Rodrigo Serafim" "rodrigo.serafim@cardinaltecnologia.com"


# concede o papel admin de plataforma ao usuário (conexão owner)
sudo -u notaflows php8.5 /var/www/notaflows/current/artisan \
  plataforma:conceder-admin rodrigo.serafim@cardinaltecnologia.com
```

O usuário nasce **sem senha utilizável** (provisionamento seguro): defina a
senha pelo fluxo normal em `https://web.nota-flows.com/senha/esqueci` (exige
SMTP funcionando — seção 9). Depois é só entrar em `/entrar` e usar o painel em
`/app`. Com o admin logado, libere também o painel `/horizon` (gate `viewHorizon`
em `HorizonServiceProvider` — seção 13).

### 14.3 Revendedor (usuário do painel do revendedor)

Pelo painel admin (SPA) ou pela API com token do admin autenticado (o token do
SPA aparece no header `Authorization: Bearer …` das requisições da aba Network):

```bash
ADMIN_TOKEN="<token-do-admin-logado>"

# 1. cria o revendedor
curl -sS -X POST https://api.nota-flows.com/api/v1/admin/revendedores \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H "Content-Type: application/json" \
  -d '{
    "nome": "Revenda Exemplo LTDA",
    "documento": "11.222.333/0001-81",
    "escopos_maximos": ["organizacoes:provisionar", "notas:consultar", "notas:emitir"],
    "limite_organizacoes": 50
  }'
# -> copie "uuid" do revendedor para $REV

# 2. usuário do painel do revendedor (papel gestor; senha via /senha/esqueci)
curl -sS -X POST "https://api.nota-flows.com/api/v1/admin/revendedores/$REV/usuarios" \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H "Content-Type: application/json" \
  -d '{"nome": "Operador Revenda", "email": "revenda@exemplo.com.br"}'

# 3. credencial de API do revendedor (client_credentials; segredo exibido UMA vez)
curl -sS -X POST "https://api.nota-flows.com/api/v1/admin/revendedores/$REV/credenciais" \
  -H "Authorization: Bearer $ADMIN_TOKEN" -H "Content-Type: application/json" \
  -d '{"nome": "Integracao Producao", "escopos": ["organizacoes:provisionar", "notas:consultar", "notas:emitir"]}'
# -> guarde client_id e client_secret agora: o segredo não pode ser recuperado
```

A lista completa de escopos está em `app/Dominio/Identidade/Escopo.php`.
Os escopos da credencial limitam o que o revendedor pode delegar no
provisionamento (seção 14.4), por isso `notas:emitir` entra no exemplo.

### 14.4 Emissor (usuário que emite notas)

O **emissor** é o usuário da organização cliente — a empresa que emite os
documentos fiscais pelo painel (e-mail/senha + token do SPA) e/ou por
credencial de API. Crie-o logo depois do revendedor, por um dos dois canais:

**Via revendedor** (padrão do canal; usa a credencial do passo 3 da seção 14.3):

```bash
REV_CLIENT_ID="<client_id-do-passo-3>"
REV_CLIENT_SECRET="<client_secret-exibido-uma-vez>"

# 1. token client_credentials do revendedor
REV_TOKEN=$(curl -sS -X POST https://api.nota-flows.com/oauth/token \
  -H "Content-Type: application/json" \
  -d "{\"grant_type\":\"client_credentials\",\"client_id\":\"$REV_CLIENT_ID\",\"client_secret\":\"$REV_CLIENT_SECRET\",\"scope\":\"organizacoes:provisionar notas:emitir notas:consultar\"}" \
  | jq -r .access_token)

# 2. provisiona a organização cliente; `usuario_inicial` é o emissor (dono).
#    Idempotency-Key é obrigatório nos POST do canal; X-Usuario-Externo
#    (opcional) compõe a trilha de auditoria.
curl -sS -X POST https://api.nota-flows.com/api/v1/organizacoes \
  -H "Authorization: Bearer $REV_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: provisionamento-emissor-1" \
  -H "X-Usuario-Externo: operador-do-revendedor" \
  -d '{
    "nome": "Emissor Exemplo ME",
    "documento": "11.222.333/0001-81",
    "usuario_inicial": {"nome": "Dono Emissor", "email": "dono@emissor-exemplo.com.br"},
    "escopos": ["notas:emitir", "notas:consultar"]
  }'
# -> copie "uuid" da organização para o header X-Organizacao abaixo
```

**Via varejo** (direto, sem revendedor): mesmo comando do admin, **sem** o
`plataforma:conceder-admin`:

```bash
sudo -u notaflows php8.5 /var/www/notaflows/current/artisan \
  organizacoes:provisionar-varejo \
  "Emissor Exemplo ME" "11.222.333/0001-81" "Dono Emissor" "dono@emissor-exemplo.com.br"
```

Em ambos os canais o emissor nasce **sem senha utilizável**: defina-a em
`https://web.nota-flows.com/senha/esqueci` (exige SMTP — seção 9). O dono
(papel `proprietario`) já tem todos os escopos de emissão; para adicionar um
**operador de emissão** (papel `operador`, escopos `notas:emitir` +
`notas:consultar`) use a página Membros do painel ou:

```bash
EMISSOR_TOKEN="<token-do-dono-logado>"
curl -sS -X POST https://api.nota-flows.com/api/v1/membros \
  -H "Authorization: Bearer $EMISSOR_TOKEN" -H "Content-Type: application/json" \
  -H "X-Organizacao: <uuid-da-organizacao-emissora>" \
  -d '{"email": "operador@emissor-exemplo.com.br", "nome": "Operador Emissor", "papel": "operador"}'
```

> Emitir de verdade (NFe/NFCe/NFS-e) exige mais do que o usuário: emitente
> ativo na organização, certificado digital testado e, para NFS-e, município
> habilitado (seção 14.1). Homologação concluída: o template do `.env` já nasce
> com `FISCAL_PRODUCAO_HABILITADA=true` (ativação global). Cada emitente ainda
> define o próprio ambiente no cadastro (`homologacao` ou `producao`); emissão
> em produção exige certificado `testado_em`. Os ambientes que não são de
> produção (`.env.example`, `phpunit.xml`) continuam `false` (fail-safe D14/D19).

---

## 15. Verificação pós-deploy

```bash
# status pública (sem auth)
curl -s https://api.nota-flows.com/api/v1/status | jq .
curl -s -o /dev/null -w '%{http_code}\n' https://web.nota-flows.com/status

# CORS: a origem web deve vir na resposta da API
curl -s -o /dev/null -D - https://api.nota-flows.com/api/v1/status \
  -H 'Origin: https://web.nota-flows.com' | grep -i access-control-allow-origin

# 404 sem vazar a stack: API responde problem+json e o Server não traz versão
curl -s -o /dev/null -w '%{http_code} %{content_type}\n' \
  https://api.nota-flows.com/nao-existe
curl -s https://api.nota-flows.com/nao-existe | head -c 200; echo
curl -s -o /dev/null -D - https://api.nota-flows.com/nao-existe | grep -i '^server:'
curl -s -o /dev/null -w '%{http_code} %{content_type}\n' \
  https://web.nota-flows.com/api/v1/status
curl -s https://web.nota-flows.com/api/v1/status | grep -i -c 'nginx' || true
curl -s -o /dev/null -w '%{http_code} %{content_type}\n' \
  https://nota-flows.com/nao-existe

# redirect de convidado no /oauth/authorize vai para o web.* (não para api.*)
curl -s -o /dev/null -w '%{redirect_url}\n' \
  'https://api.nota-flows.com/oauth/authorize?response_type=code&client_id=x'

# filas e agendador
sudo supervisorctl status
php8.5 /var/www/notaflows/current/artisan schedule:list

# filas processando? envie um job simples e veja em /horizon (após liberar o gate)
# logs da aplicação (canal json → stderr, com mascaramento de segredos):
#   requisições web/API no log do PHP-FPM; Horizon e agendador no supervisor
sudo tail -n 200 -f /var/log/php8.5-fpm.log
sudo tail -n 100 -f /var/log/notaflows/horizon.log
sudo tail -n 100 -f /var/log/notaflows/scheduler.log
# correlacionar um erro específico: copie o X-Request-Id da resposta no
# navegador (aba Network) e grep:
sudo grep -F '<x-request-id>' /var/log/php8.5-fpm.log
```

Antes de ligar emissão em produção, percorra o checklist de
`docs/runbooks/producao.md` (credenciamento SEFAZ/Sefin, replicação S3,
backup/PITR testado, monitoramento, rotação Passport etc.).

### 15.x Verificação dos 3 domínios (MLP full)

O checklist completo, com saída esperada e evidência, é
`docs/mlp-full/fase-6-checklist.md`. Rode na ordem **LP → docs → web**
(R11 do roadmap):

```bash
# LP (itens 1–5 do checklist)
dig +short nota-flows.com A
dig +short www.nota-flows.com
curl -s -o /dev/null -w '%{http_code}\n' https://nota-flows.com/
curl -s -o /dev/null -w '%{redirect_url}\n' https://www.nota-flows.com/
curl -s -o /dev/null -w '%{http_code} %{redirect_url}\n' http://nota-flows.com/

# docs (itens 9–11)
curl -s -o /dev/null -w '%{http_code}\n' https://api.nota-flows.com/docs
curl -sI https://api.nota-flows.com/docs | grep -i content-security-policy
curl -s https://api.nota-flows.com/docs/openapi/v1.yaml | head -1
curl -s -o /dev/null -w '%{http_code} %{content_type}\n' https://api.nota-flows.com/docs/postman/notaflows-cliente.collection.json

# web/CORS (itens 12–14)
curl -s -o /dev/null -w '%{http_code}\n' https://web.nota-flows.com/status
curl -s -D - -o /dev/null https://api.nota-flows.com/api/v1/status -H 'Origin: https://web.nota-flows.com' | grep -i access-control-allow-origin
curl -s -D - -o /dev/null https://api.nota-flows.com/api/v1/status -H 'Origin: https://example.invalid' | grep -i access-control-allow-origin
```

Itens que exigem ação (form, e-mail e convite) estão no item 16 do checklist e
exigem evidência arquivada; não os substitua por "conferido no navegador".
Para a LP, os itens 1–5 e 15 do checklist cobrem DNS/HTTP/robots; o item 16 é o
funil real (form → persistência → e-mail).

---

## 16. Operação

- **Backup Postgres:** `pg_dump` diário + WAL/PITR conforme
  `docs/runbooks/postgres-pitr.md`. Mínimo viável:

  ```bash
  sudo -u postgres pg_dump notaflows | gzip > /var/backups/notaflows-$(date +%F).sql.gz
  ```

- **Backup KMS:** procedimento da seção 6 (parar serviço → tar → cifrar →
  fora do host). Perder esse estado = envelopes ilegíveis.
- **S3 fiscal:** backup é o próprio bucket (versionamento + Object Lock +
  replicação); nunca apagar objetos (trigger bloqueia DELETE no app).
- **Monitoramento:** runbooks `observabilidade.md`, `operacao-fiscal.md` e
  `operacao-nfse.md`; status page pública em `/status` e `/api/v1/status`.
- **Logs:** `LOG_CHANNEL=json` escreve em `php://stderr` com mascaramento de
  segredos — requisições web/API aparecem em `/var/log/php8.5-fpm.log` e os
  processos do Supervisor em `/var/log/notaflows/{horizon,scheduler}.log`
  (nada é gravado em `storage/logs` em produção).

## 17. Troubleshooting rápido

| Sintoma | Verificar |
|---|---|
| `organizacoes:provisionar-varejo` (ou `POST /api/v1/organizacoes`) → 42501 "new row violates row-level security policy for table organizacoes" | `notaflows_owner` sem `BYPASSRLS` (função `SECURITY DEFINER` `criar_organizacao` × `FORCE RLS` em `organizacoes`); `ALTER ROLE notaflows_owner BYPASSRLS` como postgres (seção 3) |
| SPA em branco / "Unable to locate file in Vite manifest" | `public/build/manifest.json` não subiu; rode o deploy sem `--skip-front` |
| SPA não carrega dados (erros de CORS no console) | build sem `VITE_API_ORIGEM`; `CORS_ORIGENS_PERMITIDAS` sem a origem web; `SPA_API_ORIGEM` fora do `connect-src` |
| Login redireciona em loop / pede login de novo | `SESSION_DOMAIN=.nota-flows.com` ausente (cookie não chega ao `api.*`) |
| Token do SPA expirou e o navegador caiu em `api.nota-flows.com/entrar` (404) | código antigo sem o fix do `redirectGuestsTo` (`bootstrap/app.php`): redirecionava para `route('entrar')` no host da requisição; rodar `deploy.sh` com o fix — o destino passa a ser a origem web (`APP_URL`) |
| 404 mostra página padrão do nginx (`nginx/1.24.0 (Ubuntu)`) em qualquer domínio | confs do nginx desatualizados no servidor (copiar `notaflows*.nginx.conf` de novo e `nginx -t && reload`, seção 12.3) ou páginas de erro ausentes (`public/erros/`, `landing-page/404.html` — ver a ordem de deploy na 12.3) |
| `/oauth/authorize` 404 no `web.*` | normal: OAuth só responde no `api.*`; conferir `VITE_API_ORIGEM` no build |
| `redirect_uri` inválido no OAuth | `SPA_REDIRECT_URIS` desatualizado; rodar `autenticacao:criar-cliente-spa` |
| 419 no login | sessão/CSRF; recarregar `/entrar` |
| 422 ao logar | usuário sem senha definida — usar `/senha/esqueci` |
| 500 no `/oauth/authorize` ou `/oauth/token` durante o login | chaves do Passport ausentes (`storage/oauth-*.key` no shared); rodar `passport:keys` (seção 10); detalhe real no log do FPM (`grep ERROR /var/log/php8.5-fpm.log`) |
| `passport:keys` → "Permission denied" em `storage/oauth-*.key` | `shared/storage` com owner errado; `chown -R notaflows:notaflows /var/www/notaflows/shared/storage` (seção 8) |
| `/var/log/php8.5-fpm.log` sem linhas da aplicação (só NOTICE do FPM) | `catch_workers_output = yes` ausente no pool (seção 5); stderr do app está indo para `/dev/null` |
| Link de senha não chega | `MAIL_MAILER`/SES; mailer `log`/`array` é bloqueado em produção |
| 503 `kms_nao_configurado` | `COSMIAN_KMS_KEY_ID` vazio ou KMS parado (`systemctl status cosmian_kms`) |
| Fila parada | `supervisorctl status`; ver `horizon:terminate` no fim do deploy |
| `/horizon` 404 | gate `viewHorizon` vazio em `HorizonServiceProvider` |
| Upload de certificado falha | `php_admin_value[upload_max_filesize]`, `client_max_body_size` e KMS |
| `armazenamento:verificar-configuracao` falha | bucket sem Object Lock/versionamento/AES256; credencial IAM errada |
| LP não carrega estilos (Tailwind CDN) | verificar rede/`index.html` e o docroot do bloco LP |
| 301 da raiz aparece no navegador mesmo após nova release | conferir em aba anônima (o cache permanente do 301 é esperado por design, não é defeito) |
| form da LP responde "Não foi possível enviar" | conferir `PRECADASTROS_API_URL` no PHP-FPM, log de erro da LP e `https://api.nota-flows.com/docs` → 200 |
| e-mail de confirmação não chega | Horizon/`failed_jobs`; `email_enviado_em IS NULL`; credenciais SES e `MAIL_FROM_ADDRESS` |

---

## Apêndice — versionamento

| Peça | Versão | Fonte |
|---|---|---|
| Ubuntu | 24.04 LTS | AMI oficial |
| PHP | 8.5 | PPA `ondrej/php` |
| PostgreSQL | 18 | PGDG `noble-pgdg` |
| Redis | 7.x | repositório do Ubuntu |
| Nginx | 1.24+ | repositório do Ubuntu |
| Cosmian KMS | 5.26.0 (fixada pelo projeto) | `package.cosmian.com` (DEB, assinatura GPG verificada) |
| Node (local) | 22+ | máquina do operador |
