# Deploy do NeuraBar em produção

O runbook completo de implantação e operação em produção (EC2 AWS, Ubuntu
24.04, stack nativa com PHP 8.5 e Soketi em Docker) está em:

- **`docs/implantacao-ec2.md`** — passo a passo da instalação, primeiro deploy,
  Soketi, Supervisor, Nginx/TLS, deploys seguintes, rollback, backup e
  troubleshooting.

Scripts de deploy (roda na sua máquina, via SSH/rsync, modelo releases +
symlink `current`):

- **`scripts/deploy.sh`** — aplicação Laravel (build local do Vite com Node
  v22.15.0 + rsync + Composer + `db:migrate-all` + caches + ativação atômica).
  Opções: `--skip-front` e `--rollback`.
- **`scripts/deploy-lp.sh`** — landing page estática (`landingpage/`) para
  `/var/www/neurabar-lp`, com releases próprias. Opção: `--rollback`.

> O guia `docs/deploy.md` descreve a abordagem antiga (stack 100% Docker) e é
> mantido apenas como referência histórica.
